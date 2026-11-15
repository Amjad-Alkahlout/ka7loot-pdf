import { test, expect } from '@playwright/test';
import { getRealHeicFiles, cleanupTempFiles } from './helpers/fixtures.js';
import { createRequestRecorder, assertClean } from './helpers/request-recorder.js';

test.describe('R1: Volume Test', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('uploads batch of real HEIC files with concurrency 2, all thumbnails ready', async ({ page, browserName }) => {
    test.setTimeout(240000);
    // 36 on Chromium; 12 on Firefox and WebKit
    const fileCount = browserName === 'chromium' ? 36 : 12;
    const files = getRealHeicFiles(fileCount, `r1_${browserName}`);

    const recorder = createRequestRecorder(page);

    const startTime = Date.now();
    await page.goto('/dev/upload-harness?tool=heic_to_pdf&concurrency=2');

    const fileInput = page.locator('[data-testid="file-input"]');
    await fileInput.setInputFiles(files);

    // Wait for all files to reach stored state
    await expect(page.locator('[data-testid="stored-count"]')).toHaveText(String(fileCount), { timeout: 180000 });
    const storedDurationMs = Date.now() - startTime;
    console.log(`[R1 ${browserName}] All ${fileCount} files stored in ${(storedDurationMs / 1000).toFixed(2)}s`);

    // Wait for all thumbnails to be rendered as <img>
    const thumbImgs = page.locator('[data-testid="item-thumb"]');
    await expect(thumbImgs).toHaveCount(fileCount, { timeout: 240000 });
    const totalDurationMs = Date.now() - startTime;
    console.log(`[R1 ${browserName}] All ${fileCount} thumbnails ready in ${(totalDurationMs / 1000).toFixed(2)}s`);

    // Verify commit order matches addition order
    await page.locator('[data-testid="btn-commit"]').click();
    const commitText = await page.locator('[data-testid="commit-output"]').textContent();
    const commitPayload = JSON.parse(commitText);

    expect(commitPayload.orderedFileIds.length).toBe(fileCount);
    // Verify each file's original name matches the added sequence
    const fileItems = page.locator('[data-testid="file-item"]');
    for (let i = 0; i < fileCount; i++) {
      const itemEl = fileItems.nth(i);
      const nameText = await itemEl.locator('.item-name').textContent();
      expect(nameText).toContain(`r1_${browserName}_${String(i + 1).padStart(3, '0')}.heic`);
    }

    // Assert 0 retries
    expect(recorder.retryCount()).toBe(0);

    const sessionId = await page.locator('[data-testid="session-id"]').textContent();
    const stats = await assertClean(page, sessionId, { expectedStored: fileCount });

    expect(stats.sendStalls).toBe(0);
    expect(stats.awaitTimeouts).toBe(0);
    expect(stats.stallReconciles).toBe(0);
    expect(stats.aborts).toBe(0);
  });
});
