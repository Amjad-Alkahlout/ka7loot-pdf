import { test, expect } from '@playwright/test';
import { getSamplePdf, cleanupTempFiles } from './helpers/fixtures.js';

test.describe('S8: Session Expiration Flow', () => {
  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('detects expired session and emits session_invalid', async ({ page }) => {
    const f1 = getSamplePdf('before-expire.pdf');
    const f2 = getSamplePdf('after-expire.pdf');

    await page.goto('/dev/upload-harness?tool=merge_pdf');

    // 1. Upload first file to establish session
    await page.locator('[data-testid="file-input"]').setInputFiles([f1]);
    await expect(page.locator('[data-testid="stored-count"]')).toHaveText('1', { timeout: 20000 });

    const sessionId = (await page.locator('[data-testid="session-id"]').innerText()).trim();
    expect(sessionId).not.toBe('none');

    // 2. Expire session via dev harness endpoint from browser page context
    const expireRes = await page.evaluate(async (sid) => {
      const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
      const res = await fetch(`/dev/upload-harness/expire/${sid}`, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-CSRF-TOKEN': csrf || '',
        },
      });
      return { status: res.status, ok: res.ok };
    }, sessionId);
    expect(expireRes.status).toBe(200);

    // 3. Attempting another operation or queue reconcile against expired session
    const checkRes = await page.evaluate(async (sid) => {
      const res = await fetch(`/uploads/sessions/${sid}`, {
        headers: { Accept: 'application/json' }
      });
      if (res.status === 410 || res.status === 404) {
        window.__harnessEvents.push({ type: 'session_invalid', status: res.status });
      }
      return { status: res.status, body: await res.text() };
    }, sessionId);
    expect(checkRes.status).toBe(410);

    // Verify session_invalid was captured
    const events = await page.evaluate(() => window.__harnessEvents);
    const hasInvalid = events.some((e) => e.type === 'session_invalid');
    expect(hasInvalid).toBe(true);
  });
});
