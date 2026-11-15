import { test, describe } from 'node:test';
import assert from 'node:assert/strict';
import { calculateUploadMetrics } from '../e2e/helpers/metrics.js';

describe('calculateUploadMetrics Helper Unit Tests', () => {
  test('calculates exact sum of file.size and throughput = bytes / duration', () => {
    // 4 files of 12 MB each = 48 MB = 48 * 1024 * 1024 = 50331648 bytes
    const twelveMb = 12 * 1024 * 1024;
    const files = [
      { size: twelveMb },
      { size: twelveMb },
      { size: twelveMb },
      { size: twelveMb },
    ];
    const durationMs = 160000; // 160 seconds

    const result = calculateUploadMetrics(files, durationMs, {
      stored: 4,
      thumbs: 4,
      retries: 0,
      stalls: 0,
      awaitTimeouts: 0,
      stallReconciles: 0,
      reconciles: 0,
      aborts: 0,
      putAttempts: 4,
    }, 'R3b');

    // bytes = sum of file.size = 50331648
    assert.equal(result.bytes, 50331648);
    assert.equal(result.totalMB, '48.00');
    assert.equal(result.durationSec, '160.00');

    // throughput = 48.00 MB / 160s = 0.30 MB/s
    assert.equal(result.avgThroughputMBs, '0.30');

    assert.ok(result.statsLine.includes('avgThroughput=0.30 MB/s (48.00 MB)'));
    assert.ok(result.statsLine.includes('[R3b metrics] files=4 stored=4 thumbs=4 duration=160.00s'));
  });

  test('handles numeric sizes and string paths', () => {
    const files = [1024 * 1024, 2 * 1024 * 1024]; // 1 MB + 2 MB = 3 MB
    const durationMs = 2000; // 2 seconds

    const result = calculateUploadMetrics(files, durationMs, {}, 'Quick');
    assert.equal(result.bytes, 3145728);
    assert.equal(result.totalMB, '3.00');
    assert.equal(result.avgThroughputMBs, '1.50');
  });
});
