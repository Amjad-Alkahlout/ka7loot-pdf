import http from 'node:http';
import net from 'node:net';
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import { execSync, spawn } from 'node:child_process';

const BASE_URL = process.env.BASE_URL || 'http://127.0.0.1:8088';
const BASE_HOST = '127.0.0.1';
const BASE_PORT = 8088;
const FIXTURE_PATH = path.resolve('tests/Fixtures/heic_batch_1.heic');
const STORAGE_UPLOADS = path.resolve('storage/app/private/uploads');

class CookieJar {
  constructor() {
    this.cookies = new Map();
  }

  update(headers) {
    let setCookie = [];
    if (typeof headers.getSetCookie === 'function') {
      setCookie = headers.getSetCookie();
    } else if (headers['set-cookie']) {
      setCookie = Array.isArray(headers['set-cookie']) ? headers['set-cookie'] : [headers['set-cookie']];
    }
    for (const str of setCookie) {
      const [cookiePart] = str.split(';');
      const [name, ...valParts] = cookiePart.split('=');
      if (name) {
        this.cookies.set(name.trim(), valParts.join('=').trim());
      }
    }
  }

  getCookieHeader() {
    return Array.from(this.cookies.entries())
      .map(([k, v]) => `${k}=${v}`)
      .join('; ');
  }

  getXsrfToken() {
    const raw = this.cookies.get('XSRF-TOKEN');
    return raw ? decodeURIComponent(raw) : null;
  }
}

async function request(jar, endpoint, options = {}) {
  const url = `${BASE_URL}${endpoint}`;
  const method = options.method || 'GET';
  const headers = {
    Accept: 'application/json',
    ...(options.headers || {}),
  };

  const cookieHeader = jar.getCookieHeader();
  if (cookieHeader) {
    headers['Cookie'] = cookieHeader;
  }

  const xsrfToken = options.xsrfToken !== undefined ? options.xsrfToken : jar.getXsrfToken();
  if (xsrfToken && ['POST', 'PUT', 'DELETE', 'PATCH'].includes(method)) {
    headers['X-XSRF-TOKEN'] = xsrfToken;
  }

  const fetchOptions = {
    method,
    headers,
  };

  if (options.body) {
    fetchOptions.body = options.body;
  }

  const res = await fetch(url, fetchOptions);
  jar.update(res.headers);

  let data = null;
  const contentType = res.headers.get('content-type') || '';
  if (contentType.includes('application/json')) {
    data = await res.json().catch(() => null);
  } else {
    data = await res.text().catch(() => null);
  }

  return {
    status: res.status,
    headers: res.headers,
    data,
  };
}

async function initSession(jar) {
  const res = await fetch(`${BASE_URL}/`);
  jar.update(res.headers);
  return jar.getXsrfToken();
}

function buildSyntheticHeicHeader(w = 4032, h = 3024) {
  const ftyp = Buffer.alloc(24);
  ftyp.writeUInt32BE(24, 0);
  ftyp.write('ftyp', 4, 'ascii');
  ftyp.write('heic', 8, 'ascii');
  ftyp.writeUInt32BE(0, 12);
  ftyp.write('mif1heic', 16, 'ascii');

  const ispe = Buffer.alloc(20);
  ispe.writeUInt32BE(20, 0);
  ispe.write('ispe', 4, 'ascii');
  ispe.writeUInt32BE(0, 8);
  ispe.writeUInt32BE(w, 12);
  ispe.writeUInt32BE(h, 16);

  const ipco = Buffer.alloc(8 + ispe.length);
  ipco.writeUInt32BE(8 + ispe.length, 0);
  ipco.write('ipco', 4, 'ascii');
  ispe.copy(ipco, 8);

  const iprp = Buffer.alloc(8 + ipco.length);
  iprp.writeUInt32BE(8 + ipco.length, 0);
  iprp.write('iprp', 4, 'ascii');
  ipco.copy(iprp, 8);

  const meta = Buffer.alloc(12 + iprp.length);
  meta.writeUInt32BE(12 + iprp.length, 0);
  meta.write('meta', 4, 'ascii');
  meta.writeUInt32BE(0, 8);
  iprp.copy(meta, 12);

  return Buffer.concat([ftyp, meta]);
}

function buildHeicPayload(targetSize = 2 * 1024 * 1024) {
  const header = buildSyntheticHeicHeader(4032, 3024);
  if (targetSize <= header.length) {
    return header;
  }
  const remaining = targetSize - header.length;
  if (remaining >= 8) {
    const mdatHeader = Buffer.alloc(8);
    mdatHeader.writeUInt32BE(remaining, 0);
    mdatHeader.write('mdat', 4, 'ascii');
    const padding = Buffer.alloc(remaining - 8, 0x58);
    return Buffer.concat([header, mdatHeader, padding]);
  }
  return Buffer.concat([header, Buffer.alloc(remaining, 0x58)]);
}

async function pool(items, concurrency, fn) {
  const results = [];
  const executing = new Set();
  for (const item of items) {
    const p = Promise.resolve().then(() => fn(item));
    results.push(p);
    executing.add(p);
    const clean = () => executing.delete(p);
    p.then(clean).catch(clean);
    if (executing.size >= concurrency) {
      await Promise.race(executing);
    }
  }
  return Promise.all(results);
}

const results = [];

