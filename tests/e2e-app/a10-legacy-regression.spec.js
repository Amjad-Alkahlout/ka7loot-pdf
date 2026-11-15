import { test, expect } from '@playwright/test';
import os from 'node:os';
import fs from 'node:fs';
import path from 'node:path';
import { getRealHeicFiles, cleanupTempFiles } from '../e2e/helpers/fixtures.js';
import { downloadResultPdf, getPdfPageCount } from './helpers/pdf-helper.js';

test.describe('A10: Legacy Livewire Flow Regression -> 3 Real HEICs Convert', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('converts 3 real HEIC files using the legacy Livewire flow without errors', async ({ page }) => {
    test.setTimeout(180000);
    const files = getRealHeicFiles(3, 'a10_legacy');
    const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'a10-dl-'));

    await page.goto('/heic-to-pdf');

    // On legacy page, the input uses newFiles
    const input = page.locator('input[type="file"]').first();
    await input.setInputFiles(files);

    // Wait for legacy files to be accepted and displayed
    await expect(page.locator('.drag-handle')).toHaveCount(3, { timeout: 60000 });

    // Click legacy Convert button
    const convertBtn = page.locator('button[wire\\:click="process"]').first();
    await expect(convertBtn).toBeEnabled({ timeout: 15000 });
    await convertBtn.click();

    // Wait for completion
    await expect(page.locator('a[href*="/download/"]').first()).toBeVisible({ timeout: 120000 });

    // Download PDF and assert exactly 3 pages
    const downloadedPdf = await downloadResultPdf(page, tempDir);
    const pages = getPdfPageCount(downloadedPdf);
    expect(pages, `Expected downloaded PDF to have 3 pages, found ${pages}`).toBe(3);

    // Assert no element contains "stalled"
    const bodyText = await page.locator('body').innerText();
    expect(bodyText.toLowerCase()).not.toContain('stalled');

    fs.rmSync(tempDir, { recursive: true, force: true });
  });
});
