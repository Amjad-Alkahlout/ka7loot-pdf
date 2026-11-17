import { test, expect } from '@playwright/test';
import https from 'node:https';
import fs from 'node:fs';
import path from 'node:path';
import { execSync } from 'node:child_process';
import { getRealHeicFiles, cleanupTempFiles } from '../e2e/helpers/fixtures.js';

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

test.describe('C10: Authenticated Clerk Token Expiry and Session Lifecycle', () => {

  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('signs in, stays idle 75s (token lifetime 60s), uploads 6 real HEICs, all stored without 401', async ({ page }) => {
    test.setTimeout(180000); // 3 minutes total (75s idle + uploads)

    queryDb("DELETE FROM daily_file_quotas WHERE user_id = 1");
    queryDb("DELETE FROM file_quota_reservations WHERE user_id = 1");

    let responses401 = 0;
    let clearingSetCookieCount = 0;

    page.on('response', (response) => {
      if (response.status() === 401) {
        responses401++;
      }
      const setCookie = response.headers()['set-cookie'] || '';
      if (setCookie.includes('__session=') && (setCookie.includes('Max-Age=0') || setCookie.includes('expires=') || setCookie.includes('deleted'))) {
        clearingSetCookieCount++;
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
          console.error('[C10 Test Route] Error fetching Clerk session token:', e);
        }
      }
      await route.continue();
    });

    // 1. Obtain real Clerk sign-in ticket
    const clerkUserId = 'user_3M3sNtO5XqrMneiYkwHOnZWv9Vk';
    const ticket = await createClerkSignInToken(clerkUserId);

    // 2. Navigate to /heic-to-pdf
    await page.goto('/heic-to-pdf');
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
          return { success: true, status: signIn.status };
        }
        return { success: false, status: signIn.status };
      } catch (e) {
        return { success: false, error: e.message || String(e) };
      }
    }, ticket);

    expect(signInResult.success, `Clerk signIn failed: ${signInResult.error}`).toBe(true);

    // Wait for Laravel session synchronization
    await page.waitForFunction(() => {
      const el = document.getElementById('clerk-auth-controls');
      return el && el.dataset.authenticated === 'true';
    }, { timeout: 30000 });

    // 4. Stay idle 75 seconds (JWT lifetime is 60s)
    console.log('[C10 Test] Staying idle 75 seconds to allow JWT token to expire...');
    await page.waitForTimeout(75000);
    console.log('[C10 Test] 75 seconds idle elapsed. Proceeding with upload.');

    // 5. Upload 6 real HEICs
    const files = getRealHeicFiles(6, 'c10_idle');
    const fileInput = page.locator('input[type="file"]').first();
    await fileInput.setInputFiles(files);

    // 6. Assert all 6 reach stored state
    await page.waitForFunction(() => {
      const q = window.__uploadQueue;
      return q && q.items && q.items.length === 6 && q.items.every((i) => i.state === 'stored');
    }, { timeout: 60000 });

    // 7. Assert no 401 response and user still authenticated
    expect(responses401).toBe(0);
    await expect(page.locator('#clerk-auth-controls')).toHaveAttribute('data-authenticated', 'true');

    console.log(`[C10 Report] 401 responses: ${responses401}`);
    console.log(`[C10 Report] Set-Cookie headers clearing __session: ${clearingSetCookieCount}`);
  });

  test('Variant: remove __session cookie after sign-in -> shows sign-in-again message, no hang, no stalled text', async ({ page }) => {
    test.setTimeout(60000);

    page.on('console', (msg) => console.log(`[C10 Console ${msg.type()}] ${msg.text()}`));
    page.on('pageerror', (err) => console.log(`[C10 PageError] ${err}`));
    page.on('request', (req) => console.log(`[C10 REQ] ${req.method()} ${req.url()}`));
    page.on('response', (res) => console.log(`[C10 RES] ${res.status()} ${res.request().method()} ${res.url()}`));

    queryDb("DELETE FROM daily_file_quotas WHERE user_id = 1");
    queryDb("DELETE FROM file_quota_reservations WHERE user_id = 1");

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
          console.error('[C10 Test Route] Error fetching Clerk session token:', e);
        }
      }
      await route.continue();
    });

    const clerkUserId = 'user_3M3sNtO5XqrMneiYkwHOnZWv9Vk';
    const ticket = await createClerkSignInToken(clerkUserId);

    await page.goto('/heic-to-pdf');
    await page.waitForFunction(() => Boolean(window.clerk && window.clerk.loaded));

    const signInResult = await page.evaluate(async (ticket) => {
      try {
        const signIn = await window.clerk.client.signIn.create({
          strategy: 'ticket',
          ticket,
        });
        if (signIn.status === 'complete' && signIn.createdSessionId) {
          await window.clerk.setActive({ session: signIn.createdSessionId });
          return { success: true, status: signIn.status };
        }
        return { success: false, status: signIn.status };
      } catch (e) {
        return { success: false, error: e.message || String(e) };
      }
    }, ticket);

    await page.waitForLoadState('networkidle');
    await page.waitForFunction(() => {
      const el = document.getElementById('clerk-auth-controls');
      return el && el.dataset.authenticated === 'true';
    }, { timeout: 30000 });
    await page.waitForTimeout(2000);

    // Variant: remove/invalidate the __session cookie after sign-in and start an upload
    await page.context().addCookies([
      { name: '__session', value: 'invalid_expired_token', domain: '127.0.0.1', path: '/' }
    ]);
    await page.evaluate(() => {
      window.__getFreshClerkToken = async () => 'invalid_expired_token';
      if (window.clerk?.session) {
        window.clerk.session.getToken = async () => 'invalid_expired_token';
      }
    });

    const files = getRealHeicFiles(2, 'c10_removed_cookie');
    const fileInput = page.locator('input[x-ref="initialFileInput"]');
    await fileInput.setInputFiles(files);

    // Assert: sign-in-again message shows in error banner
    const banner = page.locator('[data-testid="session-error-banner"]');
    await expect(banner).toBeVisible({ timeout: 15000 });
    const bannerText = await banner.textContent();
    expect(bannerText.toLowerCase()).toContain('sign in again');

    // Assert: no hang, no "stalled" text on page
    const pageText = await page.locator('body').textContent();
    expect(pageText.toLowerCase()).not.toContain('stalled');
  });
});