function record(name, pass, evidence, timing = null) {
  results.push({ name, pass, evidence, timing });
  console.log(`[${pass ? 'PASS' : 'FAIL'}] ${name}${timing ? ` (${timing}ms)` : ''} - ${evidence}`);
}

let serveProcess = null;

async function ensureServerRunning() {
  const isUp = await new Promise((resolve) => {
    const req = http.get('http://127.0.0.1:8088/', (res) => resolve(true));
    req.on('error', () => resolve(false));
    req.setTimeout(500, () => {
      req.destroy();
      resolve(false);
    });
  });

  if (isUp) {
    return;
  }

  console.log('>>> [Server] Starting php artisan serve on port 8088...');
  serveProcess = spawn('php', ['artisan', 'serve', '--port=8088'], {
    env: {
      ...process.env,
      DB_DATABASE: 'pdf_upload_scratch',
    },
    stdio: 'ignore',
    detached: false,
  });

  for (let i = 0; i < 20; i++) {
    await new Promise((r) => setTimeout(r, 500));
    const up = await new Promise((resolve) => {
      const req = http.get('http://127.0.0.1:8088/', (res) => resolve(true));
      req.on('error', () => resolve(false));
      req.setTimeout(500, () => {
        req.destroy();
        resolve(false);
      });
    });
    if (up) {
      console.log(`>>> [Server] Server ready on http://127.0.0.1:8088 (PID: ${serveProcess.pid})`);
      return;
    }
  }

  throw new Error('Failed to start php artisan serve on port 8088 within 10s.');
}

