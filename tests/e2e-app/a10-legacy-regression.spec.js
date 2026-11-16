import { test, expect } from '@playwright/test';
import os from 'node:os';
import fs from 'node:fs';
import path from 'node:path';
import { getRealHeicFiles, cleanupTempFiles } from '../e2e/helpers/fixtures.js';
import { downloadResultPdf, getPdfPageCount, generateImages, generateSizedPdfs } from './helpers/pdf-helper.js';
import { monitorErrors, assertNoStalled } from './helpers/scenario-helper.js';

test.describe('A10: Legacy Livewire Flow Regression with Flags OFF', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('A10-HEIC: converts 3 real HEIC files using the legacy Livewire flow without errors', async ({ page }) => {
    test.setTimeout(180000);
    const monitor = monitorErrors(page);
    const files = getRealHeicFiles(3, 'a10_heic_legacy');
    const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'a10-heic-dl-'));

    await page.goto('/heic-to-pdf');

    const input = page.locator('input[type="file"]').first();
    await input.setInputFiles(files);

    // Wait for legacy files to be accepted and displayed
    await expect(page.locator('.drag-handle')).toHaveCount(3, { timeout: 60000 });

    const convertBtn = page.locator('button[wire\\:click="process"]').first();
    await expect(convertBtn).toBeEnabled({ timeout: 15000 });
    await convertBtn.click();

    await expect(page.locator('a[href*="/download/"]').first()).toBeVisible({ timeout: 120000 });
    const downloadedPdf = await downloadResultPdf(page, tempDir);
    const pages = getPdfPageCount(downloadedPdf);
    expect(pages, `Expected downloaded PDF to have 3 pages, found ${pages}`).toBe(3);

    await assertNoStalled(page);
    monitor.assertZeroErrors();
    fs.rmSync(tempDir, { recursive: true, force: true });
  });

  test('A10-JPG: converts 3 images using the legacy Livewire flow without errors', async ({ page }) => {
    test.setTimeout(180000);
    const monitor = monitorErrors(page);
    const workDir = fs.mkdtempSync(path.join(os.tmpdir(), 'a10-jpg-work-'));
    const files = generateImages(workDir, 3, 'a10_jpg_legacy');
    const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'a10-jpg-dl-'));

    await page.goto('/jpg-to-pdf');

    const input = page.locator('input[type="file"]').first();
    await input.setInputFiles(files);

    await expect(page.locator('.drag-handle')).toHaveCount(3, { timeout: 60000 });

    const convertBtn = page.locator('button[wire\\:click="process"]').first();
    await expect(convertBtn).toBeEnabled({ timeout: 15000 });
    await convertBtn.click();

    await expect(page.locator('a[href*="/download/"]').first()).toBeVisible({ timeout: 120000 });
    const downloadedPdf = await downloadResultPdf(page, tempDir);
    const pages = getPdfPageCount(downloadedPdf);
    expect(pages, `Expected downloaded PDF to have 3 pages, found ${pages}`).toBe(3);

    await assertNoStalled(page);
    monitor.assertZeroErrors();
    fs.rmSync(workDir, { recursive: true, force: true });
    fs.rmSync(tempDir, { recursive: true, force: true });
  });

  test('A10-Merge: merges 2 PDFs using the legacy Livewire flow without errors', async ({ page }) => {
    test.setTimeout(180000);
    const monitor = monitorErrors(page);
    const workDir = fs.mkdtempSync(path.join(os.tmpdir(), 'a10-merge-work-'));
    const sized = generateSizedPdfs(workDir, 2, 'a10_merge_legacy');
    const files = sized.map((p) => p.path);
    const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'a10-merge-dl-'));

    await page.goto('/merge-pdf');

    const input = page.locator('input[type="file"]').first();
    await input.setInputFiles(files);

    await expect(page.locator('.drag-handle')).toHaveCount(2, { timeout: 60000 });

    const mergeBtn = page.locator('button[wire\\:click="process"]').first();
    await expect(mergeBtn).toBeEnabled({ timeout: 15000 });
    await mergeBtn.click();

    await expect(page.locator('a[href*="/download/"]').first()).toBeVisible({ timeout: 120000 });
    const downloadedPdf = await downloadResultPdf(page, tempDir);
    const pages = getPdfPageCount(downloadedPdf);
    expect(pages, `Expected downloaded PDF to have 2 pages, found ${pages}`).toBe(2);

    await assertNoStalled(page);
    monitor.assertZeroErrors();
    fs.rmSync(workDir, { recursive: true, force: true });
    fs.rmSync(tempDir, { recursive: true, force: true });
  });
});
