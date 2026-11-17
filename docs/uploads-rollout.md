# Dedicated Upload API Rollout & Operations Manual

This document details the production rollout, operations, web server configuration, worker requirements, and rollback procedures for the dedicated upload module introduced in Phase 5.

---

## 1. Architecture Overview

The dedicated upload module replaces Livewire's legacy file upload mechanism with a direct RESTful upload endpoint designed for high concurrency, robust chunk/file streaming, resumability, and automatic background thumbnail generation.

### Driver Architecture
Each tool's upload driver is governed by the `config/uploads.php` configuration file and controlled via environment variables:

| Environment Variable | Configuration Key | Default | Description |
| :--- | :--- | :--- | :--- |
| `UPLOADS_DRIVER_HEIC_TO_PDF` | `uploads.drivers.heic_to_pdf` | `livewire` | Controls whether HEIC to PDF uses `livewire` or `api` |
| `UPLOADS_DRIVER_JPG_TO_PDF` | `uploads.drivers.jpg_to_pdf` | `livewire` | Controls JPG to PDF upload driver |
| `UPLOADS_DRIVER_MERGE_PDF` | `uploads.drivers.merge_pdf` | `livewire` | Controls Merge PDF upload driver |
| `UPLOADS_DRIVER_COMPRESS_PDF` | `uploads.drivers.compress_pdf` | `livewire` | Controls Compress PDF upload driver |

When a tool driver is set to `livewire`, the tool operates with the existing Livewire upload mechanism. When set to `api`, the tool renders the reactive `apiUploader` Alpine.js interface and communicates with the dedicated upload endpoints under `/uploads/sessions`.

---

## 2. Environment Configuration

In `.env`:

```env
# Enable dedicated API upload driver per tool
UPLOADS_DRIVER_HEIC_TO_PDF=api
UPLOADS_DRIVER_JPG_TO_PDF=api
UPLOADS_DRIVER_MERGE_PDF=api

# Upload Module Settings
UPLOADS_DISK=local
UPLOADS_DIRECTORY=uploads
UPLOADS_SESSION_TTL_MINUTES=120
UPLOADS_CONSUMING_TTL_MINUTES=360
UPLOADS_PART_TTL_MINUTES=30
UPLOADS_ORPHAN_GRACE_MINUTES=60
UPLOADS_UPLOADING_STALE_SECONDS=180
```

---

## 3. Background Worker Configuration

Preview/thumbnail generation (for HEIC and other image files) and file processing jobs run asynchronously via Laravel queues.

### Worker Command
Run the queue worker with explicit flags for `heavy`, `default`, and `thumbnails` queues:

```bash
php artisan queue:work --queue=heavy,default,thumbnails --tries=2 --max-time=3600 --sleep=1
```

### Process Priority
To prevent CPU-intensive image decoding and thumbnail/preview generation from starving web request threads:

- **Linux / systemd**:
  Run the worker under `nice -n 10` or configure `Nice=10` in the systemd service file:
  ```ini
  [Unit]
  Description=Laravel Queue Worker
  After=network.target

  [Service]
  User=www-data
  Group=www-data
  Restart=always
  Nice=10
  ExecStart=/usr/bin/php /var/www/pdf-project/artisan queue:work --queue=heavy,default,thumbnails --tries=2 --max-time=3600 --sleep=1

  [Install]
  WantedBy=multi-user.target
  ```

- **Windows**:
  Run worker processes with BelowNormal priority:
  ```powershell
  $p = Start-Process php -ArgumentList 'artisan','queue:work','--queue=heavy,default,thumbnails','--tries=2','--max-time=3600','--sleep=1' -PassThru
  $p.PriorityClass = [System.Diagnostics.ProcessPriorityClass]::BelowNormal
  ```

### Production Multi-Service Worker Topology (`compose.yaml` / Azure Container Apps)
In production, queue workers are partitioned into two distinct services to insulate file processing jobs from thumbnail decoding:
1. **Primary Worker (`worker`)**:
   - Queues: `--queue=heavy,default`
   - Handles asynchronous PDF manipulation, conversion, and heavy processing jobs.
2. **Thumbnail Worker (`worker-thumbnails`)**:
   - Queues: `--queue=thumbnails --sleep=1 --max-time=3600 --max-jobs=500`
   - CPU-governed with `nice -n 10` (single replica) to decode HEIC/image previews without resource contention.

### Development & Local Worker Topology
In local development, CI, and test scripts (`composer.json`, `scripts/dev-worker.ps1`, `tests/e2e/global-setup.js`), a unified worker process is used:
```bash
php artisan queue:work --queue=heavy,default,thumbnails --tries=2 --max-time=3600 --sleep=1
```

---

## 4. Deployment Pre-Flight Checks (`uploads:doctor`) & Heartbeat Monitoring

Before deploying or switching tool upload drivers to `api`, execute the read-only pre-flight doctor check:

```bash
php artisan uploads:doctor
```

This command inspects:
1. **Database Migrations**: Verifies `upload_sessions` and `upload_files` tables exist along with required columns (`attempt_token`, `last_progress_at`).
2. **Upload Disk Writability**: Verifies the configured `uploads.disk` and upload directory are writable by creating, validating, and removing a temporary probe file.
3. **Driver Flags**: Validates that all tool drivers configured under `config/uploads.php` contain valid values (`livewire` or `api`).
4. **Queue Worker Health & Heartbeats**:
   - Checks whether pending jobs older than 60 seconds exist on any queue.
   - When queue heartbeat monitoring is enabled (`config('uploads.heartbeat.enabled')`, env `UPLOADS_QUEUE_HEARTBEAT=true`), scheduled `QueueHeartbeatJob` instances write `queue_heartbeat:<queue>` timestamps every minute.
   - `uploads:doctor` inspects each monitored queue (`config('uploads.heartbeat.queues')`) and outputs a warning if a queue's heartbeat is missing or older than 180 seconds.

