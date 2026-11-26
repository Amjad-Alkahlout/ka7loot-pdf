/**
 * Framework-agnostic UploadQueue client.
 * Isolated ES module with zero DOM, Alpine, or Livewire dependencies.
 */

const DEFAULT_PROFILES = {
  heic_to_pdf: {
    allowedExtensions: ['heic', 'heif'],
    maxFileBytes: 25 * 1024 * 1024,
    maxTotalBytes: 100 * 1024 * 1024,
    maxFiles: 50,
    thumbnailsEnabled: true,
    previewsEnabled: true,
  },
  jpg_to_pdf: {
    allowedExtensions: ['jpg', 'jpeg', 'png', 'webp'],
    maxFileBytes: 25 * 1024 * 1024,
    maxTotalBytes: 100 * 1024 * 1024,
    maxFiles: 50,
    thumbnailsEnabled: false,
  },
  compress_image: {
    allowedExtensions: ['jpg', 'jpeg', 'png', 'webp'],
    maxFileBytes: 25 * 1024 * 1024,
    maxTotalBytes: 25 * 1024 * 1024,
    maxFiles: 1,
    thumbnailsEnabled: true,
    previewsEnabled: true,
  },
  merge_pdf: {
    allowedExtensions: ['pdf'],
    maxFileBytes: 50 * 1024 * 1024,
    maxTotalBytes: 100 * 1024 * 1024,
    maxFiles: 50,
    thumbnailsEnabled: true,
    previewsEnabled: true,
  },
  compress_pdf: {
    allowedExtensions: ['pdf'],
    maxFileBytes: 50 * 1024 * 1024,
    maxTotalBytes: 50 * 1024 * 1024,
    maxFiles: 1,
    thumbnailsEnabled: true,
    previewsEnabled: true,
  },
  split_pdf: {
    allowedExtensions: ['pdf'],
    maxFileBytes: 50 * 1024 * 1024,
    maxTotalBytes: 50 * 1024 * 1024,
    maxFiles: 1,
    thumbnailsEnabled: true,
    previewsEnabled: true,
  },
};

export class UploadQueue {
  constructor(options = {}) {
    const {
      baseUrl = '',
      tool = 'merge_pdf',
      concurrency = 2,
      sendStallMs = 30000,
      responseWaitMs = 60000,
      maxAwaitMs = 180000,
      pollIntervalMs = 2500,
      pollTimeoutSeconds = 45,
      maxAttempts = 3,
      profile = null,
      deps = {},
    } = options;

    this.baseUrl = baseUrl.replace(/\/+$/, '');
    this.tool = tool;
    this.concurrency = Math.max(1, concurrency);
    this.sendStallMs = sendStallMs;
    this.responseWaitMs = responseWaitMs;
    this.maxAwaitMs = maxAwaitMs;
    this.pollIntervalMs = pollIntervalMs;
    this.pollTimeoutSeconds = pollTimeoutSeconds;
    this.maxAttempts = maxAttempts;

    this.profile = {
      ...(DEFAULT_PROFILES[tool] || {
        allowedExtensions: [],
        maxFileBytes: 50 * 1024 * 1024,
        maxTotalBytes: 100 * 1024 * 1024,
        maxFiles: 50,
        thumbnailsEnabled: false,
      }),
      ...(profile || {}),
    };

    this.deps = {
      xhrFactory: deps.xhrFactory || (() => new XMLHttpRequest()),
      fetch: deps.fetch || globalThis.fetch?.bind(globalThis),
      setTimeout: deps.setTimeout || globalThis.setTimeout?.bind(globalThis),
      clearTimeout: deps.clearTimeout || globalThis.clearTimeout?.bind(globalThis),
      now: deps.now || (() => Date.now()),
      random: deps.random || (() => Math.random()),
      uuid: deps.uuid || (() => (globalThis.crypto?.randomUUID ? globalThis.crypto.randomUUID() : Math.random().toString(36).substring(2))),
      getCsrf: deps.getCsrf || (() => ''),
      refreshCsrf: deps.refreshCsrf || null,
      storage: deps.storage || null,
      logger: deps.logger || null,
    };

    this.sessionId = null;
    this.sessionConsumed = false;
    this.generation = 1;
    this.items = [];
    this.subscribers = new Set();
    this.eventListeners = new Map();
    this.isOnline = true;
    this.isPumping = false;
    this.pumpScheduled = false;
    this.isDestroyed = false;
    this.activeManifestPromise = null;
    this.activeSessionPromise = null;
    this.thumbPollTimer = null;
    this.lastThumbProgressAt = null;
    this.queuePausedUntil = 0;
    this.csrfRefreshedForSession = false;
    this.sessionFailed = false;
    this.sessionError = null;
    this.sessionRetryCount = 0;
    this.sessionRetryTimer = null;

    this.stats = {
      sendStalls: 0,
      awaitTimeouts: 0,
      stallReconciles: 0,
      reconcileRequests: 0,
      aborts: 0,
      putAttempts: 0,
    };
  }

  get isUploading() {
    if (this.sessionFailed) return false;
    return this.items.some((i) => i.state === 'uploading' || i.state === 'queued');
  }

  getStats() {

    return {
      sendStalls: this.stats.sendStalls,
      awaitTimeouts: this.stats.awaitTimeouts,
      stallReconciles: this.stats.stallReconciles,
      reconcileRequests: this.stats.reconcileRequests,
      aborts: this.stats.aborts,
      putAttempts: this.stats.putAttempts,
    };
  }

  abortItemXhr(item) {
    if (item && item.inFlightXhr) {
      this.stats.aborts++;
      try {
        item.inFlightXhr.abort();
      } catch (e) {}
      item.inFlightXhr = null;
    }
  }

  // --- Event Emitter ---
  on(event, handler) {
    if (!this.eventListeners.has(event)) {
      this.eventListeners.set(event, new Set());
    }
    this.eventListeners.get(event).add(handler);
    return () => this.off(event, handler);
  }

  off(event, handler) {
    const handlers = this.eventListeners.get(event);
    if (handlers) {
      handlers.delete(handler);
    }
  }

  emit(event, ...args) {
    const handlers = this.eventListeners.get(event);
    if (handlers) {
      for (const handler of Array.from(handlers)) {
        try {
          handler(...args);
        } catch (err) {
          if (this.deps.logger?.error) this.deps.logger.error('Error in event listener:', err);
        }
      }
    }
  }

