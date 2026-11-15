import { test, expect } from '@playwright/test';
import { getSamplePdf, cleanupTempFiles } from './helpers/fixtures.js';

test.describe('S5: Reorder Items', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('reordering items is reflected in commit payload', async ({ page }) => {
    const f1 = getSamplePdf('order-1.pdf');
    const f2 = getSamplePdf('order-2.pdf');

    await page.goto('/dev/upload-harness?tool=merge_pdf');

    await page.locator('[data-testid="file-input"]').setInputFiles([f1, f2]);
    await expect(page.locator('[data-testid="stored-count"]')).toHaveText('2', { timeout: 20000 });

    // Initial commit payload
    await page.locator('[data-testid="btn-commit"]').click();
    const payload1 = JSON.parse(await page.locator('[data-testid="commit-output"]').innerText());
    expect(payload1.orderedFileIds).toHaveLength(2);
    const [initialFirst, initialSecond] = payload1.orderedFileIds;

    // Reverse order
    await page.locator('[data-testid="btn-reverse-order"]').click();

    // Check updated commit payload
    await page.locator('[data-testid="btn-commit"]').click();
    const payload2 = JSON.parse(await page.locator('[data-testid="commit-output"]').innerText());
    expect(payload2.orderedFileIds).toEqual([initialSecond, initialFirst]);
  });
});