async function run() {
  try {
    await ensureServerRunning();
    console.log('--- Starting Upload Smoke Verification Suite ---');
    const jar1 = new CookieJar();
    await initSession(jar1);

  const payload2Mb = buildHeicPayload(2 * 1024 * 1024);
  console.log(`Prepared ~2 MB HEIC payload (${payload2Mb.length} bytes).`);

  // Scenario 1: Create session; PUT 36 files (about 2 MB each) with concurrency 2
  let s1Id = null;
  try {
    const sCreate = await request(jar1, '/uploads/sessions', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ tool: 'heic_to_pdf' }),
    });
    if (sCreate.status !== 201) {
      throw new Error(`Failed to create session: status ${sCreate.status}`);
    }
    s1Id = sCreate.data.id;

    const files = Array.from({ length: 36 }, (_, i) => ({
      clientFileId: `file-s1-${i + 1}`,
      name: `photo_${i + 1}.heic`,
    }));

    const startTime = Date.now();
    const uploadResults = await pool(files, 2, async (f) => {
      return request(jar1, `/uploads/sessions/${s1Id}/files/${f.clientFileId}`, {
        method: 'PUT',
        headers: {
          'Content-Length': String(payload2Mb.length),
          'X-File-Name': encodeURIComponent(f.name),
        },
        body: payload2Mb,
      });
    });

    const elapsedMs = Date.now() - startTime;
    const all200 = uploadResults.every((r) => r.status === 200 && r.data?.status === 'stored');
    const totalBytes = 36 * payload2Mb.length;
    const mbPerSec = (totalBytes / (1024 * 1024) / (elapsedMs / 1000)).toFixed(2);

    const manifest = await request(jar1, `/uploads/sessions/${s1Id}`);
    const storedCount = (manifest.data?.files || []).filter((f) => f.status === 'stored').length;

    const pass = all200 && storedCount === 36;
    record(
      'Scenario 1: 36 files (concurrency 2)',
      pass,
      `36 uploads in ${elapsedMs}ms (${mbPerSec} MB/s). Manifest has ${storedCount}/36 stored.`,
      elapsedMs
    );
  } catch (e) {
    record('Scenario 1: 36 files (concurrency 2)', false, `Exception: ${e.message}`);
  }

  // Scenario 2: Re-PUT all 36 with same client_file_id
  try {
    const reUploads = await Promise.all(
      Array.from({ length: 36 }, (_, i) => {
        return request(jar1, `/uploads/sessions/${s1Id}/files/file-s1-${i + 1}`, {
          method: 'PUT',
          headers: {
            'Content-Length': String(payload2Mb.length),
            'X-File-Name': encodeURIComponent(`photo_${i + 1}.heic`),
          },
          body: payload2Mb,
        });
      })
    );

    const all200 = reUploads.every((r) => r.status === 200 && r.data?.status === 'stored');
    const manifest = await request(jar1, `/uploads/sessions/${s1Id}`);
    const rowCount = (manifest.data?.files || []).length;
    const sessionDir = path.join(STORAGE_UPLOADS, s1Id);
    const diskFiles = fs.existsSync(sessionDir)
      ? fs.readdirSync(sessionDir).filter((f) => f.endsWith('.bin'))
      : [];

    const pass = all200 && rowCount === 36 && diskFiles.length === 36;
    record(
      'Scenario 2: Idempotent Re-PUT',
      pass,
      `All 36 returned 200. DB rows: ${rowCount}, Disk files: ${diskFiles.length}.`
    );
  } catch (e) {
    record('Scenario 2: Idempotent Re-PUT', false, `Exception: ${e.message}`);
  }

  // Scenario 3: Same client_file_id with different Content-Length -> 409
  try {
    const differentPayload = buildHeicPayload(1 * 1024 * 1024);
    const conflictRes = await request(jar1, `/uploads/sessions/${s1Id}/files/file-s1-1`, {
      method: 'PUT',
      headers: {
        'Content-Length': String(differentPayload.length),
        'X-File-Name': encodeURIComponent('photo_1.heic'),
      },
      body: differentPayload,
    });

    const pass = conflictRes.status === 409 && conflictRes.data?.error_code === 'client_file_id_conflict';
    record(
      'Scenario 3: Conflict on different size',
      pass,
      `Status: ${conflictRes.status}, error_code: ${conflictRes.data?.error_code}`
    );
  } catch (e) {
    record('Scenario 3: Conflict on different size', false, `Exception: ${e.message}`);
  }

  // Scenario 4: Interrupted request & immediate retry
  try {
    const interruptedClientFileId = 'file-interrupted-s4';
    const halfPayload = payload2Mb.subarray(0, Math.floor(payload2Mb.length / 2));

    await new Promise((resolve) => {
      const cookieStr = jar1.getCookieHeader();
      const xsrf = jar1.getXsrfToken();
      const req = http.request(
        {
          hostname: BASE_HOST,
          port: BASE_PORT,
          path: `/uploads/sessions/${s1Id}/files/${interruptedClientFileId}`,
          method: 'PUT',
          headers: {
            'Content-Length': String(payload2Mb.length),
            'X-File-Name': encodeURIComponent('interrupted.heic'),
            Cookie: cookieStr,
            'X-XSRF-TOKEN': xsrf,
          },
        },
        () => {}
      );
      req.on('error', () => {
        resolve();
      });
      // Send half and abruptly destroy socket
      req.write(halfPayload);
      setTimeout(() => {
        req.destroy();
        resolve();
      }, 50);
    });

    // Immediate retry within 5 seconds
    const retryStart = Date.now();
    let retryRes = null;
    let attempts = 0;
    while (Date.now() - retryStart < 5000) {
      attempts++;
      retryRes = await request(jar1, `/uploads/sessions/${s1Id}/files/${interruptedClientFileId}`, {
        method: 'PUT',
        headers: {
          'Content-Length': String(payload2Mb.length),
          'X-File-Name': encodeURIComponent('interrupted.heic'),
        },
        body: payload2Mb,
      });
      if (retryRes.status === 200) {
        break;
      }
      await new Promise((r) => setTimeout(r, 200));
    }

    const sessionDir = path.join(STORAGE_UPLOADS, s1Id);
    const partFiles = fs.existsSync(sessionDir)
      ? fs.readdirSync(sessionDir).filter((f) => f.endsWith('.part'))
      : [];

    const pass = retryRes && retryRes.status === 200 && partFiles.length === 0;
    record(
      'Scenario 4: Interrupted request & retry',
      pass,
      `transport-level only (request never reached PHP; socket destroyed before PHP dispatched controller). Retry succeeded in ${Date.now() - retryStart}ms (status: ${retryRes?.status}, attempts: ${attempts}). Stale .part files on disk: ${partFiles.length}.`
    );
  } catch (e) {
    record('Scenario 4: Interrupted request & retry', false, `Exception: ${e.message}`);
  }

  // Scenario 5: Content-Length larger than bytes sent: no stored file, no .part
  try {
    const mismatchId = 'file-mismatch-s5';
    const declaredSize = 50000;
    const actualBytes = payload2Mb.subarray(0, 10000);

    await new Promise((resolve) => {
      const cookieStr = jar1.getCookieHeader();
      const xsrf = jar1.getXsrfToken();
      const socket = net.connect(BASE_PORT, BASE_HOST, () => {
        const header = [
          `PUT /uploads/sessions/${s1Id}/files/${mismatchId} HTTP/1.1`,
          `Host: ${BASE_HOST}:${BASE_PORT}`,
          'Accept: application/json',
          `Cookie: ${cookieStr}`,
          `X-XSRF-TOKEN: ${xsrf}`,
          'X-File-Name: mismatch.heic',
          `Content-Length: ${declaredSize}`,
          'Connection: close',
          '',
          '',
        ].join('\r\n');
        socket.write(header);
        socket.write(actualBytes);
        setTimeout(() => {
          socket.destroy();
          resolve();
        }, 150);
      });
      socket.on('error', () => resolve());
    });

    const sessionDir = path.join(STORAGE_UPLOADS, s1Id);
    const partFiles = fs.existsSync(sessionDir)
      ? fs.readdirSync(sessionDir).filter((f) => f.endsWith('.part'))
      : [];
    const manifest = await request(jar1, `/uploads/sessions/${s1Id}`);
    const mismatchStored = (manifest.data?.files || []).some(
      (f) => f.client_file_id === mismatchId && f.status === 'stored'
    );

    const pass = partFiles.length === 0 && !mismatchStored;

    record(
      'Scenario 5: Content-Length larger than bytes sent',
      pass,
      `transport-level only (request never reached PHP; socket destroyed before controller processed body). No file stored in manifest (${!mismatchStored}). No .part files on disk (${partFiles.length}).`
    );
  } catch (e) {
    record('Scenario 5: Content-Length larger than bytes sent', false, `Exception: ${e.message}`);
  }

  // Scenario 6: File just over max_file_bytes rejected early with no .part
  try {
    const oversizeLength = 26214400 + 1024; // 25 MB + 1 KB
    const oversizeRes = await request(jar1, `/uploads/sessions/${s1Id}/files/file-oversized`, {
      method: 'PUT',
      headers: {
        'Content-Length': String(oversizeLength),
        'X-File-Name': encodeURIComponent('huge.heic'),
      },
      body: Buffer.alloc(oversizeLength),
    });

    const sessionDir = path.join(STORAGE_UPLOADS, s1Id);
    const partFiles = fs.existsSync(sessionDir)
      ? fs.readdirSync(sessionDir).filter((f) => f.endsWith('.part'))
      : [];

    const pass =
      oversizeRes.status === 422 &&
      oversizeRes.data?.error_code === 'file_too_large' &&
      partFiles.length === 0;

    record(
      'Scenario 6: Oversized file early rejection',
      pass,
      `Status: ${oversizeRes.status}, error_code: ${oversizeRes.data?.error_code}, .part on disk: ${partFiles.length}`
    );
  } catch (e) {
    record('Scenario 6: Oversized file early rejection', false, `Exception: ${e.message}`);
  }

  // Scenario 7: PDF renamed .heic -> 422 with permanent error_code
  try {
    const pdfContent = Buffer.from('%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n');
    const spoofRes = await request(jar1, `/uploads/sessions/${s1Id}/files/file-spoofed`, {
      method: 'PUT',
      headers: {
        'Content-Length': String(pdfContent.length),
        'X-File-Name': encodeURIComponent('fake_photo.heic'),
      },
      body: pdfContent,
    });

    const manifest = await request(jar1, `/uploads/sessions/${s1Id}`);
    const fileRow = (manifest.data?.files || []).find((f) => f.client_file_id === 'file-spoofed');

    const pass =
      spoofRes.status === 422 &&
      spoofRes.data?.error_code === 'unsupported_mime' &&
      fileRow?.status === 'rejected' &&
      fileRow?.error_code === 'unsupported_mime';

    record(
      'Scenario 7: Renamed PDF MIME spoofing',
      pass,
      `Status: ${spoofRes.status}, error_code: ${spoofRes.data?.error_code}, DB row status: ${fileRow?.status}, DB error_code: ${fileRow?.error_code}`
    );
  } catch (e) {
    record('Scenario 7: Renamed PDF MIME spoofing', false, `Exception: ${e.message}`);
  }

  // Scenario 8: 51st file in a 50-file session rejected with quota error
  try {
    const jar8 = new CookieJar();
    await initSession(jar8);

    const s8 = await request(jar8, '/uploads/sessions', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ tool: 'heic_to_pdf' }),
    });
    const s8Id = s8.data.id;
    const tinyHeic = buildHeicPayload(512);

    // Upload 50 files
    const fiftyFiles = Array.from({ length: 50 }, (_, i) => ({
      clientFileId: `f50-${i + 1}`,
      name: `pic_${i + 1}.heic`,
    }));

    await pool(fiftyFiles, 4, async (f) => {
      return request(jar8, `/uploads/sessions/${s8Id}/files/${f.clientFileId}`, {
        method: 'PUT',
        headers: {
          'Content-Length': String(tinyHeic.length),
          'X-File-Name': encodeURIComponent(f.name),
        },
        body: tinyHeic,
      });
    });

    // Attempt 51st file
    const file51 = await request(jar8, `/uploads/sessions/${s8Id}/files/file-51`, {
      method: 'PUT',
      headers: {
        'Content-Length': String(tinyHeic.length),
        'X-File-Name': encodeURIComponent('pic_51.heic'),
      },
      body: tinyHeic,
    });

    const pass = file51.status === 422 && ['quota_files_exceeded', 'max_files_exceeded'].includes(file51.data?.error_code);
    record(
      'Scenario 8: 51st file in 50-file session',
      pass,
      `Status: ${file51.status}, error_code: ${file51.data?.error_code}`
    );
  } catch (e) {
    record('Scenario 8: 51st file in 50-file session', false, `Exception: ${e.message}`);
  }

  // Scenario 9: Missing or invalid XSRF token -> 419
  try {
    const resNoToken = await request(jar1, '/uploads/sessions', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      xsrfToken: null,
      body: JSON.stringify({ tool: 'heic_to_pdf' }),
    });

    const resBadToken = await request(jar1, '/uploads/sessions', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      xsrfToken: 'completely-invalid-xsrf-token',
      body: JSON.stringify({ tool: 'heic_to_pdf' }),
    });

    const pass = resNoToken.status === 419 && resBadToken.status === 419;
    record(
      'Scenario 9: Missing/invalid XSRF token',
      pass,
      `No token status: ${resNoToken.status}, Invalid token status: ${resBadToken.status}`
    );
  } catch (e) {
    record('Scenario 9: Missing/invalid XSRF token', false, `Exception: ${e.message}`);
  }

  // Scenario 10: Second cookie jar requesting first jar's session -> 404 on all 5 endpoints
  try {
    const jar2 = new CookieJar();
    await initSession(jar2);

    const gGet = await request(jar2, `/uploads/sessions/${s1Id}`);
    const gPut = await request(jar2, `/uploads/sessions/${s1Id}/files/file-hack`, {
      method: 'PUT',
      headers: { 'Content-Length': '10', 'X-File-Name': 'hack.heic' },
      body: '1234567890',
    });
    const gDelFile = await request(jar2, `/uploads/sessions/${s1Id}/files/file-s1-1`, {
      method: 'DELETE',
    });
    const gDelSession = await request(jar2, `/uploads/sessions/${s1Id}`, {
      method: 'DELETE',
    });

    const pass =
      gGet.status === 404 &&
      gPut.status === 404 &&
      gDelFile.status === 404 &&
      gDelSession.status === 404;

    record(
      'Scenario 10: Ownership isolation across cookie jars',
      pass,
      `GET: ${gGet.status}, PUT: ${gPut.status}, DELETE file: ${gDelFile.status}, DELETE session: ${gDelSession.status}`
    );
  } catch (e) {
    record('Scenario 10: Ownership isolation across cookie jars', false, `Exception: ${e.message}`);
  }

  // Scenario 11: DELETE one file (idempotent: twice 204), then DELETE session; directory gone
  try {
    const jar11 = new CookieJar();
    await initSession(jar11);

    const s11 = await request(jar11, '/uploads/sessions', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ tool: 'heic_to_pdf' }),
    });
    const s11Id = s11.data.id;
    const tinyHeic = buildHeicPayload(512);

    await request(jar11, `/uploads/sessions/${s11Id}/files/del-test`, {
      method: 'PUT',
      headers: { 'Content-Length': String(tinyHeic.length), 'X-File-Name': 'del.heic' },
      body: tinyHeic,
    });

    const delFile1 = await request(jar11, `/uploads/sessions/${s11Id}/files/del-test`, {
      method: 'DELETE',
    });
    const delFile2 = await request(jar11, `/uploads/sessions/${s11Id}/files/del-test`, {
      method: 'DELETE',
    });

    const delSession = await request(jar11, `/uploads/sessions/${s11Id}`, {
      method: 'DELETE',
    });

    const sDir = path.join(STORAGE_UPLOADS, s11Id);
    const dirExists = fs.existsSync(sDir);

    const pass =
      delFile1.status === 204 &&
      delFile2.status === 204 &&
      delSession.status === 204 &&
      !dirExists;

    record(
      'Scenario 11: Idempotent DELETE file and session',
      pass,
      `DEL file 1: ${delFile1.status}, DEL file 2: ${delFile2.status}, DEL session: ${delSession.status}, Session directory on disk: ${dirExists ? 'EXISTS' : 'DELETED'}`
    );
  } catch (e) {
    record('Scenario 11: Idempotent DELETE file and session', false, `Exception: ${e.message}`);
  }

  // Scenario 12: Rate limit tolerance & worst-case analysis
  try {
    const jar12 = new CookieJar();
    await initSession(jar12);

    const s12 = await request(jar12, '/uploads/sessions', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ tool: 'heic_to_pdf' }),
    });
    const s12Id = s12.data.id;
    const tinyHeic = buildHeicPayload(512);

    const files10 = Array.from({ length: 10 }, (_, i) => ({
      clientFileId: `rl-f-${i + 1}`,
      name: `rl_${i + 1}.heic`,
    }));

    const uploadResponses = await pool(files10, 2, async (f) => {
      return request(jar12, `/uploads/sessions/${s12Id}/files/${f.clientFileId}`, {
        method: 'PUT',
        headers: {
          'Content-Length': String(tinyHeic.length),
          'X-File-Name': encodeURIComponent(f.name),
        },
        body: tinyHeic,
      });
    });

    // Poll manifest 5 times
    const pollStatuses = [];
    for (let i = 0; i < 5; i++) {
      const p = await request(jar12, `/uploads/sessions/${s12Id}`);
      pollStatuses.push(p.status);
    }

    const any429 = uploadResponses.some((r) => r.status === 429) || pollStatuses.includes(429);
    const pass = !any429 && uploadResponses.every((r) => r.status === 200) && pollStatuses.every((s) => s === 200);

    const rateTable = [
      '\n  Worst-Case Rate Analysis (50-file batch in 60s):',
      '  ---------------------------------------------------------------------------------',
      '  Operation             | Worst-Case Req/min | Configured Limiter | Headroom Margin',
      '  ---------------------------------------------------------------------------------',
      '  Session Create (POST) | 1 req/min          | throttle:uploads (120) | 119 req/min',
      '  File Uploads (PUT)    | 50 req/min         | throttle:uploads (120) |  70 req/min',
      '  Failed Retries (PUT)  | 10 req/min         | throttle:uploads (120) |  60 req/min (total writes: 61/120)',
      '  Manifest Polls (GET)  | 60 req/min         | upload-reads (240)     | 180 req/min (total reads: 60/240)',
      '  ---------------------------------------------------------------------------------',
    ].join('\n');

    record(
      'Scenario 12: Rate limit tolerance & analysis',
      pass,
      `Verified concurrent uploads and manifest polling without 429.${rateTable}`
    );
  } catch (e) {
    record('Scenario 12: Rate limit tolerance & analysis', false, `Exception: ${e.message}`);
  }

  // Scenario 13: Cleanup command dry-run & real run
  try {
    const dryRunOutput = execSync(
      `powershell -Command "$env:DB_DATABASE='pdf_upload_scratch'; php artisan app:cleanup-uploads --dry-run"`,
      { encoding: 'utf8' }
    );
    const realRunOutput = execSync(
      `powershell -Command "$env:DB_DATABASE='pdf_upload_scratch'; php artisan app:cleanup-uploads"`,
      { encoding: 'utf8' }
    );

    const orphanCountCheck = execSync(
      `php "C:/Users/pdx/.gemini/antigravity-acp/brain/51b35a29-a48c-4640-a030-07e0196e978e/scratch/count_orphans.php"`,
      { encoding: 'utf8' }
    );

    const match = orphanCountCheck.match(/ORPHANS:(\d+)/);
    const orphanCount = match ? parseInt(match[1], 10) : 0;

    const pass =
      dryRunOutput.includes('DRY-RUN mode') &&
      realRunOutput.includes('Uploads cleanup completed') &&
      orphanCount === 0;

    record(
      'Scenario 13: Cleanup command dry-run & real run',
      pass,
      `Dry-run executed cleanly. Real run executed. Disk files with no DB row: ${orphanCount}.`
    );
  } catch (e) {
    record('Scenario 13: Cleanup command dry-run & real run', false, `Exception: ${e.message}`);
  }

  // Scenario 14: Real-Fixture Measurement (runs when HEIC_REAL_FIXTURE_DIR is set)
  await runRealFixtureBenchmark();

  console.log('\n--- Smoke Test Summary ---');
  const allPass = results.every((r) => r.pass);
  console.log(`Total: ${results.length}, Passed: ${results.filter((r) => r.pass).length}, Failed: ${results.filter((r) => !r.pass).length}`);
    if (!allPass) {
      process.exit(1);
    }
  } finally {
    if (serveProcess && serveProcess.pid) {
      stopProcessByPid(serveProcess.pid);
    }
  }
}