  // --- Subscriptions & Snapshot ---
  subscribe(fn) {
    this.subscribers.add(fn);
    try {
      fn(this.getSnapshot());
    } catch (e) {
      // ignore
    }
    return () => this.subscribers.delete(fn);
  }

  notify() {
    if (this.isDestroyed) return;
    const snap = this.getSnapshot();
    for (const sub of Array.from(this.subscribers)) {
      try {
        sub(snap);
      } catch (err) {
        if (this.deps.logger?.error) this.deps.logger.error('Error in queue subscriber:', err);
      }
    }
  }

  getSnapshot() {
    const items = this.items.map((item) => {
      const bytesSent = item.state === 'stored' ? item.size : item.bytesSent;
      const progress = item.state === 'stored' ? 100 : (item.size > 0 ? Math.min(100, Math.round((bytesSent / item.size) * 100)) : 0);
      return Object.freeze({
        id: item.id,
        clientFileId: item.clientFileId,
        name: item.name,
        size: item.size,
        state: item.state,
        phase: item.state === 'uploading' ? item.phase : null,
        bytesSent,
        progress,
        attempt: item.attempt,
        errorCode: item.errorCode,
        serverId: item.serverId,
        previewStatus: item.previewStatus || item.thumbStatus,
        previewUrl: item.previewUrl || item.thumbUrl,
        thumbStatus: item.thumbStatus || item.previewStatus,
        thumbUrl: item.thumbUrl || item.previewUrl,
      });
    });

    const activeItems = items.filter((i) => i.state !== 'cancelled');
    const filesTotal = activeItems.length;
    const filesStored = activeItems.filter((i) => i.state === 'stored').length;
    const filesFailed = activeItems.filter((i) => i.state === 'rejected' || i.state === 'failed_retryable').length;
    const bytesTotal = activeItems.reduce(
      (acc, i) => acc + (i.state !== 'rejected' ? i.size : 0),
      0
    );
    const bytesSent = activeItems.reduce(
      (acc, i) => acc + (i.state === 'stored' ? i.size : (i.bytesSent || 0)),
      0
    );

    let phase = 'idle';
    const hasUploading = activeItems.some((i) => i.state === 'uploading');
    const hasQueued = activeItems.some((i) => i.state === 'queued');

    if (filesTotal === 0) {
      phase = 'idle';
    } else if (filesStored === filesTotal) {
      phase = 'done';
    } else if (this.sessionFailed) {
      phase = 'error';
    } else if (hasUploading && items.some((i) => i.state === 'uploading' && i.phase === 'sending')) {
      phase = 'uploading';
    } else if (
      hasUploading &&
      items.every((i) => i.state !== 'uploading' || i.phase === 'awaiting_response') &&
      bytesSent >= bytesTotal
    ) {
      phase = 'finalizing';
    } else if (hasUploading || hasQueued) {
      phase = 'uploading';
    } else if (filesFailed > 0) {
      phase = 'error';
    } else {
      phase = 'idle';
    }

    return Object.freeze({
      sessionId: this.sessionId,
      items,
      aggregate: Object.freeze({
        bytesSent,
        bytesTotal,
        filesStored,
        filesTotal,
        filesFailed,
        phase,
      }),
    });
  }

  getItemFile(id) {
    const item = this.items.find((i) => i.id === id || i.clientFileId === id);
    return item ? item.file : null;
  }

  // --- Public Queue Operations ---
  add(files) {
    if (this.isDestroyed) return [];
    const inputList = Array.isArray(files) ? files : [files];
    const createdIds = [];

    let currentActiveCount = this.items.filter(
      (i) => i.state !== 'cancelled' && i.state !== 'rejected'
    ).length;
    let currentActiveBytes = this.items
      .filter((i) => i.state !== 'cancelled' && i.state !== 'rejected')
      .reduce((sum, i) => sum + i.size, 0);

    for (const f of inputList) {
      const name = f.name || 'unnamed';
      const size = typeof f.size === 'number' ? f.size : (f.length || 0);
      const ext = name.includes('.') ? name.split('.').pop().toLowerCase() : '';

      const itemId = this.deps.uuid();
      const clientFileId = this.deps.uuid();
      createdIds.push(itemId);

      let validationError = null;

      if (this.profile.allowedExtensions?.length > 0 && !this.profile.allowedExtensions.includes(ext)) {
        validationError = 'unsupported_extension';
      } else if (size <= 0) {
        validationError = 'file_empty';
      } else if (size > this.profile.maxFileBytes) {
        validationError = 'file_too_large';
      } else if (currentActiveCount + 1 > this.profile.maxFiles) {
        validationError = 'max_files_exceeded';
      } else if (currentActiveBytes + size > this.profile.maxTotalBytes) {
        validationError = 'total_bytes_exceeded';
      }

      if (validationError) {
        this.items.push({
          id: itemId,
          clientFileId,
          file: f,
          name,
          size,
          state: 'rejected',
          phase: null,
          bytesSent: 0,
          attempt: 0,
          currentAttemptId: null,
          errorCode: validationError,
          serverId: null,
          previewStatus: null,
          previewUrl: null,
          thumbStatus: null,
          thumbUrl: null,
          inFlightXhr: null,
          sendTimer: null,
          awaitTimer: null,
          awaitStartedAt: null,
          retryAfterMs: null,
        });
      } else {
        currentActiveCount++;
        currentActiveBytes += size;
        this.items.push({
          id: itemId,
          clientFileId,
          file: f,
          name,
          size,
          state: 'queued',
          phase: null,
          bytesSent: 0,
          attempt: 0,
          currentAttemptId: null,
          errorCode: null,
          serverId: null,
          previewStatus: null,
          previewUrl: null,
          thumbStatus: null,
          thumbUrl: null,
          inFlightXhr: null,
          sendTimer: null,
          awaitTimer: null,
          awaitStartedAt: null,
          retryAfterMs: null,
        });
      }
    }

    this.notify();
    this.schedulePump();
    return createdIds;
  }

  remove(id) {
    const index = this.items.findIndex((i) => i.id === id);
    if (index === -1) return;
    const item = this.items[index];

    if (item.state === 'uploading' && item.inFlightXhr) {
      this.abortItemXhr(item);
      this.clearItemTimers(item);
    }

    if ((item.state === 'stored' || item.serverId) && this.sessionId) {
      this.sendIdempotentDelete(item.clientFileId).catch(() => {});
    }

    this.items.splice(index, 1);
    this.persistSessionOrder();
    this.notify();
    this.schedulePump();
  }

