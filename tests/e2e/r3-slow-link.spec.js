import { test, expect } from '@playwright/test';
import { getRealHeicFiles, cleanupTempFiles } from './helpers/fixtures.js';
import { createRequestRecorder, assertClean } from './helpers/request-recorder.js';
import { calculateUploadMetrics } from './helpers/metrics.js';

test.describe('R3: Slow Uplink', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('uploads 6 real HEIC files with 500 KB/s upload throttling without false stalls or retries', async ({ page }) => {
    test.setTimeout(180000);
    const files = getRealHeicFiles(6, 'r3_slow');
    const recorder = createRequestRecorder(page);

    // Apply CDP network throttling on Chromium
    const client = await page.context().newCDPSession(page);
    await client.send('Network.emulateNetworkConditions', {
      offline: false,
      downloadThroughput: (10 * 1024 * 1024) / 8, // 10 Mbps down
      uploadThroughput: 500 * 1024, // 500 KB/s up
      latency: 20,
    });

    const startTime = Date.now();
    await page.goto('/dev/upload-harness?tool=heic_to_pdf&concurrency=2');

    const fileInput = page.locator('[data-testid="file-input"]');
    await fileInput.setInputFiles(files);

    // Wait for all 6 files to reach stored state
    await expect(page.locator('[data-testid="stored-count"]')).toHaveText('6', { timeout: 120000 });
    const durationMs = Date.now() - startTime;

    // Assert: 0 dropped files, 0 retries, 0 UI errors
    expect(recorder.retryCount()).toBe(0);

    const sessionId = await page.locator('[data-testid="session-id"]').textContent();
    const stats = await assertClean(page, sessionId, { expectedStored: 6 });

    expect(stats.sendStalls).toBe(0);
    expect(stats.awaitTimeouts).toBe(0);
    expect(stats.stallReconciles).toBe(0);
    expect(stats.aborts).toBe(0);

    const metrics = calculateUploadMetrics(files, durationMs, {
      ...stats,
      retries: recorder.retryCount(),
      manifestGets: recorder.manifestGetCount(),
      reconciles: stats.stallReconciles,
      putAttempts: recorder.putCount(),
      stored: 6,
      thumbs: 6,
    }, 'R3');
    console.log(metrics.statsLine);
  });
});
