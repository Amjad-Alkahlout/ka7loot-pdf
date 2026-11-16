import { test, expect } from '@playwright/test';
import os from 'node:os';
import fs from 'node:fs';
import path from 'node:path';
import { createRequestRecorder, assertClean } from '../e2e/helpers/request-recorder.js';
import { downloadResultPdf, getPdfPageCount, generateImages } from './helpers/pdf-helper.js';
import { monitorErrors, assertNoStalled } from './helpers/scenario-helper.js';

test.describe('C3: Remove One Image Before Convert -> 5 Pages', () => {
  test('removes 1 image from 6 stored items and converts remaining 5 into a 5-page PDF', async ({ page }) => {
    test.setTimeout(180000);
    const monitor = monitorErrors(page);
    const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'c3-work-'));
    const files = generateImages(tempDir, 6, 'c3_remove');
    const dlDir = fs.mkdtempSync(path.join(os.tmpdir(), 'c3-dl-'));

    createRequestRecorder(page);
    await page.goto('/jpg-to-pdf');

    await page.locator('input[type="file"]').first().setInputFiles(files);
    await expect(page.locator(':has-text("6 Files")').first()).toBeVisible({ timeout: 60000 });
    await expect(page.locator('[data-id] >> text=Uploaded')).toHaveCount(6, { timeout: 60000 });

    // Remove the 3rd item (index 2)
    const removeBtn = page.locator('[data-id]').nth(2).locator('button[title*="Remove"], button[title*="حذف"]').first();
    await removeBtn.click();

    // Verify list shrinks to 5 files
    await expect(page.locator(':has-text("5 Files")').first()).toBeVisible({ timeout: 10000 });
    await expect(page.locator('[data-id]')).toHaveCount(5);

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
