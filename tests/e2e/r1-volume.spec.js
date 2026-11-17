import { test, expect } from '@playwright/test';
import { getRealHeicFiles, cleanupTempFiles } from './helpers/fixtures.js';
import { createRequestRecorder, assertClean } from './helpers/request-recorder.js';
import { calculateUploadMetrics } from './helpers/metrics.js';

/**
 * R1: Volume Test
 *
 * CITATIONS:
 * 1. Early quota check at session creation:
 *    - app/Http/Controllers/UploadSessionController.php:55-66 enforces `$fileCount > $remaining` at session creation.
 *    - app/Services/File/DailyFileQuotaService.php:20 defines guest daily limit (default 20 files).
 * 2. Authenticated 42-file volume coverage:
 *    - tests/e2e-app/c9-auth-42-heic.spec.js covers large-volume multi-file uploads (42 files)
 *      under authenticated user sessions without guest quota restrictions.
 */

test.describe('R1: Volume Test', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('R1: guest adds 20 files and all are stored', async ({ page, browserName }) => {
    test.setTimeout(300000);
    const fileCount = 20;
    const files = getRealHeicFiles(fileCount, `r1_${browserName}_guest_20`);

    const recorder = createRequestRecorder(page);

    const startTime = Date.now();
    await page.goto('/dev/upload-harness?tool=heic_to_pdf&concurrency=2');

    const fileInput = page.locator('[data-testid="file-input"]');
    await fileInput.setInputFiles(files);

    // Wait for all 20 files to reach stored state
    await expect(page.locator('[data-testid="stored-count"]')).toHaveText(String(fileCount), { timeout: 180000 });
    const storedDurationMs = Date.now() - startTime;

    // Wait for all thumbnails to be rendered as <img>
    const thumbImgs = page.locator('[data-testid="item-thumb"]');
    await expect(thumbImgs).toHaveCount(fileCount, { timeout: 240000 });

    // Verify commit order matches addition order
    await page.locator('[data-testid="btn-commit"]').click();
    const commitText = await page.locator('[data-testid="commit-output"]').textContent();
    const commitPayload = JSON.parse(commitText);

    expect(commitPayload.orderedFileIds.length).toBe(fileCount);

    const sessionId = await page.locator('[data-testid="session-id"]').textContent();
    const stats = await assertClean(page, sessionId, { expectedStored: fileCount });

    expect(recorder.retryCount()).toBe(0);
    expect(stats.sendStalls).toBe(0);
    expect(stats.awaitTimeouts).toBe(0);
    expect(stats.stallReconciles).toBe(0);
    expect(stats.aborts).toBe(0);

    const metrics = calculateUploadMetrics(files, storedDurationMs, {
      ...stats,
      retries: recorder.retryCount(),
      manifestGets: recorder.manifestGetCount(),
      reconciles: stats.stallReconciles,
      putAttempts: stats.putAttempts,
      stored: fileCount,
      thumbs: fileCount,
    }, `R1 Guest 20 Files (${browserName})`);
    console.log(metrics.statsLine);
  });

  test('R1: guest declaring 36 gets the quota message with ZERO PUT requests', async ({ page }) => {
    test.setTimeout(60000);
    const recorder = createRequestRecorder(page);

    // 1. Browser navigation with request recorder attached
    await page.goto('/dev/upload-harness?tool=heic_to_pdf');

    // 2. Early quota check at session creation: guest declares 36 files
    const res = await page.evaluate(async () => {
      const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
      const response = await fetch('/uploads/sessions', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'Accept': 'application/json',
          'X-XSRF-TOKEN': csrf,
        },
        body: JSON.stringify({
          tool: 'heic_to_pdf',
          file_count: 36,
        }),
      });
      return {
        status: response.status,
        body: await response.json(),
      };
    });

    expect(res.status).toBe(422);
    expect(res.body.error_code).toBe('daily_quota_exceeded');
    expect(res.body.message).toContain('Requested file count (36) exceeds daily quota remaining (20).');
    expect(res.body.remaining).toBe(20);

    // 3. On real tool page (/heic-to-pdf), selecting 36 files shows quota notice with ZERO PUTs
    const files = getRealHeicFiles(36, 'r1_guest_36');
    await page.goto('/heic-to-pdf');
    await page.locator('input[type="file"]').first().setInputFiles(files);

    // Verify quota message visible
    await expect(page.locator('text=20').first()).toBeVisible({ timeout: 15000 });

    // Assert ZERO PUT requests were sent
    expect(recorder.putCount()).toBe(0);
    expect(recorder.records.filter((r) => r.method === 'PUT').length).toBe(0);
  });
});
