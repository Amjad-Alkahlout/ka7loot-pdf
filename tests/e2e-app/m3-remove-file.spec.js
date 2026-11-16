import { test, expect } from '@playwright/test';
import os from 'node:os';
import fs from 'node:fs';
import path from 'node:path';
import { createRequestRecorder, assertClean } from '../e2e/helpers/request-recorder.js';
import { downloadResultPdf, getPdfPageCount, generateSizedPdfs } from './helpers/pdf-helper.js';
import { monitorErrors, assertNoStalled } from './helpers/scenario-helper.js';

test.describe('M3: Remove One PDF Before Merge -> 3 Pages', () => {
  test('removes 1 PDF from 4 stored items and merges remaining 3 into a 3-page PDF', async ({ page }) => {
    test.setTimeout(180000);
    const monitor = monitorErrors(page);
    const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'm3-work-'));
    const sizedPdfs = generateSizedPdfs(tempDir, 4, 'm3_remove');
    const files = sizedPdfs.map((p) => p.path);
    const dlDir = fs.mkdtempSync(path.join(os.tmpdir(), 'm3-dl-'));

    createRequestRecorder(page);
    await page.goto('/merge-pdf');

    await page.locator('input[type="file"]').first().setInputFiles(files);
    await expect(page.locator(':has-text("4 Files")').first()).toBeVisible({ timeout: 60000 });
    await expect(page.locator('[data-id] >> text=Uploaded')).toHaveCount(4, { timeout: 60000 });

    // Remove the 2nd item (index 1)
    const removeBtn = page.locator('[data-id]').nth(1).locator('button[title*="Remove"], button[title*="حذف"]').first();
    await removeBtn.click();

    // Verify list shrinks to 3 files
    await expect(page.locator(':has-text("3 Files")').first()).toBeVisible({ timeout: 10000 });
    await expect(page.locator('[data-id]')).toHaveCount(3);

    const mergeBtn = page.locator('button:has-text("Merge PDFs"), button:has-text("دمج ملفات PDF")').first();
    await expect(mergeBtn).toBeEnabled({ timeout: 10000 });
    await mergeBtn.click();

    await expect(page.locator('a[href*="/download/"]').first()).toBeVisible({ timeout: 120000 });
    const downloadedPdf = await downloadResultPdf(page, dlDir);
    const pages = getPdfPageCount(downloadedPdf);
    expect(pages, `Expected downloaded PDF to have 3 pages, found ${pages}`).toBe(3);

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
