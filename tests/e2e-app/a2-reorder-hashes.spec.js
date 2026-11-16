import { test, expect } from '@playwright/test';
import os from 'node:os';
import fs from 'node:fs';
import path from 'node:path';
import { getRealHeicFiles, cleanupTempFiles } from '../e2e/helpers/fixtures.js';
import { createRequestRecorder, assertClean } from '../e2e/helpers/request-recorder.js';
import { downloadResultPdf, renderPdfPagesWithPdftoppm } from './helpers/pdf-helper.js';

test.describe('A2: Reorder A,B,C -> C,B,A, Render with pdftoppm and Compare Page Hashes', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('converts A,B,C and C,B,A, verifies exact page hash matches in reverse order', async ({ page }) => {
    test.setTimeout(240000);
    const files = getRealHeicFiles(3, 'a2_order');
    const tempDir1 = fs.mkdtempSync(path.join(os.tmpdir(), 'a2-out1-'));
    const tempDir2 = fs.mkdtempSync(path.join(os.tmpdir(), 'a2-out2-'));

    // --- RUN 1: A, B, C (forward order) ---
    createRequestRecorder(page);
    await page.goto('/heic-to-pdf');

    await page.locator('input[type="file"]').first().setInputFiles(files);
    await expect(page.locator(':has-text("3 Files")').first()).toBeVisible({ timeout: 60000 });
    await expect(page.locator('[data-id] >> text=Uploaded')).toHaveCount(3, { timeout: 60000 });

    const convertBtn = page.locator('button:has-text("Convert HEIC to PDF"), button:has-text("تحويل HEIC إلى PDF")').first();
    await expect(convertBtn).toBeEnabled({ timeout: 30000 });
    await convertBtn.click();

    await expect(page.locator('a[href*="/download/"]').first()).toBeVisible({ timeout: 120000 });
    const pdf1Path = await downloadResultPdf(page, tempDir1);

    const sessionId1 = await page.evaluate(() => window.__uploadQueue?.sessionId);
    await assertClean(page, sessionId1, { expectedStored: 3, allowConsumed: true });

    // Render pages of PDF 1
    const pagesPdf1 = renderPdfPagesWithPdftoppm(pdf1Path, tempDir1);
    expect(pagesPdf1.length).toBe(3);
    const [hashA, hashB, hashC] = pagesPdf1.map((p) => p.hash);
    expect(hashA).not.toBe(hashB);
    expect(hashB).not.toBe(hashC);

    // --- RUN 2: C, B, A (reversed order) ---
    await page.context().clearCookies();
    await page.evaluate(() => sessionStorage.clear());
    await page.goto('/heic-to-pdf');
    await page.locator('input[type="file"]').first().setInputFiles(files);
    await expect(page.locator(':has-text("3 Files")').first()).toBeVisible({ timeout: 60000 });
    await expect(page.locator('[data-id] >> text=Uploaded')).toHaveCount(3, { timeout: 60000 });

    // Reorder C, B, A: move third item up twice, and first item down
    const items = page.locator('[data-id]');
    await expect(items).toHaveCount(3);
    const item3 = items.nth(2);
    const moveUpBtn = item3.locator('button[title*="Move up"], button[title*="تحريك لأعلى"]').first();
    await moveUpBtn.click(); // Now order is A, C, B
    await page.waitForTimeout(200);

    const item2Now = page.locator('[data-id]').nth(1);
    await item2Now.locator('button[title*="Move up"], button[title*="تحريك لأعلى"]').first().click(); // Now C, A, B
    await page.waitForTimeout(200);

    const item2NowSecond = page.locator('[data-id]').nth(1);
    await item2NowSecond.locator('button[title*="Move down"], button[title*="تحريك لأسفل"]').first().click(); // Now C, B, A
    await page.waitForTimeout(200);

    // Verify client items in reversed order
    const orderedNames = await page.evaluate(() => window.__uploadQueue.items.map((i) => i.name || i.originalName));
    expect(orderedNames[0]).toContain('003');
    expect(orderedNames[1]).toContain('002');
    expect(orderedNames[2]).toContain('001');

    await expect(convertBtn).toBeEnabled({ timeout: 30000 });
    await convertBtn.click();

    await expect(page.locator('a[href*="/download/"]').first()).toBeVisible({ timeout: 120000 });
    const pdf2Path = await downloadResultPdf(page, tempDir2);

    const sessionId2 = await page.evaluate(() => window.__uploadQueue?.sessionId);
    const stats2 = await assertClean(page, sessionId2, { expectedStored: 3, allowConsumed: true });

    // Render pages of PDF 2
    const pagesPdf2 = renderPdfPagesWithPdftoppm(pdf2Path, tempDir2);
    expect(pagesPdf2.length).toBe(3);
    const [hash1_2, hash2_2, hash3_2] = pagesPdf2.map((p) => p.hash);

    // Verify exact hash correspondence: Page 1 is C, Page 2 is B, Page 3 is A
    expect(hash1_2, 'Page 1 of reversed PDF must match Page 3 (C) of original').toBe(hashC);
    expect(hash2_2, 'Page 2 of reversed PDF must match Page 2 (B) of original').toBe(hashB);
    expect(hash3_2, 'Page 3 of reversed PDF must match Page 1 (A) of original').toBe(hashA);

    // Assert no element contains "stalled"
    const bodyText = await page.locator('body').innerText();
    expect(bodyText.toLowerCase()).not.toContain('stalled');
    expect(stats2.sendStalls).toBe(0);
    expect(stats2.awaitTimeouts).toBe(0);

    fs.rmSync(tempDir1, { recursive: true, force: true });
    fs.rmSync(tempDir2, { recursive: true, force: true });
  });
});
