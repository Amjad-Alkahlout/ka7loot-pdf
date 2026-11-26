# Ka7loot PDF

Ka7loot PDF is a bilingual Laravel application for private PDF and image workflows. Its six migrated tools use one resumable API upload system, shared session ownership and manifest handling, server-generated previews, and the existing processing and secure-download lifecycle.

Created and maintained by **Amjad Alkahloot**. The application provides English and Arabic interfaces, including right-to-left layout support.

## Tools

| Tool | Inputs and limits | Main options and output |
| --- | --- | --- |
| **Split PDF** | One PDF, up to 50 MiB by default | Split by page range, every N pages, or individual pages; preview pages and download generated parts. |
| **Merge PDF** | 2–50 PDFs, each up to 50 MiB, 100 MiB total by default | Reorder and remove inputs before merging; output is a merged PDF. |
| **Compress PDF** | One PDF up to 50 MiB | Low, Recommended, or Extreme preset; target size with quality priority requires Ghostscript. Output remains PDF. |
| **HEIC to PDF** | HEIC/HEIF, up to 50 files and 25 MiB each by default | Page size, orientation, and margin; converts the selected images into a PDF. HEIC input is limited to 100 megapixels by default. |
| **JPG to PDF** | JPG/JPEG, PNG, or WebP; up to 50 files and 25 MiB each by default, 100 MiB total | Preserve ordering; choose A4, Letter, Legal, or Fit page size, portrait/landscape/automatic orientation, and 0–50 mm margin. |
| **Compress Image** | One JPEG/JPG, PNG, or WebP up to 25 MiB by default; 50 megapixels maximum | Low, Recommended, or Extreme preset, or a target size with Max quality, Balanced, or Smallest priority. The input extension is retained. |

The default shared upload profiles are in [`config/uploads.php`](config/uploads.php); size and batch defaults can be changed with the `FP_MAX_*` variables listed below. Validation checks the uploaded content as well as the supplied name and MIME type. Additional tools remain available in the application; this README focuses on the six tools consolidated on the shared upload architecture.

### Compression presets

Image compression presets use quality values 85 (Low), 70 (Recommended), and 50 (Extreme). PDF presets use Ghostscript `/printer`, `/ebook`, and `/screen` settings respectively when the binary is available. Compress Image target-size processing accepts `max_quality`, `balanced`, or `smallest` priority; it may return the closest safe result when the requested size cannot be reached. Compress PDF target-size mode requires Ghostscript.

## Architecture

The six tools use the same API upload infrastructure. Tool-specific Livewire components validate options and dispatch the existing processing lifecycle; file bytes are uploaded through the shared upload API rather than Livewire temporary uploads.

```mermaid
sequenceDiagram
    actor User
    participant UI as UploadQueue + Alpine UI
    participant API as UploadSessionController
    participant Session as UploadSessionService / manifest
    participant Preview as Thumbnail jobs and endpoints
    participant Tool as Tool component
    participant Worker as Processing queue
    participant Download as Private download endpoint

    User->>UI: Select files and options
    UI->>API: Create owned upload session
    API->>Session: Create profile-scoped manifest
    UI->>API: Upload file bytes
    API->>Session: Validate content and record file
    API->>Preview: Dispatch configured preview/thumbnail job
    UI->>API: Poll manifest and retrieve preview
    User->>Tool: Commit ordered file IDs and options
    Tool->>Session: Verify ownership and resolve server-owned files
    Tool->>Worker: Dispatch or process FileJob
    Worker-->>Tool: Record job state and private output
    User->>Download: Fetch authorized expiring download
```

### Shared upload and preview lifecycle

- `UploadQueue` and `upload-queue.js` manage transfer progress, cancellation, session state, and reset behavior. Alpine integration binds that state to each tool page.
- `UploadSessionController` and `UploadSessionService` create, retrieve, expire, and consume upload sessions. The manifest is scoped to a tool profile and an authenticated user or guest session owner.
- `UploadContentValidator` checks allowed extensions, actual content/MIME, file count, and byte limits. `UploadedFileResolver` resolves only files recorded in the owned manifest; clients do not provide arbitrary filesystem paths.
- Preview and thumbnail generation reuse `GenerateUploadThumbnailJob`, `UploadThumbnailService`, `PdfThumbnailService`, and the shared private preview/thumbnail endpoints. PDF page previews use the existing PDF renderer; supported image inputs use the shared image derivative path.
- Upload parts, previews, and processed outputs are stored on private Laravel disks. Preview and download routes enforce session/job ownership. Download links are tokenized and rate limited; processed files expire according to retention settings and can be deleted sooner through the existing delete action.
- Processing uses the existing `ProcessFileJob` and tool-specific PDF/image services. Queue routing is controlled by `config/fileprocessor.php`; heavy work uses `heavy`, ordinary work uses `default`, and preview generation uses `thumbnails` by default.

There is no per-tool Livewire/API driver switch for these six tools. Their upload views use the shared API uploader.

## Technology and prerequisites

Verified project constraints and package majors:

