import { spawn, execSync } from 'node:child_process';
import http from 'node:http';
import fs from 'node:fs';
import path from 'node:path';
import os from 'node:os';

const PID_FILE = path.join(os.tmpdir(), 'playwright-e2e-pids.json');
const PORT = 8099;
const URL = `http://127.0.0.1:${PORT}/dev/upload-harness`;

async function checkReady() {
  return new Promise((resolve) => {
    const req = http.get(URL, (res) => {
      resolve(res.statusCode === 200);
    });
    req.on('error', () => resolve(false));
    req.setTimeout(1000, () => {
      req.destroy();
      resolve(false);
    });
  });
}

export default async function globalSetup() {
  console.log('\n[Playwright Global Setup] Starting test dev server on port 8099 and queue worker...');

  const clerkAuthorizedParties = process.env.CLERK_AUTHORIZED_PARTIES
    ? `${process.env.CLERK_AUTHORIZED_PARTIES},http://127.0.0.1:${PORT}`
    : `http://localhost:8000,http://127.0.0.1:8000,http://127.0.0.1:${PORT}`;

  // Start php artisan serve
  const serveProc = spawn('php', ['artisan', 'serve', `--port=${PORT}`], {
    env: {
      ...process.env,
      DB_DATABASE: 'pdf_upload_scratch',
      UPLOADS_HARNESS: 'true',
      CLERK_AUTHORIZED_PARTIES: clerkAuthorizedParties,
    },
    stdio: 'ignore',
  });

  // Start queue:work for background jobs
  const workerProc = spawn('php', ['artisan', 'queue:work', '--queue=heavy,default,thumbnails', '--tries=2', '--max-time=3600', '--sleep=1'], {
    env: {
      ...process.env,
      DB_DATABASE: 'pdf_upload_scratch',
      UPLOADS_HARNESS: 'true',
    },
    stdio: 'ignore',
  });

  // Queue worker runs with normal priority for efficient processing

  fs.writeFileSync(PID_FILE, JSON.stringify({ servePid: serveProc.pid, workerPid: workerProc.pid }));
  console.log(`[Playwright Global Setup] Started server PID ${serveProc.pid}, worker PID ${workerProc.pid}`);

  // Wait for server to become responsive
  const start = Date.now();
  let ready = false;
  while (Date.now() - start < 20000) {
    ready = await checkReady();
    if (ready) break;
    await new Promise((r) => setTimeout(r, 500));
  }

  if (!ready) {
    throw new Error(`Server at ${URL} failed to start within 20s`);
  }
  console.log('[Playwright Global Setup] Server and worker are ready.');
}
