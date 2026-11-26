# Shared Upload API Operations

The Split PDF, Merge PDF, Compress PDF, HEIC to PDF, JPG to PDF, and Compress Image tools use the shared API upload architecture. Their upload views do not expose a per-tool Livewire/API driver switch.

## Architecture and ownership

The browser upload queue creates a profile-scoped session through `UploadSessionController`, uploads file bytes to the session endpoints, and polls the shared manifest. `UploadSessionService` binds a session to the signed-in user or guest Laravel session. The manifest records server-owned file metadata and upload state. Before processing, the tool component resolves the ordered file IDs through `UploadedFileResolver`, verifies ownership and state, validates the actual content, and dispatches the existing file-processing lifecycle.

Uploads and derivatives are stored on the private disk configured by `UPLOADS_DISK` (default `local`) beneath `UPLOADS_DIRECTORY` (default `uploads`). Preview and thumbnail retrieval use the authenticated/guest-owned shared endpoints. Processed outputs use the existing private download route and retention/cleanup lifecycle.

## Configuration

Relevant settings are in `config/uploads.php`, `config/fileprocessor.php`, `config/queue.php`, and `.env.example`.

| Variable | Default | Purpose |
| --- | --- | --- |
| `UPLOADS_DISK` | `local` | Private Laravel disk for API upload files. |
| `UPLOADS_DIRECTORY` | `uploads` | Upload session storage directory. |
| `UPLOADS_SESSION_TTL_MINUTES` | `120` | Open session lifetime. |
| `UPLOADS_CONSUMING_TTL_MINUTES` | `360` | Session consumption lifecycle limit. |
| `UPLOADS_PART_TTL_MINUTES` | `30` | Incomplete parts retention. |
| `UPLOADS_ORPHAN_GRACE_MINUTES` | `60` | Grace period used by orphan cleanup. |
| `UPLOADS_UPLOADING_STALE_SECONDS` | `180` | Upload considered stale after no progress. |
| `UPLOADS_PREVIEW_QUEUE` | `thumbnails` | Queue for shared preview generation. |
| `UPLOADS_THUMB_QUEUE` | `thumbnails` | Queue for thumbnail generation. |
| `UPLOADS_PREVIEW_POLL_TIMEOUT_SECONDS` | `45` | Frontend preview polling no-progress timeout. |
| `UPLOADS_THUMB_POLL_TIMEOUT_SECONDS` | `45` | Frontend thumbnail polling no-progress timeout. |
| `UPLOADS_HEIC_MAX_MEGAPIXELS` | `100` | HEIC/HEIF content dimension guard. |
| `FP_MAX_PDF_SIZE_KB` | `51200` | PDF per-file limit. |
| `FP_MAX_IMAGE_SIZE_KB` | `25600` | Image per-file limit. |
| `FP_MAX_BATCH_FILES` | `50` | Multi-file profile file-count limit. |
| `FP_MAX_TOTAL_BATCH_KB` | `102400` | Total bytes for multi-file profiles. |
| `FP_DEFAULT_QUEUE` / `FP_HEAVY_QUEUE` | `default` / `heavy` | Processing queue names. |

Per-tool extensions, MIME types, and count/size limits are defined in the `profiles` section of `config/uploads.php`. Do not reintroduce legacy/API driver variables; these tools use the shared API path.

## Queue workers

Local development and the Composer `dev` script use a worker listening on the processing and thumbnail queues:

```bash
php artisan queue:work --queue=heavy,default,thumbnails --tries=2 --max-time=3600 --sleep=1
```

The root `compose.yaml` uses a combined worker for `heavy,default,thumbnails`. The Azure Compose definition separates processing (`heavy,default`) and thumbnail (`thumbnails`) workers. All relevant workers must use the same database/queue backend and shared private storage as the application service.

## Deployment checks

Before deployment, ensure migrations have been applied, the configured upload disk is private and writable, web server/PHP request-body limits accommodate the largest enabled profile, and workers are consuming the configured queue names. `php artisan uploads:doctor` can check upload storage, schema, and configured queue health when its dependencies and database are available.

For Nginx/PHP-FPM deployments, set request size and timeouts in accordance with the largest permitted profile and the expected network conditions. Keep request buffering and storage private unless the deployment’s security review establishes another safe configuration. Do not expose storage paths as public URLs.

## Retry and failure behavior

The shared processing lifecycle tracks job state and differentiates deterministic input/validation failures from retryable transient failures. Clients should reconcile the session manifest and job status after an ambiguous network timeout before retrying a commit. The API and job lifecycle must prevent ownership bypass and duplicate processing; do not implement client retries that create a second independent session blindly.

## Cache and retention

- Upload sessions, incomplete parts, and derivatives have independent configured lifetimes.
- Processed outputs and PDF preview cache use `config/fileprocessor.php` retention settings.
- The Laravel scheduler should run regularly in deployment so scheduled cleanup executes. The `app:cleanup-expired` command can also be run explicitly.
- `/csrf-token` is the application’s fresh CSRF token endpoint for clients recovering from CSRF expiry; keep it private/no-store as configured.

## Guest rate limiting

`GUEST_IP_HOURLY_LIMIT` defaults to `0` (disabled). If enabled, review trusted-proxy configuration for the deployment first; misconfigured proxy trust can group unrelated clients behind a proxy/NAT under the same apparent address. This limiter applies to guest file reservations, not session creation, binary upload, or manifest reads.

## Operational verification

After deploying, verify session creation and retrieval, a small upload for each enabled profile, preview/thumbnail retrieval, processing queue completion, download authorization, and cleanup. Check both guest session ownership and authenticated ownership where sign-in is enabled. Confirm the workers consume `heavy`, `default`, and `thumbnails` according to the deployed topology.
