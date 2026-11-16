import { test, expect } from '@playwright/test';
import os from 'node:os';
import fs from 'node:fs';
import path from 'node:path';
import { createRequestRecorder, assertClean } from '../e2e/helpers/request-recorder.js';
import { downloadResultPdf, getPdfPageCount, generateSizedPdfs } from './helpers/pdf-helper.js';
import { monitorErrors, assertNoStalled } from './helpers/scenario-helper.js';

test.describe('M7: Slow Link (Chromium CDP 500 KB/s) with Merge PDF -> No Error, Merge OK', () => {
  test('uploads 4 PDFs over 500 KB/s constrained link without stalling and merges successfully', async ({ page, browserName }) => {
    test.setTimeout(300000);
    const monitor = monitorErrors(page);

    if (browserName === 'chromium') {
      const client = await page.context().newCDPSession(page);
      await client.send('Network.emulateNetworkConditions', {
        offline: false,
        latency: 30,
        downloadThroughput: 500 * 1024,
        uploadThroughput: 500 * 1024,
      });
    }

    const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'm7-work-'));
    const sizedPdfs = generateSizedPdfs(tempDir, 4, 'm7_slow');
    const files = sizedPdfs.map((p) => p.path);
    const dlDir = fs.mkdtempSync(path.join(os.tmpdir(), 'm7-dl-'));

    createRequestRecorder(page);
    await page.goto('/merge-pdf');

    await page.locator('input[type="file"]').first().setInputFiles(files);
    await expect(page.locator(':has-text("4 Files")').first()).toBeVisible({ timeout: 60000 });
    await expect(page.locator('[data-id] >> text=Uploaded')).toHaveCount(4, { timeout: 180000 });

    const mergeBtn = page.locator('button:has-text("Merge PDFs"), button:has-text("دمج ملفات PDF")').first();
    await expect(mergeBtn).toBeEnabled({ timeout: 30000 });
    await mergeBtn.click();

    await expect(page.locator('a[href*="/download/"]').first()).toBeVisible({ timeout: 120000 });
    const downloadedPdf = await downloadResultPdf(page, dlDir);
    const pages = getPdfPageCount(downloadedPdf);
    expect(pages, `Expected downloaded PDF to have 4 pages, found ${pages}`).toBe(4);

    await assertNoStalled(page);

    const sessionId = await page.evaluate(() => window.__uploadQueue?.sessionId);
    const stats = await assertClean(page, sessionId, { expectedStored: 4, allowConsumed: true });

    expect(stats.sendStalls).toBe(0);
    expect(stats.awaitTimeouts).toBe(0);

    monitor.assertZeroErrors();

    fs.rmSync(tempDir, { recursive: true, force: true });
    fs.rmSync(dlDir, { recursive: true, force: true });
  });
});
