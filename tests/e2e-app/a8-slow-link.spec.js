import { test, expect } from '@playwright/test';
import os from 'node:os';
import fs from 'node:fs';
import path from 'node:path';
import { getRealHeicFiles, cleanupTempFiles } from '../e2e/helpers/fixtures.js';
import { createRequestRecorder, assertClean } from '../e2e/helpers/request-recorder.js';
import { downloadResultPdf, getPdfPageCount } from './helpers/pdf-helper.js';

test.describe('A8: Slow Link (Chromium CDP 500 KB/s) with 6 Files -> No Error, Convert OK', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('uploads 6 files over 500 KB/s constrained link without stalling and converts successfully', async ({ page, browserName }) => {
    test.setTimeout(300000);

    // Apply CDP throttling if supported (Chromium)
    if (browserName === 'chromium') {
      const client = await page.context().newCDPSession(page);
      await client.send('Network.emulateNetworkConditions', {
        offline: false,
        latency: 30,
        downloadThroughput: 500 * 1024,
        uploadThroughput: 500 * 1024,
      });
    }

    const fileCount = 6;
    const files = getRealHeicFiles(fileCount, 'a8_slow');
    const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'a8-dl-'));

    createRequestRecorder(page);
    await page.goto('/heic-to-pdf');

    await page.locator('input[type="file"]').first().setInputFiles(files);
    await expect(page.locator(':has-text("6 Files")').first()).toBeVisible({ timeout: 60000 });
    await expect(page.locator('[data-id] >> text=Uploaded')).toHaveCount(6, { timeout: 180000 });

    const convertBtn = page.locator('button:has-text("Convert HEIC to PDF"), button:has-text("تحويل HEIC إلى PDF")').first();
    await expect(convertBtn).toBeEnabled({ timeout: 30000 });
    await convertBtn.click();

    await expect(page.locator('a[href*="/download/"]').first()).toBeVisible({ timeout: 120000 });

    const downloadedPdf = await downloadResultPdf(page, tempDir);
    const pages = getPdfPageCount(downloadedPdf);
    expect(pages, `Expected downloaded PDF to have 6 pages, found ${pages}`).toBe(6);

    const bodyText = await page.locator('body').innerText();
    expect(bodyText.toLowerCase()).not.toContain('stalled');

    const sessionId = await page.evaluate(() => window.__uploadQueue?.sessionId);
    const stats = await assertClean(page, sessionId, { expectedStored: fileCount, allowConsumed: true });

    expect(stats.sendStalls).toBe(0);
    expect(stats.awaitTimeouts).toBe(0);

    fs.rmSync(tempDir, { recursive: true, force: true });
  });
});
