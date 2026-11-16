import { test, expect } from '@playwright/test';
import os from 'node:os';
import fs from 'node:fs';
import path from 'node:path';
import { createRequestRecorder, assertClean } from '../e2e/helpers/request-recorder.js';
import { downloadResultPdf, getPdfPageCount, generateSizedPdfs } from './helpers/pdf-helper.js';
import { monitorErrors, assertNoStalled } from './helpers/scenario-helper.js';

test.describe('M6: Non-PDF Named .pdf is Rejected with Error Message', () => {
  test('rejects corrupt/non-PDF file named .pdf while allowing 2 valid PDFs to merge', async ({ page }) => {
    test.setTimeout(180000);
    const monitor = monitorErrors(page, { allowedStatuses: [422] });
    const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'm6-work-'));
    const validPdfs = generateSizedPdfs(tempDir, 2, 'm6_valid');
    const dlDir = fs.mkdtempSync(path.join(os.tmpdir(), 'm6-dl-'));

    // Corrupt file with .pdf extension
    const corruptFile = path.join(tempDir, 'corrupt_doc.pdf');
    fs.writeFileSync(corruptFile, 'This is plain text and definitely not a valid PDF document.');

    const allFiles = [...validPdfs.map((p) => p.path), corruptFile];

    createRequestRecorder(page);
    await page.goto('/merge-pdf');

    await page.locator('input[type="file"]').first().setInputFiles(allFiles);
    await expect(page.locator(':has-text("3 Files")').first()).toBeVisible({ timeout: 60000 });

    // The 2 valid files reach stored state
    await expect(page.locator('[data-id] >> text=Uploaded')).toHaveCount(2, { timeout: 60000 });

    // Corrupt item displays error / retry
    const corruptItem = page.locator('[data-id]').filter({ hasText: 'corrupt_doc.pdf' });
    await expect(corruptItem).toBeVisible();
    await expect(corruptItem.locator('button:has-text("Retry"), button:has-text("إعادة المحاولة")').first()).toBeVisible({ timeout: 15000 });

    // Merge button enabled for the 2 stored files
    const mergeBtn = page.locator('button:has-text("Merge PDFs"), button:has-text("دمج ملفات PDF")').first();
    await expect(mergeBtn).toBeEnabled({ timeout: 10000 });
    await mergeBtn.click();

    await expect(page.locator('a[href*="/download/"]').first()).toBeVisible({ timeout: 120000 });
    const downloadedPdf = await downloadResultPdf(page, dlDir);
    const pages = getPdfPageCount(downloadedPdf);
    expect(pages, `Expected downloaded PDF to have 2 pages, found ${pages}`).toBe(2);

    await assertNoStalled(page);

    const sessionId = await page.evaluate(() => window.__uploadQueue?.sessionId);
    const stats = await assertClean(page, sessionId, { expectedStored: 2, allowConsumed: true });

    expect(stats.sendStalls).toBe(0);
    expect(stats.awaitTimeouts).toBe(0);

    monitor.assertZeroErrors();

    fs.rmSync(tempDir, { recursive: true, force: true });
    fs.rmSync(dlDir, { recursive: true, force: true });
  });
});
