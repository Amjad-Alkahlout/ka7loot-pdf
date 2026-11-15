import http from 'node:http';
import { execSync } from 'node:child_process';

const BASE_URL = process.env.BASE_URL || 'http://127.0.0.1:8088';
const parsedUrl = new URL(BASE_URL);
const HOST = parsedUrl.hostname;
const PORT = parsedUrl.port || 80;

const agent = new http.Agent({
  keepAlive: true,
  maxSockets: 60,
  maxFreeSockets: 60,
});

function request(options, data = null) {
  return new Promise((resolve, reject) => {
    const req = http.request(
      {
        host: HOST,
        port: PORT,
        agent,
        ...options,
      },
      (res) => {
        const chunks = [];
        res.on('data', (c) => chunks.push(c));
        res.on('end', () => {
          const body = Buffer.concat(chunks).toString('utf8');
          resolve({
            statusCode: res.statusCode,
            headers: res.headers,
            body,
          });
        });
      }
    );
    req.on('error', reject);
    if (data) {
      req.write(data);
    }
    req.end();
  });
}

function parseCookies(headers) {
  const setCookie = headers['set-cookie'] || [];
  const map = new Map();
  for (const cookieStr of setCookie) {
    const parts = cookieStr.split(';')[0].split('=');
    const name = parts[0].trim();
    const val = parts.slice(1).join('=').trim();
    map.set(name, val);
  }
  return map;
}

function formatCookieHeader(map) {
  const pairs = [];
  for (const [k, v] of map.entries()) {
    pairs.push(`${k}=${v}`);
  }
  return pairs.join('; ');
}

function createSyntheticPdfBuffer(sizeBytes) {
  const header = Buffer.from('%PDF-1.4\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n');
  const footer = Buffer.from('\nxref\n0 4\n0000000000 65535 f \ntrailer\n<< /Size 4 /Root 1 0 R >>\nstartxref\n190\n%%EOF\n');
  const overhead = header.length + footer.length;
  const paddingSize = Math.max(0, sizeBytes - overhead);
  const padding = Buffer.alloc(paddingSize, 0x20); // space padding
  return Buffer.concat([header, padding, footer]);
}

