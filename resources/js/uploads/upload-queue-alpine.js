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

export function formatBytes(bytes) {
    if (typeof bytes !== 'number' || isNaN(bytes) || bytes <= 0) return '0 B';
    const k = 1024;
    const sizes = ['B', 'KB', 'MB', 'GB', 'TB'];
    const i = Math.min(sizes.length - 1, Math.floor(Math.log(bytes) / Math.log(k)));
    return (bytes / Math.pow(k, i)).toFixed(i >= 2 ? 2 : 1) + ' ' + sizes[i];
}

let livewireHookRegistered = false;
function ensureLivewireRequestHook() {
    if (livewireHookRegistered) return;
    if (typeof window !== 'undefined' && window.Livewire && typeof window.Livewire.hook === 'function') {
        livewireHookRegistered = true;
        window.Livewire.hook('request', ({ fail }) => {
            fail(({ status, content, preventDefault }) => {
                if (typeof preventDefault === 'function') {
                    preventDefault();
                }
                window.dispatchEvent(new CustomEvent('livewire-request-failed', {
                    detail: { status, content }
                }));
            });
        });
    }
}

if (typeof window !== 'undefined') {
    if (window.Livewire) {
        ensureLivewireRequestHook();
    } else {
        document.addEventListener('livewire:init', ensureLivewireRequestHook, { once: true });
    }
}