- PHP `^8.3` (the tested host runtime for the latest verification was PHP 8.5.12).
- Laravel Framework `^13.0`; Livewire `3.8.*`.
- Composer and Node.js/npm. The project uses Vite 7, Tailwind CSS 4, and Playwright 1.65 for browser tests.
- GD, Fileinfo, EXIF, Intl, Zip, and a PDO driver for the selected database. SQLite is the default local database; MySQL is supported.
- Ghostscript enables deeper PDF compression and PDF target-size compression. Poppler (`pdftoppm`) is used for PDF page previews/rendering. They are external system binaries, not Composer packages.
- Node is used by some image/HEIC processing paths. HEIC conversion additionally requires the project’s Node conversion implementation and supported runtime dependencies.

Install the exact package versions recorded in `composer.lock` and `package-lock.json` rather than relying on floating global package versions.

## Local development setup

### 1. Install dependencies and configure the environment

From the repository root:

```bash
composer install
npm install
```

Create a local environment file and key. The example configuration uses SQLite and database-backed sessions, cache, and queue:

```bash
cp .env.example .env
php artisan key:generate
```

On PowerShell, use `Copy-Item .env.example .env` instead of `cp` if needed. Create the SQLite file if it is absent, then apply migrations:

```powershell
New-Item -ItemType File -Path database/database.sqlite -Force
php artisan migrate
```

For MySQL, set `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD` in `.env`; ensure `pdo_mysql` is enabled. Never commit `.env` or real credentials.

### 2. Build assets and run the application

```bash
npm run build
```

For development, run the following in separate terminals:

```bash
php artisan serve
php artisan queue:work --queue=heavy,default,thumbnails --tries=2 --max-time=3600 --sleep=1
npm run dev
```

The Composer development script starts the local server, a worker listening on all three queues, the log tail, and Vite together:

```bash
composer run dev
```

Keep a queue worker running for asynchronous file processing and previews. In a production deployment, the repository’s Compose definitions separate the `heavy,default` worker from the dedicated `thumbnails` worker; see [`compose.yaml`](compose.yaml) and [`deploy/azure/compose.yaml`](deploy/azure/compose.yaml). Do not expose the Compose web service directly without reviewing its loopback binding and deployment proxy configuration.

### 3. Optional Clerk setup

Authentication is provided by Clerk. The application can run locally without configuring Clerk; to enable sign-in, provide the appropriate publishable key, JWT verification key, issuer, authorized parties, secret key, and API URL in `.env`. The variable names and defaults are documented in [`.env.example`](.env.example) and [`config/clerk.php`](config/clerk.php). Configure sign-in methods and allowed application origins in Clerk. Do not put real keys in source control.

### 4. Optional system binaries

Use the system capability check to see which external binaries are found:

```bash
php artisan app:check-system-binaries
```

Set `FP_GHOSTSCRIPT_PATH`, `FP_POPPLER_PATH`, or `FP_NODE_PATH` when the binary is not discoverable through `PATH`. A missing optional binary can disable the capability that depends on it; it does not replace the application’s PHP dependencies.

## Configuration reference

The canonical settings are in `config/uploads.php`, `config/fileprocessor.php`, `config/queue.php`, and `config/clerk.php`. Important environment values include:

| Variable | Default | Use |
| --- | --- | --- |
| `DB_CONNECTION` | `sqlite` | Laravel database driver. |
| `QUEUE_CONNECTION` | `database` | Queue backend. A worker must listen to queues used by jobs. |
| `SESSION_DRIVER` | `database` | Browser session storage; guest upload ownership is tied to the Laravel session. |
| `FP_MAX_PDF_SIZE_KB` | `51200` | Maximum PDF size per file (50 MiB in the UI/profile wording). |
| `FP_MAX_IMAGE_SIZE_KB` | `25600` | Maximum image size per file (25 MiB). |
| `FP_MAX_BATCH_FILES` | `50` | Shared batch cap used by multi-file profiles. |
| `FP_MAX_TOTAL_BATCH_KB` | `102400` | Maximum combined upload bytes (100 MiB). |
| `UPLOADS_DISK` / `UPLOADS_DIRECTORY` | `local` / `uploads` | Private disk and base directory for upload sessions. |
| `UPLOADS_SESSION_TTL_MINUTES` | `120` | Open upload-session lifetime. |
| `UPLOADS_CONSUMING_TTL_MINUTES` | `360` | Consuming-session lifecycle limit. |
| `UPLOADS_PART_TTL_MINUTES` | `30` | Incomplete upload-part retention. |
| `UPLOADS_PREVIEW_QUEUE` / `UPLOADS_THUMB_QUEUE` | `thumbnails` | Queue names for preview and thumbnail jobs. |
| `FP_DEFAULT_QUEUE` / `FP_HEAVY_QUEUE` | `default` / `heavy` | Ordinary and heavy processing queue names. |
| `FP_FILE_RETENTION_MINUTES` | `60` | Processed-file retention. |
| `FP_PREVIEW_CACHE_RETENTION_MINUTES` | `120` | Preview derivative retention. |
| `UPLOADS_HEIC_MAX_MEGAPIXELS` | `100` | HEIC/HEIF dimension limit. |
| `FP_DAILY_GUEST_FILES` / `FP_DAILY_AUTH_FILES` | `20` / `50` | Daily processing quotas; tool applicability is defined in `config/uploads.php`. |

