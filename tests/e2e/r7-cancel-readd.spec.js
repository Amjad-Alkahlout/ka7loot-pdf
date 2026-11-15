import { test, expect } from '@playwright/test';
import { getSamplePdf, cleanupTempFiles } from './helpers/fixtures.js';
import { createRequestRecorder, assertClean } from './helpers/request-recorder.js';

test.describe('R7: Cancel and Re-add During Upload', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('cancels in-flight upload, sends DELETE, and allows clean re-add to stored state', async ({ page }) => {
    const f1 = getSamplePdf('r7_file1.pdf');
    const f2 = getSamplePdf('r7_file2.pdf');
    const f3 = getSamplePdf('r7_file3.pdf');

    const recorder = createRequestRecorder(page);
    let f2Deleted = false;
    let deleteSeen = false;

    // Track DELETE request for file 2
    page.on('request', (req) => {
      if (req.method() === 'DELETE' && req.url().includes('/files/')) {
        deleteSeen = true;
      }
    });

    // Artificially delay file 2 PUT so we can cancel it mid-flight
    await page.route('**/uploads/sessions/*/files/*', async (route) => {
      const url = route.request().url();
      if (route.request().method() === 'PUT' && url.includes('r7_file2') && !f2Deleted) {
        // Wait to allow cancel event
        await new Promise((r) => setTimeout(r, 2000));
        await route.continue();
        return;
      }
      await route.continue();
    });

    await page.goto('/dev/upload-harness?tool=merge_pdf&concurrency=2');

    const fileInput = page.locator('[data-testid="file-input"]');
    await fileInput.setInputFiles([f1, f2, f3]);

    // Wait until session is established and file 2 is uploading
    await expect(page.locator('[data-testid="session-id"]')).not.toHaveText('none');
    const file2Item = page.locator('[data-testid="file-item"]').filter({ hasText: 'r7_file2.pdf' });
    await expect(file2Item).toBeVisible();

    const deletePromise = page.waitForRequest((req) => req.method() === 'DELETE' && req.url().includes('/files/'), { timeout: 15000 });

    // Cancel file 2
    f2Deleted = true;
    await page.evaluate(() => {
      const q = window.__uploadQueue;
      const f2 = q.items.find((i) => i.name === 'r7_file2.pdf');
      if (f2) {
        q.cancel(f2.id);
        q.remove(f2.id);
      }
    });

    await deletePromise;

    // Assert: file 2 removed from UI
    await expect(page.locator('[data-testid="file-item"]').filter({ hasText: 'r7_file2.pdf' })).toHaveCount(0);

    // Remaining 2 files complete
    await expect(page.locator('[data-testid="stored-count"]')).toHaveText('2', { timeout: 30000 });

    // Re-add file 2
    await fileInput.setInputFiles([f2]);

    // All 3 files now reach stored state
    await expect(page.locator('[data-testid="stored-count"]')).toHaveText('3', { timeout: 30000 });

    const sessionId = await page.locator('[data-testid="session-id"]').textContent();
    await assertClean(page, sessionId, { expectedStored: 3 });
  });
});
