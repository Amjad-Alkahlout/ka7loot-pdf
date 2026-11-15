import { test, expect } from '@playwright/test';
import os from 'node:os';
import fs from 'node:fs';
import path from 'node:path';
import { getRealHeicFiles, cleanupTempFiles } from '../e2e/helpers/fixtures.js';
import { createRequestRecorder, assertClean } from '../e2e/helpers/request-recorder.js';
import { downloadResultPdf, getPdfPageCount } from './helpers/pdf-helper.js';

test.describe('A6: Reload Mid-Upload -> Resume Shows Stored Files by Name, Re-add Missing, Convert', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('resumes stored files on page reload, accepts remaining files, and converts to 12-page PDF', async ({ page }) => {
    test.setTimeout(240000);
    const allFiles = getRealHeicFiles(12, 'a6_resume');
    const firstBatch = allFiles.slice(0, 6);
    const secondBatch = allFiles.slice(6, 12);
    const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'a6-dl-'));

    createRequestRecorder(page);
    await page.goto('/heic-to-pdf');

    // Upload first 6 files
    await page.locator('input[type="file"]').first().setInputFiles(firstBatch);
    await expect(page.locator(':has-text("6 Files")').first()).toBeVisible({ timeout: 60000 });
    await expect(page.locator('[data-id] >> text=Uploaded')).toHaveCount(6, { timeout: 60000 });

    const sessionIdBefore = await page.evaluate(() => window.__uploadQueue?.sessionId);
    expect(sessionIdBefore).toBeTruthy();

    // Reload page
    await page.reload();

    // Verify resumed stored files appear by name
    await expect(page.locator(':has-text("6 Files")').first()).toBeVisible({ timeout: 15000 });
    const firstFileName = path.basename(firstBatch[0]);
    await expect(page.locator(`text=${firstFileName}`)).toBeVisible();

    const sessionIdAfter = await page.evaluate(() => window.__uploadQueue?.sessionId);
    expect(sessionIdAfter).toBe(sessionIdBefore);

    // Re-add missing 6 files
    await page.locator('input[type="file"]').first().setInputFiles(secondBatch);
    await expect(page.locator(':has-text("12 Files")').first()).toBeVisible({ timeout: 60000 });
    await expect(page.locator('[data-id] >> text=Uploaded')).toHaveCount(12, { timeout: 120000 });

    // Convert all 12
    const convertBtn = page.locator('button:has-text("Convert HEIC to PDF"), button:has-text("تحويل HEIC إلى PDF")').first();
    await expect(convertBtn).toBeEnabled({ timeout: 10000 });
    await convertBtn.click();

    await expect(page.locator('a[href*="/download/"]').first()).toBeVisible({ timeout: 120000 });
    const downloadedPdf = await downloadResultPdf(page, tempDir);
    const pages = getPdfPageCount(downloadedPdf);
    expect(pages, `Expected downloaded PDF to have 12 pages, found ${pages}`).toBe(12);

    const bodyText = await page.locator('body').innerText();
    expect(bodyText.toLowerCase()).not.toContain('stalled');

    const stats = await assertClean(page, sessionIdAfter, { expectedStored: 12, allowConsumed: true });
    expect(stats.sendStalls).toBe(0);
    expect(stats.awaitTimeouts).toBe(0);

    fs.rmSync(tempDir, { recursive: true, force: true });
  });
});