async function main() {
  console.log(`[Race Test] Starting 60-concurrent-PUT test against ${BASE_URL}...`);

  // Step 1: Initial GET to obtain session cookie & CSRF token
  const initRes = await request({
    path: '/dev/upload-harness',
    method: 'GET',
    headers: { Accept: 'text/html' },
  });

  if (initRes.statusCode !== 200) {
    throw new Error(`Failed to load /dev/upload-harness: HTTP ${initRes.statusCode}`);
  }

  const cookies = parseCookies(initRes.headers);
  const xsrfToken = decodeURIComponent(cookies.get('XSRF-TOKEN') || '');
  const cookieHeader = formatCookieHeader(cookies);

  if (!xsrfToken) {
    throw new Error('Could not find XSRF-TOKEN cookie in response');
  }

  // Step 2: Create an upload session
  const createRes = await request(
    {
      path: '/uploads/sessions',
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
        'X-XSRF-TOKEN': xsrfToken,
        Cookie: cookieHeader,
      },
    },
    JSON.stringify({ tool: 'merge_pdf' })
  );

  if (createRes.statusCode !== 201 && createRes.statusCode !== 200) {
    throw new Error(`Failed to create session: HTTP ${createRes.statusCode}: ${createRes.body}`);
  }

  const sessionData = JSON.parse(createRes.body);
  const sessionId = sessionData.id;
  console.log(`[Race Test] Created session: ${sessionId}`);

  // Update cookies if returned
  if (createRes.headers['set-cookie']) {
    const updated = parseCookies(createRes.headers);
    for (const [k, v] of updated.entries()) {
      cookies.set(k, v);
    }
  }

  // Step 3: Prepare 60 concurrent PUT requests (100 KB payload each)
  const FILE_COUNT = 60;
  const FILE_SIZE = 100 * 1024; // 102,400 bytes
  const pdfBuffer = createSyntheticPdfBuffer(FILE_SIZE);
  const expectedTotalBytes = FILE_COUNT * FILE_SIZE;

  console.log(`[Race Test] Prepared ${FILE_COUNT} payloads of ${FILE_SIZE} bytes each (total ${expectedTotalBytes} bytes).`);
  console.log(`[Race Test] Firing ${FILE_COUNT} concurrent PUT requests with HTTP/1.1 keep-alive...`);

  const raceStart = Date.now();
  const putPromises = [];

  for (let i = 1; i <= FILE_COUNT; i++) {
    const clientFileId = `race_file_${String(i).padStart(3, '0')}`;
    const fileName = `race_${String(i).padStart(3, '0')}.pdf`;

    const p = (async () => {
      const start = Date.now();
      const res = await request(
        {
          path: `/uploads/sessions/${sessionId}/files/${clientFileId}`,
          method: 'PUT',
          headers: {
            'Content-Type': 'application/pdf',
            'Content-Length': String(FILE_SIZE),
            'X-File-Name': fileName,
            'X-Attempt': '1',
            'X-XSRF-TOKEN': decodeURIComponent(cookies.get('XSRF-TOKEN') || xsrfToken),
            Cookie: formatCookieHeader(cookies),
          },
        },
        pdfBuffer
      );
      const latencyMs = Date.now() - start;
      return {
        index: i,
        clientFileId,
        statusCode: res.statusCode,
        latencyMs,
        body: res.body,
      };
    })();

    putPromises.push(p);
  }

  const results = await Promise.all(putPromises);
  const totalDurationMs = Date.now() - raceStart;

  // Step 4: Analyze responses & latencies
  const statusCounts = {};
  const latencies = [];
  let count500 = 0;

  for (const r of results) {
    statusCounts[r.statusCode] = (statusCounts[r.statusCode] || 0) + 1;
    latencies.push(r.latencyMs);
    if (r.statusCode >= 500) {
      count500++;
    }
  }

  latencies.sort((a, b) => a - b);
  const minLatency = latencies[0];
  const p50 = latencies[Math.floor(latencies.length * 0.5)];
  const p95 = latencies[Math.floor(latencies.length * 0.95)];
  const maxLatency = latencies[latencies.length - 1];

  console.log(`\n--- Concurrency Profile & Results ---`);
  console.log(`Total Requests: ${FILE_COUNT}`);
  console.log(`Wall Clock Time: ${(totalDurationMs / 1000).toFixed(2)}s`);
  console.log(`Status Codes:`, statusCounts);
  console.log(`500 Errors: ${count500}`);
  console.log(`Latencies: min=${minLatency}ms, p50=${p50}ms, p95=${p95}ms, max=${maxLatency}ms`);

  // Step 5: Check database and storage facts
  const stateRes = await request({
    path: `/dev/upload-harness/state/${sessionId}`,
    method: 'GET',
    headers: { Accept: 'application/json' },
  });

  const stateData = JSON.parse(stateRes.body);
  const storedFiles = (stateData.files || []).filter((f) => f.status === 'stored');
  const all60Stored = storedFiles.length === FILE_COUNT;

  // Check database current_bytes directly via docker exec
  let dbSession = null;
  try {
    const tinkerOut = execSync(
      `docker compose -p ka7loot-e2e -f docker-compose.e2e.yml exec -T app php artisan tinker --execute="echo json_encode(App\\Models\\UploadSession::find('${sessionId}'));"`,
      { encoding: 'utf8' }
    );
    dbSession = JSON.parse(tinkerOut.trim());
  } catch (e) {
    console.warn('Could not query database directly via docker exec:', e.message);
  }

  const currentBytes = dbSession?.current_bytes ?? null;
  const currentBytesMatches = currentBytes === expectedTotalBytes;
  const orphanCount = (stateData.disk?.orphans || []).length;
  const partCount = (stateData.disk?.part_files || []).length;
  const binCount = (stateData.disk?.bin_files || []).length;

  console.log(`\n--- Verification Summary ---`);
  console.log(`1. All 60 files stored: ${all60Stored ? 'YES' : 'NO'} (${storedFiles.length}/${FILE_COUNT})`);
  console.log(`2. current_bytes matches exactly (${expectedTotalBytes} bytes): ${currentBytesMatches ? 'YES' : 'NO'} (actual=${currentBytes})`);
  console.log(`3. Orphan files count: ${orphanCount} (bin_files=${binCount}, part_files=${partCount})`);
  console.log(`4. 500 Internal Server Errors returned: ${count500 === 0 ? 'NONE (0)' : count500}`);

  agent.destroy();

  const success = all60Stored && currentBytesMatches && orphanCount === 0 && count500 === 0;
  if (!success) {
    console.error('Race test checks failed.');
    process.exit(1);
  } else {
    console.log('Race test PASSED flawlessly.');
  }
}

main().catch((err) => {
  console.error('[Race Test Error]', err);
  agent.destroy();
  process.exit(1);
});
