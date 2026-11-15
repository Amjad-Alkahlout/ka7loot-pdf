import { test, expect } from '@playwright/test';
import os from 'node:os';
import fs from 'node:fs';
import path from 'node:path';
import { getRealHeicFiles, cleanupTempFiles } from '../e2e/helpers/fixtures.js';
import { createRequestRecorder, assertClean } from '../e2e/helpers/request-recorder.js';
import { downloadResultPdf, getPdfPageCount } from './helpers/pdf-helper.js';

test.describe('A4: 20 Real HEICs as a Guest (Daily Quota Limit) -> Convert OK', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('uploads and converts exactly 20 real HEIC files (guest maximum limit) into a 20-page PDF', async ({ page }) => {
    test.setTimeout(360000);
    const fileCount = 20;
    const files = getRealHeicFiles(fileCount, 'a4_guest_20');
    const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'a4-dl-'));

    createRequestRecorder(page);
    await page.goto('/heic-to-pdf');

    await page.locator('input[type="file"]').first().setInputFiles(files);
    await expect(page.locator(':has-text("20 Files")').first()).toBeVisible({ timeout: 120000 });
    await expect(page.locator('[data-id] >> text=Uploaded')).toHaveCount(20, { timeout: 180000 });

    const convertBtn = page.locator('button:has-text("Convert HEIC to PDF"), button:has-text("تحويل HEIC إلى PDF")').first();
    await expect(convertBtn).toBeEnabled({ timeout: 30000 });
    await convertBtn.click();

    await expect(page.locator('a[href*="/download/"]').first()).toBeVisible({ timeout: 200000 });

    const downloadedPdf = await downloadResultPdf(page, tempDir);
    const pages = getPdfPageCount(downloadedPdf);
    expect(pages, `Expected downloaded PDF to have 20 pages, found ${pages}`).toBe(20);

    const bodyText = await page.locator('body').innerText();
    expect(bodyText.toLowerCase()).not.toContain('stalled');

    const sessionId = await page.evaluate(() => window.__uploadQueue?.sessionId);
    const stats = await assertClean(page, sessionId, { expectedStored: fileCount, allowConsumed: true });

    expect(stats.sendStalls).toBe(0);
    expect(stats.awaitTimeouts).toBe(0);

    fs.rmSync(tempDir, { recursive: true, force: true });
  });
});
