import { test, expect } from '@playwright/test';
import { getRealHeicFiles, cleanupTempFiles } from './helpers/fixtures.js';
import { createRequestRecorder, assertClean } from './helpers/request-recorder.js';

test.describe('R10: Add Batch During Thumbnail Generation', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('uploads second batch of 6 files concurrently while first batch thumbnails are generating', async ({ page }) => {
    test.setTimeout(180000);

    const batch1 = getRealHeicFiles(12, 'r10_b1');
    const batch2 = getRealHeicFiles(6, 'r10_b2');

    const recorder = createRequestRecorder(page);

    await page.goto('/dev/upload-harness?tool=heic_to_pdf&concurrency=2');

    const fileInput = page.locator('[data-testid="file-input"]');

    // Add first batch (12 files)
    await fileInput.setInputFiles(batch1);

    // Wait until all 12 are stored
    await expect(page.locator('[data-testid="stored-count"]')).toHaveText('12', { timeout: 60000 });

    const batch2StartTime = Date.now();
    // Immediately add second batch of 6 files while thumbnail polling is active
    await fileInput.setInputFiles(batch2);

    // Assert second batch reaches stored state without waiting for all thumbnails
    await expect(page.locator('[data-testid="stored-count"]')).toHaveText('18', { timeout: 60000 });
    const batch2StoredDuration = Date.now() - batch2StartTime;
    console.log(`[R10] Batch 2 (6 files) stored in ${(batch2StoredDuration / 1000).toFixed(2)}s while batch 1 thumbnails processed`);

    // Wait for all 18 thumbnails to complete
    const thumbImgs = page.locator('[data-testid="item-thumb"]');
    await expect(thumbImgs).toHaveCount(18, { timeout: 120000 });

    // Assert 0 retries
    expect(recorder.retryCount()).toBe(0);

    // Record PUT latencies for batch 2
    const b2Records = recorder.records.filter((r) => r.type === 'response' && r.method === 'PUT');
    console.log(`[R10] Completed ${b2Records.length} PUT responses with 0 retries`);

    const sessionId = await page.locator('[data-testid="session-id"]').textContent();
    const stats = await assertClean(page, sessionId, { expectedStored: 18 });

    expect(stats.sendStalls).toBe(0);
    expect(stats.awaitTimeouts).toBe(0);
    expect(stats.stallReconciles).toBe(0);
    expect(stats.aborts).toBe(0);
  });
});