  cancel(id) {
    const item = this.items.find((i) => i.id === id);
    if (!item) return;

    if (item.state === 'cancelled') return;

    if (item.inFlightXhr) {
      this.abortItemXhr(item);
    }
    this.clearItemTimers(item);

    item.state = 'cancelled';
    item.phase = null;
    item.inFlightXhr = null;

    if (this.sessionId) {
      this.sendIdempotentDelete(item.clientFileId).catch(() => {});
    }

    this.persistSessionOrder();
    this.notify();
    this.schedulePump();
  }

  markSessionConsumed() {
    this.sessionConsumed = true;
    this.sessionId = null;
    this.clearStorage();
  }

  cancelAll() {
    this.generation++;

    for (const item of this.items) {
      if (item.inFlightXhr) {
        this.abortItemXhr(item);
      }
      this.clearItemTimers(item);
      item.state = 'cancelled';
      item.phase = null;
      item.inFlightXhr = null;
    }

    if (this.sessionId && !this.sessionConsumed) {
      const sid = this.sessionId;
      this.sessionId = null;
      this.sendDeleteSession(sid).catch(() => {});
    } else {
      this.sessionId = null;
    }

    this.items = [];
    this.sessionConsumed = false;
    this.sessionFailed = false;
    this.sessionError = null;
    this.sessionRetryCount = 0;
    if (this.sessionRetryTimer) {
      this.deps.clearTimeout(this.sessionRetryTimer);
      this.sessionRetryTimer = null;
    }
    this.activeSessionPromise = null;
    this.activeManifestPromise = null;

    this.stopThumbnailPolling();
    this.clearStorage();
    this.notify();
  }

  reorder(ids) {
    if (!Array.isArray(ids)) return;
    const itemMap = new Map(this.items.map((i) => [i.id, i]));
    const nextList = [];

    for (const id of ids) {
      if (itemMap.has(id)) {
        nextList.push(itemMap.get(id));
        itemMap.delete(id);
      }
    }
    for (const rem of itemMap.values()) {
      nextList.push(rem);
    }

    this.items = nextList;
    this.persistSessionOrder();
    this.notify();
  }

  retry(id) {
    const item = this.items.find((i) => i.id === id);
    if (!item) return;

    if (item.state === 'failed_retryable' || item.state === 'cancelled') {
      item.state = 'queued';
      item.phase = null;
      item.errorCode = null;
      item.bytesSent = 0;
      this.notify();
      this.schedulePump();
    }
  }

  retryFailed() {
    if (this.sessionFailed) {
      this.retrySession();
      return;
    }
    let touched = false;
    for (const item of this.items) {
      if (item.state === 'failed_retryable') {
        item.state = 'queued';
        item.phase = null;
        item.errorCode = null;
        item.bytesSent = 0;
        touched = true;
      }
    }
    if (touched) {
      this.notify();
      this.schedulePump();
    }
  }

  retrySession() {
    this.sessionFailed = false;
    this.sessionRetryCount = 0;
    this.sessionError = null;
    this.csrfRefreshedForSession = false;
    if (this.sessionRetryTimer) {
      this.deps.clearTimeout(this.sessionRetryTimer);
      this.sessionRetryTimer = null;
    }
    this.notify();
    this.schedulePump();
  }


  setOnline(online) {
    const next = Boolean(online);
    if (this.isOnline === next) return;
    this.isOnline = next;

    if (this.isOnline) {
      for (const item of this.items) {
        if (item.state === 'uploading') {
          this.reconcile(item, item.currentAttemptId).catch(() => {});
        }
      }
      this.schedulePump();
    }
    this.notify();
  }

  getCommitPayload() {
    const hasUnfinished = this.items.some(
      (i) => i.state === 'queued' || i.state === 'uploading'
    );
    if (hasUnfinished) {
      throw new Error('Cannot commit while uploads are queued or uploading.');
    }

    const storedItems = this.items.filter((i) => i.state === 'stored');
    const orderedFileIds = storedItems
      .map((i) => i.serverId)
      .filter((id) => Boolean(id));

    return {
      sessionId: this.sessionId,
      orderedFileIds,
    };
  }

  destroy() {
    this.isDestroyed = true;
    for (const item of this.items) {
      if (item.inFlightXhr) {
        this.abortItemXhr(item);
      }
      this.clearItemTimers(item);
    }
    this.stopThumbnailPolling();
    this.subscribers.clear();
    this.eventListeners.clear();
  }

  // --- Session Recovery & Resuming ---
  async recoverSession() {
    this.sessionId = null;
    this.activeSessionPromise = null;
    this.activeManifestPromise = null;
    this.sessionFailed = false;
    this.sessionError = null;
    this.csrfRefreshedForSession = false;

    for (const item of this.items) {
      if (item.state !== 'cancelled') {
        item.state = 'queued';
        item.phase = null;
        item.bytesSent = 0;
        item.serverId = null;
        item.thumbStatus = null;
        item.thumbUrl = null;
        item.errorCode = null;
        item.attempt = 0;
        item.csrfRefreshed = false;
      }
    }

    this.notify();
    this.schedulePump();
  }

