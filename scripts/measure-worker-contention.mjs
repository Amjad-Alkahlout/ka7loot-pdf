import http from 'node:http';
import fs from 'node:fs';
import path from 'node:path';
import { spawn, execSync } from 'node:child_process';

const FIXTURE_DIR = process.env.HEIC_REAL_FIXTURE_DIR || 'C:\\heic-fixtures';
const PORT = 8092;
const BASE_URL = `http://127.0.0.1:${PORT}`;

if (!fs.existsSync(FIXTURE_DIR)) {
  console.error(`Fixture directory ${FIXTURE_DIR} not found!`);
  process.exit(1);
}

const heicFiles = fs.readdirSync(FIXTURE_DIR).filter((f) => f.toUpperCase().endsWith('.HEIC')).sort();
if (heicFiles.length < 3) {
  console.error(`Expected at least 3 HEIC fixtures in ${FIXTURE_DIR}, found ${heicFiles.length}`);
  process.exit(1);
}

console.log(`Using ${heicFiles.length} real HEIC fixtures from ${FIXTURE_DIR}`);

// Prepare 36-file batch cycling the fixtures
const fileBuffers = heicFiles.map((name) => {
  const p = path.join(FIXTURE_DIR, name);
  return {
    name,
    buffer: fs.readFileSync(p),
    size: fs.statSync(p).size,
  };
});

const batch36 = Array.from({ length: 36 }, (_, i) => {
  const src = fileBuffers[i % fileBuffers.length];
  return {
    clientFileId: `contention-f-${i + 1}`,
    name: `photo_${i + 1}_${src.name}`,
    buffer: src.buffer,
    size: src.size,
  };
});

const totalBytes = batch36.reduce((acc, f) => acc + f.size, 0);
console.log(`Prepared 36-file batch: ${(totalBytes / (1024 * 1024)).toFixed(2)} MB total`);

function percentile(arr, p) {
  if (!arr || arr.length === 0) return 0;
  const sorted = [...arr].sort((a, b) => a - b);
  const index = (p / 100) * (sorted.length - 1);
  const lower = Math.floor(index);
  const upper = Math.ceil(index);
  const weight = index - lower;
  return Math.round(sorted[lower] * (1 - weight) + sorted[upper] * weight);
}

function stopProcess(pid) {
  if (!pid) return;
  try {
    execSync(`taskkill /F /T /PID ${pid}`, { stdio: 'ignore' });
  } catch (e) {}
}

async function pool(items, concurrency, fn) {
  const queue = [...items];
  const workers = Array.from({ length: concurrency }, async () => {
    while (queue.length > 0) {
      const item = queue.shift();
      if (!item) break;
      await fn(item);
    }
  });
  await Promise.all(workers);
}

async function request(url, options = {}) {
  const method = options.method || 'GET';
  const headers = options.headers || {};
  return new Promise((resolve, reject) => {
    const parsed = new URL(url);
    const req = http.request(
      {
        hostname: parsed.hostname,
        port: parsed.port,
        path: parsed.pathname + parsed.search,
        method,
        headers,
      },
      (res) => {
        let body = '';
        res.on('data', (c) => (body += c));
        res.on('end', () => {
          let data = null;
          try {
            data = JSON.parse(body);
          } catch (e) {
            data = body;
          }
          resolve({ status: res.statusCode, headers: res.headers, data });
        });
      }
    );
    req.on('error', reject);
    if (options.body) {
      req.write(options.body);
    }
    req.end();
  });
}

async function runUploadRun(runLabel) {
  // 1. Get CSRF token and cookie from /
  const initRes = await request(`${BASE_URL}/`);
  const setCookie = initRes.headers['set-cookie'] || [];
  let cookieHeader = setCookie.map((c) => c.split(';')[0]).join('; ');
  let xsrf = null;
  for (const c of setCookie) {
    if (c.startsWith('XSRF-TOKEN=')) {
      xsrf = decodeURIComponent(c.split(';')[0].substring(11));
    }
  }

  // 2. Create session
  const sessRes = await request(`${BASE_URL}/uploads/sessions`, {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      Accept: 'application/json',
      Cookie: cookieHeader,
      'X-XSRF-TOKEN': xsrf,
    },
    body: JSON.stringify({ tool: 'heic_to_pdf' }),
  });

  if (sessRes.status !== 201) {
    throw new Error(`Failed to create session: ${sessRes.status} ${JSON.stringify(sessRes.data)}`);
  }
  const sessionId = sessRes.data.id;

  // 3. Upload 36 files at concurrency 2
  const putLatencies = [];
  const startWall = Date.now();

  await pool(batch36, 2, async (file) => {
    const t0 = Date.now();
    const putRes = await request(`${BASE_URL}/uploads/sessions/${sessionId}/files/${file.clientFileId}`, {
      method: 'PUT',
      headers: {
        'Content-Type': 'application/octet-stream',
        'Content-Length': String(file.size),
        'X-File-Name': encodeURIComponent(file.name),
        Cookie: cookieHeader,
        'X-XSRF-TOKEN': xsrf,
      },
      body: file.buffer,
    });
    const t1 = Date.now();
    putLatencies.push(t1 - t0);
    if (putRes.status !== 200) {
      throw new Error(`PUT ${file.clientFileId} failed: ${putRes.status} ${JSON.stringify(putRes.data)}`);
    }
  });

  const totalTimeMs = Date.now() - startWall;

  return {
    totalTimeMs,
    p50: percentile(putLatencies, 50),
    p95: percentile(putLatencies, 95),
    max: Math.max(...putLatencies),
  };
}

