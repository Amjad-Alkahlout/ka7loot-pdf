import { test, expect } from '@playwright/test';
import os from 'node:os';
import fs from 'node:fs';
import path from 'node:path';
import { getRealHeicFiles, cleanupTempFiles } from '../e2e/helpers/fixtures.js';
import { createRequestRecorder, assertClean } from '../e2e/helpers/request-recorder.js';
import { generateImages, generateSizedPdfs } from './helpers/pdf-helper.js';
import { monitorErrors, assertNoStalled } from './helpers/scenario-helper.js';

test.describe('BUG-10: CSRF 419 Refresh and Session 404 Recovery (app-api)', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  // ==========================================
  // SCENARIO 1: Corrupt XSRF Cookie -> 419 -> refresh -> 200 (exactly one retry)
  // ==========================================

  test('BUG-10-HEIC-1: Corrupt XSRF cookie -> 419 -> refresh -> success with exactly 1 retry', async ({ page }) => {
    test.setTimeout(120000);
    const monitor = monitorErrors(page, { allowedStatuses: [419] });
    const files = getRealHeicFiles(1, 'b10_heic_csrf');
    const recorder = createRequestRecorder(page);

    await page.goto('/heic-to-pdf');
    await page.waitForFunction(() => Boolean(window.__uploadQueue));

    // Corrupt the XSRF cookie in browser context
    await page.context().addCookies([
      { name: 'XSRF-TOKEN', value: 'corrupted_token', domain: '127.0.0.1', path: '/' },
    ]);
    await page.evaluate(() => {
      document.cookie = 'XSRF-TOKEN=corrupted_token; path=/';
    });

    let firstPutFailed = false;
    await page.route('**/uploads/sessions/*/files/*', async (route) => {
      if (route.request().method() === 'PUT') {
        if (!firstPutFailed) {
          firstPutFailed = true;
          await route.fulfill({
            status: 419,
            contentType: 'application/json',
            body: JSON.stringify({ message: 'CSRF token mismatch' }),
          });
          return;
        }
      }
      await route.continue();
    });

    const fileInput = page.locator('input[type="file"]').first();
    await fileInput.setInputFiles(files);

    // Wait for the file to finish uploading and reach stored state
    await expect(page.locator('[data-id] >> text=Uploaded')).toHaveCount(1, { timeout: 60000 });

    const sessionId = await page.evaluate(() => window.__uploadQueue?.sessionId);
    expect(sessionId).toBeTruthy();

    // Verify PUT requests: exactly 2 PUTs for the single file (1 initial 419, 1 retry 200)
    const putResponses = recorder.records.filter((r) => r.type === 'response' && r.method === 'PUT');
    expect(putResponses.length).toBe(2);
    expect(putResponses[0].status).toBe(419);
    expect(putResponses[1].status).toBe(200);

    // Exactly one retry
    expect(recorder.retryCount()).toBe(1);

    await assertNoStalled(page);
    await assertClean(page, sessionId, { expectedStored: 1 });
    monitor.assertZeroErrors();
  });

  test('BUG-10-JPG-1: Corrupt XSRF cookie -> 419 -> refresh -> success with exactly 1 retry', async ({ page }) => {
    test.setTimeout(120000);
    const monitor = monitorErrors(page, { allowedStatuses: [419] });
    const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'b10-jpg-work-'));
    const files = generateImages(tempDir, 1, 'b10_jpg_csrf');
    const recorder = createRequestRecorder(page);

    await page.goto('/jpg-to-pdf');
    await page.waitForFunction(() => Boolean(window.__uploadQueue));

    await page.context().addCookies([
      { name: 'XSRF-TOKEN', value: 'corrupted_token', domain: '127.0.0.1', path: '/' },
    ]);
    await page.evaluate(() => {
      document.cookie = 'XSRF-TOKEN=corrupted_token; path=/';
    });

    let firstPutFailed = false;
    await page.route('**/uploads/sessions/*/files/*', async (route) => {
      if (route.request().method() === 'PUT') {
        if (!firstPutFailed) {
          firstPutFailed = true;
          await route.fulfill({
            status: 419,
            contentType: 'application/json',
            body: JSON.stringify({ message: 'CSRF token mismatch' }),
          });
          return;
        }
      }
      await route.continue();
    });

    const fileInput = page.locator('input[type="file"]').first();
    await fileInput.setInputFiles(files);

    await expect(page.locator('[data-id] >> text=Uploaded')).toHaveCount(1, { timeout: 60000 });

    const sessionId = await page.evaluate(() => window.__uploadQueue?.sessionId);
    expect(sessionId).toBeTruthy();

    const putResponses = recorder.records.filter((r) => r.type === 'response' && r.method === 'PUT');
    expect(putResponses.length).toBe(2);
    expect(putResponses[0].status).toBe(419);
    expect(putResponses[1].status).toBe(200);
    expect(recorder.retryCount()).toBe(1);

    await assertNoStalled(page);
    await assertClean(page, sessionId, { expectedStored: 1 });
    monitor.assertZeroErrors();
    fs.rmSync(tempDir, { recursive: true, force: true });
  });

  test('BUG-10-Merge-1: Corrupt XSRF cookie -> 419 -> refresh -> success with exactly 1 retry', async ({ page }) => {
    test.setTimeout(120000);
    const monitor = monitorErrors(page, { allowedStatuses: [419] });
    const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'b10-merge-work-'));
    const sized = generateSizedPdfs(tempDir, 1, 'b10_m_csrf');
    const files = sized.map((p) => p.path);
    const recorder = createRequestRecorder(page);

    await page.goto('/merge-pdf');
    await page.waitForFunction(() => Boolean(window.__uploadQueue));

    await page.context().addCookies([
      { name: 'XSRF-TOKEN', value: 'corrupted_token', domain: '127.0.0.1', path: '/' },
    ]);
    await page.evaluate(() => {
      document.cookie = 'XSRF-TOKEN=corrupted_token; path=/';
    });

    let firstPutFailed = false;
    await page.route('**/uploads/sessions/*/files/*', async (route) => {
      if (route.request().method() === 'PUT') {
        if (!firstPutFailed) {
          firstPutFailed = true;
          await route.fulfill({
            status: 419,
            contentType: 'application/json',
            body: JSON.stringify({ message: 'CSRF token mismatch' }),
          });
          return;
        }
      }
      await route.continue();
    });

    const fileInput = page.locator('input[type="file"]').first();
    await fileInput.setInputFiles(files);

    await expect(page.locator('[data-id] >> text=Uploaded')).toHaveCount(1, { timeout: 60000 });

    const sessionId = await page.evaluate(() => window.__uploadQueue?.sessionId);
    expect(sessionId).toBeTruthy();

    const putResponses = recorder.records.filter((r) => r.type === 'response' && r.method === 'PUT');
    expect(putResponses.length).toBe(2);
    expect(putResponses[0].status).toBe(419);
    expect(putResponses[1].status).toBe(200);
    expect(recorder.retryCount()).toBe(1);

    await assertNoStalled(page);
    await assertClean(page, sessionId, { expectedStored: 1 });
    monitor.assertZeroErrors();
    fs.rmSync(tempDir, { recursive: true, force: true });
  });

  // ==========================================
  // SCENARIO 2: Delete session cookie mid-upload -> 419 -> refresh -> 404 -> recoverSession()
  // ==========================================

  test('BUG-10-HEIC-2: Delete session cookie mid-upload -> 419 -> refresh -> 404 -> recoverSession() (EN)', async ({ page }) => {
    test.setTimeout(120000);
    const monitor = monitorErrors(page, { allowedStatuses: [419, 404] });
    const files = getRealHeicFiles(2, 'b10_heic_rec');
    const recorder = createRequestRecorder(page);

    await page.goto('/heic-to-pdf');
    await page.waitForFunction(() => Boolean(window.__uploadQueue));

    // Sequential uploads
    await page.evaluate(() => {
      if (window.__uploadQueue) window.__uploadQueue.concurrency = 1;
    });

    // On second PUT attempt, clear session cookie so it gets 419, refreshes, then 404
    let putCount = 0;
    await page.route('**/uploads/sessions/*/files/*', async (route) => {
      if (route.request().method() === 'PUT') {
        putCount++;
        if (putCount === 2) {
          const cookies = await page.context().cookies();
          const xsrf = cookies.find((c) => c.name === 'XSRF-TOKEN');
          await page.context().clearCookies();
          if (xsrf) {
            await page.context().addCookies([xsrf]);
          }
        }
      }
      await route.continue();
    });

    const fileInput = page.locator('input[type="file"]').first();
    await fileInput.setInputFiles(files);

    // Wait for the 404 response on the second file
    await page.waitForResponse((res) => res.request().method() === 'PUT' && res.status() === 404, { timeout: 30000 });

    // Assert visible i18n message in English and no stalled text
    const errorBannerText = page.locator('span[x-text="errorMessage"]');
    await expect(errorBannerText).toBeVisible({ timeout: 15000 });
    await expect(errorBannerText).toHaveText('Your upload session has expired. Please refresh the page.');
    await assertNoStalled(page);

    const oldSessionId = await page.evaluate(() => window.__uploadQueue?.sessionId);

    // Call recoverSession() to establish new session and re-queue items
    await page.evaluate(async () => {
      await window.__uploadQueue.recoverSession();
    });

    // Wait for both files to reach stored state in new session
    await expect(page.locator('[data-id] >> text=Uploaded')).toHaveCount(2, { timeout: 60000 });

    const newSessionId = await page.evaluate(() => window.__uploadQueue?.sessionId);
    expect(newSessionId).toBeTruthy();
    expect(newSessionId).not.toBe(oldSessionId);

    // Verify all files stored in new session, clean final state
    await assertClean(page, newSessionId, { expectedStored: 2 });
    await assertNoStalled(page);
    monitor.assertZeroErrors();
  });

  test('BUG-10-JPG-2: Delete session cookie mid-upload -> 419 -> refresh -> 404 -> recoverSession() (EN)', async ({ page }) => {
    test.setTimeout(120000);
    const monitor = monitorErrors(page, { allowedStatuses: [419, 404] });
    const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'b10-jpg-rec-'));
    const files = generateImages(tempDir, 2, 'b10_jpg_rec');
    const recorder = createRequestRecorder(page);

    await page.goto('/jpg-to-pdf');
    await page.waitForFunction(() => Boolean(window.__uploadQueue));

    await page.evaluate(() => {
      if (window.__uploadQueue) window.__uploadQueue.concurrency = 1;
    });

    let putCount = 0;
    await page.route('**/uploads/sessions/*/files/*', async (route) => {
      if (route.request().method() === 'PUT') {
        putCount++;
        if (putCount === 2) {
          const cookies = await page.context().cookies();
          const xsrf = cookies.find((c) => c.name === 'XSRF-TOKEN');
          await page.context().clearCookies();
          if (xsrf) {
            await page.context().addCookies([xsrf]);
          }
        }
      }
      await route.continue();
    });

    const fileInput = page.locator('input[type="file"]').first();
    await fileInput.setInputFiles(files);

    await page.waitForResponse((res) => res.request().method() === 'PUT' && res.status() === 404, { timeout: 30000 });

    const errorBannerText = page.locator('span[x-text="errorMessage"]');
    await expect(errorBannerText).toBeVisible({ timeout: 15000 });
    await expect(errorBannerText).toHaveText('Your upload session has expired. Please refresh the page.');
    await assertNoStalled(page);

    const oldSessionId = await page.evaluate(() => window.__uploadQueue?.sessionId);

    await page.evaluate(async () => {
      await window.__uploadQueue.recoverSession();
    });

    await expect(page.locator('[data-id] >> text=Uploaded')).toHaveCount(2, { timeout: 60000 });

    const newSessionId = await page.evaluate(() => window.__uploadQueue?.sessionId);
    expect(newSessionId).toBeTruthy();
    expect(newSessionId).not.toBe(oldSessionId);

    await assertClean(page, newSessionId, { expectedStored: 2 });
    await assertNoStalled(page);
    monitor.assertZeroErrors();
    fs.rmSync(tempDir, { recursive: true, force: true });
  });

  test('BUG-10-Merge-2: Delete session cookie mid-upload -> 419 -> refresh -> 404 -> recoverSession() (AR)', async ({ page }) => {
    test.setTimeout(120000);
    const monitor = monitorErrors(page, { allowedStatuses: [419, 404] });
    const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'b10-merge-rec-'));
    const sized = generateSizedPdfs(tempDir, 2, 'b10_m_rec');
    const files = sized.map((p) => p.path);
    const recorder = createRequestRecorder(page);

    // Switch to Arabic locale
    await page.goto('/lang/ar');
    await page.goto('/merge-pdf');
    await page.waitForFunction(() => Boolean(window.__uploadQueue));

    await page.evaluate(() => {
      if (window.__uploadQueue) window.__uploadQueue.concurrency = 1;
    });

    let putCount = 0;
    await page.route('**/uploads/sessions/*/files/*', async (route) => {
      if (route.request().method() === 'PUT') {
        putCount++;
        if (putCount === 2) {
          const cookies = await page.context().cookies();
          const xsrf = cookies.find((c) => c.name === 'XSRF-TOKEN');
          await page.context().clearCookies();
          if (xsrf) {
            await page.context().addCookies([xsrf]);
          }
        }
      }
      await route.continue();
    });

    const fileInput = page.locator('input[type="file"]').first();
    await fileInput.setInputFiles(files);

    await page.waitForResponse((res) => res.request().method() === 'PUT' && res.status() === 404, { timeout: 30000 });

    // Assert visible i18n message in Arabic and no stalled text
    const errorBannerText = page.locator('span[x-text="errorMessage"]');
    await expect(errorBannerText).toBeVisible({ timeout: 15000 });
    await expect(errorBannerText).toHaveText('انتهت صلاحية جلسة الرفع. يرجى تحديث الصفحة.');
    await assertNoStalled(page);

    const oldSessionId = await page.evaluate(() => window.__uploadQueue?.sessionId);

    await page.evaluate(async () => {
      await window.__uploadQueue.recoverSession();
    });

    // In Arabic UI, 'تم الرفع' indicates uploaded state
    await expect(page.locator('[data-id] >> text=تم الرفع')).toHaveCount(2, { timeout: 60000 });

    const newSessionId = await page.evaluate(() => window.__uploadQueue?.sessionId);
    expect(newSessionId).toBeTruthy();
    expect(newSessionId).not.toBe(oldSessionId);

    await assertClean(page, newSessionId, { expectedStored: 2 });
    await assertNoStalled(page);
    monitor.assertZeroErrors();
    fs.rmSync(tempDir, { recursive: true, force: true });
  });
});