  async resume() {
    if (!this.deps.storage) return false;
    const key = `uploads_session_${this.tool}`;
    let saved = null;
    try {
      const raw = this.deps.storage.getItem(key);
      if (raw) saved = JSON.parse(raw);
    } catch (e) {
      return false;
    }

    if (!saved || !saved.sessionId) return false;

    const gen = this.generation;

    try {
      const res = await this.deps.fetch(`${this.baseUrl}/sessions/${saved.sessionId}`, {
        method: 'GET',
        headers: { Accept: 'application/json' },
      });

      if (!res.ok) {
        this.deps.storage.removeItem(key);
        return false;
      }

      const manifest = await res.json();
      if (!manifest || manifest.status !== 'open') {
        this.deps.storage.removeItem(key);
        return false;
      }

      if (this.generation !== gen || this.isDestroyed) {
        return false;
      }

      this.sessionId = manifest.id;
      if (manifest.limits) {
        if (typeof manifest.limits.max_files === 'number') {
          this.profile.maxFiles = manifest.limits.max_files;
        }
        if (typeof manifest.limits.max_total_bytes === 'number') {
          this.profile.maxTotalBytes = manifest.limits.max_total_bytes;
        }
        if (typeof manifest.limits.max_file_bytes === 'number') {
          this.profile.maxFileBytes = manifest.limits.max_file_bytes;
        }
        if (typeof manifest.limits.thumbnail_poll_timeout_seconds === 'number') {
          this.pollTimeoutSeconds = manifest.limits.thumbnail_poll_timeout_seconds;
        }
        if (typeof manifest.limits.preview_poll_timeout_seconds === 'number') {
          this.pollTimeoutSeconds = manifest.limits.preview_poll_timeout_seconds;
        }
        if (typeof manifest.limits.thumbnails_enabled === 'boolean') {
          this.profile.thumbnailsEnabled = manifest.limits.thumbnails_enabled;
          this.profile.previewsEnabled = manifest.limits.thumbnails_enabled;
        }
        if (typeof manifest.limits.previews_enabled === 'boolean') {
          this.profile.previewsEnabled = manifest.limits.previews_enabled;
          this.profile.thumbnailsEnabled = manifest.limits.previews_enabled;
        }
      }
      const serverFiles = Array.isArray(manifest.files) ? manifest.files : [];
      const serverFileMap = new Map(serverFiles.map((f) => [f.client_file_id, f]));

      const restoredItems = [];
      const orderedIds = Array.isArray(saved.order) ? saved.order : [];

      for (const clientFid of orderedIds) {
        const sf = serverFileMap.get(clientFid);
        if (sf) {
          restoredItems.push({
            id: this.deps.uuid(),
            clientFileId: sf.client_file_id,
            file: null,
            name: sf.original_name || 'unnamed',
            size: typeof sf.size === 'number' ? sf.size : (sf.stored_size || sf.declared_size || 0),
            state: sf.status === 'stored' ? 'stored' : (sf.status === 'rejected' ? 'rejected' : 'failed_retryable'),
            phase: null,
            bytesSent: sf.status === 'stored' ? sf.size || sf.stored_size || 0 : 0,
            attempt: 1,
            currentAttemptId: null,
            errorCode: sf.error_code || null,
            serverId: sf.id,
            previewStatus: sf.preview_status || sf.thumb_status || null,
            previewUrl: sf.preview_url || sf.thumb_url || null,
            thumbStatus: sf.thumb_status || sf.preview_status || null,
            thumbUrl: sf.thumb_url || sf.preview_url || null,
            inFlightXhr: null,
            sendTimer: null,
            awaitTimer: null,
            awaitStartedAt: null,
            retryAfterMs: null,
          });
          serverFileMap.delete(clientFid);
        }
      }

      for (const sf of serverFileMap.values()) {
        restoredItems.push({
          id: this.deps.uuid(),
          clientFileId: sf.client_file_id,
          file: null,
          name: sf.original_name || 'unnamed',
          size: typeof sf.size === 'number' ? sf.size : (sf.stored_size || sf.declared_size || 0),
          state: sf.status === 'stored' ? 'stored' : (sf.status === 'rejected' ? 'rejected' : 'failed_retryable'),
          phase: null,
          bytesSent: sf.status === 'stored' ? sf.size || sf.stored_size || 0 : 0,
          attempt: 1,
          currentAttemptId: null,
          errorCode: sf.error_code || null,
          serverId: sf.id,
          previewStatus: sf.preview_status || sf.thumb_status || null,
          previewUrl: sf.preview_url || sf.thumb_url || null,
          thumbStatus: sf.thumb_status || sf.preview_status || null,
          thumbUrl: sf.thumb_url || sf.preview_url || null,
          inFlightXhr: null,
          sendTimer: null,
          awaitTimer: null,
          awaitStartedAt: null,
          retryAfterMs: null,
        });
      }

      this.items = restoredItems;
      this.checkAndStartThumbnails();
      this.notify();
      return true;
    } catch (e) {
      return false;
    }
  }

  // --- Internal Pumping & Network ---
  schedulePump() {
    if (this.pumpScheduled || this.isDestroyed) return;
    this.pumpScheduled = true;
    this.deps.setTimeout(() => {
      this.pumpScheduled = false;
      this.pump().catch(() => {});
    }, 0);
  }

  async pump() {
    if (this.isPumping || this.isDestroyed || !this.isOnline) return;

    if (this.queuePausedUntil > this.deps.now()) {
      const wait = Math.max(10, this.queuePausedUntil - this.deps.now());
      this.deps.setTimeout(() => this.schedulePump(), wait);
      return;
    }

    this.isPumping = true;

    try {
      const inFlight = this.items.filter((i) => i.state === 'uploading').length;
      let availableSlots = this.concurrency - inFlight;
      if (availableSlots <= 0) return;

      const queuedItems = this.items.filter((i) => i.state === 'queued');
      if (queuedItems.length === 0) return;

      if (!this.sessionId) {
        if (this.sessionFailed || this.sessionRetryTimer) return;
        const created = await this.ensureSession();
        if (!created) return;
      }

      for (const item of queuedItems) {
        if (availableSlots <= 0) break;
        if (item.state !== 'queued') continue;

        availableSlots--;
        this.startUpload(item);
      }
    } finally {
      this.isPumping = false;
    }
  }

