import { test, expect } from '@playwright/test';
import os from 'node:os';
import fs from 'node:fs';
import path from 'node:path';
import { getRealHeicFiles, cleanupTempFiles } from '../e2e/helpers/fixtures.js';
import { downloadResultPdf } from './helpers/pdf-helper.js';

test.describe('HEIC to PDF: 5 Consecutive Operations Spec', () => {
  let dlDir;

  test.beforeAll(() => {
    dlDir = fs.mkdtempSync(path.join(os.tmpdir(), 'heic-consec-dl-'));
  });

  test.afterAll(() => {
    fs.rmSync(dlDir, { recursive: true, force: true });
    cleanupTempFiles();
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
      // Track unexpected 404, 409, 410 or 5xx responses on API and upload endpoints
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

  test('HEIC to PDF: 5 consecutive upload -> preview -> process -> download -> reset cycles without browser refresh', async ({ page }) => {
    test.setTimeout(300000); // 5 minutes for 5 real conversion cycles
    const monitor = setupRequestAndConsoleMonitoring(page);
    const sessionIds = [];

    await page.goto('/heic-to-pdf');

    for (let cycle = 1; cycle <= 5; cycle++) {
      console.log(`[HEIC to PDF] Starting Cycle ${cycle}`);
      const files = getRealHeicFiles(1, `heic_cycle_${cycle}`);
      const file = files[0];

      // 1. Upload HEIC file
      const fileInput = page.locator('input[type="file"]').first();
      await fileInput.setInputFiles([file]);

      // 2. Wait for upload to complete and card to be visible
      const fileCard = page.locator('[data-id]').first();
      await expect(fileCard).toBeVisible({ timeout: 30000 });
      await expect(fileCard).toContainText(/Uploaded|مرفوع/, { timeout: 30000 });

      // 3. Wait for thumbnail derivative to generate and render
      const thumbImg = fileCard.locator('img').first();
      await expect(thumbImg).toBeVisible({ timeout: 45000 });
      const thumbSrc = await thumbImg.getAttribute('src');
      expect(thumbSrc).toMatch(/\/thumbnail|\/preview/);

      // 4. Click thumbnail to open preview lightbox modal
      await thumbImg.click();
      const modal = page.locator('[aria-labelledby="api-preview-modal-title"]');
      await expect(modal).toBeVisible({ timeout: 15000 });
      const modalImg = modal.locator('img');
      await expect(modalImg).toBeVisible({ timeout: 15000 });

      // Close modal with Escape key
      await page.keyboard.press('Escape');
      await expect(modal).toBeHidden({ timeout: 10000 });

      // 5. Check session ID is clean, valid, and unique
      const sessionId = await page.evaluate(() => window.__uploadQueue?.sessionId);
      expect(sessionId, `Cycle ${cycle} must have a valid session ID`).toBeTruthy();
      expect(sessionIds, `Cycle ${cycle} session ID must not be reused from a previous cycle`).not.toContain(sessionId);
      sessionIds.push(sessionId);

      // 6. Assert Convert button enabled
      const convertBtn = page.locator('button:has-text("Convert HEIC to PDF"), button:has-text("تحويل HEIC إلى PDF")').first();
      await expect(convertBtn).toBeEnabled({ timeout: 15000 });

      // 7. Click Convert
      await convertBtn.click();

      // 8. Wait for job completion and download button
      const downloadLink = page.locator('a[href*="/download/"]').first();
      await expect(downloadLink).toBeVisible({ timeout: 60000 });

      // 9. Download result PDF
      const dlPath = await downloadResultPdf(page, dlDir);
      expect(fs.existsSync(dlPath), 'Downloaded result PDF must exist').toBe(true);
      expect(fs.statSync(dlPath).size, 'Downloaded PDF size must be greater than 1000 bytes').toBeGreaterThan(1000);
      const header = fs.readFileSync(dlPath, { encoding: 'latin1' }).substring(0, 5);
      expect(header).toBe('%PDF-');

      // 10. Assert zero formatBytes or bad network errors up to this point
      monitor.assertNoErrors();

      // 11. Reset workflow for next cycle if not last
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
    console.log('[HEIC to PDF] Successfully completed 5 consecutive cycles!');
  });
});
