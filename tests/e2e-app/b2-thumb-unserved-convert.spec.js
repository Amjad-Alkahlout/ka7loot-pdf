import { test, expect } from '@playwright/test';
import { spawn, execSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import os from 'node:os';
import { getRealHeicFiles, cleanupTempFiles } from '../e2e/helpers/fixtures.js';
import { createRequestRecorder, assertClean } from '../e2e/helpers/request-recorder.js';
import { downloadResultPdf, getPdfPageCount } from './helpers/pdf-helper.js';

const PID_FILE = path.join(os.tmpdir(), 'playwright-e2e-pids.json');

test.describe('B2: Thumbnail queue NOT served (default worker only) -> Static placeholders -> Convert 9 HEICs -> PDF within 90s', () => {
  let defaultOnlyWorker = null;

  test.beforeEach(async () => {
    // Stop the global default,thumbnails worker
    if (fs.existsSync(PID_FILE)) {
      try {
        const pids = JSON.parse(fs.readFileSync(PID_FILE, 'utf8'));
        if (pids.workerPid) {
          try {
            execSync(`taskkill /F /PID ${pids.workerPid}`, { stdio: 'ignore' });
          } catch (e) {}
        }
      } catch (e) {}
    }

    // Start worker for default queue ONLY
    defaultOnlyWorker = spawn('php', ['artisan', 'queue:work', '--queue=default', '--tries=2', '--max-time=3600'], {
      env: {
        ...process.env,
        DB_DATABASE: 'pdf_upload_scratch',
        UPLOADS_HARNESS: 'true',
      },
      stdio: 'ignore',
    });
  });

  test.afterEach(async () => {
    // Kill default-only worker
    if (defaultOnlyWorker && defaultOnlyWorker.pid) {
      try {
        execSync(`taskkill /F /PID ${defaultOnlyWorker.pid}`, { stdio: 'ignore' });
      } catch (e) {}
    }

    // Restart global default,thumbnails worker
    const restoredWorker = spawn('php', ['artisan', 'queue:work', '--queue=default,thumbnails', '--tries=2', '--max-time=3600'], {
      env: {
        ...process.env,
        DB_DATABASE: 'pdf_upload_scratch',
        UPLOADS_HARNESS: 'true',
      },
      stdio: 'ignore',
    });

    if (fs.existsSync(PID_FILE)) {
      try {
        const pids = JSON.parse(fs.readFileSync(PID_FILE, 'utf8'));
        pids.workerPid = restoredWorker.pid;
        fs.writeFileSync(PID_FILE, JSON.stringify(pids));
      } catch (e) {}
    }

    cleanupTempFiles();
  });

  test('uploads 9 real HEICs without thumbnail worker, waits for static placeholders, converts within 90s', async ({ page }) => {
    test.setTimeout(180000);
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

    const fileCount = 9;
    const files = getRealHeicFiles(fileCount, 'b2_9');
    const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'b2-dl-'));
    const recorder = createRequestRecorder(page);

    await page.goto('/heic-to-pdf');

    // Select 9 real HEICs
    const fileInput = page.locator('input[type="file"]').first();
    await fileInput.setInputFiles(files);

    // Wait for all 9 files to be uploaded and stored
    await expect(page.locator(':has-text("9 Files")').first()).toBeVisible({ timeout: 60000 });
    await expect(page.locator('[data-id] >> text=Uploaded')).toHaveCount(fileCount, { timeout: 60000 });

    // Wait for poller to give up (thumbnails_idle) and placeholders to become static (no pulsing skeletons)
    // In our implementation, pollTimeoutSeconds is 45s
    await page.waitForFunction(() => {
      const q = window.__uploadQueue;
      return q && q.items.length === 9 && !q.items.some((i) => i.state !== 'stored');
    });

    // Wait for thumbnailsIdle to become true or pulsing skeleton to disappear
    await expect(page.locator('.animate-pulse')).toHaveCount(0, { timeout: 60000 });

    // Assert placeholders are static (contain SVG icon)
    const placeholders = page.locator('[data-id] svg');
    expect(await placeholders.count()).toBeGreaterThanOrEqual(fileCount);

    // Click Convert immediately
    const convertBtn = page.locator('button:has-text("Convert HEIC to PDF"), button:has-text("تحويل HEIC إلى PDF")').first();
    await expect(convertBtn).toBeEnabled({ timeout: 15000 });
    const convertStartTime = Date.now();
    await convertBtn.click();

    // Result with downloadable PDF appears within 90s
    const downloadLink = page.locator('a[href*="/download/"]').first();
    await expect(downloadLink).toBeVisible({ timeout: 90000 });
    const convertDuration = (Date.now() - convertStartTime) / 1000;
    console.log(`[B2] Conversion completed in ${convertDuration.toFixed(1)}s (limit: 90s)`);
    expect(convertDuration).toBeLessThan(90);

    // Assert stepper reaches the last step
    const stepper = page.locator('[data-testid="workflow-stepper"]');
    await expect(stepper).toBeVisible();
    const lastStep = page.locator('[data-step="4"]');
    await expect(lastStep).toBeVisible();

    // Download PDF and assert exactly 9 pages
    const downloadedPdf = await downloadResultPdf(page, tempDir);
    const pages = getPdfPageCount(downloadedPdf);
    expect(pages, `Expected downloaded PDF to have 9 pages, found ${pages}`).toBe(9);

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
