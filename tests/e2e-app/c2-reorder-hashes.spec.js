import { test, expect } from '@playwright/test';
import os from 'node:os';
import fs from 'node:fs';
import path from 'node:path';
import { createRequestRecorder, assertClean } from '../e2e/helpers/request-recorder.js';
import { downloadResultPdf, renderPdfPagesWithPdftoppm, generateImages } from './helpers/pdf-helper.js';
import { monitorErrors, assertNoStalled } from './helpers/scenario-helper.js';

test.describe('C2: Reorder Images and Compare Page Hashes with pdftoppm', () => {
  test('converts 3 images in forward order and reversed order, asserting exact hash inversion', async ({ page }) => {
    test.setTimeout(240000);
    const monitor = monitorErrors(page);
    const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'c2-work-'));
    const files = generateImages(tempDir, 3, 'c2_order');
    const dlDir1 = fs.mkdtempSync(path.join(os.tmpdir(), 'c2-dl1-'));
    const dlDir2 = fs.mkdtempSync(path.join(os.tmpdir(), 'c2-dl2-'));

    // --- RUN 1: Forward order ---
    createRequestRecorder(page);
    await page.goto('/jpg-to-pdf');

    await page.locator('input[type="file"]').first().setInputFiles(files);
    await expect(page.locator(':has-text("3 Files")').first()).toBeVisible({ timeout: 60000 });
    await expect(page.locator('[data-id] >> text=Uploaded')).toHaveCount(3, { timeout: 60000 });

    const convertBtn = page.locator('button:has-text("Convert to PDF"), button:has-text("تحويل إلى PDF")').first();
    await expect(convertBtn).toBeEnabled({ timeout: 30000 });
    await convertBtn.click();

    await expect(page.locator('a[href*="/download/"]').first()).toBeVisible({ timeout: 120000 });
    const pdf1Path = await downloadResultPdf(page, dlDir1);

    const sessionId1 = await page.evaluate(() => window.__uploadQueue?.sessionId);
    await assertClean(page, sessionId1, { expectedStored: 3, allowConsumed: true });

    const pages1 = renderPdfPagesWithPdftoppm(pdf1Path, dlDir1);
    expect(pages1.length).toBe(3);
    const [hashA, hashB, hashC] = pages1.map((p) => p.hash);
    expect(hashA).not.toBe(hashB);
    expect(hashB).not.toBe(hashC);

    // --- RUN 2: Reversed order ---
    await page.context().clearCookies();
    await page.evaluate(() => sessionStorage.clear());
    await page.goto('/jpg-to-pdf');

    await page.locator('input[type="file"]').first().setInputFiles(files);
    await expect(page.locator(':has-text("3 Files")').first()).toBeVisible({ timeout: 60000 });
    await expect(page.locator('[data-id] >> text=Uploaded')).toHaveCount(3, { timeout: 60000 });

    // Reverse order: item 3 move up twice, item 2 move down
    const items = page.locator('[data-id]');
    await expect(items).toHaveCount(3);
    const item3 = items.nth(2);
    await item3.locator('button[title*="Move up"], button[title*="تحريك لأعلى"]').first().click();
    await page.waitForTimeout(200);

    const item2Now = page.locator('[data-id]').nth(1);
    await item2Now.locator('button[title*="Move up"], button[title*="تحريك لأعلى"]').first().click();
    await page.waitForTimeout(200);

    const item2Second = page.locator('[data-id]').nth(1);
    await item2Second.locator('button[title*="Move down"], button[title*="تحريك لأسفل"]').first().click();
    await page.waitForTimeout(200);

    await expect(convertBtn).toBeEnabled({ timeout: 30000 });
    await convertBtn.click();

    await expect(page.locator('a[href*="/download/"]').first()).toBeVisible({ timeout: 120000 });
    const pdf2Path = await downloadResultPdf(page, dlDir2);

    const sessionId2 = await page.evaluate(() => window.__uploadQueue?.sessionId);
    await assertClean(page, sessionId2, { expectedStored: 3, allowConsumed: true });

    const pages2 = renderPdfPagesWithPdftoppm(pdf2Path, dlDir2);
    expect(pages2.length).toBe(3);
    const [rev1, rev2, rev3] = pages2.map((p) => p.hash);

    expect(rev1, 'Page 1 of reversed PDF should match original page C').toBe(hashC);
    expect(rev2, 'Page 2 of reversed PDF should match original page B').toBe(hashB);
    expect(rev3, 'Page 3 of reversed PDF should match original page A').toBe(hashA);

    await assertNoStalled(page);
    monitor.assertZeroErrors();

    fs.rmSync(tempDir, { recursive: true, force: true });
    fs.rmSync(dlDir1, { recursive: true, force: true });
    fs.rmSync(dlDir2, { recursive: true, force: true });
  });
});
