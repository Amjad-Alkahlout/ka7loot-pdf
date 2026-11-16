import { test, expect } from '@playwright/test';
import os from 'node:os';
import fs from 'node:fs';
import path from 'node:path';
import { createRequestRecorder } from '../e2e/helpers/request-recorder.js';
import { generateImages } from './helpers/pdf-helper.js';
import { monitorErrors, assertNoStalled } from './helpers/scenario-helper.js';

test.describe('C8: Grid <img> Sources are Local Blob URLs Under 100 KB', () => {
  test('verifies all preview images use local blob URLs under 100 KB and no server thumbnail is requested', async ({ page }) => {
    test.setTimeout(120000);
    const monitor = monitorErrors(page);
    const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'c8-work-'));
    const files = generateImages(tempDir, 6, 'c8_blob');

    const thumbnailRequests = [];
    page.on('request', (req) => {
      if (req.url().includes('/thumbnail')) {
        thumbnailRequests.push(req.url());
      }
    });

    createRequestRecorder(page);
    await page.goto('/jpg-to-pdf');

    await page.locator('input[type="file"]').first().setInputFiles(files);
    await expect(page.locator(':has-text("6 Files")').first()).toBeVisible({ timeout: 60000 });
    await expect(page.locator('[data-id] >> text=Uploaded')).toHaveCount(6, { timeout: 60000 });

    // Wait a brief moment for local preview generators to complete
    await page.waitForTimeout(1000);

    // Fetch and inspect all preview images
    const blobStats = await page.evaluate(async () => {
      const items = Array.from(document.querySelectorAll('[data-id]'));
      const results = [];
      for (const item of items) {
        const img = item.querySelector('img');
        if (!img) continue;
        const src = img.src;
        if (src.startsWith('blob:')) {
          const res = await fetch(src);
          const blob = await res.blob();
          results.push({
            src,
            size: blob.size,
            type: blob.type,
          });
        } else {
          results.push({
            src,
            size: -1,
            type: 'not-blob',
          });
        }
      }
      return results;
    });

    console.log('[C8 Blob Stats]', JSON.stringify(blobStats, null, 2));

    expect(blobStats.length, 'Expected 6 preview images').toBe(6);
    for (const stat of blobStats) {
      expect(stat.src.startsWith('blob:'), `Expected blob URL, got ${stat.src}`).toBe(true);
      expect(stat.size, `Expected blob size under 100 KB, got ${stat.size} bytes`).toBeLessThan(100 * 1024);
      expect(stat.size).toBeGreaterThan(0);
    }

    // Verify no server thumbnail requests were dispatched
    expect(thumbnailRequests.length, `Expected 0 server thumbnail requests, found ${thumbnailRequests.length}`).toBe(0);

    await assertNoStalled(page);
    monitor.assertZeroErrors();

    fs.rmSync(tempDir, { recursive: true, force: true });
  });
});
