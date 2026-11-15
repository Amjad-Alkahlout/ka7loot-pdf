import { test, expect } from '@playwright/test';
import { getSamplePdf, cleanupTempFiles } from './helpers/fixtures.js';

test.describe('S1: Happy Path Upload Flow', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('uploads 3 valid files, tracks progress, and reaches stored state', async ({ page }) => {
    const f1 = getSamplePdf('file-1.pdf');
    const f2 = getSamplePdf('file-2.pdf');
    const f3 = getSamplePdf('file-3.pdf');

    await page.goto('/dev/upload-harness?tool=merge_pdf');
    await expect(page.locator('[data-testid="overall-phase"]')).toHaveText('idle');

    // Select 3 files via file input
    const fileInput = page.locator('[data-testid="file-input"]');
    await fileInput.setInputFiles([f1, f2, f3]);

    // Verify items appear in inventory
    const items = page.locator('[data-testid="file-item"]');
    await expect(items).toHaveCount(3);

    // Verify progress to stored
    await expect(page.locator('[data-testid="stored-count"]')).toHaveText('3', { timeout: 20000 });
    await expect(page.locator('[data-testid="overall-phase"]')).toHaveText('done');
    await expect(page.locator('[data-testid="progress-fill"]')).toHaveCSS('width', /.+/);

    // Verify commit payload
    await page.locator('[data-testid="btn-commit"]').click();
    const commitOutput = page.locator('[data-testid="commit-output"]');
    await expect(commitOutput).toBeVisible();
    const payloadText = await commitOutput.innerText();
    const payload = JSON.parse(payloadText);
    expect(payload.orderedFileIds).toHaveLength(3);
    expect(payload.sessionId).toBeTruthy();
  });
});
