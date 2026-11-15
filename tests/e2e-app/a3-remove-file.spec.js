import { test, expect } from '@playwright/test';
import os from 'node:os';
import fs from 'node:fs';
import path from 'node:path';
import { getRealHeicFiles, cleanupTempFiles } from '../e2e/helpers/fixtures.js';
import { createRequestRecorder, assertClean } from '../e2e/helpers/request-recorder.js';
import { downloadResultPdf, getPdfPageCount } from './helpers/pdf-helper.js';

test.describe('A3: Remove One File Before Convert -> 5 Pages', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('removes 1 file from 6 stored items and converts remaining 5 into a 5-page PDF', async ({ page }) => {
    test.setTimeout(180000);
    const files = getRealHeicFiles(6, 'a3_remove');
    const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'a3-dl-'));

    createRequestRecorder(page);
    await page.goto('/heic-to-pdf');

    await page.locator('input[type="file"]').first().setInputFiles(files);
    await expect(page.locator(':has-text("6 Files")').first()).toBeVisible({ timeout: 60000 });
    await expect(page.locator('[data-id] >> text=Uploaded')).toHaveCount(6, { timeout: 60000 });

    // Remove the 3rd item (index 2)
    const removeBtn = page.locator('[data-id]').nth(2).locator('button[title*="Remove"], button[title*="حذف"]').first();
    await removeBtn.click();

    // Verify list shrinks to 5 files
    await expect(page.locator(':has-text("5 Files")').first()).toBeVisible({ timeout: 10000 });
    await expect(page.locator('[data-id]')).toHaveCount(5);

    // Convert
    const convertBtn = page.locator('button:has-text("Convert HEIC to PDF"), button:has-text("تحويل HEIC إلى PDF")').first();
    await expect(convertBtn).toBeEnabled({ timeout: 10000 });
    await convertBtn.click();

    // Wait for completion
    await expect(page.locator('a[href*="/download/"]').first()).toBeVisible({ timeout: 120000 });

    // Download PDF and assert exactly 5 pages
    const downloadedPdf = await downloadResultPdf(page, tempDir);
    const pages = getPdfPageCount(downloadedPdf);
    expect(pages, `Expected downloaded PDF to have 5 pages, found ${pages}`).toBe(5);

    // Assert no element contains "stalled"
    const bodyText = await page.locator('body').innerText();
    expect(bodyText.toLowerCase()).not.toContain('stalled');

    // Assert stats & clean state
    const sessionId = await page.evaluate(() => window.__uploadQueue?.sessionId);
    const stats = await assertClean(page, sessionId, { expectedStored: 5, allowConsumed: true });

    expect(stats.sendStalls).toBe(0);
    expect(stats.awaitTimeouts).toBe(0);

    fs.rmSync(tempDir, { recursive: true, force: true });
  });
});
