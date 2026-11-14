/**
 * Scriptable FakeXHR for Node unit tests.
 * Accurately models browser XMLHttpRequest lifecycle and upload progress.
 */

export class FakeXHR {
  constructor() {
    this.method = null;
    this.url = null;
    this.async = true;
    this.requestHeaders = new Map();
    this.responseHeaders = new Map();
    this.status = 0;
    this.statusText = '';
    this.responseText = '';
    this.response = null;
    this.readyState = 0; // UNSENT
    this.body = null;
    this.isAborted = false;

    this.upload = {
      onprogress: null,
      onload: null,
      onerror: null,
    };

    this.onload = null;
    this.onerror = null;
    this.ontimeout = null;
    this.onabort = null;

    // Optional hooks for FakeServer tracking
    this.onSendHook = null;
    this.onFinishedHook = null;
  }

  open(method, url, async = true) {
    this.method = method;
    this.url = url;
    this.async = async;
    this.readyState = 1; // OPENED
  }

  setRequestHeader(header, value) {
    this.requestHeaders.set(header.toLowerCase(), String(value));
  }

  getRequestHeader(header) {
    return this.requestHeaders.get(header.toLowerCase()) || null;
  }

  getResponseHeader(header) {
    return this.responseHeaders.get(header.toLowerCase()) || null;
  }

  send(body = null) {
    this.body = body;
    if (typeof this.onSendHook === 'function') {
      this.onSendHook(this);
    }
  }

  abort() {
    this.isAborted = true;
    this.readyState = 0;
    if (typeof this.onFinishedHook === 'function') {
      this.onFinishedHook(this);
      this.onFinishedHook = null;
    }
    if (typeof this.onabort === 'function') {
      this.onabort({ type: 'abort' });
    }
  }

  // --- Scriptable Simulation Methods ---
  simulateProgress(loaded, total) {
    if (this.isAborted) return;
    if (typeof this.upload.onprogress === 'function') {
      this.upload.onprogress({
        lengthComputable: true,
        loaded,
        total,
      });
    }
  }

  simulateUploadLoad() {
    if (this.isAborted) return;
    if (typeof this.upload.onload === 'function') {
      this.upload.onload({ type: 'load' });
    }
  }

  simulateResponse(status, data = null, headers = {}) {
    if (this.isAborted) return;
    this.status = status;
    this.statusText = status === 200 ? 'OK' : 'Response';
    this.readyState = 4; // DONE

    if (typeof this.onFinishedHook === 'function') {
      this.onFinishedHook(this);
      this.onFinishedHook = null;
    }

    for (const [k, v] of Object.entries(headers)) {
      this.responseHeaders.set(k.toLowerCase(), String(v));
    }

    if (data !== null) {
      this.responseText = typeof data === 'string' ? data : JSON.stringify(data);
      this.response = this.responseText;
    } else {
      this.responseText = '';
      this.response = '';
    }

    if (typeof this.onload === 'function') {
      this.onload({ type: 'load' });
    }
  }

  simulateError() {
    if (this.isAborted) return;
    this.status = 0;
    this.readyState = 4;
    if (typeof this.onFinishedHook === 'function') {
      this.onFinishedHook(this);
      this.onFinishedHook = null;
    }
    if (typeof this.onerror === 'function') {
      this.onerror({ type: 'error' });
    }
  }

  simulateTimeout() {
    if (this.isAborted) return;
    this.status = 0;
    this.readyState = 4;
    if (typeof this.onFinishedHook === 'function') {
      this.onFinishedHook(this);
      this.onFinishedHook = null;
    }
    if (typeof this.ontimeout === 'function') {
      this.ontimeout({ type: 'timeout' });
    }
  }
}
