<?php

namespace App\Http\Controllers;

use App\Services\Pdf\PdfSplitService;
use App\Services\Pdf\PdfThumbnailService;
use App\Jobs\GenerateUploadThumbnailJob;
use App\Models\UploadFile;
use App\Models\UploadSession;
use App\Services\File\DailyFileQuotaService;
use App\Services\Upload\UploadContentValidator;
use App\Services\Upload\UploadSessionService;
use App\Services\Upload\UploadThumbnailService;
use App\Support\SafeDisplayName;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

class UploadSessionController extends Controller
{
    public function __construct(
        protected UploadSessionService $sessionService,
        protected UploadContentValidator $validator
    ) {}





    /**
     * Return PDF page count and a requested batch of page preview URLs.
     */
    public function showPdfPages(
        string $sessionId,
        string $clientFileId,
        Request $request,
        PdfSplitService $splitService
    ): JsonResponse {
        $session = $this->findSessionForOwner($sessionId, $request);

        if (! $session || $session->isExpired()) {
            return response()->json([
                'error_code' => 'session_not_found',
                'message' => 'Upload session was not found or has expired.',
            ], 404);
        }

        $file = UploadFile::where('upload_session_id', $session->id)
            ->where(function ($q) use ($clientFileId) {
                $q->where('client_file_id', $clientFileId)
                    ->orWhere('id', $clientFileId);
            })
            ->first();

        if (! $file || ! in_array($file->status, [UploadFile::STATUS_STORED, UploadFile::STATUS_CONSUMED], true)) {
            return response()->json([
                'error_code' => 'file_not_ready',
                'message' => 'Uploaded PDF is not ready.',
            ], 404);
        }

        $disk = Storage::disk(config('uploads.disk', 'local'));
        $relativePath = $file->storage_path
            ?: (config('uploads.directory', 'uploads').'/'.$session->id.'/'.$file->id.'.bin');

        if (! $disk->exists($relativePath)) {
            return response()->json([
                'error_code' => 'file_missing',
                'message' => 'Uploaded file was not found on storage.',
            ], 404);
        }

        $sourcePath = $disk->path($relativePath);

        if (@file_get_contents($sourcePath, false, null, 0, 5) !== '%PDF-') {
            return response()->json([
                'error_code' => 'invalid_pdf',
                'message' => 'File is not a valid PDF.',
            ], 422);
        }

        try {
            $pageCount = $splitService->getPageCount($sourcePath);
        } catch (\Throwable) {
            return response()->json([
                'error_code' => 'pdf_inspection_failed',
                'message' => 'Could not inspect PDF pages.',
            ], 422);
        }

        $from = max(1, (int) $request->query('from', 1));
        $limit = min(12, max(1, (int) $request->query('limit', 12)));

        if ($from > $pageCount) {
            return response()->json([
                'error_code' => 'page_out_of_bounds',
                'message' => 'Requested page is outside the document.',
                'page_count' => $pageCount,
            ], 404);
        }

        $last = min($from + $limit - 1, $pageCount);

        $pages = [];

        for ($page = $from; $page <= $last; $page++) {
            $pages[] = [
                'page' => $page,
                'url' => route('uploads.sessions.files.pages.show', [
                    'session' => $session->id,
                    'clientFileId' => $file->client_file_id,
                    'page' => $page,
                ]),
            ];
        }

        return response()->json([
            'page_count' => $pageCount,
            'from' => $from,
            'limit' => $limit,
            'pages' => $pages,
            'next_from' => $last < $pageCount ? $last + 1 : null,
            'has_more' => $last < $pageCount,
        ]);
    }

