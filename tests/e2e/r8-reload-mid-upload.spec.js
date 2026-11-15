import { test, expect } from '@playwright/test';
import { getSamplePdf, cleanupTempFiles } from './helpers/fixtures.js';
import { createRequestRecorder, assertClean } from './helpers/request-recorder.js';

test.describe('R8: Page Reload Mid-Upload', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('resumes stored files on page reload and allows un-uploaded files to complete without duplicates', async ({ page }) => {
    const files = [];
    for (let i = 1; i <= 12; i++) {
      files.push(getSamplePdf(`r8_file_${String(i).padStart(2, '0')}.pdf`));
    }

    const recorder = createRequestRecorder(page);

    await page.goto('/dev/upload-harness?tool=merge_pdf&concurrency=2');

    // Add first 4 files
    const fileInput = page.locator('[data-testid="file-input"]');
    await fileInput.setInputFiles(files.slice(0, 4));

    // Wait until at least 3 files are stored
    await expect(page.locator('[data-testid="stored-count"]')).toHaveText('4', { timeout: 30000 });

    const sessionIdBeforeReload = await page.locator('[data-testid="session-id"]').textContent();

    // Reload page
    await page.reload();

    // Call resume on restored queue
    await page.evaluate(async () => {
      await window.__uploadQueue.resume();
    });

    // Assert: previously stored files appear in UI
    await expect(page.locator('[data-testid="stored-count"]')).toHaveText('4', { timeout: 15000 });
    const items = page.locator('[data-testid="file-item"]');
    await expect(items).toHaveCount(4);

    // Now add remaining 8 files
    const newFileInput = page.locator('[data-testid="file-input"]');
    await newFileInput.setInputFiles(files.slice(4));

    // Wait for all 12 files to reach stored state
    await expect(page.locator('[data-testid="stored-count"]')).toHaveText('12', { timeout: 60000 });

    const sessionIdAfter = await page.locator('[data-testid="session-id"]').textContent();
    expect(sessionIdAfter).toBe(sessionIdBeforeReload);

    await assertClean(page, sessionIdAfter, { expectedStored: 12 });
  });
});