export function registerApiUploader(Alpine) {
    Alpine.data('apiUploader', (config = {}) => ({
        tool: config.tool || 'heic_to_pdf',
        accept: config.accept || '.heic,.heif',
        maxFiles: config.maxFiles || 50,
        maxFileBytes: config.maxFileBytes || null,
        previews: config.previews || 'server',

        // Split PDF page previews
        uploadBaseUrl: null,
        pdfPages: [],
        pdfPageCount: 0,
        pdfPagesNextFrom: 1,
        pdfPagesHasMore: false,
        pdfPagesLoading: false,
        pdfPagesError: null,
        pdfPagesFailedFrom: null,
        pdfPagesItemId: null,
        pdfPagesFileId: null,
        pdfPagesSessionId: null,
        pdfPagesObserver: null,
        pdfPagesInFlight: new Set(),
        localRange: null,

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
        isCommitting: false,
        _isCancelling: false,
        pollingIntervalId: null,
        pollTimeoutId: null,
        pollGeneration: 0,
        handleBeforeUnload: null,
        handleOnline: null,
        handleOffline: null,
        handleApiUploaderReset: null,

        init() {
            ensureLivewireRequestHook();
            const baseUrl = config.baseUrl || `${window.location.origin}/uploads`;
            this.uploadBaseUrl = baseUrl.replace(/\/$/, '');

            const tool = this.tool;

            this.queue = new UploadQueue({
                baseUrl,
                tool,
                concurrency: config.concurrency || 2,

                deps: {
                    xhrFactory: () => new XMLHttpRequest(),
                    fetch: window.fetch.bind(window),

                    uuid: () => (
                        crypto.randomUUID
                            ? crypto.randomUUID()
                            : Math.random().toString(36).substring(2)
                    ),

                    getCsrf: () => getCsrfToken(),
                    refreshCsrf: () => refreshCsrfToken(),

                    getAuthToken: async () => {
                        try {
                            if (window.clerk?.session) {
                                const tokenPromise =
                                    typeof window.__getFreshClerkToken === 'function'
                                        ? window.__getFreshClerkToken(window.clerk.session)
                                        : window.clerk.session.getToken();

                                const timeoutPromise = new Promise((resolve) => {
                                    setTimeout(() => resolve(null), 3000);
                                });

                                return await Promise.race([
                                    tokenPromise,
                                    timeoutPromise,
                                ]);
                            }

                            return null;
                        } catch {
                            return null;
                        }
                    },

                    storage: window.sessionStorage,
                },
            });

            // Expose queue and stats for test inspection and diagnostics.
            window.__uploadQueue = this.queue;

            try {
                Object.defineProperty(window, '__queueStats', {
                    get: () => this.queue.getStats(),
                    configurable: true,
                });
            } catch (e) {}

            // Subscribe to UploadQueue state changes.
            this.unsubscribe = this.queue.subscribe((snapshot) => {
                if (!snapshot || this.isConverting) return;

                const phaseChanged =
                    !this.aggregate ||
                    snapshot.aggregate?.phase !== this.aggregate.phase;

                const countChanged =
                    !this.items ||
                    snapshot.items?.length !== this.items.length;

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
                this.errorMessage =
                    this.messages.session_invalid ||
                    'Upload session has expired. Please refresh.';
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
                        const item = this.items.find(
                            (i) => i.id === id || i.clientFileId === id
                        );

                        if (item) {
                            item.previewUrl = url;
                        }
                    },

                    onPreviewFailed: (id) => {
                        const item = this.items.find(
                            (i) => i.id === id || i.clientFileId === id
                        );

                        if (item) {
                            item.previewUrl = null;
                        }
                    },
                });
            }

            // Handle beforeunload: confirm only while uploading or finalizing.
            this.handleBeforeUnload = (e) => {
                if (this.isUploading || this.aggregate.phase === 'finalizing') {
                    e.preventDefault();
                    e.returnValue = '';
                    return '';
                }
            };

            // Handle online/offline.
            this.handleOnline = () => {
                if (this.queue) this.queue.setOnline(true);
            };
            this.handleOffline = () => {
                if (this.queue) this.queue.setOnline(false);
            };

            // Handle Livewire event api-uploader-reset.
            this.handleApiUploaderReset = () => {
                this.stopProcessingPoll();
                this.isConverting = false;
                this.isCommitting = false;
                this.cancelAll({ syncLivewire: false });
            };

            window.addEventListener('beforeunload', this.handleBeforeUnload);
            window.addEventListener('online', this.handleOnline);
            window.addEventListener('offline', this.handleOffline);
            window.addEventListener('api-uploader-reset', this.handleApiUploaderReset);

            if (typeof this.$watch === 'function') {
                this.$watch('$wire.jobStatus', (status) => {
                    if (status === 'completed' || status === 'failed' || status === 'empty' || status === 'idle') {
                        this.stopProcessingPoll();
                        this.isConverting = false;
                        this.isCommitting = false;
                    } else if (status === 'processing') {
                        this.isConverting = true;
                        this.isCommitting = false;
                    }
                });
            }

            if (typeof this.$cleanup === 'function') {
                this.$cleanup(() => {
                    this.destroy();
                });
            }

            // Resume polling if Livewire reports an in-progress processing job.
            if (this.$wire && this.$wire.jobStatus === 'processing') {
                this.isConverting = true;
                this.startProcessingPoll();
            }

            // Resume session if stored in sessionStorage.
            this.queue.resume().catch((err) => {
                console.warn('Queue resume caught', err);
            });
        },

        applySnapshot(snapshot) {
            if (!snapshot || this.isConverting) return;

            this.items = snapshot.items
                ? snapshot.items
                    .filter((i) => i.state !== 'cancelled')
                    .map((i) => {
                        const copy = { ...i };

                        if (this.previews === 'local' && this.localPreviewGen) {
                            const localUrl = this.localPreviewGen.getUrl(i.id);

                            if (localUrl) {
                                copy.previewUrl = localUrl;
                            } else if (!this.localPreviewGen.urls.has(i.id)) {
                                const file = this.queue
                                    ? this.queue.getItemFile(i.id)
                                    : null;

                                if (file) {
                                    this.localPreviewGen.enqueue({
                                        id: i.id,
                                        file,
                                    });
                                }
                            }
                        }

                        return copy;
                    })
                : [];

            this.aggregate = snapshot.aggregate
                ? { ...snapshot.aggregate }
                : this.aggregate;

            if (this.queue && this.queue.sessionFailed) {
                this.sessionFailed = true;
                this.sessionErrorMessage = this.queue.sessionError?.message || this.sessionErrorMessage;
            } else if (this.queue && !this.queue.sessionFailed) {
                this.sessionFailed = false;
                this.sessionErrorMessage = null;
            }
        },

        // ---------------------------------------------------------
        // Split PDF page preview management
        // ---------------------------------------------------------

        resetPdfPages() {
            if (this.pdfPagesObserver) {
                this.pdfPagesObserver.disconnect();
                this.pdfPagesObserver = null;
            }

            this.pdfPages = [];
            this.pdfPageCount = 0;
            this.pdfPagesNextFrom = 1;
            this.pdfPagesHasMore = false;
            this.pdfPagesLoading = false;
            this.pdfPagesError = null;
            this.pdfPagesFailedFrom = null;
            this.pdfPagesItemId = null;
            this.pdfPagesFileId = null;
            this.pdfPagesSessionId = null;
            this.pdfPagesInFlight?.clear();
            this.localRange = null;

            if (this.tool === 'split_pdf' && this.$wire && typeof this.$wire.pageCount !== 'undefined' && this.$wire.pageCount !== 0) {
                this.$wire.set('pageCount', 0);
            }
        },

        ensurePdfPages(item) {
            if (
                this.tool !== 'split_pdf' ||
                !item ||
                item.state !== 'stored'
            ) {
                return;
            }

            const sessionId = this.queue?.sessionId;
            const fileId = item.clientFileId || item.serverId || item.id;

            if (!sessionId || !fileId) {
                return;
            }

            if (
                this.pdfPagesItemId === item.id &&
                this.pdfPagesFileId === fileId &&
                this.pdfPagesSessionId === sessionId
            ) {
                return;
            }

            this.resetPdfPages();

            this.pdfPagesItemId = item.id;
            this.pdfPagesFileId = fileId;
            this.pdfPagesSessionId = sessionId;

            this.loadPdfPagesBatch(1);
        },

        async loadPdfPagesBatch(from = 1, retry = false) {
            if (
                this.tool !== 'split_pdf' ||
                !this.pdfPagesFileId ||
                !this.pdfPagesSessionId ||
                (from > 1 && !this.pdfPagesHasMore)
            ) {
                return;
            }

            const fileId = this.pdfPagesFileId;
            const sessionId = this.pdfPagesSessionId;
            const requestKey = `${sessionId}:${fileId}:${from}`;

            if (
                this.pdfPagesInFlight.has(requestKey) ||
                (!retry && this.pdfPagesFailedFrom === from)
            ) {
                return;
            }

            this.pdfPagesInFlight.add(requestKey);
            this.pdfPagesLoading = true;
            this.pdfPagesError = null;

            try {
                const url = new URL(
                    `${this.uploadBaseUrl}/sessions/${encodeURIComponent(sessionId)}` +
                    `/files/${encodeURIComponent(fileId)}/pages`,
                    window.location.origin
                );

                url.searchParams.set('from', String(from));
                url.searchParams.set('limit', '12');

                const headers = {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                };

                // Use the same Clerk bearer authentication as the upload queue.
                try {
                    if (window.clerk?.session) {
                        const tokenPromise =
                            typeof window.__getFreshClerkToken === 'function'
                                ? window.__getFreshClerkToken(window.clerk.session)
                                : window.clerk.session.getToken();

                        const token = await Promise.race([
                            tokenPromise,
                            new Promise((resolve) => {
                                setTimeout(() => resolve(null), 3000);
                            }),
                        ]);

                        if (token) {
                            headers.Authorization = `Bearer ${token}`;
                        }
                    }
                } catch (authError) {
                    console.warn('PDF preview auth token unavailable:', authError);
                }

                const response = await fetch(url.toString(), {
                    method: 'GET',
                    credentials: 'same-origin',
                    headers,
                });

                const data = await response.json().catch(() => ({}));

                // Ignore responses belonging to a file that has since been replaced.
                if (
                    fileId !== this.pdfPagesFileId ||
                    sessionId !== this.pdfPagesSessionId
                ) {
                    return;
                }

                if (!response.ok) {
                    throw new Error(
                        data.message ||
                        data.error ||
                        `Could not load PDF pages (${response.status}).`
                    );
                }

                this.pdfPageCount = Number(data.page_count || 0);

                if (
                    this.$wire &&
                    this.pdfPageCount > 0 &&
                    this.$wire.pageCount !== this.pdfPageCount
                ) {
                    this.$wire.set('pageCount', this.pdfPageCount);
                }

                // Merge by page number to preserve previously loaded pages.
                const pagesByNumber = new Map(
                    this.pdfPages.map((page) => [Number(page.page), page])
                );

                for (const page of (data.pages || [])) {
                    pagesByNumber.set(Number(page.page), page);
                }

                this.pdfPages = Array.from(pagesByNumber.values())
                    .sort((a, b) => Number(a.page) - Number(b.page));

                this.pdfPagesNextFrom = Number(
                    data.next_from || (from + (data.pages || []).length)
                );

                this.pdfPagesHasMore = Boolean(data.has_more);
                this.pdfPagesFailedFrom = null;
            } catch (error) {
                if (
                    fileId === this.pdfPagesFileId &&
                    sessionId === this.pdfPagesSessionId
                ) {
                    console.error('PDF page preview loading failed:', error);

                    this.pdfPagesFailedFrom = from;
                    this.pdfPagesError = error.message ||
                        'Failed to load PDF page previews.';
                }
            } finally {
                this.pdfPagesInFlight.delete(requestKey);
                this.pdfPagesLoading = this.pdfPagesInFlight.size > 0;

                if (
                    fileId === this.pdfPagesFileId &&
                    sessionId === this.pdfPagesSessionId
                ) {
                    this.$nextTick(() => this.observePdfPages());
                }
            }
        },

        observePdfPages() {
            if (this.pdfPagesObserver) {
                this.pdfPagesObserver.disconnect();
                this.pdfPagesObserver = null;
            }

            if (
                !this.pdfPagesHasMore ||
                this.pdfPagesLoading ||
                this.pdfPagesError ||
                this.pdfPages.length < 3 ||
                !('IntersectionObserver' in window)
            ) {
                return;
            }

            // Trigger when the third-last loaded page enters the viewport.
            const triggerIndex = this.pdfPages.length - 3;
            const triggerPage = Number(this.pdfPages[triggerIndex]?.page);

            if (!triggerPage) return;

            const target = document.querySelector(
                `[data-pdf-page="${triggerPage}"]`
            );

            if (!target) return;

            this.pdfPagesObserver = new IntersectionObserver((entries) => {
                if (!entries.some((entry) => entry.isIntersecting)) {
                    return;
                }

                this.pdfPagesObserver?.disconnect();
                this.pdfPagesObserver = null;

                this.loadPdfPagesBatch(this.pdfPagesNextFrom);
            }, {
                root: null,
                rootMargin: '0px',
                threshold: 0,
            });

            this.pdfPagesObserver.observe(target);
        },

        retryPdfPages() {
            if (this.pdfPagesFailedFrom === null) return;

            this.loadPdfPagesBatch(this.pdfPagesFailedFrom, true);
        },

        parseRangePages(rangeStr, maxPages = Infinity) {
            if (!rangeStr || typeof rangeStr !== 'string') return new Set();
            const pages = new Set();
            const parts = rangeStr.split(',');
            for (let part of parts) {
                part = part.trim();
                if (!part) continue;
                if (part.includes('-')) {
                    const m = part.match(/^(\d+)\s*-\s*(\d+)$/);
                    if (!m) continue;
                    const start = parseInt(m[1], 10);
                    const end = parseInt(m[2], 10);
                    if (start > 0 && end >= start) {
                        const limit = Math.min(end, maxPages);
                        for (let i = start; i <= limit; i++) {
                            pages.add(i);
                        }
                    }
                } else {
                    const single = parseInt(part, 10);
                    if (single > 0 && single <= maxPages) {
                        pages.add(single);
                    }
                }
            }
            return pages;
        },

        getPageGroup(pageNumber) {
            const map = this.$wire ? this.$wire.pageGroupMap : null;
            return map ? (map[pageNumber] || null) : null;
        },

        isPageIncluded(pageNumber) {
            const page = Number(pageNumber);
            const mode = this.$wire ? this.$wire.mode : 'range';

            if (mode === 'all' || mode === 'every_n') {
                return true;
            }

            // In range mode:
            // 1. If user typed a localRange, immediately reflect it client-side
            if (this.localRange !== null && this.localRange !== undefined) {
                const max = this.pdfPageCount || (this.$wire ? this.$wire.pageCount : Infinity) || Infinity;
                const included = this.parseRangePages(this.localRange, max);
                return included.has(page);
            }

            // 2. Check Livewire pageGroupMap if available
            const map = this.$wire ? this.$wire.pageGroupMap : null;
            if (map && typeof map === 'object' && Object.keys(map).length > 0) {
                return map[page] !== undefined && map[page] !== null;
            }

            // 3. Fallback to client-side parse of $wire.range
            const rangeStr = this.$wire ? (this.$wire.range || '') : '';
            const max = this.pdfPageCount || (this.$wire ? this.$wire.pageCount : Infinity) || Infinity;
            const included = this.parseRangePages(rangeStr, max);
            return included.has(page);
        },

        getPageBadge(pageNumber) {
            const g = this.getPageGroup(pageNumber);
            if (g && g.label) {
                return g.label;
            }
            if (this.isPageIncluded(pageNumber)) {
                return 'Selected';
            }
            return '-';
        },

        getPageColorClasses(pageNumber) {
            const included = this.isPageIncluded(pageNumber);
            if (included) {
                return 'border-purple-600 ring-2 ring-purple-600/20 bg-purple-50/20 shadow-xs';
            }
            return 'border-slate-200 hover:border-slate-300 bg-white hover:shadow-xs';
        },

        getPageBadgeClasses(pageNumber) {
            const g = this.getPageGroup(pageNumber);
            if (!g && !this.isPageIncluded(pageNumber)) {
                return 'text-slate-400 font-normal';
            }
            return 'bg-purple-100 text-purple-700 font-bold border border-purple-200/60';
        },

        getSelectedPagesCount() {
            const mode = this.$wire ? this.$wire.mode : 'range';
            const total = this.pdfPageCount || (this.$wire ? this.$wire.pageCount : 0) || 0;

            if (mode === 'all' || mode === 'every_n') {
                return total;
            }

            if (this.localRange !== null && this.localRange !== undefined) {
                const included = this.parseRangePages(this.localRange, total > 0 ? total : Infinity);
                return included.size;
            }

            const map = this.$wire ? this.$wire.pageGroupMap : null;
            if (map && typeof map === 'object' && Object.keys(map).length > 0) {
                return Object.keys(map).length;
            }

            const rangeStr = this.$wire ? (this.$wire.range || '') : '';
            const included = this.parseRangePages(rangeStr, total > 0 ? total : Infinity);
            return included.size;
        },

        getSubmitSummaryText() {
            if (this.localRange === null || this.localRange === undefined) {
                if (this.$wire && this.$wire.submitSummaryText) {
                    return this.$wire.submitSummaryText;
                }
            }
            const count = this.getSelectedPagesCount();
            if (count > 0) {
                return `Extract PDF from ${count} ${count === 1 ? 'page' : 'pages'}`;
            }
            return 'Split PDF';
        },

        togglePage(pageNumber) {
            this.localRange = null;
            if (this.$wire) {
                if (this.$wire.mode !== 'range') {
                    this.$wire.set('mode', 'range');
                }
                this.$wire.togglePage(pageNumber);
            }
        },

        // ---------------------------------------------------------
        // Existing uploader functionality
        // ---------------------------------------------------------

        get currentStep() {
            const wireStatus = this.$wire
                ? this.$wire.jobStatus
                : null;

            if (wireStatus === 'completed' || wireStatus === 'failed') {
                return 4;
            }

            if (this.isConverting || wireStatus === 'processing') {
                return 3;
            }

            if (
                this.items.length > 0 &&
                this.aggregate.filesStored === this.items.length &&
                !this.isUploading
            ) {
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
                this.items.some(
                    (i) =>
                        i.state === 'uploading' ||
                        (i.state === 'queued' && !this.sessionFailed)
                )
            );
        },

        get canConvert() {
            return (
                !this.isUploading &&
                !this.isConverting &&
                !this.isCommitting &&
                this.aggregate.filesStored > 0
            );
        },

        get convertDisabledReason() {
            if (this.isConverting) {
                return this.messages.processing || 'Processing your document...';
            }

            if (this.isCommitting) {
                return this.messages.committing || 'Submitting document for processing...';
            }

            if (this.isUploading) {
                return (
                    this.messages.reason_uploading ||
                    'Please wait until all uploads finish.'
                );
            }

            if (this.items.length === 0) {
                return (
                    this.messages.reason_no_files ||
                    'Select at least one file to convert.'
                );
            }

            if (this.aggregate.filesStored === 0) {
                return (
                    this.messages.reason_no_stored ||
                    'No valid files stored to convert.'
                );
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
                (
                    this.items.length > 0 &&
                    this.aggregate.filesStored === this.items.length
                )
            ) {
                return this.messages.uploaded || 'Uploaded';
            }

            if (this.isUploading) {
                const stored = this.aggregate.filesStored || 0;
                const total = this.aggregate.filesTotal || this.items.length;

                const template =
                    this.messages.uploading_n_of_total ||
                    'Uploading :current/:total';

                return template
                    .replace(':current', stored)
                    .replace(':total', total);
            }

            return '';
        },

        formatBytes(bytes) {
            return formatBytes(bytes);
        },

        get totalSizeFormatted() {
            const bytes = this.items.reduce(
                (acc, i) => acc + (i.size || 0),
                0
            );

            return this.formatBytes(bytes);
        },

        get progressPercentage() {
            if (!this.aggregate.bytesTotal || this.aggregate.bytesTotal === 0) {
                return 0;
            }

            return Math.min(
                100,
                Math.round(
                    (this.aggregate.bytesSent / this.aggregate.bytesTotal) * 100
                )
            );
        },

        pick(fileList) {
            this.folderErrorMessage = null;
            this.errorMessage = null;

            if (!fileList || fileList.length === 0) return;

            this.thumbnailsIdle = false;
            const files = Array.from(fileList);

            this.queue.add(files);
        },

        drop(event) {
            event.preventDefault();
            this.isDragging = false;
            this.folderErrorMessage = null;
            this.errorMessage = null;

            const dt = event.dataTransfer;

            if (!dt) return;

            const files = [];
            let hasFolder = false;

            if (dt.items && dt.items.length > 0) {
                for (let i = 0; i < dt.items.length; i++) {
                    const item = dt.items[i];

                    if (item.kind === 'file') {
                        const entry = item.webkitGetAsEntry
                            ? item.webkitGetAsEntry()
                            : null;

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

                    if (
                        !file.type &&
                        file.size % 4096 === 0 &&
                        !file.name.includes('.')
                    ) {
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
                this.thumbnailsIdle = false;
                this.queue.add(files);
            }
        },

        remove(id) {
            if (this.localPreviewGen) {
                this.localPreviewGen.revoke(id);
            }

            if (this.tool === 'split_pdf' && (id === this.pdfPagesItemId || id === this.pdfPagesFileId)) {
                this.resetPdfPages();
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
            const index = this.items.findIndex(
                (item) => item.clientFileId === id || item.id === id
            );

            if (index === -1) return;

            const newIndex =
                dir === 'up' || dir === -1
                    ? index - 1
                    : index + 1;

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

        cancelAll(options = {}) {
            if (this._isCancelling) return;
            this._isCancelling = true;

            try {
                if (this.tool === 'split_pdf') {
                    this.resetPdfPages();
                }

                this.thumbnailsIdle = false;

                if (this.localPreviewGen) {
                    this.localPreviewGen.destroy();
                }

                const hasRunningBackendJob = Boolean(this.$wire && this.$wire.jobStatus === 'processing');
                if (!hasRunningBackendJob) {
                    this.stopProcessingPoll();
                    this.isConverting = false;
                }

                this.isCommitting = false;

                if (this.queue) {
                    this.queue.stopPreviewPolling();
                    this.queue.stopThumbnailPolling();
                    this.queue.cancelAll();
                }

                this.items = [];
                this.activePreviewIndex = null;
                this.activePreview = null;
                this.activeFileName = '';
                this.activeFileSize = '';
                this.sessionFailed = false;
                this.sessionErrorMessage = null;
                this.errorMessage = null;
                this.folderErrorMessage = null;

                this.aggregate = {
                    bytesSent: 0,
                    bytesTotal: 0,
                    filesStored: 0,
                    filesTotal: 0,
                    filesFailed: 0,
                    phase: 'idle',
                };

                const syncLivewire = options?.syncLivewire !== false;
                const wireNeedsReset = this.$wire && this.$wire.jobStatus && this.$wire.jobStatus !== 'empty' && this.$wire.jobStatus !== 'idle';
                if (syncLivewire && !hasRunningBackendJob && wireNeedsReset && typeof this.$wire.resetWorkflow === 'function') {
                    try {
                        this.$wire.resetWorkflow();
                    } catch (_) {}
                }
            } finally {
                this._isCancelling = false;
            }
        },

        /**
         * Commit uploaded files and start processing.
         */
        async convert() {
            if (!this.canConvert || this.isConverting || this.isCommitting) return;

            this.errorMessage = null;
            this.isCommitting = true;

            if (this.queue) {
                this.queue.stopPreviewPolling();
                this.queue.stopThumbnailPolling();
            }

            if (this.tool === 'split_pdf') {
                this.resetPdfPages();
            }

            // 1. Proactive Clerk token and session refresh if user is authenticated with Clerk
            if (typeof window !== 'undefined' && window.clerk?.session) {
                try {
                    if (typeof window.__getFreshClerkToken === 'function') {
                        await window.__getFreshClerkToken(window.clerk.session);
                    } else if (typeof window.clerk.session.getToken === 'function') {
                        await window.clerk.session.getToken();
                    }
                    if (typeof window.__syncClerkSession === 'function') {
                        await window.__syncClerkSession();
                    }
                } catch (authErr) {
                    console.warn('[apiUploader] Pre-commit authentication refresh failed', authErr);
                }
            }

            const payload = this.queue ? this.queue.getCommitPayload() : null;
            if (!payload || !payload.sessionId) {
                this.isCommitting = false;
                this.errorMessage = 'No active upload session to convert.';
                return;
            }

            const sessionId = payload.sessionId;
            const orderedFileIds = payload.orderedFileIds;

            let onLivewireFail = null;

            const failPromise = new Promise((_, reject) => {
                onLivewireFail = (e) => {
                    reject(e.detail || { status: 0 });
                };
                if (typeof window !== 'undefined') {
                    window.addEventListener('livewire-request-failed', onLivewireFail, { once: true });
                }
            });

            let commitTimeoutId = null;
            const timeoutPromise = new Promise((_, reject) => {
                commitTimeoutId = setTimeout(() => {
                    reject({ status: 0, reason: 'timeout' });
                }, 30000);
            });

            try {
                await Promise.race([
                    this.$wire.commitApiUpload(sessionId, orderedFileIds),
                    failPromise,
                    timeoutPromise,
                ]);

                // Check server-side jobStatus confirmed by Livewire response
                if (this.$wire && this.$wire.jobStatus === 'processing') {
                    this.isConverting = true;
                    this.isCommitting = false;
                    if (this.queue) {
                        this.queue.markSessionConsumed();
                    }
                    this.startProcessingPoll();
                } else if (this.$wire && this.$wire.jobStatus === 'failed') {
                    this.isConverting = false;
                    this.isCommitting = false;
                    this.errorMessage = this.$wire.errorMessage || 'Conversion failed. Please review your settings and retry.';
                } else {
                    this.isConverting = false;
                    this.isCommitting = false;
                }

            } catch (err) {
                console.warn('[apiUploader] Commit failed or interrupted:', err);

                // Ambiguous outcome reconciliation: verify if server claimed/consumed session
                let sessionReconciled = false;
                if (this.queue && sessionId) {
                    try {
                        const manifest = await this.queue.fetchManifestWithRetries().catch(() => null);
                        if (manifest && (manifest.status === 'consumed' || manifest.status === 'consuming')) {
                            if (this.$wire) {
                                await this.$wire.pollJobStatus?.().catch(() => {});
                                if (this.$wire.jobStatus === 'processing') {
                                    sessionReconciled = true;
                                    this.isConverting = true;
                                    this.isCommitting = false;
                                    this.queue.markSessionConsumed();
                                    this.startProcessingPoll();
                                    return;
                                }
                            }
                        }
                    } catch (recErr) {
                        console.warn('[apiUploader] Manifest reconciliation failed', recErr);
                    }
                }

                if (!sessionReconciled) {
                    this.isCommitting = false;
                    this.isConverting = false;

                    if (err && err.status === 401) {
                        this.errorMessage = this.messages.unauthorized || this.messages.session_expired || 'Session expired or authentication failed. Please sign in again.';
                    } else if (err && err.reason === 'timeout') {
                        this.errorMessage = 'The request timed out waiting for server confirmation. Your uploaded files are safe. Please click Convert again.';
                    } else if (this.$wire && this.$wire.errorMessage) {
                        this.errorMessage = this.$wire.errorMessage;
                    } else {
                        this.errorMessage = err?.message || 'Failed to submit document for conversion. Please try again.';
                    }
                }
            } finally {
                if (commitTimeoutId) clearTimeout(commitTimeoutId);
                if (onLivewireFail && typeof window !== 'undefined') {
                    window.removeEventListener('livewire-request-failed', onLivewireFail);
                }
            }
        },

        startProcessingPoll() {
            this.stopProcessingPoll();
            this.pollGeneration = (this.pollGeneration || 0) + 1;
            this.scheduleNextPoll(this.pollGeneration);
        },

        scheduleNextPoll(gen) {
            if (!this.isConverting) return;
            const currentGen = gen || this.pollGeneration;

            this.pollTimeoutId = setTimeout(async () => {
                if (!this.isConverting || this.pollGeneration !== currentGen) return;

                try {
                    if (this.$wire) {
                        await this.$wire.pollJobStatus();

                        if (this.pollGeneration !== currentGen) return;

                        const status = this.$wire.jobStatus;
                        const fileJobId = this.$wire.fileJobId;

                        if (status === 'completed' || status === 'failed' || status === 'empty' || !fileJobId) {
                            this.stopProcessingPoll();
                            this.isConverting = false;
                            return;
                        }
                    } else {
                        this.stopProcessingPoll();
                        this.isConverting = false;
                        return;
                    }
                } catch (err) {
                    console.warn('Poll status caught', err);
                }

                if (this.isConverting && this.pollGeneration === currentGen) {
                    this.scheduleNextPoll(currentGen);
                }
            }, 2500);
        },

        stopProcessingPoll() {
            this.pollGeneration = (this.pollGeneration || 0) + 1;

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
            if (this.handleBeforeUnload) {
                window.removeEventListener('beforeunload', this.handleBeforeUnload);
                this.handleBeforeUnload = null;
            }

            if (this.handleOnline) {
                window.removeEventListener('online', this.handleOnline);
                this.handleOnline = null;
            }

            if (this.handleOffline) {
                window.removeEventListener('offline', this.handleOffline);
                this.handleOffline = null;
            }

            if (this.handleApiUploaderReset) {
                window.removeEventListener('api-uploader-reset', this.handleApiUploaderReset);
                this.handleApiUploaderReset = null;
            }

            if (this.pdfPagesObserver) {
                this.pdfPagesObserver.disconnect();
                this.pdfPagesObserver = null;
            }

            if (this.tool === 'split_pdf') {
                this.resetPdfPages();
            }

            if (this.localPreviewGen) {
                this.localPreviewGen.destroy();
                this.localPreviewGen = null;
            }

            this.stopProcessingPoll();
            this.isConverting = false;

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
                this.queue = null;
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

            return (
                this.messages[errorCode] ||
                this.messages.network_error ||
                errorCode
            );
        },

        messages: config.messages || {},
    }));
}
