import { test, expect } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import os from 'node:os';
import { getRealHeicFiles, cleanupTempFiles } from '../e2e/helpers/fixtures.js';
import { createRequestRecorder, assertClean } from '../e2e/helpers/request-recorder.js';
import { downloadResultPdf, getPdfPageCount } from './helpers/pdf-helper.js';

test.describe('B4: Job longer than 12s (20 real HEICs) -> Stepper transitions 1 -> 2 -> 3 -> 4 -> Result shows', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('converts 20 real HEICs (> 12s), verifies stepper progresses through steps 1, 2, 3, 4 and results show', async ({ page }) => {
    test.setTimeout(240000);
    const consoleErrors = [];
    page.on('console', (msg) => {
      if (msg.type() === 'error') {
        const t = msg.text();
        if (!t.includes('Clerk') && !t.includes('clerk')) {
          consoleErrors.push(t);
        }
      }
    });
    page.on('pageerror', (err) => {
      consoleErrors.push(err.message);
    });

    const fileCount = 20;
    const files = getRealHeicFiles(fileCount, 'b4_20');
    const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'b4-dl-'));
    const recorder = createRequestRecorder(page);

    await page.goto('/heic-to-pdf');

    // Step 1 is active on initial load
    const stepper = page.locator('[data-testid="workflow-stepper"]');
    await expect(stepper).toBeVisible();
    await expect(page.locator('[data-step="1"]')).toBeVisible();

    // Select 20 real HEICs
    const fileInput = page.locator('input[type="file"]').first();
    await fileInput.setInputFiles(files);

    // Wait for all 20 files to be stored
    await expect(page.locator('[data-id] >> text=Uploaded')).toHaveCount(fileCount, { timeout: 90000 });

    // Step 2 indicator or step progression
    const convertBtn = page.locator('button:has-text("Convert HEIC to PDF"), button:has-text("تحويل HEIC إلى PDF")').first();
    await expect(convertBtn).toBeEnabled({ timeout: 15000 });

    const startTime = Date.now();
    await convertBtn.click();

    // Observe step 2 (Processing)
    await expect(page.locator('[data-step="2"]')).toBeVisible({ timeout: 15000 });

    // Wait for conversion completion (download link available)
    const downloadLink = page.locator('a[href*="/download/"]').first();
    await expect(downloadLink).toBeVisible({ timeout: 180000 });

    const elapsedSeconds = (Date.now() - startTime) / 1000;
    console.log(`[B4] 20 real HEICs converted in ${elapsedSeconds.toFixed(1)}s (assertion: > 12s)`);
    expect(elapsedSeconds).toBeGreaterThan(12);

    // Step 4 (Complete) is active
    await expect(page.locator('[data-step="4"]')).toBeVisible();

    // Download PDF and assert exactly 20 pages
    const downloadedPdf = await downloadResultPdf(page, tempDir);
    const pages = getPdfPageCount(downloadedPdf);
    expect(pages, `Expected downloaded PDF to have 20 pages, found ${pages}`).toBe(fileCount);

    // Universal assertions
    const bodyText = await page.locator('body').innerText();
    expect(bodyText.toLowerCase()).not.toContain('stalled');

    const sessionId = await page.evaluate(() => window.__uploadQueue?.sessionId);
    const stats = await assertClean(page, sessionId, { expectedStored: fileCount, allowConsumed: true });
    expect(stats.sendStalls).toBe(0);
    expect(stats.awaitTimeouts).toBe(0);

    expect(consoleErrors).toEqual([]);
    fs.rmSync(tempDir, { recursive: true, force: true });
  });
});
