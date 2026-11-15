import http from 'node:http';
import { spawn, execSync } from 'node:child_process';
import path from 'node:path';

const PORT = 8199;
const ROUTER = path.resolve('tests/js/helpers/dev-serialization-router.php');

function stopPid(pid) {
  if (!pid) return;
  try {
    execSync(`taskkill /F /T /PID ${pid}`, { stdio: 'ignore' });
  } catch (e) {}
}

async function run() {
  console.log(`Starting standalone PHP dev server on 127.0.0.1:${PORT}...`);
  const server = spawn('php', ['-S', `127.0.0.1:${PORT}`, ROUTER], {
    stdio: 'ignore',
  });

  try {
    // Wait for server ready
    for (let i = 0; i < 20; i++) {
      await new Promise((r) => setTimeout(r, 100));
      const up = await new Promise((resolve) => {
        const req = http.get(`http://127.0.0.1:${PORT}/health`, (res) => resolve(true));
        req.on('error', () => resolve(false));
        req.setTimeout(200, () => {
          req.destroy();
          resolve(false);
        });
      });
      if (up) break;
    }

    console.log(`Server started (PID: ${server.pid}). Sending simultaneous requests...`);
    const tStart = Date.now();
    let t1End = null;
    let t2End = null;

    const p1 = new Promise((resolve, reject) => {
      const t0 = Date.now();
      http.get(`http://127.0.0.1:${PORT}/dev-slow`, (res) => {
        let body = '';
        res.on('data', (c) => (body += c));
        res.on('end', () => {
          t1End = Date.now();
          resolve({ duration: t1End - t0, body });
        });
      }).on('error', reject);
    });

    await new Promise((r) => setTimeout(r, 50));

    const p2 = new Promise((resolve, reject) => {
      const t0 = Date.now();
      http.get(`http://127.0.0.1:${PORT}/dev-fast`, (res) => {
        let body = '';
        res.on('data', (c) => (body += c));
        res.on('end', () => {
          t2End = Date.now();
          resolve({ duration: t2End - t0, body });
        });
      }).on('error', reject);
    });

    const [r1, r2] = await Promise.all([p1, p2]);
    const isSerialized = r2.duration > 1000;

    console.log(`Request 1 (slow, 2s sleep) duration: ${r1.duration} ms (finished at T+${t1End - tStart} ms)`);
    console.log(`Request 2 (fast) duration: ${r2.duration} ms (finished at T+${t2End - tStart} ms)`);
    console.log(`Result: ${isSerialized ? 'SERIALIZED (Request 2 blocked behind Request 1)' : 'CONCURRENT'}`);

    return { isSerialized, r1, r2 };
  } finally {
    stopPid(server.pid);
  }
}

run().catch((err) => {
  console.error(err);
  process.exit(1);
});
