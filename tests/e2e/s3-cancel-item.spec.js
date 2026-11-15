import { test, expect } from '@playwright/test';
import { getSamplePdf, cleanupTempFiles } from './helpers/fixtures.js';

test.describe('S3: Single Item Cancellation', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('cancelling one file leaves remaining files unaffected', async ({ page }) => {
    const f1 = getSamplePdf('keep.pdf');
    const f2 = getSamplePdf('cancel-me.pdf');

    await page.goto('/dev/upload-harness?tool=merge_pdf&concurrency=1');

    await page.locator('[data-testid="file-input"]').setInputFiles([f1, f2]);

    // Second item should be queued while first uploads
    const cancelButtons = page.locator('[data-testid="btn-cancel-item"]');
    await expect(cancelButtons).toHaveCount(2);

    // Cancel second item
    await cancelButtons.nth(1).click();

    // Verify second item transitioned to cancelled
    const states = page.locator('[data-testid="item-state"]');
    await expect(states.nth(1)).toHaveText('cancelled');

    // First item finishes successfully
    await expect(states.nth(0)).toHaveText('stored', { timeout: 20000 });
    await expect(page.locator('[data-testid="stored-count"]')).toHaveText('1');

    // Commit payload must only contain the kept file
    await page.locator('[data-testid="btn-commit"]').click();
    const payload = JSON.parse(await page.locator('[data-testid="commit-output"]').innerText());
    expect(payload.orderedFileIds).toHaveLength(1);
  });
});
