import { describe, it, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import { UploadQueue } from '../../resources/js/uploads/upload-queue.js';
import { registerApiUploader } from '../../resources/js/uploads/upload-queue-alpine.js';
import { FakeServer } from './helpers/FakeServer.js';
import { FakeClock } from './helpers/FakeClock.js';
import { FakeStorage } from './helpers/FakeStorage.js';

describe('Dual Incident Resilience Suite — Auth & Clear All Lifecycle', () => {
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
      tool: 'heic_to_pdf',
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

  it('Clear All while a session-creation request is pending: late response cannot overwrite new session or set sessionFailed', async () => {
    let sessionFetchResolve = null;
    const pendingSessionFetch = new Promise((resolve) => {
      sessionFetchResolve = resolve;
    });

    const queue = createQueue({
      deps: {
        fetch: async (url, opts) => {
          if (url.includes('/sessions') && opts?.method === 'POST') {
            await pendingSessionFetch;
            return {
              ok: false,
              status: 401,
              json: async () => ({ message: 'Session creation failed 401', error_code: 'unauthorized' }),
            };
          }
          return server.fetch(url, opts);
        },
      },
    });

    // Start adding items to trigger ensureSession()
    queue.add([{ name: 'img1.heic', size: 1000 }]);
    await clock.tick(10);

    assert.equal(queue.generation, 1);
    assert.equal(queue.sessionId, null);

    // User clicks Clear All while POST /sessions is pending
    queue.cancelAll();
    assert.equal(queue.generation, 2);
    assert.equal(queue.sessionFailed, false);

    // Old in-flight ensureSession() finally resolves with 401
    sessionFetchResolve();
    await clock.tick(10);

    // Invariant: generation 2 must NOT be marked sessionFailed by old generation 1 response!
    assert.equal(queue.generation, 2);
    assert.equal(queue.sessionFailed, false, 'Late session error from generation 1 must not corrupt generation 2');
    assert.equal(queue.sessionId, null);
  });

  it('Clear All while previous DELETE request is pending: new upload starts before old DELETE completes, obtaining fresh session ID', async () => {
    let deleteCalls = [];
    let deleteResolve = null;
    const deletePromise = new Promise((resolve) => {
      deleteResolve = resolve;
    });

    let sessionCounter = 0;
    const queue = createQueue({
      deps: {
        fetch: async (url, opts) => {
          if (url.includes('/sessions/') && opts?.method === 'DELETE') {
            deleteCalls.push(url);
            await deletePromise;
            return { ok: true, status: 200, json: async () => ({ status: 'deleted' }) };
          }
          if (url.includes('/sessions') && opts?.method === 'POST') {
            sessionCounter++;
            return {
              ok: true,
              status: 201,
              json: async () => ({ id: `session-${sessionCounter}`, limits: { max_files: 50 } }),
            };
          }
          return server.fetch(url, opts);
        },
      },
    });

    // Cycle 1: Upload and obtain session-1
    queue.add([{ name: 'img1.heic', size: 1000 }]);
    await clock.tick(50);
    assert.equal(queue.sessionId, 'session-1');

    // Click Clear All -> DELETE /sessions/session-1 is started asynchronously
    queue.cancelAll();
    assert.equal(deleteCalls.length, 1);
    assert.ok(deleteCalls[0].includes('session-1'));
    assert.equal(queue.sessionId, null);

    // Immediately start cycle 2 before old DELETE completes
    queue.add([{ name: 'img2.heic', size: 2000 }]);
    await clock.tick(50);

    // Fresh session obtained!
    assert.equal(queue.sessionId, 'session-2');

    // Complete the old DELETE
    deleteResolve();
    await clock.tick(10);

    // Session 2 remains intact
    assert.equal(queue.sessionId, 'session-2');
    assert.equal(queue.items.length, 1);
  });

  it('Late old reconcile() response cannot mutate the new queue generation', async () => {
    let manifestFetchResolve = null;
    const pendingManifestFetch = new Promise((resolve) => {
      manifestFetchResolve = resolve;
    });

    const queue = createQueue({
      deps: {
        fetch: async (url, opts) => {
          if (url.includes('/sessions/') && !opts?.method) {
            await pendingManifestFetch;
            return {
              ok: true,
              status: 200,
              json: async () => ({
                id: 'old-session',
                status: 'open',
                files: [{ id: 'f1', client_file_id: 'old-client-id', status: 'stored', stored_size: 1000 }],
              }),
            };
          }
          return server.fetch(url, opts);
        },
      },
    });

    // Start upload in generation 1
    queue.add([{ name: 'old.heic', size: 1000 }]);
    await clock.tick(50);

    const oldItem = queue.items[0];
    assert.ok(oldItem);

    // Trigger reconcile
    queue.reconcile(oldItem, oldItem.currentAttemptId).catch(() => {});

    // Cancel all before reconcile completes
    queue.cancelAll();
    assert.equal(queue.generation, 2);

    // Start generation 2
    queue.add([{ name: 'new.heic', size: 2000 }]);
    await clock.tick(50);

    // Late manifest resolves
    manifestFetchResolve();
    await clock.tick(10);

    // Generation 2 queue must not be polluted with old item or old stored status
    assert.equal(queue.items.length, 1);
    assert.equal(queue.items[0].name, 'new.heic');
    assert.notEqual(queue.items[0].clientFileId, 'old-client-id');
  });

  it('Alpine cancelAll() resets items, preview index, sessionFailed, sessionErrorMessage, errorMessage, and synchronizes Livewire resetWorkflow', async () => {
    let registeredComponent = null;
    const fakeAlpine = {
      data: (name, factory) => {
        if (name === 'apiUploader') registeredComponent = factory;
      },
    };
    registerApiUploader(fakeAlpine);

    let resetWorkflowCalled = false;
    const fakeWire = {
      jobStatus: 'failed',
      fileJobId: 'job-failed-123',
      errorMessage: 'Conversion failed',
      async resetWorkflow() {
        resetWorkflowCalled = true;
      },
    };

    globalThis.window = {
      location: { origin: 'http://localhost' },
      addEventListener: () => {},
      removeEventListener: () => {},
      sessionStorage: storage,
      fetch: (url, opts) => server.fetch(url, opts),
    };

    const uploader = registeredComponent({ tool: 'heic_to_pdf' });
    uploader.$wire = fakeWire;
    uploader.init();

    // Simulate dirty state with previews, items, and error messages
    uploader.items = [{ id: '1', name: 'img1.heic', state: 'stored' }];
    uploader.activePreviewIndex = 0;
    uploader.activePreview = 'blob:preview';
    uploader.activeFileName = 'img1.heic';
    uploader.activeFileSize = '1 MB';
    uploader.sessionFailed = true;
    uploader.sessionErrorMessage = 'Some old session failure';
    uploader.errorMessage = 'Previous error';
    uploader.folderErrorMessage = 'Folder error';
    uploader.isCommitting = true;
    uploader.isConverting = false;

    // Call Clear All
    uploader.cancelAll();

    // Assert complete lifecycle reset
    assert.equal(uploader.items.length, 0);
    assert.equal(uploader.activePreviewIndex, null);
    assert.equal(uploader.activePreview, null);
    assert.equal(uploader.activeFileName, '');
    assert.equal(uploader.activeFileSize, '');
    assert.equal(uploader.sessionFailed, false, 'sessionFailed must be cleared');
    assert.equal(uploader.sessionErrorMessage, null);
    assert.equal(uploader.errorMessage, null);
    assert.equal(uploader.folderErrorMessage, null);
    assert.equal(uploader.isCommitting, false);
    assert.equal(uploader.isConverting, false);
    assert.equal(resetWorkflowCalled, true, 'Livewire resetWorkflow must be called');
  });

  it('applySnapshot() clears sessionFailed when queue is not in failed state even if sessionId is null', () => {
    let registeredComponent = null;
    const fakeAlpine = {
      data: (name, factory) => {
        if (name === 'apiUploader') registeredComponent = factory;
      },
    };
    registerApiUploader(fakeAlpine);

    const uploader = registeredComponent({ tool: 'heic_to_pdf' });
    uploader.init();

    uploader.sessionFailed = true;
    uploader.sessionErrorMessage = 'Old error';

    // Queue has no sessionId and sessionFailed = false
    uploader.queue.sessionId = null;
    uploader.queue.sessionFailed = false;

    uploader.applySnapshot({ items: [], aggregate: { phase: 'idle' } });

    assert.equal(uploader.sessionFailed, false);
    assert.equal(uploader.sessionErrorMessage, null);
  });

  it('Livewire commit 401 response is intercepted: does not remain stuck in isConverting or isCommitting, preserves items, and shows clear error message', async () => {
    let registeredComponent = null;
    const fakeAlpine = {
      data: (name, factory) => {
        if (name === 'apiUploader') registeredComponent = factory;
      },
    };
    registerApiUploader(fakeAlpine);

    const fakeWire = {
      jobStatus: 'empty',
      fileJobId: null,
      errorMessage: null,
      async commitApiUpload() {
        // Simulates Livewire returning 401 (promise remains pending in Livewire v3)
        return new Promise(() => {});
      },
    };

    const listeners = new Map();
    globalThis.window = {
      location: { origin: 'http://localhost' },
      addEventListener: (type, fn, opts) => {
        if (!listeners.has(type)) listeners.set(type, new Set());
        listeners.get(type).add(fn);
      },
      removeEventListener: (type, fn) => {
        if (listeners.has(type)) listeners.get(type).delete(fn);
      },
      dispatchEvent: (event) => {
        const handlers = listeners.get(event.type);
        if (handlers) {
          for (const handler of Array.from(handlers)) {
            handler(event);
          }
        }
      },
      sessionStorage: storage,
      fetch: (url, opts) => server.fetch(url, opts),
      clerk: null,
    };

    const uploader = registeredComponent({
      tool: 'heic_to_pdf',
      messages: {
        unauthorized: 'Your sign-in session is invalid or expired. Please sign in again.',
      },
    });
    uploader.$wire = fakeWire;
    uploader.init();

    // Simulate stored items ready to convert
    uploader.items = [{ id: 'item-1', name: 'test.heic', state: 'stored' }];
    uploader.aggregate = { filesStored: 1, bytesSent: 1000, bytesTotal: 1000, phase: 'idle' };
    uploader.queue.sessionId = 'sess-valid-1';
    uploader.queue.items = [{ id: 'item-1', clientFileId: 'item-1', state: 'stored' }];

    assert.equal(uploader.canConvert, true);

    // Trigger convert()
    const convertPromise = uploader.convert();

    // isCommitting is true, but isConverting is NOT true
    assert.equal(uploader.isCommitting, true);
    assert.equal(uploader.isConverting, false);
    assert.equal(uploader.currentStep, 2, 'Stepper must stay on Step 2 during commit request');

    // Simulate Livewire 401 request failure event
    globalThis.window.dispatchEvent({
      type: 'livewire-request-failed',
      detail: { status: 401 },
    });

    await convertPromise;

    // Verification: UI must NOT be stuck in converting or committing
    assert.equal(uploader.isCommitting, false, 'isCommitting must be reset to false');
    assert.equal(uploader.isConverting, false, 'isConverting must be false');
    assert.equal(uploader.items.length, 1, 'Uploaded files must be preserved');
    assert.equal(uploader.errorMessage, 'Your sign-in session is invalid or expired. Please sign in again.');
    assert.equal(uploader.canConvert, true, 'User must be eligible to retry converting after re-authenticating');

    uploader.destroy();
  });

  it('Pre-commit authentication refresh: window.__syncClerkSession is invoked before commitApiUpload', async () => {
    let registeredComponent = null;
    const fakeAlpine = {
      data: (name, factory) => {
        if (name === 'apiUploader') registeredComponent = factory;
      },
    };
    registerApiUploader(fakeAlpine);

    let syncInvoked = false;
    let commitInvoked = false;

    const fakeWire = {
      jobStatus: 'empty',
      fileJobId: null,
      async commitApiUpload() {
        assert.equal(syncInvoked, true, 'syncClerkSession must be invoked BEFORE commitApiUpload');
        commitInvoked = true;
        this.jobStatus = 'processing';
        this.fileJobId = 'job-accepted-1';
      },
      async pollJobStatus() {},
    };

    globalThis.window = {
      location: { origin: 'http://localhost' },
      addEventListener: () => {},
      removeEventListener: () => {},
      sessionStorage: storage,
      fetch: (url, opts) => server.fetch(url, opts),
      clerk: {
        session: {
          getToken: async () => 'refreshed-token',
        },
      },
      __syncClerkSession: async () => {
        syncInvoked = true;
        return true;
      },
    };

    const uploader = registeredComponent({ tool: 'heic_to_pdf' });
    uploader.$wire = fakeWire;
    uploader.init();

    uploader.items = [{ id: 'item-1', name: 'photo.heic', state: 'stored' }];
    uploader.aggregate = { filesStored: 1, bytesSent: 1000, bytesTotal: 1000, phase: 'idle' };
    uploader.queue.sessionId = 'sess-clerk-1';
    uploader.queue.items = [{ id: 'item-1', clientFileId: 'item-1', state: 'stored' }];

    await uploader.convert();

    assert.equal(syncInvoked, true);
    assert.equal(commitInvoked, true);
    assert.equal(uploader.isConverting, true);
    assert.equal(uploader.isCommitting, false);
    assert.equal(uploader.currentStep, 3, 'Stepper advances to Step 3 when confirmed by server');

    uploader.stopProcessingPoll();
    uploader.destroy();
  });
});