**Exit Code**: Exits `0` on success. Exits `1` on failure (e.g. missing migrations, read-only disk, or invalid driver configuration).

---

## 5. Queue Retry & Failure Classification (`ProcessFileJob`)

`ProcessFileJob` enforces strict distinction between deterministic and transient errors:
- **Max Tries & Backoff**: Configured via `config('fileprocessor.queues.job_max_retries', 3)` with exponential backoff `$backoff = [5, 20]`.
- **Deterministic Failures**: Errors caused by corrupt input files, password-protected/encrypted PDFs, invalid file contents, unsupported fonts, or daily quota limits (`InvalidArgumentException`, `UnsupportedPdfFontException`, `DailyQuotaExceededException`, and FPDI parser exceptions) fail immediately on attempt 1. The job releases quota idempotently and invokes `$this->fail($e)` without consuming retry attempts.
- **Transient Failures**: Network timeouts, database deadlocks, or transient I/O errors log a warning and rethrow without updating job status. Intermediate attempts remain in `PROCESSING` status (never falsely displaying `FAILED` to the user). The final state transition to `FAILED` and idempotent quota release is handled in `failed()`.

---

## 6. Cache Policies & TTLs

1. **PDF Preview Cache**:
   - Governed by `config('fileprocessor.retention.preview_cache_retention_minutes')` (env `FP_PREVIEW_CACHE_RETENTION_MINUTES`, default `120` minutes).
   - Cleaned up periodically by `php artisan app:cleanup-expired`.
2. **Clerk Profile Cache**:
   - Governed by `config('auth.clerk.profile_cache_ttl')` (default `300` seconds).
   - Only necessary user identity fields (`id`, `first_name`, `last_name`, `email_addresses`) are stored.
   - Missing or unresolvable profiles are negative-cached for 30 seconds (`auth.clerk.profile_negative_cache_ttl`) using a sentinel record (`['__clerk_not_found' => true]`) to prevent repeated HTTP hammering.
   - Profile cache entries are immediately purged on user logout and account deletion via `ClerkSessionService::forgetProfile()`.
3. **CSRF Token Endpoint**:
   - `/csrf-token` returns `Cache-Control: no-store, private` to prevent intermediate caching and ensure fresh token acquisition upon 419 recovery.

---

## 7. Web Server (Nginx & PHP-FPM) Configuration

### Nginx Location Block
For `/uploads/sessions/*/files/*`, configure specific buffering, timeout, and upload body limits:

```nginx
# Dedicated Upload API Location
location ~* ^/uploads/sessions/[^/]+/files/[^/]+$ {
    # Match application file limits (50MB file size + headers)
    client_max_body_size 51m;
    client_body_timeout 120s;

    # Keep request buffering ON: Nginx buffers incoming client chunks before
    # handing off to PHP-FPM, insulating worker processes from slow clients.
    fastcgi_request_buffering on;

    include fastcgi_params;
    fastcgi_pass unix:/var/run/php/php8.3-fpm-uploads.sock;
    fastcgi_param SCRIPT_FILENAME $document_root/index.php;
    fastcgi_read_timeout 120s;
}
```

### Dedicated PHP-FPM Pool
It is recommended to define a dedicated PHP-FPM pool (`php8.3-fpm-uploads.sock`) for upload endpoints:

```ini
; /etc/php/8.3/fpm/pool.d/uploads.conf
[uploads]
user = www-data
group = www-data
listen = /var/run/php/php8.3-fpm-uploads.sock
listen.owner = www-data
listen.group = www-data

pm = static
pm.max_children = 4
pm.max_requests = 1000

request_terminate_timeout = 180s
```

---

## 8. Rollback Procedure

The rollout is completely reversible and requires zero code deployment to roll back.

### Instant Rollback to Livewire Flow:
1. Update `.env` to revert any or all tools to the `livewire` driver:
   ```env
   # Roll back individual tools as needed, or all together:
   UPLOADS_DRIVER_HEIC_TO_PDF=livewire
   UPLOADS_DRIVER_JPG_TO_PDF=livewire
   UPLOADS_DRIVER_MERGE_PDF=livewire
   ```
2. Clear/reload configuration cache:
   ```bash
   php artisan config:clear
   ```
3. Reload PHP-FPM:
   ```bash
   sudo systemctl reload php8.3-fpm
   ```

### State Safety during Rollback:
- Active in-flight Livewire uploads will continue on the legacy pipeline.
- Existing files stored in `storage/app/uploads/` from API sessions will naturally expire and be pruned by `php artisan uploads:prune` without affecting user quotas.
- Database records in `upload_sessions` and `upload_files` maintain relational integrity and will be reclaimed automatically.

---

## 9. Guest IP Rate Limiting

The guest IP hourly rate limiter (`quota.guest_ip_hourly_limit`, env `GUEST_IP_HOURLY_LIMIT`, default `0` = disabled) protects the system against cookie-clearing quota abuse loops by counting guest file reservations per IP / subnet (/64 for IPv6).

> [!WARNING]
> Do not enable `GUEST_IP_HOURLY_LIMIT` unless the trusted-proxy configuration was verified in the target environment. If trusted proxies are misconfigured, multiple legitimate users behind reverse proxies or NAT gateways may be erroneously grouped into a single IP. The recommended minimum when enabled is 200 per hour (e.g., a university NAT).
>
> The limiter is consulted ONLY when a guest file job is reserved (never at session creation, binary PUT, or manifest polling). Authenticated users are never restricted by this limiter.

