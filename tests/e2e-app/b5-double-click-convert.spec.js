import { test, expect } from '@playwright/test';
import { execSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import os from 'node:os';
import { getRealHeicFiles, cleanupTempFiles } from '../e2e/helpers/fixtures.js';
import { createRequestRecorder, assertClean } from '../e2e/helpers/request-recorder.js';
import { downloadResultPdf, getPdfPageCount } from './helpers/pdf-helper.js';

function getFileJobCount() {
  const output = execSync(
    'php -r "require_once \'vendor/autoload.php\';$app=require_once \'bootstrap/app.php\';$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); echo App\\Models\\FileJob::count();"',
    {
      env: {
        ...process.env,
        DB_DATABASE: 'pdf_upload_scratch',
      },
    }
  ).toString().trim();
  return parseInt(output, 10);
}

test.describe('B5: Double-click Convert -> Exactly ONE FileJob created', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('double clicking Convert creates exactly ONE FileJob in database and produces valid PDF', async ({ page }) => {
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
    const files = getRealHeicFiles(fileCount, 'b5_dbl');
    const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'b5-dl-'));
    const recorder = createRequestRecorder(page);

    await page.goto('/heic-to-pdf');

    // Select files
    const fileInput = page.locator('input[type="file"]').first();
    await fileInput.setInputFiles(files);

    // Wait for all files to be uploaded and stored
    await expect(page.locator('[data-id] >> text=Uploaded')).toHaveCount(fileCount, { timeout: 60000 });

    const convertBtn = page.locator('button:has-text("Convert HEIC to PDF"), button:has-text("تحويل HEIC إلى PDF")').first();
    await expect(convertBtn).toBeEnabled({ timeout: 15000 });

    const initialFileJobs = getFileJobCount();
    console.log(`[B5] FileJob count before double click: ${initialFileJobs}`);

    // Perform rapid double-click
    await convertBtn.dblclick();

    // Wait for completion
    const downloadLink = page.locator('a[href*="/download/"]').first();
    await expect(downloadLink).toBeVisible({ timeout: 60000 });

    const finalFileJobs = getFileJobCount();
    console.log(`[B5] FileJob count after completion: ${finalFileJobs}`);

    const newJobsCreated = finalFileJobs - initialFileJobs;
    expect(newJobsCreated, `Expected exactly 1 FileJob created, but created ${newJobsCreated}`).toBe(1);

    // Assert download is valid 3-page PDF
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
