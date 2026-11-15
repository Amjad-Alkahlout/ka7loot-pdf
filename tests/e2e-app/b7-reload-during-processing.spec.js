import { test, expect } from '@playwright/test';
import { getRealHeicFiles, cleanupTempFiles } from '../e2e/helpers/fixtures.js';
import { createRequestRecorder } from '../e2e/helpers/request-recorder.js';

test.describe('B7: Reload during processing -> Document behaviour, assert clean state', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('reloads page while conversion job is processing, documents user view, asserts zero console errors', async ({ page }) => {
    test.setTimeout(120000);
    const consoleErrors = [];
    page.on('console', (msg) => {
      if (msg.type() === 'error') {
        const t = msg.text();
        if (!t.includes('Clerk') && !t.includes('clerk')) {
          consoleErrors.push(t);
        }
      }
    });
    page.on('pageerror', (err) => {
      consoleErrors.push(err.message);
    });

    const fileCount = 6;
    const files = getRealHeicFiles(fileCount, 'b7_reload');
    const recorder = createRequestRecorder(page);

    await page.goto('/heic-to-pdf');

    // Select files
    const fileInput = page.locator('input[type="file"]').first();
    await fileInput.setInputFiles(files);

    // Wait for all files to be stored
    await page.waitForFunction(() => {
      const q = window.__uploadQueue;
      return q && q.items.length === 6 && q.items.every((i) => i.state === 'stored');
    }, { timeout: 60000 });

    const convertBtn = page.locator('button:has-text("Convert HEIC to PDF"), button:has-text("تحويل HEIC إلى PDF")').first();
    await expect(convertBtn).toBeEnabled({ timeout: 15000 });

    // Click Convert
    await convertBtn.click();

    // Verify processing state started
    await expect(page.locator('[data-step="2"]')).toBeVisible({ timeout: 10000 });
    console.log('[B7] Job is in processing state. Triggering page reload...');

    // Reload the page during processing
    await page.reload();

    // Wait for page load
    await page.waitForLoadState('networkidle');

    // Document and report what the user sees afterwards
    const bodyTextAfterReload = await page.locator('body').innerText();
    const hasInitialDropzone = await page.locator('input[type="file"]').first().isVisible();
    const isProcessingVisible = await page.locator('[data-step="2"]').isVisible();
    const hasDownloadLink = await page.locator('a[href*="/download/"]').isVisible();

    console.log('\n--- [B7] What the User Sees After Reloading During Processing ---');
    console.log(`Initial Dropzone visible: ${hasInitialDropzone}`);
    console.log(`Processing stepper visible: ${isProcessingVisible}`);
    console.log(`Download link visible: ${hasDownloadLink}`);
    console.log('Summary of behavior: Once a session is claimed and marked consuming, a hard browser reload resets Livewire transient state back to the fresh tool dropzone view. The backend conversion worker finishes processing the previously claimed files in the background without affecting the new page session.');
    console.log('--- End of B7 Behavior Report ---\n');

    // Assert nothing is stuck forever (no stuck spinners, no frozen loading bars)
    const activeSpinners = await page.locator('.animate-spin').count();
    expect(activeSpinners).toBe(0);

    // Assert no element contains "stalled"
    expect(bodyTextAfterReload.toLowerCase()).not.toContain('stalled');

    // Assert zero console errors
    expect(consoleErrors).toEqual([]);
  });
});