  async ensureSession() {
    if (this.sessionId) return true;
    if (this.sessionFailed || this.sessionRetryTimer || this.isDestroyed) return false;
    if (this.activeSessionPromise) return this.activeSessionPromise;

    const gen = this.generation;

    this.activeSessionPromise = (async () => {
      try {
        const csrf = typeof this.deps.getCsrf === 'function' ? this.deps.getCsrf() : null;
        const headers = {
          'Content-Type': 'application/json',
          Accept: 'application/json',
        };
        if (csrf) headers['X-XSRF-TOKEN'] = csrf;

        let authToken = null;
        if (typeof this.deps.getAuthToken === 'function') {
          try {
            authToken = await this.deps.getAuthToken();
          } catch (_) {}
        }
        if (authToken) {
          headers['Authorization'] = `Bearer ${authToken}`;
        }

        let res;
        try {
          res = await this.deps.fetch(`${this.baseUrl}/sessions`, {
            method: 'POST',
            headers,
            body: JSON.stringify({ tool: this.tool }),
          });
        } catch (netErr) {
          if (this.generation !== gen || this.isDestroyed) return false;
          return this.handleSessionFailure({
            status: 0,
            errorCode: 'network_error',
            message: netErr?.message || 'Network error during session creation',
          });
        }

        if (this.generation !== gen || this.isDestroyed) {
          return false;
        }

        if (res.status === 419) {
          if (!this.csrfRefreshedForSession && typeof this.deps.refreshCsrf === 'function') {
            this.csrfRefreshedForSession = true;
            try {
              const freshToken = await this.deps.refreshCsrf();
              if (this.generation !== gen || this.isDestroyed) return false;
              const newCsrf = (typeof freshToken === 'string' && freshToken.trim().length > 0)
                ? freshToken.trim()
                : (typeof this.deps.getCsrf === 'function' ? this.deps.getCsrf() : null);

              if (!newCsrf) {
                throw new Error('CSRF refresh yielded empty token');
              }
              headers['X-XSRF-TOKEN'] = newCsrf;
              res = await this.deps.fetch(`${this.baseUrl}/sessions`, {
                method: 'POST',
                headers,
                body: JSON.stringify({ tool: this.tool }),
              });
            } catch (_) {
              if (this.generation !== gen || this.isDestroyed) return false;
              return this.enterSessionFailed({
                status: 419,
                errorCode: 'csrf_mismatch',
                message: 'CSRF token refresh failed for session creation.',
              });
            }
          } else {
            if (this.generation !== gen || this.isDestroyed) return false;
            return this.enterSessionFailed({
              status: 419,
              errorCode: 'csrf_mismatch',
              message: 'CSRF token mismatch on session creation.',
            });
          }
        }

        if (this.generation !== gen || this.isDestroyed) {
          return false;
        }

        if (res.status === 429) {
          let retryAfter = 1;
          const retryHeader = typeof res.headers?.get === 'function' ? res.headers.get('Retry-After') : res.headers?.['Retry-After'];
          if (retryHeader) {
            const parsed = parseInt(retryHeader, 10);
            if (!isNaN(parsed) && parsed > 0) retryAfter = parsed;
          }
          this.sessionRetryTimer = this.deps.setTimeout(() => {
            this.sessionRetryTimer = null;
            if (this.generation === gen && !this.isDestroyed) {
              this.pump();
            }
          }, retryAfter * 1000);
          return false;
        }

        if (res.status === 401 || res.status === 403 || res.status === 404) {
          if (this.generation !== gen || this.isDestroyed) return false;
          let payload;
          try {
            payload = await res.json();
          } catch (_) {}
          if (this.generation !== gen || this.isDestroyed) return false;
          return this.enterSessionFailed({
            status: res.status,
            errorCode: payload?.error_code || (res.status === 404 ? 'session_not_found' : 'unauthorized'),
            message: payload?.message || `Session creation failed with HTTP ${res.status}`,
          });
        }

        if (res.status >= 400 && res.status < 500) {
          if (this.generation !== gen || this.isDestroyed) return false;
          let payload;
          try {
            payload = await res.json();
          } catch (_) {}
          if (this.generation !== gen || this.isDestroyed) return false;
          const errCode = payload?.error_code || 'invalid_request';
          for (const item of this.items) {
            if (item.state === 'queued') {
              item.state = 'rejected';
              item.errorCode = errCode;
            }
          }
          this.notify();
          return false;
        }

        if (!res.ok || res.status >= 500) {
          if (this.generation !== gen || this.isDestroyed) return false;
          let payload;
          try {
            payload = await res.json();
          } catch (_) {}
          if (this.generation !== gen || this.isDestroyed) return false;
          return this.handleSessionFailure({
            status: res.status,
            errorCode: payload?.error_code || 'server_error',
            message: payload?.message || `Server error ${res.status}`,
          });
        }

        let data;
        try {
          data = await res.json();
        } catch (_) {
          if (this.generation !== gen || this.isDestroyed) return false;
          return this.handleSessionFailure({
            status: res.status || 500,
            errorCode: 'invalid_json',
            message: 'Invalid JSON response from session creation',
          });
        }

        if (this.generation !== gen || this.isDestroyed) {
          return false;
        }

        this.sessionId = data.id;
        this.sessionFailed = false;
        this.sessionRetryCount = 0;
        this.sessionError = null;

        if (data.limits) {
          if (typeof data.limits.max_files === 'number') {
            this.profile.maxFiles = data.limits.max_files;
          }
          if (typeof data.limits.max_total_bytes === 'number') {
            this.profile.maxTotalBytes = data.limits.max_total_bytes;
          }
          if (typeof data.limits.max_file_bytes === 'number') {
            this.profile.maxFileBytes = data.limits.max_file_bytes;
          }
          if (typeof data.limits.thumbnail_poll_timeout_seconds === 'number') {
            this.pollTimeoutSeconds = data.limits.thumbnail_poll_timeout_seconds;
          }
          if (typeof data.limits.preview_poll_timeout_seconds === 'number') {
            this.pollTimeoutSeconds = data.limits.preview_poll_timeout_seconds;
          }
          if (typeof data.limits.thumbnails_enabled === 'boolean') {
            this.profile.thumbnailsEnabled = data.limits.thumbnails_enabled;
            this.profile.previewsEnabled = data.limits.thumbnails_enabled;
          }
          if (typeof data.limits.previews_enabled === 'boolean') {
            this.profile.previewsEnabled = data.limits.previews_enabled;
            this.profile.thumbnailsEnabled = data.limits.previews_enabled;
          }
        }

        this.persistSessionOrder();
        this.notify();
        return true;
      } finally {
        this.activeSessionPromise = null;
      }
    })();

    return this.activeSessionPromise;
  }

  handleSessionFailure({ status, errorCode, message }) {
    if (this.sessionRetryCount >= 3) {
      return this.enterSessionFailed({ status, errorCode, message });
    }

    const baseDelay = 1000 * Math.pow(2, this.sessionRetryCount);
    this.sessionRetryCount++;
    const randomVal = typeof this.deps.random === 'function' ? this.deps.random() : Math.random();
    const jitter = 1 + (randomVal * 0.5 - 0.25);
    const delay = Math.max(50, Math.round(baseDelay * jitter));

    this.sessionRetryTimer = this.deps.setTimeout(() => {
      this.sessionRetryTimer = null;
      this.pump();
    }, delay);

    return false;
  }

  enterSessionFailed({ status, errorCode, message }) {
    if (this.sessionFailed) {
      return false;
    }
    this.sessionFailed = true;
    this.sessionError = { status, errorCode, message };
    if (this.sessionRetryTimer) {
      this.deps.clearTimeout(this.sessionRetryTimer);
      this.sessionRetryTimer = null;
    }
    this.emit('session_error', { status, errorCode, message });
    this.notify();
    return false;
  }


