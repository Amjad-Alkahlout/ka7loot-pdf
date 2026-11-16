import { test, expect } from '@playwright/test';
import os from 'node:os';
import fs from 'node:fs';
import path from 'node:path';
import { createRequestRecorder } from '../e2e/helpers/request-recorder.js';
import { generateLargePdf } from './helpers/pdf-helper.js';
import { monitorErrors, assertNoStalled } from './helpers/scenario-helper.js';

test.describe('M5: Total Size Exceeding 100 MB Rejected Locally with 0 PUTs', () => {
  test('rejects a set of files exceeding 100 MB locally and verifies no PUT request is sent', async ({ page }) => {
    test.setTimeout(90000);
    const monitor = monitorErrors(page);
    const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'm5-work-'));

    // Create 3 files of 40 MB each (120 MB total > 100 MB limit)
    const f1 = path.join(tempDir, 'file1.pdf');
    const f2 = path.join(tempDir, 'file2.pdf');
    const f3 = path.join(tempDir, 'file3.pdf');
    generateLargePdf(f1, 40 * 1024 * 1024);
    generateLargePdf(f2, 40 * 1024 * 1024);
    generateLargePdf(f3, 40 * 1024 * 1024);

    const recorder = createRequestRecorder(page);
    await page.goto('/merge-pdf');

    await page.locator('input[type="file"]').first().setInputFiles([f1, f2, f3]);

    // Local validation detects total size > 100MB immediately
    await expect(page.locator('text=100').first()).toBeVisible({ timeout: 15000 });

    const putCount = recorder.putCount();
    expect(putCount, `Expected 0 PUT requests sent, found ${putCount}`).toBe(0);

    await assertNoStalled(page);

    const mergeBtn = page.locator('button:has-text("Merge PDFs"), button:has-text("دمج ملفات PDF")').first();
    await expect(mergeBtn).toBeDisabled();

    monitor.assertZeroErrors();

    fs.rmSync(tempDir, { recursive: true, force: true });
  });
});
