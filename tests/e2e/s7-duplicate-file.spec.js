import { test, expect } from '@playwright/test';
import { getSamplePdf, cleanupTempFiles } from './helpers/fixtures.js';

test.describe('S7: Duplicate Files and Idempotency', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('multiple files with identical names and contents are uploaded cleanly', async ({ page }) => {
    const f1 = getSamplePdf('duplicate.pdf');
    const f2 = getSamplePdf('duplicate-copy.pdf');

    await page.goto('/dev/upload-harness?tool=merge_pdf');

    await page.locator('[data-testid="file-input"]').setInputFiles([f1, f2]);

    await expect(page.locator('[data-testid="stored-count"]')).toHaveText('2', { timeout: 20000 });
    const states = page.locator('[data-testid="item-state"]');
    await expect(states.nth(0)).toHaveText('stored');
    await expect(states.nth(1)).toHaveText('stored');
  });
});
