import { test, expect } from '@playwright/test';
import os from 'node:os';
import fs from 'node:fs';
import path from 'node:path';
import { createRequestRecorder, assertClean } from '../e2e/helpers/request-recorder.js';
import { downloadResultPdf, getPdfPageCount, generateImages } from './helpers/pdf-helper.js';
import { monitorErrors, assertNoStalled } from './helpers/scenario-helper.js';

test.describe('C4: 20 Images as Guest (Quota Limit) -> Convert OK', () => {
  test('uploads and converts 20 images (guest maximum limit) into a 20-page PDF', async ({ page }) => {
    test.setTimeout(360000);
    const monitor = monitorErrors(page);
    const fileCount = 20;
    const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'c4-work-'));
    const files = generateImages(tempDir, fileCount, 'c4_guest_20');
    const dlDir = fs.mkdtempSync(path.join(os.tmpdir(), 'c4-dl-'));

    createRequestRecorder(page);
    await page.goto('/jpg-to-pdf');

    await page.locator('input[type="file"]').first().setInputFiles(files);
    await expect(page.locator(':has-text("20 Files")').first()).toBeVisible({ timeout: 120000 });
    await expect(page.locator('[data-id] >> text=Uploaded')).toHaveCount(20, { timeout: 180000 });

    const convertBtn = page.locator('button:has-text("Convert to PDF"), button:has-text("تحويل إلى PDF")').first();
    await expect(convertBtn).toBeEnabled({ timeout: 30000 });
    await convertBtn.click();

    await expect(page.locator('a[href*="/download/"]').first()).toBeVisible({ timeout: 200000 });
    const downloadedPdf = await downloadResultPdf(page, dlDir);
    const pages = getPdfPageCount(downloadedPdf);
    expect(pages, `Expected downloaded PDF to have 20 pages, found ${pages}`).toBe(20);

    await assertNoStalled(page);

    const sessionId = await page.evaluate(() => window.__uploadQueue?.sessionId);
    const stats = await assertClean(page, sessionId, { expectedStored: fileCount, allowConsumed: true });

    expect(stats.sendStalls).toBe(0);
    expect(stats.awaitTimeouts).toBe(0);

    monitor.assertZeroErrors();

    fs.rmSync(tempDir, { recursive: true, force: true });
    fs.rmSync(dlDir, { recursive: true, force: true });
  });
});
