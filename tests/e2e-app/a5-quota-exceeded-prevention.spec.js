import { test, expect } from '@playwright/test';
import { getRealHeicFiles, cleanupTempFiles } from '../e2e/helpers/fixtures.js';
import { createRequestRecorder } from '../e2e/helpers/request-recorder.js';

test.describe('A5: Guest Selects 36 -> Quota Exceeded Message Shows and NO PUT is Sent', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('prevents uploads and displays daily quota error when guest selects 36 files', async ({ page }) => {
    test.setTimeout(60000);
    const files = getRealHeicFiles(36, 'a5_oversize');

    const recorder = createRequestRecorder(page);
    await page.goto('/heic-to-pdf');

    // Guest selects 36 files
    await page.locator('input[type="file"]').first().setInputFiles(files);

    // Wait for error banner or quota message to be visible
    await expect(page.locator('text=20').first()).toBeVisible({ timeout: 15000 });

    // Assert that NO PUT request was sent to the server
    const putCount = recorder.putCount();
    expect(putCount, `Expected 0 PUT requests sent, found ${putCount}`).toBe(0);

    // Assert no element contains "stalled"
    const bodyText = await page.locator('body').innerText();
    expect(bodyText.toLowerCase()).not.toContain('stalled');

    // Assert convert button remains disabled
    const convertBtn = page.locator('button:has-text("Convert HEIC to PDF"), button:has-text("تحويل HEIC إلى PDF")').first();
    await expect(convertBtn).toBeDisabled();
  });
});
