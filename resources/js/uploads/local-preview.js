/**
 * Local client-side preview generator using createImageBitmap and Canvas.
 * Generates lightweight (q0.75 JPEG, max-width 320px) object URLs with bounded concurrency (2).
 */
export class LocalPreviewGenerator {
  constructor(options = {}) {
    this.concurrency = options.concurrency || 2;
    this.resizeWidth = options.resizeWidth || 320;
    this.quality = options.quality ?? 0.75;
    this.mimeType = options.mimeType || 'image/jpeg';
    this.activeWorkers = 0;
    this.queue = [];
    this.urls = new Map(); // id -> objectUrl
    this.blobs = new Map(); // id -> Blob
    this.onPreviewReady = options.onPreviewReady || (() => {});
    this.onPreviewFailed = options.onPreviewFailed || (() => {});
    this.createImageBitmap = options.createImageBitmap || globalThis.createImageBitmap?.bind(globalThis);
    this.createCanvas = options.createCanvas || (() => {
      if (typeof document !== 'undefined' && document.createElement) {
        return document.createElement('canvas');
      }
      return null;
    });
    this.createObjectURL = options.createObjectURL || globalThis.URL?.createObjectURL?.bind(globalThis.URL);
    this.revokeObjectURL = options.revokeObjectURL || globalThis.URL?.revokeObjectURL?.bind(globalThis.URL);
  }

  enqueue(item) {
    if (!item || !item.id || !item.file) return;
    this.queue.push(item);
    this.pump();
  }

  pump() {
    while (this.activeWorkers < this.concurrency && this.queue.length > 0) {
      const task = this.queue.shift();
      this.activeWorkers++;
      this.processItem(task)
        .catch(() => {})
        .finally(() => {
          this.activeWorkers--;
          this.pump();
        });
    }
  }

  async processItem(task) {
    const { id, file } = task;
    try {
      if (!this.createImageBitmap) {
        throw new Error('createImageBitmap not available');
      }

      // 1. Create small bitmap resized to resizeWidth
      const bitmap = await this.createImageBitmap(file, { resizeWidth: this.resizeWidth });

      // 2. Draw on canvas
      const canvas = this.createCanvas();
      if (!canvas) {
        if (bitmap.close) bitmap.close();
        throw new Error('Canvas element not available');
      }

      canvas.width = bitmap.width;
      canvas.height = bitmap.height;
      const ctx = canvas.getContext('2d');
      if (ctx && ctx.drawImage) {
        ctx.drawImage(bitmap, 0, 0);
      }
      if (bitmap.close) {
        bitmap.close();
      }

      // 3. Convert to lightweight JPEG blob
      const blob = await new Promise((resolve, reject) => {
        if (canvas.toBlob) {
          canvas.toBlob(
            (b) => {
              if (b) resolve(b);
              else reject(new Error('Canvas toBlob returned null'));
            },
            this.mimeType,
            this.quality
          );
        } else {
          reject(new Error('Canvas toBlob not supported'));
        }
      });

      // 4. Create object URL
      if (!this.createObjectURL) {
        throw new Error('createObjectURL not available');
      }
      const url = this.createObjectURL(blob);
      this.urls.set(id, url);
      this.blobs.set(id, blob);

      this.onPreviewReady(id, url, blob);
    } catch (err) {
      this.onPreviewFailed(id, err);
    }
  }

  getUrl(id) {
    return this.urls.get(id) || null;
  }

  getBlob(id) {
    return this.blobs.get(id) || null;
  }

  revoke(id) {
    if (this.urls.has(id)) {
      const url = this.urls.get(id);
      if (this.revokeObjectURL && url) {
        try {
          this.revokeObjectURL(url);
        } catch (_) {}
      }
      this.urls.delete(id);
    }
    this.blobs.delete(id);
    this.queue = this.queue.filter((t) => t.id !== id);
  }

  destroy() {
    this.queue = [];
    if (this.revokeObjectURL) {
      for (const url of this.urls.values()) {
        try {
          this.revokeObjectURL(url);
        } catch (_) {}
      }
    }
    this.urls.clear();
    this.blobs.clear();
  }
}
