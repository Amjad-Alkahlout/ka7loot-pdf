import { test, expect } from '@playwright/test';
import { getSampleHeic, cleanupTempFiles } from './helpers/fixtures.js';

test.describe('S9: HEIC Thumbnails Flow', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('generates and renders thumbnail image for HEIC upload', async ({ page }) => {
    const fHeic = getSampleHeic('photo-thumb.heic');

    await page.goto('/dev/upload-harness?tool=heic_to_pdf');

    await page.locator('[data-testid="file-input"]').setInputFiles([fHeic]);

    // File reaches stored first
    await expect(page.locator('[data-testid="stored-count"]')).toHaveText('1', { timeout: 20000 });
    await expect(page.locator('[data-testid="item-state"]')).toHaveText('stored');

    // Polling picks up ready thumbnail rendered as <img>
    const thumbImg = page.locator('[data-testid="item-thumb"]');
    await expect(thumbImg).toBeVisible({ timeout: 30000 });

    const src = await thumbImg.getAttribute('src');
    expect(src).toContain('/thumbnail');

    // Verify thumbnail endpoint returns valid image
    const thumbRes = await page.request.get(src);
    expect(thumbRes.status()).toBe(200);
    expect(thumbRes.headers()['content-type']).toBe('image/jpeg');
  });
});
