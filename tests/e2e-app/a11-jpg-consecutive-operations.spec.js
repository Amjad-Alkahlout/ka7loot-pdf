import { test, expect } from '@playwright/test';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { downloadResultPdf } from './helpers/pdf-helper.js';

test('JPG to PDF completes five consecutive API upload, preview, reorder, convert, download, and reset cycles', async ({ page }) => {
  test.setTimeout(300000);

  const downloadDir = fs.mkdtempSync(path.join(os.tmpdir(), 'jpg-pdf-download-'));
  const imageBatches = [
    [path.resolve('tests/Fixtures/image_1.jpg')],
    [path.resolve('tests/Fixtures/img_a.jpg'), path.resolve('tests/Fixtures/img_d.jpg')],
    [path.resolve('tests/Fixtures/img_d.jpg')],
    [path.resolve('tests/Fixtures/image_1.jpg'), path.resolve('tests/Fixtures/img_a.jpg'), path.resolve('tests/Fixtures/img_d.jpg')],
    [path.resolve('tests/Fixtures/img_a.jpg'), path.resolve('tests/Fixtures/img_d.jpg')],
  ];
  const sessionIds = new Set();
  const badResponses = [];

  page.on('response', async (response) => {
    if (response.url().includes('/uploads/') && (response.status() === 401 || response.status() === 403 || response.status() === 404 || response.status() >= 500)) {
      badResponses.push({ url: response.url(), status: response.status() });
    }
  });

  try {
    await page.goto('/jpg-to-pdf');

    for (let cycle = 1; cycle <= 5; cycle++) {
      const batch = imageBatches[cycle - 1];
      const input = page.locator('input[type="file"]').first();
      await input.setInputFiles(batch[0]);

      const cards = page.locator('[data-id]');
      await expect(cards).toHaveCount(1, { timeout: 30000 });
      await expect.poll(() => page.evaluate(() => window.__uploadQueue?.items?.[0]?.state)).toBe('stored');

      for (const additionalImage of batch.slice(1)) {
        // Add files after each PUT completes. The E2E stack uses SQLite, which
        // serializes concurrent writes to the upload manifest.
        const previousCount = await cards.count();
        await page.locator('input[type="file"]').nth(1).setInputFiles(additionalImage);
        await expect(cards).toHaveCount(previousCount + 1, { timeout: 30000 });
        await expect.poll(() => page.evaluate(() => window.__uploadQueue?.items?.every((item) => item.state === 'stored'))).toBe(true);
      }

      const preview = cards.first().locator('img').first();
      await expect(preview).toBeVisible({ timeout: 45000 });
      await expect.poll(() => preview.evaluate((img) => img.complete && img.naturalWidth > 0), { timeout: 45000 }).toBe(true);
      expect(await preview.getAttribute('src')).toMatch(/\/uploads\/sessions\/.*\/(thumbnail|preview)/);

      await preview.click();
      await expect(page.getByRole('dialog')).toBeVisible();
      await page.getByRole('dialog').getByRole('button').click();
      await expect(page.getByRole('dialog')).toBeHidden();

      if (batch.length > 1) {
        const secondName = await cards.nth(1).locator('h4').innerText();
        await cards.nth(1).getByRole('button', { name: /move up/i }).click();
        await expect(cards.first().locator('h4')).toHaveText(secondName);
      }

      const sessionId = await page.evaluate(() => window.__uploadQueue?.sessionId);
      expect(sessionId).toBeTruthy();
      expect(sessionIds.has(sessionId)).toBe(false);
      sessionIds.add(sessionId);

      await page.locator('select').nth(0).selectOption(cycle % 2 === 0 ? 'letter' : 'a4');
      await page.locator('select').nth(1).selectOption(cycle % 2 === 0 ? 'portrait' : 'landscape');
      await page.locator('select').nth(2).selectOption(cycle % 2 === 0 ? '20' : '0');

      await page.getByRole('button', { name: 'Convert to PDF' }).click();
      const downloadLink = page.locator('a[href*="/download/"]').first();
      await expect(downloadLink).toBeVisible({ timeout: 60000 });

      const downloadedPath = await downloadResultPdf(page, downloadDir);
      expect(fs.existsSync(downloadedPath)).toBe(true);
      expect(fs.readFileSync(downloadedPath, { encoding: 'latin1' }).slice(0, 5)).toBe('%PDF-');

      expect(badResponses, `Cycle ${cycle} must not have upload, preview, or auth errors`).toEqual([]);

      await page.getByRole('button', { name: /process another|try another/i }).click();
      await expect(page.locator('input[type="file"]').first()).toBeAttached({ timeout: 15000 });
      await expect(page.locator('[data-id]')).toHaveCount(0, { timeout: 15000 });
      await expect.poll(() => page.evaluate(() => window.__uploadQueue?.items?.length ?? 0)).toBe(0);
    }

    // The fifth reset leaves the next operation ready without refreshing.
    await expect(page.locator('input[type="file"]').first()).toBeAttached();
    expect(sessionIds.size).toBe(5);
  } finally {
    fs.rmSync(downloadDir, { recursive: true, force: true });
  }
});

