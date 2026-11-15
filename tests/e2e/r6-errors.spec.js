import { test, expect } from '@playwright/test';
import { getSamplePdf, createTempFile, cleanupTempFiles } from './helpers/fixtures.js';
import { createRequestRecorder, assertClean } from './helpers/request-recorder.js';

test.describe('R6: Server Error Recovery', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('(a) 500 Internal Server Error retries with backoff and succeeds on attempt 2', async ({ page }) => {
    const file = getSamplePdf('r6_500.pdf');
    const recorder = createRequestRecorder(page);
    let attempted = false;

    await page.route('**/uploads/sessions/*/files/*', async (route) => {
      if (route.request().method() === 'PUT') {
        if (!attempted) {
          attempted = true;
          await route.fulfill({
            status: 500,
            contentType: 'application/json',
            body: JSON.stringify({ message: 'Internal Server Error' }),
          });
          return;
        }
      }
      await route.continue();
    });

    await page.goto('/dev/upload-harness?tool=merge_pdf&concurrency=1');
    await page.locator('[data-testid="file-input"]').setInputFiles([file]);

    await expect(page.locator('[data-testid="stored-count"]')).toHaveText('1', { timeout: 30000 });
    expect(recorder.putCount()).toBe(2);

    const sessionId = await page.locator('[data-testid="session-id"]').textContent();
    await assertClean(page, sessionId, { expectedStored: 1 });
  });

  test('(b) 429 Too Many Requests pauses queue and resumes after Retry-After', async ({ page }) => {
    const file = getSamplePdf('r6_429.pdf');
    const recorder = createRequestRecorder(page);
    let rateLimited = false;

    await page.route('**/uploads/sessions/*/files/*', async (route) => {
      if (route.request().method() === 'PUT') {
        if (!rateLimited) {
          rateLimited = true;
          await route.fulfill({
            status: 429,
            headers: { 'Retry-After': '2' },
            contentType: 'application/json',
            body: JSON.stringify({ message: 'Too Many Requests' }),
          });
          return;
        }
      }
      await route.continue();
    });

    await page.goto('/dev/upload-harness?tool=merge_pdf&concurrency=1');
    await page.locator('[data-testid="file-input"]').setInputFiles([file]);

    await expect(page.locator('[data-testid="stored-count"]')).toHaveText('1', { timeout: 30000 });
    // 1 rate-limited attempt + 1 successful resumed attempt = 2 PUTs
    expect(recorder.putCount()).toBe(2);

    const sessionId = await page.locator('[data-testid="session-id"]').textContent();
    await assertClean(page, sessionId, { expectedStored: 1 });
  });

  test('(c) 413 Payload Too Large marks file file_too_large without retry', async ({ page }) => {
    const file = getSamplePdf('r6_413.pdf');
    const recorder = createRequestRecorder(page);

    await page.route('**/uploads/sessions/*/files/*', async (route) => {
      if (route.request().method() === 'PUT') {
        await route.fulfill({
          status: 413,
          contentType: 'application/json',
          body: JSON.stringify({ message: 'Payload Too Large' }),
        });
        return;
      }
      await route.continue();
    });

    await page.goto('/dev/upload-harness?tool=merge_pdf&concurrency=1');
    await page.locator('[data-testid="file-input"]').setInputFiles([file]);

    const item = page.locator('[data-testid="file-item"]').first();
    await expect(item.locator('[data-testid="item-state"]')).toHaveText('rejected', { timeout: 15000 });
    await expect(item.locator('[data-testid="item-error"]')).toContainText('file_too_large');

    expect(recorder.putCount()).toBe(1);

    const sessionId = await page.locator('[data-testid="session-id"]').textContent();
    await assertClean(page, sessionId, { expectedStored: 0 });
  });

  test('(d) 422 Unprocessable Content (real non-HEIC disguised as .heic) marks file rejected with 1 PUT and 0 retries', async ({ page }) => {
    // PDF file disguised with .heic extension uploaded to heic_to_pdf tool
    const fakeHeic = createTempFile('r6_fake.heic', '%PDF-1.4 Fake HEIC contents');
    const recorder = createRequestRecorder(page);

    await page.goto('/dev/upload-harness?tool=heic_to_pdf&concurrency=1');
    await page.locator('[data-testid="file-input"]').setInputFiles([fakeHeic]);

    const item = page.locator('[data-testid="file-item"]').first();
    await expect(item.locator('[data-testid="item-state"]')).toHaveText('rejected', { timeout: 15000 });
    await expect(item.locator('[data-testid="item-error"]')).toHaveText('unsupported_mime');

    expect(recorder.putCount()).toBe(1);
    expect(recorder.retryCount()).toBe(0);

    const sessionId = await page.locator('[data-testid="session-id"]').textContent();
    await assertClean(page, sessionId, { expectedStored: 0 });
  });

  test('(e) CSRF 419 refreshes token and retries with at most 2 PUTs', async ({ page }) => {
    const file = getSamplePdf('r6_csrf.pdf');
    const recorder = createRequestRecorder(page);
    let csrfFailed = false;

    await page.route('**/uploads/sessions/*/files/*', async (route) => {
      if (route.request().method() === 'PUT') {
        if (!csrfFailed) {
          csrfFailed = true;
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

    await page.goto('/dev/upload-harness?tool=merge_pdf&concurrency=1');
    await page.locator('[data-testid="file-input"]').setInputFiles([file]);

    await expect(page.locator('[data-testid="stored-count"]')).toHaveText('1', { timeout: 30000 });
    expect(recorder.putCount()).toBeLessThanOrEqual(2);

    const sessionId = await page.locator('[data-testid="session-id"]').textContent();
    await assertClean(page, sessionId, { expectedStored: 1 });
  });
});