    /**
     * Generate and serve a specific PDF page preview.
     */
    public function showPdfPage(
        string $sessionId,
        string $clientFileId,
        int $page,
        Request $request,
        PdfSplitService $splitService,
        PdfThumbnailService $thumbService
    ): mixed {
        $session = $this->findSessionForOwner($sessionId, $request);

        if (! $session || $session->isExpired()) {
            abort(404, 'Upload session was not found.');
        }

        $file = UploadFile::where('upload_session_id', $session->id)
            ->where(function ($q) use ($clientFileId) {
                $q->where('client_file_id', $clientFileId)
                    ->orWhere('id', $clientFileId);
            })
            ->first();

        if (! $file || ! in_array($file->status, [UploadFile::STATUS_STORED, UploadFile::STATUS_CONSUMED], true)) {
            abort(404, 'Uploaded PDF is not ready.');
        }

        $disk = Storage::disk(config('uploads.disk', 'local'));
        $relativePath = $file->storage_path
            ?: (config('uploads.directory', 'uploads').'/'.$session->id.'/'.$file->id.'.bin');

        if (! $disk->exists($relativePath)) {
            abort(404, 'PDF file not found.');
        }

        $sourcePath = $disk->path($relativePath);

        if (@file_get_contents($sourcePath, false, null, 0, 5) !== '%PDF-') {
            abort(422, 'Invalid PDF document.');
        }

        if ($page < 1) {
            abort(400, 'Page number must be at least 1.');
        }

        try {
            $pageCount = $splitService->getPageCount($sourcePath);
        } catch (\Throwable) {
            abort(422, 'Could not inspect PDF pages.');
        }

        if ($page > $pageCount) {
            abort(404, 'Requested PDF page does not exist.');
        }

        $dpi = 120;
        $quality = 85;
        $contentHash = $file->sha256 ?: hash_file('sha256', $sourcePath);

        $cacheDir = $thumbService->getPreviewCacheDirectory($sourcePath);

        if (! is_dir($cacheDir)) {
            mkdir($cacheDir, 0755, true);
        }

        $cachedPath = $thumbService->getCachedPreviewPath(
            $sourcePath,
            $page,
            $dpi,
            $quality,
            $contentHash
        );

        if (! is_file($cachedPath) || filesize($cachedPath) === 0) {
            $success = $thumbService->renderPageToFile(
                $sourcePath,
                $cachedPath,
                $page,
                $dpi,
                $quality
            );

            if (! $success || ! is_file($cachedPath) || filesize($cachedPath) === 0) {
                abort(422, 'PDF page preview could not be generated.');
            }
        }

        return response()->file($cachedPath, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }



    /**
     * Create an isolated upload session.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tool' => 'required|string|max:40',
            'file_count' => 'nullable|integer|min:1',
            'total_bytes' => 'nullable|integer|min:1',
        ]);

        $tool = (string) $validated['tool'];
        $fileCount = isset($validated['file_count']) ? (int) $validated['file_count'] : null;
        $totalBytes = isset($validated['total_bytes']) ? (int) $validated['total_bytes'] : null;

        $profile = config("uploads.profiles.{$tool}");
        if (! is_array($profile)) {
            return response()->json([
                'error_code' => 'invalid_tool',
                'message' => "Tool profile [{$tool}] is not supported.",
            ], 422);
        }

        $owner = $this->sessionService->resolveOwner($request);

        $dailyQuotaTools = config('uploads.daily_quota_tools', ['heic_to_pdf', 'jpg_to_pdf', 'merge_pdf', 'compress_pdf']);
        $maxFilesOverride = null;

        if (in_array($tool, $dailyQuotaTools, true)) {
            $quotaService = app(DailyFileQuotaService::class);
            $quotaSummary = $quotaService->summary();
            $remaining = (int) $quotaSummary['remaining'];

            if ($fileCount !== null && $fileCount > $remaining) {
                return response()->json([
                    'error_code' => 'daily_quota_exceeded',
                    'message' => "Requested file count ({$fileCount}) exceeds daily quota remaining ({$remaining}).",
                    'remaining' => $remaining,
                ], 422);
            }

            $profileMax = (int) ($profile['max_files'] ?? 50);
            $maxFilesOverride = min($profileMax, $remaining);
        }

        try {
            $session = $this->sessionService->createSession($tool, $owner, $fileCount, $totalBytes, $maxFilesOverride);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'error_code' => 'profile_limit_exceeded',
                'message' => $e->getMessage(),
            ], 422);
        }

        $previewsEnabled = in_array(
            $session->tool,
            config('uploads.previews.enabled_profiles', config('uploads.thumbnails.enabled_profiles', ['heic_to_pdf'])),
            true
        );
        $previewPollTimeoutSeconds = (int) config('uploads.previews.poll_timeout_seconds', config('uploads.thumbnails.poll_timeout_seconds', 45));

        return response()->json([
            'id' => (string) $session->id,
            'status' => $session->status,
            'tool' => $session->tool,
            'expires_at' => $session->expires_at->toIso8601String(),
            'limits' => [
                'max_files' => (int) $session->max_files,
                'max_total_bytes' => (int) $session->max_total_bytes,
                'max_file_bytes' => (int) $session->max_file_bytes,
                'previews_enabled' => $previewsEnabled,
                'preview_poll_timeout_seconds' => $previewPollTimeoutSeconds,
                'thumbnails_enabled' => $previewsEnabled,
                'thumbnail_poll_timeout_seconds' => $previewPollTimeoutSeconds,
            ],
        ], 201);
    }

    /**
     * Return session manifest and current file inventory.
     */
    public function show(string $sessionId, Request $request): JsonResponse
    {
        $session = $this->findSessionForOwner($sessionId, $request);
        if (! $session) {
            return response()->json([
                'error_code' => 'session_not_found',
                'message' => 'Upload session was not found or has expired.',
            ], 404);
        }

        if ($session->isExpired()) {
            return response()->json([
                'error_code' => 'session_expired',
                'message' => 'Upload session has expired.',
            ], 410);
        }

        $this->sessionService->touch($session);

        $files = UploadFile::where('upload_session_id', $session->id)->get();
        $storedFiles = $files->where('status', UploadFile::STATUS_STORED);
        $totalStoredSize = (int) $storedFiles->sum('stored_size');

        $previewsEnabled = in_array(
            $session->tool,
            config('uploads.previews.enabled_profiles', config('uploads.thumbnails.enabled_profiles', ['heic_to_pdf'])),
            true
        );
        $previewPollTimeoutSeconds = (int) config('uploads.previews.poll_timeout_seconds', config('uploads.thumbnails.poll_timeout_seconds', 45));

        return response()->json([
            'id' => (string) $session->id,
            'status' => $session->status,
            'tool' => $session->tool,
            'expires_at' => $session->expires_at->toIso8601String(),
            'total_stored_size' => $totalStoredSize,
            'stored_file_count' => $storedFiles->count(),
            'limits' => [
                'max_files' => (int) $session->max_files,
                'max_total_bytes' => (int) $session->max_total_bytes,
                'max_file_bytes' => (int) $session->max_file_bytes,
                'previews_enabled' => $previewsEnabled,
                'preview_poll_timeout_seconds' => $previewPollTimeoutSeconds,
                'thumbnails_enabled' => $previewsEnabled,
                'thumbnail_poll_timeout_seconds' => $previewPollTimeoutSeconds,
            ],
            'files' => $files->map(fn (UploadFile $file) => [
                'id' => (string) $file->id,
                'client_file_id' => (string) $file->client_file_id,
                'original_name' => (string) $file->original_name,
                'size' => (int) ($file->stored_size ?? $file->declared_size ?? 0),
                'status' => (string) $file->status,
                'declared_size' => $file->declared_size !== null ? (int) $file->declared_size : null,
                'stored_size' => $file->stored_size !== null ? (int) $file->stored_size : null,
                'detected_mime' => $file->detected_mime,
                'sha256' => $file->sha256,
                'error_code' => $file->error_code,
                'preview_status' => $file->preview_status ?? $file->thumb_status,
                'preview_url' => ($file->preview_status === UploadFile::PREVIEW_READY || $file->thumb_status === UploadFile::THUMB_READY)
                    ? route('uploads.sessions.files.preview', ['session' => $session->id, 'clientFileId' => $file->client_file_id])
                    : null,
                'thumb_status' => $file->thumb_status ?? $file->preview_status,
                'thumb_url' => ($file->preview_status === UploadFile::PREVIEW_READY || $file->thumb_status === UploadFile::THUMB_READY)
                    ? route('uploads.sessions.files.thumbnail', ['session' => $session->id, 'clientFileId' => $file->client_file_id])
                    : null,
            ])->values(),
        ]);
    }

    /**
     * Stream a raw binary file upload into the session with strict idempotency.
     */
    public function uploadFile(string $sessionId, string $clientFileId, Request $request): JsonResponse
    {
        $session = $this->findSessionForOwner($sessionId, $request);
        if (! $session) {
            return response()->json([
                'error_code' => 'session_not_found',
                'message' => 'Upload session was not found.',
            ], 404);
        }

        if ($session->isExpired()) {
            return response()->json([
                'error_code' => 'session_expired',
                'message' => 'Upload session has expired.',
            ], 410);
        }

        if ($session->status !== UploadSession::STATUS_OPEN) {
            return response()->json([
                'error_code' => 'session_closed',
                'message' => "Upload session is closed (current status: {$session->status}).",
            ], 409);
        }

        $contentLengthHeader = $request->header('Content-Length');
        if ($contentLengthHeader === null || ! is_numeric($contentLengthHeader) || (int) $contentLengthHeader <= 0) {
            return response()->json([
                'error_code' => 'missing_content_length',
                'message' => 'Content-Length header is required and must be greater than zero.',
            ], 400);
        }
        $contentLength = (int) $contentLengthHeader;

        $rawFileNameHeader = (string) $request->header('X-File-Name', '');
        $rawDecoded = rawurldecode($rawFileNameHeader);
        if (trim($rawDecoded) === '') {
            return response()->json([
                'error_code' => 'missing_filename',
                'message' => 'X-File-Name header is required with URL-encoded original filename.',
            ], 400);
        }

        $ext = pathinfo($rawDecoded, PATHINFO_EXTENSION);
        $originalName = SafeDisplayName::make($rawDecoded, $ext);

        if ($attempt = $request->header('X-Upload-Attempt')) {
            Log::info("Upload attempt [{$attempt}] for file [{$clientFileId}] in session [{$session->id}]");
        }

        $diskName = config('uploads.disk', 'local');
        $disk = Storage::disk($diskName);
        $directory = config('uploads.directory', 'uploads').'/'.$session->id;
        $profile = config("uploads.profiles.{$session->tool}", []);

        // 1. Transaction to evaluate idempotency and reserve quota
        $reservationResult = DB::transaction(function () use ($session, $clientFileId, $contentLength, $originalName) {
            $lockedSession = UploadSession::where('id', $session->id)->lockForUpdate()->first();
            if (! $lockedSession || $lockedSession->isExpired() || $lockedSession->status !== UploadSession::STATUS_OPEN) {
                return ['type' => 'session_invalid'];
            }

            /** @var UploadFile|null $existing */
            $existing = UploadFile::where('upload_session_id', $lockedSession->id)
                ->where('client_file_id', $clientFileId)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                if ($existing->status === UploadFile::STATUS_STORED) {
                    if ((int) $existing->stored_size === $contentLength) {
                        return ['type' => 'already_stored', 'file' => $existing];
                    }

                    return ['type' => 'size_conflict'];
                }

                if ($existing->status === UploadFile::STATUS_UPLOADING) {
                    $staleSeconds = (int) config('uploads.uploading_stale_seconds', 180);
                    $lastProgress = $existing->last_progress_at ?? $existing->updated_at;
                    $isStale = $lastProgress && $lastProgress->lt(now()->subSeconds($staleSeconds));

                    if (! $isStale) {
                        return ['type' => 'in_progress'];
                    }

                    // Quota checks for takeover without double counting $existing
                    $otherActiveFiles = UploadFile::where('upload_session_id', $lockedSession->id)
                        ->where('id', '!=', $existing->id)
                        ->whereIn('status', [UploadFile::STATUS_STORED, UploadFile::STATUS_UPLOADING])
                        ->get();

                    if ($contentLength > (int) $lockedSession->max_file_bytes) {
                        return ['type' => 'quota_file_too_large'];
                    }

                    $otherBytes = (int) $otherActiveFiles->sum(fn ($f) => $f->stored_size ?? $f->declared_size ?? 0);
                    if ($otherBytes + $contentLength > (int) $lockedSession->max_total_bytes) {
                        return ['type' => 'quota_total_bytes_exceeded'];
                    }

                    $attemptToken = bin2hex(random_bytes(32));

                    // Stale reservation takeover: reclaim abandoned reservation
                    $existing->update([
                        'original_name' => $originalName,
                        'declared_size' => $contentLength,
                        'attempt_token' => $attemptToken,
                        'last_progress_at' => now(),
                        'updated_at' => now(),
                    ]);

                    $remainingSessionBytes = (int) $lockedSession->max_total_bytes - $otherBytes;

                    return [
                        'type' => 'reserved',
                        'file' => $existing,
                        'attempt_token' => $attemptToken,
                        'remaining_session_bytes' => $remainingSessionBytes,
                    ];
                }

                if ($existing->status === UploadFile::STATUS_REJECTED) {
                    return ['type' => 'previously_rejected', 'error_code' => $existing->error_code];
                }
            }

            // Quota calculation (stored and active uploading reservations)
            $activeFiles = UploadFile::where('upload_session_id', $lockedSession->id)
                ->whereIn('status', [UploadFile::STATUS_STORED, UploadFile::STATUS_UPLOADING])
                ->get();

            $activeCount = $activeFiles->count();
            if ($activeCount >= (int) $lockedSession->max_files) {
                return ['type' => 'quota_files_exceeded'];
            }

            if ($contentLength > (int) $lockedSession->max_file_bytes) {
                return ['type' => 'quota_file_too_large'];
            }

            $currentActiveBytes = (int) $activeFiles->sum(fn ($f) => $f->stored_size ?? $f->declared_size ?? 0);
            if ($currentActiveBytes + $contentLength > (int) $lockedSession->max_total_bytes) {
                return ['type' => 'quota_total_bytes_exceeded'];
            }

            $remainingSessionBytes = (int) $lockedSession->max_total_bytes - $currentActiveBytes;
            $attemptToken = bin2hex(random_bytes(32));

            $fileRecord = UploadFile::create([
                'upload_session_id' => $lockedSession->id,
                'client_file_id' => $clientFileId,
                'attempt_token' => $attemptToken,
                'original_name' => $originalName,
                'declared_size' => $contentLength,
                'status' => UploadFile::STATUS_UPLOADING,
                'last_progress_at' => now(),
            ]);

            return [
                'type' => 'reserved',
                'file' => $fileRecord,
                'attempt_token' => $attemptToken,
                'remaining_session_bytes' => $remainingSessionBytes,
            ];
        });

        // 2. Handle idempotency branches
        if ($reservationResult['type'] === 'session_invalid') {
            return response()->json([
                'error_code' => 'session_closed',
                'message' => 'Upload session is no longer open.',
            ], 409);
        }

        if ($reservationResult['type'] === 'already_stored') {
            /** @var UploadFile $storedFile */
            $storedFile = $reservationResult['file'];

            return response()->json([
                'id' => (string) $storedFile->id,
                'client_file_id' => (string) $storedFile->client_file_id,
                'status' => 'stored',
                'stored_size' => (int) $storedFile->stored_size,
                'detected_mime' => $storedFile->detected_mime,
                'sha256' => $storedFile->sha256,
                ...$this->previewResponseFields($storedFile),
            ], 200);
        }

        if ($reservationResult['type'] === 'size_conflict') {
            return response()->json([
                'error_code' => 'client_file_id_conflict',
                'message' => 'File with this client_file_id was already stored with a different size.',
            ], 409);
        }

        if ($reservationResult['type'] === 'in_progress') {
            return response()->json([
                'error_code' => 'upload_in_progress',
                'message' => 'File upload is currently in progress. Please retry shortly.',
            ], 409, ['Retry-After' => 2]);
        }

        if ($reservationResult['type'] === 'previously_rejected') {
            return response()->json([
                'error_code' => $reservationResult['error_code'] ?: 'file_rejected',
                'message' => 'File was previously rejected.',
            ], 422);
        }

        if ($reservationResult['type'] === 'quota_files_exceeded') {
            return response()->json([
                'error_code' => 'max_files_exceeded',
                'message' => 'Upload exceeds session maximum file limit.',
            ], 422);
        }

        if ($reservationResult['type'] === 'quota_file_too_large') {
            return response()->json([
                'error_code' => 'file_too_large',
                'message' => 'File exceeds session maximum per-file size.',
            ], 422);
        }

        if ($reservationResult['type'] === 'quota_total_bytes_exceeded') {
            return response()->json([
                'error_code' => 'total_bytes_exceeded',
                'message' => 'Upload exceeds session maximum total byte quota.',
            ], 422);
        }

        /** @var UploadFile $fileRecord */
        $fileRecord = $reservationResult['file'];
        $attemptToken = $reservationResult['attempt_token'];
        $remainingSessionBytes = $reservationResult['remaining_session_bytes'];

        // 3. Stream raw php://input to disk ({fileId}.{token}.part)
        $disk->makeDirectory($directory);
        $partRelativePath = $directory.'/'.$fileRecord->id.'.'.$attemptToken.'.part';
        $binRelativePath = $directory.'/'.$fileRecord->id.'.bin';
        $absolutePartPath = $disk->path($partRelativePath);
        $absoluteBinPath = $disk->path($binRelativePath);

        $inputStream = $request->getContent(true);
        $partHandle = @fopen($absolutePartPath, 'wb');

        if (! $partHandle) {
            $fileRecord->delete();

            return response()->json([
                'error_code' => 'storage_error',
                'message' => 'Unable to open temporary storage file for writing.',
            ], 500);
        }

        $bytesWritten = 0;
        $quotaAborted = false;
        $ownershipLost = false;
        $lastProgressUpdate = time();

        try {
            while (! feof($inputStream)) {
                $chunk = fread($inputStream, 65536);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $chunkLen = strlen($chunk);
                $bytesWritten += $chunkLen;

                if ($bytesWritten > (int) $session->max_file_bytes || $bytesWritten > $remainingSessionBytes) {
                    $quotaAborted = true;
                    break;
                }

                fwrite($partHandle, $chunk);

                // Update last_progress_at at most every 5 seconds
                if (time() - $lastProgressUpdate >= 5) {
                    $affected = DB::table('upload_files')
                        ->where('id', $fileRecord->id)
                        ->where('attempt_token', $attemptToken)
                        ->update([
                            'last_progress_at' => now(),
                            'updated_at' => now(),
                        ]);

                    if ($affected === 0) {
                        $ownershipLost = true;
                        break;
                    }
                    $lastProgressUpdate = time();
                }
            }
        } finally {
            fclose($partHandle);
            if (is_resource($inputStream)) {
                fclose($inputStream);
            }
        }

        if ($ownershipLost) {
            @unlink($absolutePartPath);

            return response()->json([
                'error_code' => 'reservation_lost',
                'message' => 'Upload reservation was superseded by another attempt.',
            ], 409);
        }

        if ($quotaAborted) {
            @unlink($absolutePartPath);
            $fileRecord->update([
                'status' => UploadFile::STATUS_REJECTED,
                'error_code' => 'file_too_large',
            ]);

            return response()->json([
                'error_code' => 'file_too_large',
                'message' => 'Uploaded bytes exceeded configured file or session limits during streaming.',
            ], 422);
        }

        if ($bytesWritten !== $contentLength) {
            @unlink($absolutePartPath);
            DB::table('upload_files')
                ->where('id', $fileRecord->id)
                ->where('attempt_token', $attemptToken)
                ->delete();

            return response()->json([
                'error_code' => 'content_length_mismatch',
                'message' => "Written bytes ({$bytesWritten}) did not match Content-Length header ({$contentLength}).",
            ], 400);
        }

        // 4. Validate content via UploadContentValidator
        $validation = $this->validator->validate($absolutePartPath, $originalName, $profile);

        if (! $validation['valid']) {
            @unlink($absolutePartPath);
            $errorCode = $validation['error_code'] ?? 'validation_failed';
            $fileRecord->update([
                'status' => UploadFile::STATUS_REJECTED,
                'error_code' => $errorCode,
            ]);

            return response()->json([
                'error_code' => $errorCode,
                'message' => $validation['message'] ?? 'File validation failed.',
            ], 422);
        }

        // 5. Atomic rename and finalize record inside transaction
        $shouldGeneratePreview = in_array(
            $session->tool,
            config('uploads.previews.enabled_profiles', config('uploads.thumbnails.enabled_profiles', ['heic_to_pdf'])),
            true
        );

        $initialPreviewStatus = $shouldGeneratePreview
            ? UploadFile::PREVIEW_PENDING
            : UploadFile::PREVIEW_NONE;

        $finalized = DB::transaction(function () use ($fileRecord, $attemptToken, $validation, $binRelativePath, $absolutePartPath, $absoluteBinPath, $initialPreviewStatus) {
            /** @var UploadFile|null $lockedFile */
            $lockedFile = UploadFile::where('id', $fileRecord->id)->lockForUpdate()->first();
            if (! $lockedFile || $lockedFile->status !== UploadFile::STATUS_UPLOADING || $lockedFile->attempt_token !== $attemptToken) {
                return false;
            }

            @rename($absolutePartPath, $absoluteBinPath);

            $lockedFile->update([
                'status' => UploadFile::STATUS_STORED,
                'stored_size' => $validation['size'],
                'detected_mime' => $validation['mime'],
                'sha256' => $validation['sha256'] ?? null,
                'storage_path' => $binRelativePath,
                'thumb_status' => $initialPreviewStatus,
                'error_code' => null,
            ]);

            return true;
        });

        if (! $finalized) {
            @unlink($absolutePartPath);

            return response()->json([
                'error_code' => 'reservation_lost',
                'message' => 'Upload reservation was superseded by another attempt.',
            ], 409);
        }

        if ($shouldGeneratePreview) {
            GenerateUploadThumbnailJob::dispatch($fileRecord->id)->afterCommit();
        }

        $fileRecord->refresh();
        $this->sessionService->touch($session);

        return response()->json([
            'id' => (string) $fileRecord->id,
            'client_file_id' => (string) $fileRecord->client_file_id,
            'status' => 'stored',
            'stored_size' => (int) $fileRecord->stored_size,
            'detected_mime' => $fileRecord->detected_mime,
            'sha256' => $fileRecord->sha256,
            ...$this->previewResponseFields($fileRecord),
        ], 200);
    }

