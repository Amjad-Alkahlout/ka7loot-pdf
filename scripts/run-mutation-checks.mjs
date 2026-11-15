import fs from 'node:fs';
import path from 'node:path';
import os from 'node:os';
import { execSync } from 'node:child_process';

const sourceFile = path.resolve('resources/js/uploads/upload-queue.js');
const sourceCode = fs.readFileSync(sourceFile, 'utf8');

const mutations = [
  {
    id: 1,
    desc: 'Remove stale-attempt check in xhr.onload (mutation 1)',
    mutate: (code) => {
      return code.replace(
        'if (item.currentAttemptId !== attemptId) return;',
        '/* mutated: removed stale-attempt check */'
      );
    },
  },
  {
    id: 2,
    desc: 'Make stall timer declare failure instead of reconciling (mutation 2)',
    mutate: (code) => {
      return code.replaceAll(
        'this.reconcile(item, attemptId).catch(() => {});',
        "item.state = 'failed_retryable'; this.notify();"
      );
    },
  },
  {
    id: 3,
    desc: 'Generate a new client_file_id on retry (mutation 3)',
    mutate: (code) => {
      return code.replace(
        'item.state = \'queued\';\n    item.phase = null;',
        "item.state = 'queued';\n    item.phase = null;\n    item.clientFileId = this.deps.uuid();"
      );
    },
  },
  {
    id: 4,
    desc: 'Start next upload synchronously in XHR callback instead of schedulePump (mutation 4)',
    mutate: (code) => {
      return code.replace(
        'this.schedulePump();\n      } else if (status === 409)',
        'this.pump();\n      } else if (status === 409)'
      );
    },
  },
  {
    id: 5,
    desc: 'Auto-retry 422 responses (mutation 5)',
    mutate: (code) => {
      return code.replace(
        "} else if (status === 422) {\n        item.state = 'rejected';",
        "} else if (status === 422) {\n        item.state = 'queued';"
      );
    },
  },
  {
    id: 6,
    desc: 'Skip DELETE after cancel (omit sendIdempotentDelete) (mutation 6)',
    mutate: (code) => {
      return code.replaceAll(
        'this.sendIdempotentDelete(item.clientFileId).catch(() => {});',
        '/* mutated: omit delete */'
      );
    },
  },
];

console.log('--- RUNNING MUTATION CHECKS ---');
const results = [];

for (const m of mutations) {
  const tempPath = path.join(os.tmpdir(), `upload-queue-mut${m.id}.js`);
  const mutatedCode = m.mutate(sourceCode);
  if (mutatedCode === sourceCode) {
    console.error(`Mutation ${m.id} failed to apply replacement!`);
    process.exit(1);
  }

  fs.writeFileSync(tempPath, mutatedCode, 'utf8');

  let output = '';
  let failedTests = [];
  try {
    output = execSync('node --test tests/js/upload-queue.test.js tests/js/upload-queue-simulation.test.js', {
      env: { ...process.env, UPLOAD_QUEUE_PATH: tempPath },
      encoding: 'utf8',
      stdio: ['pipe', 'pipe', 'pipe'],
    });
    console.log(`Mutation ${m.id} unexpectedly passed all tests!`);
    results.push({ id: m.id, desc: m.desc, passed: true, failedTests: [] });
  } catch (err) {
    output = (err.stdout || '') + (err.stderr || '');
    const lines = output.split('\n');
    for (const line of lines) {
      if (line.includes('✖') && !line.includes('UploadQueue Unit Test Suite') && !line.includes('failing tests')) {
        failedTests.push(line.trim());
      }
    }
    results.push({ id: m.id, desc: m.desc, passed: false, failedTests });
  } finally {
    if (fs.existsSync(tempPath)) {
      fs.unlinkSync(tempPath);
    }
  }
}

console.log('\n--- MUTATION CHECK SUMMARY ---');
for (const r of results) {
  console.log(`Mutation ${r.id}: ${r.desc}`);
  console.log(`  Killed: ${!r.passed ? 'YES' : 'NO'}`);
  console.log(`  Failed tests:\n    ${r.failedTests.join('\n    ')}`);
}
