import { UploadQueue } from './upload-queue.js';
import { LocalPreviewGenerator } from './local-preview.js';

function getCsrfToken() {
  const meta = document.querySelector('meta[name="csrf-token"]');
  if (meta && meta.getAttribute('content')) {
    return meta.getAttribute('content');
  }
  const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]*)/);
  return match ? decodeURIComponent(match[1]) : '';
}

async function refreshCsrfToken() {
  try {
    const res = await fetch('/csrf-token', {
      method: 'GET',
      credentials: 'same-origin',
      headers: {
        'Accept': 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
      },
    });
    if (!res.ok) {
      throw new Error(`CSRF refresh failed with status ${res.status}`);
    }
    const data = await res.json();
    const token = data.token || '';
    if (!token) {
      throw new Error('CSRF refresh yielded empty token');
    }
    const metaTag = document.querySelector('meta[name="csrf-token"]');
    if (metaTag) {
      metaTag.setAttribute('content', token);
    }
    return token;
  } catch (err) {
    console.warn('[UploadQueue] CSRF refresh failed:', err);
    throw err;
  }
}

export function registerApiUploader(Alpine) {
  Alpine.data('apiUploader', (config = {}) => ({
    tool: config.tool || 'heic_to_pdf',
    accept: config.accept || '.heic,.heif',
    maxFiles: config.maxFiles || 50,
    maxFileBytes: config.maxFileBytes || null,
    previews: config.previews || 'server',
    localPreviewGen: null,
    queue: null,
    items: [],
    aggregate: {
      bytesSent: 0,
      bytesTotal: 0,
      filesStored: 0,
      filesTotal: 0,
      filesFailed: 0,
      phase: 'idle',
    },
    isDragging: false,
    errorMessage: null,
    folderErrorMessage: null,
    sessionFailed: false,
    sessionErrorMessage: null,
    thumbnailsIdle: false,
    activePreview: null,
    activeFileName: '',
    activeFileSize: '',
    rafId: null,
    isConverting: false,
    pollingIntervalId: null,

    init() {
      const baseUrl = config.baseUrl || `${window.location.origin}/uploads`;
      const tool = this.tool;

      this.queue = new UploadQueue({
        baseUrl,
        tool,
        concurrency: config.concurrency || 2,
        deps: {
          xhrFactory: () => new XMLHttpRequest(),
          fetch: window.fetch.bind(window),
          uuid: () => (crypto.randomUUID ? crypto.randomUUID() : Math.random().toString(36).substring(2)),
          getCsrf: () => getCsrfToken(),
          refreshCsrf: () => refreshCsrfToken(),
          getAuthToken: async () => {
            try {
              if (window.clerk?.session) {
                const tokenPromise = typeof window.__getFreshClerkToken === 'function'
                  ? window.__getFreshClerkToken(window.clerk.session)
                  : window.clerk.session.getToken();
                const timeoutPromise = new Promise((resolve) => setTimeout(() => resolve(null), 3000));
                return await Promise.race([tokenPromise, timeoutPromise]);
              }
              return null;
            } catch {
              return null;
            }
          },
          storage: window.sessionStorage,
        },
      });

      // Expose queue and stats for test inspection and diagnostics
      window.__uploadQueue = this.queue;
      try {
        Object.defineProperty(window, '__queueStats', {
          get: () => this.queue.getStats(),
          configurable: true,
        });
      } catch (e) {}

      // Subscribe to UploadQueue state changes
      this.unsubscribe = this.queue.subscribe((snapshot) => {
        if (!snapshot || this.isConverting) return;
        const phaseChanged = !this.aggregate || snapshot.aggregate?.phase !== this.aggregate.phase;
        const countChanged = !this.items || snapshot.items?.length !== this.items.length;
        if (phaseChanged || countChanged) {
          if (this.rafId) {
            cancelAnimationFrame(this.rafId);
            this.rafId = null;
          }
          this.applySnapshot(snapshot);
        } else {
          if (!this.rafId) {
            this.rafId = requestAnimationFrame(() => {
              this.applySnapshot(snapshot);
              this.rafId = null;
            });
          }
        }
      });

      this.queue.on('session_invalid', () => {
        this.errorMessage = this.messages.session_invalid || 'Upload session has expired. Please refresh.';
      });

      this.queue.on('session_error', (err) => {
        this.sessionFailed = true;
        this.sessionErrorMessage =
          err?.message ||
          (err?.errorCode && this.messages[err.errorCode]) ||
          this.messages.session_error_desc ||
          'Failed to initialize upload session. Please check your connection and retry.';
      });

      this.queue.on('thumbnails_idle', () => {
        this.thumbnailsIdle = true;
      });

      this.queue.on('previews_idle', () => {
        this.thumbnailsIdle = true;
      });

      if (this.previews === 'local') {
        this.localPreviewGen = new LocalPreviewGenerator({
          concurrency: 2,
          resizeWidth: 320,
          quality: 0.75,
          onPreviewReady: (id, url) => {
            const item = this.items.find((i) => i.id === id || i.clientFileId === id);
            if (item) {
              item.previewUrl = url;
            }
          },
          onPreviewFailed: (id) => {
            const item = this.items.find((i) => i.id === id || i.clientFileId === id);
            if (item) {
              item.previewUrl = null;
            }
          },
        });
      }

      // Handle beforeunload: confirm only while uploading or finalizing
      window.addEventListener('beforeunload', (e) => {
        if (this.isUploading || this.aggregate.phase === 'finalizing') {
          e.preventDefault();
          e.returnValue = '';
          return '';
        }
      });

      // Handle online/offline
      window.addEventListener('online', () => this.queue.setOnline(true));
      window.addEventListener('offline', () => this.queue.setOnline(false));

      // Handle Livewire event api-uploader-reset
      window.addEventListener('api-uploader-reset', () => {
        this.cancelAll();
      });

      if (typeof this.$cleanup === 'function') {
        this.$cleanup(() => {
          this.destroy();
        });
      }

      // Resume polling if Livewire reports an in-progress processing job
      if (this.$wire && this.$wire.jobStatus === 'processing') {
        this.isConverting = true;
        this.startProcessingPoll();
      }

      // Resume session if stored in sessionStorage
      this.queue.resume().catch((err) => {
        console.warn('Queue resume caught', err);
      });
    },

    applySnapshot(snapshot) {
      if (!snapshot || this.isConverting) return;
      this.items = snapshot.items
        ? snapshot.items.filter((i) => i.state !== 'cancelled').map((i) => {
            const copy = { ...i };
            if (this.previews === 'local' && this.localPreviewGen) {
              const localUrl = this.localPreviewGen.getUrl(i.id);
              if (localUrl) {
                copy.previewUrl = localUrl;
              } else if (!this.localPreviewGen.urls.has(i.id)) {
                const file = this.queue ? this.queue.getItemFile(i.id) : null;
                if (file) {
                  this.localPreviewGen.enqueue({ id: i.id, file });
                }
              }
            }
            return copy;
          })
        : [];
      this.aggregate = snapshot.aggregate ? { ...snapshot.aggregate } : this.aggregate;
      if (this.queue && this.queue.sessionFailed) {
        this.sessionFailed = true;
      } else if (this.queue && this.queue.sessionId) {
        this.sessionFailed = false;
        this.sessionErrorMessage = null;
      }
    },

    get currentStep() {
      const wireStatus = this.$wire ? this.$wire.jobStatus : null;
      if (wireStatus === 'completed' || wireStatus === 'failed') {
        return 4;
      }
      if (this.isConverting || wireStatus === 'processing') {
        return 3;
      }
      if (this.items.length > 0 && this.aggregate.filesStored === this.items.length && !this.isUploading) {
        return 2;
      }
      return 1;
    },

    get stepProgressWidth() {
      const step = this.currentStep;
      if (step === 1) return '10%';
      if (step === 2) return '38%';
      if (step === 3) return '72%';
      if (step === 4) return 'calc(100% - 3rem)';
      return '10%';
    },

    get isUploading() {
      if (this.sessionFailed) return false;
      return (
        this.aggregate.phase === 'uploading' ||
        this.aggregate.phase === 'finalizing' ||
        this.items.some((i) => i.state === 'uploading' || (i.state === 'queued' && !this.sessionFailed))
      );
    },


    get canConvert() {
      return !this.isUploading && !this.isConverting && this.aggregate.filesStored > 0;
    },

    get convertDisabledReason() {
      if (this.isConverting) {
        return this.messages.processing || 'Processing your document...';
      }
      if (this.isUploading) {
        return this.messages.reason_uploading || 'Please wait until all uploads finish.';
      }
      if (this.items.length === 0) {
        return this.messages.reason_no_files || 'Select at least one file to convert.';
      }
      if (this.aggregate.filesStored === 0) {
        return this.messages.reason_no_stored || 'No valid files stored to convert.';
      }
      return '';
    },

    get overallPhaseText() {
      if (this.sessionFailed) {
        return '';
      }
      const phase = this.aggregate.phase;
      if (phase === 'finalizing') {
        return this.messages.finalizing || 'Finalizing...';
      }
      if (
        phase === 'done' ||
        (this.items.length > 0 && this.aggregate.filesStored === this.items.length)
      ) {
        return this.messages.uploaded || 'Uploaded';
      }
      if (this.isUploading) {
        const stored = this.aggregate.filesStored || 0;
        const total = this.aggregate.filesTotal || this.items.length;
        const template = this.messages.uploading_n_of_total || 'Uploading :current/:total';
        return template.replace(':current', stored).replace(':total', total);
      }
      return '';
    },

    get totalSizeFormatted() {
      const bytes = this.items.reduce((acc, i) => acc + (i.size || 0), 0);
      if (bytes >= 1024 * 1024) {
        return (bytes / (1024 * 1024)).toFixed(1) + ' MB';
      }
      return (bytes / 1024).toFixed(1) + ' KB';
    },

    get progressPercentage() {
      if (!this.aggregate.bytesTotal || this.aggregate.bytesTotal === 0) return 0;
      return Math.min(100, Math.round((this.aggregate.bytesSent / this.aggregate.bytesTotal) * 100));
    },

    pick(fileList) {
      this.folderErrorMessage = null;
      if (!fileList || fileList.length === 0) return;
      const files = Array.from(fileList);
      this.queue.add(files);
    },

    drop(event) {
      event.preventDefault();
      this.isDragging = false;
      this.folderErrorMessage = null;

      const dt = event.dataTransfer;
      if (!dt) return;

      const files = [];
      let hasFolder = false;

      if (dt.items && dt.items.length > 0) {
        for (let i = 0; i < dt.items.length; i++) {
          const item = dt.items[i];
          if (item.kind === 'file') {
            const entry = item.webkitGetAsEntry ? item.webkitGetAsEntry() : null;
            if (entry && entry.isDirectory) {
              hasFolder = true;
            } else {
              const file = item.getAsFile();
              if (file) files.push(file);
            }
          }
        }
      } else if (dt.files && dt.files.length > 0) {
        for (let i = 0; i < dt.files.length; i++) {
          const file = dt.files[i];
          if (!file.type && file.size % 4096 === 0 && !file.name.includes('.')) {
            hasFolder = true;
          } else {
            files.push(file);
          }
        }
      }

      if (hasFolder) {
        this.folderErrorMessage =
          this.messages.folders_not_supported ||
          'Folders are not supported. Please select individual files.';
      }

      if (files.length > 0) {
        this.queue.add(files);
      }
    },

    remove(id) {
      if (this.localPreviewGen) {
        this.localPreviewGen.revoke(id);
      }
      this.queue.remove(id);
    },

    retry(id) {
      this.queue.retry(id);
    },

    retryFailed() {
      if (this.sessionFailed) {
        this.retrySession();
        return;
      }
      this.queue.retryFailed();
    },

    retrySession() {
      this.sessionFailed = false;
      this.sessionErrorMessage = null;
      this.queue.retrySession();
    },

    async recoverSession() {
      this.errorMessage = null;
      this.sessionFailed = false;
      this.sessionErrorMessage = null;
      if (this.queue) {
        await this.queue.recoverSession();
      }
    },


    move(id, dir) {
      const index = this.items.findIndex((item) => item.clientFileId === id || item.id === id);
      if (index === -1) return;
      const newIndex = dir === 'up' || dir === -1 ? index - 1 : index + 1;
      if (newIndex < 0 || newIndex >= this.items.length) return;

      const newItems = [...this.items];
      const [moved] = newItems.splice(index, 1);
      newItems.splice(newIndex, 0, moved);

      const orderedIds = newItems.map((i) => i.id);
      this.queue.reorder(orderedIds);
    },

    reorderFiles(orderedIds) {
      this.queue.reorder(orderedIds);
    },

    cancelAll() {
      if (this.localPreviewGen) {
        this.localPreviewGen.destroy();
      }
      this.stopProcessingPoll();
      this.isConverting = false;
      if (this.queue) {
        this.queue.stopPreviewPolling();
        this.queue.stopThumbnailPolling();
        this.queue.cancelAll();
      }
      this.items = [];
      this.aggregate = {
        bytesSent: 0,
        bytesTotal: 0,
        filesStored: 0,
        filesTotal: 0,
        filesFailed: 0,
        phase: 'idle',
      };
      this.folderErrorMessage = null;
    },

    async convert() {
      if (!this.canConvert || this.isConverting) return;
      this.isConverting = true;
      if (this.queue) {
        this.queue.stopPreviewPolling();
        this.queue.stopThumbnailPolling();
      }
      try {
        const payload = this.queue.getCommitPayload();
        await this.$wire.commitApiUpload(payload.sessionId, payload.orderedFileIds);
        this.startProcessingPoll();
      } catch (err) {
        console.error('Commit failed', err);
        this.isConverting = false;
        this.stopProcessingPoll();
      }
    },

    startProcessingPoll() {
      this.stopProcessingPoll();
      this.scheduleNextPoll();
    },

    scheduleNextPoll() {
      if (!this.isConverting) return;
      this.pollTimeoutId = setTimeout(async () => {
        if (!this.isConverting) return;
        try {
          if (this.$wire) {
            await this.$wire.pollJobStatus();
            const status = this.$wire.jobStatus;
            if (status === 'completed' || status === 'failed') {
              this.stopProcessingPoll();
              this.isConverting = false;
              return;
            }
          }
        } catch (err) {
          console.warn('Poll status caught', err);
        }
        if (this.isConverting) {
          this.scheduleNextPoll();
        }
      }, 2500);
    },

    stopProcessingPoll() {
      if (this.pollTimeoutId) {
        clearTimeout(this.pollTimeoutId);
        this.pollTimeoutId = null;
      }
      if (this.pollingIntervalId) {
        clearInterval(this.pollingIntervalId);
        this.pollingIntervalId = null;
      }
    },

    destroy() {
      if (this.localPreviewGen) {
        this.localPreviewGen.destroy();
      }
      this.stopProcessingPoll();
      if (this.rafId) {
        cancelAnimationFrame(this.rafId);
        this.rafId = null;
      }
      if (this.unsubscribe) {
        this.unsubscribe();
        this.unsubscribe = null;
      }
      if (this.queue) {
        this.queue.stopPreviewPolling();
        this.queue.stopThumbnailPolling();
        this.queue.destroy();
      }
    },

    openPreview(url, name, size) {
      this.activePreview = url;
      this.activeFileName = name;
      this.activeFileSize = size;
    },

    closePreview() {
      this.activePreview = null;
    },

    getErrorMessage(errorCode) {
      if (!errorCode) return '';
      return this.messages[errorCode] || this.messages.network_error || errorCode;
    },

    messages: config.messages || {},
  }));
}
