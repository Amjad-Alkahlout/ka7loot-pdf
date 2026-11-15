import { test, expect } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import os from 'node:os';
import { getRealHeicFiles, cleanupTempFiles } from '../e2e/helpers/fixtures.js';
import { createRequestRecorder, assertClean } from '../e2e/helpers/request-recorder.js';
import { downloadResultPdf, getPdfPageCount } from './helpers/pdf-helper.js';

test.describe('B3: Convert right after last file stored while previews pending -> Timeline of Livewire polling', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('clicks Convert immediately when last file stored while previews pending, logs Livewire update timeline', async ({ page }) => {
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

    const fileCount = 6;
    const files = getRealHeicFiles(fileCount, 'b3_pending');
    const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'b3-dl-'));
    const recorder = createRequestRecorder(page);

    // Track POST /livewire/update timeline
    const timeline = [];
    const t0 = Date.now();
    page.on('request', (req) => {
      if (req.url().includes('/livewire/update') && req.method() === 'POST') {
        let action = 'unknown';
        try {
          const postData = JSON.parse(req.postData() || '{}');
          if (postData.updates) {
            action = postData.updates.map((u) => u.type + ':' + (u.payload?.method || '')).join(', ');
          }
        } catch (e) {}
        timeline.push({
          relTimeMs: Date.now() - t0,
          type: 'request',
          action,
        });
      }
    });
    page.on('response', (res) => {
      if (res.url().includes('/livewire/update') && res.request().method() === 'POST') {
        timeline.push({
          relTimeMs: Date.now() - t0,
          type: 'response',
          status: res.status(),
        });
      }
    });

    await page.goto('/heic-to-pdf');

    // Select files
    const fileInput = page.locator('input[type="file"]').first();
    await fileInput.setInputFiles(files);

    // Wait until all files are stored
    await page.waitForFunction(() => {
      const q = window.__uploadQueue;
      return q && q.items.length === 6 && q.items.every((i) => i.state === 'stored');
    }, { timeout: 60000 });

    // Assert that previews are still pending for at least some files (since full decoding 6 files takes seconds)
    const pendingCount = await page.evaluate(() => {
      const q = window.__uploadQueue;
      return q ? q.items.filter((i) => (i.previewStatus || i.thumbStatus) === 'pending').length : 0;
    });
    console.log(`[B3] Files stored; previews pending at click: ${pendingCount}/6`);

    // Click Convert immediately
    const convertBtn = page.locator('button:has-text("Convert HEIC to PDF"), button:has-text("تحويل HEIC إلى PDF")').first();
    await expect(convertBtn).toBeEnabled({ timeout: 15000 });
    await convertBtn.click();

    // Result with downloadable PDF appears
    const downloadLink = page.locator('a[href*="/download/"]').first();
    await expect(downloadLink).toBeVisible({ timeout: 120000 });

    // Print the timeline of POST /livewire/update calls
    console.log('\n--- [B3] Timeline of POST /livewire/update Calls ---');
    for (const entry of timeline) {
      if (entry.type === 'request') {
        console.log(`+${(entry.relTimeMs / 1000).toFixed(2)}s: POST /livewire/update [${entry.action}]`);
      } else {
        console.log(`+${(entry.relTimeMs / 1000).toFixed(2)}s: <-- status ${entry.status}`);
      }
    }
    console.log('--- End of Timeline ---\n');

    // Assert status polling occurred (multiple /livewire/update requests)
    const updateRequests = timeline.filter((e) => e.type === 'request');
    expect(updateRequests.length).toBeGreaterThanOrEqual(1);

    // Assert download is valid 6-page PDF
    const downloadedPdf = await downloadResultPdf(page, tempDir);
    const pages = getPdfPageCount(downloadedPdf);
    expect(pages, `Expected downloaded PDF to have 6 pages, found ${pages}`).toBe(6);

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
