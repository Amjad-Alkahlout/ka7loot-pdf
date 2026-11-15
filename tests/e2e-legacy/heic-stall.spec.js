import { test, expect } from '@playwright/test';
import { getRealHeicFiles, cleanupTempFiles } from '../e2e/helpers/fixtures.js';

test.describe('Legacy Livewire HEIC Upload Flow', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  async function runLegacyUploadTest(browser, runNumber, fileCount) {
    const context = await browser.newContext();
    const page = await context.newPage();

    const consoleLogs = [];
    page.on('console', (msg) => {
      consoleLogs.push(`[${msg.type()}] ${msg.text()}`);
    });

    const networkRequests = [];
    page.on('request', (req) => {
      const url = req.url();
      if (url.includes('livewire') || url.includes('heic')) {
        networkRequests.push({
          type: 'request',
          method: req.method(),
          url,
          postData: req.postData(),
          timestamp: Date.now(),
        });
      }
    });

    page.on('response', (res) => {
      const url = res.url();
      if (url.includes('livewire') || url.includes('heic')) {
        networkRequests.push({
          type: 'response',
          method: res.request().method(),
          url,
          status: res.status(),
          timestamp: Date.now(),
        });
      }
    });

    const files = getRealHeicFiles(fileCount, `real_leg_${runNumber}_${fileCount}`);

    const startTime = Date.now();
    await page.goto('/heic-to-pdf');

    const fileInput = page.locator('input[type="file"]');
    await fileInput.setInputFiles(files);

    // Monitor for completion, error, or stall
    let outcome = 'unknown';
    let errorText = 'none';
    let filesDropped = 'no';
    let durationSec = 0;

    const timeoutMs = 60000;
    const checkIntervalMs = 500;
    const deadline = Date.now() + timeoutMs;

    while (Date.now() < deadline) {
      const galleryItems = await page.locator('[wire\\:key^="heic-file-item-"]').count();
      const errLocator = page.locator('[x-text="errorMessage"], .text-rose-900, .text-rose-800, .text-rose-700');
      const hasError = await errLocator.count() > 0;
      let visibleErrText = '';
      if (hasError) {
        for (let i = 0; i < await errLocator.count(); i++) {
          const t = (await errLocator.nth(i).textContent() || '').trim();
          if (t && !t.includes('CSRF') && !visibleErrText) {
            visibleErrText = t;
          }
        }
      }

      if (galleryItems === fileCount) {
        outcome = 'success';
        durationSec = ((Date.now() - startTime) / 1000).toFixed(2);
        break;
      }

      if (visibleErrText) {
        const itemErrors = await page.locator('ul.ps-8 li, .text-rose-800 li, .text-rose-700').allTextContents();
        const detail = itemErrors.length > 0 ? itemErrors.join('; ') : visibleErrText;
        outcome = detail.toLowerCase().includes('time') || detail.toLowerCase().includes('stall') ? 'stalled' : 'errored';
        errorText = detail;
        durationSec = ((Date.now() - startTime) / 1000).toFixed(2);
        filesDropped = galleryItems === 0 ? 'yes' : 'no';
        break;
      }

      await page.waitForTimeout(checkIntervalMs);
    }

    if (outcome === 'unknown') {
      outcome = 'stalled';
      durationSec = ((Date.now() - startTime) / 1000).toFixed(2);
      const galleryItems = await page.locator('[wire\\:key^="heic-file-item-"]').count();
      filesDropped = galleryItems === 0 ? 'yes' : 'no';
      errorText = 'Timeout reached without completion or explicit error';
    }

    const result = {
      runNumber,
      fileCount,
      outcome,
      durationSec,
      errorText,
      filesDropped,
      networkRequests,
      consoleLogs,
    };

    console.log(
      `[Legacy Run ${runNumber}] files=${fileCount} | outcome=${outcome} | duration=${durationSec}s | error="${errorText}" | dropped=${filesDropped}`
    );

    if (outcome !== 'success') {
      console.log('--- Stalled/Errored Diagnostics ---');
      console.log('Console logs:', consoleLogs.slice(-10));
      console.log('Network summary:', networkRequests.map((r) => `${r.type} ${r.method} ${r.url} -> ${r.status || ''}`));
    }

    await context.close();
    return result;
  }

  for (let i = 1; i <= 5; i++) {
    test(`Run ${i} (36 real HEICs)`, async ({ browser }) => {
      test.setTimeout(90000);
      const res = await runLegacyUploadTest(browser, i, 36);
      expect(res.outcome).toBeDefined();
    });
  }

  for (let i = 6; i <= 10; i++) {
    test(`Run ${i} (6 real HEICs)`, async ({ browser }) => {
      test.setTimeout(60000);
      const res = await runLegacyUploadTest(browser, i, 6);
      expect(res.outcome).toBeDefined();
    });
  }
});