    /**
     * Delete an uploaded file from the session. Idempotent.
     */
    public function deleteFile(string $sessionId, string $clientFileId, Request $request): Response|JsonResponse
    {
        $session = $this->findSessionForOwner($sessionId, $request);
        if (! $session) {
            return response()->json([
                'error_code' => 'session_not_found',
                'message' => 'Upload session was not found.',
            ], 404);
        }

        if ($session->status === UploadSession::STATUS_CONSUMING) {
            return response()->json([
                'error_code' => 'session_consuming',
                'message' => 'Cannot delete files while session is being consumed for processing.',
            ], 409);
        }

        /** @var UploadFile|null $file */
        $file = UploadFile::where('upload_session_id', $session->id)
            ->where(function ($q) use ($clientFileId) {
                $q->where('client_file_id', $clientFileId)
                    ->orWhere('id', $clientFileId);
            })
            ->first();

        if (! $file) {
            return response()->noContent();
        }

        $disk = Storage::disk(config('uploads.disk', 'local'));
        $directory = config('uploads.directory', 'uploads').'/'.$session->id;
        $partPath = $directory.'/'.$file->id.'.part';
        $binPath = $file->storage_path ?: ($directory.'/'.$file->id.'.bin');
        $previewPath = $directory.'/'.$file->id.'.preview.jpg';
        $thumbPath = $directory.'/'.$file->id.'.thumb.jpg';

        $disk->delete($partPath);
        $disk->delete($binPath);
        $disk->delete($previewPath);
        $disk->delete($thumbPath);

        $file->delete();
        $this->sessionService->touch($session);

        return response()->noContent();
    }

