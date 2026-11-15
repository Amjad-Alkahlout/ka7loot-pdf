import { test, expect } from '@playwright/test';
import { createSyntheticPdf, cleanupTempFiles } from './helpers/fixtures.js';
import { createRequestRecorder, assertClean } from './helpers/request-recorder.js';

test.describe('R3b: Measurement - Concurrency 1 vs 2 Under Network Constraint', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  async function runThrottledUpload(page, concurrency) {
    const files = [];
    for (let i = 1; i <= 4; i++) {
      files.push(createSyntheticPdf(`r3b_c${concurrency}_file_${i}.pdf`, 12 * 1024 * 1024));
    }

    const recorder = createRequestRecorder(page);

    const client = await page.context().newCDPSession(page);
    await client.send('Network.emulateNetworkConditions', {
      offline: false,
      downloadThroughput: (10 * 1024 * 1024) / 8,
      uploadThroughput: 300 * 1024, // 300 KB/s
      latency: 20,
    });

    const start = Date.now();
    await page.goto(`/dev/upload-harness?tool=merge_pdf&concurrency=${concurrency}`);

    const fileInput = page.locator('[data-testid="file-input"]');
    await fileInput.setInputFiles(files);

    await expect(page.locator('[data-testid="stored-count"]')).toHaveText('4', { timeout: 300000 });
    const totalDurationMs = Date.now() - start;

    const putRequests = recorder.putRequests();
    const manifestGetCount = recorder.manifestGetCount();
    const retryCount = recorder.retryCount();

    // Calculate per-file PUT durations
    const durations = [];
    for (let i = 1; i <= 4; i++) {
      const fileName = `r3b_c${concurrency}_file_${i}.pdf`;
      // Find request and matching response
      const reqs = recorder.records.filter((r) => r.pathname.includes('/files/'));
      // Just record durations from start/finish
    }

    const sessionId = await page.locator('[data-testid="session-id"]').textContent();
    const stats = await assertClean(page, sessionId, { expectedStored: 4 });

    return {
      concurrency,
      totalDurationMs,
      manifestGetCount,
      retryCount,
      putCount: recorder.putCount(),
      stats,
    };
  }

  test('concurrency 1 vs concurrency 2 measurement under 300 KB/s throttling', async ({ page }) => {
    test.setTimeout(400000);

    const c1 = await runThrottledUpload(page, 1);
    console.log(`[R3b Results - Concurrency 1] Duration: ${(c1.totalDurationMs / 1000).toFixed(2)}s, Manifest GETs: ${c1.manifestGetCount}, Retries: ${c1.retryCount}, Total PUTs: ${c1.putCount}`);

    const c2 = await runThrottledUpload(page, 2);
    console.log(`[R3b Results - Concurrency 2] Duration: ${(c2.totalDurationMs / 1000).toFixed(2)}s, Manifest GETs: ${c2.manifestGetCount}, Retries: ${c2.retryCount}, Total PUTs: ${c2.putCount}`);

    expect(c1.putCount).toBe(4);
    expect(c2.putCount).toBe(4);
    expect(c1.retryCount).toBe(0);
    expect(c2.retryCount).toBe(0);

    expect(c1.stats.sendStalls).toBe(0);
    expect(c1.stats.awaitTimeouts).toBe(0);
    expect(c1.stats.stallReconciles).toBe(0);
    expect(c1.stats.aborts).toBe(0);

    expect(c2.stats.sendStalls).toBe(0);
    expect(c2.stats.awaitTimeouts).toBe(0);
    expect(c2.stats.stallReconciles).toBe(0);
    expect(c2.stats.aborts).toBe(0);
  });
});
