import { test, describe } from 'node:test';
import assert from 'node:assert/strict';
import { UploadQueue } from '../../resources/js/uploads/upload-queue.js';
import { FakeClock } from './helpers/FakeClock.js';
import { FakeServer } from './helpers/FakeServer.js';
import { FakeStorage } from './helpers/FakeStorage.js';

describe('UploadQueue Session Creation Hardening Suite', () => {
  function setup(options = {}) {
    const clock = new FakeClock();
    const server = new FakeServer();
    const storage = new FakeStorage();
    let csrfRefreshes = 0;

    const queue = new UploadQueue({
      baseUrl: 'http://localhost',
      tool: 'heic_to_pdf',
      concurrency: 2,
      sendStallMs: 3000,
      responseWaitMs: 5000,
      maxAwaitMs: 15000,
      pollIntervalMs: 1000,
      maxAttempts: 3,
      deps: {
        xhrFactory: server.createXhrFactory(),
        fetch: server.fetch.bind(server),
        refreshCsrf: async () => {
          csrfRefreshes++;
          return 'new-csrf-token';
        },
        getCsrf: () => 'initial-csrf-token',
        setTimeout: clock.setTimeout.bind(clock),
        clearTimeout: clock.clearTimeout.bind(clock),
        now: clock.now.bind(clock),
        storage,
        random: () => 0.5, // 0 jitter offset
      },
      ...options,
    });

    return { clock, server, storage, queue, getCsrfRefreshes: () => csrfRefreshes };
  }

  test('network error retries up to 3 times with backoff (1s, 2s, 4s) then enters session_failed; retrySession resumes', async () => {
    const { clock, server, queue } = setup();

    server.injectedFailures.set('create_session', { type: 'error' });

    let errorEvent = null;
    queue.on('session_error', (err) => {
      errorEvent = err;
    });

    queue.add([{ name: 'test.heic', size: 1000 }]);

    // Initial attempt triggers immediately
    await clock.tick(0);
    assert.equal(queue.sessionId, null);
    assert.equal(queue.sessionFailed, false);
    assert.equal(errorEvent, null);

    // After 1s (+/- jitter): retry 1
    await clock.tick(1000);
    assert.equal(queue.sessionId, null);
    assert.equal(queue.sessionFailed, false);
    assert.equal(errorEvent, null);

    // After 2s: retry 2
    await clock.tick(2000);
    assert.equal(queue.sessionId, null);
    assert.equal(queue.sessionFailed, false);
    assert.equal(errorEvent, null);

    // After 4s: retry 3 (final attempt)
    await clock.tick(4000);
    assert.equal(queue.sessionId, null);

    // Now exhausted: enters session_failed
    assert.equal(queue.sessionFailed, true);
    assert.equal(queue.isUploading, false);
    assert.ok(errorEvent, 'session_error event should have been emitted');
    assert.equal(errorEvent.errorCode, 'network_error');

    const snap = queue.getSnapshot();
    assert.equal(snap.aggregate.phase, 'error');
    assert.equal(snap.items[0].state, 'queued', 'Items must stay queued, NOT rejected');

    // Restore server and resume via retrySession()
    server.injectedFailures.delete('create_session');
    queue.retrySession();

    await clock.tick(50);
    assert.ok(queue.sessionId, 'Session should be created after retrySession');
    assert.equal(queue.sessionFailed, false);

    // Let upload finish
    await clock.tick(500);
    const finalSnap = queue.getSnapshot();
    assert.equal(finalSnap.items[0].state, 'stored');
  });

  test('5xx error retries 3 times then enters session_failed; retryFailed() resumes', async () => {
    const { clock, server, queue } = setup();

    server.injectedFailures.set('create_session', { status: 503, message: 'Service Unavailable' });

    let errorEvent = null;
    queue.on('session_error', (err) => {
      errorEvent = err;
    });

    queue.add([{ name: 'test.heic', size: 1000 }]);

    // Initial attempt
    await clock.tick(0);
    // 1s backoff
    await clock.tick(1000);
    // 2s backoff
    await clock.tick(2000);
    // 4s backoff
    await clock.tick(4000);

    assert.equal(queue.sessionFailed, true);
    assert.equal(queue.isUploading, false);
    assert.equal(errorEvent.status, 503);
    assert.equal(queue.items[0].state, 'queued');

    // Restore server and resume via retryFailed()
    server.injectedFailures.delete('create_session');
    queue.retryFailed();

    await clock.tick(50);
    assert.ok(queue.sessionId);
    assert.equal(queue.sessionFailed, false);
  });

  test('invalid JSON body on 200/500 response is treated as 5xx and retried', async () => {
    const { clock, server, queue } = setup();

    server.injectedFailures.set('create_session', { type: 'invalid_json' });

    let errorEvent = null;
    queue.on('session_error', (err) => {
      errorEvent = err;
    });

    queue.add([{ name: 'test.heic', size: 1000 }]);

    // Initial + 3 retries (1s, 2s, 4s)
    await clock.tick(0);
    await clock.tick(1000);
    await clock.tick(2000);
    await clock.tick(4000);

    assert.equal(queue.sessionFailed, true);
    assert.equal(errorEvent.errorCode, 'invalid_json');
  });

  test('429 rate limit pauses queue until Retry-After and does not consume error retries', async () => {
    const { clock, server, queue } = setup();

    server.injectedFailures.set('create_session', { status: 429, retryAfter: 3 });

    queue.add([{ name: 'test.heic', size: 1000 }]);
    await clock.tick(0);

    assert.equal(queue.sessionId, null);
    assert.equal(queue.sessionFailed, false);

    // After 2s, still waiting
    await clock.tick(2000);
    assert.equal(queue.sessionId, null);

    // Clear 429 at 3s
    server.injectedFailures.delete('create_session');
    await clock.tick(1000);

    assert.ok(queue.sessionId, 'Session should be created after Retry-After delay');
  });

  test('419 token mismatch refreshes token once and retries successfully', async () => {
    let csrfRefreshes = 0;
    const clock = new FakeClock();
    const server = new FakeServer();
    const storage = new FakeStorage();

    const queue = new UploadQueue({
      baseUrl: 'http://localhost',
      tool: 'heic_to_pdf',
      deps: {
        xhrFactory: server.createXhrFactory(),
        fetch: server.fetch.bind(server),
        refreshCsrf: async () => {
          csrfRefreshes++;
          server.injectedFailures.delete('create_session');
          return 'new-csrf-token';
        },
        getCsrf: () => 'initial-csrf-token',
        setTimeout: clock.setTimeout.bind(clock),
        clearTimeout: clock.clearTimeout.bind(clock),
        now: clock.now.bind(clock),
        storage,
        random: () => 0.5,
      },
    });

    server.injectedFailures.set('create_session', { status: 419 });

    queue.add([{ name: 'test.heic', size: 1000 }]);
    await clock.tick(10);

    assert.equal(csrfRefreshes, 1, 'Should have refreshed CSRF token once');
    assert.ok(queue.sessionId, 'Session should be created after token refresh');
  });


  test('401/403/404 stops immediately without retry and enters session_failed', async () => {
    const { clock, server, queue } = setup();

    server.injectedFailures.set('create_session', { status: 403, errorCode: 'forbidden', message: 'Forbidden' });

    let errorEvent = null;
    queue.on('session_error', (err) => {
      errorEvent = err;
    });

    queue.add([{ name: 'test.heic', size: 1000 }]);
    await clock.tick(0);

    assert.equal(queue.sessionFailed, true);
    assert.equal(errorEvent.status, 403);
    assert.equal(queue.items[0].state, 'queued');

    // Advancing time should NOT trigger any retries
    await clock.tick(10000);
    assert.equal(queue.sessionId, null);
  });

  test('422 and other 4xx rejects items permanently with server error_code', async () => {
    const { clock, server, queue } = setup();

    server.injectedFailures.set('create_session', { status: 422, errorCode: 'tool_disabled', message: 'Tool disabled' });

    queue.add([{ name: 'test.heic', size: 1000 }]);
    await clock.tick(0);

    assert.equal(queue.sessionId, null);
    assert.equal(queue.items[0].state, 'rejected');
    assert.equal(queue.items[0].errorCode, 'tool_disabled');
  });
});
