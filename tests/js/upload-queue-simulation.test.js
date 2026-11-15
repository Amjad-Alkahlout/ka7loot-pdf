import { test, describe } from 'node:test';
import assert from 'node:assert/strict';
import { UploadQueue } from '../../resources/js/uploads/upload-queue.js';
import { FakeClock } from './helpers/FakeClock.js';
import { FakeServer } from './helpers/FakeServer.js';
import { FakeStorage } from './helpers/FakeStorage.js';

// Simple Linear Congruential Generator (LCG) for deterministic seeded pseudo-randomness
function createRng(initialSeed) {
  let s = initialSeed % 2147483647;
  if (s <= 0) s += 2147483646;
  return function () {
    s = (s * 16807) % 2147483647;
    return (s - 1) / 2147483646;
  };
}

describe('UploadQueue 200-Seed Randomized Simulation Suite', () => {
  const TOTAL_SEEDS = 200;

  test(`Runs ${TOTAL_SEEDS} fixed seeds asserting invariants`, async () => {
    for (let seed = 1; seed <= TOTAL_SEEDS; seed++) {
      const rng = createRng(seed * 7919);
      const clock = new FakeClock();
      const server = new FakeServer();
      const storage = new FakeStorage();

      const concurrency = Math.floor(rng() * 3) + 2; // 2 to 4
      const fileCount = Math.floor(rng() * 31) + 20; // 20 to 50 files

      const queue = new UploadQueue({
        baseUrl: 'http://localhost',
        tool: 'merge_pdf',
        concurrency,
        sendStallMs: 3000,
        responseWaitMs: 5000,
        maxAwaitMs: 15000,
        pollIntervalMs: 1000,
        maxAttempts: 3,
        deps: {
          xhrFactory: server.createXhrFactory(),
          fetch: server.fetch.bind(server),
          setTimeout: clock.setTimeout.bind(clock),
          clearTimeout: clock.clearTimeout.bind(clock),
          now: clock.now.bind(clock),
          random: rng,
          storage,
        },
      });

      const files = [];
      for (let i = 0; i < fileCount; i++) {
        const size = Math.floor(rng() * 5000) + 100;
        files.push({
          name: `seed_${seed}_file_${i + 1}.pdf`,
          size,
        });
      }

      const itemIds = queue.add(files);

      // Inject deterministic failures for a subset of items
      for (const item of queue.items) {
        const roll = rng();
        if (roll < 0.1) {
          // 10% chance: 500 server error
          server.injectedFailures.set(item.clientFileId, { type: 'status', status: 500 });
        } else if (roll < 0.18) {
          // 8% chance: network drop / error
          server.injectedFailures.set(item.clientFileId, { type: 'error' });
        } else if (roll < 0.25) {
          // 7% chance: 429 rate limit
          server.injectedFailures.set(item.clientFileId, { type: 'status', status: 429, retryAfter: 1 });
        } else if (roll < 0.32) {
          // 7% chance: stored but network response dropped
          server.injectedFailures.set(item.clientFileId, { type: 'stored_but_response_lost' });
        } else if (roll < 0.38) {
          // 6% chance: send stall
          server.injectedFailures.set(item.clientFileId, { type: 'stall' });
        }
      }

      // Inject random session-creation failure
      const sessionRoll = rng();
      if (sessionRoll < 0.05) {
        server.injectedFailures.set('create_session', { status: 500 });
      } else if (sessionRoll < 0.10) {
        server.injectedFailures.set('create_session', { type: 'error' });
      } else if (sessionRoll < 0.15) {
        server.injectedFailures.set('create_session', { status: 429, retryAfter: 1 });
      }

      // Advance clock in discrete steps to simulate time passing until queue finishes
      for (let step = 0; step < 150; step++) {
        await clock.tick(500);

        const snap = queue.getSnapshot();
        const nonTerminal = snap.items.filter(
          (i) => i.state === 'queued' || i.state === 'uploading'
        );

        if (nonTerminal.length === 0 && !queue.sessionFailed) {
          break;
        }

        // Periodically clear temporary injected failure to allow retries to succeed
        if (step === 30) {
          server.injectedFailures.clear();
          if (queue.sessionFailed) {
            queue.retrySession();
          }
        }
      }


      const finalSnap = queue.getSnapshot();

      // INVARIANT 1: Every file ends in a terminal state
      for (const item of finalSnap.items) {
        assert.ok(
          ['stored', 'failed_retryable', 'rejected', 'cancelled'].includes(item.state),
          `Seed ${seed}: Item ${item.id} (${item.name}) state is not terminal: ${item.state}`
        );
      }

      // INVARIANT 2: No client_file_id is stored twice
      if (queue.sessionId && server.sessions.has(queue.sessionId)) {
        const session = server.sessions.get(queue.sessionId);
        const storedIds = new Set();
        for (const file of session.files.values()) {
          assert.ok(!storedIds.has(file.client_file_id), `Seed ${seed}: duplicate client_file_id stored: ${file.client_file_id}`);
          storedIds.add(file.client_file_id);
        }
      }

      // INVARIANT 3: No more than concurrency PUTs were in flight at any moment
      assert.ok(
        server.maxConcurrentPutsObserved <= concurrency,
        `Seed ${seed}: Observed concurrent PUTs (${server.maxConcurrentPutsObserved}) exceeded concurrency limit (${concurrency})`
      );

      // INVARIANT 4: FakeServer has no orphan files after cancelAll()
      queue.cancelAll();
      await clock.tick(100);

      if (queue.sessionId && server.sessions.has(queue.sessionId)) {
        const session = server.sessions.get(queue.sessionId);
        assert.equal(session.files.size, 0, `Seed ${seed}: Orphan files remained on FakeServer after cancelAll()`);
      }
    }
  });
});
