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
    manifestGetCount() {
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
 * Asserts clean state on backend database and storage disk via state route facts.
 */
export async function assertClean(page, sessionId, options = {}) {
  const { expectedStored = null, expectSessionGone = false } = typeof options === 'number'
    ? { expectedStored: options }
    : options;

  // Print stats line in every test
  const stats = await page.evaluate(() => window.__queueStats || (window.__uploadQueue ? window.__uploadQueue.getStats() : null));
  if (stats) {
    console.log(`[Stats] sendStalls=${stats.sendStalls}, awaitTimeouts=${stats.awaitTimeouts}, stallReconciles=${stats.stallReconciles}, reconcileRequests=${stats.reconcileRequests}, aborts=${stats.aborts}, putAttempts=${stats.putAttempts}`);
  }

  if (!sessionId || sessionId === 'none') {
    if (expectSessionGone) return stats;
    expect(sessionId, 'Expected valid sessionId in assertClean').toBeTruthy();
  }

  // Fetch state from dev harness route
  const res = await page.request.get(`/dev/upload-harness/state/${sessionId}`);

  if (expectSessionGone) {
    expect([404, 410], `Expected session ${sessionId} to be gone, got status ${res.status()}`).toContain(res.status());
    return stats;
  }

  // FAIL (never skip) if state route does not return 200
  expect(res.status(), `State route for session ${sessionId} returned ${res.status()}`).toBe(200);

  const data = await res.json();

  // Assert 0 rows with status = 'uploading' in upload_files
  const uploadingFiles = (data.files || []).filter((f) => f.status === 'uploading');
  expect(uploadingFiles.length, `Expected 0 uploading rows, got: ${JSON.stringify(uploadingFiles)}`).toBe(0);

  // Assert exact count of stored files when expectedStored is provided
  if (expectedStored !== null) {
    const validStatuses = options.allowConsumed ? ['stored', 'consumed'] : ['stored'];
    const storedFiles = (data.files || []).filter((f) => validStatuses.includes(f.status));
    expect(storedFiles.length, `Expected exactly ${expectedStored} stored files in session ${sessionId}, found ${storedFiles.length}`).toBe(expectedStored);
  }

  // Take disk facts (.part files, .bin files, thumbnail files, orphans) from state route
  const disk = data.disk || { part_files: [], bin_files: [], thumbnail_files: [], orphans: [] };
  expect(disk.part_files, `Found lingering .part files on disk: ${JSON.stringify(disk.part_files)}`).toEqual([]);
  expect(disk.orphans, `Found orphan .bin files on disk: ${JSON.stringify(disk.orphans)}`).toEqual([]);

  return stats;
}

/**
 * In-page event logger around XMLHttpRequest recording:
 * upload.onloadstart, upload.onprogress (loaded/total), upload.onload, upload.onerror,
 * onloadend, onload, onerror, onabort, ontimeout with timestamps, readyState, and status.
 */
export async function installXhrEventLogger(page) {
  page.on('console', (msg) => {
    const text = msg.text();
    if (text.startsWith('[XHR_EVENT]')) {
      console.log(text);
    }
  });

  await page.addInitScript(() => {
    window.__xhrEvents = [];
    const OrigXHR = window.XMLHttpRequest;

    function LoggingXHR() {
      const xhr = new OrigXHR();
      const xhrId = Math.random().toString(36).slice(2, 8);
      let targetUrl = '';
      let targetMethod = '';

      const origOpen = xhr.open;
      xhr.open = function (method, url, ...args) {
        targetMethod = method;
        targetUrl = url;
        const entry = {
          xhrId,
          method: targetMethod,
          url: targetUrl,
          event: 'open',
          timestamp: Date.now(),
          readyState: xhr.readyState,
          status: xhr.status,
        };
        window.__xhrEvents.push(entry);
        console.log('[XHR_EVENT]', JSON.stringify(entry));
        return origOpen.call(xhr, method, url, ...args);
      };

      const record = (eventName, ev) => {
        const entry = {
          xhrId,
          method: targetMethod,
          url: targetUrl,
          event: eventName,
          timestamp: Date.now(),
          readyState: xhr.readyState,
          status: xhr.status,
          loaded: ev?.loaded ?? null,
          total: ev?.total ?? null,
        };
        window.__xhrEvents.push(entry);
        console.log('[XHR_EVENT]', JSON.stringify(entry));
      };

      xhr.upload.addEventListener('loadstart', (e) => record('upload.onloadstart', e));
      xhr.upload.addEventListener('progress', (e) => record('upload.onprogress', e));
      xhr.upload.addEventListener('load', (e) => record('upload.onload', e));
      xhr.upload.addEventListener('error', (e) => record('upload.onerror', e));

      xhr.addEventListener('readystatechange', (e) => record(`readystatechange(${xhr.readyState})`, e));
      xhr.addEventListener('loadstart', (e) => record('onloadstart', e));
      xhr.addEventListener('progress', (e) => record('onprogress', e));
      xhr.addEventListener('load', (e) => record('onload', e));
      xhr.addEventListener('error', (e) => record('onerror', e));
      xhr.addEventListener('abort', (e) => record('onabort', e));
      xhr.addEventListener('timeout', (e) => record('ontimeout', e));
      xhr.addEventListener('loadend', (e) => record('onloadend', e));

      return xhr;
    }

    LoggingXHR.prototype = OrigXHR.prototype;
    window.XMLHttpRequest = LoggingXHR;
  });
}

export async function getXhrEvents(page) {
  try {
    return await page.evaluate(() => window.__xhrEvents || []);
  } catch (e) {
    return [];
  }
}

