import fs from 'node:fs';

/**
 * Calculates metrics for an upload run:
 * - bytes = the sum of file.size of the files added
 * - throughput = bytes / duration
 *
 * @param {Array<string|{size: number}|number>} files
 * @param {number} durationMs - wall-clock duration in milliseconds
 * @param {object} counts - { stored, thumbs, retries, stalls, awaitTimeouts, stallReconciles, reconciles, aborts, putAttempts }
 * @param {string} label - scenario label, e.g. 'R3'
 * @returns {{ bytes: number, totalMB: string, durationSec: string, avgThroughputMBs: string, statsLine: string }}
 */
export function calculateUploadMetrics(files, durationMs, counts = {}, label = 'Upload') {
  let totalBytes = 0;
  for (const f of files) {
    if (typeof f === 'number') {
      totalBytes += f;
    } else if (f && typeof f.size === 'number') {
      totalBytes += f.size;
    } else if (typeof f === 'string') {
      if (fs.existsSync(f)) {
        totalBytes += fs.statSync(f).size;
      }
    }
  }

  const durationSec = durationMs > 0 ? durationMs / 1000 : 0.001;
  const totalMB = (totalBytes / (1024 * 1024)).toFixed(2);
  const avgThroughputMBs = ((totalBytes / (1024 * 1024)) / durationSec).toFixed(2);

  const filesCount = files.length;
  const stored = counts.stored ?? filesCount;
  const thumbs = counts.thumbs ?? filesCount;
  const retries = counts.retries ?? 0;
  const stalls = counts.stalls ?? counts.sendStalls ?? 0;
  const awaitTimeouts = counts.awaitTimeouts ?? 0;
  const stallReconciles = counts.stallReconciles ?? 0;
  const reconciles = counts.reconciles ?? 0;
  const aborts = counts.aborts ?? 0;
  const putAttempts = counts.putAttempts ?? filesCount;

  const statsLine = `[${label} metrics] files=${filesCount} stored=${stored} thumbs=${thumbs} duration=${durationSec.toFixed(2)}s retries=${retries} stalls=${stalls} awaitTimeouts=${awaitTimeouts} stallReconciles=${stallReconciles} reconciles=${reconciles} aborts=${aborts} putAttempts=${putAttempts} avgThroughput=${avgThroughputMBs} MB/s (${totalMB} MB)`;

  return {
    bytes: totalBytes,
    totalMB,
    durationSec: durationSec.toFixed(2),
    avgThroughputMBs,
    statsLine,
  };
}
