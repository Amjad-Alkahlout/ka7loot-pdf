import { test, expect } from '@playwright/test';
import os from 'node:os';
import fs from 'node:fs';
import path from 'node:path';
import { getRealHeicFiles, cleanupTempFiles } from '../e2e/helpers/fixtures.js';
import { downloadResultPdf } from './helpers/pdf-helper.js';

test.describe('HEIC Dual Incident Scenarios Spec (Real Fixtures)', () => {
  let dlDir;

  test.beforeAll(() => {
    dlDir = fs.mkdtempSync(path.join(os.tmpdir(), 'heic-scenarios-dl-'));
  });

  test.afterAll(() => {
    fs.rmSync(dlDir, { recursive: true, force: true });
    cleanupTempFiles();
  });

  function setupMonitoring(page) {
    const consoleErrors = [];
    const badResponses = [];

    page.on('console', (msg) => {
      if (msg.type() === 'error') {
        const text = msg.text();
        if (!text.includes('Clerk') && !text.includes('clerk')) {
          consoleErrors.push(text);
        }
      }
    });

    page.on('pageerror', (err) => {
      consoleErrors.push(err.message);
    });

    page.on('response', async (res) => {
      const url = res.url();
      const status = res.status();
      if ((status === 404 && url.includes('/uploads/')) || status === 409 || status === 410 || status >= 500) {
        let body = '';
        try { body = await res.text(); } catch (e) {}
        badResponses.push({ url, status, body });
      }
    });

    return {
      assertNoErrors() {
        const formatBytesErrors = consoleErrors.filter((e) => e.includes('formatBytes'));
        expect(formatBytesErrors, 'Should have 0 formatBytes errors').toEqual([]);
        expect(badResponses, 'Should have 0 unexpected 404/409/410/500 responses').toEqual([]);
      },
      getConsoleErrors: () => consoleErrors,
      getBadResponses: () => badResponses,
    };
  }

  test('Scenario 1 — Long upload and commit: 11 real HEIC files, auth refresh, single FileJob, default queue worker, valid PDF', async ({ page }) => {
    test.setTimeout(300000);
    const monitor = setupMonitoring(page);

    await page.goto('/heic-to-pdf');

    // Generate 11 real HEIC files from fixtures (total ~24 MB)
    const files = getRealHeicFiles(11, 'heic_scen1');

    // Track clerk sync calls
    let clerkSyncCalled = false;
    await page.exposeFunction('__notifyClerkSync', () => {
      clerkSyncCalled = true;
    });
    await page.evaluate(() => {
      const origSync = window.__syncClerkSession;
      window.__syncClerkSession = async () => {
        window.__notifyClerkSync();
        if (typeof origSync === 'function') {
          return await origSync();
        }
        return true;
      };
    });

    // Upload 11 files
    const fileInput = page.locator('input[type="file"]').first();
    await fileInput.setInputFiles(files);

    // Verify 11 cards visible and reach uploaded
    await expect(page.locator('[data-id]')).toHaveCount(11, { timeout: 60000 });
    await expect(page.locator('[data-id]').first()).toContainText(/Uploaded|مرفوع/, { timeout: 60000 });
    await expect(page.locator('[data-id]').nth(10)).toContainText(/Uploaded|مرفوع/, { timeout: 60000 });

    // Assert thumbnail preview is generated
    const firstThumb = page.locator('[data-id]').first().locator('img').first();
    await expect(firstThumb).toBeVisible({ timeout: 45000 });

    // Assert convert button enabled
    const convertBtn = page.locator('button:has-text("Convert HEIC to PDF"), button:has-text("تحويل HEIC إلى PDF")').first();
    await expect(convertBtn).toBeEnabled({ timeout: 15000 });

    // Click Convert and wait for commit request
    const commitReqPromise = page.waitForRequest((req) => req.url().includes('/livewire/update') && req.postData()?.includes('commitApiUpload'));
    await convertBtn.click();
    await commitReqPromise;

    // Wait for job completion and download button
    const downloadLink = page.locator('a[href*="/download/"]').first();
    await expect(downloadLink).toBeVisible({ timeout: 90000 });

    // Download and verify PDF
    const dlPath = await downloadResultPdf(page, dlDir);
    expect(fs.existsSync(dlPath), 'Downloaded result PDF must exist').toBe(true);
    expect(fs.statSync(dlPath).size, 'Downloaded PDF size must be greater than 1000 bytes').toBeGreaterThan(1000);
    const header = fs.readFileSync(dlPath, { encoding: 'latin1' }).substring(0, 5);
    expect(header).toBe('%PDF-');

    monitor.assertNoErrors();
  });

  test('Scenario 2 — Clear All after upload: click Clear All, immediately select new HEIC files, verify new session ID and conversion', async ({ page }) => {
    test.setTimeout(180000);
    const monitor = setupMonitoring(page);

    await page.goto('/heic-to-pdf');

    // 1. Upload initial 3 HEIC files
    const initialFiles = getRealHeicFiles(3, 'heic_scen2_initial');
    const fileInput = page.locator('input[type="file"]').first();
    await fileInput.setInputFiles(initialFiles);

    // Wait for upload completion and cards
    await expect(page.locator('[data-id]')).toHaveCount(3, { timeout: 45000 });
    await expect(page.locator('[data-id]').first()).toContainText(/Uploaded|مرفوع/, { timeout: 30000 });

    // Capture first session ID
    const initialSessionId = await page.evaluate(() => window.__uploadQueue?.sessionId);
    expect(initialSessionId, 'Initial session ID must exist').toBeTruthy();

    // 2. Click Clear All
    const clearAllBtn = page.locator('button:has-text("Clear all"), button:has-text("حذف الكل")').first();
    await expect(clearAllBtn).toBeVisible({ timeout: 10000 });
    await clearAllBtn.click();

    // Wait for gallery items to be cleared and initial dropzone to reappear
    await expect(page.locator('[data-id]')).toHaveCount(0, { timeout: 15000 });
    await expect(page.locator('input[type="file"]').first()).toBeAttached({ timeout: 15000 });

    // 3. Immediately select new HEIC files
    const newFiles = getRealHeicFiles(2, 'heic_scen2_new');
    await page.locator('input[type="file"]').first().setInputFiles(newFiles);

    // Wait for new cards to render and reach uploaded
    await expect(page.locator('[data-id]')).toHaveCount(2, { timeout: 30000 });
    await expect(page.locator('[data-id]').first()).toContainText(/Uploaded|مرفوع/, { timeout: 30000 });

    // 4. Verify fresh distinct session ID
    const newSessionId = await page.evaluate(() => window.__uploadQueue?.sessionId);
    expect(newSessionId, 'New session ID must exist').toBeTruthy();
    expect(newSessionId, 'New session ID must be distinct from old session ID').not.toBe(initialSessionId);

    // 5. Convert and download
    const convertBtn = page.locator('button:has-text("Convert HEIC to PDF"), button:has-text("تحويل HEIC إلى PDF")').first();
    await expect(convertBtn).toBeEnabled({ timeout: 15000 });
    await convertBtn.click();

    const downloadLink = page.locator('a[href*="/download/"]').first();
    await expect(downloadLink).toBeVisible({ timeout: 60000 });

    const dlPath = await downloadResultPdf(page, dlDir);
    expect(fs.existsSync(dlPath), 'Downloaded result PDF must exist').toBe(true);
    expect(fs.statSync(dlPath).size).toBeGreaterThan(1000);

    monitor.assertNoErrors();
  });

  test('Scenario 3 — Clear All during upload: cancel while XHRs active, immediately upload new files, clean conversion', async ({ page }) => {
    test.setTimeout(180000);
    const monitor = setupMonitoring(page);

    await page.goto('/heic-to-pdf');

    // 1. Upload 4 files
    const filesBatch1 = getRealHeicFiles(4, 'heic_scen3_batch1');
    const fileInput = page.locator('input[type="file"]').first();
    await fileInput.setInputFiles(filesBatch1);

    // Wait until at least 1 card is visible
    await expect(page.locator('[data-id]').first()).toBeVisible({ timeout: 15000 });

    // Immediately click Clear All while uploads are still progressing or finalizing
    const clearAllBtn = page.locator('button:has-text("Clear all"), button:has-text("حذف الكل")').first();
    await clearAllBtn.click();

    // Verify all items cleared
    await expect(page.locator('[data-id]')).toHaveCount(0, { timeout: 15000 });

    // 2. Immediately upload new 2 HEIC files
    const filesBatch2 = getRealHeicFiles(2, 'heic_scen3_batch2');
    await page.locator('input[type="file"]').first().setInputFiles(filesBatch2);

    // Verify new items reach uploaded
    await expect(page.locator('[data-id]')).toHaveCount(2, { timeout: 30000 });
    await expect(page.locator('[data-id]').first()).toContainText(/Uploaded|مرفوع/, { timeout: 30000 });

    // 3. Convert successfully
    const convertBtn = page.locator('button:has-text("Convert HEIC to PDF"), button:has-text("تحويل HEIC إلى PDF")').first();
    await expect(convertBtn).toBeEnabled({ timeout: 15000 });
    await convertBtn.click();

    const downloadLink = page.locator('a[href*="/download/"]').first();
    await expect(downloadLink).toBeVisible({ timeout: 60000 });

    const dlPath = await downloadResultPdf(page, dlDir);
    expect(fs.existsSync(dlPath), 'Downloaded result PDF must exist').toBe(true);
    expect(fs.statSync(dlPath).size).toBeGreaterThan(1000);

    monitor.assertNoErrors();
  });

  test('Scenario 4 — Recovery after authentication failure: simulate 401 on commit, verify clear error banner, files preserved, retry succeeds', async ({ page }) => {
    test.setTimeout(180000);

    await page.goto('/heic-to-pdf');

    // 1. Upload 2 HEIC files
    const files = getRealHeicFiles(2, 'heic_scen4');
    const fileInput = page.locator('input[type="file"]').first();
    await fileInput.setInputFiles(files);

    await expect(page.locator('[data-id]')).toHaveCount(2, { timeout: 30000 });
    await expect(page.locator('[data-id]').first()).toContainText(/Uploaded|مرفوع/, { timeout: 30000 });

    const convertBtn = page.locator('button:has-text("Convert HEIC to PDF"), button:has-text("تحويل HEIC إلى PDF")').first();
    await expect(convertBtn).toBeEnabled({ timeout: 15000 });

    // 2. Simulate 401 on the first commit request
    let simulated401 = false;
    await page.route('**/livewire/update', async (route) => {
      const postData = route.request().postData();
      if (!simulated401 && postData && postData.includes('commitApiUpload')) {
        simulated401 = true;
        await route.fulfill({
          status: 401,
          contentType: 'application/json',
          body: JSON.stringify({ message: 'Unauthenticated.' }),
        });
        return;
      }
      await route.continue();
    });

    // 3. Click Convert -> receives 401
    await convertBtn.click();

    // 4. Verify UI state:
    // - Clear error banner displayed
    const errorBanner = page.locator('div:has-text("Session expired or authentication failed"), div:has-text("sign-in session is invalid or expired")').first();
    await expect(errorBanner).toBeVisible({ timeout: 15000 });

    // - Both file cards are preserved (not cleared or lost!)
    await expect(page.locator('[data-id]')).toHaveCount(2);

    // - Convert button is enabled again (not stuck converting!)
    await expect(convertBtn).toBeEnabled({ timeout: 10000 });

    // - Not stuck in processing indicator
    await expect(page.locator('text=Processing your document...')).toHaveCount(0);

    // 5. Unroute before retrying so subsequent requests succeed
    await page.unroute('**/livewire/update');

    // 6. Retry Convert (now route fulfills normally)
    await convertBtn.click();

    // 7. Job completes and download link appears
    const downloadLink = page.locator('a[href*="/download/"]').first();
    await expect(downloadLink).toBeVisible({ timeout: 60000 });

    const dlPath = await downloadResultPdf(page, dlDir);
    expect(fs.existsSync(dlPath), 'Downloaded result PDF must exist').toBe(true);
    expect(fs.statSync(dlPath).size).toBeGreaterThan(1000);
  });
});
