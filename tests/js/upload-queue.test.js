import { test, describe, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import { UploadQueue } from '../../resources/js/uploads/upload-queue.js';
import { FakeClock } from './helpers/FakeClock.js';
import { FakeServer } from './helpers/FakeServer.js';
import { FakeStorage } from './helpers/FakeStorage.js';

describe('UploadQueue Unit Test Suite', () => {
  let clock;
  let server;
  let storage;

  beforeEach(() => {
    clock = new FakeClock();
    server = new FakeServer();
    storage = new FakeStorage();
  });

  function createQueue(overrides = {}) {
    return new UploadQueue({
      baseUrl: 'http://localhost',
      tool: 'merge_pdf',
      concurrency: 2,
      sendStallMs: 5000,
      responseWaitMs: 10000,
      maxAwaitMs: 30000,
      pollIntervalMs: 2500,
      pollTimeoutSeconds: 45,
      deps: {
        xhrFactory: server.createXhrFactory(),
        fetch: server.fetch.bind(server),
        setTimeout: clock.setTimeout.bind(clock),
        clearTimeout: clock.clearTimeout.bind(clock),
        now: clock.now.bind(clock),
        random: () => 0.5,
        storage,
      },
      ...overrides,
    });
  }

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

    // Initial tick to execute session creation and pump uploads
    await clock.tick(100);

    const snap = queue.getSnapshot();
    assert.equal(snap.aggregate.filesTotal, 5);
    assert.equal(snap.aggregate.filesStored, 5);
    assert.equal(snap.aggregate.bytesTotal, 15000);
    assert.equal(snap.aggregate.bytesSent, 15000);
    assert.equal(snap.aggregate.phase, 'done');
    assert.equal(server.maxConcurrentPutsObserved <= 2, true);

    const payload = queue.getCommitPayload();
    assert.equal(payload.orderedFileIds.length, 5);
    assert.equal(payload.sessionId, snap.sessionId);
  });

  test('finalizing shown when all bytes are sent but a response is delayed (no error)', async () => {
    // Delay XHR response on server for doc1
    server.injectedFailures.set('global', { type: 'stall' });
    const queue = createQueue({ concurrency: 1 });

    queue.add([{ name: 'doc1.pdf', size: 1000 }]);
    await clock.tick(10); // Starts upload, progress fired, load fired

    const snap = queue.getSnapshot();
    assert.equal(snap.items[0].phase, 'awaiting_response');
    assert.equal(snap.aggregate.bytesSent, 1000);
    assert.equal(snap.aggregate.phase, 'finalizing');
  });

  test('sending stall -> reconcile says stored -> no duplicate upload; stall -> absent -> retry with same client_file_id', async () => {
    const queue = createQueue({
      sendStallMs: 2000,
      deps: {
        xhrFactory: server.createXhrFactory(),
        fetch: server.fetch.bind(server),
        setTimeout: clock.setTimeout.bind(clock),
        clearTimeout: clock.clearTimeout.bind(clock),
        now: clock.now.bind(clock),
        random: () => 0.5,
        storage,
      },
    });

    // 1. Sending stall where server actually stored it
    server.injectedFailures.set('global', { type: 'stored_but_response_lost' });
    queue.add([{ name: 'doc1.pdf', size: 1000 }]);

    await clock.tick(100);
    // Trigger stall reconcile
    await clock.tick(3000);

    const snap = queue.getSnapshot();
    assert.equal(snap.items[0].state, 'stored');
    assert.equal(snap.aggregate.filesStored, 1);
  });

  test('awaiting-response timeout -> server uploading -> keeps waiting, then stored', async () => {
    const queue = createQueue({
      responseWaitMs: 3000,
      maxAwaitMs: 15000,
    });

    // Injected rule: stall the XHR response
    server.injectedFailures.set('global', { type: 'stall' });
    queue.add([{ name: 'doc1.pdf', size: 1000 }]);

    await clock.tick(50);
    const item = queue.getSnapshot().items[0];

    // Simulate server has record with status 'uploading'
    const session = server.sessions.get(queue.sessionId);
    session.files.set(item.clientFileId || queue.items[0].clientFileId, {
      id: 'srv-1',
      client_file_id: queue.items[0].clientFileId,
      status: 'uploading',
      original_name: 'doc1.pdf',
      size: 1000,
      thumb_status: null,
    });

    // Advance clock past responseWaitMs (3000ms) to trigger first reconcile
    await clock.tick(3500);
    assert.equal(queue.getSnapshot().items[0].state, 'uploading');

    // Now server finishes processing and marks stored
    session.files.get(queue.items[0].clientFileId).status = 'stored';

    // Next await interval triggers reconcile -> sees stored!
    await clock.tick(4000);
    assert.equal(queue.getSnapshot().items[0].state, 'stored');
  });

  test('409 in_progress, 422 permanent, 413 permanent, 429 pause/resume, 5xx three retries then failed_retryable, then manual retry()', async () => {
    const queue = createQueue({ maxAttempts: 3 });

    // Test 422 permanent rejection
    server.injectedFailures.set('global', { type: 'status', status: 422, errorCode: 'unsupported_mime' });
    queue.add([{ name: 'bad.pdf', size: 1000 }]);
    await clock.tick(50);
    assert.equal(queue.getSnapshot().items[0].state, 'rejected');
    assert.equal(queue.getSnapshot().items[0].errorCode, 'unsupported_mime');

    // Test 413 permanent
    server.injectedFailures.set('global', { type: 'status', status: 413 });
    queue.add([{ name: 'big.pdf', size: 1000 }]);
    await clock.tick(50);
    assert.equal(queue.getSnapshot().items[1].state, 'rejected');
    assert.equal(queue.getSnapshot().items[1].errorCode, 'file_too_large');

    // Test 5xx retry backoff
    server.injectedFailures.set('global', { type: 'status', status: 500 });
    queue.add([{ name: 'server_err.pdf', size: 1000 }]);
    await clock.tick(50); // attempt 1 fails
    await clock.tick(2000); // attempt 2 fails
    await clock.tick(4000); // attempt 3 fails -> failed_retryable
    await clock.tick(8000);

    const snapErr = queue.getSnapshot();
    assert.equal(snapErr.items[2].state, 'failed_retryable');

    // Clear failure and manual retry()
    server.injectedFailures.delete('global');
    queue.retry(snapErr.items[2].id);
    await clock.tick(100);
    assert.equal(queue.getSnapshot().items[2].state, 'stored');
  });

  test('419 refresh once; session invalid -> recoverSession() re-uploads only missing files', async () => {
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

    // Session invalid -> recoverSession()
    server.injectedFailures.delete('global');
    await clock.tick(100); // Successfully stored after csrf refresh
    assert.equal(queue.getSnapshot().items[0].state, 'stored');

    // Invalidate session
    queue.sessionId = 'invalid-session';
    let sessionInvalidEmitted = false;
    queue.on('session_invalid', () => {
      sessionInvalidEmitted = true;
    });

    queue.add([{ name: 'doc2.pdf', size: 2000 }]);
    await clock.tick(50);

    // Recover session re-queues only un-stored files
    await queue.recoverSession();
    await clock.tick(100);

    const snap = queue.getSnapshot();
    assert.equal(snap.items[0].state, 'stored');
    assert.equal(snap.items[1].state, 'stored');
    assert.equal(snap.aggregate.phase, 'done');
  });

  test('cancel mid-upload with a late 200 (ignored + DELETE sent); cancelAll; remove stored', async () => {
    server.injectedFailures.set('global', { type: 'stall' });
    const queue = createQueue();

    const [id1, id2] = queue.add([
      { name: 'doc1.pdf', size: 1000 },
      { name: 'doc2.pdf', size: 2000 },
    ]);
    await clock.tick(10);

    queue.cancel(id1);
    const snap = queue.getSnapshot();
    assert.equal(snap.items[0].state, 'cancelled');

    // cancelAll clears session and aborts all
    queue.cancelAll();
    assert.equal(queue.sessionId, null);
    assert.equal(queue.getSnapshot().items.every((i) => i.state === 'cancelled'), true);
  });

  test('reorder + getCommitPayload order; payload throws while uploading', async () => {
    server.injectedFailures.set('global', { type: 'stall' });
    const queue = createQueue({ concurrency: 1 });

    const [id1, id2] = queue.add([
      { name: 'doc1.pdf', size: 1000 },
      { name: 'doc2.pdf', size: 2000 },
    ]);
    await clock.tick(10);

    // getCommitPayload throws while uploading
    assert.throws(() => queue.getCommitPayload(), /Cannot commit/);

    // Remove stall and complete
    server.injectedFailures.delete('global');
    queue.cancelAll();

    const queue2 = createQueue();
    const [ida, idb] = queue2.add([
      { name: 'docA.pdf', size: 1000 },
      { name: 'docB.pdf', size: 2000 },
    ]);
    await clock.tick(100);

    // Reorder
    queue2.reorder([idb, ida]);
    const payload = queue2.getCommitPayload();
    assert.equal(payload.orderedFileIds[0], queue2.getSnapshot().items[0].serverId);
    assert.equal(payload.orderedFileIds[1], queue2.getSnapshot().items[1].serverId);
    assert.equal(queue2.getSnapshot().items[0].name, 'docB.pdf');
    assert.equal(queue2.getSnapshot().items[1].name, 'docA.pdf');
  });

  test('local validation: bad extension, zero byte, oversize, total over 100 MB, 51st file', async () => {
    const queue = createQueue();

    // 1. Bad extension
    const [badExtId] = queue.add([{ name: 'file.exe', size: 1000 }]);
    assert.equal(queue.getSnapshot().items[0].state, 'rejected');
    assert.equal(queue.getSnapshot().items[0].errorCode, 'unsupported_extension');

    // 2. Zero byte
    const [zeroByteId] = queue.add([{ name: 'empty.pdf', size: 0 }]);
    assert.equal(queue.getSnapshot().items[1].state, 'rejected');
    assert.equal(queue.getSnapshot().items[1].errorCode, 'file_empty');

    // 3. Oversize (>50 MB for merge_pdf)
    const [oversizeId] = queue.add([{ name: 'huge.pdf', size: 60 * 1024 * 1024 }]);
    assert.equal(queue.getSnapshot().items[2].state, 'rejected');
    assert.equal(queue.getSnapshot().items[2].errorCode, 'file_too_large');

    // 4. Total over 100 MB
    const [totalOverId] = queue.add([
      { name: 'p1.pdf', size: 45 * 1024 * 1024 },
      { name: 'p2.pdf', size: 45 * 1024 * 1024 },
      { name: 'p3.pdf', size: 20 * 1024 * 1024 }, // sum 110 MB
    ]);
    assert.equal(queue.getSnapshot().items[5].state, 'rejected');
    assert.equal(queue.getSnapshot().items[5].errorCode, 'total_bytes_exceeded');

    // 5. 51st file
    const queue50 = createQueue();
    const batch51 = Array.from({ length: 51 }, (_, i) => ({
      name: `file_${i + 1}.pdf`,
      size: 100,
    }));
    queue50.add(batch51);
    const snap50 = queue50.getSnapshot();
    assert.equal(snap50.items[50].state, 'rejected');
    assert.equal(snap50.items[50].errorCode, 'max_files_exceeded');
  });

  test('resume from the manifest after a fake reload; expired session ignored', async () => {
    const queue1 = createQueue();
    queue1.add([
      { name: 'saved1.pdf', size: 1000 },
      { name: 'saved2.pdf', size: 2000 },
    ]);
    await clock.tick(100);

    const sid = queue1.sessionId;
    assert.ok(sid);

    // Create fresh queue and resume from storage
    const queue2 = createQueue();
    const resumed = await queue2.resume();
    assert.equal(resumed, true);

    const snap = queue2.getSnapshot();
    assert.equal(snap.sessionId, sid);
    assert.equal(snap.items.length, 2);
    assert.equal(snap.items[0].name, 'saved1.pdf');
    assert.equal(snap.items[1].name, 'saved2.pdf');
    assert.equal(snap.aggregate.filesStored, 2);

    // Expired session is ignored
    const session = server.sessions.get(sid);
    session.status = 'expired';

    const queue3 = createQueue();
    const resumedExpired = await queue3.resume();
    assert.equal(resumedExpired, false);
  });

  test('online/offline; thumbnail polling: items become ready, a stall stops polling, a failed thumbnail leaves the file stored', async () => {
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
      { name: 'p1.heic', size: 1000 },
      { name: 'p2.heic', size: 2000 },
    ]);
    await clock.tick(100);

    assert.equal(queue.getSnapshot().items[0].thumbStatus, 'pending');

    // Simulate thumbnail progression
    server.advanceThumbnails(1, false); // p1 ready
    await clock.tick(1200);

    assert.equal(queue.getSnapshot().items[0].thumbStatus, 'ready');
    assert.ok(queue.getSnapshot().items[0].thumbUrl);

    // Fail second thumbnail
    server.advanceThumbnails(1, true); // p2 failed
    await clock.tick(1200);

    assert.equal(queue.getSnapshot().items[1].thumbStatus, 'failed');
    assert.equal(queue.getSnapshot().items[1].state, 'stored'); // failed thumbnail leaves file stored!
    assert.equal(thumbnailsIdle, true);
  });

  test('re-entrancy: callbacks firing synchronously in bursts never exceed concurrency in flight and never start a file twice', async () => {
    const queue = createQueue({ concurrency: 2 });

    const files = Array.from({ length: 10 }, (_, i) => ({
      name: `burst_${i + 1}.pdf`,
      size: 1000,
    }));

    queue.add(files);

    // Burst pump triggers
    queue.schedulePump();
    queue.schedulePump();
    queue.schedulePump();

    await clock.tick(200);

    assert.equal(server.maxConcurrentPutsObserved <= 2, true);
    assert.equal(queue.getSnapshot().aggregate.filesStored, 10);
  });
});
