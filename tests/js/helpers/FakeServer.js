import { FakeXHR } from './FakeXHR.js';

/**
 * In-memory model of the backend Upload API.
 * Emulates sessions, idempotent PUTs, reservations, 409/413/419/422/429 statuses,
 * manifest inventory, DELETE, and asynchronous thumbnail progression.
 */
export class FakeServer {
  constructor(options = {}) {
    this.sessions = new Map(); // sessionId -> sessionData
    this.inFlightPuts = 0;
    this.maxConcurrentPutsObserved = 0;
    this.createdXhrs = [];
    this.injectedFailures = new Map(); // clientFileId or 'global' -> rule
    this.options = {
      defaultThumbnailPollTimeout: 45,
      ...options,
    };
  }

  createSession(tool = 'heic_to_pdf', limits = {}) {
    const id = `sess-${Math.random().toString(36).substring(2, 10)}`;
    const session = {
      id,
      tool,
      status: 'open',
      files: new Map(), // client_file_id -> fileRecord
      limits: {
        max_files: 50,
        max_file_bytes: 50 * 1024 * 1024,
        max_total_bytes: 100 * 1024 * 1024,
        thumbnails_enabled: ['heic_to_pdf', 'merge_pdf', 'split_pdf', 'compress_pdf'].includes(tool),
        thumbnail_poll_timeout_seconds: this.options.defaultThumbnailPollTimeout,
        ...limits,
      },
      expires_at: new Date(Date.now() + 7200 * 1000).toISOString(),
    };
    this.sessions.set(id, session);
    return session;
  }

  // --- Fetch Mock (Session Creation, Manifest, Deletions) ---
  async fetch(url, options = {}) {
    const method = (options.method || 'GET').toUpperCase();
    const urlObj = new URL(url, 'http://localhost');
    const pathname = urlObj.pathname;

    // POST /sessions
    if (method === 'POST' && pathname === '/sessions') {
      const body = options.body ? JSON.parse(options.body) : {};
      const tool = body.tool || 'heic_to_pdf';

      if (this.injectedFailures.has('create_session')) {
        const failure = this.injectedFailures.get('create_session');
        if (failure.type === 'error') {
          throw new TypeError('Failed to fetch');
        }
        if (failure.type === 'invalid_json') {
          return {
            status: failure.status || 200,
            ok: (failure.status || 200) >= 200 && (failure.status || 200) < 300,
            headers: new Headers(),
            json: async () => {
              throw new SyntaxError('Unexpected token < in JSON at position 0');
            },
            text: async () => '<html>Error</html>',
          };
        }
        const headers = new Headers();
        if (failure.retryAfter) {
          headers.set('Retry-After', String(failure.retryAfter));
        }
        return {
          status: failure.status || 500,
          ok: false,
          headers,
          json: async () => ({
            error_code: failure.errorCode || failure.error_code || (failure.status === 419 ? 'csrf_mismatch' : 'server_error'),
            message: failure.message || 'Server error',
          }),
        };
      }


      const session = this.createSession(tool);
      return {
        status: 201,
        ok: true,
        json: async () => ({
          id: session.id,
          status: session.status,
          tool: session.tool,
          expires_at: session.expires_at,
          limits: session.limits,
        }),
      };
    }

    // GET /sessions/:sid
    const manifestMatch = pathname.match(/^\/sessions\/([^/]+)$/);
    if (method === 'GET' && manifestMatch) {
      const sid = manifestMatch[1];
      const session = this.sessions.get(sid);

      if (this.injectedFailures.has('manifest')) {
        const failure = this.injectedFailures.get('manifest');
        return {
          status: failure.status || 500,
          ok: false,
          json: async () => ({ error_code: 'manifest_error' }),
        };
      }

      if (!session || session.status === 'expired' || session.status === 'deleted') {
        return {
          status: session?.status === 'expired' ? 410 : 404,
          ok: false,
          json: async () => ({ error_code: 'session_not_found' }),
        };
      }

      const filesList = Array.from(session.files.values()).map((f) => ({
        id: f.id,
        client_file_id: f.client_file_id,
        original_name: f.original_name,
        size: f.size,
        status: f.status,
        declared_size: f.declared_size,
        stored_size: f.stored_size,
        detected_mime: f.detected_mime,
        sha256: f.sha256,
        error_code: f.error_code,
        thumb_status: f.thumb_status,
        thumb_url: f.thumb_status === 'ready' ? `http://localhost/thumb/${f.id}` : null,
      }));

      const storedFiles = filesList.filter((f) => f.status === 'stored');
      const totalStoredSize = storedFiles.reduce((acc, f) => acc + (f.stored_size || 0), 0);

      return {
        status: 200,
        ok: true,
        json: async () => ({
          id: session.id,
          status: session.status,
          tool: session.tool,
          expires_at: session.expires_at,
          total_stored_size: totalStoredSize,
          stored_file_count: storedFiles.length,
          limits: session.limits,
          files: filesList,
        }),
      };
    }

    // DELETE /sessions/:sid/files/:clientFileId
    const deleteFileMatch = pathname.match(/^\/sessions\/([^/]+)\/files\/([^/]+)$/);
    if (method === 'DELETE' && deleteFileMatch) {
      const sid = deleteFileMatch[1];
      const clientFid = deleteFileMatch[2];
      const session = this.sessions.get(sid);

      if (session) {
        session.files.delete(clientFid);
      }

      return {
        status: 204,
        ok: true,
        json: async () => null,
      };
    }

    // DELETE /sessions/:sid
    if (method === 'DELETE' && manifestMatch) {
      const sid = manifestMatch[1];
      const session = this.sessions.get(sid);
      if (session) {
        session.status = 'deleted';
        session.files.clear();
      }
      return {
        status: 204,
        ok: true,
        json: async () => null,
      };
    }

    return {
      status: 404,
      ok: false,
      json: async () => ({ error_code: 'route_not_found' }),
    };
  }

