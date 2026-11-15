import { execSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import os from 'node:os';

const PID_FILE = path.join(os.tmpdir(), 'playwright-e2e-pids.json');

function killPid(pid) {
  if (!pid) return;
  try {
    execSync(`taskkill /F /T /PID ${pid}`, { stdio: 'ignore' });
  } catch (e) {}
}

export default async function globalTeardown() {
  console.log('\n[Playwright Global Teardown] Stopping dev server and queue worker...');
  if (fs.existsSync(PID_FILE)) {
    try {
      const { servePid, workerPid } = JSON.parse(fs.readFileSync(PID_FILE, 'utf8'));
      killPid(servePid);
      killPid(workerPid);
      console.log(`[Playwright Global Teardown] Terminated PIDs ${servePid}, ${workerPid}`);
    } catch (e) {
      console.warn('Error reading PID file in teardown:', e.message);
    }
    try {
      fs.unlinkSync(PID_FILE);
    } catch (e) {}
  }
}
