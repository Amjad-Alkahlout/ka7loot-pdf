<?php

namespace App\Livewire\Tools;

use App\Enums\JobStatus;
use App\Models\FileJob;
use App\Models\ProcessedFile;
use App\Models\TemporaryShare;
use App\Services\File\DailyFileQuotaService;
use App\Services\File\FileStorageManager;
use App\Services\Pdf\PdfThumbnailService;
use App\Services\Share\TemporaryShareService;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithFileUploads;

abstract class BaseToolComponent extends Component
{
    use WithFileUploads;

    public ?string $fileJobId = null;

    public string $jobStatus = 'empty'; // 'empty', 'ready', 'uploaded', 'processing', 'completed', 'failed'

    public ?string $errorMessage = null;

    public ?string $statusMessage = null;

    // Temporary QR Share Properties
    public bool $showShareSection = false;

    public int $shareExpirationMinutes = 15;

    public ?int $shareMaxDownloads = null;

    public ?string $selectedFileIdForShare = null;

    public ?string $activeShareId = null;

    public ?string $activeShareToken = null;

    public ?string $activeShareUrl = null;

    public ?string $activeShareQrSvg = null;

    public ?string $activeShareExpiresAt = null;

    public ?int $activeShareRemainingDownloads = null;

    public ?string $shareMessage = null;

    public function getDailyQuotaProperty(DailyFileQuotaService $quota): array
    {
        return $quota->summary();
    }

    /**
     * Localized validation error messages for uploads.
     */
    public function messages(): array
    {
        return [
            'upload.required' => __('validation.required', ['attribute' => __('ui.file')]),
            'upload.file' => __('validation.file', ['attribute' => __('ui.file')]),
            'upload.max' => __('validation.max.file', ['attribute' => __('ui.file')]),
            'upload.uploaded' => __('validation.uploaded', ['attribute' => __('ui.file')]),
            'uploads.required' => __('validation.required', ['attribute' => __('ui.files')]),
            'uploads.*.required' => __('validation.required', ['attribute' => __('ui.file')]),
            'uploads.*.file' => __('validation.file', ['attribute' => __('ui.file')]),
            'uploads.*.max' => __('validation.max.file', ['attribute' => __('ui.file')]),
            'uploads.*.uploaded' => __('validation.uploaded', ['attribute' => __('ui.file')]),
        ];
    }

    /**
     * Get maximum PDF size in MB from shared configuration.
     */
    public function getMaxPdfSizeMb(): int
    {
        return (int) round(config('fileprocessor.limits.max_pdf_size_kb', 51200) / 1024);
    }

    /**
     * Get maximum Image size in MB from shared configuration.
     */
    public function getMaxImageSizeMb(): int
    {
        return (int) round(config('fileprocessor.limits.max_image_size_kb', 25600) / 1024);
    }

    /**
     * Get maximum batch files count from shared configuration.
     */
    public function getMaxBatchFiles(): int
    {
        return (int) config('fileprocessor.limits.max_batch_files', 50);
    }

    /**
     * Get maximum total batch size in MB from shared configuration.
     */
    public function getMaxTotalBatchMb(): int
    {
        return (int) round(config('fileprocessor.limits.max_total_batch_kb', 102400) / 1024);
    }

    /**
     * Poll the server for job status updates.
     */
    public function pollJobStatus(): void
    {
        if (! $this->fileJobId) {
            return;
        }

        $job = $this->findCurrentJob();

        if (! $job) {
            $this->jobStatus = 'failed';
            $this->errorMessage = 'File job was not found.';

            return;
        }

        if ($job->status === JobStatus::COMPLETED) {
            $this->jobStatus = 'completed';
        } elseif ($job->status === JobStatus::FAILED) {
            $this->jobStatus = 'failed';
            $this->errorMessage = __('ui.error_processing_generic');
        } elseif ($job->status === JobStatus::PROCESSING) {
            $this->jobStatus = 'processing';
            $this->statusMessage = __('ui.status_processing');
        } else {
            $this->jobStatus = 'processing';
            $this->statusMessage = __('ui.status_pending');
        }
    }

    /**
     * Cancel and reset tool upload from client or server.
     */
    public function cancelToolUpload(): void
    {
        $this->resetUpload();
        $this->resetState();
    }

