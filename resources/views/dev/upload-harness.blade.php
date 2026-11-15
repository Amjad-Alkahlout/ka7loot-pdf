<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Upload Queue Dev Harness</title>
    <style>
        body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; padding: 24px; background: #f8fafc; color: #1e293b; }
        .card { background: white; border-radius: 8px; padding: 20px; box-shadow: 0 1px 3px rgba(0,0,0,0.1); margin-bottom: 20px; max-width: 900px; }
        .dropzone { border: 2px dashed #94a3b8; border-radius: 8px; padding: 30px; text-align: center; cursor: pointer; background: #f1f5f9; margin-bottom: 16px; }
        .dropzone.dragover { border-color: #3b82f6; background: #eff6ff; }
        .controls { display: flex; gap: 10px; margin-bottom: 16px; flex-wrap: wrap; }
        button { background: #3b82f6; color: white; border: none; padding: 8px 16px; border-radius: 6px; cursor: pointer; font-weight: 500; }
        button:hover { background: #2563eb; }
        button.secondary { background: #64748b; }
        button.danger { background: #ef4444; }
        .file-list { list-style: none; padding: 0; margin: 0; }
        .file-item { display: flex; align-items: center; justify-content: space-between; padding: 12px; border-bottom: 1px solid #e2e8f0; gap: 12px; }
        .file-item:last-child { border-bottom: none; }
        .thumb-img { width: 48px; height: 48px; object-fit: cover; border-radius: 4px; border: 1px solid #cbd5e1; }
        .state-badge { padding: 2px 8px; border-radius: 9999px; font-size: 12px; font-weight: 600; text-transform: uppercase; }
        .state-stored { background: #dcfce7; color: #166534; }
        .state-uploading { background: #dbeafe; color: #1e40af; }
        .state-queued { background: #f1f5f9; color: #475569; }
        .state-rejected { background: #fee2e2; color: #991b1b; }
        .state-cancelled { background: #f3f4f6; color: #6b7280; }
        .state-failed_retryable { background: #fef3c7; color: #92400e; }
        .progress-bar-container { width: 100%; background: #e2e8f0; height: 10px; border-radius: 5px; overflow: hidden; margin: 8px 0; }
        .progress-fill { background: #3b82f6; height: 100%; width: 0%; transition: width 0.1s ease; }
    </style>
</head>
<body>
    <div class="card">
        <h1>Upload Queue Dev Harness</h1>
        <div class="dropzone" id="dropzone" data-testid="dropzone">
            Drag and drop files here or click to select
            <input type="file" id="file-input" multiple data-testid="file-input" style="display: none;">
        </div>

        <div class="controls">
            <button id="btn-select-files" data-testid="btn-select-files">Choose Files</button>
            <button id="btn-cancel-all" class="danger" data-testid="btn-cancel-all">Cancel All</button>
            <button id="btn-toggle-online" class="secondary" data-testid="btn-toggle-online">Toggle Offline</button>
            <button id="btn-reverse-order" class="secondary" data-testid="btn-reverse-order">Reverse Order</button>
            <button id="btn-commit" data-testid="btn-commit">Get Commit Payload</button>
        </div>

        <div style="margin-bottom: 16px;">
            <div><strong>Phase:</strong> <span id="overall-phase" data-testid="overall-phase">idle</span></div>
            <div><strong>Session:</strong> <span id="session-id" data-testid="session-id">none</span></div>
            <div><strong>Stored:</strong> <span id="stored-count" data-testid="stored-count">0</span> / <span id="total-count" data-testid="total-count">0</span> files</div>
            <div><strong>Bytes:</strong> <span id="bytes-sent" data-testid="bytes-sent">0</span> / <span id="bytes-total" data-testid="bytes-total">0</span></div>
            <div class="progress-bar-container">
                <div class="progress-fill" id="progress-fill" data-testid="progress-fill"></div>
            </div>
        </div>

        <pre id="commit-output" data-testid="commit-output" style="background: #0f172a; color: #38bdf8; padding: 10px; border-radius: 6px; display: none;"></pre>
    </div>

    <div class="card">
        <h2>File Inventory</h2>
        <ul class="file-list" id="file-list" data-testid="file-list"></ul>
    </div>

    <script type="module" src="/dev/upload-harness/harness.js"></script>
</body>
</html>
