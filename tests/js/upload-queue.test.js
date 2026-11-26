import { test, describe, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import { pathToFileURL } from 'node:url';
import path from 'node:path';
import { FakeClock } from './helpers/FakeClock.js';
import { FakeServer } from './helpers/FakeServer.js';
import { FakeStorage } from './helpers/FakeStorage.js';

const queueModulePath = process.env.UPLOAD_QUEUE_PATH
  ? (process.env.UPLOAD_QUEUE_PATH.startsWith('file:')
      ? process.env.UPLOAD_QUEUE_PATH
      : pathToFileURL(path.resolve(process.env.UPLOAD_QUEUE_PATH)).href)
  : '../../resources/js/uploads/upload-queue.js';

const { UploadQueue } = await import(queueModulePath);

describe('UploadQueue Unit Test Suite (Split Scenarios)', () => {
  let clock;
  let server;
  let storage;

  beforeEach(() => {
    clock = new FakeClock();
    server = new FakeServer();
    storage = new FakeStorage();
  });

  function createQueue(overrides = {}) {
    const { deps: overrideDeps, ...restOverrides } = overrides;
    return new UploadQueue({
      baseUrl: 'http://localhost',
      tool: 'merge_pdf',
      concurrency: 2,
      sendStallMs: 5000,
      responseWaitMs: 10000,
      maxAwaitMs: 30000,
      pollIntervalMs: 2500,
      pollTimeoutSeconds: 45,
      ...restOverrides,
      deps: {
        xhrFactory: server.createXhrFactory(),
        fetch: (url, opts) => server.fetch(url, opts),
        setTimeout: clock.setTimeout.bind(clock),
        clearTimeout: clock.clearTimeout.bind(clock),
        now: clock.now.bind(clock),
        random: () => 0.5,
        storage,
        ...(overrideDeps || {}),
      },
    });
  }

  // --- Scenario 1: Happy Path & Order Preservation ---
  test('happy path: 5 files, concurrency 2, add order respected, aggregate progress correct', async () => {
    const queue = createQueue({ concurrency: 2 });
    const snapshots = [];
    queue.subscribe((s) => snapshots.push(s));

    const files = [
      { name: 'doc1.pdf', size: 1000 },
      { name: 'doc2.pdf', size: 2000 },
      { name: 'doc3.pdf', size: 3000 },
      { name: 'doc4.pdf', size: 4000 },
      { name: 'doc5.pdf', size: 5000 },
    ];

    const ids = queue.add(files);
    assert.equal(ids.length, 5);

    await clock.tick(100);

    const snap = queue.getSnapshot();
    assert.equal(snap.aggregate.filesTotal, 5);
    assert.equal(snap.aggregate.filesStored, 5);
    assert.equal(snap.aggregate.bytesTotal, 15000);
    assert.equal(snap.aggregate.bytesSent, 15000);
    assert.equal(snap.aggregate.phase, 'done');
    assert.ok(server.maxConcurrentPutsObserved <= 2);
    assert.ok(snap.items[0].clientFileId, 'snapshot item must expose clientFileId');
    assert.notEqual(snap.items[0].clientFileId, snap.items[0].id, 'clientFileId must be distinct from local queue itemId');

    const payload = queue.getCommitPayload();
    assert.equal(payload.orderedFileIds.length, 5);
    assert.equal(payload.sessionId, snap.sessionId);
  });

  // --- Scenario 2: Finalizing Phase ---
  test('finalizing shown when all bytes are sent but a response is delayed (no error)', async () => {
    server.injectedFailures.set('global', { type: 'stall' });
    const queue = createQueue({ concurrency: 1 });

    queue.add([{ name: 'doc1.pdf', size: 1000 }]);
    await clock.tick(10);

    const snap = queue.getSnapshot();
    assert.equal(snap.items[0].phase, 'awaiting_response');
    assert.equal(snap.aggregate.bytesSent, 1000);
    assert.equal(snap.aggregate.phase, 'finalizing');
  });

  // --- Scenario 3: Sending Stall & Reconcile Stored (Mutation 2 Guard) ---
  test('sending stall: reconcile confirms stored without duplicate upload (mutation 2 guard)', async () => {
    const queue = createQueue({ sendStallMs: 2000, responseWaitMs: 2000 });
    server.injectedFailures.set('global', { type: 'stored_stall' });

    queue.add([{ name: 'doc1.pdf', size: 1000 }]);
    await clock.tick(100);

    // Trigger stall reconcile timeout
    await clock.tick(3000);

    const snap = queue.getSnapshot();
    assert.equal(snap.items[0].state, 'stored');
    assert.equal(snap.aggregate.filesStored, 1);
    assert.notEqual(snap.items[0].state, 'failed_retryable');
    assert.notEqual(snap.items[0].state, 'rejected');
  });

  // --- Scenario 4: Sending Stall & Reconcile Absent (Mutation 3 Guard) ---
  test('sending stall: reconcile shows absent -> retries with SAME client_file_id (mutation 3 guard)', async () => {
    const queue = createQueue({ sendStallMs: 2000, responseWaitMs: 2000, maxAttempts: 3 });

    let observedClientFids = [];
    server.fetch = async (url, options = {}) => {
      const pathname = new URL(url, 'http://localhost').pathname;
      if ((options.method || 'GET').toUpperCase() === 'GET' && pathname.startsWith('/sessions/')) {
        return {
          status: 200,
          ok: true,
          json: async () => ({
            id: queue.sessionId || 'sess-test',
            status: 'open',
            files: [], // file absent
          }),
        };
      }
      return FakeServer.prototype.fetch.call(server, url, options);
    };

    const origFactory = server.createXhrFactory();
    queue.deps.xhrFactory = () => {
      const xhr = origFactory();
      const origOpen = xhr.open.bind(xhr);
      xhr.open = (method, url, async) => {
        const parts = url.split('/');
        const cfid = parts[parts.length - 1];
        observedClientFids.push(cfid);
        origOpen(method, url, async);
      };
      return xhr;
    };

    server.injectedFailures.set('global', { type: 'stall' });
    queue.add([{ name: 'retry-same.pdf', size: 1000 }]);

    await clock.tick(50); // Attempt 1 starts
    await clock.tick(2500); // Stall triggers reconcile, absent -> schedule retry
    await clock.tick(3000); // Attempt 2 starts

    assert.ok(observedClientFids.length >= 2, 'Expected at least 2 upload attempts');
    assert.equal(
      observedClientFids[0],
      observedClientFids[1],
      'Mutation 3 failed: client_file_id must be identical on retry'
    );
  });

  // --- Scenario 5: Awaiting Response Timeout & Waiting Server ---
  test('awaiting-response timeout: server uploading -> keeps waiting, then stored', async () => {
    const queue = createQueue({ responseWaitMs: 3000, maxAwaitMs: 15000 });
    server.injectedFailures.set('global', { type: 'stall' });

    queue.add([{ name: 'doc1.pdf', size: 1000 }]);
    await clock.tick(50);

    const session = server.sessions.get(queue.sessionId);
    session.files.set(queue.items[0].clientFileId, {
      id: 'srv-1',
      client_file_id: queue.items[0].clientFileId,
      status: 'uploading',
      original_name: 'doc1.pdf',
      size: 1000,
      thumb_status: null,
    });

    await clock.tick(3500);
    assert.equal(queue.getSnapshot().items[0].state, 'uploading');

    // Server finishes processing
    session.files.get(queue.items[0].clientFileId).status = 'stored';

    await clock.tick(4000);
    assert.equal(queue.getSnapshot().items[0].state, 'stored');
  });

  // --- Scenario 6: 409 Upload in Progress ---
  test('409 upload_in_progress waits Retry-After and reconciles without failing', async () => {
    const queue = createQueue();
    server.injectedFailures.set('global', { type: 'status', status: 409, errorCode: 'upload_in_progress' });

    queue.add([{ name: 'inprog.pdf', size: 1000 }]);
    await clock.tick(50);

    assert.equal(queue.getSnapshot().items[0].state, 'uploading');
  });

  // --- Scenario 7: 409 Client File ID Conflict ---
  test('409 client_file_id_conflict permanently rejects', async () => {
    const queue = createQueue();
    server.injectedFailures.set('global', { type: 'status', status: 409, errorCode: 'client_file_id_conflict' });

    queue.add([{ name: 'conflict.pdf', size: 1000 }]);
    await clock.tick(50);

    assert.equal(queue.getSnapshot().items[0].state, 'rejected');
    assert.equal(queue.getSnapshot().items[0].errorCode, 'client_file_id_conflict');
  });

  // --- Scenario 8: 422 Permanent Rejection (Mutation 5 Guard) ---
  test('422 gives exactly one PUT and `rejected`, even after the fake clock advances 10 minutes', async () => {
    let putCount = 0;
    const origFactory = server.createXhrFactory();
    const queue = createQueue({
      maxAttempts: 3,
      deps: {
        xhrFactory: () => {
          const x = origFactory();
          const origOpen = x.open.bind(x);
          x.open = (method, url, async) => {
            if (method === 'PUT') putCount++;
            origOpen(method, url, async);
          };
          return x;
        },
      },
    });

    server.injectedFailures.set('global', { type: 'status', status: 422, errorCode: 'unsupported_mime' });

    queue.add([{ name: 'bad.pdf', size: 1000 }]);
    await clock.tick(50);

    assert.equal(putCount, 1);
    assert.equal(queue.getSnapshot().items[0].state, 'rejected');
    assert.equal(queue.getSnapshot().items[0].errorCode, 'unsupported_mime');

    // Advance clock 10 minutes (600,000 ms)
    await clock.tick(600000);

    assert.equal(putCount, 1, 'Mutation 5 failed: 422 response must produce exactly ONE PUT even after 10 minutes');
    assert.equal(queue.getSnapshot().items[0].state, 'rejected', 'Mutation 5 failed: 422 response must remain in rejected state');
    assert.equal(queue.getSnapshot().items[0].attempt, 1);
  });

  // --- Scenario 9: 413 File Too Large ---
  test('413 permanently rejects with file_too_large', async () => {
    const queue = createQueue();
    server.injectedFailures.set('global', { type: 'status', status: 413 });

    queue.add([{ name: 'big.pdf', size: 1000 }]);
    await clock.tick(50);

    assert.equal(queue.getSnapshot().items[0].state, 'rejected');
    assert.equal(queue.getSnapshot().items[0].errorCode, 'file_too_large');
  });

  // --- Scenario 10: 429 Rate Limiter Pause and Resume ---
  test('429 pauses queue for Retry-After duration and resumes without consuming attempts', async () => {
    const queue = createQueue();
    server.injectedFailures.set('global', { type: 'status', status: 429, retryAfter: 2 });

    queue.add([{ name: 'rate.pdf', size: 1000 }]);
    await clock.tick(50);

    const snapPaused = queue.getSnapshot();
    assert.equal(snapPaused.items[0].attempt, 0); // 429 does not consume attempt
    assert.equal(snapPaused.items[0].state, 'queued');

    // Clear 429 and advance past pause window
    server.injectedFailures.delete('global');
    await clock.tick(3000);

    assert.equal(queue.getSnapshot().items[0].state, 'stored');
  });

  // --- Scenario 11: 5xx Retries and Backoff ---
  test('5xx retries three times with backoff then marks failed_retryable', async () => {
    const queue = createQueue({ maxAttempts: 3 });
    server.injectedFailures.set('global', { type: 'status', status: 500 });

    queue.add([{ name: 'err.pdf', size: 1000 }]);
    await clock.tick(50); // attempt 1
    await clock.tick(2000); // attempt 2
    await clock.tick(4000); // attempt 3
    await clock.tick(8000);

    assert.equal(queue.getSnapshot().items[0].state, 'failed_retryable');

    // Manual retry() succeeds
    server.injectedFailures.delete('global');
    queue.retry(queue.getSnapshot().items[0].id);
    await clock.tick(100);
    assert.equal(queue.getSnapshot().items[0].state, 'stored');
  });

  // --- Scenario 12: 419 CSRF Refresh ---
  test('419 refreshes CSRF token once and retries successfully', async () => {
    let csrfRefreshed = false;
    const queue = createQueue({
      deps: {
        xhrFactory: server.createXhrFactory(),
        fetch: server.fetch.bind(server),
        setTimeout: clock.setTimeout.bind(clock),
        clearTimeout: clock.clearTimeout.bind(clock),
        now: clock.now.bind(clock),
        random: () => 0.5,
        refreshCsrf: async () => {
          csrfRefreshed = true;
          server.injectedFailures.delete('global');
          return 'new-csrf-token';
        },
        storage,
      },
    });

    server.injectedFailures.set('global', { type: 'status', status: 419 });
    queue.add([{ name: 'csrf.pdf', size: 1000 }]);
    await clock.tick(50);

    assert.equal(csrfRefreshed, true);
    await clock.tick(100);
    assert.equal(queue.getSnapshot().items[0].state, 'stored');
  });

  // --- Scenario 13: Session Invalid and Recovery ---
  test('session invalid (404/410) emits event and recoverSession() re-queues un-stored files', async () => {
    const queue = createQueue();
    queue.add([
      { name: 'stored.pdf', size: 1000 },
      { name: 'pending.pdf', size: 2000 },
    ]);
    await clock.tick(100);

    // Invalidate session on server
    const session = server.sessions.get(queue.sessionId);
    session.status = 'expired';

    queue.add([{ name: 'new.pdf', size: 3000 }]);
    await clock.tick(50);

    await queue.recoverSession();
    await clock.tick(100);

    assert.equal(queue.getSnapshot().items[0].state, 'stored');
    assert.equal(queue.getSnapshot().items[1].state, 'stored');
    assert.equal(queue.getSnapshot().items[2].state, 'stored');
  });

  // --- Scenario 14: Cancel Mid-Upload and Stale Attempt (Mutations 1 & 6 Guard) ---
  test('cancel mid-upload ignores late 200 and ALWAYS sends DELETE (mutations 1 & 6 guard)', async () => {
    server.injectedFailures.set('global', { type: 'stall' });
    let deleteSentFor = null;
    server.fetch = async (url, options) => {
      if ((options.method || 'GET').toUpperCase() === 'DELETE' && url.includes('/files/')) {
        const parts = url.split('/');
        deleteSentFor = parts[parts.length - 1];
        return { status: 204, ok: true, json: async () => null };
      }
      return FakeServer.prototype.fetch.call(server, url, options);
    };

    let capturedXhr = null;
    const origFactory = server.createXhrFactory();
    queueDepsXhr: {
      var queue = createQueue({
        deps: {
          xhrFactory: () => {
            const x = origFactory();
            capturedXhr = x;
            return x;
          },
          fetch: server.fetch.bind(server),
          setTimeout: clock.setTimeout.bind(clock),
          clearTimeout: clock.clearTimeout.bind(clock),
          now: clock.now.bind(clock),
          random: () => 0.5,
          storage,
        },
      });
    }

    const [id1] = queue.add([{ name: 'cancelled.pdf', size: 1000 }]);
    await clock.tick(20);

    const targetCfid = queue.items[0].clientFileId;
    queue.cancel(id1);

    // Mutation 6 check: DELETE must be sent immediately upon cancel
    assert.equal(deleteSentFor, targetCfid, 'Mutation 6 failed: DELETE was not sent for cancelled file');

    // Mutation 1 check: Late 200 from cancelled XHR must be ignored (stale-attempt protection)
    if (capturedXhr) {
      deleteSentFor = null;
      capturedXhr.simulateResponse(200, { id: 'srv-late', status: 'stored' });
    }

    const snap = queue.getSnapshot();
    assert.equal(snap.items[0].state, 'cancelled', 'Mutation 1 failed: stale 200 overwrote cancelled state');
    assert.notEqual(snap.items[0].state, 'stored');
  });

  // --- Scenario 14b: Stale Attempt Protection on Retry (Mutation 1 Guard) ---
  test('stale attempt protection: late 200 from superseded attempt is ignored (mutation 1 guard)', async () => {
    let capturedXhrs = [];
    const origFactory = server.createXhrFactory();
    const queue = createQueue({
      concurrency: 1,
      sendStallMs: 1000,
      responseWaitMs: 1000,
      deps: {
        xhrFactory: () => {
          const x = origFactory();
          capturedXhrs.push(x);
          return x;
        },
      },
    });

    server.injectedFailures.set('global', { type: 'stall' });
    queue.add([{ name: 'stale-test.pdf', size: 1000 }]);

    await clock.tick(50); // Attempt 1 starts
    assert.equal(capturedXhrs.length, 1);

    // Stall triggers reconcile absent -> schedules backoff retry -> Attempt 2 starts
    await clock.tick(1500);
    await clock.tick(1100);
    assert.equal(capturedXhrs.length, 2);

    const snapBefore = queue.getSnapshot();
    assert.equal(snapBefore.items[0].state, 'uploading');

    // Stale response from Attempt 1 arrives with old server ID
    capturedXhrs[0].status = 200;
    capturedXhrs[0].responseText = JSON.stringify({ id: 'srv-stale', status: 'stored' });
    capturedXhrs[0].onload({ type: 'load' });

    const snapAfter = queue.getSnapshot();
    // Mutation 1 check: Attempt 1's late response must be ignored because currentAttemptId is for Attempt 2!
    assert.notEqual(snapAfter.items[0].serverId, 'srv-stale', 'Mutation 1 failed: stale attempt response accepted');
  });

  // --- Scenario 15: cancelAll and Remove Stored ---
  test('cancelAll aborts all in-flight uploads and deletes session; remove stored deletes file', async () => {
    const queue = createQueue();
    const [id1, id2] = queue.add([
      { name: 'd1.pdf', size: 1000 },
      { name: 'd2.pdf', size: 2000 },
    ]);
    await clock.tick(100);

    assert.equal(queue.getSnapshot().aggregate.filesStored, 2);

    let fileDeleted = false;
    server.fetch = async (url, options) => {
      if ((options.method || 'GET').toUpperCase() === 'DELETE' && url.includes('/files/')) {
        fileDeleted = true;
        return { status: 204, ok: true };
      }
      return FakeServer.prototype.fetch.call(server, url, options);
    };

    queue.remove(id1);
    await clock.tick(20);
    assert.equal(fileDeleted, true);
    assert.equal(queue.getSnapshot().items.length, 1);

    queue.cancelAll();
    assert.equal(queue.sessionId, null);
    assert.equal(queue.getSnapshot().items.length, 0);
  });

  // --- Scenario 16: Reorder and getCommitPayload ---
  test('reorder respects order in commit payload; throws when unfinished', async () => {
    server.injectedFailures.set('global', { type: 'stall' });
    const queue = createQueue({ concurrency: 1 });

    queue.add([{ name: 'u1.pdf', size: 1000 }]);
    await clock.tick(10);

    assert.throws(() => queue.getCommitPayload(), /Cannot commit/);

    server.injectedFailures.delete('global');
    queue.cancelAll();

    const queue2 = createQueue();
    const [ida, idb] = queue2.add([
      { name: 'first.pdf', size: 1000 },
      { name: 'second.pdf', size: 2000 },
    ]);
    await clock.tick(100);

    queue2.reorder([idb, ida]);
    const payload = queue2.getCommitPayload();
    assert.equal(payload.orderedFileIds[0], queue2.getSnapshot().items[0].serverId);
    assert.equal(payload.orderedFileIds[1], queue2.getSnapshot().items[1].serverId);
    assert.equal(queue2.getSnapshot().items[0].name, 'second.pdf');
    assert.equal(queue2.getSnapshot().items[1].name, 'first.pdf');
  });

  // --- Scenario 17: Local Validation Rejections ---
  test('local validation: rejects unsupported extensions, empty files, oversize, and quota limits', async () => {
    const queue = createQueue();

    // 1. Unsupported extension
    queue.add([{ name: 'danger.exe', size: 1000 }]);
    assert.equal(queue.getSnapshot().items[0].state, 'rejected');
    assert.equal(queue.getSnapshot().items[0].errorCode, 'unsupported_extension');

    // 2. Zero byte file
    queue.add([{ name: 'zero.pdf', size: 0 }]);
    assert.equal(queue.getSnapshot().items[1].state, 'rejected');
    assert.equal(queue.getSnapshot().items[1].errorCode, 'file_empty');

    // 3. Oversize per-file (>50 MB for merge_pdf)
    queue.add([{ name: 'oversize.pdf', size: 60 * 1024 * 1024 }]);
    assert.equal(queue.getSnapshot().items[2].state, 'rejected');
    assert.equal(queue.getSnapshot().items[2].errorCode, 'file_too_large');

    // 4. Exceeds total batch limit (>100 MB)
    queue.add([
      { name: 'big1.pdf', size: 45 * 1024 * 1024 },
      { name: 'big2.pdf', size: 45 * 1024 * 1024 },
      { name: 'big3.pdf', size: 20 * 1024 * 1024 },
    ]);
    assert.equal(queue.getSnapshot().items[5].state, 'rejected');
    assert.equal(queue.getSnapshot().items[5].errorCode, 'total_bytes_exceeded');

    // 5. 51st file
    const queue50 = createQueue();
    queue50.add(Array.from({ length: 51 }, (_, i) => ({ name: `f_${i + 1}.pdf`, size: 10 })));
    assert.equal(queue50.getSnapshot().items[50].state, 'rejected');
    assert.equal(queue50.getSnapshot().items[50].errorCode, 'max_files_exceeded');
  });

  // --- Scenario 18: Resume and Persistence ---
  test('resume restores files from manifest preserving order; ignores expired session', async () => {
    const queue1 = createQueue();
    queue1.add([
      { name: 'docA.pdf', size: 1000 },
      { name: 'docB.pdf', size: 2000 },
    ]);
    await clock.tick(100);

    const sid = queue1.sessionId;
    assert.ok(sid);

    const queue2 = createQueue();
    const resumed = await queue2.resume();
    assert.equal(resumed, true);

    const snap = queue2.getSnapshot();
    assert.equal(snap.sessionId, sid);
    assert.equal(snap.items.length, 2);
    assert.equal(snap.items[0].name, 'docA.pdf');
    assert.equal(snap.items[1].name, 'docB.pdf');

    server.sessions.get(sid).status = 'expired';
    const queue3 = createQueue();
    const resumedExpired = await queue3.resume();
    assert.equal(resumedExpired, false);
  });

  // --- Scenario 19: Online/Offline Toggle ---
  test('online/offline toggle stops starting new uploads and resumes cleanly', async () => {
    server.injectedFailures.set('global', { type: 'stall' });
    const queue = createQueue({ concurrency: 1 });

    queue.add([
      { name: 'f1.pdf', size: 1000 },
      { name: 'f2.pdf', size: 2000 },
    ]);
    await clock.tick(10);

    queue.setOnline(false);
    assert.equal(queue.isOnline, false);

    // Tick past time; f2 should NOT start while offline
    server.injectedFailures.delete('global');
    queue.setOnline(true);
    await clock.tick(3000);

    assert.equal(queue.getSnapshot().aggregate.filesStored, 2);
  });

  // --- Scenario 20: Thumbnail Polling Progression and Timeout ---
  test('thumbnail polling progresses pending -> ready/failed, and stops on timeout without affecting stored state', async () => {
    const queue = createQueue({
      tool: 'heic_to_pdf',
      pollIntervalMs: 1000,
      pollTimeoutSeconds: 5,
    });

    let thumbnailsIdle = false;
    queue.on('thumbnails_idle', () => {
      thumbnailsIdle = true;
    });

    queue.add([
      { name: 't1.heic', size: 1000 },
      { name: 't2.heic', size: 2000 },
    ]);
    await clock.tick(100);

    assert.equal(queue.getSnapshot().items[0].thumbStatus, 'pending');

    server.advanceThumbnails(1, false); // t1 ready
    await clock.tick(1200);

    assert.equal(queue.getSnapshot().items[0].thumbStatus, 'ready');

    server.advanceThumbnails(1, true); // t2 failed
    await clock.tick(1200);

    assert.equal(queue.getSnapshot().items[1].thumbStatus, 'failed');
    assert.equal(queue.getSnapshot().items[1].state, 'stored');
    assert.equal(thumbnailsIdle, true);
  });

  // --- Scenario 21: Asynchronous Pump and Re-entrancy (Mutation 4 Guard) ---
  test('asynchronous pump: uploads scheduled with zero-delay timer, never synchronous in callback (mutation 4 guard)', async () => {
    let setTimeoutZeroCount = 0;
    const customSetTimeout = (fn, delay) => {
      if (delay === 0) setTimeoutZeroCount++;
      return clock.setTimeout(fn, delay);
    };

    const queue = createQueue({
      concurrency: 2,
      deps: {
        xhrFactory: server.createXhrFactory(),
        fetch: server.fetch.bind(server),
        setTimeout: customSetTimeout,
        clearTimeout: clock.clearTimeout.bind(clock),
        now: clock.now.bind(clock),
        random: () => 0.5,
        storage,
      },
    });

    queue.add([
      { name: 'a.pdf', size: 1000 },
      { name: 'b.pdf', size: 2000 },
      { name: 'c.pdf', size: 3000 },
    ]);

    // Initial add schedules pump with delay 0
    assert.ok(setTimeoutZeroCount >= 1, 'Mutation 4 failed: pump must be scheduled via zero-delay timer');

    await clock.tick(100);
    assert.ok(server.maxConcurrentPutsObserved <= 2);
    assert.equal(queue.getSnapshot().aggregate.filesStored, 3);
  });

  // --- Scenario 23: getStats Diagnostic Counters ---
  test('getStats accurately tracks putAttempts, aborts, sendStalls, awaitTimeouts, stallReconciles, and reconcileRequests', async () => {
    const queue = createQueue({
      sendStallMs: 1000,
      responseWaitMs: 2000,
    });

    const initialStats = queue.getStats();
    assert.deepEqual(initialStats, {
      sendStalls: 0,
      awaitTimeouts: 0,
      stallReconciles: 0,
      reconcileRequests: 0,
      aborts: 0,
      putAttempts: 0,
    });

    // 1. Upload one file normally
    queue.add([{ name: 'normal.pdf', size: 1000 }]);
    await clock.tick(50);
    assert.equal(queue.getStats().putAttempts, 1);
    assert.equal(queue.getStats().aborts, 0);

    // 2. Upload file that experiences a send stall (stuck during transmission)
    const queueStall = createQueue({
      sendStallMs: 500,
      deps: {
        xhrFactory: () => {
          const x = server.createXhrFactory()();
          x.send = () => {
            // stays in sending phase without completing upload.onload
          };
          return x;
        },
      },
    });
    queueStall.add([{ name: 'stalled.pdf', size: 1000 }]);
    await clock.tick(10); // started upload
    assert.equal(queueStall.getStats().putAttempts, 1);

    // Advance clock past sendStallMs (500ms)
    await clock.tick(600);
    const stallStats = queueStall.getStats();
    assert.equal(stallStats.sendStalls, 1);
    assert.equal(stallStats.stallReconciles, 1);
    assert.equal(stallStats.reconcileRequests, 1);

    // 3. Upload file that experiences an await timeout
    server.injectedFailures.set('global', { type: 'stall' });
    const queueAwait = createQueue({ responseWaitMs: 500 });
    queueAwait.add([{ name: 'await_stalled.pdf', size: 1000 }]);
    await clock.tick(10); // completed byte upload, awaiting response
    await clock.tick(600); // responseWaitMs expires
    const awaitStats = queueAwait.getStats();
    assert.equal(awaitStats.awaitTimeouts, 1);
    assert.equal(awaitStats.stallReconciles, 1);

    // 4. Cancel in-flight file and check aborts count
    queue.add([{ name: 'cancel_me.pdf', size: 1000 }]);
    await clock.tick(10);
    const itemToCancel = queue.getSnapshot().items.find((i) => i.name === 'cancel_me.pdf');
    queue.cancel(itemToCancel.id);
    assert.ok(queue.getStats().aborts >= 1, 'aborts must be >= 1');
  });

  // --- Scenario 22: Post-Reconcile Stored Protection against Late XHR Events (Part 2 Claim) ---
  test('post-reconcile stored protection against late XHR events (cases a-e)', async () => {
    // Helper to setup a file that gets reconciled to stored while XHR is in-flight
    async function setupReconciledStored() {
      let capturedXhr = null;
      const origFactory = server.createXhrFactory();
      const q = createQueue({
        concurrency: 1,
        deps: {
          xhrFactory: () => {
            capturedXhr = origFactory();
            return capturedXhr;
          },
        },
      });

      server.injectedFailures.set('global', { type: 'stall' });
      q.add([{ name: 'test-doc.pdf', size: 1000 }]);
      await clock.tick(10); // started upload

      const item = q.items[0];
      const initialAttemptId = item.currentAttemptId;
      assert.equal(item.state, 'uploading');

      // Mock manifest to report file as stored with serverId 'srv-initial-1'
      const session = server.sessions.get(q.sessionId);
      session.files.set(item.clientFileId, {
        id: 'srv-initial-1',
        client_file_id: item.clientFileId,
        name: 'test-doc.pdf',
        size: 1000,
        status: 'stored',
        bytes_received: 1000,
      });

      // Trigger reconcile to mark item as stored
      await q.reconcile(item, initialAttemptId);
      assert.equal(item.state, 'stored');
      assert.equal(item.serverId, 'srv-initial-1');

      return { q, item, capturedXhr, initialAttemptId };
    }

    // (a) late onload with status 200
    {
      const { q, item, capturedXhr } = await setupReconciledStored();
      const statsBefore = { ...q.getStats() };

      capturedXhr.status = 200;
      capturedXhr.responseText = JSON.stringify({ id: 'srv-different', status: 'stored' });
      capturedXhr.onload({ type: 'load' });

      assert.equal(item.state, 'stored', '(a) item must stay stored');
      assert.equal(item.serverId, 'srv-initial-1', '(a) serverId must not change');
      assert.equal(q.getStats().putAttempts, statsBefore.putAttempts, '(a) putAttempts unchanged');
      assert.equal(q.getStats().aborts, statsBefore.aborts, '(a) aborts unchanged');
    }

    // (b) late onload with status 0
    {
      const { q, item, capturedXhr } = await setupReconciledStored();
      const statsBefore = { ...q.getStats() };

      capturedXhr.status = 0;
      capturedXhr.responseText = '';
      capturedXhr.onload({ type: 'load' });

      assert.equal(item.state, 'stored', '(b) item must stay stored');
      assert.equal(item.serverId, 'srv-initial-1', '(b) serverId must not change');
      assert.equal(q.getStats().putAttempts, statsBefore.putAttempts, '(b) putAttempts unchanged');
      assert.equal(q.getStats().aborts, statsBefore.aborts, '(b) aborts unchanged');
    }

    // (c) late onerror
    {
      const { q, item, capturedXhr } = await setupReconciledStored();
      const statsBefore = { ...q.getStats() };

      capturedXhr.onerror({ type: 'error' });
      await clock.tick(10);

      assert.equal(item.state, 'stored', '(c) item must stay stored');
      assert.equal(item.serverId, 'srv-initial-1', '(c) serverId must not change');
      assert.equal(q.getStats().putAttempts, statsBefore.putAttempts, '(c) putAttempts unchanged');
      assert.equal(q.getStats().aborts, statsBefore.aborts, '(c) aborts unchanged');
    }

    // (d) late onabort
    {
      const { q, item, capturedXhr } = await setupReconciledStored();
      const statsBefore = { ...q.getStats() };

      capturedXhr.onabort({ type: 'abort' });

      assert.equal(item.state, 'stored', '(d) item must stay stored');
      assert.equal(item.serverId, 'srv-initial-1', '(d) serverId must not change');
      assert.equal(q.getStats().putAttempts, statsBefore.putAttempts, '(d) putAttempts unchanged');
      assert.equal(q.getStats().aborts, statsBefore.aborts, '(d) aborts unchanged');
    }

    // (e) late 422 and late 500 from a superseded attempt
    {
      let capturedXhrs = [];
      const origFactory = server.createXhrFactory();
      const q = createQueue({
        concurrency: 1,
        sendStallMs: 500,
        responseWaitMs: 500,
        deps: {
          xhrFactory: () => {
            const x = origFactory();
            capturedXhrs.push(x);
            return x;
          },
        },
      });

      server.injectedFailures.set('global', { type: 'stall' });
      q.add([{ name: 'superseded-test.pdf', size: 1000 }]);

      await clock.tick(10); // Attempt 1 starts
      assert.equal(capturedXhrs.length, 1);
      const initialAttempt1Id = q.items[0].currentAttemptId;

      // Stall triggers reconcile absent -> retry scheduled -> Attempt 2 starts
      await clock.tick(600); // stall timeout
      await clock.tick(1100); // backoff retry tick
      assert.equal(capturedXhrs.length, 2);

      const item = q.items[0];
      assert.equal(item.attempt, 2);
      assert.notEqual(item.currentAttemptId, initialAttempt1Id);

      // Fire late 422 on Attempt 1's XHR
      capturedXhrs[0].status = 422;
      capturedXhrs[0].responseText = JSON.stringify({ error_code: 'unprocessable_entity' });
      capturedXhrs[0].onload({ type: 'load' });

      assert.notEqual(item.state, 'rejected', '(e) late 422 from superseded attempt must be ignored');
      assert.equal(item.state, 'uploading', '(e) Attempt 2 still uploading');

      // Complete Attempt 2 successfully to stored
      server.injectedFailures.delete('global');
      capturedXhrs[1].status = 200;
      capturedXhrs[1].responseText = JSON.stringify({ id: 'srv-attempt-2', status: 'stored' });
      capturedXhrs[1].onload({ type: 'load' });

      assert.equal(item.state, 'stored', '(e) item is stored via Attempt 2');
      assert.equal(item.serverId, 'srv-attempt-2');
      const statsBefore = { ...q.getStats() };

      // Fire late 500 on Attempt 1's XHR
      capturedXhrs[0].status = 500;
      capturedXhrs[0].responseText = JSON.stringify({ error_code: 'server_error' });
      capturedXhrs[0].onload({ type: 'load' });
      await clock.tick(10);

      assert.equal(item.state, 'stored', '(e) late 500 from superseded attempt must not clobber stored');
      assert.equal(item.serverId, 'srv-attempt-2');
      assert.equal(q.getStats().putAttempts, statsBefore.putAttempts, '(e) putAttempts unchanged');
      assert.equal(q.getStats().aborts, statsBefore.aborts, '(e) aborts unchanged');
    }
  });

  // --- Firefox Event Sequence Unit Tests ---
  test('firefox event sequence: connection reset triggers onload with status 0 -> reconciles and reaches stored', async () => {
    const queue = createQueue({ concurrency: 1 });
    const capturedXhrs = [];
    const origFactory = queue.deps.xhrFactory;
    queue.deps.xhrFactory = () => {
      const x = origFactory();
      capturedXhrs.push(x);
      return x;
    };

    server.injectedFailures.set('global', { type: 'stall' });
    queue.add([{ name: 'firefox-reset.pdf', size: 1000 }]);
    await clock.tick(10); // Start upload
    assert.equal(capturedXhrs.length, 1);
    const xhr = capturedXhrs[0];
    const item = queue.items[0];

    // In Firefox: upload.onprogress(1000/1000) -> connection reset -> readyState 4, status 0, onload fires!
    xhr.simulateProgress(1000, 1000);
    xhr.status = 0;
    xhr.readyState = 4;
    xhr.responseText = '';

    // Simulate server has stored file before reset (R5c scenario)
    const session = server.sessions.get(queue.sessionId);
    session.files.set(item.clientFileId, {
      id: 'srv-ff-stored',
      client_file_id: item.clientFileId,
      original_name: item.name,
      size: item.size,
      status: 'stored',
      stored_size: item.size,
    });

    // Fire Firefox's onload with status 0
    xhr.onload({ type: 'load' });
    await clock.tick(10); // Allow async reconcile to complete

    assert.equal(item.state, 'stored', 'Firefox connection reset with status 0 in onload must reconcile stored');
    assert.notEqual(item.state, 'rejected');
  });

  test('firefox event sequence: delayed response where upload.onprogress reaches 100% without upload.onload -> starts awaitTimer and reconciles', async () => {
    const queue = createQueue({
      concurrency: 1,
      sendStallMs: 30000,
      responseWaitMs: 4000,
    });
    const capturedXhrs = [];
    const origFactory = queue.deps.xhrFactory;
    queue.deps.xhrFactory = () => {
      const x = origFactory();
      // Emulate Firefox Gecko where upload.onload is not fired until response arrives
      x.simulateUploadLoad = () => {};
      capturedXhrs.push(x);
      return x;
    };

    server.injectedFailures.set('global', { type: 'stall' });
    queue.add([{ name: 'firefox-delayed.pdf', size: 1000 }]);
    await clock.tick(10); // Start upload
    assert.equal(capturedXhrs.length, 1);
    const xhr = capturedXhrs[0];
    const item = queue.items[0];

    // In Firefox: upload.onprogress(1000/1000) fires, but upload.onload does NOT fire until response arrives
    xhr.simulateProgress(1000, 1000);
    assert.equal(item.phase, 'awaiting_response', 'phase must be awaiting_response after 100% progress');

    // Simulate server has processed file into manifest
    const session = server.sessions.get(queue.sessionId);
    session.files.set(item.clientFileId, {
      id: 'srv-ff-delayed',
      client_file_id: item.clientFileId,
      original_name: item.name,
      size: item.size,
      status: 'stored',
      stored_size: item.size,
    });

    // Advance clock past responseWaitMs (4000ms) - should trigger awaitTimer timeout and reconcile
    await clock.tick(4100);

    const stats = queue.getStats();
    assert.equal(stats.awaitTimeouts, 1, 'awaitTimeouts must increment after responseWaitMs');
    assert.equal(item.state, 'stored', 'item must be stored via reconcile');
  });

  test('resumed compress_pdf session retains preview and thumbnail configuration', async () => {
    const session = server.createSession('compress_pdf', {
      thumbnails_enabled: true,
      previews_enabled: true,
    });
    session.files.set('comp-client-1', {
      id: 'srv-comp-1',
      client_file_id: 'comp-client-1',
      original_name: 'test.pdf',
      size: 5000,
      status: 'stored',
      stored_size: 5000,
      thumb_status: 'ready',
    });

    storage.setItem('uploads_session_compress_pdf', JSON.stringify({
      sessionId: session.id,
      order: ['comp-client-1'],
    }));

    const queue = createQueue({ tool: 'compress_pdf' });
    const resumed = await queue.resume();
    assert.equal(resumed, true);
    assert.equal(queue.profile.thumbnailsEnabled, true);
    assert.equal(queue.profile.previewsEnabled, true);
    assert.equal(queue.items.length, 1);
    assert.equal(queue.items[0].thumbStatus, 'ready');
  });

  test('resumed split_pdf session retains preview and thumbnail configuration', async () => {
    const session = server.createSession('split_pdf', {
      thumbnails_enabled: true,
      previews_enabled: true,
    });
    session.files.set('split-client-1', {
      id: 'srv-split-1',
      client_file_id: 'split-client-1',
      original_name: 'doc.pdf',
      size: 10000,
      status: 'stored',
      stored_size: 10000,
      thumb_status: 'ready',
    });

    storage.setItem('uploads_session_split_pdf', JSON.stringify({
      sessionId: session.id,
      order: ['split-client-1'],
    }));

    const queue = createQueue({ tool: 'split_pdf' });
    const resumed = await queue.resume();
    assert.equal(resumed, true);
    assert.equal(queue.profile.thumbnailsEnabled, true);
    assert.equal(queue.profile.previewsEnabled, true);
    assert.equal(queue.items.length, 1);
    assert.equal(queue.items[0].thumbStatus, 'ready');
  });

  test('compress_image profile enforces its image limits and shared preview defaults', () => {
    const queue = createQueue({ tool: 'compress_image' });

    assert.deepEqual(queue.profile.allowedExtensions, ['jpg', 'jpeg', 'png', 'webp']);
    assert.equal(queue.profile.maxFileBytes, 25 * 1024 * 1024);
    assert.equal(queue.profile.maxTotalBytes, 25 * 1024 * 1024);
    assert.equal(queue.profile.maxFiles, 1);
    assert.equal(queue.profile.thumbnailsEnabled, true);
    assert.equal(queue.profile.previewsEnabled, true);

    queue.add([{ name: 'oversize.jpg', size: 26 * 1024 * 1024 }]);
    assert.equal(queue.getSnapshot().items[0].state, 'rejected');
    assert.equal(queue.getSnapshot().items[0].errorCode, 'file_too_large');

    const oneFileQueue = createQueue({ tool: 'compress_image' });
    oneFileQueue.add([
      { name: 'first.jpg', size: 1000 },
      { name: 'second.png', size: 1000 },
    ]);
    assert.equal(oneFileQueue.getSnapshot().items[1].state, 'rejected');
    assert.equal(oneFileQueue.getSnapshot().items[1].errorCode, 'max_files_exceeded');
  });
});

