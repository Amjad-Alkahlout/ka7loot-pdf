import { test, expect } from '@playwright/test';
import os from 'node:os';
import fs from 'node:fs';
import path from 'node:path';
import { createRequestRecorder, assertClean } from '../e2e/helpers/request-recorder.js';
import { downloadResultPdf, getPdfPageCount, generateImages } from './helpers/pdf-helper.js';
import { monitorErrors, assertNoStalled } from './helpers/scenario-helper.js';

test.describe('C7: PDF Named .jpg Rejected while Others Convert', () => {
  test('rejects spoofed PDF named .jpg with error while allowing 5 valid images to convert', async ({ page }) => {
    test.setTimeout(180000);
    const monitor = monitorErrors(page, { allowedStatuses: [422] });
    const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'c7-work-'));
    const validFiles = generateImages(tempDir, 5, 'c7_valid');
    const dlDir = fs.mkdtempSync(path.join(os.tmpdir(), 'c7-dl-'));

    // Create a real PDF named .jpg
    const spoofedPath = path.join(tempDir, 'spoofed_document.jpg');
    fs.writeFileSync(spoofedPath, '%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n');

    const allFiles = [...validFiles, spoofedPath];

    createRequestRecorder(page);
    await page.goto('/jpg-to-pdf');

    await page.locator('input[type="file"]').first().setInputFiles(allFiles);
    await expect(page.locator(':has-text("6 Files")').first()).toBeVisible({ timeout: 60000 });

    // Wait for the 5 valid files to reach stored state
    await expect(page.locator('[data-id] >> text=Uploaded')).toHaveCount(5, { timeout: 60000 });

    // The spoofed file must display an error message / retry
    const spoofedItem = page.locator('[data-id]').filter({ hasText: 'spoofed_document.jpg' });
    await expect(spoofedItem).toBeVisible();
    await expect(spoofedItem.locator('button:has-text("Retry"), button:has-text("إعادة المحاولة")').first()).toBeVisible({ timeout: 15000 });

    // Convert button must be enabled for the 5 stored files
    const convertBtn = page.locator('button:has-text("Convert to PDF"), button:has-text("تحويل إلى PDF")').first();
    await expect(convertBtn).toBeEnabled({ timeout: 10000 });
    await convertBtn.click();

    await expect(page.locator('a[href*="/download/"]').first()).toBeVisible({ timeout: 120000 });
    const downloadedPdf = await downloadResultPdf(page, dlDir);
    const pages = getPdfPageCount(downloadedPdf);
    expect(pages, `Expected downloaded PDF to have 5 pages, found ${pages}`).toBe(5);

    await assertNoStalled(page);

    const sessionId = await page.evaluate(() => window.__uploadQueue?.sessionId);
    const stats = await assertClean(page, sessionId, { expectedStored: 5, allowConsumed: true });

    expect(stats.sendStalls).toBe(0);
    expect(stats.awaitTimeouts).toBe(0);

    monitor.assertZeroErrors();

    fs.rmSync(tempDir, { recursive: true, force: true });
    fs.rmSync(dlDir, { recursive: true, force: true });
  });
});
