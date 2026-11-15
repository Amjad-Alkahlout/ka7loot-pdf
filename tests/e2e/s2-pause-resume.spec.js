import { test, expect } from '@playwright/test';
import { getSamplePdf, cleanupTempFiles } from './helpers/fixtures.js';

test.describe('S2: Pause and Resume Online/Offline Flow', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('queues file while offline and resumes cleanly when online', async ({ page }) => {
    const f1 = getSamplePdf('pause-resume.pdf');

    await page.goto('/dev/upload-harness?tool=merge_pdf');

    // Toggle offline before adding files
    await page.locator('[data-testid="btn-toggle-online"]').click();
    await expect(page.locator('[data-testid="btn-toggle-online"]')).toHaveText('Toggle Online');

    // Add file
    await page.locator('[data-testid="file-input"]').setInputFiles([f1]);

    // Item must remain in queued state while offline
    const itemBadge = page.locator('[data-testid="item-state"]');
    await expect(itemBadge).toHaveText('queued');
    await expect(page.locator('[data-testid="stored-count"]')).toHaveText('0');

    // Wait a brief moment to prove no upload initiates while offline
    await page.waitForTimeout(1000);
    await expect(itemBadge).toHaveText('queued');

    // Toggle back online
    await page.locator('[data-testid="btn-toggle-online"]').click();
    await expect(page.locator('[data-testid="btn-toggle-online"]')).toHaveText('Toggle Offline');

    // Upload should start and finish
    await expect(page.locator('[data-testid="stored-count"]')).toHaveText('1', { timeout: 20000 });
    await expect(itemBadge).toHaveText('stored');
  });
});
