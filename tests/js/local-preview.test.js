import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { LocalPreviewGenerator } from '../../resources/js/uploads/local-preview.js';
import { registerApiUploader } from '../../resources/js/uploads/upload-queue-alpine.js';

describe('LocalPreviewGenerator Unit Tests', () => {
  it('processes items with fake createImageBitmap and creates JPEG blob URL', async () => {
    const createdUrls = [];
    const revokedUrls = [];

    const fakeCreateImageBitmap = async (file, options) => {
      assert.strictEqual(options.resizeWidth, 320);
      return {
        width: 320,
        height: 240,
        close: () => {},
      };
    };

    const fakeCanvas = {
      width: 0,
      height: 0,
      getContext: () => ({
        drawImage: () => {},
      }),
      toBlob: (callback, mime, quality) => {
        assert.strictEqual(mime, 'image/jpeg');
        assert.strictEqual(quality, 0.75);
        callback({ size: 1234, type: 'image/jpeg' });
      },
    };

    let urlCounter = 0;
    const fakeCreateObjectURL = (blob) => {
      const url = `blob:test/${++urlCounter}`;
      createdUrls.push(url);
      return url;
    };

    const fakeRevokeObjectURL = (url) => {
      revokedUrls.push(url);
    };

    const readyItems = [];
    const generator = new LocalPreviewGenerator({
      concurrency: 2,
      resizeWidth: 320,
      quality: 0.75,
      createImageBitmap: fakeCreateImageBitmap,
      createCanvas: () => fakeCanvas,
      createObjectURL: fakeCreateObjectURL,
      revokeObjectURL: fakeRevokeObjectURL,
      onPreviewReady: (id, url, blob) => {
        readyItems.push({ id, url, blob });
      },
    });

    generator.enqueue({ id: 'item-1', file: { name: 'test1.jpg' } });
    generator.enqueue({ id: 'item-2', file: { name: 'test2.png' } });

    // Wait for async queue
    await new Promise((resolve) => setTimeout(resolve, 50));

    assert.strictEqual(readyItems.length, 2);
    assert.strictEqual(readyItems[0].id, 'item-1');
    assert.strictEqual(readyItems[0].url, 'blob:test/1');
    assert.strictEqual(readyItems[1].id, 'item-2');
    assert.strictEqual(readyItems[1].url, 'blob:test/2');
    assert.strictEqual(generator.getUrl('item-1'), 'blob:test/1');

    // Test revocation on item remove
    generator.revoke('item-1');
    assert.strictEqual(generator.getUrl('item-1'), null);
    assert.deepStrictEqual(revokedUrls, ['blob:test/1']);

    // Test destruction revokes all remaining URLs
    generator.destroy();
    assert.strictEqual(generator.getUrl('item-2'), null);
    assert.deepStrictEqual(revokedUrls, ['blob:test/1', 'blob:test/2']);
  });

  it('respects concurrency limit of 2 and queues subsequent items', async () => {
    let currentlyProcessing = 0;
    let maxObservedProcessing = 0;

    const fakeCreateImageBitmap = async () => {
      currentlyProcessing++;
      if (currentlyProcessing > maxObservedProcessing) {
        maxObservedProcessing = currentlyProcessing;
      }
      await new Promise((r) => setTimeout(r, 20));
      currentlyProcessing--;
      return { width: 320, height: 240, close: () => {} };
    };

    const fakeCanvas = {
      getContext: () => ({ drawImage: () => {} }),
      toBlob: (cb) => cb({ size: 500 }),
    };

    const generator = new LocalPreviewGenerator({
      concurrency: 2,
      createImageBitmap: fakeCreateImageBitmap,
      createCanvas: () => fakeCanvas,
      createObjectURL: (b) => `blob:${Math.random()}`,
      revokeObjectURL: () => {},
    });

    for (let i = 1; i <= 6; i++) {
      generator.enqueue({ id: `item-${i}`, file: { name: `f${i}.jpg` } });
    }

    // While tasks are running, verify max active workers never exceeds 2
    await new Promise((r) => setTimeout(r, 10));
    assert.ok(maxObservedProcessing <= 2, `Expected max <= 2, got ${maxObservedProcessing}`);

    await new Promise((r) => setTimeout(r, 120));
    assert.strictEqual(generator.queue.length, 0);
    assert.strictEqual(maxObservedProcessing, 2);
  });

  it('calls onPreviewFailed if createImageBitmap fails without halting queue', async () => {
    const failedItems = [];
    const readyItems = [];

    const fakeCreateImageBitmap = async (file) => {
      if (file.name === 'corrupt.jpg') {
        throw new Error('Image parsing failed');
      }
      return { width: 320, height: 240, close: () => {} };
    };

    const fakeCanvas = {
      getContext: () => ({ drawImage: () => {} }),
      toBlob: (cb) => cb({ size: 500 }),
    };

    const generator = new LocalPreviewGenerator({
      concurrency: 2,
      createImageBitmap: fakeCreateImageBitmap,
      createCanvas: () => fakeCanvas,
      createObjectURL: () => 'blob:ok',
      revokeObjectURL: () => {},
      onPreviewReady: (id) => readyItems.push(id),
      onPreviewFailed: (id, err) => failedItems.push({ id, err }),
    });

    generator.enqueue({ id: 'item-corrupt', file: { name: 'corrupt.jpg' } });
    generator.enqueue({ id: 'item-valid', file: { name: 'valid.jpg' } });

    await new Promise((r) => setTimeout(r, 50));

    assert.strictEqual(failedItems.length, 1);
    assert.strictEqual(failedItems[0].id, 'item-corrupt');
    assert.strictEqual(readyItems.length, 1);
    assert.strictEqual(readyItems[0], 'item-valid');
  });

  it('Alpine apiUploader initializes with tool, accept, maxFiles, maxFileBytes, previews config', () => {
    let registeredComponent = null;
    const fakeAlpine = {
      data: (name, factory) => {
        if (name === 'apiUploader') {
          registeredComponent = factory;
        }
      },
    };

    registerApiUploader(fakeAlpine);
    assert.ok(typeof registeredComponent === 'function');

    const componentInstance = registeredComponent({
      tool: 'jpg_to_pdf',
      accept: '.jpg,.jpeg,.png,.webp',
      maxFiles: 30,
      maxFileBytes: 20 * 1024 * 1024,
      previews: 'local',
    });

    assert.strictEqual(componentInstance.tool, 'jpg_to_pdf');
    assert.strictEqual(componentInstance.accept, '.jpg,.jpeg,.png,.webp');
    assert.strictEqual(componentInstance.maxFiles, 30);
    assert.strictEqual(componentInstance.maxFileBytes, 20971520);
    assert.strictEqual(componentInstance.previews, 'local');
  });
});
