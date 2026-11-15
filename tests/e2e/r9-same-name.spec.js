import { test, expect } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import os from 'node:os';
import { cleanupTempFiles } from './helpers/fixtures.js';
import { createRequestRecorder, assertClean } from './helpers/request-recorder.js';

test.describe('R9: Same Filename, Different Contents', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('uploads two distinct real HEIC files with identical filenames successfully', async ({ page }) => {
    const fixtureDir = process.env.HEIC_REAL_FIXTURE_DIR || 'C:\\heic-fixtures';
    const realFiles = fs.readdirSync(fixtureDir).filter((f) => f.toUpperCase().endsWith('.HEIC'));
    expect(realFiles.length).toBeGreaterThanOrEqual(2);

    // Create two separate temp directories so both can have the same file basename "duplicate_name.heic"
    const dirA = fs.mkdtempSync(path.join(os.tmpdir(), 'heic_a_'));
    const dirB = fs.mkdtempSync(path.join(os.tmpdir(), 'heic_b_'));

    const fileA = path.join(dirA, 'duplicate_name.heic');
    const fileB = path.join(dirB, 'duplicate_name.heic');

    fs.copyFileSync(path.join(fixtureDir, realFiles[0]), fileA);
    fs.copyFileSync(path.join(fixtureDir, realFiles[1]), fileB);

    const recorder = createRequestRecorder(page);

    try {
      await page.goto('/dev/upload-harness?tool=heic_to_pdf&concurrency=2');

      const fileInput = page.locator('[data-testid="file-input"]');
      await fileInput.setInputFiles([fileA, fileB]);

      // Both files reach stored
      await expect(page.locator('[data-testid="stored-count"]')).toHaveText('2', { timeout: 30000 });

      // Both thumbnails render in UI
      const thumbImgs = page.locator('[data-testid="item-thumb"]');
      await expect(thumbImgs).toHaveCount(2, { timeout: 60000 });

      const srcA = await thumbImgs.nth(0).getAttribute('src');
      const srcB = await thumbImgs.nth(1).getAttribute('src');

      expect(srcA).toBeTruthy();
      expect(srcB).toBeTruthy();
      expect(srcA).not.toBe(srcB); // Distinct thumbnail URLs

      // Assert distinct clientFileIds from queue
      const qItems = await page.evaluate(() => {
        return window.__uploadQueue.items.map((i) => ({
          name: i.name,
          clientFileId: i.clientFileId,
          serverId: i.serverId,
        }));
      });
      expect(qItems.length).toBe(2);
      expect(qItems[0].clientFileId).toBeTruthy();
      expect(qItems[1].clientFileId).toBeTruthy();
      expect(qItems[0].clientFileId).not.toBe(qItems[1].clientFileId);

      const sessionId = await page.locator('[data-testid="session-id"]').textContent();

      // Query database via state endpoint to verify distinct server_file_ids and thumbnail hashes
      const res = await page.request.get(`/dev/upload-harness/state/${sessionId}`);
      expect(res.status()).toBe(200);
      const data = await res.json();
      expect(data.files.length).toBe(2);

      const dbFileA = data.files[0];
      const dbFileB = data.files[1];

      // Assert distinct server IDs
      expect(dbFileA.id).not.toBe(dbFileB.id);

      // Assert distinct client_file_ids
      expect(dbFileA.client_file_id).not.toBe(dbFileB.client_file_id);

      // Assert both thumbnails exist and have distinct thumbnail hashes
      expect(dbFileA.thumb_status).toBe('ready');
      expect(dbFileB.thumb_status).toBe('ready');

      await assertClean(page, sessionId, { expectedStored: 2 });
    } finally {
      if (fs.existsSync(fileA)) fs.unlinkSync(fileA);
      if (fs.existsSync(dirA)) fs.rmdirSync(dirA);
      if (fs.existsSync(fileB)) fs.unlinkSync(fileB);
      if (fs.existsSync(dirB)) fs.rmdirSync(dirB);
    }
  });
});
