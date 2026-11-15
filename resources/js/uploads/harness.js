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

  // Render items
  fileList.innerHTML = '';
  for (const item of snap.items) {
    const li = document.createElement('li');
    li.className = 'file-item';
    li.dataset.testid = 'file-item';
    li.dataset.clientFid = item.clientFileId;
    li.dataset.id = item.id;

    // Left info (name, thumb)
    const leftDiv = document.createElement('div');
    leftDiv.style.display = 'flex';
    leftDiv.style.alignItems = 'center';
    leftDiv.style.gap = '10px';

    if (item.thumbUrl) {
      const img = document.createElement('img');
      img.src = item.thumbUrl;
      img.className = 'thumb-img';
      img.dataset.testid = 'item-thumb';
      leftDiv.appendChild(img);
    }

    const infoDiv = document.createElement('div');
    const nameSpan = document.createElement('div');
    nameSpan.style.fontWeight = '500';
    nameSpan.textContent = item.name;
    infoDiv.appendChild(nameSpan);

    const sizeSpan = document.createElement('div');
    sizeSpan.style.fontSize = '12px';
    sizeSpan.style.color = '#64748b';
    sizeSpan.textContent = `${(item.size / 1024).toFixed(1)} KB`;
    infoDiv.appendChild(sizeSpan);

    leftDiv.appendChild(infoDiv);
    li.appendChild(leftDiv);

    // Right status & actions
    const rightDiv = document.createElement('div');
    rightDiv.style.display = 'flex';
    rightDiv.style.alignItems = 'center';
    rightDiv.style.gap = '10px';

    const badge = document.createElement('span');
    badge.className = `state-badge state-${item.state}`;
    badge.dataset.testid = 'item-state';
    badge.textContent = item.state + (item.phase ? ` (${item.phase})` : '');
    rightDiv.appendChild(badge);

    if (item.errorCode) {
      const err = document.createElement('span');
      err.style.color = '#dc2626';
      err.style.fontSize = '12px';
      err.dataset.testid = 'item-error';
      err.textContent = item.errorCode;
      rightDiv.appendChild(err);
    }

    if (item.state === 'uploading' || item.state === 'queued') {
      const cancelBtn = document.createElement('button');
      cancelBtn.className = 'danger';
      cancelBtn.style.padding = '4px 8px';
      cancelBtn.style.fontSize = '12px';
      cancelBtn.dataset.testid = 'btn-cancel-item';
      cancelBtn.textContent = 'Cancel';
      cancelBtn.addEventListener('click', () => queue.cancel(item.id));
      rightDiv.appendChild(cancelBtn);
    }

    if (item.state === 'failed_retryable' || item.state === 'cancelled') {
      const retryBtn = document.createElement('button');
      retryBtn.style.padding = '4px 8px';
      retryBtn.style.fontSize = '12px';
      retryBtn.dataset.testid = 'btn-retry-item';
      retryBtn.textContent = 'Retry';
      retryBtn.addEventListener('click', () => queue.retry(item.id));
      rightDiv.appendChild(retryBtn);
    }

    if (item.state === 'stored') {
      const removeBtn = document.createElement('button');
      removeBtn.className = 'secondary';
      removeBtn.style.padding = '4px 8px';
      removeBtn.style.fontSize = '12px';
      removeBtn.dataset.testid = 'btn-remove-item';
      removeBtn.textContent = 'Remove';
      removeBtn.addEventListener('click', () => queue.remove(item.id));
      rightDiv.appendChild(removeBtn);
    }

    li.appendChild(rightDiv);
    fileList.appendChild(li);
  }
});
