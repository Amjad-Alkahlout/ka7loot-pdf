import { test, expect } from '@playwright/test';
import os from 'node:os';
import fs from 'node:fs';
import path from 'node:path';
import { generateSizedPdfs, downloadResultPdf } from './helpers/pdf-helper.js';

test.describe('Consecutive Processing Operations Regression Spec', () => {
  let tempDir;
  let dlDir;

  test.beforeAll(() => {
    tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'consec-work-'));
    dlDir = fs.mkdtempSync(path.join(os.tmpdir(), 'consec-dl-'));
  });

  test.afterAll(() => {
    fs.rmSync(tempDir, { recursive: true, force: true });
    fs.rmSync(dlDir, { recursive: true, force: true });
  });

  function setupRequestAndConsoleMonitoring(page) {
    const consoleErrors = [];
    const badNetworkResponses = [];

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

    page.on('response', async (response) => {
      const url = response.url();
      const status = response.status();
      // Track unexpected 404, 409, 410 responses on API and upload endpoints
      if ((status === 404 && url.includes('/uploads/')) || status === 409 || status === 410 || status >= 500) {
        let body = '';
        try { body = await response.text(); } catch (e) {}
        badNetworkResponses.push({ url, status, body });
      }
    });

    return {
      assertNoErrors() {
        const formatBytesErrors = consoleErrors.filter((e) => e.includes('formatBytes'));
        expect(formatBytesErrors, 'Should have 0 formatBytes errors').toEqual([]);
        expect(badNetworkResponses, 'Should have 0 unexpected 404/409/410/500 responses').toEqual([]);
      },
      getConsoleErrors: () => consoleErrors,
      getBadResponses: () => badNetworkResponses,
    };
  }

  test('Compress PDF: 5 consecutive upload -> process -> download -> reset -> upload cycles without browser refresh', async ({ page }) => {
    test.setTimeout(240000);
    const monitor = setupRequestAndConsoleMonitoring(page);
    const sessionIds = [];

    await page.goto('/compress-pdf');

    for (let cycle = 1; cycle <= 5; cycle++) {
      console.log(`[Compress PDF] Starting Cycle ${cycle}`);
      const pdfs = generateSizedPdfs(tempDir, 1, `comp_c${cycle}`);
      const file = pdfs[0].path;

      // 1. Upload file
      const fileInput = page.locator('input[type="file"]').first();
      await fileInput.setInputFiles([file]);

      // 2. Wait for upload to complete (file card visible)
      await expect(page.locator('[data-id]').first()).toBeVisible({ timeout: 30000 });
      await expect(page.locator('[data-id]').first()).toContainText(/Uploaded|مرفوع/, { timeout: 30000 });

      // 3. Check session ID is clean and distinct
      const sessionId = await page.evaluate(() => window.__uploadQueue?.sessionId);
      expect(sessionId, `Cycle ${cycle} must have a valid session ID`).toBeTruthy();
      expect(sessionIds, `Cycle ${cycle} session ID must not be reused from a previous cycle`).not.toContain(sessionId);
      sessionIds.push(sessionId);

      // 4. Assert Convert button enabled
      const compressBtn = page.locator('button:has-text("Compress PDF"), button:has-text("ضغط PDF")').first();
      await expect(compressBtn).toBeEnabled({ timeout: 15000 });

      // 5. Click Compress
      await compressBtn.click();

      // 6. Wait for job completion and download button
      const downloadLink = page.locator('a[href*="/download/"]').first();
      await expect(downloadLink).toBeVisible({ timeout: 60000 });

      // 7. Download result
      const dlPath = await downloadResultPdf(page, dlDir);
      expect(fs.existsSync(dlPath), 'Downloaded result PDF must exist').toBe(true);

      // 8. Assert zero formatBytes or bad network errors up to this point
      monitor.assertNoErrors();

      // 9. Reset workflow for next cycle if not last
      if (cycle < 5) {
        const resetBtn = page.locator('button[wire\\:click="resetWorkflow"], button:has-text("Process another"), button:has-text("تحويل ملف آخر")').first();
        await expect(resetBtn).toBeVisible({ timeout: 15000 });
        await resetBtn.click();

        // Ensure we are back to the upload dropzone
        await expect(page.locator('input[type="file"]').first()).toBeAttached({ timeout: 15000 });
        await expect(page.locator('[data-id]')).toHaveCount(0, { timeout: 15000 });

        // Verify queue items cleared
        const queueCount = await page.evaluate(() => window.__uploadQueue?.items?.length || 0);
        expect(queueCount, `Queue items must be empty after cycle ${cycle} reset`).toBe(0);
      }
    }

    monitor.assertNoErrors();
  });

  test('Merge PDF: 5 consecutive upload -> process -> download -> reset -> upload cycles without browser refresh', async ({ page }) => {
    test.setTimeout(240000);
    const monitor = setupRequestAndConsoleMonitoring(page);
    const sessionIds = [];

    await page.goto('/merge-pdf');

    for (let cycle = 1; cycle <= 5; cycle++) {
      console.log(`[Merge PDF] Starting Cycle ${cycle}`);
      const pdfs = generateSizedPdfs(tempDir, 2, `merge_c${cycle}`);
      const files = pdfs.map((p) => p.path);

      // 1. Upload files
      const fileInput = page.locator('input[type="file"]').first();
      await fileInput.setInputFiles(files);

      // 2. Wait for upload to complete
      await expect(page.locator(':has-text("2 Files"), :has-text("2 ملفات")').first()).toBeVisible({ timeout: 30000 });
      await expect(page.locator('[data-id]')).toHaveCount(2, { timeout: 30000 });
      await expect(page.locator('[data-id]').first()).toContainText(/Uploaded|مرفوع/, { timeout: 30000 });

      // 3. Verify clean session ID
      const sessionId = await page.evaluate(() => window.__uploadQueue?.sessionId);
      expect(sessionId, `Cycle ${cycle} must have a valid session ID`).toBeTruthy();
      expect(sessionIds, `Cycle ${cycle} session ID must not be reused`).not.toContain(sessionId);
      sessionIds.push(sessionId);

      // 4. Assert Merge button enabled
      const mergeBtn = page.locator('button:has-text("Merge PDFs"), button:has-text("دمج ملفات PDF")').first();
      await expect(mergeBtn).toBeEnabled({ timeout: 15000 });

      // 5. Click Merge
      await mergeBtn.click();

      // 6. Wait for job completion and download
      const downloadLink = page.locator('a[href*="/download/"]').first();
      await expect(downloadLink).toBeVisible({ timeout: 60000 });

      const dlPath = await downloadResultPdf(page, dlDir);
      expect(fs.existsSync(dlPath), 'Downloaded merged PDF must exist').toBe(true);

      monitor.assertNoErrors();

      // 7. Reset workflow
      if (cycle < 5) {
        const resetBtn = page.locator('button[wire\\:click="resetWorkflow"], button:has-text("Process another"), button:has-text("تحويل ملف آخر")').first();
        await expect(resetBtn).toBeVisible({ timeout: 15000 });
        await resetBtn.click();

        await expect(page.locator('input[type="file"]').first()).toBeAttached({ timeout: 15000 });
        await expect(page.locator('[data-id]')).toHaveCount(0, { timeout: 15000 });

        const queueCount = await page.evaluate(() => window.__uploadQueue?.items?.length || 0);
        expect(queueCount, `Queue items must be empty after cycle ${cycle} reset`).toBe(0);
      }
    }

    monitor.assertNoErrors();
  });

  test('Split PDF: 5 consecutive upload -> process -> download -> reset -> upload cycles without browser refresh', async ({ page }) => {
    test.setTimeout(240000);
    const monitor = setupRequestAndConsoleMonitoring(page);
    const sessionIds = [];

    await page.goto('/split-pdf');

    for (let cycle = 1; cycle <= 5; cycle++) {
      console.log(`[Split PDF] Starting Cycle ${cycle}`);
      const pdfs = generateSizedPdfs(tempDir, 1, `split_c${cycle}`);
      const file = pdfs[0].path;

      // 1. Upload file
      const fileInput = page.locator('input[type="file"]').first();
      await fileInput.setInputFiles([file]);

      // 2. Wait for upload to complete
      await expect(page.locator('[data-id]').first()).toBeVisible({ timeout: 30000 });
      await expect(page.locator('[data-id]').first()).toContainText(/Uploaded|مرفوع/, { timeout: 30000 });

      // 3. Verify clean session ID
      const sessionId = await page.evaluate(() => window.__uploadQueue?.sessionId);
      expect(sessionId, `Cycle ${cycle} must have a valid session ID`).toBeTruthy();
      expect(sessionIds, `Cycle ${cycle} session ID must not be reused`).not.toContain(sessionId);
      sessionIds.push(sessionId);

      // 4. Assert Split button enabled
      const splitBtn = page.locator('button:has-text("Extract PDF"), button:has-text("Split PDF"), button:has-text("تقسيم PDF")').first();
      await expect(splitBtn).toBeEnabled({ timeout: 15000 });

      // 5. Click Split
      await splitBtn.click();

      // 6. Wait for job completion and download
      const downloadLink = page.locator('a[href*="/download/"]').first();
      await expect(downloadLink).toBeVisible({ timeout: 60000 });

      const dlPath = await downloadResultPdf(page, dlDir);
      expect(fs.existsSync(dlPath), 'Downloaded split PDF must exist').toBe(true);

      monitor.assertNoErrors();

      // 7. Reset workflow
      if (cycle < 5) {
        const resetBtn = page.locator('button[wire\\:click="resetWorkflow"], button:has-text("Process another"), button:has-text("تحويل ملف آخر")').first();
        await expect(resetBtn).toBeVisible({ timeout: 15000 });
        await resetBtn.click();

        await expect(page.locator('input[type="file"]').first()).toBeAttached({ timeout: 15000 });
        await expect(page.locator('[data-id]')).toHaveCount(0, { timeout: 15000 });

        const queueCount = await page.evaluate(() => window.__uploadQueue?.items?.length || 0);
        expect(queueCount, `Queue items must be empty after cycle ${cycle} reset`).toBe(0);
      }
    }

    monitor.assertNoErrors();
  });
});
