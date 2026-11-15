import { test, expect } from '@playwright/test';
import os from 'node:os';
import fs from 'node:fs';
import path from 'node:path';
import { getRealHeicFiles, cleanupTempFiles } from '../e2e/helpers/fixtures.js';
import { createRequestRecorder, assertClean } from '../e2e/helpers/request-recorder.js';
import { downloadResultPdf, getPdfPageCount } from './helpers/pdf-helper.js';

test.describe('A1: 6 real HEICs -> Convert -> Downloaded 6-Page PDF', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('converts 6 real HEIC files to PDF and verifies page count and clean state', async ({ page, browserName }) => {
    test.setTimeout(180000);
    const fileCount = 6;
    const files = getRealHeicFiles(fileCount, `a1_${browserName}`);
    const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), `a1-dl-${browserName}-`));

    const recorder = createRequestRecorder(page);
    await page.goto('/heic-to-pdf');

    // Verify page rendered API uploader
    const fileInput = page.locator('input[type="file"]').first();
    await fileInput.setInputFiles(files);

    // Wait for all 6 files to be uploaded and stored
    await expect(page.locator(':has-text("6 Files")').first()).toBeVisible({ timeout: 60000 });
    await expect(page.locator('[data-id] >> text=Uploaded')).toHaveCount(fileCount, { timeout: 60000 });

    // Wait for Convert button to be enabled
    const convertBtn = page.locator('button:has-text("Convert HEIC to PDF"), button:has-text("تحويل HEIC إلى PDF")').first();
    await expect(convertBtn).toBeEnabled({ timeout: 30000 });

    // Click Convert
    await convertBtn.click();

    // Wait for completion (download link available)
    await expect(page.locator('a[href*="/download/"]').first()).toBeVisible({ timeout: 120000 });

    // Download PDF and assert exactly 6 pages
    const downloadedPdf = await downloadResultPdf(page, tempDir);
    const pages = getPdfPageCount(downloadedPdf);
    expect(pages, `Expected downloaded PDF to have 6 pages, found ${pages}`).toBe(6);

    // Assert no element contains "stalled"
    const bodyText = await page.locator('body').innerText();
    expect(bodyText.toLowerCase()).not.toContain('stalled');

    // Assert stats & clean state
    const sessionId = await page.evaluate(() => window.__uploadQueue?.sessionId);
    const stats = await assertClean(page, sessionId, { expectedStored: fileCount, allowConsumed: true });

    expect(stats.sendStalls).toBe(0);
    expect(stats.awaitTimeouts).toBe(0);
    expect(stats.aborts).toBe(0);
    expect(recorder.retryCount()).toBe(0);

    fs.rmSync(tempDir, { recursive: true, force: true });
  });
});
