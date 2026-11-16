import { test, expect } from '@playwright/test';
import os from 'node:os';
import fs from 'node:fs';
import path from 'node:path';
import { createRequestRecorder, assertClean } from '../e2e/helpers/request-recorder.js';
import { downloadResultPdf, getPdfPageCount, generateSizedPdfs } from './helpers/pdf-helper.js';
import { monitorErrors, assertNoStalled } from './helpers/scenario-helper.js';

test.describe('M8: Reload Mid-Upload -> Resume Shows Stored Files, Add More, Merge', () => {
  test('resumes stored PDFs on page reload, accepts additional PDFs, and merges all 4', async ({ page }) => {
    test.setTimeout(240000);
    const monitor = monitorErrors(page);
    const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'm8-work-'));
    const allPdfs = generateSizedPdfs(tempDir, 4, 'm8_resume');
    const firstBatch = [allPdfs[0].path, allPdfs[1].path];
    const secondBatch = [allPdfs[2].path, allPdfs[3].path];
    const dlDir = fs.mkdtempSync(path.join(os.tmpdir(), 'm8-dl-'));

    createRequestRecorder(page);
    await page.goto('/merge-pdf');

    // Upload first 2 PDFs
    await page.locator('input[type="file"]').first().setInputFiles(firstBatch);
    await expect(page.locator(':has-text("2 Files")').first()).toBeVisible({ timeout: 60000 });
    await expect(page.locator('[data-id] >> text=Uploaded')).toHaveCount(2, { timeout: 60000 });

    const sessionIdBefore = await page.evaluate(() => window.__uploadQueue?.sessionId);
    expect(sessionIdBefore).toBeTruthy();

    // Reload page
    await page.reload();

    // Resumed files appear by name
    await expect(page.locator(':has-text("2 Files")').first()).toBeVisible({ timeout: 15000 });
    const firstFileName = path.basename(firstBatch[0]);
    await expect(page.locator(`text=${firstFileName}`).first()).toBeVisible();

    const sessionIdAfter = await page.evaluate(() => window.__uploadQueue?.sessionId);
    expect(sessionIdAfter).toBe(sessionIdBefore);

    // Add remaining 2 PDFs
    await page.locator('input[type="file"]').first().setInputFiles(secondBatch);
    await expect(page.locator(':has-text("4 Files")').first()).toBeVisible({ timeout: 60000 });
    await expect(page.locator('[data-id] >> text=Uploaded')).toHaveCount(4, { timeout: 120000 });

    // Merge all 4
    const mergeBtn = page.locator('button:has-text("Merge PDFs"), button:has-text("دمج ملفات PDF")').first();
    await expect(mergeBtn).toBeEnabled({ timeout: 10000 });
    await mergeBtn.click();

    await expect(page.locator('a[href*="/download/"]').first()).toBeVisible({ timeout: 120000 });
    const downloadedPdf = await downloadResultPdf(page, dlDir);
    const pages = getPdfPageCount(downloadedPdf);
    expect(pages, `Expected downloaded PDF to have 4 pages, found ${pages}`).toBe(4);

    await assertNoStalled(page);

    const stats = await assertClean(page, sessionIdAfter, { expectedStored: 4, allowConsumed: true });
    expect(stats.sendStalls).toBe(0);
    expect(stats.awaitTimeouts).toBe(0);

    monitor.assertZeroErrors();

    fs.rmSync(tempDir, { recursive: true, force: true });
    fs.rmSync(dlDir, { recursive: true, force: true });
  });
});
