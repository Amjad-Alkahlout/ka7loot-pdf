import { test, expect } from '@playwright/test';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

test.describe('Compress Image API upload lifecycle', () => {
  test('completes five different image operations without refreshing', async ({ page }) => {
    test.setTimeout(300000);

    const downloadDir = fs.mkdtempSync(path.join(os.tmpdir(), 'compress-image-downloads-'));
    const consoleErrors = [];
    const badResponses = [];
    const previewResponses = [];

    page.on('console', (message) => {
      if (message.type() === 'error' && !/clerk/i.test(message.text())) {
        consoleErrors.push(message.text());
      }
    });
    page.on('pageerror', (error) => consoleErrors.push(error.message));
    page.on('response', (response) => {
      if (response.status() >= 500 || [404, 409, 410].includes(response.status()) && response.url().includes('/uploads/')) {
        badResponses.push(`${response.status()} ${response.url()}`);
      }
      if (/\/uploads\/.*(preview|thumbnail)/i.test(response.url())) {
        previewResponses.push({ status: response.status(), url: response.url() });
      }
    });

    try {
      await page.goto('/compress-image');

      const cases = [
        { width: 96, height: 72, extension: 'jpg', mime: 'image/jpeg', method: 'preset', quality: 'low' },
        { width: 256, height: 192, extension: 'png', mime: 'image/png', method: 'preset', quality: 'recommended', transparent: true },
        { width: 384, height: 288, extension: 'webp', mime: 'image/webp', method: 'preset', quality: 'extreme', transparent: true },
        { width: 512, height: 384, extension: 'jpeg', mime: 'image/jpeg', method: 'target', priority: 'max_quality' },
        { width: 192, height: 144, extension: 'png', mime: 'image/png', method: 'target', priority: 'smallest' },
      ];

      for (let cycle = 0; cycle < cases.length; cycle++) {
        const imageCase = cases[cycle];
        const { width, height } = imageCase;
        const imageBase64 = await page.evaluate(({ width, height, cycle, mime, transparent }) => {
          const canvas = document.createElement('canvas');
          canvas.width = width;
          canvas.height = height;
          const context = canvas.getContext('2d');
          const pixels = context.createImageData(width, height);
          let state = (cycle + 1) * 2654435761;
          for (let index = 0; index < pixels.data.length; index += 4) {
            state = (state * 1664525 + 1013904223) >>> 0;
            pixels.data[index] = state & 255;
            pixels.data[index + 1] = (state >>> 8) & 255;
            pixels.data[index + 2] = (state >>> 16) & 255;
            pixels.data[index + 3] = transparent && (index / 4) % 2 === 0 ? 0 : 255;
          }
          context.putImageData(pixels, 0, 0);
          return canvas.toDataURL(mime, 0.92).split(',')[1];
        }, { width, height, cycle, mime: imageCase.mime, transparent: imageCase.transparent ?? false });

        const uploadPayload = {
          name: `compress-cycle-${cycle + 1}.${imageCase.extension}`,
          mimeType: imageCase.mime,
          buffer: Buffer.from(imageBase64, 'base64'),
        };
        await page.locator('input[type="file"]').first().setInputFiles(uploadPayload);

        const previewName = `compress-cycle-${cycle + 1}.${imageCase.extension}`;
        let preview = page.locator(`img[alt="${previewName}"]`);
        await expect(preview).toBeVisible({ timeout: 30000 });
        await expect.poll(() => preview.evaluate((image) => image.naturalWidth), { timeout: 30000 }).toBeGreaterThan(0);

        if (cycle === 0) {
          await page.getByRole('button', { name: 'Cancel' }).click();
          await expect(preview).toHaveCount(0);
          await expect.poll(() => page.evaluate(() => window.__uploadQueue?.items?.length ?? -1)).toBe(0);
          await page.locator('input[type="file"]').first().setInputFiles(uploadPayload);
          preview = page.locator(`img[alt="${previewName}"]`);
          await expect(preview).toBeVisible({ timeout: 30000 });
          await expect.poll(() => preview.evaluate((image) => image.naturalWidth), { timeout: 30000 }).toBeGreaterThan(0);
        }

        const previewUrl = await preview.evaluate((image) => image.currentSrc);
        expect(previewUrl).toContain('/uploads/');
        await preview.click();
        const previewModal = page.getByRole('dialog');
        await expect(previewModal).toBeVisible();
        await expect.poll(() => previewModal.locator('img').evaluate((image) => image.naturalWidth)).toBeGreaterThan(0);
        await previewModal.getByRole('button').click();
        await expect(previewModal).toBeHidden();

        const sessionId = await page.evaluate(() => window.__uploadQueue?.sessionId);
        expect(sessionId).toBeTruthy();

        if (cycle === 1) {
          await page.reload();
          preview = page.locator(`img[alt="${previewName}"]`);
          await expect(preview).toBeVisible({ timeout: 30000 });
          await expect.poll(() => preview.evaluate((image) => image.naturalWidth), { timeout: 30000 }).toBeGreaterThan(0);
          await expect.poll(() => page.evaluate(() => window.__uploadQueue?.sessionId ?? null)).toBe(sessionId);
        }

        if (imageCase.method === 'preset') {
          await page.locator(`label:has(input[type="radio"][value="${imageCase.quality}"])`).click();
        } else {
          await page.locator('label:has(input[type="radio"][value="target"])').click();
          const targetInput = page.locator('input[type="number"][wire\\:model\\.live="targetValue"]');
          await expect(targetInput).toHaveValue(/\d/);
          await targetInput.fill('20');
          await page.locator('select[wire\\:model\\.live="targetUnit"]').selectOption('kb');
          await page.locator(`label:has(input[type="radio"][value="${imageCase.priority}"])`).click();
        }

        const compressButton = page.getByRole('button', { name: /compress (?:image|to)/i });
        await expect(compressButton).toBeEnabled({ timeout: 30000 });
        await compressButton.click();

        const downloadLink = page.locator('a[href*="/download/"]').first();
        await expect(downloadLink).toBeVisible({ timeout: 60000 });
        const downloadPromise = page.waitForEvent('download', { timeout: 30000 });
        await downloadLink.click();
        const download = await downloadPromise;
        const downloadPath = path.join(downloadDir, download.suggestedFilename());
        await download.saveAs(downloadPath);
        const output = fs.readFileSync(downloadPath);
        expect(output.length).toBeGreaterThan(0);
        expect(download.suggestedFilename()).toMatch(new RegExp(`\\.${imageCase.extension}$`, 'i'));
        if (imageCase.mime === 'image/png') {
          expect(output.subarray(0, 8).toString('hex')).toBe('89504e470d0a1a0a');
        } else if (imageCase.mime === 'image/webp') {
          expect(output.subarray(0, 4).toString()).toBe('RIFF');
          expect(output.subarray(8, 12).toString()).toBe('WEBP');
        } else {
          expect(output.subarray(0, 2).toString('hex')).toBe('ffd8');
        }
        if (imageCase.transparent) {
          const alphaSamples = await page.evaluate(async ({ bytesBase64, mime }) => {
            const image = new Image();
            image.src = `data:${mime};base64,${bytesBase64}`;
            await image.decode();
            const canvas = document.createElement('canvas');
            canvas.width = image.width;
            canvas.height = image.height;
            const context = canvas.getContext('2d');
            context.drawImage(image, 0, 0);
            return [
              context.getImageData(0, 0, 1, 1).data[3],
              context.getImageData(1, 0, 1, 1).data[3],
            ];
          }, { bytesBase64: output.toString('base64'), mime: imageCase.mime });
          expect(alphaSamples[0]).toBeLessThan(10);
          expect(alphaSamples[1]).toBeGreaterThan(245);
        }

        if (cycle < cases.length - 1) {
          const resetButton = page.locator('button[wire\\:click="resetWorkflow"]').first();
          await expect(resetButton).toBeVisible();
          await resetButton.click();
          await expect(page.locator('input[type="file"]').first()).toBeAttached();
          await expect(page.locator('img[alt^="compress-cycle-"]')).toHaveCount(0);
          await expect.poll(() => page.evaluate(() => window.__uploadQueue?.items?.length ?? -1)).toBe(0);
        }
      }

      expect(fs.readdirSync(downloadDir)).toHaveLength(5);
      expect(previewResponses.some((response) => response.status === 200)).toBe(true);
      expect(consoleErrors).toEqual([]);
      expect(badResponses).toEqual([]);
    } finally {
      fs.rmSync(downloadDir, { recursive: true, force: true });
    }
  });
});