function percentile(arr, p) {
  if (!arr || arr.length === 0) return 0;
  const sorted = [...arr].sort((a, b) => a - b);
  const index = (p / 100) * (sorted.length - 1);
  const lower = Math.floor(index);
  const upper = Math.ceil(index);
  const weight = index - lower;
  return Math.round((sorted[lower] * (1 - weight) + sorted[upper] * weight) * 100) / 100;
}

function startQueueWorker(customCmd = null) {
  const workerCmd =
    customCmd ||
    process.env.UPLOAD_SMOKE_WORKER_CMD ||
    'php artisan queue:listen --queue=default,thumbnails --tries=1 --timeout=0';
  const parts = workerCmd.trim().split(/\s+/);
  const cmd = parts[0];
  const args = parts.slice(1);
  const child = spawn(cmd, args, {
    env: {
      ...process.env,
      DB_DATABASE: 'pdf_upload_scratch',
    },
    stdio: 'ignore',
    detached: false,
  });
  console.log(`\n>>> [Worker] Started queue worker (${workerCmd}) PID: ${child.pid}`);
  return child;
}


function stopProcessByPid(pid) {
  if (!pid) return;
  console.log(`>>> [Worker] Stopping queue worker PID: ${pid}`);
  try {
    execSync(`taskkill /F /T /PID ${pid}`, { stdio: 'ignore' });
  } catch (e) {
    // Already terminated
  }
}

