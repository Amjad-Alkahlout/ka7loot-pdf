import { test, expect } from '@playwright/test';
import { getSamplePdf, cleanupTempFiles } from './helpers/fixtures.js';

test.describe('S10: Rate Limiting & Backoff', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('pauses on 429 Retry-After and completes without data loss', async ({ page }) => {
    const f1 = getSamplePdf('throttle-test.pdf');

    let simulated429Once = false;
    await page.route('**/uploads/sessions/*/files/*', async (route) => {
      if (route.request().method() === 'PUT' && !simulated429Once) {
        simulated429Once = true;
        await route.fulfill({
          status: 429,
          headers: {
            'Content-Type': 'application/json',
            'Retry-After': '1',
          },
          body: JSON.stringify({ error_code: 'too_many_requests' }),
        });
        return;
      }
      await route.continue();
    });

    await page.goto('/dev/upload-harness?tool=merge_pdf');

    await page.locator('[data-testid="file-input"]').setInputFiles([f1]);

    // Item should pause and then retry after 1s
    await expect(page.locator('[data-testid="stored-count"]')).toHaveText('1', { timeout: 25000 });
    await expect(page.locator('[data-testid="item-state"]')).toHaveText('stored');
  });
});