  // --- XHR Factory for PUT uploads ---
  createXhrFactory() {
    return () => {
      const xhr = new FakeXHR();
      this.createdXhrs.push(xhr);

      xhr.onSendHook = (x) => {
        this.inFlightPuts++;
        if (this.inFlightPuts > this.maxConcurrentPutsObserved) {
          this.maxConcurrentPutsObserved = this.inFlightPuts;
        }
        this.handleXhrSend(x);
      };

      xhr.onFinishedHook = () => {
        this.inFlightPuts = Math.max(0, this.inFlightPuts - 1);
      };

      return xhr;
    };
  }

  handleXhrSend(xhr) {
    const urlObj = new URL(xhr.url, 'http://localhost');
    const match = urlObj.pathname.match(/^\/sessions\/([^/]+)\/files\/([^/]+)$/);
    if (!match) {
      xhr.simulateResponse(404, { error_code: 'not_found' });
      return;
    }

    const sid = match[1];
    const clientFid = match[2];
    const session = this.sessions.get(sid);

    if (!session || session.status !== 'open') {
      xhr.simulateResponse(404, { error_code: 'session_not_found' });
      return;
    }

    const failure = this.injectedFailures.get(clientFid) || this.injectedFailures.get('global');

    // Simulate upload progress
    const bodySize = xhr.body ? (typeof xhr.body.size === 'number' ? xhr.body.size : (xhr.body.length || 1024)) : 1024;
    xhr.simulateProgress(Math.floor(bodySize / 2), bodySize);
    xhr.simulateProgress(bodySize, bodySize);
    xhr.simulateUploadLoad();

    // Check custom failure rule
    if (failure) {
      if (failure.type === 'stall') {
        // Do not respond; wait for client reconcile timeout
        return;
      }
      if (failure.type === 'error') {
        xhr.simulateError();
        return;
      }
      if (failure.type === 'timeout') {
        xhr.simulateTimeout();
        return;
      }
      if (failure.type === 'status') {
        if (failure.status === 429) {
          xhr.simulateResponse(429, { error_code: 'too_many_requests' }, { 'Retry-After': failure.retryAfter || '1' });
        } else if (failure.status === 409) {
          xhr.simulateResponse(409, { error_code: failure.errorCode || 'upload_in_progress' }, { 'Retry-After': '1' });
        } else {
          xhr.simulateResponse(failure.status, { error_code: failure.errorCode || 'error' });
        }
        return;
      }
      if (failure.type === 'stored_stall') {
        // Store in DB, but stall connection completely (client must reconcile via stall timer!)
        const serverId = `srv-${clientFid}`;
        session.files.set(clientFid, {
          id: serverId,
          client_file_id: clientFid,
          original_name: decodeURIComponent(xhr.getRequestHeader('X-File-Name') || clientFid),
          size: bodySize,
          status: 'stored',
          declared_size: bodySize,
          stored_size: bodySize,
          detected_mime: 'application/octet-stream',
          sha256: 'fake-sha256',
          error_code: null,
          thumb_status: session.limits.thumbnails_enabled ? 'ready' : null,
        });
        return;
      }
      if (failure.type === 'stored_but_response_lost') {
        // Store in DB, but drop the network response (client must reconcile!)
        const serverId = `srv-${clientFid}`;
        session.files.set(clientFid, {
          id: serverId,
          client_file_id: clientFid,
          original_name: decodeURIComponent(xhr.getRequestHeader('X-File-Name') || clientFid),
          size: bodySize,
          status: 'stored',
          declared_size: bodySize,
          stored_size: bodySize,
          detected_mime: 'application/octet-stream',
          sha256: 'fake-sha256',
          error_code: null,
          thumb_status: session.limits.thumbnails_enabled ? 'ready' : null,
        });
        xhr.simulateError(); // network dropped right after server stored it!
        return;
      }
    }

    // Default successful store
    const existing = session.files.get(clientFid);
    if (existing && existing.status === 'stored') {
      if (existing.stored_size !== bodySize) {
        xhr.simulateResponse(409, { error_code: 'client_file_id_conflict' });
        return;
      }
      xhr.simulateResponse(200, {
        id: existing.id,
        client_file_id: clientFid,
        status: 'stored',
        stored_size: existing.stored_size,
        thumb_status: existing.thumb_status,
      });
      return;
    }

    const serverId = `srv-${clientFid}`;
    const fileRecord = {
      id: serverId,
      client_file_id: clientFid,
      original_name: decodeURIComponent(xhr.getRequestHeader('X-File-Name') || clientFid),
      size: bodySize,
      status: 'stored',
      declared_size: bodySize,
      stored_size: bodySize,
      detected_mime: 'application/octet-stream',
      sha256: 'fake-sha256',
      error_code: null,
      thumb_status: session.limits.thumbnails_enabled ? 'pending' : null,
    };

    session.files.set(clientFid, fileRecord);

    xhr.simulateResponse(200, {
      id: serverId,
      client_file_id: clientFid,
      status: 'stored',
      stored_size: bodySize,
      thumb_status: fileRecord.thumb_status,
    });
  }

  // --- Thumbnail progression simulation ---
  advanceThumbnails(count = 1, failSome = false) {
    let advanced = 0;
    for (const session of this.sessions.values()) {
      for (const file of session.files.values()) {
        if (file.status === 'stored' && file.thumb_status === 'pending') {
          if (failSome && advanced === 0) {
            file.thumb_status = 'failed';
          } else {
            file.thumb_status = 'ready';
          }
          advanced++;
          if (advanced >= count) return advanced;
        }
      }
    }
    return advanced;
  }
}
