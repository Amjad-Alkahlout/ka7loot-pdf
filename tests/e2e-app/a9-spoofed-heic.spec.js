import { test, expect } from '@playwright/test';
import os from 'node:os';
import fs from 'node:fs';
import path from 'node:path';
import { getRealHeicFiles, cleanupTempFiles } from '../e2e/helpers/fixtures.js';
import { createRequestRecorder, assertClean } from '../e2e/helpers/request-recorder.js';
import { downloadResultPdf, getPdfPageCount } from './helpers/pdf-helper.js';

test.describe('A9: PDF Named .heic Among Files -> Item Shows Error, Others Convert', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('rejects spoofed PDF named .heic with error while allowing 5 valid HEIC files to convert', async ({ page }) => {
    test.setTimeout(180000);
    const validFiles = getRealHeicFiles(5, 'a9_valid');
    const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'a9-spoofed-'));

    // Create a real PDF named .heic
    const spoofedPath = path.join(tempDir, 'spoofed_document.heic');
    fs.writeFileSync(spoofedPath, '%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n');

    const allFiles = [...validFiles, spoofedPath];

    createRequestRecorder(page);
    await page.goto('/heic-to-pdf');

    await page.locator('input[type="file"]').first().setInputFiles(allFiles);
    await expect(page.locator(':has-text("6 Files")').first()).toBeVisible({ timeout: 60000 });

    // Wait for the 5 valid files to reach stored state
    await expect(page.locator('[data-id] >> text=Uploaded')).toHaveCount(5, { timeout: 60000 });

    // The spoofed file must display an error message
    const spoofedItem = page.locator('[data-id]').filter({ hasText: 'spoofed_document.heic' });
    await expect(spoofedItem).toBeVisible();
    await expect(spoofedItem.locator('button:has-text("Retry"), button:has-text("إعادة المحاولة")').first()).toBeVisible({ timeout: 15000 });

    // Convert button must be enabled for the 5 stored files
    const convertBtn = page.locator('button:has-text("Convert HEIC to PDF"), button:has-text("تحويل HEIC إلى PDF")').first();
    await expect(convertBtn).toBeEnabled({ timeout: 10000 });
    await convertBtn.click();

    // Verify completion
    await expect(page.locator('a[href*="/download/"]').first()).toBeVisible({ timeout: 120000 });

    // Verify downloaded PDF has exactly 5 pages
    const downloadedPdf = await downloadResultPdf(page, tempDir);
    const pages = getPdfPageCount(downloadedPdf);
    expect(pages, `Expected downloaded PDF to have 5 pages, found ${pages}`).toBe(5);

    const bodyText = await page.locator('body').innerText();
    expect(bodyText.toLowerCase()).not.toContain('stalled');

    const sessionId = await page.evaluate(() => window.__uploadQueue?.sessionId);
    const stats = await assertClean(page, sessionId, { expectedStored: 5, allowConsumed: true });

    expect(stats.sendStalls).toBe(0);
    expect(stats.awaitTimeouts).toBe(0);

    fs.rmSync(tempDir, { recursive: true, force: true });
  });
});
