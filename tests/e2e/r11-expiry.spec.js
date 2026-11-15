import { test, expect } from '@playwright/test';
import { getSamplePdf, cleanupTempFiles } from './helpers/fixtures.js';
import { createRequestRecorder, assertClean } from './helpers/request-recorder.js';

test.describe('R11: Session Expiry During Upload', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('handles 410 on expired session, recovers session, and completes upload cleanly', async ({ page }) => {
    const files = [];
    for (let i = 1; i <= 6; i++) {
      files.push(getSamplePdf(`r11_file_${i}.pdf`));
    }

    const recorder = createRequestRecorder(page);

    await page.goto('/dev/upload-harness?tool=merge_pdf&concurrency=1');

    const fileInput = page.locator('[data-testid="file-input"]');

    // Add first 3 files
    await fileInput.setInputFiles(files.slice(0, 3));
    await expect(page.locator('[data-testid="stored-count"]')).toHaveText('3', { timeout: 30000 });

    const oldSessionId = await page.locator('[data-testid="session-id"]').textContent();
    expect(oldSessionId).not.toBe('none');

    // Invalidate / expire old session via dev harness endpoint
    const expireRes = await page.evaluate(async (sid) => {
      const res = await fetch(`/dev/upload-harness/expire/${sid}`, { method: 'POST' });
      return { status: res.status, ok: res.ok };
    }, oldSessionId);
    expect(expireRes.status).toBe(200);

    // Add remaining 3 files; next upload attempt receives 410 Gone
    await fileInput.setInputFiles(files.slice(3));

    // Wait for 410 response on old session
    await page.waitForResponse((res) => res.status() === 410, { timeout: 15000 });

    // Call recoverSession to create new session and re-queue un-stored items
    await page.evaluate(async () => {
      await window.__uploadQueue.recoverSession();
    });

    // Wait for all 6 files to reach stored state in new session
    await expect(page.locator('[data-testid="stored-count"]')).toHaveText('6', { timeout: 45000 });

    const newSessionId = await page.locator('[data-testid="session-id"]').textContent();
    expect(newSessionId).not.toBe(oldSessionId);

    await assertClean(page, newSessionId, { expectedStored: 6 });
  });
});
