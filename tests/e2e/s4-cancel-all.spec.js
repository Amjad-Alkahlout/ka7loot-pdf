import { test, expect } from '@playwright/test';
import { getSamplePdf, cleanupTempFiles } from './helpers/fixtures.js';

test.describe('S4: Cancel All Uploads', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('cancels all uploads and deletes the session', async ({ page }) => {
    const f1 = getSamplePdf('c1.pdf');
    const f2 = getSamplePdf('c2.pdf');
    const f3 = getSamplePdf('c3.pdf');

    await page.goto('/dev/upload-harness?tool=merge_pdf&concurrency=1');

    await page.locator('[data-testid="file-input"]').setInputFiles([f1, f2, f3]);

    // Click cancel all immediately
    await page.locator('[data-testid="btn-cancel-all"]').click();

    // Verify session ID reset to none
    await expect(page.locator('[data-testid="session-id"]')).toHaveText('none');

    // All items should be cancelled
    const states = page.locator('[data-testid="item-state"]');
    const count = await states.count();
    for (let i = 0; i < count; i++) {
      await expect(states.nth(i)).toHaveText('cancelled');
    }
  });
});
