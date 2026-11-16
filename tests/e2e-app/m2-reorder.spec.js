import { test, expect } from '@playwright/test';
import os from 'node:os';
import fs from 'node:fs';
import path from 'node:path';
import { createRequestRecorder, assertClean } from '../e2e/helpers/request-recorder.js';
import { downloadResultPdf, getPdfPageCount, getPdfPageSizes, generateSizedPdfs } from './helpers/pdf-helper.js';
import { monitorErrors, assertNoStalled } from './helpers/scenario-helper.js';

test.describe('M2: Reorder PDFs and Verify Merged Page Dimensions with pdfinfo', () => {
  test('reorders 3 PDFs from A,B,C to C,B,A and verifies resulting merged pages match reversed order', async ({ page }) => {
    test.setTimeout(180000);
    const monitor = monitorErrors(page);
    const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'm2-work-'));
    const sizedPdfs = generateSizedPdfs(tempDir, 3, 'm2_sized');
    const files = sizedPdfs.map((p) => p.path);
    const dlDir = fs.mkdtempSync(path.join(os.tmpdir(), 'm2-dl-'));

    createRequestRecorder(page);
    await page.goto('/merge-pdf');

    await page.locator('input[type="file"]').first().setInputFiles(files);
    await expect(page.locator(':has-text("3 Files")').first()).toBeVisible({ timeout: 60000 });
    await expect(page.locator('[data-id] >> text=Uploaded')).toHaveCount(3, { timeout: 60000 });

    // Reorder: Move 3rd item up twice, and 2nd item down
    const items = page.locator('[data-id]');
    await expect(items).toHaveCount(3);
    const item3 = items.nth(2);
    await item3.locator('button[title*="Move up"], button[title*="تحريك لأعلى"]').first().click();
    await page.waitForTimeout(200);

    const item2Now = page.locator('[data-id]').nth(1);
    await item2Now.locator('button[title*="Move up"], button[title*="تحريك لأعلى"]').first().click();
    await page.waitForTimeout(200);

    const item2Second = page.locator('[data-id]').nth(1);
    await item2Second.locator('button[title*="Move down"], button[title*="تحريك لأسفل"]').first().click();
    await page.waitForTimeout(200);

    const mergeBtn = page.locator('button:has-text("Merge PDFs"), button:has-text("دمج ملفات PDF")').first();
    await expect(mergeBtn).toBeEnabled({ timeout: 30000 });
    await mergeBtn.click();

    await expect(page.locator('a[href*="/download/"]').first()).toBeVisible({ timeout: 120000 });
    const downloadedPdf = await downloadResultPdf(page, dlDir);

    const totalPages = getPdfPageCount(downloadedPdf);
    expect(totalPages).toBe(3);

    const pageSizes = getPdfPageSizes(downloadedPdf, 3);
    console.log('[M2 Reordered Page Sizes]', JSON.stringify(pageSizes));

    // Order must be reversed: C (item 3), B (item 2), A (item 1)
    expect(pageSizes[0].width).toBe(sizedPdfs[2].width);
    expect(pageSizes[0].height).toBe(sizedPdfs[2].height);

    expect(pageSizes[1].width).toBe(sizedPdfs[1].width);
    expect(pageSizes[1].height).toBe(sizedPdfs[1].height);

    expect(pageSizes[2].width).toBe(sizedPdfs[0].width);
    expect(pageSizes[2].height).toBe(sizedPdfs[0].height);

    await assertNoStalled(page);

    const sessionId = await page.evaluate(() => window.__uploadQueue?.sessionId);
    const stats = await assertClean(page, sessionId, { expectedStored: 3, allowConsumed: true });

    expect(stats.sendStalls).toBe(0);
    expect(stats.awaitTimeouts).toBe(0);

    monitor.assertZeroErrors();

    fs.rmSync(tempDir, { recursive: true, force: true });
    fs.rmSync(dlDir, { recursive: true, force: true });
  });
});
