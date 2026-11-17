import { test, expect } from '@playwright/test';
import https from 'node:https';
import fs from 'node:fs';
import path from 'node:path';
import os from 'node:os';
import { execSync } from 'node:child_process';
import { getRealHeicFiles, cleanupTempFiles } from '../e2e/helpers/fixtures.js';
import { downloadResultPdf, getPdfPageCount } from './helpers/pdf-helper.js';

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

test.use({ trace: 'off', video: 'off', screenshot: 'off' });

test.describe('Authenticated 42-File HEIC to PDF End-to-End Test', () => {

  test.afterEach(() => {
    cleanupTempFiles();
  });

  test('executes real authenticated Clerk session with 42 real HEIC files', async ({ page }) => {
    test.setTimeout(600000); // 10 minutes for 42 real files conversion

    // Ensure user 1 has full clean quota before starting test
    queryDb("DELETE FROM daily_file_quotas WHERE user_id = 1");
    queryDb("DELETE FROM file_quota_reservations WHERE user_id = 1");

    const consoleErrors = [];
    page.on('console', (msg) => {
      const txt = msg.text();
      if (msg.type() === 'error') {
        consoleErrors.push(txt);
        console.log('[Browser Console ERROR]', txt);
      } else {
        console.log(`[Browser Console ${msg.type()}]`, txt);
      }
    });

    const networkResponses = [];
    const uploadSessionsResponses = [];
    const uploadFilesResponses = [];

    page.on('response', (response) => {
      const url = response.url();
      const status = response.status();
      networkResponses.push({ url, status });

      if (status >= 400) {
        console.log(`[HTTP ERROR ${status}] ${response.request().method()} ${url}`);
        response.text().then((t) => console.log(`[HTTP ERROR ${status} BODY] ${t.substring(0, 300)}`)).catch(() => {});
      }

      if (url.includes('livewire') || url.includes('/uploads/sessions')) {
        console.log(`[Network ${response.request().method()}] ${url} -> ${status}`);
      }

      if (url.includes('/uploads/sessions') && !url.includes('/files/')) {
        uploadSessionsResponses.push({ url, status, method: response.request().method() });
      }
      if (url.includes('/files/')) {
        uploadFilesResponses.push({ url, status, method: response.request().method() });
      }
    });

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

    page.on('requestfailed', (req) => {
      console.log(`[REQUEST FAILED] ${req.method()} ${req.url()}: ${req.failure()?.errorText}`);
    });

    // Handle Clerk Frontend API token refreshes by minting a real JWT via Clerk Backend API
    await page.route(/clerk\.accounts\.dev\/v1\/client\/sessions\/([^\/]+)\/tokens/, async (route) => {
      const match = route.request().url().match(/sessions\/([^\/?]+)\/tokens/);
      if (match && match[1]) {
        try {
          const realJwt = await getClerkSessionJwt(match[1]);
          console.log('[Test Route] Refreshed real Clerk session token for session:', match[1]);
          await route.fulfill({
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify({ jwt: realJwt }),
          });
          return;
        } catch (e) {
          console.error('[Test Route] Error fetching Clerk session token:', e);
        }
      }
      await route.continue();
    });

    // 1. Obtain real Clerk sign-in ticket for registered test user
    const clerkUserId = 'user_3M3sNtO5XqrMneiYkwHOnZWv9Vk';
    const ticket = await createClerkSignInToken(clerkUserId);
    console.log('[Test] Successfully created real Clerk sign-in token for user:', clerkUserId);

    // 2. Navigate to /heic-to-pdf
    await page.goto('/heic-to-pdf');
    await page.waitForFunction(() => Boolean(window.clerk && window.clerk.loaded));
    console.log('[Test] Clerk client loaded in browser page.');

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
    console.log('[Test] Clerk active session established in browser.');

    // Wait for Laravel session synchronization
    await page.waitForFunction(() => {
      const el = document.getElementById('clerk-auth-controls');
      return el && el.dataset.authenticated === 'true';
    }, { timeout: 30000 });

    const isLaravelAuth = await page.evaluate(() => {
      const el = document.getElementById('clerk-auth-controls');
      return el?.dataset?.authenticated === 'true';
    });
    expect(isLaravelAuth).toBe(true);
    console.log('[Test] Laravel session authenticated: true');

    await page.waitForFunction(() => Boolean(window.clerk?.user?.id), { timeout: 15000 });
    const browserClerkUser = await page.evaluate(() => window.clerk?.user?.id);
    expect(browserClerkUser).toBe(clerkUserId);
    console.log('[Test] Browser Clerk user verified:', browserClerkUser);

    // 4. Prepare 42 real HEIC fixture files
    const fileCount = 42;
    const files = getRealHeicFiles(fileCount, 'auth42');
    const totalBytes = files.reduce((acc, f) => acc + fs.statSync(f).size, 0);
    console.log(`[Test] Prepared ${fileCount} real HEIC files (Total bytes: ${totalBytes})`);

    // 5. Upload 42 files into the uploader
    const sessionCreatePromise = page.waitForResponse(
      (res) => res.url().includes('/uploads/sessions') && res.request().method() === 'POST' && res.status() === 201,
      { timeout: 30000 }
    );

    const fileInput = page.locator('input[type="file"]').first();
    await fileInput.setInputFiles(files);

    const sessionCreateResponse = await sessionCreatePromise;
    const sessionJson = await sessionCreateResponse.json();
    const sessionId = sessionJson.id;

    console.log('[Test] Created upload session:', sessionId);
    console.log('[Test] Session limits returned:', JSON.stringify(sessionJson.limits));

    // Assert max_files is 50
    expect(sessionJson.limits.max_files).toBe(50);

    // 6. Inspect scratch database for the created upload_session
    const sessionDbRows = queryDb(`SELECT id, user_id, guest_key, status, max_files, tool FROM upload_sessions WHERE id = '${sessionId}'`);
    console.log('[Test] Database upload_sessions row:', JSON.stringify(sessionDbRows[0]));

    expect(sessionDbRows.length).toBe(1);
    expect(sessionDbRows[0].user_id).toBe(1);
    expect(sessionDbRows[0].guest_key).toBeNull();
    expect(sessionDbRows[0].max_files).toBe(50);
    expect(sessionDbRows[0].tool).toBe('heic_to_pdf');

    // 7. Wait for all 42 files to reach stored status
    console.log('[Test] Waiting for all 42 files to complete upload...');
    await expect(page.locator(`:has-text("${fileCount} Files")`).first()).toBeVisible({ timeout: 60000 });
    await expect(page.locator('[data-id] >> text=Uploaded')).toHaveCount(fileCount, { timeout: 180000 });
    console.log('[Test] All 42 files uploaded and stored successfully.');

    // 8. Verify database file records (no duplicates)
    const fileDbRows = queryDb(`SELECT count(*) as total, count(distinct client_file_id) as distinct_files FROM upload_files WHERE upload_session_id = '${sessionId}' AND status = 'stored'`);
    console.log('[Test] Database stored upload_files count:', JSON.stringify(fileDbRows[0]));
    expect(fileDbRows[0].total).toBe(42);
    expect(fileDbRows[0].distinct_files).toBe(42);

    // Verify no duplicate reservations before commit
    const initialReservations = queryDb(`SELECT count(*) as total FROM file_quota_reservations WHERE user_id = 1`);
    console.log('[Test] Pre-commit quota reservations for user 1:', initialReservations[0].total);

    // 9. Verify network health
    const unexpectedResponses = networkResponses.filter(
      (r) => r.status === 401 || r.status === 403 || r.status === 404 || r.status === 410 || r.status === 422 || r.status >= 500
    );
    expect(unexpectedResponses, `Unexpected HTTP errors occurred: ${JSON.stringify(unexpectedResponses)}`).toHaveLength(0);

    // 10. Click Convert
    const convertBtn = page.locator('button:has-text("Convert HEIC to PDF"), button:has-text("تحويل HEIC إلى PDF")').first();
    await expect(convertBtn).toBeEnabled({ timeout: 30000 });
    console.log('[Test] Clicking Convert button...');
    await convertBtn.click();

    // 11. Wait for completion (download link available)
    console.log('[Test] Waiting for conversion to complete (download link)...');
    const downloadLink = page.locator('a[href*="/download/"]').first();
    await expect(downloadLink).toBeVisible({ timeout: 480000 });
    console.log('[Test] Conversion finished. Download link visible.');

    // 12. Download PDF and assert exactly 42 pages
    const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'auth-42-dl-'));
    const downloadedPdf = await downloadResultPdf(page, tempDir);
    console.log('[Test] Downloaded PDF to:', downloadedPdf);

    const pages = getPdfPageCount(downloadedPdf);
    console.log(`[Test] Resulting PDF Page Count: ${pages}`);
    expect(pages, `Expected 42 pages in resulting PDF, found ${pages}`).toBe(42);

    // 13. Verify post-commit database records
    const postJobs = queryDb(`SELECT id, user_id, tool_type, status FROM file_jobs WHERE user_id = 1 ORDER BY created_at DESC LIMIT 1`);
    console.log('[Test] Database FileJob:', JSON.stringify(postJobs[0]));
    expect(postJobs.length).toBe(1);
    expect(postJobs[0].user_id).toBe(1);

    const postReservations = queryDb(`SELECT id, file_job_id, subject_type, user_id, units, status FROM file_quota_reservations WHERE file_job_id = '${postJobs[0].id}'`);
    console.log('[Test] Database Quota Reservation:', JSON.stringify(postReservations));
    expect(postReservations.length).toBe(1);
    expect(postReservations[0].subject_type).toBe('user');
    expect(postReservations[0].user_id).toBe(1);
    expect(postReservations[0].units).toBe(42);

    // Check console errors
    console.log('[Test] Browser console errors count:', consoleErrors.length);
    expect(consoleErrors).toHaveLength(0);

    // Cleanup download dir
    fs.rmSync(tempDir, { recursive: true, force: true });
    console.log('[Test] Authenticated 42-file test completed successfully!');
  });
});