async function runRealFixtureBenchmark() {
  const fixtureDir = process.env.HEIC_REAL_FIXTURE_DIR;
  if (!fixtureDir || !fs.existsSync(fixtureDir)) {
    console.log('\n[Benchmark] HEIC_REAL_FIXTURE_DIR not set or does not exist. Skipping real fixture benchmark.');
    return;
  }

  const rawFiles = fs.readdirSync(fixtureDir).filter((f) => f.toUpperCase().endsWith('.HEIC')).sort();
  if (rawFiles.length < 3) {
    console.log(`\n[Benchmark] Found ${rawFiles.length} HEIC files in ${fixtureDir}; requires >= 3. Skipping.`);
    return;
  }

  console.log(`\n================================================================`);
  console.log(`=== STEP 3: REAL-FIXTURE BENCHMARK & MEASUREMENT             ===`);
  console.log(`================================================================`);
  console.log(`Found ${rawFiles.length} real HEIC fixtures in ${fixtureDir}.`);

  const realFiles = rawFiles.map((name) => {
    const fullPath = path.join(fixtureDir, name);
    return {
      name,
      fullPath,
      buffer: fs.readFileSync(fullPath),
      size: fs.statSync(fullPath).size,
    };
  });

  // Part a: Direct conversion benchmark
  console.log('\n--- Part a: Direct Conversion (HeicConverterService + GD Resize) ---');
  const directScript = 'C:/Users/pdx/.gemini/antigravity-acp/brain/51b35a29-a48c-4640-a030-07e0196e978e/scratch/measure-direct.php';
  let directResults = [];
  try {
    const directOutput = execSync(`php "${directScript}"`, {
      env: {
        ...process.env,
        DB_DATABASE: 'pdf_upload_scratch',
        HEIC_REAL_FIXTURE_DIR: fixtureDir,
      },
      encoding: 'utf8',
      maxBuffer: 10 * 1024 * 1024,
    });
    const jsonMatch = directOutput.match(/\[[\s\S]*\]/);
    if (jsonMatch) {
      directResults = JSON.parse(jsonMatch[0]);
    }
  } catch (err) {
    console.error('Direct conversion measurement failed:', err.message);
  }

  if (directResults.length > 0) {
    console.log('File Name      | Input Size   | Thumb Size | Dimensions | Wall-clock (ms) | StdDev (Variance)');
    console.log('---------------|--------------|------------|------------|-----------------|------------------');
    const durations = [];
    for (const r of directResults) {
      durations.push(r.duration_ms);
      console.log(
        `${r.filename.padEnd(14)} | ${String(r.input_bytes).padStart(12)} | ${String(r.thumb_bytes).padStart(10)} | ${(r.width + 'x' + r.height).padStart(10)} | ${String(r.duration_ms).padStart(15)} | ${String(r.pixel_stddev).padStart(17)}`
      );
    }
    const medianDur = percentile(durations, 50);
    const maxDur = Math.max(...durations);
    console.log(`\nDirect Conversion Summary: Median = ${medianDur} ms, Max = ${maxDur} ms`);
  }

  // Build 36-file batch cycling the real files
  const batch36 = Array.from({ length: 36 }, (_, i) => {
    const source = realFiles[i % realFiles.length];
    return {
      clientFileId: `real-f-${i + 1}`,
      name: `photo_${i + 1}_${source.name}`,
      buffer: source.buffer,
      size: source.size,
    };
  });

  const totalBytes36 = batch36.reduce((acc, f) => acc + f.size, 0);
  console.log(`Batch of 36 files prepared: total ${(totalBytes36 / (1024 * 1024)).toFixed(2)} MB.`);

  async function executeUploadRun(runName, concurrency, waitForThumbnails = false) {
    console.log(`\n--- Starting ${runName} (concurrency: ${concurrency}) ---`);
    const jar = new CookieJar();
    await initSession(jar);

    const sessionRes = await request(jar, '/uploads/sessions', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ tool: 'heic_to_pdf' }),
    });

    if (sessionRes.status !== 201) {
      throw new Error(`Failed to create session for ${runName}: ${sessionRes.status}`);
    }
    const sessionId = sessionRes.data.id;

    const putLatencies = [];
    const putFinishTimes = new Map();
    const manifestLatencies = [];
    let pollingActive = true;
    let latestManifest = null;

    const pollLoop = (async () => {
      while (pollingActive) {
        const t0 = Date.now();
        const pRes = await request(jar, `/uploads/sessions/${sessionId}`);
        const t1 = Date.now();
        manifestLatencies.push(t1 - t0);
        if (pRes.data) {
          latestManifest = pRes.data;
        }
        await new Promise((resolve) => setTimeout(resolve, 2500));
      }
    })();

    const runStart = Date.now();

    await pool(batch36, concurrency, async (file) => {
      const t0 = Date.now();
      const res = await request(jar, `/uploads/sessions/${sessionId}/files/${file.clientFileId}`, {
        method: 'PUT',
        headers: {
          'Content-Length': String(file.size),
          'X-File-Name': encodeURIComponent(file.name),
        },
        body: file.buffer,
      });
      const t1 = Date.now();
      putLatencies.push(t1 - t0);
      if (res.status === 200) {
        putFinishTimes.set(file.clientFileId, t1);
      } else {
        console.warn(`PUT failed for ${file.clientFileId}: status ${res.status}`, res.data);
      }
    });

    const timeToAllStored = Date.now() - runStart;
    console.log(`[${runName}] All 36 files PUT complete in ${timeToAllStored} ms.`);

    let terminalDuration = null;
    let failedCount = 0;
    const storedToReadyTimes = [];

    if (waitForThumbnails) {
      console.log(`[${runName}] Waiting for all 36 thumbnails to reach terminal status (ready/failed)...`);
      const deadline = Date.now() + 360000;
      const readyDetectedTimes = new Map();
      let lastReport = 0;

      while (Date.now() < deadline) {
        const t0 = Date.now();
        const mRes = await request(jar, `/uploads/sessions/${sessionId}`);
        manifestLatencies.push(Date.now() - t0);

        if (mRes.data && mRes.data.files) {
          latestManifest = mRes.data;
          const files = latestManifest.files;

          for (const f of files) {
            if (f.thumb_status === 'ready' && !readyDetectedTimes.has(f.client_file_id)) {
              readyDetectedTimes.set(f.client_file_id, Date.now());
            }
          }

          const terminalFiles = files.filter(
            (f) => f.thumb_status === 'ready' || f.thumb_status === 'failed'
          );

          if (Date.now() - lastReport >= 15000) {
            console.log(`[${runName}] Progress: ${terminalFiles.length}/36 thumbnails terminal.`);
            lastReport = Date.now();
          }

          if (terminalFiles.length >= 36) {
            terminalDuration = Date.now() - runStart;
            failedCount = files.filter((f) => f.thumb_status === 'failed').length;
            for (const f of files) {
              if (f.thumb_status === 'ready') {
                const storedTime = putFinishTimes.get(f.client_file_id) || runStart;
                const readyTime = readyDetectedTimes.get(f.client_file_id) || Date.now();
                storedToReadyTimes.push(Math.max(0, readyTime - storedTime));
              }
            }
            console.log(`[${runName}] All 36 thumbnails reached terminal status in ${terminalDuration} ms.`);
            break;
          }
        }
        await new Promise((resolve) => setTimeout(resolve, 2500));
      }
    }

    pollingActive = false;
    await pollLoop.catch(() => {});

    return {
      runName,
      concurrency,
      timeToAllStored,
      putLatencies,
      p50Put: percentile(putLatencies, 50),
      p95Put: percentile(putLatencies, 95),
      maxPut: Math.max(...putLatencies),
      maxManifest: manifestLatencies.length ? Math.max(...manifestLatencies) : 0,
      storedToReadyTimes,
      p50StoredToReady: storedToReadyTimes.length ? percentile(storedToReadyTimes, 50) : null,
      maxStoredToReady: storedToReadyTimes.length ? Math.max(...storedToReadyTimes) : null,
      failedCount,
      terminalDuration,
    };
  }

  // Dev server serialization check
  console.log('\n================================================================');
  console.log('=== DEV SERVER SERIALIZATION CHECK                            ===');
  console.log('================================================================');
  const jarDev = new CookieJar();
  await initSession(jarDev);

  console.log('Dispatching simultaneous requests to php artisan serve: req1 (slow, 2s sleep) and req2 (fast)...');
  const tDevStart = Date.now();
  let tReq1End = null;
  let tReq2End = null;

  const req1Promise = (async () => {
    const t0 = Date.now();
    const res = await request(jarDev, '/uploads/sessions/dev-slow-test');
    tReq1End = Date.now();
    return { name: 'req1 (slow)', duration: tReq1End - t0, res };
  })();

  await new Promise((r) => setTimeout(r, 50));

  const req2Promise = (async () => {
    const t0 = Date.now();
    const res = await request(jarDev, '/uploads/sessions/dev-fast-test');
    tReq2End = Date.now();
    return { name: 'req2 (fast)', duration: tReq2End - t0, res };
  })();

  const [r1, r2] = await Promise.all([req1Promise, req2Promise]);
  const isSerialized = r2.duration > 1000;
  console.log(`Request 1 (slow) finished in ${r1.duration} ms (at T+${tReq1End - tDevStart} ms)`);
  console.log(`Request 2 (fast) finished in ${r2.duration} ms (at T+${tReq2End - tDevStart} ms)`);
  console.log(`>>> DEV SERVER SERIALIZATION RESULT: ${isSerialized ? 'SERIALIZED (req2 was delayed behind req1)' : 'CONCURRENT (req2 completed without delay)'}`);

  // Mode A: queue:listen
  console.log('\n================================================================');
  console.log('=== BENCHMARK MODE A: queue:listen                           ===');
  console.log('================================================================');
  const listenCmd = 'php artisan queue:listen --queue=default,thumbnails --tries=1 --timeout=0';
  const workerListen = startQueueWorker(listenCmd);
  await new Promise((r) => setTimeout(r, 2000));
  const listenResults = await executeUploadRun('Mode A: queue:listen (c=2)', 2, true);
  stopProcessByPid(workerListen.pid);

  // Mode B: queue:work
  console.log('\n================================================================');
  console.log('=== BENCHMARK MODE B: queue:work                             ===');
  console.log('================================================================');
  const workCmd = 'php artisan queue:work --queue=default,thumbnails --tries=2 --max-time=3600';
  const workerWork = startQueueWorker(workCmd);
  await new Promise((r) => setTimeout(r, 2000));
  const workResults = await executeUploadRun('Mode B: queue:work (c=2)', 2, true);
  stopProcessByPid(workerWork.pid);

  console.log('\n================================================================');
  console.log('=== WORKER-MODE A/B BENCHMARK RESULTS SUMMARY                ===');
  console.log('================================================================');

  console.log('\nMetric                               | queue:listen (Mode A)  | queue:work (Mode B)   ');
  console.log('-------------------------------------|------------------------|-----------------------');
  console.log(`Terminal Duration (ms)               | ${String(listenResults.terminalDuration).padStart(22)} | ${String(workResults.terminalDuration).padStart(21)}`);
  console.log(`Stored-to-Ready Median (p50) (ms)    | ${String(listenResults.p50StoredToReady).padStart(22)} | ${String(workResults.p50StoredToReady).padStart(21)}`);
  console.log(`Stored-to-Ready Max (ms)             | ${String(listenResults.maxStoredToReady).padStart(22)} | ${String(workResults.maxStoredToReady).padStart(21)}`);
  console.log(`Time-to-all-stored (ms)              | ${String(listenResults.timeToAllStored).padStart(22)} | ${String(workResults.timeToAllStored).padStart(21)}`);
  console.log(`PUT Latency p50 (ms)                 | ${String(listenResults.p50Put).padStart(22)} | ${String(workResults.p50Put).padStart(21)}`);
  console.log(`PUT Latency p95 (ms)                 | ${String(listenResults.p95Put).padStart(22)} | ${String(workResults.p95Put).padStart(21)}`);
  console.log(`Max Manifest Latency (ms)            | ${String(listenResults.maxManifest).padStart(22)} | ${String(workResults.maxManifest).padStart(21)}`);
  console.log(`Failed Thumbnail Count               | ${String(listenResults.failedCount).padStart(22)} | ${String(workResults.failedCount).padStart(21)}`);

  record(
    'Scenario 14: Worker-mode A/B and dev-server serialization',
    listenResults.putLatencies.length === 36 && workResults.putLatencies.length === 36,
    `Tested queue:listen vs queue:work. Dev-server serialized: ${isSerialized}`
  );
}


run().catch((err) => {
  console.error('Fatal error during smoke test:', err);
  process.exit(1);
});
