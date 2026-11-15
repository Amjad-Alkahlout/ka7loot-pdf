import { test, expect } from '@playwright/test';
import { getSamplePdf, cleanupTempFiles } from './helpers/fixtures.js';

test.describe('S11: Network Stall and Connection Drop Recovery', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('recovers from dropped connection without duplicate files', async ({ page }) => {
    const f1 = getSamplePdf('stall-recovery.pdf');

    let droppedOnce = false;
    await page.route('**/uploads/sessions/*/files/*', async (route) => {
      if (route.request().method() === 'PUT' && !droppedOnce) {
        droppedOnce = true;
        await route.abort('connectionfailed');
        return;
      }
      await route.continue();
    });

    await page.goto('/dev/upload-harness?tool=merge_pdf');

    await page.locator('[data-testid="file-input"]').setInputFiles([f1]);

    // File should retry and achieve stored
    await expect(page.locator('[data-testid="stored-count"]')).toHaveText('1', { timeout: 25000 });
    await expect(page.locator('[data-testid="item-state"]')).toHaveText('stored');

    // Query harness state endpoint to confirm exactly 1 file record exists in database
    const sessionId = (await page.locator('[data-testid="session-id"]').innerText()).trim();
    const stateRes = await page.request.get(`/dev/upload-harness/state/${sessionId}`);
    expect(stateRes.status()).toBe(200);
    const stateData = await stateRes.json();
    expect(stateData.files).toHaveLength(1);
    expect(stateData.files[0].status).toBe('stored');
  });
});