    /**
     * Reset upload properties.
     */
    public function resetUpload(): void
    {
        foreach (['upload', 'uploads', 'newFiles'] as $property) {
            if (! property_exists($this, $property)) {
                continue;
            }

            $files = is_array($this->{$property}) ? $this->{$property} : [$this->{$property}];
            foreach ($files as $file) {
                $this->cleanupPdfPreviewCacheForUpload($file);
                if (is_object($file) && method_exists($file, 'delete')) {
                    try {
                        $file->delete();
                    } catch (\Throwable) {
                        // Temporary upload cleanup must not prevent reset.
                    }
                }
            }
        }

        if (property_exists($this, 'upload')) {
            $this->upload = null;
        }
        if (property_exists($this, 'uploads')) {
            $this->uploads = [];
        }
        if (property_exists($this, 'newFiles')) {
            $this->newFiles = [];
        }
    }

    /** Remove cached page renders when their selected temporary source leaves the workflow. */
    protected function cleanupPdfPreviewCacheForUpload(mixed $upload): void
    {
        if (! is_object($upload) || ! method_exists($upload, 'getRealPath')) {
            return;
        }

        try {
            $sourcePath = $upload->getRealPath();
            if ($sourcePath && is_file($sourcePath)) {
                app(PdfThumbnailService::class)->deleteThumbnailsForPdf($sourcePath);
            }
        } catch (\Throwable) {
            // Preview cleanup must not prevent the user from resetting their upload.
        }
    }

    /**
     * Delete files immediately from server.
     */
    public function deleteNow(FileStorageManager $storage): void
    {
        if (! $this->fileJobId) {
            return;
        }

        $job = $this->findCurrentJob();
        if ($job) {
            $storage->deleteJobDirectory($job->id);
            $job->update(['status' => JobStatus::EXPIRED]);
        }

        $this->resetUpload();
        $this->resetState();
        session()->flash('status', __('ui.deleted_success'));
    }

    /**
     * Delete files immediately from server (invoked by job-result UI).
     */
    public function deleteJobFiles(FileStorageManager $storage): void
    {
        $this->deleteNow($storage);
    }

    /**
     * Reset tool workflow to initial empty state for processing another file.
     */
    public function resetWorkflow(): void
    {
        $this->resetUpload();
        $this->resetState();
    }

    /**
     * Toggle the share section for a specific processed file or default file.
     */
    public function toggleShareSection(?string $fileId = null): void
    {
        if ($this->showShareSection && $this->selectedFileIdForShare === $fileId) {
            $this->showShareSection = false;

            return;
        }

        $this->selectedFileIdForShare = $fileId;
        $this->showShareSection = true;
        $this->shareMessage = null;
    }

    /**
     * Generate a new temporary QR share link.
     */
    public function generateShare(TemporaryShareService $shareService): void
    {
        $job = $this->fileJob;
        if (! $job || $this->jobStatus !== 'completed') {
            return;
        }

        $file = null;
        if ($this->selectedFileIdForShare) {
            $file = ProcessedFile::where('file_job_id', $job->id)->where('id', $this->selectedFileIdForShare)->first();
        }

        try {
            $res = $shareService->createShare(
                job: $job,
                file: $file,
                expirationMinutes: (int) $this->shareExpirationMinutes,
                maxDownloads: $this->shareMaxDownloads ? (int) $this->shareMaxDownloads : null
            );

            $this->activeShareId = $res['share']->id;
            $this->activeShareToken = $res['token'];
            $this->activeShareUrl = $res['url'];
            $this->activeShareQrSvg = $res['qr_svg'];
            $this->activeShareExpiresAt = $res['share']->expires_at->toIso8601String();
            $this->activeShareRemainingDownloads = $res['share']->remaining_downloads;
            $this->shareMessage = null;
        } catch (\Throwable $e) {
            $this->logToolFailure($e);
            $this->shareMessage = __('ui.error_processing_generic');
        }
    }