    /**
     * Serve a generated full-resolution JPEG preview for an uploaded file.
     */
    public function showPreview(
        string $sessionId,
        string $clientFileId,
        Request $request,
        UploadThumbnailService $thumbnailService
    ): mixed {
        $session = $this->findSessionForOwner($sessionId, $request);
        if (! $session) {
            return response()->json([
                'error_code' => 'session_not_found',
                'message' => 'Upload session was not found.',
            ], 404);
        }

        /** @var UploadFile|null $file */
        $file = UploadFile::where('upload_session_id', $session->id)
            ->where(function ($q) use ($clientFileId) {
                $q->where('client_file_id', $clientFileId)
                    ->orWhere('id', $clientFileId);
            })
            ->first();

        if (! $file) {
            return response()->json([
                'error_code' => 'file_not_found',
                'message' => 'Uploaded file was not found.',
            ], 404);
        }

        $disk = Storage::disk(config('uploads.disk', 'local'));
        $directory = config('uploads.directory', 'uploads').'/'.$session->id;
        $previewRelativePath = $directory.'/'.$file->id.'.preview.jpg';
        $thumbRelativePath = $directory.'/'.$file->id.'.thumb.jpg';

        if ($file->thumb_status === UploadFile::THUMB_FAILED) {
            return response()->json([
                'error_code' => 'preview_not_ready',
                'message' => 'Preview generation failed for this file.',
            ], 404);
        }

        if (! $disk->exists($previewRelativePath) && ! $disk->exists($thumbRelativePath)) {
            if ($file->status === UploadFile::STATUS_STORED) {
                try {
                    $derivatives = $thumbnailService->generateThumbnail($file);
                    $file->update(['thumb_status' => UploadFile::THUMB_READY]);
                    $previewRelativePath = $derivatives['preview'] ?? $derivatives['thumb'];
                } catch (\Throwable) {
                    return response()->json([
                        'error_code' => 'preview_not_ready',
                        'message' => 'Preview is not ready yet.',
                    ], 404);
                }
            } else {
                return response()->json([
                    'error_code' => 'preview_not_ready',
                    'message' => 'Preview is not ready yet.',
                ], 404);
            }
        } elseif ($file->thumb_status !== UploadFile::THUMB_READY) {
            $file->update(['thumb_status' => UploadFile::THUMB_READY]);
        }

        $serveRelative = $disk->exists($previewRelativePath) ? $previewRelativePath : $thumbRelativePath;

        return response()->file($disk->path($serveRelative), [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, max-age=3600',
        ])->setPrivate()->setMaxAge(3600);
    }

