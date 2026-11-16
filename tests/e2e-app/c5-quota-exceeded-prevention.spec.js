import { test, expect } from '@playwright/test';
import os from 'node:os';
import fs from 'node:fs';
import path from 'node:path';
import { createRequestRecorder } from '../e2e/helpers/request-recorder.js';
import { generateImages } from './helpers/pdf-helper.js';
import { monitorErrors, assertNoStalled } from './helpers/scenario-helper.js';

test.describe('C5: Guest Selects 36 -> Quota Exceeded Message Shows and NO PUT is Sent', () => {
  test('prevents uploads and displays daily quota error when guest selects 36 files', async ({ page }) => {
    test.setTimeout(60000);
    const monitor = monitorErrors(page);
    const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'c5-work-'));
    const files = generateImages(tempDir, 36, 'c5_oversize');

    const recorder = createRequestRecorder(page);
    await page.goto('/jpg-to-pdf');

    await page.locator('input[type="file"]').first().setInputFiles(files);

    // Wait for error banner or quota message to be visible (mentioning 20 limit)
    await expect(page.locator('text=20').first()).toBeVisible({ timeout: 15000 });

    // Assert that NO PUT request was sent to the server
    const putCount = recorder.putCount();
    expect(putCount, `Expected 0 PUT requests sent, found ${putCount}`).toBe(0);

    await assertNoStalled(page);

    // Assert convert button remains disabled
    const convertBtn = page.locator('button:has-text("Convert to PDF"), button:has-text("تحويل إلى PDF")').first();
    await expect(convertBtn).toBeDisabled();

    monitor.assertZeroErrors();

    fs.rmSync(tempDir, { recursive: true, force: true });
  });
});
