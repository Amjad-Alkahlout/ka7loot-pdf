import { test, describe, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import { FakeClock } from './helpers/FakeClock.js';
import { FakeServer } from './helpers/FakeServer.js';
import { FakeStorage } from './helpers/FakeStorage.js';
import { UploadQueue } from '../../resources/js/uploads/upload-queue.js';

describe('UploadQueue CSRF Token Recovery', () => {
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

  test('419 failure calls refreshCsrf and retries with refreshed token', async () => {
    let refreshCalls = 0;
    let currentCsrf = 'old-csrf-token';

    const queue = createQueue({
      deps: {
        getCsrf: () => currentCsrf,
        refreshCsrf: async () => {
          refreshCalls++;
          currentCsrf = 'new-csrf-token';
          server.injectedFailures.delete('global');
          return currentCsrf;
        },
      },
    });

    server.injectedFailures.set('global', { type: 'status', status: 419 });
    queue.add([{ name: 'csrf_test.pdf', size: 1000 }]);
    await clock.tick(50);

    assert.equal(refreshCalls, 1, 'refreshCsrf must be invoked on 419');
    await clock.tick(100);

    assert.equal(queue.getSnapshot().items[0].state, 'stored');
    assert.equal(queue.items[0].csrfRefreshed, true);
  });

  test('419 failure with empty token from refreshCsrf fails safely without endless retry', async () => {
    let refreshCalls = 0;

    const queue = createQueue({
      deps: {
        getCsrf: () => '',
        refreshCsrf: async () => {
          refreshCalls++;
          return ''; // Empty token returned
        },
      },
    });

    server.injectedFailures.set('global', { type: 'status', status: 419 });
    queue.add([{ name: 'empty_csrf.pdf', size: 1000 }]);
    await clock.tick(50);

    assert.equal(refreshCalls, 1, 'refreshCsrf must be called once');
    await clock.tick(100);

    const item = queue.getSnapshot().items[0];
    assert.equal(item.state, 'failed_retryable');
    assert.equal(item.errorCode, 'csrf_failed');
  });
});