    /**
     * Serve a generated JPEG thumbnail for an uploaded file (backward compatibility).
     */
    public function showThumbnail(
        string $sessionId,
        string $clientFileId,
        Request $request,
        UploadThumbnailService $thumbnailService
    ): mixed {
        $session = $this->findSessionForOwner($sessionId, $request);
        if (! $session) {
            return response()->json([
                'error_code' => 'session_not_found',
                'message' => 'Upload session was not found.',
            ], 404);
        }

        /** @var UploadFile|null $file */
        $file = UploadFile::where('upload_session_id', $session->id)
            ->where(function ($q) use ($clientFileId) {
                $q->where('client_file_id', $clientFileId)
                    ->orWhere('id', $clientFileId);
            })
            ->first();

        if (! $file) {
            return response()->json([
                'error_code' => 'file_not_found',
                'message' => 'Uploaded file was not found.',
            ], 404);
        }

        $disk = Storage::disk(config('uploads.disk', 'local'));
        $directory = config('uploads.directory', 'uploads').'/'.$session->id;
        $previewPath = $directory.'/'.$file->id.'.preview.jpg';
        $thumbPath = $directory.'/'.$file->id.'.thumb.jpg';

        $servePath = $disk->exists($thumbPath) ? $thumbPath : $previewPath;

        if ($file->thumb_status === UploadFile::THUMB_FAILED) {
            return response()->json([
                'error_code' => 'thumbnail_not_ready',
                'message' => 'Thumbnail generation failed for this file.',
            ], 404);
        }

        if (! $disk->exists($servePath)) {
            if ($file->status === UploadFile::STATUS_STORED) {
                try {
                    $derivatives = $thumbnailService->generateThumbnail($file);
                    $file->update(['thumb_status' => UploadFile::THUMB_READY]);
                    $servePath = $disk->exists($thumbPath) ? $thumbPath : ($derivatives['thumb'] ?? $derivatives['preview']);
                } catch (\Throwable) {
                    return response()->json([
                        'error_code' => 'thumbnail_not_ready',
                        'message' => 'Thumbnail is not ready yet.',
                    ], 404);
                }
            } else {
                return response()->json([
                    'error_code' => 'thumbnail_not_ready',
                    'message' => 'Thumbnail is not ready yet.',
                ], 404);
            }
        } elseif ($file->thumb_status !== UploadFile::THUMB_READY) {
            $file->update(['thumb_status' => UploadFile::THUMB_READY]);
        }

        return response()->file($disk->path($servePath), [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, max-age=3600',
        ])->setPrivate()->setMaxAge(3600);
    }

