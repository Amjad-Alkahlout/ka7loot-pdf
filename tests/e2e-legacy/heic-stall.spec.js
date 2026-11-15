import { test, expect } from '@playwright/test';
import path from 'node:path';
import { getRealHeicFiles, cleanupTempFiles } from '../e2e/helpers/fixtures.js';

test.describe('Legacy Livewire HEIC Upload Flow: 10 Reproduction Runs', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  const allRunResults = [];

  async function executeLegacyRun(browser, runNumber, fileCount) {
    const context = await browser.newContext();
    const page = await context.newPage();

    let currentInFlight = 0;
    let maxInFlight = 0;
    const reqStartTimes = new Map();
    const uploadFileDurations = [];
    let livewireUpdateCount = 0;
    let heicPreviewCount = 0;

    page.on('request', (req) => {
      currentInFlight++;
      if (currentInFlight > maxInFlight) {
        maxInFlight = currentInFlight;
      }
      reqStartTimes.set(req, Date.now());

      const url = req.url();
      if (url.includes('/livewire/update')) {
        livewireUpdateCount++;
      }
      if (url.includes('preview') || url.includes('/thumbnail') || url.startsWith('blob:')) {
        heicPreviewCount++;
      }
    });

    const onRequestFinished = (req) => {
      currentInFlight = Math.max(0, currentInFlight - 1);
      const start = reqStartTimes.get(req);
      if (start) {
        const dur = Date.now() - start;
        if (req.url().includes('/livewire/upload-file')) {
          uploadFileDurations.push(dur);
        }
      }
    };

    page.on('requestfinished', onRequestFinished);
    page.on('requestfailed', onRequestFinished);

    const files = getRealHeicFiles(fileCount, `legacy_r${runNumber}_${fileCount}`);
    const startTime = Date.now();
    await page.goto('/heic-to-pdf');

    const fileInput = page.locator('input[type="file"]');
    await fileInput.setInputFiles(files);

    let firstItemSec = null;
    let lastItemSec = null;
    let itemsAndErrorSimultaneous = 'no';
    let errorText = 'none';
    let outcome = 'unknown';
    let itemsDisplayed = 0;

    const timeoutMs = 120000;
    const deadline = Date.now() + timeoutMs;

    while (Date.now() < deadline) {
      const currentCount = await page.locator('[wire\\:key^="heic-file-item-"]').count();
      itemsDisplayed = currentCount;

      if (currentCount > 0 && firstItemSec === null) {
        firstItemSec = ((Date.now() - startTime) / 1000).toFixed(2);
      }
      if (currentCount === fileCount && lastItemSec === null) {
        lastItemSec = ((Date.now() - startTime) / 1000).toFixed(2);
      }

      // Check for VISIBLE error in DOM
      const visibleErrors = await page.evaluate(() => {
        const els = Array.from(
          document.querySelectorAll('[x-text="errorMessage"], .text-rose-900, .text-rose-800, .text-rose-700, .bg-rose-50')
        );
        return els
          .filter((el) => (el.offsetWidth > 0 || el.offsetHeight > 0) && el.textContent.trim().length > 0)
          .map((el) => el.textContent.trim());
      });

      if (visibleErrors.length > 0) {
        errorText = visibleErrors.join('; ');
        if (currentCount > 0) {
          itemsAndErrorSimultaneous = 'yes';
        }
      }

      // Terminal conditions: all files displayed or explicit error with no in-flight requests
      if (currentCount === fileCount && currentInFlight === 0) {
        outcome = errorText === 'none' ? 'success' : 'errored';
        break;
      }

      if (errorText !== 'none' && currentInFlight === 0 && Date.now() - startTime > 10000) {
        outcome = 'errored';
        break;
      }

      await page.waitForTimeout(250);
    }

    if (outcome === 'unknown') {
      if (itemsDisplayed === fileCount) {
        outcome = 'success';
      } else if (errorText !== 'none') {
        outcome = 'errored';
      } else {
        outcome = 'stalled';
        errorText = 'Timeout waiting for items to display';
      }
    }

    const totalDurSec = ((Date.now() - startTime) / 1000).toFixed(2);
    if (firstItemSec === null) firstItemSec = '-';
    if (lastItemSec === null) lastItemSec = '-';

    const runData = {
      runNumber,
      fileCount,
      outcome,
      totalDurSec,
      firstItemSec,
      lastItemSec,
      itemsDisplayed,
      itemsAndErrorSimultaneous,
      errorText,
      uploadFileCount: uploadFileDurations.length,
      uploadFileDurationsMs: uploadFileDurations,
      livewireUpdateCount,
      heicPreviewCount,
      maxInFlight,
    };

    allRunResults.push(runData);

    console.log(
      `[Run ${runNumber}] files=${fileCount} outcome=${outcome} firstItem=${firstItemSec}s lastItem=${lastItemSec}s displayed=${itemsDisplayed}/${fileCount} simultaneousErr=${itemsAndErrorSimultaneous} error="${errorText}" uploadFilesReqs=${uploadFileDurations.length} updateReqs=${livewireUpdateCount} previewReqs=${heicPreviewCount} maxInFlight=${maxInFlight}`
    );

    await context.close();
    return runData;
  }

  // Runs 1 to 5: 36 files
  for (let i = 1; i <= 5; i++) {
    test(`Run ${i}: 36 files`, async ({ browser }) => {
      test.setTimeout(180000);
      const res = await executeLegacyRun(browser, i, 36);
      expect(res.outcome).toBeDefined();
    });
  }

  // Runs 6 to 10: 6 files
  for (let i = 6; i <= 10; i++) {
    test(`Run ${i}: 6 files`, async ({ browser }) => {
      test.setTimeout(120000);
      const res = await executeLegacyRun(browser, i, 6);
      expect(res.outcome).toBeDefined();
    });
  }

  test.afterAll(() => {
    console.log('\n========================================');
    console.log('=== LEGACY LIVEWIRE FLOW 10 RUNS TABLE ===');
    console.log('========================================');
    console.log(
      'Run # | Files | Outcome | 1st Item (s) | Last Item (s) | Items Displayed | Items+Err Simult. | Error Text | upload-file reqs (durations ms) | update reqs | preview reqs | max in-flight'
    );
    for (const r of allRunResults) {
      const durStr = r.uploadFileDurationsMs.length > 0 ? `[${r.uploadFileDurationsMs.join(', ')}]` : '[]';
      console.log(
        `${r.runNumber} | ${r.fileCount} | ${r.outcome} | ${r.firstItemSec} | ${r.lastItemSec} | ${r.itemsDisplayed}/${r.fileCount} | ${r.itemsAndErrorSimultaneous} | ${r.errorText} | ${r.uploadFileCount} ${durStr} | ${r.livewireUpdateCount} | ${r.heicPreviewCount} | ${r.maxInFlight}`
      );
    }
  });
});
