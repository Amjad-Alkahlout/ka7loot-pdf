import { test, expect } from '@playwright/test';
import { execSync } from 'node:child_process';
import os from 'node:os';
import { getRealHeicFiles, cleanupTempFiles } from '../e2e/helpers/fixtures.js';
import { createRequestRecorder, assertClean } from '../e2e/helpers/request-recorder.js';
import { downloadResultPdf, getPdfPageCount } from './helpers/pdf-helper.js';

function getLatestJobStatus() {
  const output = execSync(
    'php -r "require_once \'vendor/autoload.php\';$app=require_once \'bootstrap/app.php\';$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); echo App\\Models\\FileJob::latest()->first()?->status?->value ?? \'\';"',
    {
      env: {
        ...process.env,
        DB_DATABASE: 'pdf_upload_scratch',
      },
    }
  ).toString().trim();
  return output;
}

test.describe('B7: Reload during processing -> Restores polling, spinner, and shows result', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('reloads page while conversion job is processing, restores spinner, download link appears within 90s', async ({ browser }) => {
    test.setTimeout(150000);
    const context = await browser.newContext();
    const page = await context.newPage();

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

    const fileCount = 6;
    const files = getRealHeicFiles(fileCount, 'b7_reload');
    const recorder = createRequestRecorder(page);

    await page.goto('/heic-to-pdf');

    // Select files
    const fileInput = page.locator('input[type="file"]').first();
    await fileInput.setInputFiles(files);

    // Wait for all files to be stored
    await page.waitForFunction(() => {
      const q = window.__uploadQueue;
      return q && q.items.length === 6 && q.items.every((i) => i.state === 'stored');
    }, { timeout: 60000 });

    const convertBtn = page.locator('button:has-text("Convert HEIC to PDF"), button:has-text("تحويل HEIC إلى PDF")').first();
    await expect(convertBtn).toBeEnabled({ timeout: 15000 });

    const sessionId = await page.evaluate(() => window.__uploadQueue?.sessionId);

    // Click Convert
    await convertBtn.click();

    // Verify processing state started
    await expect(page.locator('div[wire\\:key="step-processing"]')).toBeVisible({ timeout: 15000 });
    console.log('[B7] Job is in processing state. Triggering page reload...');

    // Reload the page during processing
    await page.reload();

    // Immediately after reload, verify visible spinner is present
    const spinner = page.locator('.animate-spin');
    await expect(spinner).toBeVisible({ timeout: 15000 });
    console.log('[B7] Confirmed: visible spinner is restored after reload.');

    // Within 90 s of the reload, the download link appears (or a failed message)
    const downloadLink = page.locator('a[href*="/download/"]');
    const failMessage = page.locator('text=failed');
    await expect(downloadLink.or(failMessage)).toBeVisible({ timeout: 90000 });

    await expect(downloadLink).toBeVisible();
    console.log('[B7] Confirmed: download link appeared within 90s.');

    // Verify PDF page count
    const pdfPath = await downloadResultPdf(page, os.tmpdir());
    const pageCount = getPdfPageCount(pdfPath);
    expect(pageCount).toBe(6);

    // Assert no element contains "stalled"
    const bodyText = await page.locator('body').innerText();
    expect(bodyText.toLowerCase()).not.toContain('stalled');

    const stats = await assertClean(page, sessionId, { expectedStored: fileCount, allowConsumed: true });
    if (stats) {
      expect(stats.sendStalls).toBe(0);
      expect(stats.awaitTimeouts).toBe(0);
    }

    await context.close();
  });

  test('job finishes WHILE page is reloading: page shows result directly', async ({ browser }) => {
    test.setTimeout(150000);
    const context = await browser.newContext();
    const page = await context.newPage();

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
    const files = getRealHeicFiles(fileCount, 'b7_finish_reload');
    const recorder = createRequestRecorder(page);

    await page.goto('/heic-to-pdf');

    // Select files
    const fileInput = page.locator('input[type="file"]').first();
    await fileInput.setInputFiles(files);

    // Wait for all files to be stored
    await page.waitForFunction(() => {
      const q = window.__uploadQueue;
      return q && q.items.length === 3 && q.items.every((i) => i.state === 'stored');
    }, { timeout: 60000 });

    const convertBtn = page.locator('button:has-text("Convert HEIC to PDF"), button:has-text("تحويل HEIC إلى PDF")').first();
    await expect(convertBtn).toBeEnabled({ timeout: 15000 });

    const sessionId = await page.evaluate(() => window.__uploadQueue?.sessionId);

    // Click Convert
    await convertBtn.click();

    // Wait until the job finishes in the background queue worker
    console.log('[B7] Waiting for background worker to complete the job before reloading...');
    const startTime = Date.now();
    let status = '';
    while (Date.now() - startTime < 60000) {
      status = getLatestJobStatus();
      if (status === 'completed' || status === 'failed') break;
      await page.waitForTimeout(500);
    }
    expect(status).toBe('completed');
    console.log('[B7] Job completed in background. Now triggering page reload...');

    // Now reload the page: the job finished WHILE the user reloaded
    await page.reload();
    await page.waitForLoadState('networkidle');

    // Page must show the result with download link
    const downloadLink = page.locator('a[href*="/download/"]');
    await expect(downloadLink).toBeVisible({ timeout: 15000 });
    console.log('[B7] Confirmed: reloaded page shows the result directly.');

    // Verify PDF page count
    const pdfPath = await downloadResultPdf(page, os.tmpdir());
    const pageCount = getPdfPageCount(pdfPath);
    expect(pageCount).toBe(3);

    // Assert no element contains "stalled"
    const bodyText = await page.locator('body').innerText();
    expect(bodyText.toLowerCase()).not.toContain('stalled');

    const stats = await assertClean(page, sessionId, { expectedStored: fileCount, allowConsumed: true });
    if (stats) {
      expect(stats.sendStalls).toBe(0);
      expect(stats.awaitTimeouts).toBe(0);
    }

    await context.close();
  });
});
