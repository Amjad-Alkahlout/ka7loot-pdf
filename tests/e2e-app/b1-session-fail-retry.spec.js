import { test, expect } from '@playwright/test';
import { getRealHeicFiles, cleanupTempFiles } from '../e2e/helpers/fixtures.js';
import { createRequestRecorder, assertClean } from '../e2e/helpers/request-recorder.js';

test.describe('B1: Session creation failure recovery', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('B1-1: 500 on POST /uploads/sessions -> banner shows, no endless Uploading, items intact, Retry recovers', async ({ page }) => {
    test.setTimeout(120000);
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

    const fileCount = 2;
    const files = getRealHeicFiles(fileCount, 'b1_500');
    const recorder = createRequestRecorder(page);

    // Mock 500 failure on session creation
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

    await page.goto('/heic-to-pdf');
    await page.waitForFunction(() => Boolean(window.__uploadQueue));

    // Select files
    const fileInput = page.locator('input[type="file"]').first();
    await fileInput.setInputFiles(files);

    // Wait for session error banner to appear
    const banner = page.locator('[data-testid="session-error-banner"]');
    await expect(banner).toBeVisible({ timeout: 30000 });

    // Step 1 never claims "Uploading" while in session_failed
    const step1Label = page.locator('[data-step="1"]').innerText();
    const labelText = await step1Label;
    expect(labelText.toLowerCase()).not.toContain('uploading');

    // Assert items are not lost (both items remain in grid)
    await expect(page.locator('[data-id]')).toHaveCount(fileCount);

    // Disable route interception so next session creation succeeds
    failSessions = false;

    // Click Retry button
    const retryBtn = page.locator('[data-testid="retry-session-btn"]').first();
    await expect(retryBtn).toBeVisible();
    await retryBtn.click();

    // Verify upload resumes and completes
    await expect(page.locator('[data-id] >> text=Uploaded')).toHaveCount(fileCount, { timeout: 60000 });
    await expect(banner).not.toBeVisible();

    // Verify Convert button becomes enabled
    const convertBtn = page.locator('button:has-text("Convert HEIC to PDF"), button:has-text("تحويل HEIC إلى PDF")').first();
    await expect(convertBtn).toBeEnabled({ timeout: 15000 });

    // Universal assertions
    const bodyText = await page.locator('body').innerText();
    expect(bodyText.toLowerCase()).not.toContain('stalled');

    const sessionId = await page.evaluate(() => window.__uploadQueue?.sessionId);
    const stats = await assertClean(page, sessionId, { expectedStored: fileCount });
    expect(stats.sendStalls).toBe(0);
    expect(stats.awaitTimeouts).toBe(0);

    // Remove expected 500 network console errors for mocked 500 route
    const filteredErrors = consoleErrors.filter((e) => !e.includes('500') && !e.includes('Internal Server Error') && !e.includes('/uploads/sessions'));
    expect(filteredErrors).toEqual([]);
  });

  test('B1-2: route.abort on POST /uploads/sessions -> banner shows, no endless Uploading, items intact, Retry recovers', async ({ page }) => {
    test.setTimeout(120000);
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

    const fileCount = 2;
    const files = getRealHeicFiles(fileCount, 'b1_abort');
    const recorder = createRequestRecorder(page);

    // Mock network abort failure on session creation
    let failSessions = true;
    await page.route('**/uploads/sessions', async (route) => {
      if (route.request().method() === 'POST' && failSessions) {
        await route.abort('failed');
      } else {
        await route.continue();
      }
    });

    await page.goto('/heic-to-pdf');
    await page.waitForFunction(() => Boolean(window.__uploadQueue));

    // Select files
    const fileInput = page.locator('input[type="file"]').first();
    await fileInput.setInputFiles(files);

    // Wait for session error banner to appear
    const banner = page.locator('[data-testid="session-error-banner"]');
    await expect(banner).toBeVisible({ timeout: 30000 });

    // Step 1 never claims "Uploading" while in session_failed
    const step1Label = await page.locator('[data-step="1"]').innerText();
    expect(step1Label.toLowerCase()).not.toContain('uploading');

    // Assert items are not lost (both items remain in grid)
    await expect(page.locator('[data-id]')).toHaveCount(fileCount);

    // Disable route interception so next session creation succeeds
    failSessions = false;

    // Click Retry button
    const retryBtn = page.locator('[data-testid="retry-session-btn"]').first();
    await expect(retryBtn).toBeVisible();
    await retryBtn.click();

    // Verify upload resumes and completes
    await expect(page.locator('[data-id] >> text=Uploaded')).toHaveCount(fileCount, { timeout: 60000 });
    await expect(banner).not.toBeVisible();

    // Verify Convert button becomes enabled
    const convertBtn = page.locator('button:has-text("Convert HEIC to PDF"), button:has-text("تحويل HEIC إلى PDF")').first();
    await expect(convertBtn).toBeEnabled({ timeout: 15000 });

    // Universal assertions
    const bodyText = await page.locator('body').innerText();
    expect(bodyText.toLowerCase()).not.toContain('stalled');

    const sessionId = await page.evaluate(() => window.__uploadQueue?.sessionId);
    const stats = await assertClean(page, sessionId, { expectedStored: fileCount });
    expect(stats.sendStalls).toBe(0);
    expect(stats.awaitTimeouts).toBe(0);

    const filteredErrors = consoleErrors.filter((e) => !e.includes('net::ERR_FAILED') && !e.includes('Failed to load resource') && !e.includes('/uploads/sessions'));
    expect(filteredErrors).toEqual([]);
  });
});
