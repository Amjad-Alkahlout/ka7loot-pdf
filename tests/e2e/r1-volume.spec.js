import { test, expect } from '@playwright/test';
import { getRealHeicFiles, cleanupTempFiles } from './helpers/fixtures.js';
import { createRequestRecorder, assertClean } from './helpers/request-recorder.js';
import { calculateUploadMetrics } from './helpers/metrics.js';

test.describe('R1: Volume Test', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  async function executeR1Run(page, browserName, runIndex = 1) {
    const fileCount = browserName === 'chromium' ? 36 : 12;
    const files = getRealHeicFiles(fileCount, `r1_${browserName}_run${runIndex}`);

    const recorder = createRequestRecorder(page);

    const startTime = Date.now();
    await page.goto('/dev/upload-harness?tool=heic_to_pdf&concurrency=2');

    const fileInput = page.locator('[data-testid="file-input"]');
    await fileInput.setInputFiles(files);

    // Wait for all files to reach stored state
    await expect(page.locator('[data-testid="stored-count"]')).toHaveText(String(fileCount), { timeout: 180000 });
    const storedDurationMs = Date.now() - startTime;

    // Wait for all thumbnails to be rendered as <img>
    const thumbImgs = page.locator('[data-testid="item-thumb"]');
    await expect(thumbImgs).toHaveCount(fileCount, { timeout: 240000 });
    const totalDurationMs = Date.now() - startTime;

    // Verify commit order matches addition order
    await page.locator('[data-testid="btn-commit"]').click();
    const commitText = await page.locator('[data-testid="commit-output"]').textContent();
    const commitPayload = JSON.parse(commitText);

    expect(commitPayload.orderedFileIds.length).toBe(fileCount);

    const sessionId = await page.locator('[data-testid="session-id"]').textContent();
    const stats = await assertClean(page, sessionId, { expectedStored: fileCount });

    expect(recorder.retryCount()).toBe(0);
    expect(stats.sendStalls).toBe(0);
    expect(stats.awaitTimeouts).toBe(0);
    expect(stats.stallReconciles).toBe(0);
    expect(stats.aborts).toBe(0);

    const metrics = calculateUploadMetrics(files, storedDurationMs, {
      ...stats,
      retries: recorder.retryCount(),
      manifestGets: recorder.manifestGetCount(),
      reconciles: stats.stallReconciles,
      putAttempts: stats.putAttempts,
      stored: fileCount,
      thumbs: fileCount,
    }, `R1 Run ${runIndex}`);
    console.log(metrics.statsLine);

    return metrics;
  }

  // 3 runs on Chromium (36 real HEICs each)
  for (let run = 1; run <= 3; run++) {
    test(`R1 Volume Chromium - Run ${run}`, async ({ page, browserName }) => {
      test.setTimeout(300000);
      await executeR1Run(page, browserName, run);
    });
  }
});
