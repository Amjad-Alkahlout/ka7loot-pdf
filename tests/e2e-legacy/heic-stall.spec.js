import { test, expect } from '@playwright/test';
import { getRealHeicFiles, cleanupTempFiles } from '../e2e/helpers/fixtures.js';

const JPEG_1X1_BUFFER = Buffer.from(
  '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=',
  'base64'
);

function parseLivewireMethods(req) {
  try {
    const postData = req.postData();
    if (!postData) return '';
    const json = JSON.parse(postData);
    const methods = [];
    if (Array.isArray(json.components)) {
      for (const comp of json.components) {
        if (Array.isArray(comp.calls)) {
          for (const call of comp.calls) {
            if (call.method) methods.push(call.method);
          }
        }
      }
    }
    if (Array.isArray(json.calls)) {
      for (const call of json.calls) {
        if (call.method) methods.push(call.method);
      }
    }
    return methods.length > 0 ? methods.join(',') : '[unparsed]';
  } catch (e) {
    return '[unparsed]';
  }
}

test.describe('Legacy Livewire HEIC Upload Flow: Root Cause Diagnostics', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  const allRunResults = [];

  async function executeLegacyRun(browser, runId, fileCount, options = {}) {
    const { neutralizePreviews = false, collectTimeline = false, collectStateDumps = false } = options;
    const context = await browser.newContext();
    const page = await context.newPage();

    if (neutralizePreviews) {
      await page.route('**/tools/heic-preview*', (route) => {
        route.fulfill({
          status: 200,
          contentType: 'image/jpeg',
          body: JPEG_1X1_BUFFER,
        });
      });
    }

    let filesSetTime = null;
    let currentInFlight = 0;
    let maxInFlight = 0;
    const reqMeta = new Map();
    const uploadFileDurations = [];
    let startUploadCallCount = 0;
    let livewireUpdateCount = 0;
    let heicPreviewCount = 0;
    const timeline = [];

    page.on('request', (req) => {
      currentInFlight++;
      if (currentInFlight > maxInFlight) {
        maxInFlight = currentInFlight;
      }
      const now = Date.now();
      const startMs = filesSetTime ? now - filesSetTime : 0;
      const url = req.url();

      let type = 'other';
      if (url.includes('/livewire/upload-file')) {
        type = 'upload-file';
      } else if (url.includes('/livewire/update')) {
        const methods = parseLivewireMethods(req);
        type = `livewire-update [${methods}]`;
        livewireUpdateCount++;
        if (methods.includes('_startUpload')) {
          startUploadCallCount++;
        }
      } else if (url.includes('/tools/heic-preview') || url.includes('preview')) {
        type = 'heic-preview';
        heicPreviewCount++;
      }

      reqMeta.set(req, { startMs, type, url });
    });

    const handleReqFinish = (req, status) => {
      currentInFlight = Math.max(0, currentInFlight - 1);
      const meta = reqMeta.get(req);
      if (meta && filesSetTime) {
        const endMs = Date.now() - filesSetTime;
        const dur = endMs - meta.startMs;
        if (meta.url.includes('/livewire/upload-file')) {
          uploadFileDurations.push(dur);
        }
        if (collectTimeline) {
          timeline.push({
            startMs: meta.startMs,
            endMs,
            status,
            type: meta.type,
            url: meta.url,
          });
        }
      }
    };

    page.on('response', (resp) => {
      handleReqFinish(resp.request(), resp.status());
    });
    page.on('requestfailed', (req) => {
      handleReqFinish(req, 'failed');
    });

    const files = getRealHeicFiles(fileCount, `leg_${runId}_${fileCount}`);
    await page.goto('/heic-to-pdf');

    const fileInput = page.locator('input[type="file"]');
    filesSetTime = Date.now();
    await fileInput.setInputFiles(files);

    let firstItemSec = null;
    let lastItemSec = null;
    let itemsAndErrorSimultaneous = 'no';
    let errorText = 'none';
    let outcome = 'unknown';
    let itemsDisplayed = 0;

    const stateDumps = {};
    const stateCheckTargets = collectStateDumps ? [5000, 15000, 30000, 50000] : [];
    const stateDumpTaken = {};

    const timeoutMs = 70000;
    const deadline = Date.now() + timeoutMs;

    while (Date.now() < deadline) {
      const elapsed = Date.now() - filesSetTime;

      // Capture state dumps at exact intervals
      if (collectStateDumps) {
        for (const t of stateCheckTargets) {
          if (!stateDumpTaken[t] && elapsed >= t) {
            stateDumpTaken[t] = true;
            try {
              const dump = await page.evaluate(() => {
                const el = document.querySelector('[x-data*="fileUploadHandler"]');
                if (!el || !window.Alpine) return { error: 'No element or Alpine' };
                const d = window.Alpine.$data(el);
                return {
                  uploadState: d.uploadState,
                  uploadQueueLength: d.uploadQueue ? d.uploadQueue.length : 0,
                  activeBatch: d.activeBatch,
                  activeBatchId: d.activeBatchId,
                  activeAttempt: d.activeAttempt,
                  activeAttemptId: d.activeAttemptId,
                  errorMessage: d.errorMessage,
                  rejectedFilesCount: d.rejectedFiles ? d.rejectedFiles.length : 0,
                  fileCount: d.fileCount,
                  progress: d.progress,
                  uploadedBytes: d.uploadedBytes,
                  totalBytes: d.totalBytes,
                  speed: d.speed,
                  remainingSeconds: d.remainingSeconds,
                };
              });
              stateDumps[`${t / 1000}s`] = dump;
            } catch (err) {
              stateDumps[`${t / 1000}s`] = { error: err.message };
            }
          }
        }
      }

      const currentCount = await page.locator('[wire\\:key^="heic-file-item-"]').count();
      itemsDisplayed = currentCount;

      if (currentCount > 0 && firstItemSec === null) {
        firstItemSec = ((Date.now() - filesSetTime) / 1000).toFixed(2);
      }
      if (currentCount === fileCount && lastItemSec === null) {
        lastItemSec = ((Date.now() - filesSetTime) / 1000).toFixed(2);
      }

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

      if (currentCount === fileCount && currentInFlight === 0) {
        outcome = errorText === 'none' ? 'success' : 'errored';
        break;
      }

      if (errorText !== 'none' && currentInFlight === 0 && Date.now() - filesSetTime > 10000) {
        outcome = 'errored';
        break;
      }

      await page.waitForTimeout(200);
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

    const totalDurSec = ((Date.now() - filesSetTime) / 1000).toFixed(2);
    if (firstItemSec === null) firstItemSec = '-';
    if (lastItemSec === null) lastItemSec = '-';

    const runData = {
      runId,
      fileCount,
      neutralizePreviews,
      outcome,
      totalDurSec,
      firstItemSec,
      lastItemSec,
      itemsDisplayed,
      itemsAndErrorSimultaneous,
      errorText,
      uploadFileCount: uploadFileDurations.length,
      uploadFileDurationsMs: uploadFileDurations,
      startUploadCallCount,
      livewireUpdateCount,
      heicPreviewCount,
      maxInFlight,
      stateDumps,
      timeline,
    };

    allRunResults.push(runData);

    console.log(
      `[Run ${runId}] files=${fileCount} neutral=${neutralizePreviews} outcome=${outcome} displayed=${itemsDisplayed}/${fileCount} simultaneousErr=${itemsAndErrorSimultaneous} error="${errorText}" uploadFiles=${uploadFileDurations.length} _startUploads=${startUploadCallCount} previews=${heicPreviewCount} maxInFlight=${maxInFlight}`
    );

    if (collectStateDumps) {
      console.log('=== ALPINE STATE DUMPS (RAW JSON) ===');
      console.log(JSON.stringify(stateDumps, null, 2));
    }

    if (collectTimeline) {
      console.log('=== REQUEST TIMELINE (RAW) ===');
      for (const t of timeline) {
        console.log(`  +${t.startMs}ms -> +${t.endMs}ms [${t.status}] ${t.type} (${t.url})`);
      }
    }

    await context.close();
    return runData;
  }

  // --- Run A: ONE 36-file run with full timeline and state dumps ---
  test('Run A: 1 x 36 files with full timeline and 4 state dumps', async ({ browser }) => {
    test.setTimeout(120000);
    const res = await executeLegacyRun(browser, 'A', 36, {
      collectTimeline: true,
      collectStateDumps: true,
      neutralizePreviews: false,
    });
    expect(res.outcome).toBeDefined();
  });

  // --- Run B: 5 runs x 36 files with HEIC preview neutralized ---
  for (let i = 1; i <= 5; i++) {
    test(`Run B${i}: 36 files (previews neutralized)`, async ({ browser }) => {
      test.setTimeout(120000);
      const res = await executeLegacyRun(browser, `B${i}`, 36, {
        neutralizePreviews: true,
      });
      expect(res.outcome).toBeDefined();
    });
  }

  // --- Run C: 3 runs x 12 files and 3 runs x 7 files WITHOUT neutralizing ---
  for (let i = 1; i <= 3; i++) {
    test(`Run C_12_${i}: 12 files (two batches, un-neutralized)`, async ({ browser }) => {
      test.setTimeout(120000);
      const res = await executeLegacyRun(browser, `C12_${i}`, 12, {
        neutralizePreviews: false,
      });
      expect(res.outcome).toBeDefined();
    });
  }

  for (let i = 1; i <= 3; i++) {
    test(`Run C_7_${i}: 7 files (two batches, un-neutralized)`, async ({ browser }) => {
      test.setTimeout(120000);
      const res = await executeLegacyRun(browser, `C7_${i}`, 7, {
        neutralizePreviews: false,
      });
      expect(res.outcome).toBeDefined();
    });
  }

  // --- Run D: 3 runs x 6 files with previews neutralized ---
  for (let i = 1; i <= 3; i++) {
    test(`Run D_6_${i}: 6 files (previews neutralized)`, async ({ browser }) => {
      test.setTimeout(120000);
      const res = await executeLegacyRun(browser, `D6_${i}`, 6, {
        neutralizePreviews: true,
      });
      expect(res.outcome).toBeDefined();
    });
  }

  test.afterAll(() => {
    console.log('\n======================================================');
    console.log('=== PART 1: LEGACY LIVEWIRE FLOW SUMMARY TABLE ===');
    console.log('======================================================');
    console.log(
      'Run ID | Files | Neutralized | Outcome | Displayed | Simult. Err | Error Text | upload-file reqs (durations ms) | _startUpload calls | previews | max in-flight'
    );
    for (const r of allRunResults) {
      const durStr = r.uploadFileDurationsMs.length > 0 ? `[${r.uploadFileDurationsMs.join(', ')}]` : '[]';
      console.log(
        `${r.runId} | ${r.fileCount} | ${r.neutralizePreviews ? 'YES' : 'NO'} | ${r.outcome} | ${r.itemsDisplayed}/${r.fileCount} | ${r.itemsAndErrorSimultaneous} | ${r.errorText} | ${r.uploadFileCount} ${durStr} | ${r.startUploadCallCount} | ${r.heicPreviewCount} | ${r.maxInFlight}`
      );
    }
  });
});
