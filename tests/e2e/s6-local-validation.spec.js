import { test, expect } from '@playwright/test';
import { getInvalidExtensionFile, getEmptyFile, cleanupTempFiles } from './helpers/fixtures.js';

test.describe('S6: Client-Side Local Validation', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('rejects unsupported extensions and empty files before upload', async ({ page }) => {
    const fInvalid = getInvalidExtensionFile('script.exe');
    const fEmpty = getEmptyFile('zero.pdf');

    await page.goto('/dev/upload-harness?tool=merge_pdf');

    await page.locator('[data-testid="file-input"]').setInputFiles([fInvalid, fEmpty]);

    const items = page.locator('[data-testid="file-item"]');
    await expect(items).toHaveCount(2);

    const states = page.locator('[data-testid="item-state"]');
    await expect(states.nth(0)).toHaveText('rejected');
    await expect(states.nth(1)).toHaveText('rejected');

    const errors = page.locator('[data-testid="item-error"]');
    await expect(errors.nth(0)).toHaveText('unsupported_extension');
    await expect(errors.nth(1)).toHaveText('file_empty');

    // No files reached stored
    await expect(page.locator('[data-testid="stored-count"]')).toHaveText('0');
  });
});
