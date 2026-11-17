import { test, expect } from '@playwright/test';
import fs from 'node:fs';
import { createTempFile, getSamplePdf, cleanupTempFiles } from './helpers/fixtures.js';
import { createRequestRecorder, assertClean, installXhrEventLogger, getXhrEvents } from './helpers/request-recorder.js';
import { FaultProxy } from './helpers/fault-proxy.mjs';

test.describe('R5: Transport Fault Injection (R5c & R5d)', () => {
  let proxy;
  let proxyPort;

  test.beforeEach(async () => {
    proxy = new FaultProxy();
    proxyPort = await proxy.start();
  });

  test.afterEach(async () => {
    if (proxy) {
      await proxy.close();
    }
    cleanupTempFiles();
  });

  // --- R5c: Reset connection after upstream response complete (body fully sent and stored) ---
  test('R5c: server stores file, connection reset before response -> reconciles stored with exactly 1 PUT', async ({ page }) => {
    await installXhrEventLogger(page);

    const fileCount = 6;
    const files = [];
    for (let i = 1; i <= fileCount; i++) {
      files.push(getSamplePdf(`r5c_file_${i}.pdf`));
    }

    // Proxy rule: Upstream is fully processed by Laravel, then connection to client is destroyed before sending response
    proxy.addRule({
      method: 'PUT',
      pathRegex: /\/uploads\/sessions\/[^/]+\/files\/[^/]+/,
      resetAfterUpstreamResponse: true,
    });

    const recorder = createRequestRecorder(page);

    await page.goto(`http://127.0.0.1:${proxyPort}/dev/upload-harness?tool=merge_pdf&concurrency=2`);

    const fileInput = page.locator('[data-testid="file-input"]');
    await fileInput.setInputFiles(files);

    try {
      // Wait for all 6 files to reach stored state via reconcile
      await expect(page.locator('[data-testid="stored-count"]')).toHaveText(String(fileCount), { timeout: 60000 });

      const sessionId = await page.locator('[data-testid="session-id"]').textContent();
      const stats = await assertClean(page, sessionId, { expectedStored: fileCount });

      // Assert: exactly 1 PUT per file, 0 retries
      expect(stats.putAttempts).toBe(fileCount);
      expect(recorder.retryCount()).toBe(0);
      expect(recorder.putCount()).toBe(fileCount);
    } finally {
      const xhrEvents = await getXhrEvents(page);
      let queueStats = null;
      try { queueStats = await page.evaluate(() => window.__queueStats); } catch (e) {}
      console.log('=== R5c PROXY EVENTS ===\n' + JSON.stringify(proxy.events, null, 2));
      console.log('=== R5c XHR EVENTS ===\n' + JSON.stringify(xhrEvents, null, 2));
      console.log('=== R5c QUEUE STATS ===\n' + JSON.stringify(queueStats, null, 2));
    }
  });

  // --- R5d: Reset connection after half the request body -> retries with SAME client_file_id ---
  test('R5d: connection reset after half body -> retries with SAME client_file_id, one stored row each, 0 .parts', async ({ page }) => {
    await installXhrEventLogger(page);

    const fileCount = 6;
    const totalFileSize = 10000;
    const halfFileSize = 5000;

    const files = [];
    for (let i = 1; i <= fileCount; i++) {
      const header = '%PDF-1.4\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n';
      const footer = '\ntrailer\n<< /Size 4 /Root 1 0 R >>\nstartxref\n190\n%%EOF\n';
      const padLength = Math.max(0, totalFileSize - header.length - footer.length);
      const content = Buffer.concat([
        Buffer.from(header, 'ascii'),
        Buffer.alloc(padLength, 0x20),
        Buffer.from(footer, 'ascii'),
      ]);
      files.push(createTempFile(`r5d_file_${i}.pdf`, content));
    }

    // Proxy rule: reset connection after half body (5000 bytes) on attempt 1; attempt 2 passes cleanly
    proxy.addRule({
      method: 'PUT',
      pathRegex: /\/uploads\/sessions\/[^/]+\/files\/[^/]+/,
      resetAfterRequestBytes: halfFileSize,
      maxMatches: 1, // Only reset attempt 1 for each file URL; retry passes
    });

    const recorder = createRequestRecorder(page);

    await page.goto(`http://127.0.0.1:${proxyPort}/dev/upload-harness?tool=merge_pdf&concurrency=2`);

    const fileInput = page.locator('[data-testid="file-input"]');
    await fileInput.setInputFiles(files);

    try {
      // Wait for all 6 files to reach stored state
      await expect(page.locator('[data-testid="stored-count"]')).toHaveText(String(fileCount), { timeout: 60000 });

      const sessionId = await page.locator('[data-testid="session-id"]').textContent();
      const stats = await assertClean(page, sessionId, { expectedStored: fileCount });

      // Assert: exactly 2 PUTs per file with the SAME client_file_id (total 12 PUT attempts)
      expect(stats.putAttempts).toBe(fileCount * 2);
      expect(recorder.putCount()).toBe(fileCount * 2);

      // Verify per-file that each file had exactly 2 attempts with identical clientFileId
      for (let i = 1; i <= fileCount; i++) {
        const filePuts = recorder.records.filter(
          (r) => r.type === 'request' && r.method === 'PUT' && r.headers['x-file-name'] === encodeURIComponent(`r5d_file_${i}.pdf`)
        );
        expect(filePuts.length).toBe(2);
        expect(filePuts[0].clientFileId).toBe(filePuts[1].clientFileId);
      }
    } finally {
      const xhrEvents = await getXhrEvents(page);
      let queueStats = null;
      try { queueStats = await page.evaluate(() => window.__queueStats); } catch (e) {}
      console.log('=== R5d PROXY EVENTS ===\n' + JSON.stringify(proxy.events, null, 2));
      console.log('=== R5d XHR EVENTS ===\n' + JSON.stringify(xhrEvents, null, 2));
      console.log('=== R5d QUEUE STATS ===\n' + JSON.stringify(queueStats, null, 2));
    }
  });
});
