import { test, expect } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import { execSync } from 'node:child_process';

test.describe('B8: Unicode / Arabic Download Content-Disposition and Suggested Filename', () => {
  const jobId = crypto.randomUUID();
  const fileId = crypto.randomUUID();
  const token = crypto.randomBytes(24).toString('hex');
  const arabicFilename = 'تقرير_الميزانية_2026.pdf';

  let jobDir = '';

  test.beforeAll(() => {
    const helperPath = path.resolve('tests/e2e-app/helpers/create-download-fixture.php');
    const res = execSync(`php "${helperPath}" "${jobId}" "${fileId}" "${token}" "${arabicFilename}"`, {
      env: { ...process.env, DB_DATABASE: 'pdf_upload_scratch' },
      encoding: 'utf8',
    });
    const parsed = JSON.parse(res);
    jobDir = parsed.dir;
  });

  test.afterAll(() => {
    const cleanupScript = path.resolve('tests/e2e-app/helpers/db-query.php');
    try {
      execSync(`php "${cleanupScript}" "DELETE FROM processed_files WHERE file_job_id = '${jobId}'"`, {
        env: { ...process.env, DB_DATABASE: 'pdf_upload_scratch' },
      });
      execSync(`php "${cleanupScript}" "DELETE FROM file_jobs WHERE id = '${jobId}'"`, {
        env: { ...process.env, DB_DATABASE: 'pdf_upload_scratch' },
      });
    } catch (e) {}

    if (jobDir && fs.existsSync(jobDir)) {
      try {
        fs.rmSync(jobDir, { recursive: true, force: true });
      } catch (e) {}
    }
  });

  test('Content-Disposition header contains RFC 5987 filename* and suggestedFilename equals Arabic name', async ({ page }) => {
    let contentDispositionHeader = '';

    await page.goto('/');

    page.on('response', (response) => {
      if (response.url().includes(`/download/${token}/${fileId}`)) {
        contentDispositionHeader = response.headers()['content-disposition'] || '';
      }
    });

    const downloadPromise = page.waitForEvent('download', { timeout: 15000 });
    await page.evaluate((url) => {
      const a = document.createElement('a');
      a.href = url;
      document.body.appendChild(a);
      a.click();
    }, `/download/${token}/${fileId}`);
    const download = await downloadPromise;

    // Verify Content-Disposition has RFC 5987 filename* and ASCII fallback filename=
    expect(contentDispositionHeader).toContain('attachment');
    expect(contentDispositionHeader).toContain('filename=');
    expect(contentDispositionHeader).toContain("filename*=utf-8''");
    expect(contentDispositionHeader).toContain(encodeURIComponent(arabicFilename).replace(/['()]/g, escape));

    // Verify Chromium suggestedFilename() decodes RFC 5987 filename* to the Arabic name
    expect(download.suggestedFilename()).toBe(arabicFilename);
  });
});