  async startUpload(item) {
    if (item.state !== 'queued' || this.isDestroyed || !this.sessionId) return;
    const gen = this.generation;

    item.state = 'uploading';
    item.phase = 'sending';
    item.attempt++;
    this.stats.putAttempts++;
    item.bytesSent = 0;
    const attemptId = this.deps.uuid();
    item.currentAttemptId = attemptId;
    this.notify();

    let authToken = null;
    if (typeof this.deps.getAuthToken === 'function') {
      try {
        authToken = await this.deps.getAuthToken();
      } catch (_) {}
    }

    if (this.generation !== gen || item.currentAttemptId !== attemptId || item.state !== 'uploading' || this.isDestroyed) {
      return;
    }

    const xhr = this.deps.xhrFactory();
    item.inFlightXhr = xhr;

    const url = `${this.baseUrl}/sessions/${this.sessionId}/files/${item.clientFileId}`;
    xhr.open('PUT', url, true);

    xhr.setRequestHeader('Content-Type', 'application/octet-stream');
    xhr.setRequestHeader('X-File-Name', encodeURIComponent(item.name));
    xhr.setRequestHeader('X-Upload-Attempt', String(item.attempt));

    const csrf = this.deps.getCsrf();
    if (csrf) {
      xhr.setRequestHeader('X-XSRF-TOKEN', csrf);
    }
    if (authToken) {
      xhr.setRequestHeader('Authorization', `Bearer ${authToken}`);
    }

    const resetSendTimer = () => {
      this.clearItemTimer(item, 'sendTimer');
      item.sendTimer = this.deps.setTimeout(() => {
        if (this.generation === gen && item.currentAttemptId === attemptId && item.state === 'uploading' && item.phase === 'sending') {
          this.stats.sendStalls++;
          this.stats.stallReconciles++;
          this.reconcile(item, attemptId).catch(() => {});
        }
      }, this.sendStallMs);
    };

    const startAwaitTimer = () => {
      this.clearItemTimer(item, 'awaitTimer');
      item.awaitStartedAt = this.deps.now();
      item.awaitTimer = this.deps.setTimeout(() => {
        if (this.generation === gen && item.currentAttemptId === attemptId && item.state === 'uploading' && item.phase === 'awaiting_response') {
          this.stats.awaitTimeouts++;
          this.stats.stallReconciles++;
          this.reconcile(item, attemptId).catch(() => {});
        }
      }, this.responseWaitMs);
    };

    resetSendTimer();

    if (xhr.upload) {
      xhr.upload.onprogress = (event) => {
        if (this.generation !== gen || item.currentAttemptId !== attemptId || item.state !== 'uploading') return;
        item.bytesSent = event.loaded;
        if (event.lengthComputable && event.loaded >= event.total && event.total > 0 && item.phase !== 'awaiting_response') {
          item.phase = 'awaiting_response';
          this.clearItemTimer(item, 'sendTimer');
          startAwaitTimer();
        } else if (item.phase === 'sending') {
          resetSendTimer();
        }
        this.notify();
      };

      xhr.upload.onload = () => {
        if (this.generation !== gen || item.currentAttemptId !== attemptId || item.state !== 'uploading') return;
        if (item.phase !== 'awaiting_response') {
          item.phase = 'awaiting_response';
          this.clearItemTimer(item, 'sendTimer');
          startAwaitTimer();
          this.notify();
        }
      };
    }

    xhr.onload = () => {
      if (this.generation !== gen || item.currentAttemptId !== attemptId) return;
      if (item.state === 'stored') return;
      if (item.state === 'cancelled') {
        this.sendIdempotentDelete(item.clientFileId).catch(() => {});
        return;
      }

      this.clearItemTimers(item);
      item.inFlightXhr = null;

      const status = xhr.status;
      if (status === 0) {
        this.reconcile(item, attemptId, true);
        return;
      }

      let body = null;
      try {
        body = JSON.parse(xhr.responseText || '{}');
      } catch (e) {
        body = {};
      }

      if (status === 200) {
        item.state = 'stored';
        item.phase = null;
        item.bytesSent = item.size;
        item.serverId = body.id || null;
        const pStatus = body.preview_status || body.thumb_status || ((this.profile.previewsEnabled || this.profile.thumbnailsEnabled) ? 'pending' : null);
        const pUrl = body.preview_url || body.thumb_url || null;
        item.previewStatus = pStatus;
        item.previewUrl = pUrl;
        item.thumbStatus = pStatus;
        item.thumbUrl = pUrl;
        this.persistSessionOrder();
        this.checkAndStartThumbnails();
        this.notify();
        this.schedulePump();
      } else if (status === 409) {
        const errorCode = body.error_code;
        if (errorCode === 'client_file_id_conflict') {
          item.state = 'rejected';
          item.phase = null;
          item.errorCode = 'client_file_id_conflict';
          this.notify();
          this.schedulePump();
        } else if (errorCode === 'upload_in_progress') {
          const retryHeader = xhr.getResponseHeader?.('Retry-After');
          const baseSec = retryHeader && !isNaN(Number(retryHeader)) ? Number(retryHeader) : 2;
          const jitter = (this.deps.random() * 0.5 + 0.75) * (baseSec * 1000);
          this.deps.setTimeout(() => {
            if (item.currentAttemptId === attemptId) {
              this.reconcile(item, attemptId).catch(() => {});
            }
          }, jitter);
        } else if (errorCode === 'reservation_lost') {
          this.reconcile(item, attemptId).catch(() => {});
        } else {
          this.reconcile(item, attemptId).catch(() => {});
        }
      } else if (status === 413) {
        item.state = 'rejected';
        item.phase = null;
        item.errorCode = 'file_too_large';
        this.notify();
        this.schedulePump();
      } else if (status === 419) {
        if (!item.csrfRefreshed && typeof this.deps.refreshCsrf === 'function') {
          item.csrfRefreshed = true;
          this.deps
            .refreshCsrf()
            .then((freshToken) => {
              const token = (typeof freshToken === 'string' && freshToken.trim().length > 0)
                ? freshToken.trim()
                : (typeof this.deps.getCsrf === 'function' ? this.deps.getCsrf() : null);

              if (!token) {
                throw new Error('CSRF refresh yielded empty token');
              }
              item.state = 'queued';
              item.phase = null;
              this.schedulePump();
            })
            .catch(() => {
              item.state = 'failed_retryable';
              item.errorCode = 'csrf_failed';
              this.notify();
              this.schedulePump();
            });
        } else {
          item.state = 'failed_retryable';
          item.errorCode = 'csrf_failed';
          this.notify();
          this.schedulePump();
        }
      } else if (status === 422) {
        item.state = 'rejected';
        item.phase = null;
        item.errorCode = body.error_code || 'unprocessable_entity';
        this.notify();
        this.schedulePump();
      } else if (status === 429) {
        const retryHeader = xhr.getResponseHeader?.('Retry-After');
        const waitSec = retryHeader && !isNaN(Number(retryHeader)) ? Number(retryHeader) : 5;
        this.queuePausedUntil = this.deps.now() + waitSec * 1000 + this.deps.random() * 500;
        item.state = 'queued';
        item.phase = null;
        item.attempt = Math.max(0, item.attempt - 1); // Do not count 429 toward attempt limit
        this.deps.setTimeout(() => this.schedulePump(), waitSec * 1000 + 100);
        this.notify();
      } else if (status === 401) {
        this.clearItemTimers(item);
        item.inFlightXhr = null;
        item.state = 'rejected';
        item.phase = null;
        item.errorCode = 'unauthorized';
        this.enterSessionFailed({
          status: 401,
          errorCode: 'unauthorized',
          message: body.message || 'Your sign-in session is invalid or expired. Please sign in again.',
        });
        this.notify();
      } else if (status === 404 || status === 410) {
        this.clearItemTimers(item);
        item.inFlightXhr = null;
        item.state = 'failed_retryable';
        item.errorCode = status === 410 ? 'session_expired' : 'session_invalid';
        this.emit('session_invalid', { status, message: body.message });
        this.notify();
      } else if (status >= 500) {
        this.reconcile(item, attemptId, true);
      } else {
        item.state = 'rejected';
        item.phase = null;
        item.errorCode = body.error_code || `http_${status}`;
        this.notify();
        this.schedulePump();
      }
    };

    xhr.onerror = () => {
      if (this.generation !== gen || item.currentAttemptId !== attemptId || item.state === 'stored') return;
      this.clearItemTimers(item);
      item.inFlightXhr = null;
      this.reconcile(item, attemptId, true);
    };

    xhr.ontimeout = () => {
      if (this.generation !== gen || item.currentAttemptId !== attemptId || item.state === 'stored') return;
      this.clearItemTimers(item);
      item.inFlightXhr = null;
      this.reconcile(item, attemptId, true);
    };

    xhr.onabort = () => {
      if (this.generation !== gen || item.currentAttemptId !== attemptId || item.state === 'stored') return;
      this.clearItemTimers(item);
      item.inFlightXhr = null;
    };

    xhr.send(item.file);
    this.notify();
  }

