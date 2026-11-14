<?php

namespace App\Jobs;

use App\Models\UploadFile;
use App\Services\Upload\UploadThumbnailService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class GenerateUploadThumbnailJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 120;

    public function __construct(
        public string $fileId,
    ) {
        $this->onQueue(config('uploads.thumbnails.queue', 'thumbnails'));
    }

    public function uniqueId(): string
    {
        return $this->fileId;
    }

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [2, 5];
    }

    public function handle(UploadThumbnailService $thumbnailService): void
    {
        /** @var UploadFile|null $file */
        $file = UploadFile::find($this->fileId);

        // Does NOTHING if the file row is gone, not stored, or thumb_status is not pending
        if (! $file || $file->status !== UploadFile::STATUS_STORED || $file->thumb_status !== UploadFile::THUMB_PENDING) {
            return;
        }

        $thumbRelativePath = null;

        // Conversion happens with no DB transaction open
        try {
            $thumbRelativePath = $thumbnailService->generateThumbnail($file);
        } catch (Throwable $e) {
            Log::warning('Upload thumbnail generation failed', [
                'file_id' => $this->fileId,
                'error' => $e->getMessage(),
            ]);

            $this->markFailed('thumbnail_generation_failed');

            return;
        }

        // Conditional update sets ready only if the file is still stored and thumb_status = pending
        $affected = DB::table('upload_files')
            ->where('id', $this->fileId)
            ->where('status', UploadFile::STATUS_STORED)
            ->where('thumb_status', UploadFile::THUMB_PENDING)
            ->update([
                'thumb_status' => UploadFile::THUMB_READY,
                'updated_at' => now(),
            ]);

        // If the file was deleted or status changed meanwhile, delete the thumbnail file
        if ($affected === 0 && $thumbRelativePath) {
            $disk = Storage::disk(config('uploads.disk', 'local'));
            $disk->delete($thumbRelativePath);
        }
    }

    public function failed(?Throwable $exception = null): void
    {
        $this->markFailed('thumbnail_generation_failed');
    }

    protected function markFailed(string $errorCode): void
    {
        DB::table('upload_files')
            ->where('id', $this->fileId)
            ->where('status', UploadFile::STATUS_STORED)
            ->where('thumb_status', UploadFile::THUMB_PENDING)
            ->update([
                'thumb_status' => UploadFile::THUMB_FAILED,
                'error_code' => $errorCode,
                'updated_at' => now(),
            ]);
    }
}