test('JPG to PDF Clear All after upload resets the active API upload session', async ({ page }) => {
  const imagePath = path.resolve('tests/Fixtures/img_a.jpg');

  await page.goto('/jpg-to-pdf');
  await page.locator('input[type="file"]').first().setInputFiles(imagePath);
  await expect(page.locator('[data-id]')).toHaveCount(1, { timeout: 30000 });
  await expect.poll(() => page.evaluate(() => window.__uploadQueue?.items?.[0]?.state)).toBe('stored');
  const firstSession = await page.evaluate(() => window.__uploadQueue?.sessionId);
  expect(firstSession).toBeTruthy();

  await page.getByRole('button', { name: /clear all/i }).click();
  await expect(page.locator('[data-id]')).toHaveCount(0);
  await expect.poll(() => page.evaluate(() => window.__uploadQueue?.items?.length ?? 0)).toBe(0);
  await expect(page.locator('input[type="file"]').first()).toBeAttached();

  await page.locator('input[type="file"]').first().setInputFiles(imagePath);
  await expect(page.locator('[data-id]')).toHaveCount(1, { timeout: 30000 });
  await expect.poll(() => page.evaluate(() => window.__uploadQueue?.items?.[0]?.state)).toBe('stored');
  expect(await page.evaluate(() => window.__uploadQueue?.sessionId)).not.toBe(firstSession);
});

test('JPG to PDF Clear All during an active upload ignores the late upload response', async ({ page }) => {
  const imagePath = path.resolve('tests/Fixtures/img_a.jpg');
  let releaseUpload;
  let notifyUploadStarted;
  const uploadGate = new Promise((resolve) => { releaseUpload = resolve; });
  const uploadStarted = new Promise((resolve) => { notifyUploadStarted = resolve; });
  const uploadRoute = '**/uploads/sessions/*/files/*';

  await page.route(uploadRoute, async (route) => {
    if (route.request().method() !== 'PUT') {
      await route.continue();
      return;
    }
    notifyUploadStarted();
    await uploadGate;
    try {
      await route.continue();
    } catch (error) {
      if (!String(error).includes('Route is already handled')) throw error;
    }
  });

  try {
    await page.goto('/jpg-to-pdf');
    await page.locator('input[type="file"]').first().setInputFiles(imagePath);
    await uploadStarted;
    await expect.poll(() => page.evaluate(() => window.__uploadQueue?.items?.[0]?.state)).toBe('uploading');

    await page.getByRole('button', { name: /clear all/i }).click();
    await expect(page.locator('[data-id]')).toHaveCount(0);
    await expect.poll(() => page.evaluate(() => window.__uploadQueue?.items?.length ?? 0)).toBe(0);

    releaseUpload();
    await page.unroute(uploadRoute);
    await page.locator('input[type="file"]').first().setInputFiles(imagePath);
    await expect(page.locator('[data-id]')).toHaveCount(1, { timeout: 30000 });
    await expect.poll(() => page.evaluate(() => window.__uploadQueue?.items?.[0]?.state)).toBe('stored');
  } finally {
    releaseUpload();
    if (!page.isClosed()) await page.unroute(uploadRoute);
  }
});

test('JPG to PDF refresh restores a stored upload session', async ({ page }) => {
  const imagePath = path.resolve('tests/Fixtures/img_a.jpg');

  await page.goto('/jpg-to-pdf');
  await page.locator('input[type="file"]').first().setInputFiles(imagePath);
  await expect(page.locator('[data-id]')).toHaveCount(1, { timeout: 30000 });
  await expect.poll(() => page.evaluate(() => window.__uploadQueue?.items?.[0]?.state)).toBe('stored');
  const sessionId = await page.evaluate(() => window.__uploadQueue?.sessionId);
  const fileName = await page.locator('[data-id]').first().locator('h4').innerText();

  await page.reload();

  await expect(page.locator('[data-id]')).toHaveCount(1, { timeout: 30000 });
  await expect.poll(() => page.evaluate(() => window.__uploadQueue?.sessionId)).toBe(sessionId);
  await expect(page.locator('[data-id]').first().locator('h4')).toHaveText(fileName);
  await expect.poll(() => page.evaluate(() => window.__uploadQueue?.items?.[0]?.state)).toBe('stored');
});

test('JPG to PDF output can be uploaded to Compress PDF in the same browser session', async ({ page }) => {
  test.setTimeout(120000);

  const downloadDir = fs.mkdtempSync(path.join(os.tmpdir(), 'jpg-pdf-cross-tool-'));
  const imagePath = path.resolve('tests/Fixtures/img_a.jpg');

  try {
    await page.goto('/jpg-to-pdf');
    await page.locator('input[type="file"]').first().setInputFiles(imagePath);
    await expect(page.locator('[data-id]')).toHaveCount(1, { timeout: 30000 });
    await expect.poll(() => page.evaluate(() => window.__uploadQueue?.items?.[0]?.state)).toBe('stored');
    await expect(page.locator('[data-id]').first().locator('img').first()).toBeVisible({ timeout: 45000 });

    await page.getByRole('button', { name: 'Convert to PDF' }).click();
    await expect(page.locator('a[href*="/download/"]').first()).toBeVisible({ timeout: 60000 });
    const jpgPdfPath = await downloadResultPdf(page, downloadDir);
    expect(fs.readFileSync(jpgPdfPath, { encoding: 'latin1' }).slice(0, 5)).toBe('%PDF-');

    await page.goto('/compress-pdf');
    await page.locator('input[type="file"]').first().setInputFiles(jpgPdfPath);
    await expect(page.locator('[data-id]')).toHaveCount(1, { timeout: 30000 });
    await expect.poll(() => page.evaluate(() => window.__uploadQueue?.items?.[0]?.state)).toBe('stored');
    await page.getByRole('button', { name: /compress pdf/i }).click();
    await expect(page.locator('a[href*="/download/"]').first()).toBeVisible({ timeout: 60000 });

    const compressedPath = await downloadResultPdf(page, downloadDir);
    expect(fs.readFileSync(compressedPath, { encoding: 'latin1' }).slice(0, 5)).toBe('%PDF-');
  } finally {
    fs.rmSync(downloadDir, { recursive: true, force: true });
  }
});
