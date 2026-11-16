import { test, expect } from '@playwright/test';
import os from 'node:os';
import fs from 'node:fs';
import path from 'node:path';
import { createRequestRecorder, assertClean } from '../e2e/helpers/request-recorder.js';
import { downloadResultPdf, getPdfPageCount, generateImages } from './helpers/pdf-helper.js';
import { monitorErrors, assertNoStalled } from './helpers/scenario-helper.js';

test.describe('C1: 6 Mixed Images -> Convert -> 6-Page PDF', () => {
  test('converts 6 mixed JPG/PNG/WebP images to PDF and verifies 6 pages and clean state', async ({ page }) => {
    test.setTimeout(180000);
    const monitor = monitorErrors(page);
    const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'c1-work-'));
    const files = generateImages(tempDir, 6, 'c1_mixed');
    const dlDir = fs.mkdtempSync(path.join(os.tmpdir(), 'c1-dl-'));

    const recorder = createRequestRecorder(page);
    await page.goto('/jpg-to-pdf');

    const fileInput = page.locator('input[type="file"]').first();
    await fileInput.setInputFiles(files);

    await expect(page.locator(':has-text("6 Files")').first()).toBeVisible({ timeout: 60000 });
    await expect(page.locator('[data-id] >> text=Uploaded')).toHaveCount(6, { timeout: 60000 });

    const convertBtn = page.locator('button:has-text("Convert to PDF"), button:has-text("تحويل إلى PDF")').first();
    await expect(convertBtn).toBeEnabled({ timeout: 30000 });
    await convertBtn.click();

    await expect(page.locator('a[href*="/download/"]').first()).toBeVisible({ timeout: 120000 });
    const downloadedPdf = await downloadResultPdf(page, dlDir);
    const pages = getPdfPageCount(downloadedPdf);
    expect(pages, `Expected downloaded PDF to have 6 pages, found ${pages}`).toBe(6);

    await assertNoStalled(page);

    const sessionId = await page.evaluate(() => window.__uploadQueue?.sessionId);
    const stats = await assertClean(page, sessionId, { expectedStored: 6, allowConsumed: true });

    expect(stats.sendStalls).toBe(0);
    expect(stats.awaitTimeouts).toBe(0);
    expect(stats.aborts).toBe(0);
    expect(recorder.retryCount()).toBe(0);

    monitor.assertZeroErrors();

    fs.rmSync(tempDir, { recursive: true, force: true });
    fs.rmSync(dlDir, { recursive: true, force: true });
  });
});
