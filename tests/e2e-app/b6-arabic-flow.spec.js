import { test, expect } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import os from 'node:os';
import { getRealHeicFiles, cleanupTempFiles } from '../e2e/helpers/fixtures.js';
import { createRequestRecorder, assertClean } from '../e2e/helpers/request-recorder.js';
import { downloadResultPdf, getPdfPageCount } from './helpers/pdf-helper.js';

test.describe('B6: Arabic locale, 3 files, full flow -> No raw keys, screenshot', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('converts 3 real HEICs in Arabic locale (/ar), verifies no raw translation keys, takes screenshot', async ({ page }) => {
    test.setTimeout(120000);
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

    const fileCount = 3;
    const files = getRealHeicFiles(fileCount, 'b6_ar');
    const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'b6-dl-'));
    const recorder = createRequestRecorder(page);

    // Switch to Arabic locale via /lang/ar
    await page.goto('/heic-to-pdf');
    await page.goto('/lang/ar');
    await page.goto('/heic-to-pdf');

    // Assert RTL layout and Arabic lang
    const htmlDir = await page.locator('html').getAttribute('dir');
    expect(htmlDir).toBe('rtl');
    const htmlLang = await page.locator('html').getAttribute('lang');
    expect(htmlLang).toBe('ar');

    // Function to check body text for raw translation keys
    async function assertNoRawTranslationKeys() {
      const text = await page.locator('body').innerText();
      const rawMatches = text.match(/\b(ui|tools|messages)\.[a-z0-9_]+\b/gi) || [];
      expect(rawMatches, `Found raw translation keys: ${JSON.stringify(rawMatches)}`).toEqual([]);
    }

    await assertNoRawTranslationKeys();

    // Select files
    const fileInput = page.locator('input[type="file"]').first();
    await fileInput.setInputFiles(files);

    // Wait for files to be stored
    await page.waitForFunction(() => {
      const q = window.__uploadQueue;
      return q && q.items.length === 3 && q.items.every((i) => i.state === 'stored');
    }, { timeout: 60000 });

    await expect(page.locator('[data-id]:has-text("تم الرفع")')).toHaveCount(fileCount);

    await assertNoRawTranslationKeys();

    // Convert button in Arabic
    const convertBtn = page.locator('button:has-text("تحويل HEIC إلى PDF")').first();
    await expect(convertBtn).toBeEnabled({ timeout: 15000 });
    await convertBtn.click();

    // Wait for download link
    const downloadLink = page.locator('a[href*="/download/"]').first();
    await expect(downloadLink).toBeVisible({ timeout: 60000 });

    await assertNoRawTranslationKeys();

    // Capture screenshot of completed Arabic flow
    const screenshotsDir = path.join(process.cwd(), 'tests', 'screenshots');
    if (!fs.existsSync(screenshotsDir)) {
      fs.mkdirSync(screenshotsDir, { recursive: true });
    }
    const screenshotPath = path.join(screenshotsDir, 'b6-arabic-full-flow.png');
    await page.screenshot({ path: screenshotPath, fullPage: true });
    console.log(`[B6] Captured Arabic screenshot to: ${screenshotPath}`);
    expect(fs.existsSync(screenshotPath)).toBe(true);

    // Download PDF and verify 3 pages
    const downloadedPdf = await downloadResultPdf(page, tempDir);
    const pages = getPdfPageCount(downloadedPdf);
    expect(pages, `Expected downloaded PDF to have 3 pages, found ${pages}`).toBe(fileCount);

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
