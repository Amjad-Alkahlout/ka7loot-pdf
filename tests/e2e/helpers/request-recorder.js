import fs from 'node:fs';
import path from 'node:path';
import { expect } from '@playwright/test';

/**
 * Creates a per-test request recorder for all network activity under /uploads.
 */
export function createRequestRecorder(page) {
  const records = [];

  page.on('request', (req) => {
    const url = req.url();
    if (url.includes('/uploads/')) {
      const parsed = new URL(url);
      const parts = parsed.pathname.split('/');
      let clientFileId = null;
      const filesIdx = parts.indexOf('files');
      if (filesIdx !== -1 && parts.length > filesIdx + 1) {
        clientFileId = parts[filesIdx + 1];
      }

      records.push({
        type: 'request',
        method: req.method(),
        url,
        pathname: parsed.pathname,
        clientFileId,
        timestamp: Date.now(),
        headers: req.headers(),
      });
    }
  });

  page.on('response', (res) => {
    const url = res.url();
    if (url.includes('/uploads/')) {
      const parsed = new URL(url);
      const parts = parsed.pathname.split('/');
      let clientFileId = null;
      const filesIdx = parts.indexOf('files');
      if (filesIdx !== -1 && parts.length > filesIdx + 1) {
        clientFileId = parts[filesIdx + 1];
      }

      records.push({
        type: 'response',
        method: res.request().method(),
        url,
        pathname: parsed.pathname,
        clientFileId,
        status: res.status(),
        timestamp: Date.now(),
        headers: res.headers(),
      });
    }
  });

  return {
    records,
    putRequests(clientFileId = null) {
      return records.filter(
        (r) => r.type === 'request' && r.method === 'PUT' && (!clientFileId || r.clientFileId === clientFileId)
      );
    },
    putCount(clientFileId = null) {
      return this.putRequests(clientFileId).length;
    },
    reconcileRequests() {
      // Manifest GETs: GET /uploads/sessions/:sessionId without /thumbnail
      return records.filter(
        (r) => r.type === 'request' && r.method === 'GET' && !r.pathname.includes('/thumbnail') && r.pathname.includes('/sessions/')
      );
    },
    reconcileCount() {
      return this.reconcileRequests().length;
    },
    retryCount(clientFileId = null) {
      const counts = new Map();
      for (const r of this.putRequests(clientFileId)) {
        counts.set(r.clientFileId, (counts.get(r.clientFileId) || 0) + 1);
      }
      let retries = 0;
      for (const count of counts.values()) {
        if (count > 1) retries += (count - 1);
      }
      return retries;
    },
  };
}

/**
 * Asserts clean state on backend database and storage disk, and verifies no "stalled" messages.
 */
export async function assertClean(page, sessionId) {
  // 1. Check window.__uiMessages for any "stalled"
  const uiMessages = await page.evaluate(() => window.__uiMessages || []);
  const hasStalled = uiMessages.some((msg) => /stalled/i.test(String(msg)));
  expect(hasStalled, `UI messages contained "stalled": ${JSON.stringify(uiMessages.filter((m) => /stalled/i.test(m)))}`).toBe(false);

  if (!sessionId || sessionId === 'none') return;

  // 2. Fetch state from dev harness route
  const res = await page.request.get(`/dev/upload-harness/state/${sessionId}`);
  if (res.status() === 200) {
    const data = await res.json();

    // Assert 0 rows with status = 'uploading' in upload_files
    const uploadingFiles = data.files.filter((f) => f.status === 'uploading');
    expect(uploadingFiles.length, `Expected 0 uploading rows, got: ${JSON.stringify(uploadingFiles)}`).toBe(0);

    // Assert no duplicate client_file_id rows in database
    const clientFids = data.files.map((f) => f.client_file_id);
    const uniqueClientFids = new Set(clientFids);
    expect(clientFids.length).toBe(uniqueClientFids.size);

    // 3. Inspect storage directory on disk
    const isTerminated = data.session && (data.session.status === 'deleted' || data.session.status === 'expired');
    const uploadDir = path.resolve('storage/app/private/uploads', sessionId);
    if (fs.existsSync(uploadDir)) {
      const diskFiles = fs.readdirSync(uploadDir);

      if (isTerminated) {
        expect(diskFiles.length, `Expected 0 storage files for terminated session ${sessionId}, found: ${diskFiles.join(', ')}`).toBe(0);
      } else {
        // Zero .part files
        const partFiles = diskFiles.filter((f) => f.endsWith('.part'));
        expect(partFiles).toEqual([]);

        // Zero orphan files (all .bin files must belong to a known file in DB)
        const dbFileIds = new Set(data.files.map((f) => f.id));
        const binFiles = diskFiles.filter((f) => f.endsWith('.bin'));
        for (const bin of binFiles) {
          const fileId = bin.replace('.bin', '');
          expect(dbFileIds.has(fileId), `Found orphan bin file on disk: ${bin}`).toBe(true);
        }
      }
    }
  }
}
