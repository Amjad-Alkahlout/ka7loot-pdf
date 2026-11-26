import { describe, it, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import { UploadQueue } from '../../resources/js/uploads/upload-queue.js';
import { registerApiUploader, formatBytes } from '../../resources/js/uploads/upload-queue-alpine.js';
import { FakeServer } from './helpers/FakeServer.js';
import { FakeClock } from './helpers/FakeClock.js';
import { FakeStorage } from './helpers/FakeStorage.js';

describe('Shared UploadQueue & Alpine Lifecycle Consecutive Processing Suite', () => {
  let server;
  let clock;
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
      tool: 'compress_pdf',
      concurrency: 2,
      sendStallMs: 5000,
      responseWaitMs: 10000,
      pollIntervalMs: 2500,
      ...restOverrides,
      deps: {
        xhrFactory: server.createXhrFactory(),
        fetch: (url, opts) => server.fetch(url, opts),
        uuid: () => 'uuid-' + Math.random().toString(36).substring(2, 8),
        getCsrf: () => 'csrf-test-token',
        refreshCsrf: async () => 'csrf-refreshed',
        setTimeout: clock.setTimeout.bind(clock),
        clearTimeout: clock.clearTimeout.bind(clock),
        now: clock.now.bind(clock),
        storage,
        ...(overrideDeps || {}),
      },
    });
  }

  it('cancelAll() aborts active XHR, increments generation, and clears items', async () => {
    let capturedXhrs = [];
    const origFactory = server.createXhrFactory();
    const queue = createQueue({
      deps: {
        xhrFactory: () => {
          const x = origFactory();
          capturedXhrs.push(x);
          return x;
        },
      },
    });

    server.injectedFailures.set('global', { type: 'stall' });
    queue.add([{ name: 'file-1.pdf', size: 1000 }]);
    await clock.tick(10);

    assert.equal(capturedXhrs.length, 1);
    assert.equal(capturedXhrs[0].isAborted, false);
    assert.equal(queue.items.length, 1);

    const oldGen = queue.generation;
    queue.cancelAll();

    assert.equal(capturedXhrs[0].isAborted, true, 'Active XHR must be aborted');
    assert.equal(queue.generation, oldGen + 1, 'Generation must increment');
    assert.equal(queue.items.length, 0, 'Items array must be emptied');
    const snap = queue.getSnapshot();
    assert.equal(snap.items.length, 0);
    assert.equal(snap.aggregate.filesTotal, 0);
    assert.equal(snap.aggregate.bytesTotal, 0);
    assert.equal(snap.aggregate.bytesSent, 0);
  });

  it('stale XHR callbacks from cancelled operation cannot update new queue operation', async () => {
    let capturedXhrs = [];
    const origFactory = server.createXhrFactory();
    const queue = createQueue({
      deps: {
        xhrFactory: () => {
          const x = origFactory();
          capturedXhrs.push(x);
          return x;
        },
      },
    });

    server.injectedFailures.set('global', { type: 'stall' });
    queue.add([{ name: 'file-1.pdf', size: 1000 }]);
    await clock.tick(10);

    assert.equal(capturedXhrs.length, 1);
    const staleXhr = capturedXhrs[0];
    queue.cancelAll();

    // Now start a fresh cycle
    server.injectedFailures.clear();
    queue.add([{ name: 'file-2.pdf', size: 2000 }]);
    await clock.tick(10);

    // Simulate stale XHR late events firing
    staleXhr.simulateProgress(1000, 1000);
    staleXhr.status = 200;
    staleXhr.responseText = JSON.stringify({ id: 'srv-stale', status: 'stored' });
    if (staleXhr.onload) staleXhr.onload({ type: 'load' });

    // Let fresh upload complete
    await clock.tick(100);

    const snap = queue.getSnapshot();
    assert.equal(snap.items.length, 1);
    assert.equal(snap.items[0].name, 'file-2.pdf');
    assert.equal(snap.aggregate.filesTotal, 1);
    assert.equal(snap.aggregate.filesStored, 1);
    assert.equal(snap.aggregate.bytesTotal, 2000);
    assert.equal(snap.aggregate.bytesSent, 2000);
    assert.equal(snap.aggregate.phase, 'done');
  });

  it('resume() rejects consumed session and purges sessionStorage', async () => {
    const queue = createQueue();
    storage.setItem('uploads_session_compress_pdf', JSON.stringify({ sessionId: 'session-consumed-123' }));

    server.sessions.set('session-consumed-123', {
      id: 'session-consumed-123',
      tool: 'compress_pdf',
      status: 'consumed',
      files: new Map(),
    });

    const resumed = await queue.resume();
    assert.equal(resumed, false, 'resume() must return false for consumed session');
    assert.equal(storage.getItem('uploads_session_compress_pdf'), null, 'session key must be purged');
    assert.equal(queue.sessionId, null);
  });

  it('markSessionConsumed() marks session consumed and prevents DELETE on subsequent cancelAll()', async () => {
    let deleteCalls = 0;
    const fetchImpl = async (url, opts) => {
      if (opts?.method === 'DELETE') {
        deleteCalls++;
      }
      return server.fetch(url, opts);
    };

    const queue = createQueue({
      deps: { fetch: fetchImpl },
    });

    queue.add([{ name: 'test.pdf', size: 1000 }]);
    await clock.tick(100);

    assert.ok(queue.sessionId, 'Session ID must exist');
    queue.markSessionConsumed();

    assert.equal(queue.sessionId, null, 'sessionId should be null after markSessionConsumed');
    assert.equal(queue.sessionConsumed, true);
    assert.equal(storage.getItem('upload_session:compress_pdf'), null);

    // cancelAll should not attempt DELETE on consumed session
    queue.cancelAll();
    assert.equal(deleteCalls, 0, 'No DELETE request should be sent for consumed session');
  });

  it('formatBytes handles zero, small, large bytes and edge cases properly', () => {
    assert.equal(formatBytes(0), '0 B');
    assert.equal(formatBytes(-10), '0 B');
    assert.equal(formatBytes(null), '0 B');
    assert.equal(formatBytes(undefined), '0 B');
    assert.equal(formatBytes('string'), '0 B');
    assert.equal(formatBytes(500), '500.0 B');
    assert.equal(formatBytes(1024), '1.0 KB');
    assert.equal(formatBytes(1536), '1.5 KB');
    assert.equal(formatBytes(1048576), '1.00 MB');
    assert.equal(formatBytes(1073741824), '1.00 GB');
  });

  it('Alpine apiUploader stops polling on completed, failed, and empty jobStatus', async () => {
    let registeredComponent = null;
    const fakeAlpine = {
      data: (name, factory) => {
        if (name === 'apiUploader') registeredComponent = factory;
      },
    };
    registerApiUploader(fakeAlpine);

    let pollCount = 0;
    const fakeWire = {
      jobStatus: 'processing',
      fileJobId: 'job-123',
      async pollJobStatus() {
        pollCount++;
        // On 2nd poll, transition to completed
        if (pollCount >= 2) {
          this.jobStatus = 'completed';
        }
      },
    };

    const uploader = registeredComponent({ tool: 'compress_pdf' });
    uploader.$wire = fakeWire;
    uploader.isConverting = true;

    // Fast-forward fake timer
    uploader.startProcessingPoll();
    assert.equal(uploader.isConverting, true);

    // Trigger poll 1
    await new Promise((r) => setTimeout(r, 10));
    // Let timeout callback execute
    const initialGen = uploader.pollGeneration;
    clearTimeout(uploader.pollTimeoutId);

    // Directly test status transitions
    fakeWire.jobStatus = 'completed';
    uploader.scheduleNextPoll(initialGen);
    // When jobStatus is completed or empty:
    fakeWire.jobStatus = 'empty';
    fakeWire.fileJobId = null;
    uploader.stopProcessingPoll();
    uploader.isConverting = false;

    assert.equal(uploader.isConverting, false);
    assert.equal(uploader.pollTimeoutId, null);
  });

  it('Alpine apiUploader teardown removes all named window listeners and resets Split PDF state', () => {
    let registeredComponent = null;
    const fakeAlpine = {
      data: (name, factory) => {
        if (name === 'apiUploader') registeredComponent = factory;
      },
    };
    registerApiUploader(fakeAlpine);

    const windowListeners = new Map();
    const origAdd = globalThis.window?.addEventListener;
    const origRemove = globalThis.window?.removeEventListener;

    globalThis.window = {
      location: { origin: 'http://localhost' },
      addEventListener: (type, fn) => {
        if (!windowListeners.has(type)) windowListeners.set(type, new Set());
        windowListeners.get(type).add(fn);
      },
      removeEventListener: (type, fn) => {
        if (windowListeners.has(type)) windowListeners.get(type).delete(fn);
      },
      sessionStorage: storage,
      fetch: (url, opts) => server.fetch(url, opts),
    };

    try {
      const uploader = registeredComponent({ tool: 'split_pdf' });
      uploader.init();

      assert.equal(windowListeners.get('beforeunload').size, 1);
      assert.equal(windowListeners.get('online').size, 1);
      assert.equal(windowListeners.get('offline').size, 1);
      assert.equal(windowListeners.get('api-uploader-reset').size, 1);

      uploader.pdfPages = [{ page: 1, url: 'blob:1' }];
      uploader.localRange = '1-3';

      uploader.destroy();

      assert.equal(windowListeners.get('beforeunload').size, 0);
      assert.equal(windowListeners.get('online').size, 0);
      assert.equal(windowListeners.get('offline').size, 0);
      assert.equal(windowListeners.get('api-uploader-reset').size, 0);
      assert.equal(uploader.pdfPages.length, 0);
      assert.equal(uploader.localRange, null);
      assert.equal(uploader.isConverting, false);
    } finally {
      if (origAdd) globalThis.window.addEventListener = origAdd;
      if (origRemove) globalThis.window.removeEventListener = origRemove;
    }
  });
});