To override values, copy `.env.example` and inspect the configuration files for any supported optional environment key. After changing environment values in a cached deployment, run `php artisan config:clear`; production deployments may then rebuild the cache with `php artisan config:cache`.

## Tool use

Open the corresponding route in the application:

| Tool | Route |
| --- | --- |
| Split PDF | `/split-pdf` |
| Merge PDF | `/merge-pdf` |
| Compress PDF | `/compress-pdf` |
| HEIC to PDF | `/heic-to-pdf` |
| JPG to PDF | `/jpg-to-pdf` |
| Compress Image | `/compress-image` |

Select or drop files, wait for upload and shared previews, configure the tool’s options, then start processing. Multi-file tools retain the displayed order. Remove individual files or use **Clear All** to reset the operation; each tool returns to an empty upload state so another batch can begin without a page reload. Completed jobs expose their private download through the application’s download flow.

## Security, validation, and privacy

- Upload endpoints are web routes protected by Laravel session/CSRF middleware and rate limits. Upload sessions and their files are tied to the authenticated owner or guest session.
- Every commit resolves file IDs through the server-side manifest and validates ownership; client-supplied paths are not trusted. File content, type, extension, count, and size are checked before processing.
- Original inputs and generated derivatives are kept on private storage. Preview and download responses pass through authorization checks rather than exposing storage paths as public URLs.
- Upload sessions are consumable and expire. Generated files and preview caches have configured retention; scheduled cleanup should run in deployments.
- Clerk credentials and database credentials belong only in the deployment environment. Avoid logging or publishing tokens and uploaded file content.

## Project structure

```text
app/Http/Controllers/       HTTP upload, preview, auth, and download endpoints
app/Livewire/Tools/         Tool-specific option validation and job dispatch
app/Services/Upload/        Shared upload session, resolver, validation, preview services
app/Jobs/                   Preview and file-processing queue jobs
app/Services/Pdf/           PDF conversion, merge, split, and compression services
app/Services/Image/         Image compression and conversion services
config/uploads.php          Upload profiles, ownership lifecycle, preview queues
resources/js/uploads/       UploadQueue and shared Alpine/browser lifecycle
resources/views/livewire/   Tool screens and shared upload UI partials
tests/Feature/              API, authorization, lifecycle, and behavior tests
tests/Unit/                 Processing service and utility tests
tests/js/                   Node test suite for upload queue behavior
tests/e2e-app/              Playwright browser workflows
```

## Tests and browser verification

Run PHP tests with the PHP version required by `composer.json`:

```bash
php artisan test
```

Run the JavaScript upload tests:

```bash
npm run test:js
```

Run Playwright browser tests using the configured E2E environment:

```bash
npm run test:e2e
```

The Playwright configuration starts and stops the app/test worker as defined in `tests/e2e/global-setup.js` and `tests/e2e/global-teardown.js`; inspect the selected project and environment before running it. An individual spec can be selected with Playwright’s `--` arguments, for example:

```bash
npm run test:e2e -- tests/e2e-app/c11-compress-image-consecutive.spec.js
```

The test database and runtime must meet the project’s PHP and extension requirements. Tests that exercise PDF rendering or deeper compression can depend on Poppler or Ghostscript. Browser tests may also rely on available browser binaries and local environment setup.

## Operations and limitations

- Run workers for `heavy`, `default`, and `thumbnails` in local development. Production Compose separates processing and thumbnail queues; ensure both worker services are deployed and share the application storage/database.
- Configure the Laravel scheduler in deployment so expiring uploads, outputs, and analytics are pruned.
- PDF rendering and some compression modes require external binaries. Check availability with `app:check-system-binaries`.
- Compress Image rejects images above 50 megapixels before processing; HEIC/HEIF has a separate configured 100-megapixel content guard.
- Upload size limits must also fit PHP/web-server request limits and available worker memory. Tune infrastructure limits in line with the profile settings.
- Some additional image tools rely on model downloads or configured background-removal engines; their requirements are outside these six upload-migrated workflows.

## Development guidelines

- Keep the six migrated tools on `UploadQueue`, the shared upload session/manifest, shared preview endpoints, and the existing file-processing lifecycle. Do not add tool-specific upload or preview managers.
- Keep tool validation and processing options in their tool component/service. Modify shared upload infrastructure only for a demonstrated cross-tool requirement and add regression coverage for every affected profile.
- Preserve private storage and ownership checks for both originals and derivatives. Do not trust browser-supplied paths, MIME values, or session identifiers without server validation.
- Add focused PHP, JavaScript, and Playwright coverage for behavior changes. Keep tests sequential when they share a database, queue, or filesystem.
- Update this README and the relevant operational docs when supported commands or architecture change.

## License and contact

The Composer project metadata declares MIT. Contact: [akahloot2005@gmail.com](mailto:akahloot2005@gmail.com). GitHub: [Amjad-Alkahlout](https://github.com/Amjad-Alkahlout).
