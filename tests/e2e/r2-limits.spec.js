import { test, expect } from '@playwright/test';
import { createSyntheticPdf, cleanupTempFiles } from './helpers/fixtures.js';
import { createRequestRecorder, assertClean } from './helpers/request-recorder.js';

test.describe('R2: Limit Enforcement', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('(a) Max file count (50 files): 51st rejected client-side with 0 PUTs', async ({ page }) => {
    // 50 files of 200 KB (keeps test fast while respecting 50 count limit)
    const initialFiles = [];
    for (let i = 1; i <= 50; i++) {
      initialFiles.push(createSyntheticPdf(`fcount_${String(i).padStart(3, '0')}.pdf`, 10 * 1024));
    }
    const extraFile = createSyntheticPdf('fcount_051_extra.pdf', 10 * 1024);

    const recorder = createRequestRecorder(page);
    await page.goto('/dev/upload-harness?tool=merge_pdf&concurrency=4');

    const fileInput = page.locator('[data-testid="file-input"]');
    await fileInput.setInputFiles(initialFiles);

    // Wait for all 50 files to reach stored state
    await expect(page.locator('[data-testid="stored-count"]')).toHaveText('50', { timeout: 120000 });

    const putsBeforeExtra = recorder.putCount();
    expect(putsBeforeExtra).toBe(50);

    // Add 51st file
    await fileInput.setInputFiles([extraFile]);

    // Verify 51st is rejected client-side
    const extraItem = page.locator('[data-testid="file-item"]').last();
    await expect(extraItem.locator('.item-name')).toContainText('fcount_051_extra.pdf');
    await expect(extraItem.locator('[data-testid="item-state"]')).toHaveText('rejected');
    await expect(extraItem.locator('[data-testid="item-error"]')).toContainText('max_files_exceeded');

    // Exactly 0 PUT requests sent for 51st file
    expect(recorder.putCount()).toBe(50);

    // 50 original files unaffected
    await expect(page.locator('[data-testid="stored-count"]')).toHaveText('50');

    const sessionId = await page.locator('[data-testid="session-id"]').textContent();
    await assertClean(page, sessionId, { expectedStored: 50 });
  });

  test('(b) Max total size (100 MB): 5th 24MB file rejected client-side with 0 PUTs', async ({ page }) => {
    // 4 files of 24 MB each = 96 MB total
    const files = [];
    for (let i = 1; i <= 4; i++) {
      files.push(createSyntheticPdf(`fsize_${i}.pdf`, 24 * 1024 * 1024));
    }
    const extraFile = createSyntheticPdf('fsize_5_extra.pdf', 24 * 1024 * 1024);

    const recorder = createRequestRecorder(page);
    await page.goto('/dev/upload-harness?tool=merge_pdf&concurrency=2');

    const fileInput = page.locator('[data-testid="file-input"]');
    await fileInput.setInputFiles(files);

    // Wait for 4 files to store (96 MB)
    await expect(page.locator('[data-testid="stored-count"]')).toHaveText('4', { timeout: 120000 });
    expect(recorder.putCount()).toBe(4);

    // Add 5th 24 MB file (would bring total to 120 MB > 100 MB limit)
    await fileInput.setInputFiles([extraFile]);

    const extraItem = page.locator('[data-testid="file-item"]').last();
    await expect(extraItem.locator('.item-name')).toContainText('fsize_5_extra.pdf');
    await expect(extraItem.locator('[data-testid="item-state"]')).toHaveText('rejected');
    await expect(extraItem.locator('[data-testid="item-error"]')).toContainText('total_bytes_exceeded');

    // Exactly 0 PUT requests sent for 5th file
    expect(recorder.putCount()).toBe(4);

    // 4 original files unaffected
    await expect(page.locator('[data-testid="stored-count"]')).toHaveText('4');

    const sessionId = await page.locator('[data-testid="session-id"]').textContent();
    await assertClean(page, sessionId, { expectedStored: 4 });
  });
});
