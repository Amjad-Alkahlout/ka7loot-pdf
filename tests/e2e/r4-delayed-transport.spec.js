import { test, expect } from '@playwright/test';
import { getSamplePdf, cleanupTempFiles } from './helpers/fixtures.js';
import { createRequestRecorder, assertClean, installXhrEventLogger, getXhrEvents } from './helpers/request-recorder.js';
import { FaultProxy } from './helpers/fault-proxy.mjs';

test.describe('R4p: Delayed Response via Transport Fault Proxy', () => {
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

  test('R4p: reconciles stored state after 7-second delayed PUT response across all browsers', async ({ page }) => {
    await installXhrEventLogger(page);

    const fileCount = 6;
    const files = [];
    for (let i = 1; i <= fileCount; i++) {
      files.push(getSamplePdf(`r4p_file_${i}.pdf`));
    }

    // Delay all PUT responses by 7000ms after upstream is completely done
    proxy.addRule({
      method: 'PUT',
      pathRegex: /\/uploads\/sessions\/[^/]+\/files\/[^/]+/,
      delayResponseMs: 7000,
    });

    const recorder = createRequestRecorder(page);

    // Harness loaded through proxy port, responseWaitMs=4000
    await page.goto(`http://127.0.0.1:${proxyPort}/dev/upload-harness?tool=merge_pdf&concurrency=2&responseWaitMs=4000`);

    const fileInput = page.locator('[data-testid="file-input"]');
    await fileInput.setInputFiles(files);

    try {
      // Wait for all 6 files to reach stored state via reconcile
      await expect(page.locator('[data-testid="stored-count"]')).toHaveText(String(fileCount), { timeout: 60000 });

      const sessionId = await page.locator('[data-testid="session-id"]').textContent();
      const stats = await assertClean(page, sessionId, { expectedStored: fileCount });

      // Assert: awaitTimeouts >= 1, stallReconciles >= 1, putAttempts == 6, sendStalls == 0
      expect(stats.awaitTimeouts).toBeGreaterThanOrEqual(1);
      expect(stats.stallReconciles).toBeGreaterThanOrEqual(1);
      expect(stats.putAttempts).toBe(fileCount);
      expect(stats.sendStalls).toBe(0);
    } finally {
      const xhrEvents = await getXhrEvents(page);
      let queueStats = null;
      try { queueStats = await page.evaluate(() => window.__queueStats); } catch (e) {}
      console.log('=== R4p PROXY EVENTS ===\n' + JSON.stringify(proxy.events, null, 2));
      console.log('=== R4p XHR EVENTS ===\n' + JSON.stringify(xhrEvents, null, 2));
      console.log('=== R4p QUEUE STATS ===\n' + JSON.stringify(queueStats, null, 2));
    }
  });
});