    /**
     * Revoke the current active share link.
     */
    public function revokeActiveShare(TemporaryShareService $shareService): void
    {
        $job = $this->fileJob;

        if ($job && $this->activeShareId) {
            $share = TemporaryShare::where('file_job_id', $job->id)
                ->whereKey($this->activeShareId)
                ->first();

            if ($share) {
                $shareService->revokeShare($share);
            }
        }

        $this->activeShareId = null;
        $this->activeShareToken = null;
        $this->activeShareUrl = null;
        $this->activeShareQrSvg = null;
        $this->activeShareExpiresAt = null;
        $this->activeShareRemainingDownloads = null;
        $this->shareMessage = __('tools.share.revoked_success');
    }

    /**
     * Close the share section.
     */
    public function closeShareSection(): void
    {
        $this->showShareSection = false;
    }

    /**
     * Reset tool state to empty.
     */
    public function resetState(): void
    {
        $this->fileJobId = null;
        $this->jobStatus = 'empty';
        $this->errorMessage = null;
        $this->statusMessage = null;
        $this->showShareSection = false;
        $this->activeShareId = null;
        $this->activeShareToken = null;
        $this->activeShareUrl = null;
        $this->activeShareQrSvg = null;
        $this->activeShareExpiresAt = null;
        $this->activeShareRemainingDownloads = null;
        $this->selectedFileIdForShare = null;
        $this->shareMessage = null;
    }

    /**
     * Get processed files relation if completed.
     */
    public function getProcessedFilesProperty()
    {
        if (! $this->fileJobId || $this->jobStatus !== 'completed') {
            return collect();
        }

        $job = $this->findCurrentJob();

        if (! $job || $job->status !== JobStatus::COMPLETED) {
            return collect();
        }

        return $job->processedFiles()->get();
    }

    /**
     * Get current FileJob model.
     */
    public function getFileJobProperty(): ?FileJob
    {
        if (! $this->fileJobId) {
            return null;
        }

        return $this->findCurrentJob();
    }

    protected function findCurrentJob(): ?FileJob
    {
        if (! $this->fileJobId) {
            return null;
        }

        $query = FileJob::whereKey($this->fileJobId);

        if (auth()->check()) {
            $query->where('user_id', auth()->id());
        } else {
            $query->whereNull('user_id');
        }

        $job = $query->first();

        if (! $job) {
            return null;
        }

        if (! auth()->check()) {
            $jobSessionKey = $job->input_metadata['guest_session_key'] ?? null;
            $currentSessionKey = FileJob::currentGuestSessionKey();

            if (! is_string($jobSessionKey) || ! hash_equals($jobSessionKey, $currentSessionKey)) {
                return null;
            }
        }

        return $job;
    }

    protected function formatFileSize(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return round($bytes / 1048576, 2) . ' MB';
        }

        return round($bytes / 1024, 1) . ' KB';
    }

    /** Keep infrastructure exception details in server logs, not Livewire responses. */
    protected function reportToolFailure(\Throwable $exception, ?string $safeClientMessage = null): string
    {
        $this->logToolFailure($exception);

        return $safeClientMessage ?? __('ui.error_processing_generic');
    }

    private function logToolFailure(\Throwable $exception): void
    {
        Log::error('Tool operation failed.', [
            'component' => static::class,
            'file_job_id' => $this->fileJobId,
            'exception' => get_class($exception),
        ]);
    }

    /** Enforce the configured per-job limits for tools that accept multiple uploads. */
    protected function validateUploadBatchLimits(array $uploads, string $attribute = 'uploads'): void
    {
        $maxFiles = $this->getMaxBatchFiles();
        if (count($uploads) > $maxFiles) {
            throw ValidationException::withMessages([
                $attribute => [__('ui.error_too_many_files', ['max' => $maxFiles])],
            ]);
        }

        $maxTotalKb = (int) config('fileprocessor.limits.max_total_batch_kb', 102400);
        $maxTotalBytes = $maxTotalKb * 1024;
        $totalBytes = array_sum(array_map(
            static fn ($upload): int => is_object($upload) && method_exists($upload, 'getSize')
                ? (int) $upload->getSize()
                : 0,
            $uploads
        ));

        if ($totalBytes > $maxTotalBytes) {
            throw ValidationException::withMessages([
                $attribute => [__('ui.error_batch_too_large', ['size' => round($maxTotalKb / 1024, 1)])],
            ]);
        }
    }
}
