<?php

namespace App\Livewire\Tools\Concerns;

use App\Actions\File\DispatchFileJobAction;
use App\Enums\JobStatus;
use App\Enums\ToolType;
use App\Models\FileJob;
use App\Models\UploadSession;
use App\Services\File\FileStorageManager;
use App\Services\Upload\UploadedFileResolver;
use App\Services\Upload\UploadSessionService;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

trait UsesApiUploads
{
    /**
     * Tool identifier for upload session.
     */
    abstract protected function getUploadToolKey(): string;

    /**
     * Eloquent ToolType enum value for the tool job.
     */
    abstract protected function getToolType(): ToolType;

    /**
     * Build input_metadata payload for the FileJob.
     *
     * @param array<string> $storedFiles
     * @return array<string, mixed>
     */
    abstract protected function buildJobInputMetadata(
        array $storedFiles,
        int $totalBytes
    ): array;

    /**
     * Validate component options prior to committing the upload session.
     *
     * @param array<string> $orderedFileIds
     */
    protected function validateOptionsBeforeCommit(array $orderedFileIds = []): void
    {
        // Default: no additional options to validate.
    }

    /**
     * Prepare tool-specific options after uploaded files are resolved.
     *
     * @param array<int, array<string, mixed>> $resolvedFiles
     */
    protected function prepareOptionsForResolvedFiles(array $resolvedFiles): void
    {
        // Default: no additional preparation required.
    }

    /**
     * Session key used to track the currently active processing job.
     */
    protected function getActiveJobSessionKey(): string
    {
        return 'active_file_job_' . $this->getUploadToolKey();
    }

    /**
     * Resolve the target filename extension from detected mime or original filename.
     *
     * @param array<string, mixed> $resolvedFile
     */
    protected function resolveFileExtension(array $resolvedFile): string
    {
        $mime = strtolower((string) ($resolvedFile['detected_mime'] ?? ''));

        $mimeMap = [
            'image/heic' => 'heic',
            'image/heif' => 'heif',
            'image/heic-sequence' => 'heic',
            'image/heif-sequence' => 'heif',
            'image/jpeg' => 'jpg',
            'image/jpg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'application/pdf' => 'pdf',
        ];

        if (isset($mimeMap[$mime])) {
            return $mimeMap[$mime];
        }

        $ext = pathinfo(
            (string) ($resolvedFile['original_name'] ?? ''),
            PATHINFO_EXTENSION
        );

        return strtolower($ext) ?: 'bin';
    }

    /**
     * Restore in-progress job state on component mount / reload.
     */
    public function restoreActiveJob(): void
    {
        $jobId = session()->get($this->getActiveJobSessionKey());

        if (! $jobId) {
            return;
        }

        $this->fileJobId = $jobId;
        $job = $this->findCurrentJob();

        if (! $job || $job->isExpired()) {
            session()->forget($this->getActiveJobSessionKey());

            $this->fileJobId = null;
            $this->jobStatus = 'empty';

            return;
        }

        if ($job->status === JobStatus::COMPLETED) {
            $this->jobStatus = 'completed';
        } elseif ($job->status === JobStatus::FAILED) {
            $this->jobStatus = 'failed';
            $this->errorMessage = __('ui.error_processing_generic');
        } else {
            $this->jobStatus = 'processing';
            $this->statusMessage = __('ui.status_processing');
        }
    }

