import { UploadQueue } from '/dev/upload-harness/upload-queue.js';

const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
const urlParams = new URLSearchParams(window.location.search);
const tool = urlParams.get('tool') || 'heic_to_pdf';
const concurrency = parseInt(urlParams.get('concurrency') || '2', 10);

const queue = new UploadQueue({
  baseUrl: `${window.location.origin}/uploads`,
  tool,
  concurrency,
  pollIntervalMs: 2000,
  pollTimeoutSeconds: 45,
  deps: {
    getCsrf: () => csrfToken,
  },
});

window.__uploadQueue = queue;
window.__harnessEvents = [];

queue.on('session_invalid', (evt) => {
  window.__harnessEvents.push({ type: 'session_invalid', ...evt });
});

queue.on('thumbnails_idle', () => {
  window.__harnessEvents.push({ type: 'thumbnails_idle' });
});

// UI Elements
const fileInput = document.getElementById('file-input');
const dropzone = document.getElementById('dropzone');
const btnSelect = document.getElementById('btn-select-files');
const btnCancelAll = document.getElementById('btn-cancel-all');
const btnToggleOnline = document.getElementById('btn-toggle-online');
const btnReverseOrder = document.getElementById('btn-reverse-order');
const btnCommit = document.getElementById('btn-commit');

const overallPhase = document.getElementById('overall-phase');
const sessionIdEl = document.getElementById('session-id');
const storedCountEl = document.getElementById('stored-count');
const totalCountEl = document.getElementById('total-count');
const bytesSentEl = document.getElementById('bytes-sent');
const bytesTotalEl = document.getElementById('bytes-total');
const progressFill = document.getElementById('progress-fill');
const commitOutput = document.getElementById('commit-output');
const fileList = document.getElementById('file-list');

btnSelect.addEventListener('click', () => fileInput.click());

fileInput.addEventListener('change', (e) => {
  if (e.target.files && e.target.files.length > 0) {
    queue.add(Array.from(e.target.files));
    fileInput.value = '';
  }
});

dropzone.addEventListener('dragover', (e) => {
  e.preventDefault();
  dropzone.classList.add('dragover');
});

dropzone.addEventListener('dragleave', () => {
  dropzone.classList.remove('dragover');
});

dropzone.addEventListener('drop', (e) => {
  e.preventDefault();
  dropzone.classList.remove('dragover');
  if (e.dataTransfer.files && e.dataTransfer.files.length > 0) {
    queue.add(Array.from(e.dataTransfer.files));
  }
});

btnCancelAll.addEventListener('click', () => {
  queue.cancelAll();
});

btnToggleOnline.addEventListener('click', () => {
  const next = !queue.isOnline;
  queue.setOnline(next);
  btnToggleOnline.textContent = next ? 'Toggle Offline' : 'Toggle Online';
});

btnReverseOrder.addEventListener('click', () => {
  const snap = queue.getSnapshot();
  const ids = snap.items.map((i) => i.id).reverse();
  queue.reorder(ids);
});

btnCommit.addEventListener('click', () => {
  try {
    const payload = queue.getCommitPayload();
    commitOutput.style.display = 'block';
    commitOutput.textContent = JSON.stringify(payload, null, 2);
  } catch (err) {
    commitOutput.style.display = 'block';
    commitOutput.textContent = `Error: ${err.message}`;
  }
});

// Render state on subscription
queue.subscribe((snap) => {
  overallPhase.textContent = snap.aggregate.phase;
  sessionIdEl.textContent = snap.sessionId || 'none';
  storedCountEl.textContent = snap.aggregate.filesStored;
  totalCountEl.textContent = snap.aggregate.filesTotal;
  bytesSentEl.textContent = snap.aggregate.bytesSent;
  bytesTotalEl.textContent = snap.aggregate.bytesTotal;

  const pct = snap.aggregate.bytesTotal > 0
    ? Math.round((snap.aggregate.bytesSent / snap.aggregate.bytesTotal) * 100)
    : 0;
  progressFill.style.width = `${pct}%`;

  // Update existing items in place or add new ones
  const existingLiMap = new Map();
  for (const li of Array.from(fileList.children)) {
    if (li.dataset.id) existingLiMap.set(li.dataset.id, li);
  }

  // Remove items no longer in snap
  const currentIds = new Set(snap.items.map((i) => i.id));
  for (const [id, li] of existingLiMap.entries()) {
    if (!currentIds.has(id)) {
      li.remove();
      existingLiMap.delete(id);
    }
  }

  for (const item of snap.items) {
    let li = existingLiMap.get(item.id);
    if (!li) {
      li = document.createElement('li');
      li.className = 'file-item';
      li.dataset.testid = 'file-item';
      li.dataset.clientFid = item.clientFileId;
      li.dataset.id = item.id;

      li.innerHTML = `
        <div style="display: flex; align-items: center; gap: 10px;">
          <div class="thumb-slot"></div>
          <div>
            <div style="font-weight: 500;" class="item-name">${item.name}</div>
            <div style="font-size: 12px; color: #64748b;" class="item-size">${(item.size / 1024).toFixed(1)} KB</div>
          </div>
        </div>
        <div style="display: flex; align-items: center; gap: 10px;" class="actions-slot">
          <span class="state-badge" data-testid="item-state"></span>
          <span class="item-error" data-testid="item-error" style="color: #dc2626; font-size: 12px;"></span>
          <button class="danger btn-cancel-item" data-testid="btn-cancel-item" style="padding: 4px 8px; font-size: 12px;">Cancel</button>
          <button class="btn-retry-item" data-testid="btn-retry-item" style="padding: 4px 8px; font-size: 12px; display: none;">Retry</button>
          <button class="secondary btn-remove-item" data-testid="btn-remove-item" style="padding: 4px 8px; font-size: 12px; display: none;">Remove</button>
        </div>
      `;

      li.querySelector('[data-testid="btn-cancel-item"]').addEventListener('click', () => queue.cancel(item.id));
      li.querySelector('[data-testid="btn-retry-item"]').addEventListener('click', () => queue.retry(item.id));
      li.querySelector('[data-testid="btn-remove-item"]').addEventListener('click', () => queue.remove(item.id));

      fileList.appendChild(li);
    }

    // Update existing elements in-place without detaching
    const badge = li.querySelector('[data-testid="item-state"]');
    badge.className = `state-badge state-${item.state}`;
    badge.textContent = item.state + (item.phase ? ` (${item.phase})` : '');

    const err = li.querySelector('[data-testid="item-error"]');
    err.textContent = item.errorCode || '';

    const cancelBtn = li.querySelector('[data-testid="btn-cancel-item"]');
    const retryBtn = li.querySelector('[data-testid="btn-retry-item"]');
    const removeBtn = li.querySelector('[data-testid="btn-remove-item"]');

    cancelBtn.style.display = (item.state === 'uploading' || item.state === 'queued') ? 'inline-block' : 'none';
    retryBtn.style.display = (item.state === 'failed_retryable' || item.state === 'cancelled') ? 'inline-block' : 'none';
    removeBtn.style.display = item.state === 'stored' ? 'inline-block' : 'none';

    // Thumbnail
    const thumbSlot = li.querySelector('.thumb-slot');
    if (item.thumbUrl && !thumbSlot.querySelector('img')) {
      const img = document.createElement('img');
      img.src = item.thumbUrl;
      img.className = 'thumb-img';
      img.dataset.testid = 'item-thumb';
      thumbSlot.appendChild(img);
    }
  }
});