async function main() {
  console.log(`Starting dev server on port ${PORT}...`);
  const serveProcess = spawn('php', ['artisan', 'serve', `--port=${PORT}`], {
    env: { ...process.env, DB_DATABASE: 'pdf_upload_scratch' },
    stdio: 'ignore',
  });

  await new Promise((r) => setTimeout(r, 2000));

  // Verify server responding
  try {
    await request(`${BASE_URL}/`);
    console.log(`Dev server is responding at ${BASE_URL}.`);
  } catch (e) {
    console.error(`Dev server failed to start:`, e.message);
    stopProcess(serveProcess.pid);
    process.exit(1);
  }

  const setups = [
    { name: 'Setup 1: No Worker', workerMode: 'none' },
    { name: 'Setup 2: queue:work (Normal)', workerMode: 'normal' },
    { name: 'Setup 3: queue:work (BelowNormal)', workerMode: 'below_normal' },
  ];

  const results = {};

  try {
    for (const setup of setups) {
      console.log(`\n======================================================`);
      console.log(`=== RUNNING ${setup.name.toUpperCase()} (3 RUNS) ===`);
      console.log(`======================================================`);
      results[setup.name] = [];

      for (let run = 1; run <= 3; run++) {
        // Clear queue before run
        try {
          execSync('php artisan queue:clear --queue=heavy,default,thumbnails', {
            env: { ...process.env, DB_DATABASE: 'pdf_upload_scratch' },
            stdio: 'ignore',
          });
        } catch (e) {}

        let workerProcess = null;
        if (setup.workerMode === 'normal') {
          workerProcess = spawn('php', ['artisan', 'queue:work', '--queue=heavy,default,thumbnails', '--tries=2', '--max-time=3600'], {
            env: { ...process.env, DB_DATABASE: 'pdf_upload_scratch' },
            stdio: 'ignore',
          });
          console.log(`[Run ${run}] Started queue:work (PID: ${workerProcess.pid})`);
        } else if (setup.workerMode === 'below_normal') {
          workerProcess = spawn('php', ['artisan', 'queue:work', '--queue=heavy,default,thumbnails', '--tries=2', '--max-time=3600'], {
            env: { ...process.env, DB_DATABASE: 'pdf_upload_scratch' },
            stdio: 'ignore',
          });
          try {
            execSync(`powershell -Command "(Get-Process -Id ${workerProcess.pid}).PriorityClass = [System.Diagnostics.ProcessPriorityClass]::BelowNormal"`);
            console.log(`[Run ${run}] Started queue:work BelowNormal (PID: ${workerProcess.pid})`);
          } catch (e) {
            console.warn(`[Run ${run}] Could not set BelowNormal priority:`, e.message);
          }
        }

        if (workerProcess) {
          await new Promise((r) => setTimeout(r, 1000));
        }

        console.log(`[Run ${run}] Executing 36 uploads (concurrency 2)...`);
        const runMetrics = await runUploadRun(`${setup.name} Run ${run}`);
        console.log(`[Run ${run}] Finished: Total=${runMetrics.totalTimeMs}ms, PUT p50=${runMetrics.p50}ms, p95=${runMetrics.p95}ms, max=${runMetrics.max}ms`);

        // Stop worker immediately after uploads finish
        if (workerProcess && workerProcess.pid) {
          stopProcess(workerProcess.pid);
          console.log(`[Run ${run}] Stopped worker PID: ${workerProcess.pid}`);
        }

        results[setup.name].push(runMetrics);

        // Pause briefly between runs
        await new Promise((r) => setTimeout(r, 1500));
      }
    }

    console.log(`\n========================================================================================`);
    console.log(`=== STEP 0d: WORKER CONTENTION MEASUREMENT RESULTS                                  ===`);
    console.log(`========================================================================================\n`);

    console.log(`| Setup | Run | Total Time (ms) | PUT p50 (ms) | PUT p95 (ms) | PUT max (ms) |`);
    console.log(`|---|---|---|---|---|---|`);

    for (const setup of setups) {
      const runs = results[setup.name];
      for (let i = 0; i < runs.length; i++) {
        const r = runs[i];
        console.log(`| ${setup.name} | Run ${i + 1} | ${r.totalTimeMs} | ${r.p50} | ${r.p95} | ${r.max} |`);
      }
      const totalTimes = runs.map((r) => r.totalTimeMs);
      const p50s = runs.map((r) => r.p50);
      const p95s = runs.map((r) => r.p95);
      const maxs = runs.map((r) => r.max);
      console.log(`| **${setup.name} (Median)** | **Summary** | **${percentile(totalTimes, 50)}** | **${percentile(p50s, 50)}** | **${percentile(p95s, 50)}** | **${percentile(maxs, 50)}** |\n`);
    }

  } finally {
    if (serveProcess && serveProcess.pid) {
      stopProcess(serveProcess.pid);
    }
  }
}

main().catch((err) => {
  console.error('Fatal benchmark error:', err);
  process.exit(1);
});
