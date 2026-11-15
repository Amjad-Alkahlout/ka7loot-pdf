import { test, expect } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import os from 'node:os';
import { spawn } from 'node:child_process';
import { getRealHeicFiles, cleanupTempFiles } from './helpers/fixtures.js';
import { createRequestRecorder, assertClean } from './helpers/request-recorder.js';

const PID_FILE = path.join(os.tmpdir(), 'playwright-e2e-pids.json');

test.describe('R12: Thumbnail Queue Stop', () => {
  let restartedWorkerPid = null;

  test.afterEach(() => {
    cleanupTempFiles();
  });

  test.afterAll(() => {
    if (restartedWorkerPid) {
      try {
        process.kill(restartedWorkerPid);
      } catch (e) {}
    }
  });

  test('stops thumbnail polling after stall timeout when worker is dead without breaking stored state', async ({ page }) => {
    test.setTimeout(120000);
    // 1. Kill the dev queue worker process
    if (fs.existsSync(PID_FILE)) {
      try {
        const pids = JSON.parse(fs.readFileSync(PID_FILE, 'utf8'));
        if (pids.workerPid) {
          try {
            process.kill(pids.workerPid);
            console.log(`[R12] Killed worker process PID: ${pids.workerPid}`);
          } catch (e) {}
        }
      } catch (e) {}
    }

    const files = getRealHeicFiles(6, 'r12_stall');
    const recorder = createRequestRecorder(page);

    // Navigate with thumbnailStallSeconds=8
    await page.goto('/dev/upload-harness?tool=heic_to_pdf&concurrency=2&thumbnailStallSeconds=8');

    const fileInput = page.locator('[data-testid="file-input"]');
    await fileInput.setInputFiles(files);

    // Files must reach stored state
    await expect(page.locator('[data-testid="stored-count"]')).toHaveText('6', { timeout: 30000 });

    // Wait for thumbnails_idle event to be emitted
    await expect.poll(async () => {
      return await page.evaluate(() => {
        return (window.__events || []).some((e) => e.type === 'thumbnails_idle');
      });
    }, { timeout: 25000, intervals: [500] }).toBe(true);

    console.log('[R12] thumbnails_idle emitted. Monitoring GET requests for 10 seconds...');

    // Count manifest GETs after idle was emitted
    const getCountBeforeWait = recorder.manifestGetCount();
    await page.waitForTimeout(10000);
    const getCountAfterWait = recorder.manifestGetCount();

    // Exactly 0 manifest GET requests after polling stops
    expect(getCountAfterWait - getCountBeforeWait).toBe(0);

    // Files remain stored
    await expect(page.locator('[data-testid="stored-count"]')).toHaveText('6');

    // UI shows placeholder, not broken image
    const thumbImgs = page.locator('[data-testid="item-thumb"]');
    expect(await thumbImgs.count()).toBe(0);

    const sessionId = await page.locator('[data-testid="session-id"]').textContent();
    await assertClean(page, sessionId, { expectedStored: 6 });

    // Restart worker for any subsequent runs
    const workerProc = spawn('php', ['artisan', 'queue:work', '--queue=default,thumbnails', '--tries=2', '--max-time=3600'], {
      env: {
        ...process.env,
        DB_DATABASE: 'pdf_upload_scratch',
        UPLOADS_HARNESS: 'true',
      },
      stdio: 'ignore',
    });
    restartedWorkerPid = workerProc.pid;
    if (fs.existsSync(PID_FILE)) {
      const pids = JSON.parse(fs.readFileSync(PID_FILE, 'utf8'));
      pids.workerPid = restartedWorkerPid;
      fs.writeFileSync(PID_FILE, JSON.stringify(pids));
    }
  });
});