    /**
     * Delete an upload session and all its stored files.
     */
    public function destroy(string $sessionId, Request $request): Response|JsonResponse
    {
        $session = $this->findSessionForOwner($sessionId, $request);
        if (! $session) {
            return response()->json([
                'error_code' => 'session_not_found',
                'message' => 'Upload session was not found.',
            ], 404);
        }

        if ($session->status === UploadSession::STATUS_CONSUMING) {
            return response()->json([
                'error_code' => 'session_consuming',
                'message' => 'Cannot delete session while it is being consumed for processing.',
            ], 409);
        }

        $disk = Storage::disk(config('uploads.disk', 'local'));
        $directory = config('uploads.directory', 'uploads').'/'.$session->id;
        $disk->deleteDirectory($directory);

        UploadFile::where('upload_session_id', $session->id)->delete();
        $session->delete();

        return response()->noContent();
    }

    /**
     * Locate session and assert owner matches current request. Returns null if not found or unauthorized.
     */
    protected function findSessionForOwner(string $sessionId, Request $request): ?UploadSession
    {
        /** @var UploadSession|null $session */
        $session = UploadSession::find($sessionId);
        if (! $session) {
            return null;
        }

        $owner = $this->sessionService->resolveOwner($request);
        if (! $session->isOwnedBy($owner['user_id'], $owner['guest_key'])) {
            return null;
        }

        return $session;
    }

    /**
     * @return array{preview_status: ?string, preview_url: ?string, thumb_status: ?string, thumb_url: ?string}
     */
    protected function previewResponseFields(UploadFile $file): array
    {
        $isReady = $file->preview_status === UploadFile::PREVIEW_READY
            || $file->thumb_status === UploadFile::THUMB_READY;

        $previewUrl = $isReady
            ? route('uploads.sessions.files.preview', [
                'session' => $file->upload_session_id,
                'clientFileId' => $file->client_file_id,
            ])
            : null;

        return [
            'preview_status' => $file->preview_status ?? $file->thumb_status,
            'preview_url' => $previewUrl,
            'thumb_status' => $file->thumb_status ?? $file->preview_status,
            'thumb_url' => $previewUrl,
        ];
    }
}
