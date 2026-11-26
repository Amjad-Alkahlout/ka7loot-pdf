import { test, expect } from '@playwright/test';
import https from 'node:https';
import fs from 'node:fs';
import path from 'node:path';
import os from 'node:os';
import { execSync } from 'node:child_process';
import { generateSizedPdfs } from './helpers/pdf-helper.js';

function queryDb(sql) {
  const scriptPath = path.resolve('tests/e2e-app/helpers/db-query.php');
  const escapedSql = sql.replace(/"/g, '\\"');
  const res = execSync(`php "${scriptPath}" "${escapedSql}"`, {
    env: { ...process.env, DB_DATABASE: 'pdf_upload_scratch' },
    encoding: 'utf8',
  });
  return JSON.parse(res);
}

function getClerkSecretKey() {
  if (process.env.CLERK_SECRET_KEY) return process.env.CLERK_SECRET_KEY;
  try {
    const envFile = fs.readFileSync(path.resolve('.env'), 'utf8');
    const match = envFile.match(/^CLERK_SECRET_KEY=(.*)$/m);
    if (match) return match[1].trim().replace(/^["']|["']$/g, '');
  } catch {}
  return '';
}

async function createClerkSignInToken(userId) {
  const secretKey = getClerkSecretKey();
  return new Promise((resolve, reject) => {
    const data = JSON.stringify({ user_id: userId });
    const req = https.request('https://api.clerk.com/v1/sign_in_tokens', {
      method: 'POST',
      headers: {
        'Authorization': `Bearer ${secretKey}`,
        'Content-Type': 'application/json',
        'Content-Length': data.length,
      },
    }, (res) => {
      let body = '';
      res.on('data', (chunk) => body += chunk);
      res.on('end', () => {
        try {
          const parsed = JSON.parse(body);
          if (parsed.token) {
            resolve(parsed.token);
          } else {
            reject(new Error(`Failed to get sign-in token: ${body}`));
          }
        } catch (e) {
          reject(e);
        }
      });
    });
    req.on('error', reject);
    req.write(data);
    req.end();
  });
}

async function getClerkSessionJwt(sessionId) {
  const secretKey = getClerkSecretKey();
  return new Promise((resolve, reject) => {
    const req = https.request(`https://api.clerk.com/v1/sessions/${sessionId}/tokens`, {
      method: 'POST',
      headers: {
        'Authorization': `Bearer ${secretKey}`,
        'Content-Type': 'application/json',
      },
    }, (res) => {
      let body = '';
      res.on('data', (chunk) => body += chunk);
      res.on('end', () => {
        try {
          const parsed = JSON.parse(body);
          if (parsed.jwt) {
            resolve(parsed.jwt);
          } else {
            reject(new Error(`Failed to get session JWT: ${body}`));
          }
        } catch (e) {
          reject(e);
        }
      });
    });
    req.on('error', reject);
    req.end();
  });
}

test.use({ trace: 'off', video: 'off', screenshot: 'off' });

test.describe('Part 7: Real Browser Verification on Merge PDF & Split PDF after Clerk Expiration', () => {
  const clerkUserId = 'user_3M3sNtO5XqrMneiYkwHOnZWv9Vk';

  test('Merge PDF: 3 files upload, thumbnails ready, wait past 60s token expiry, enlarged previews, manifest poll, remove file, and execute merge', async ({ page }) => {
    test.setTimeout(300000); // 5 minutes

    queryDb("DELETE FROM daily_file_quotas WHERE user_id = 1");
    queryDb("DELETE FROM file_quota_reservations WHERE user_id = 1");

    const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'm9-merge-'));
    const sizedPdfs = generateSizedPdfs(tempDir, 3, 'merge_test');
    const files = sizedPdfs.map(p => p.path);

    let unexpected401s = 0;
    page.on('response', (response) => {
      const url = response.url();
      if (response.status() === 401 && !url.includes('client/sign_ins')) {
        unexpected401s++;
        console.error('[UNEXPECTED 401 in Merge PDF]', url);
      }
    });

    // Handle Clerk Frontend API token refreshes
    await page.route(/clerk\.accounts\.dev\/v1\/client\/sessions\/([^\/]+)\/tokens/, async (route) => {
      const match = route.request().url().match(/sessions\/([^\/?]+)\/tokens/);
      if (match && match[1]) {
        try {
          const realJwt = await getClerkSessionJwt(match[1]);
          await route.fulfill({
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify({ jwt: realJwt }),
          });
          return;
        } catch (e) {
          console.error('[M9 Test Route] Error fetching Clerk session token:', e);
        }
      }
      await route.continue();
    });

    // 1. Obtain real Clerk sign-in ticket
    const ticket = await createClerkSignInToken(clerkUserId);

    // 2. Open Merge PDF
    await page.goto('/merge-pdf');
    await page.waitForFunction(() => Boolean(window.clerk && window.clerk.loaded));

    // 3. Complete authentication in browser
    const signInResult = await page.evaluate(async (ticket) => {
      try {
        const signIn = await window.clerk.client.signIn.create({
          strategy: 'ticket',
          ticket,
        });
        if (signIn.status === 'complete' && signIn.createdSessionId) {
          await window.clerk.setActive({ session: signIn.createdSessionId });
          return { success: true };
        }
        return { success: false, status: signIn.status };
      } catch (e) {
        return { success: false, error: e.message || String(e) };
      }
    }, ticket);

    expect(signInResult.success, `Clerk sign in failed: ${JSON.stringify(signInResult)}`).toBe(true);

    // Sync session with Laravel
    await page.evaluate(async () => {
      const session = window.clerk.session;
      const token = await session.getToken();
      await fetch('/auth/sync', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content,
          'Authorization': `Bearer ${token}`
        },
        body: JSON.stringify({ clerk_id: window.clerk.user.id })
      });
    });

    // Reload Merge PDF with authenticated cookies
    await page.goto('/merge-pdf');
    await page.waitForFunction(() => Boolean(window.clerk && window.clerk.loaded && window.clerk.user));

    // 4. Upload 3 real PDF files
    const fileInput = page.locator('input[type="file"]').first();
    await fileInput.setInputFiles(files);

    // Wait for all 3 files to be uploaded
    await expect(page.locator('[data-id] >> text=Uploaded')).toHaveCount(3, { timeout: 60000 });

    // Wait for thumbnails to become visible
    await expect(page.locator('[data-id] img')).toHaveCount(3, { timeout: 30000 });

    // Confirm session error banners are NOT visible
    await expect(page.locator('[data-testid="session-error-banner"]')).not.toBeVisible();
    await expect(page.locator('text=Your sign-in session is invalid or expired')).not.toBeVisible();

    // 5. Keep the page open beyond the Clerk token's short expiration period (wait 70 seconds)
    console.log('[Test Merge] Waiting 70s for Clerk JWT to expire while keeping Laravel session alive...');
    await page.waitForTimeout(70000);

    // 6. Confirm thumbnails remain visible after expiration
    await expect(page.locator('[data-id] img')).toHaveCount(3);
    const firstImgSrc = await page.locator('[data-id] img').first().getAttribute('src');
    expect(firstImgSrc).toContain('/thumbnail');

    // Subresource fetch for thumbnail to verify HTTP 200 image/jpeg
    const thumbStatus = await page.evaluate(async (url) => {
      const res = await fetch(url, { credentials: 'same-origin' });
      return { status: res.status, contentType: res.headers.get('content-type') };
    }, firstImgSrc);
    expect(thumbStatus.status).toBe(200);
    expect(thumbStatus.contentType).toContain('image/jpeg');

    // 7. Open enlarged preview for each card
    const previewButtons = page.locator('[data-id] button:has(img)');
    const buttonCount = await previewButtons.count();
    expect(buttonCount).toBeGreaterThanOrEqual(3);

    for (let i = 0; i < 3; i++) {
      await previewButtons.nth(i).click();
      const modal = page.locator('div[aria-labelledby="api-preview-modal-title"]');
      await expect(modal).toBeVisible({ timeout: 5000 });
      const modalImg = modal.locator('img');
      await expect(modalImg).toBeVisible({ timeout: 5000 });
      const modalSrc = await modalImg.getAttribute('src');
      expect(modalSrc).toBeTruthy();

      // Verify preview request returns 200 image/jpeg
      const prevStatus = await page.evaluate(async (url) => {
        const res = await fetch(url, { credentials: 'same-origin' });
        return { status: res.status, contentType: res.headers.get('content-type') };
      }, modalSrc);
      expect(prevStatus.status).toBe(200);
      expect(prevStatus.contentType).toContain('image/jpeg');

      // Close modal with escape
      await page.keyboard.press('Escape');
      await expect(modal).not.toBeVisible({ timeout: 5000 });
      await page.waitForTimeout(200);
    }

    // 8. Poll the manifest
    const manifestResult = await page.evaluate(async () => {
      const sessionId = window.__uploadQueue?.sessionId;
      if (!sessionId) return { error: 'no session' };
      const res = await fetch(`/uploads/sessions/${sessionId}`);
      const data = await res.json();
      return { status: res.status, fileCount: data.files?.length, id: data.id };
    });
    expect(manifestResult.status).toBe(200);
    expect(manifestResult.fileCount).toBe(3);

    // 9. Remove 1 file
    const removeButtons = page.locator('button[title*="Remove"], button[title*="حذف"]');
    await removeButtons.first().click();
    await expect(page.locator('[data-id]')).toHaveCount(2, { timeout: 10000 });

    // 10. Execute merge
    const mergeBtn = page.locator('button:has-text("Merge PDFs"), button:has-text("دمج ملفات PDF")').first();
    await expect(mergeBtn).toBeEnabled({ timeout: 15000 });
    await mergeBtn.click();

    // Verify completed result
    await expect(page.locator('a[href*="/download/"]').first()).toBeVisible({ timeout: 120000 });

    // Verify zero unexpected 401s throughout the entire session lifecycle
    expect(unexpected401s).toBe(0);

    fs.rmSync(tempDir, { recursive: true, force: true });
  });

  test('Split PDF: Upload PDF, wait past 60s Clerk token expiry, verify page count and page previews work without 401', async ({ page }) => {
    test.setTimeout(300000); // 5 minutes

    queryDb("DELETE FROM daily_file_quotas WHERE user_id = 1");
    queryDb("DELETE FROM file_quota_reservations WHERE user_id = 1");

    const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'm9-split-'));
    const sizedPdfs = generateSizedPdfs(tempDir, 1, 'split_test');
    const filePath = sizedPdfs[0].path;

    let unexpected401s = 0;
    page.on('response', (response) => {
      const url = response.url();
      if (response.status() === 401 && !url.includes('client/sign_ins')) {
        unexpected401s++;
        console.error('[UNEXPECTED 401 in Split PDF]', url);
      }
    });

    // Handle Clerk Frontend API token refreshes
    await page.route(/clerk\.accounts\.dev\/v1\/client\/sessions\/([^\/]+)\/tokens/, async (route) => {
      const match = route.request().url().match(/sessions\/([^\/?]+)\/tokens/);
      if (match && match[1]) {
        try {
          const realJwt = await getClerkSessionJwt(match[1]);
          await route.fulfill({
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify({ jwt: realJwt }),
          });
          return;
        } catch (e) {
          console.error('[M9 Test Route] Error fetching Clerk session token:', e);
        }
      }
      await route.continue();
    });

    // 1. Obtain real Clerk sign-in ticket
    const ticket = await createClerkSignInToken(clerkUserId);

    // 2. Open Split PDF
    await page.goto('/split-pdf');
    await page.waitForFunction(() => Boolean(window.clerk && window.clerk.loaded));

    // 3. Complete authentication in browser
    await page.evaluate(async (ticket) => {
      const signIn = await window.clerk.client.signIn.create({
        strategy: 'ticket',
        ticket,
      });
      if (signIn.status === 'complete' && signIn.createdSessionId) {
        await window.clerk.setActive({ session: signIn.createdSessionId });
      }
    }, ticket);

    // Sync session with Laravel
    await page.evaluate(async () => {
      const session = window.clerk.session;
      const token = await session.getToken();
      await fetch('/auth/sync', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content,
          'Authorization': `Bearer ${token}`
        },
        body: JSON.stringify({ clerk_id: window.clerk.user.id })
      });
    });

    // Reload Split PDF with authenticated session
    await page.goto('/split-pdf');
    await page.waitForFunction(() => Boolean(window.clerk && window.clerk.loaded && window.clerk.user));

    // 4. Upload PDF file
    const fileInput = page.locator('input[type="file"]').first();
    await fileInput.setInputFiles([filePath]);

    // Wait for file to reach stored state in queue
    await page.waitForFunction(() => window.__uploadQueue?.items?.[0]?.state === 'stored', { timeout: 60000 });

    // Wait past the 60s Clerk token expiration period
    console.log('[Test Split] Waiting 70s for Clerk JWT to expire while keeping Laravel session alive...');
    await page.waitForTimeout(70000);

    // 5. Confirm page count and pages grid are loaded
    await expect(page.locator('[data-pdf-page]').first()).toBeVisible({ timeout: 30000 });

    // Confirm session error banners are NOT visible
    await expect(page.locator('[data-testid="session-error-banner"]')).not.toBeVisible();
    await expect(page.locator('text=Your sign-in session is invalid or expired')).not.toBeVisible();

    // 6. Confirm page previews work and return HTTP 200 image/jpeg
    const pageImageSrc = await page.locator('[data-pdf-page] img').first().getAttribute('src');
    expect(pageImageSrc).toBeTruthy();

    const pageRes = await page.evaluate(async (url) => {
      const res = await fetch(url, { credentials: 'same-origin' });
      return { status: res.status, contentType: res.headers.get('content-type') };
    }, pageImageSrc);
    expect(pageRes.status).toBe(200);
    expect(pageRes.contentType).toContain('image/jpeg');

    // 7. Click Split Action Button
    const splitBtn = page.locator('button:has(span[x-text="getSubmitSummaryText()"]), button:has-text("Split"), button:has-text("Extract"), button:has-text("تقسيم")').first();
    await expect(splitBtn).toBeEnabled({ timeout: 15000 });
    await splitBtn.click();

    // Wait for completed download link
    await expect(page.locator('a[href*="/download/"]').first()).toBeVisible({ timeout: 120000 });

    expect(unexpected401s).toBe(0);

    fs.rmSync(tempDir, { recursive: true, force: true });
  });
});