  async reconcile(item, attemptId, networkFailed = false) {
    const gen = this.generation;
    if (this.generation !== gen || item.state === 'stored' || (item.currentAttemptId !== attemptId && item.state !== 'uploading')) return;

    this.stats.reconcileRequests++;

    let manifest = null;
    try {
      manifest = await this.fetchManifestWithRetries();
    } catch (e) {
      manifest = null;
    }

    if (this.generation !== gen || item.state === 'stored' || (item.currentAttemptId !== attemptId && item.state !== 'uploading')) return;

    if (!manifest || !Array.isArray(manifest.files)) {
      if (networkFailed) {
        this.retryWithBackoff(item);
      } else {
        item.state = 'failed_retryable';
        item.errorCode = 'manifest_unreachable';
        if (item.inFlightXhr) {
          this.abortItemXhr(item);
        }
        this.clearItemTimers(item);
        this.notify();
        this.schedulePump();
      }
      return;
    }

    const serverFile = manifest.files.find((f) => f.client_file_id === item.clientFileId);

    if (serverFile && serverFile.status === 'stored') {
      if (item.inFlightXhr) {
        this.abortItemXhr(item);
      }
      this.clearItemTimers(item);

      item.state = 'stored';
      item.phase = null;
      item.bytesSent = item.size;
      item.serverId = serverFile.id;
      item.thumbStatus = serverFile.thumb_status || null;
      item.thumbUrl = serverFile.thumb_url || null;
      this.persistSessionOrder();
      this.checkAndStartThumbnails();
      this.notify();
      this.schedulePump();
      return;
    }

    if (serverFile && serverFile.status === 'rejected') {
      if (item.inFlightXhr) {
        this.abortItemXhr(item);
      }
      this.clearItemTimers(item);

      item.state = 'rejected';
      item.phase = null;
      item.errorCode = serverFile.error_code || 'rejected';
      this.notify();
      this.schedulePump();
      return;
    }

    if (serverFile && serverFile.status === 'uploading') {
      const elapsed = this.deps.now() - (item.awaitStartedAt || this.deps.now());
      if (elapsed < this.maxAwaitMs) {
        this.clearItemTimer(item, 'awaitTimer');
        item.awaitTimer = this.deps.setTimeout(() => {
          if (this.generation === gen && !this.isDestroyed && item.currentAttemptId === attemptId && item.state === 'uploading') {
            this.stats.awaitTimeouts++;
            this.stats.stallReconciles++;
            this.reconcile(item, attemptId).catch(() => {});
          }
        }, Math.min(this.responseWaitMs, this.maxAwaitMs - elapsed));
        return;
      }
    }

    // Absent or timed out: abort current XHR and retry
    if (item.inFlightXhr) {
      this.abortItemXhr(item);
    }
    this.clearItemTimers(item);

    this.retryWithBackoff(item);
  }

  retryWithBackoff(item) {
    if (item.attempt >= this.maxAttempts) {
      item.state = 'failed_retryable';
      item.phase = null;
      item.errorCode = 'max_attempts_exceeded';
      this.notify();
      this.schedulePump();
      return;
    }

    item.state = 'queued';
    item.phase = null;

    const baseDelay = Math.pow(2, item.attempt - 1) * 1000;
    const jitter = baseDelay * (0.75 + this.deps.random() * 0.5);

    this.deps.setTimeout(() => {
      this.schedulePump();
    }, jitter);

    this.notify();
  }

