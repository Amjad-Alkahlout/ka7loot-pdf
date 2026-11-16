import { test, expect } from '@playwright/test';
import os from 'node:os';
import fs from 'node:fs';
import path from 'node:path';
import { createRequestRecorder, assertClean } from '../e2e/helpers/request-recorder.js';
import { generateImages, generateSizedPdfs } from './helpers/pdf-helper.js';
import { monitorErrors, assertNoStalled } from './helpers/scenario-helper.js';

test.describe('S1: Session Creation 500 Failure Recovery for JPG and Merge', () => {
  test('S1-JPG: 500 on session creation -> banner shows, Retry recovers cleanly', async ({ page }) => {
    test.setTimeout(120000);
    const monitor = monitorErrors(page, { allowedStatuses: [500] });
    const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 's1-jpg-work-'));
    const files = generateImages(tempDir, 2, 's1_jpg');

    const recorder = createRequestRecorder(page);

    let failSessions = true;
    await page.route('**/uploads/sessions', async (route) => {
      if (route.request().method() === 'POST' && failSessions) {
        await route.fulfill({
          status: 500,
          contentType: 'application/json',
          body: JSON.stringify({ message: 'Internal Server Error' }),
        });
      } else {
        await route.continue();
      }
    });

    await page.goto('/jpg-to-pdf');

    const fileInput = page.locator('input[type="file"]').first();
    await fileInput.setInputFiles(files);

    const banner = page.locator('[data-testid="session-error-banner"]');
    await expect(banner).toBeVisible({ timeout: 30000 });

    // Step 1 never claims "Uploading" while in session_failed
    const step1Label = await page.locator('[data-step="1"]').innerText();
    expect(step1Label.toLowerCase()).not.toContain('uploading');

    // Items remain intact
    await expect(page.locator('[data-id]')).toHaveCount(2);

    // Turn off mock failure and click Retry
    failSessions = false;
    const retryBtn = banner.locator('button:has-text("Retry"), button:has-text("إعادة المحاولة")').first();
    await expect(retryBtn).toBeVisible();
    await retryBtn.click();

    // Banner disappears and uploads succeed
    await expect(banner).not.toBeVisible({ timeout: 15000 });
    await expect(page.locator(':has-text("2 Files")').first()).toBeVisible({ timeout: 30000 });
    await expect(page.locator('[data-id] >> text=Uploaded')).toHaveCount(2, { timeout: 60000 });

    const convertBtn = page.locator('button:has-text("Convert to PDF"), button:has-text("تحويل إلى PDF")').first();
    await expect(convertBtn).toBeEnabled({ timeout: 15000 });

    await assertNoStalled(page);

    const sessionId = await page.evaluate(() => window.__uploadQueue?.sessionId);
    const stats = await assertClean(page, sessionId, { expectedStored: 2 });
    expect(stats.sendStalls).toBe(0);
    expect(stats.awaitTimeouts).toBe(0);

    monitor.assertZeroErrors();
    fs.rmSync(tempDir, { recursive: true, force: true });
  });

  test('S1-Merge: 500 on session creation -> banner shows, Retry recovers cleanly', async ({ page }) => {
    test.setTimeout(120000);
    const monitor = monitorErrors(page, { allowedStatuses: [500] });
    const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 's1-merge-work-'));
    const sized = generateSizedPdfs(tempDir, 2, 's1_merge');
    const files = sized.map((p) => p.path);

    const recorder = createRequestRecorder(page);

    let failSessions = true;
    await page.route('**/uploads/sessions', async (route) => {
      if (route.request().method() === 'POST' && failSessions) {
        await route.fulfill({
          status: 500,
          contentType: 'application/json',
          body: JSON.stringify({ message: 'Internal Server Error' }),
        });
      } else {
        await route.continue();
      }
    });

    await page.goto('/merge-pdf');

    const fileInput = page.locator('input[type="file"]').first();
    await fileInput.setInputFiles(files);

    const banner = page.locator('[data-testid="session-error-banner"]');
    await expect(banner).toBeVisible({ timeout: 30000 });

    const step1Label = await page.locator('[data-step="1"]').innerText();
    expect(step1Label.toLowerCase()).not.toContain('uploading');

    await expect(page.locator('[data-id]')).toHaveCount(2);

    failSessions = false;
    const retryBtn = banner.locator('button:has-text("Retry"), button:has-text("إعادة المحاولة")').first();
    await expect(retryBtn).toBeVisible();
    await retryBtn.click();

    await expect(banner).not.toBeVisible({ timeout: 15000 });
    await expect(page.locator(':has-text("2 Files")').first()).toBeVisible({ timeout: 30000 });
    await expect(page.locator('[data-id] >> text=Uploaded')).toHaveCount(2, { timeout: 60000 });

    const mergeBtn = page.locator('button:has-text("Merge PDFs"), button:has-text("دمج ملفات PDF")').first();
    await expect(mergeBtn).toBeEnabled({ timeout: 15000 });

    await assertNoStalled(page);

    const sessionId = await page.evaluate(() => window.__uploadQueue?.sessionId);
    const stats = await assertClean(page, sessionId, { expectedStored: 2 });
    expect(stats.sendStalls).toBe(0);
    expect(stats.awaitTimeouts).toBe(0);

    monitor.assertZeroErrors();
    fs.rmSync(tempDir, { recursive: true, force: true });
  });
});
