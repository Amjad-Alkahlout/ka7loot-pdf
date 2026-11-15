import { test, expect } from '@playwright/test';
import { getRealHeicFiles, cleanupTempFiles } from '../e2e/helpers/fixtures.js';
import { createRequestRecorder, assertClean } from '../e2e/helpers/request-recorder.js';

test.describe('A7: Cancel All, Then Upload Again -> Clean Session', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('cancels all files, deletes previous session, and completes clean re-upload', async ({ page }) => {
    test.setTimeout(120000);
    const files1 = getRealHeicFiles(6, 'a7_cancel1');
    const files2 = getRealHeicFiles(6, 'a7_cancel2');

    createRequestRecorder(page);
    await page.goto('/heic-to-pdf');

    // First upload 6 files
    await page.locator('input[type="file"]').first().setInputFiles(files1);
    await expect(page.locator(':has-text("6 Files")').first()).toBeVisible({ timeout: 60000 });
    await expect(page.locator('[data-id] >> text=Uploaded')).toHaveCount(6, { timeout: 60000 });

    const firstSessionId = await page.evaluate(() => window.__uploadQueue?.sessionId);
    expect(firstSessionId).toBeTruthy();

    // Click "Clear all"
    const clearBtn = page.locator('button:has-text("Clear all"), button:has-text("مسح الكل")').first();
    await clearBtn.click();

    // Verify UI resets to empty state
    await expect(page.locator('[data-id]')).toHaveCount(0);
    await expect(page.locator(':has-text("Select Files"), :has-text("اختر الملفات")').first()).toBeVisible({ timeout: 10000 });

    // Assert first session is gone (404/410)
    await assertClean(page, firstSessionId, { expectSessionGone: true });

    // Re-upload second set of files
    await page.locator('input[type="file"]').first().setInputFiles(files2);
    await expect(page.locator(':has-text("6 Files")').first()).toBeVisible({ timeout: 60000 });
    await expect(page.locator('[data-id] >> text=Uploaded')).toHaveCount(6, { timeout: 60000 });

    const secondSessionId = await page.evaluate(() => window.__uploadQueue?.sessionId);
    expect(secondSessionId).toBeTruthy();
    expect(secondSessionId).not.toBe(firstSessionId);

    // Verify clean state on second session
    const stats = await assertClean(page, secondSessionId, { expectedStored: 6 });
    expect(stats.sendStalls).toBe(0);
    expect(stats.awaitTimeouts).toBe(0);

    const bodyText = await page.locator('body').innerText();
    expect(bodyText.toLowerCase()).not.toContain('stalled');
  });
});