  async fetchManifestWithRetries() {
    if (this.activeManifestPromise) return this.activeManifestPromise;
    if (!this.sessionId) return null;

    this.activeManifestPromise = (async () => {
      let authToken = null;
      if (typeof this.deps.getAuthToken === 'function') {
        try {
          authToken = await this.deps.getAuthToken();
        } catch (_) {}
      }
      const headers = { Accept: 'application/json' };
      if (authToken) {
        headers['Authorization'] = `Bearer ${authToken}`;
      }

      for (let attempt = 0; attempt < 2; attempt++) {
        try {
          const res = await this.deps.fetch(`${this.baseUrl}/sessions/${this.sessionId}`, {
            method: 'GET',
            headers,
          });
          if (res.status === 404 || res.status === 410) {
            this.emit('session_invalid', { status: res.status });
            return null;
          }
          if (res.ok) {
            return await res.json();
          }
        } catch (err) {
          if (attempt === 0) {
            await new Promise((resolve) => this.deps.setTimeout(resolve, 500));
          }
        }
      }
      return null;
    })().finally(() => {
      this.activeManifestPromise = null;
    });

    return this.activeManifestPromise;
  }

  async sendIdempotentDelete(clientFileId) {
    if (!this.sessionId || !clientFileId) return;
    try {
      let authToken = null;
      if (typeof this.deps.getAuthToken === 'function') {
        try {
          authToken = await this.deps.getAuthToken();
        } catch (_) {}
      }
      const csrf = this.deps.getCsrf();
      const headers = { Accept: 'application/json' };
      if (csrf) headers['X-XSRF-TOKEN'] = csrf;
      if (authToken) headers['Authorization'] = `Bearer ${authToken}`;

      await this.deps.fetch(`${this.baseUrl}/sessions/${this.sessionId}/files/${clientFileId}`, {
        method: 'DELETE',
        headers,
      });
    } catch (e) {}
  }

  async sendDeleteSession(sessionId) {
    if (!sessionId) return;
    try {
      let authToken = null;
      if (typeof this.deps.getAuthToken === 'function') {
        try {
          authToken = await this.deps.getAuthToken();
        } catch (_) {}
      }
      const csrf = this.deps.getCsrf();
      const headers = { Accept: 'application/json' };
      if (csrf) headers['X-XSRF-TOKEN'] = csrf;
      if (authToken) headers['Authorization'] = `Bearer ${authToken}`;

      await this.deps.fetch(`${this.baseUrl}/sessions/${sessionId}`, {
        method: 'DELETE',
        headers,
      });
    } catch (e) {}
  }

  // --- Thumbnails & Previews Polling ---
  checkAndStartThumbnails() {
    if (!this.profile.thumbnailsEnabled && !this.profile.previewsEnabled) return;
    const hasPending = this.items.some(
      (i) => i.state === 'stored' && (i.previewStatus === 'pending' || i.thumbStatus === 'pending')
    );
    if (hasPending && !this.thumbPollTimer) {
      this.startThumbnailPolling();
    }
  }

  checkAndStartPreviews() {
    this.checkAndStartThumbnails();
  }

  startPreviewPolling() {
    this.startThumbnailPolling();
  }

  startThumbnailPolling() {
    if (this.thumbPollTimer || this.isDestroyed) return;
    this.lastThumbProgressAt = this.deps.now();

    const poll = async () => {
      if (this.isDestroyed) return;

      const manifest = await this.fetchManifestWithRetries().catch(() => null);
      if (this.isDestroyed) return;

      let anyPending = false;
      let progressMade = false;

      if (manifest && Array.isArray(manifest.files)) {
        const fileMap = new Map(manifest.files.map((f) => [f.client_file_id, f]));

        for (const item of this.items) {
          if (item.state === 'stored') {
            const sf = fileMap.get(item.clientFileId);
            if (sf) {
              const sfStatus = sf.preview_status || sf.thumb_status;
              const sfUrl = sf.preview_url || sf.thumb_url;

              if (
                ((item.previewStatus === 'pending' || item.thumbStatus === 'pending') &&
                  (sfStatus === 'ready' || sfStatus === 'failed')) ||
                (sfStatus === 'ready' && (!item.previewUrl || !item.thumbUrl)) ||
                (sfUrl && (!item.previewUrl || !item.thumbUrl))
              ) {
                item.previewStatus = sf.preview_status || sf.thumb_status || sfStatus;
                item.thumbStatus = sf.thumb_status || sf.preview_status || sfStatus;
                item.previewUrl = sf.preview_url || sf.thumb_url || null;
                item.thumbUrl = sf.thumb_url || sf.preview_url || null;
                progressMade = true;
              }
              if (item.previewStatus === 'pending' || item.thumbStatus === 'pending') {
                anyPending = true;
              }
            }
          }
        }
      }

      if (progressMade) {
        this.lastThumbProgressAt = this.deps.now();
        this.notify();
      }

      const elapsedWithoutProgress = this.deps.now() - (this.lastThumbProgressAt || this.deps.now());
      const timedOut = elapsedWithoutProgress >= this.pollTimeoutSeconds * 1000;

      if (!anyPending || timedOut) {
        this.stopThumbnailPolling();
        this.emit('thumbnails_idle');
        this.emit('previews_idle');
        return;
      }

      this.thumbPollTimer = this.deps.setTimeout(poll, this.pollIntervalMs);
    };

    this.thumbPollTimer = this.deps.setTimeout(poll, this.pollIntervalMs);
  }

  stopPreviewPolling() {
    this.stopThumbnailPolling();
  }

  stopThumbnailPolling() {
    if (this.thumbPollTimer) {
      this.deps.clearTimeout(this.thumbPollTimer);
      this.thumbPollTimer = null;
    }
  }

  // --- Helpers ---
  clearItemTimers(item) {
    this.clearItemTimer(item, 'sendTimer');
    this.clearItemTimer(item, 'awaitTimer');
  }

  clearItemTimer(item, timerProp) {
    if (item[timerProp]) {
      this.deps.clearTimeout(item[timerProp]);
      item[timerProp] = null;
    }
  }

  persistSessionOrder() {
    if (!this.deps.storage || !this.sessionId) return;
    try {
      const key = `uploads_session_${this.tool}`;
      const payload = {
        sessionId: this.sessionId,
        order: this.items.map((i) => i.clientFileId),
      };
      this.deps.storage.setItem(key, JSON.stringify(payload));
    } catch (e) {}
  }

  clearStorage() {
    if (!this.deps.storage) return;
    try {
      this.deps.storage.removeItem(`uploads_session_${this.tool}`);
    } catch (e) {}
  }
}