    /**
     * Commit an API upload session for processing.
     *
     * @param string $sessionId
     * @param array<string> $orderedFileIds
     */
    public function commitApiUpload(string $sessionId, array $orderedFileIds): void
    {
        $this->resetToolSpecificFileMetadata();
        $this->validateOptionsBeforeCommit($orderedFileIds);

        $this->jobStatus = 'processing';
        $this->statusMessage = __('ui.status_processing');
        $this->errorMessage = null;

        $sessionService = app(UploadSessionService::class);
        $owner = $sessionService->resolveOwner(request());

        $session = UploadSession::find($sessionId);

        if (! $session || ! $session->isOwnedBy($owner['user_id'], $owner['guest_key'])) {
            $this->jobStatus = 'failed';
            $this->errorMessage = __('ui.error_processing_generic');

            return;
        }

        try {
            $sessionService->claimForProcessing($session, $orderedFileIds);
        } catch (\Throwable $e) {
            $this->jobStatus = 'failed';
            $this->errorMessage = $this->reportToolFailure($e);

            return;
        }

        $storage = app(FileStorageManager::class);
        $jobId = Str::uuid()->toString();
        $jobDirCreated = false;

        try {
            $resolver = app(UploadedFileResolver::class);

            $resolvedFiles = $resolver->forProcessing(
                $sessionId,
                $orderedFileIds,
                $owner
            );

            if (empty($resolvedFiles)) {
                throw new \RuntimeException('No files to process.');
            }

            /*
             * Prepare tool-specific data from the actual server-side files.
             * For Split PDF, this reads the real PDF page count.
             */
            $this->prepareOptionsForResolvedFiles($resolvedFiles);

            /*
             * Validate options again after tool-specific data is available.
             */
            $this->validateOptionsBeforeCommit($orderedFileIds);

            $storage->getJobDirectory($jobId);
            $jobDirCreated = true;

            $targetDisk = Storage::disk(
                config('fileprocessor.storage.disk', 'local')
            );

            $tempPath = config(
                'fileprocessor.storage.temp_path',
                'secure_temp'
            );

            $storedFiles = [];
            $totalBytes = 0;

            foreach ($resolvedFiles as $index => $resolved) {
                $padIndex = str_pad(
                    (string) ($index + 1),
                    3,
                    '0',
                    STR_PAD_LEFT
                );

                $ext = $this->resolveFileExtension($resolved);

                $serverFileName = "{$padIndex}_{$resolved['id']}.{$ext}";

                $destinationRelativePath = "{$tempPath}/{$jobId}/{$serverFileName}";

                $copied = copy(
                    $resolved['absolute_path'],
                    $targetDisk->path($destinationRelativePath)
                );

                if (! $copied) {
                    throw new \RuntimeException(
                        "Failed to copy file [{$resolved['id']}] to job directory."
                    );
                }

                $storedFiles[] = $serverFileName;
                $totalBytes += (int) $resolved['size'];
            }

            $metadata = $this->buildJobInputMetadata(
                $storedFiles,
                $totalBytes
            );

            $retentionMinutes = config(
                'fileprocessor.retention.file_retention_minutes',
                60
            );

            $job = FileJob::create([
                'id' => $jobId,
                'tool_type' => $this->getToolType(),
                'status' => JobStatus::PENDING,
                'download_token' => Str::random(48),
                'input_metadata' => $metadata,
                'expires_at' => now()->addMinutes($retentionMinutes),
            ]);

            $this->fileJobId = $job->id;

            session()->put(
                $this->getActiveJobSessionKey(),
                $job->id
            );

            $dispatcher = app(DispatchFileJobAction::class);

            $dispatcher->execute(
                $job,
                (int) round($totalBytes / 1024),
                count($storedFiles)
            );

            $sessionService->markConsumed($session);

            $this->pollJobStatus();

        } catch (ValidationException $e) {
            /*
             * Validation failed before job creation.
             * Release the upload claim and let Livewire display the errors.
             */
            try {
                $sessionService->releaseClaim($session);
            } catch (\Throwable) {
            }

            $this->jobStatus = 'empty';
            $this->statusMessage = null;

            throw $e;

        } catch (\Throwable $e) {
            session()->forget($this->getActiveJobSessionKey());

            if ($jobDirCreated) {
                try {
                    $storage->deleteJobDirectory($jobId);
                } catch (\Throwable) {
                }
            }

            try {
                $sessionService->releaseClaim($session);
            } catch (\Throwable) {
            }

            $this->jobStatus = 'failed';
            $this->errorMessage = $this->reportToolFailure($e);
        }
    }

    /**
     * Reset tool upload, clearing active session references
     * and dispatching Alpine reset event.
     */
    public function resetUpload(): void
    {
        session()->forget($this->getActiveJobSessionKey());

        $this->dispatch('api-uploader-reset');

        parent::resetUpload();
    }

    /**
     * Reset entire workflow, clearing active job from session.
     */
    public function resetWorkflow(): void
    {
        session()->forget($this->getActiveJobSessionKey());

        parent::resetWorkflow();
    }

    /**
     * Delete files immediately from server, clearing active job from session.
     */
    public function deleteNow(FileStorageManager $storage): void
    {
        session()->forget($this->getActiveJobSessionKey());

        parent::deleteNow($storage);
    }

    /**
     * Clear lingering file-specific metrics prior to processing a new upload.
     */
    protected function resetToolSpecificFileMetadata(): void
    {
        if (property_exists($this, 'fileSizeBytes')) {
            $this->fileSizeBytes = 0;
        }
        if (property_exists($this, 'pageCount')) {
            $this->pageCount = 0;
        }
    }
}
