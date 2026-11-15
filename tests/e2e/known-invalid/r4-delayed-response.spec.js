/**
 * KNOWN INVALID TEST:
 * page.route holds the request before the browser sends it, so xhr.upload.onload
 * cannot fire and the response-wait timer never arms (timeline in the Phase 4e report).
 * It must not run in the default projects.
 */

import { test, expect } from '@playwright/test';
import fs from 'node:fs';
import { getSamplePdf, cleanupTempFiles } from '../helpers/fixtures.js';
import { createRequestRecorder, assertClean } from '../helpers/request-recorder.js';

test.describe('R4: Delayed Response (Server Busy) [KNOWN INVALID]', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('reconciles stored state after 7-second delayed PUT response across all browsers', async ({ page }) => {
    const fileMap = new Map();
    const files = [];
    for (let i = 1; i <= 6; i++) {
      const p = getSamplePdf(`r4_delay_${i}.pdf`);
      files.push(p);
      fileMap.set(`r4_delay_${i}.pdf`, p);
    }

    const recorder = createRequestRecorder(page);

    // Intercept PUT requests: forward to server with headers/postData, then delay response by 7000ms
    await page.route('**/uploads/sessions/*/files/*', async (route) => {
      if (route.request().method() === 'PUT') {
        const reqHeaders = { ...route.request().headers() };
        if (reqHeaders['x-xsrf-token']) {
          reqHeaders['X-CSRF-TOKEN'] = reqHeaders['x-xsrf-token'];
        }

        const fileName = reqHeaders['x-file-name'];
        const filePath = fileMap.get(fileName);
        const postData = route.request().postDataBuffer() || (filePath ? fs.readFileSync(filePath) : null);

        const response = await route.fetch({
          headers: reqHeaders,
          postData: postData || undefined,
        });

        // Delay returning response to the browser by 7000ms so response timer triggers reconcile
        await new Promise((r) => setTimeout(r, 7000));
        await route.fulfill({ response });
      } else {
        await route.continue();
      }
    });

    // Configure client responseWaitMs to 4000ms so the response timer fires at 4s (before the 7s response)
    await page.goto('/dev/upload-harness?tool=merge_pdf&concurrency=2&responseWaitMs=4000');

    const fileInput = page.locator('[data-testid="file-input"]');
    await fileInput.setInputFiles(files);

    // Wait for all 6 files to reach stored state via reconcile
    await expect(page.locator('[data-testid="stored-count"]')).toHaveText('6', { timeout: 60000 });

    const queueStats = await page.evaluate(() => window.__queueStats || {});
    console.log('[R4 QueueStats at end]:', JSON.stringify(queueStats));

    console.log('[R4 Request Timeline]:');
    for (const r of recorder.records) {
      const parts = r.pathname.split('/');
      const suffix = parts.slice(-2).join('/');
      console.log(`  ${r.timestamp} [${r.type}] ${r.method} .../${suffix} status=${r.status || '-'}`);
    }

    // Assert: exactly 1 PUT per file, 0 retries
    expect(recorder.putCount()).toBe(6);
    expect(recorder.retryCount()).toBe(0);

    // Assert reconciling took place
    expect(recorder.manifestGetCount()).toBeGreaterThan(0);

    const sessionId = await page.locator('[data-testid="session-id"]').textContent();
    const stats = await assertClean(page, sessionId, { expectedStored: 6 });

    expect(stats.awaitTimeouts).toBeGreaterThanOrEqual(1);
    expect(stats.stallReconciles).toBeGreaterThanOrEqual(1);
    expect(stats.putAttempts).toBe(6);
    expect(stats.sendStalls).toBe(0);
  });
});
