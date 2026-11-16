import { test, expect } from '@playwright/test';
import os from 'node:os';
import fs from 'node:fs';
import path from 'node:path';
import { createRequestRecorder, assertClean } from '../e2e/helpers/request-recorder.js';
import { downloadResultPdf, getPdfPageCount, getPdfPageSizes, generateSizedPdfs } from './helpers/pdf-helper.js';
import { monitorErrors, assertNoStalled } from './helpers/scenario-helper.js';

test.describe('M1: 5 PDFs with Distinct Page Sizes -> Merged PDF in Order', () => {
  test('merges 5 PDFs with distinct MediaBox dimensions and verifies exact order with pdfinfo', async ({ page }) => {
    test.setTimeout(180000);
    const monitor = monitorErrors(page);
    const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'm1-work-'));
    const sizedPdfs = generateSizedPdfs(tempDir, 5, 'm1_sized');
    const files = sizedPdfs.map((p) => p.path);
    const dlDir = fs.mkdtempSync(path.join(os.tmpdir(), 'm1-dl-'));

    createRequestRecorder(page);
    await page.goto('/merge-pdf');

    await page.locator('input[type="file"]').first().setInputFiles(files);
    await expect(page.locator(':has-text("5 Files")').first()).toBeVisible({ timeout: 60000 });
    await expect(page.locator('[data-id] >> text=Uploaded')).toHaveCount(5, { timeout: 60000 });

    const mergeBtn = page.locator('button:has-text("Merge PDFs"), button:has-text("دمج ملفات PDF")').first();
    await expect(mergeBtn).toBeEnabled({ timeout: 30000 });
    await mergeBtn.click();

    await expect(page.locator('a[href*="/download/"]').first()).toBeVisible({ timeout: 120000 });
    const downloadedPdf = await downloadResultPdf(page, dlDir);

    const totalPages = getPdfPageCount(downloadedPdf);
    expect(totalPages, `Expected merged PDF to have 5 pages, found ${totalPages}`).toBe(5);

    const pageSizes = getPdfPageSizes(downloadedPdf, 5);
    console.log('[M1 Page Sizes]', JSON.stringify(pageSizes));

    expect(pageSizes.length).toBe(5);
    for (let i = 0; i < 5; i++) {
      expect(pageSizes[i].width).toBe(sizedPdfs[i].width);
      expect(pageSizes[i].height).toBe(sizedPdfs[i].height);
    }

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
