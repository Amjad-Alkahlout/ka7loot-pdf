import http from 'node:http';

/**
 * Transport-level fault injection proxy (Node http, zero external packages).
 * Forwards requests to target (127.0.0.1:8099) while providing programmable:
 * - delayResponseMs (after upstream response is completely buffered)
 * - resetAfterUpstreamResponse (destroy client connection after upstream complete, before sending bytes)
 * - resetAfterRequestBytes (destroy client connection after N request bytes sent)
 */
export class FaultProxy {
  constructor(options = {}) {
    this.targetHost = options.targetHost || '127.0.0.1';
    this.targetPort = options.targetPort || 8099;
    this.rules = [];
    this.server = null;
    this.port = null;
    this.counters = new Map();
  }

  addRule(rule) {
    this.rules.push(rule);
  }

  clearRules() {
    this.rules = [];
    this.counters.clear();
  }

  async start() {
    return new Promise((resolve, reject) => {
      this.server = http.createServer((clientReq, clientRes) => {
        this.handleRequest(clientReq, clientRes);
      });
      this.server.listen(0, '127.0.0.1', () => {
        this.port = this.server.address().port;
        resolve(this.port);
      });
      this.server.on('error', reject);
    });
  }

  async close() {
    return new Promise((resolve) => {
      if (this.server) {
        this.server.close(() => resolve());
      } else {
        resolve();
      }
    });
  }

  handleRequest(clientReq, clientRes) {
    const method = clientReq.method.toUpperCase();
    const url = clientReq.url;

    let matchingRule = null;
    for (const r of this.rules) {
      if (r.method && r.method !== method) continue;
      if (r.pathMatch && !url.includes(r.pathMatch)) continue;
      if (r.pathRegex && !r.pathRegex.test(url)) continue;

      const ruleKey = `${method}:${url}`;
      const count = (this.counters.get(ruleKey) || 0) + 1;
      this.counters.set(ruleKey, count);

      if (r.maxMatches && count > r.maxMatches) continue;
      if (typeof r.predicate === 'function' && !r.predicate(clientReq, count)) continue;
      matchingRule = r;
      break;
    }

    const upstreamHeaders = { ...clientReq.headers };
    upstreamHeaders.host = `${this.targetHost}:${this.targetPort}`;

    const upstreamReq = http.request(
      {
        host: this.targetHost,
        port: this.targetPort,
        method: clientReq.method,
        path: clientReq.url,
        headers: upstreamHeaders,
      },
      (upstreamRes) => {
        if (matchingRule?.resetAfterUpstreamResponse) {
          // Upstream is fully served, then client connection is destroyed before any byte is sent back
          upstreamRes.on('data', () => {});
          upstreamRes.on('end', () => {
            clientReq.destroy();
            clientRes.destroy();
          });
          return;
        }

        if (matchingRule?.delayResponseMs) {
          // Delay applied AFTER upstream response is complete
          const chunks = [];
          upstreamRes.on('data', (c) => chunks.push(c));
          upstreamRes.on('end', () => {
            const body = Buffer.concat(chunks);
            setTimeout(() => {
              if (clientRes.writableEnded || clientRes.destroyed) return;
              clientRes.writeHead(upstreamRes.statusCode, upstreamRes.headers);
              clientRes.end(body);
            }, matchingRule.delayResponseMs);
          });
          return;
        }

        // Pass-through
        clientRes.writeHead(upstreamRes.statusCode, upstreamRes.headers);
        upstreamRes.pipe(clientRes);
      }
    );

    upstreamReq.on('error', (err) => {
      if (!clientRes.writableEnded && !clientRes.destroyed) {
        clientRes.writeHead(502, { 'Content-Type': 'text/plain' });
        clientRes.end('Bad Gateway: ' + err.message);
      }
    });

    if (matchingRule?.resetAfterRequestBytes) {
      let bytesSeen = 0;
      let destroyed = false;
      clientReq.on('data', (chunk) => {
        if (destroyed) return;
        bytesSeen += chunk.length;
        if (bytesSeen >= matchingRule.resetAfterRequestBytes) {
          destroyed = true;
          const allowed = chunk.length - (bytesSeen - matchingRule.resetAfterRequestBytes);
          if (allowed > 0) {
            upstreamReq.write(chunk.slice(0, allowed));
          }
          clientReq.destroy();
          clientRes.destroy();
          upstreamReq.destroy();
        } else {
          upstreamReq.write(chunk);
        }
      });
      clientReq.on('end', () => {
        if (!destroyed) upstreamReq.end();
      });
    } else {
      clientReq.pipe(upstreamReq);
    }
  }
}
