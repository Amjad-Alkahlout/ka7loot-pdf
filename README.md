# Ka7loot PDF

Ka7loot PDF is a full-featured, bilingual (English & Arabic with full RTL support) web platform for private, client- and server-side PDF and image workflows. Built on Laravel 13, Livewire 3, and Tailwind CSS 4, it provides 17 dedicated tools ranging from document merging and splitting to cryptographic protection, interactive document signing, in-place PDFium text editing, and AI-assisted background removal.

Created and maintained by **Amjad Alkahloot**.

---

## Table of Contents

- [Project Overview](#project-overview)
- [Complete Tool Catalog](#complete-tool-catalog)
  - [PDF Manipulation & Organization](#pdf-manipulation--organization)
  - [PDF Conversion & Rasterization](#pdf-conversion--rasterization)
  - [PDF Security & Signing](#pdf-security--signing)
  - [Interactive PDF Editing](#interactive-pdf-editing)
  - [PDF & Image Compression](#pdf--image-compression)
  - [Image Processing & Conversion](#image-processing--conversion)
  - [Image Background Removal & Replacement](#image-background-removal--replacement)
- [Architecture & Migration Status](#architecture--migration-status)
- [Shared Upload Architecture](#shared-upload-architecture)
- [Processing Architecture & Queue Worker Topology](#processing-architecture--queue-worker-topology)
- [Security, Privacy & File Lifecycle](#security-privacy--file-lifecycle)
- [Authentication & User Management](#authentication--user-management)
- [Technology Stack](#technology-stack)
- [Project Directory Structure](#project-directory-structure)
- [Installation & Local Development Setup](#installation--local-development-setup)
- [Testing](#testing)
- [Configuration Reference](#configuration-reference)
- [License & Contact](#license--contact)

---

## Project Overview

Ka7loot PDF is designed around strict privacy, performance, and transparency:

- **Ephemeral File Storage**: Uploaded files and generated outputs are stored on private, non-public disks. Files are automatically expired and deleted after 60 minutes, or instantly deleted by the user via a single click.
- **Bilingual by Design**: Every tool supports both English (LTR) and Arabic (RTL) with culturally accurate translations, RTL-aware workflow steppers, and Arabic typography reshaping.
- **Dual Processing Topology**: Lightweight workflows process efficiently with instant interactive feedback, while compute-intensive operations (PDF rasterization, multi-pass target compression, background removal) run asynchronously on background worker queues.
- **Architectural Modernization**: Six core tools have been consolidated onto a shared, resumable, API-only upload architecture with chunked streaming and server-generated thumbnails; the remaining eleven tools operate on Livewire's processing architecture and are scheduled for systematic migration.

---

## Complete Tool Catalog

The platform provides **17 specialized tools**, cataloged below by operational domain:

### PDF Manipulation & Organization

| Tool | Route | Inputs & Limits | Key Capabilities | Engine / Status |
| --- | --- | --- | --- | --- |
| **Split PDF** | `/split-pdf` | 1 PDF, up to 50 MiB | Split by page ranges, every N pages, or into individual single-page documents; multi-page thumbnail grid with page inspection modal; downloadable individually or as a `.zip` bundle. | FPDI / **Consolidated (API)** |
| **Merge PDF** | `/merge-pdf` | 2–50 PDFs, up to 50 MiB each, 100 MiB total | Combine multiple documents; drag-and-drop reordering with keyboard fallbacks; individual page count inspection and removal. | FPDI / **Consolidated (API)** |
| **Organize PDF** | `/organize-pdf` | 1 PDF, up to 50 MiB | Interactive page grid; rotate individual pages (90°, 180°, 270°), reorder via drag-and-drop, delete/restore pages, and export reorganized document. | FPDI / *Pending Migration* |

### PDF Conversion & Rasterization

| Tool | Route | Inputs & Limits | Key Capabilities | Engine / Status |
| --- | --- | --- | --- | --- |
| **JPG to PDF** | `/jpg-to-pdf` | Up to 50 images (JPG, PNG, WebP), 25 MiB each, 100 MiB total | Convert images into a single PDF; page sizing (A4, Letter, Legal, Fit), orientation (Auto, Portrait, Landscape), customizable margins (0–50 mm); instant local client-side preview blobs. | FPDI / **Consolidated (API)** |
| **HEIC to PDF** | `/heic-to-pdf` | Up to 50 HEIC/HEIF files, 25 MiB each, 100 MiB total; 100 MP limit | Convert iOS/Apple HEIC photos into PDF; async dual-derivative thumbnails; page geometry controls; integrated daily quota enforcement. | Node/heic-convert / **Consolidated (API)** |
| **PDF to JPG** | `/pdf-to-jpg` | 1 PDF, up to 50 MiB | High-resolution rasterization of all PDF pages to JPEG images at 150 or 300 DPI; single-page image download or bundled `.zip` archive. | Poppler (`pdftoppm`) / *Pending Migration* |
| **PDF to PNG** | `/pdf-to-png` | 1 PDF, up to 50 MiB | Lossless rasterization of PDF pages to PNG format at 150 or 300 DPI; single-page image download or bundled `.zip` archive. | Poppler (`pdftoppm`) / *Pending Migration* |

### PDF Security & Signing

| Tool | Route | Inputs & Limits | Key Capabilities | Engine / Status |
| --- | --- | --- | --- | --- |
| **Protect PDF** | `/protect-pdf` | 1 PDF, up to 50 MiB | Standard password encryption; granular security permissions (toggle printing, content copying, and document modification). | QPDF / FPDI / *Pending Migration* |
| **Unlock PDF** | `/unlock-pdf` | 1 PDF, up to 50 MiB | Encryption verification and password-authenticated decryption; removes user/owner security locks. | QPDF / FPDI / *Pending Migration* |
| **Sign PDF** | `/sign-pdf` | 1 PDF, up to 50 MiB | Interactive document signing with three modes: Freehand Canvas Drawing, Typed Signature with signature fonts, or PNG/JPG Image Upload. Multi-page placement, resizing, and rotation. | TCPDF / FPDI / *Pending Migration* |

### Interactive PDF Editing

| Tool | Route | Inputs & Limits | Key Capabilities | Engine / Status |
| --- | --- | --- | --- | --- |
| **Edit PDF** | `/edit-pdf` | 1 PDF, up to 50 MiB | Native in-place text editing powered by PDFium via PHP FFI. Deep document inspection extracts text objects and bounding boxes; supports auto-fit replacement, font substitution, Arabic/RTL text reshaping, annotation overlays (text blocks, geometric shapes, highlights), zoom (50%–200%), and undo/redo stacks. | PDFium FFI / *Pending Migration* |

### PDF & Image Compression

| Tool | Route | Inputs & Limits | Key Capabilities | Engine / Status |
| --- | --- | --- | --- | --- |
| **Compress PDF** | `/compress-pdf` | 1 PDF, up to 50 MiB | Preset compression profiles (Low, Recommended, Extreme) or iterative Target Size compression (e.g. compress to exact 500 KB) with quality priority weighting (`max_quality`, `balanced`, `smallest`). | Ghostscript (`gs`) / **Consolidated (API)** |
| **Compress Image** | `/compress-image` | 1 JPG, PNG, or WebP up to 25 MiB; 50 MP limit | Preset quality profiles (Low 85, Recommended 70, Extreme 50) or Target Size compression with quality priorities. Preserves original format and dimensions where possible. | GD / Imagick / **Consolidated (API)** |

### Image Processing & Conversion

| Tool | Route | Inputs & Limits | Key Capabilities | Engine / Status |
| --- | --- | --- | --- | --- |
| **Convert Image** | `/convert-image` | 1 image (JPG, PNG, WebP, GIF, BMP, HEIC), up to 25 MiB | Cross-format conversion between standard web raster formats with dimension and transparency preservation. | GD / Imagick / *Pending Migration* |
| **Resize Image** | `/resize-image` | 1 image (JPG, PNG, WebP), up to 25 MiB | Custom dimension resizing with aspect ratio locking; fit modes: `contain` (letterbox), `cover` (crop), or `fill` (stretch). | GD / Imagick / *Pending Migration* |

### Image Background Removal & Replacement

| Tool | Route | Inputs & Limits | Key Capabilities | Engine / Status |
| --- | --- | --- | --- | --- |
| **Remove Background** | `/remove-background` | 1 image (JPG, PNG, WebP), up to 25 MiB | Automated subject isolation and background removal; supports multiple engines (Hybrid, MODNet ML, U2Net ML, Advanced flood-fill, and Color Sampling); adjustable tolerance and edge feathering. | Hybrid ML / GD / *Pending Migration* |
| **Change Background** | `/change-background` | 1 subject image + optional background image, up to 25 MiB | Isolates foreground subject and composites onto solid color presets, custom linear/diagonal gradients, or a user-uploaded background image. | Hybrid ML / GD / *Pending Migration* |

---

## Architecture & Migration Status

The application is undergoing a structured architectural consolidation:

```
+--------------------------------------------------------------------------+
|                       KA7LOOT PDF ARCHITECTURAL STATE                    |
+--------------------------------------------------------------------------+
|  CONSOLIDATED ON SHARED API UPLOAD ARCHITECTURE (6 Tools)                |
|  - Split PDF, Merge PDF, Compress PDF, HEIC to PDF, JPG to PDF,          |
|    Compress Image                                                        |
|  - Direct streamed binary chunking (PUT /uploads/sessions/...)           |
|  - Server-side UploadSession & UploadFile manifest tracking              |
|  - Framework-agnostic UploadQueue ES module + Alpine.js adapter          |
|  - Async dual-derivative preview & thumbnail worker pipeline             |
|  - Dedicated -api.blade.php views and api-uploader partials              |
|  - Standardized error codes, session recovery, and retry states          |
+--------------------------------------------------------------------------+
|  PENDING MIGRATION / REFACTOR ON BASELINE ARCHITECTURE (11 Tools)        |
|  - PDF to JPG, PDF to PNG, Organize PDF, Protect PDF, Unlock PDF,        |
|    Sign PDF, Edit PDF, Convert Image, Resize Image, Remove Background,   |
|    Change Background                                                     |
|  - Livewire WithFileUploads mechanism                                    |
|  - Legacy upload-progress.blade.php and workflow-stepper.blade.php       |
|  - Synchronous or ProcessFileJob queue dispatch                          |
|  - On-demand PdfPreviewController for page inspections                   |
+--------------------------------------------------------------------------+
```

---

## Shared Upload Architecture

For the consolidated tools, file ingestion is completely decoupled from Livewire component state:

```mermaid
sequenceDiagram
    actor User
    participant UI as UploadQueue (Alpine.js)
    participant API as UploadSessionController
    participant DB as UploadSession & Files Manifest
    participant Thumbs as GenerateUploadThumbnailJob
    participant Tool as Livewire Component (UsesApiUploads)
    participant Worker as ProcessFileJob (Queue Worker)
    participant Storage as Private Ephemeral Disk

    User->>UI: Selects or drops files
    UI->>API: POST /uploads/sessions (tool profile, file metadata)
    API->>DB: Create session & file records (state: open / pending)
    API-->>UI: Return session ID & upload instructions
    loop Each File (Concurrent Chunks)
        UI->>API: PUT /uploads/sessions/{id}/files/{fileId}
        API->>Storage: Stream directly to storage/app/uploads/{sessionId}/
        API->>DB: Mark file status = 'stored'
        API->>Thumbs: Dispatch thumbnail generation (thumbnails queue)
    end
    Thumbs->>Storage: Generate 160px & 320px JPEG derivatives
    UI->>API: Poll manifest status & retrieve thumbnail URLs
    User->>Tool: Configure options & Click Process
    Tool->>DB: Commit session & verify file ownership
    Tool->>Worker: Dispatch ProcessFileJob (heavy or default queue)
    Worker->>Storage: Read input, execute engine, write output
    Worker->>DB: Mark job COMPLETED & generate download token
    Tool-->>User: Present completed status & secure download button
```

### Key Shared Upload Features

1. **UploadQueue ES Module** (`resources/js/uploads/upload-queue.js`):
   - Standalone, zero-dependency browser upload manager.
   - Handles concurrency limits (default: 2), exponential backoff retries on 5xx/network errors, 429 rate-limit backoff, and 419 CSRF recovery via `/csrf-token`.
   - Protects against connection resets, late XHR responses, and aborted requests.
2. **Alpine.js Integration** (`resources/js/uploads/upload-queue-alpine.js`):
   - Reactive UI binding for dropzones, file lists, aggregate progress bars, error banners, and modal previews.
3. **Thumbnail & Preview Pipeline** (`app/Services/Upload/UploadThumbnailService.php`):
   - Generates two derivatives (160px grid thumbnail and 320px inspection preview) from a single decode pass.
   - PDFs are rendered via Poppler/Imagick; images composite transparency onto a crisp white background.
   - Page-by-page preview routes for multi-page documents: `/sessions/{session}/files/{clientFileId}/pages/{page}`.
4. **Session Recovery & Ownership Guard**:
   - Guests are bound by hashed session key (`guest_key = sha256(session_id)`); authenticated users are bound by Clerk `user_id`.
   - Strict attempt tokens (`attempt_token`) prevent late or superseded uploads from clobbering file manifests.

---

## Processing Architecture & Queue Worker Topology

File operations are routed based on workload intensity:

```
+-------------------------------------------------------------------------+
|                         QUEUE WORKER ROUTING                            |
+-------------------------------------------------------------------------+
|  Queue: thumbnails                                                      |
|  - GenerateUploadThumbnailJob (160px/320px upload derivatives)          |
+-------------------------------------------------------------------------+
|  Queue: heavy                                                           |
|  - ProcessFileJob with ToolType::PDF_TO_JPG                             |
|  - ProcessFileJob with ToolType::PDF_TO_PNG                             |
|  - ProcessFileJob with ToolType::COMPRESS_PDF (Ghostscript target mode) |
+-------------------------------------------------------------------------+
|  Queue: default                                                         |
|  - ProcessFileJob for Merge PDF, Split PDF, HEIC to PDF,                |
|    Compress Image, Resize Image, Convert Image, Background Removal      |
+-------------------------------------------------------------------------+
|  Synchronous Execution (Web Process)                                   |
|  - Protect PDF, Unlock PDF, Sign PDF, Edit PDF                          |
+-------------------------------------------------------------------------+
```

- **Concurrency Locks**: Jobs obtain a Redis/database cache lock (`Cache::lock("process_file_job:{$jobId}", 120)`) preventing duplicate execution.
- **Deterministic vs Transient Failure Classification**: `ProcessFileJob` distinguishes fatal input issues (corrupted files, invalid passwords, font errors) from transient environment issues. Fatal errors fail immediately on attempt 1 without exhausting retries.

---

## Security, Privacy & File Lifecycle

- **Private Storage**: No input or output files are placed in `public/storage`. All assets reside on the private `local` disk (`storage/app/uploads/` and `storage/app/secure_temp/`).
- **Tokenized Single-Use Downloads**: Downloads are served via signed controller routes (`/download/{token}/{fileId}`) protected by time limits and rate limiters (`FP_RATE_LIMIT_DOWNLOADS`).
- **Instant Deletion**: Users can click **Delete Now** to immediately wipe output directories and expire records.
- **Automated Lifecycle Pruning**:
  - Upload sessions expire after 120 minutes (`UPLOADS_SESSION_TTL_MINUTES`).
  - Unclaimed chunks expire after 30 minutes (`UPLOADS_PART_TTL_MINUTES`).
  - Processed outputs expire after 60 minutes (`FP_FILE_RETENTION_MINUTES`).
  - PDF preview caches expire after 120 minutes (`FP_PREVIEW_CACHE_RETENTION_MINUTES`).
  - Scheduled cleanup runs via `php artisan app:cleanup-expired` and `php artisan uploads:prune`.
- **Temporary QR Sharing**: Users can generate temporary QR download links (`/s/{token}`) with custom expiration (15m–24h) and maximum download caps.
- **Daily Quotas**:
  - Guests: 20 files per day.
  - Authenticated Users: 50 files per day.
  - Optional IP-based reservation limiter (`GUEST_IP_HOURLY_LIMIT`).

---

## Authentication & User Management

- **Clerk Authentication**: Integrated via `@clerk/clerk-js` on the frontend and JWT verification in `ResolveClerkUser` middleware.
- **Profile Caching**: User profiles are cached for 300 seconds (`auth.clerk.profile_cache_ttl`). Non-existent users are negative-cached for 30 seconds to prevent API hammering.
- **Logout Eviction**: Logging out immediately invalidates Clerk profile caches and resets guest quotas.
- **Account Deletion**: Full GDPR-compliant account deletion workflow (`AccountDeletionService`) purges user quotas, usage logs, active files, and database records.

---

## Technology Stack

### Backend
- **PHP**: `^8.3` (tested up to PHP 8.5)
- **Framework**: Laravel `^13.0`
- **Full-Stack UI**: Livewire `3.8.*`
- **PDF Manipulation**: `setasign/fpdi: ^2.6`, `setasign/fpdf: ^1.8`
- **Native PDF Editing**: PDFium via PHP FFI (`extension=ffi`)
- **Authentication**: `@clerk/clerk-js: ^6.42.3` & `firebase/php-jwt: ^6.11`
- **QR Codes**: `bacon/bacon-qr-code: ^3.0`
- **Database**: SQLite (default local) / MySQL (production)

### Frontend
- **Build Tool**: Vite `^7.0.7`
- **CSS Framework**: Tailwind CSS `^4.0.0`
- **Reactivity & Drag-and-Drop**: Alpine.js, SortableJS `^1.15.7`
- **Typography & Bidi**: `arabic-persian-reshaper: ^1.0.1`, `bidi-js: ^1.1.0`

### External Binaries & Services
- **Poppler** (`pdftoppm`): PDF page rendering and rasterization.
- **Ghostscript** (`gs`): High-efficiency PDF compression.
- **QPDF**: PDF encryption, decryption, and linearization.
- **Node.js**: HEIC conversion (`heic-convert`) and ML inference scripts.

---

## Project Directory Structure

```text
├── app/
│   ├── Actions/File/          # File sanitization and job dispatch actions
│   ├── Enums/                 # JobStatus, ToolType, ImageFit definitions
│   ├── Http/
│   │   ├── Controllers/       # Upload sessions, downloads, QR share, Clerk auth
│   │   └── Middleware/        # Clerk resolution, locale switching
│   ├── Jobs/                  # ProcessFileJob, GenerateUploadThumbnailJob, Heartbeat
│   ├── Livewire/Tools/        # Tool components (BaseToolComponent, UsesApiUploads)
│   ├── Models/                # UploadSession, UploadFile, FileJob, ProcessedFile, User
│   └── Services/
│       ├── Auth/              # ClerkSessionService
│       ├── File/              # Storage manager, daily quotas, archive ZIP generator
│       ├── Image/             # Image compression, resize, conversion, background removal
│       ├── Pdf/               # Merge, split, compress, sign, organize, PDFium FFI editor
│       ├── Share/             # TemporaryShareService (QR sharing)
│       └── Upload/            # UploadSessionService, resolver, content validator, thumbnails
├── config/
│   ├── fileprocessor.php      # Retention, limits, queues, background engines, binaries
│   └── uploads.php            # Upload profiles, TTLs, thumbnail queues, dimension guards
├── resources/
│   ├── js/
│   │   ├── uploads/           # UploadQueue ES module, Alpine component, local preview
│   │   ├── edit-pdf.js        # PDFium client canvas editor
│   │   └── sign-pdf.js        # Signature drawing and placement
│   └── views/
│       ├── layouts/           # App layout, header, footer, mobile drawer
│       ├── livewire/tools/    # Tool views (-api.blade.php and -component.blade.php)
│       │   └── partials/      # api-uploader components (dropzone, item-list, modals)
│       └── pages/             # Home, About, Contact, Privacy, Terms, Security
├── routes/
│   └── web.php                # Tool routes, upload endpoints, download handlers, sitemap
└── tests/
    ├── Feature/               # 60+ Laravel feature test suites
    ├── Unit/                  # Service, sanitization, and binary detector unit tests
    ├── js/                    # Node.js UploadQueue simulation & resilience tests
    └── e2e-app/               # Real-browser Playwright E2E scenarios
```

---

## Installation & Local Development Setup

### 1. Prerequisites
- **PHP**: `^8.3` with extensions: `pdo_sqlite`, `pdo_mysql`, `gd`, `fileinfo`, `exif`, `intl`, `zip`, `ffi`.
- **Node.js**: `^20.0` or `^22.0` and npm.
- **Composer**: `^2.5`.
- **System Binaries** (Optional but recommended):
  - **Poppler**: `choco install poppler -y` (Windows) / `brew install poppler` (macOS) / `sudo apt-get install poppler-utils` (Linux).
  - **Ghostscript**: `choco install ghostscript` (Windows) / `brew install ghostscript` (macOS) / `sudo apt-get install ghostscript` (Linux).

### 2. Installation Steps

Clone the repository and install dependencies:

```bash
git clone https://github.com/Amjad-Alkahlout/ka7loot-pdf.git
cd ka7loot-pdf

composer install
npm install
```

Configure environment file:

```bash
# On Linux / macOS:
cp .env.example .env

# On Windows PowerShell:
Copy-Item .env.example .env

php artisan key:generate
```

Initialize local database (SQLite default):

```bash
# On Windows PowerShell:
New-Item -ItemType File -Path database/database.sqlite -Force

# On Linux / macOS:
touch database/database.sqlite

php artisan migrate
```

Build frontend assets:

```bash
npm run build
```

Check detected system binaries:

```bash
php artisan app:check-system-binaries
```

### 3. Running Development Servers

Run the consolidated development environment via Composer:

```bash
composer run dev
```

Or run individual processes in dedicated terminal tabs:

```bash
# Terminal 1: Web server
php artisan serve

# Terminal 2: Queue worker (all queues)
php artisan queue:work --queue=heavy,default,thumbnails --tries=2 --max-time=3600 --sleep=1

# Terminal 3: Vite development server
npm run dev
```

Visit the application at `http://127.0.0.1:8000`.

---

## Testing

The project maintains comprehensive test coverage across PHP, JavaScript, and real-browser E2E:

### 1. PHP Full Test Suite
Executes unit, feature, and integration tests across all services, Livewire components, quotas, and upload pipelines:

```bash
php artisan test
```

*Baseline: 672 passed, 1 skipped, 5,099 assertions.*

### 2. JavaScript Unit & Simulation Tests
Executes Node.js unit tests and a 200-seed randomized simulation of `UploadQueue`:

```bash
npm run test:js
```

*Baseline: 61 passed across 7 suites.*

### 3. Playwright Real-Browser E2E Tests
Executes end-to-end browser scenarios (Chromium, Firefox, WebKit) with automated background dev server and worker management:

```bash
npm run test:e2e
```

Run a specific E2E spec:

```bash
npx playwright test tests/e2e-app/consecutive-operations.spec.js --project=app-api
```

---

## Configuration Reference

Key environment variables in `.env`:

| Variable | Default | Purpose |
| --- | --- | --- |
| `DB_CONNECTION` | `sqlite` | Database driver (`sqlite` or `mysql`). |
| `QUEUE_CONNECTION` | `database` | Queue backend driver. |
| `SESSION_DRIVER` | `database` | Session driver (must match database for guest ownership). |
| `FP_MAX_PDF_SIZE_KB` | `51200` | Global PDF file size limit (50 MiB). |
| `FP_MAX_IMAGE_SIZE_KB` | `25600` | Global Image file size limit (25 MiB). |
| `FP_MAX_BATCH_FILES` | `50` | Maximum file count in multi-file upload batches. |
| `FP_MAX_TOTAL_BATCH_KB` | `102400` | Maximum batch upload size (100 MiB). |
| `FP_DAILY_GUEST_FILES` | `20` | Daily processing quota for guests. |
| `FP_DAILY_AUTH_FILES` | `50` | Daily processing quota for authenticated users. |
| `GUEST_IP_HOURLY_LIMIT` | `0` | Guest IP rate limiter (`0` = disabled). |
| `UPLOADS_DISK` | `local` | Private disk for upload sessions. |
| `UPLOADS_SESSION_TTL_MINUTES` | `120` | Upload session lifetime before expiration. |
| `FP_FILE_RETENTION_MINUTES` | `60` | Processed output file retention time. |
| `FP_PREVIEW_CACHE_RETENTION_MINUTES`| `120` | PDF page preview cache retention. |
| `UPLOADS_PREVIEW_QUEUE` | `thumbnails` | Queue name for thumbnail and preview generation. |
| `FP_HEAVY_QUEUE` | `heavy` | Queue name for rasterization and target compression. |
| `FP_DEFAULT_QUEUE` | `default` | Queue name for standard processing jobs. |
| `CLERK_PUBLISHABLE_KEY` | `null` | Clerk frontend publishable key. |
| `CLERK_SECRET_KEY` | `null` | Clerk backend API secret key. |

---

## License & Contact

Distributed under the **MIT License**.

- **Maintainer**: Amjad Alkahloot
- **Email**: [akahloot2005@gmail.com](mailto:akahloot2005@gmail.com)
- **GitHub**: [@Amjad-Alkahlout](https://github.com/Amjad-Alkahlout)
- **Website**: [ka7lootpdf.me](https://ka7lootpdf.me)
