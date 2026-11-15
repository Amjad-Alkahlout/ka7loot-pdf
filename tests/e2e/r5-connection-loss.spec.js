import { test, expect } from '@playwright/test';
import fs from 'node:fs';
import { getSamplePdf, cleanupTempFiles } from './helpers/fixtures.js';
import { createRequestRecorder, assertClean } from './helpers/request-recorder.js';

test.describe('R5: Connection Loss Mid-Upload', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('handles connection loss during transmission (retries same client_file_id) and response drop (reconciles without retry)', async ({ page }) => {
    // 6 files total: 3 for part (a), 3 for part (b)
    const fileMap = new Map();
    const files = [];
    for (let i = 1; i <= 6; i++) {
      const p = getSamplePdf(`r5_file_${i}.pdf`);
      files.push(p);
      fileMap.set(`r5_file_${i}.pdf`, p);
    }

    const recorder = createRequestRecorder(page);
    const abortedMidFlight = new Set();
    const droppedResponses = new Set();

    const eventLog = [];
    await page.route('**/uploads/sessions/*/files/*', async (route) => {
      if (route.request().method() !== 'PUT') {
        await route.continue();
        return;
      }

      const url = route.request().url();
      const clientFileId = url.split('/').pop();
      const reqHeaders = { ...route.request().headers() };
      const fileName = reqHeaders['x-file-name'] || '';

      // Files 1, 2, 3: Abort connection during byte transmission on first attempt
      if (['r5_file_1', 'r5_file_2', 'r5_file_3'].some((prefix) => fileName.includes(prefix))) {
        if (!abortedMidFlight.has(clientFileId)) {
          abortedMidFlight.add(clientFileId);
          eventLog.push({ time: Date.now(), file: fileName, event: 'aborted_mid_flight', clientFileId });
          await route.abort('connectionreset');
          return;
        }
        eventLog.push({ time: Date.now(), file: fileName, event: 'retry_request', clientFileId });
        await route.continue();
        return;
      }

      // Files 4, 5, 6: Forward bytes to server, then drop the response packet
      if (['r5_file_4', 'r5_file_5', 'r5_file_6'].some((prefix) => fileName.includes(prefix))) {
        if (!droppedResponses.has(clientFileId)) {
          droppedResponses.add(clientFileId);
          // Let backend receive bytes and store file
          if (reqHeaders['x-xsrf-token']) {
            reqHeaders['X-CSRF-TOKEN'] = reqHeaders['x-xsrf-token'];
          }
          const filePath = fileMap.get(fileName);
          const postData = route.request().postDataBuffer() || (filePath ? fs.readFileSync(filePath) : null);

          eventLog.push({ time: Date.now(), file: fileName, event: 'forwarding_bytes_to_server', clientFileId });
          await route.fetch({
            headers: reqHeaders,
            postData: postData || undefined,
          });
          // Drop response
          eventLog.push({ time: Date.now(), file: fileName, event: 'response_dropped', clientFileId });
          await route.abort('connectionreset');
          return;
        }
        await route.continue();
        return;
      }

      await route.continue();
    });

    await page.goto('/dev/upload-harness?tool=merge_pdf&concurrency=2');

    // Subscribe in page to record state changes with timestamps
    await page.evaluate(() => {
      window.__fileStoredTimestamps = {};
      window.__uploadQueue.subscribe((s) => {
        for (const item of s.items) {
          if (item.state === 'stored' && !window.__fileStoredTimestamps[item.name]) {
            window.__fileStoredTimestamps[item.name] = Date.now();
          }
        }
      });
    });

    const fileInput = page.locator('[data-testid="file-input"]');
    await fileInput.setInputFiles(files);

    // Wait for all 6 files to reach stored state
    await expect(page.locator('[data-testid="stored-count"]')).toHaveText('6', { timeout: 60000 });

    const storedTimes = await page.evaluate(() => window.__fileStoredTimestamps || {});
    const queueStats = await page.evaluate(() => window.__queueStats || {});

    console.log('[R5 Queue Stats]:', JSON.stringify(queueStats));
    console.log('[R5 Intercept Events]:');
    for (const e of eventLog) {
      console.log(`  ${e.time} [${e.event}] ${e.file} (clientFileId: ${e.clientFileId})`);
    }
    console.log('[R5 Network Records]:');
    for (const r of recorder.records) {
      const parts = r.pathname.split('/');
      const suffix = parts.slice(-2).join('/');
      console.log(`  ${r.timestamp} [${r.type}] ${r.method} .../${suffix} status=${r.status || '-'}`);
    }
    console.log('[R5 Stored Timestamps]:', JSON.stringify(storedTimes, null, 2));

    // Assert:
    // Files 1, 2, 3 had exactly 2 PUTs (1 aborted + 1 retry with SAME client_file_id)
    // Files 4, 5, 6 had exactly 1 PUT (response dropped, reconciled without retry)
    const qItems = await page.evaluate(() => {
      return window.__uploadQueue.items.map((i) => ({
        name: i.name,
        clientFileId: i.clientFileId,
        attempt: i.attempt,
      }));
    });
    expect(qItems.length).toBe(6);

    // R5(a) asserts putAttempts == 2 for each retried file (Files 1, 2, 3)
    for (let i = 0; i < 3; i++) {
      expect(recorder.putCount(qItems[i].clientFileId)).toBe(2);
      expect(qItems[i].attempt).toBe(2);
    }

    // R5(b) asserts 1 for reconciled files (Files 4, 5, 6)
    for (let i = 3; i < 6; i++) {
      expect(recorder.putCount(qItems[i].clientFileId)).toBe(1);
      expect(qItems[i].attempt).toBe(1);
    }

    const sessionId = await page.locator('[data-testid="session-id"]').textContent();
    const stats = await assertClean(page, sessionId, { expectedStored: 6 });
    expect(stats.putAttempts).toBe(9);
  });
});
