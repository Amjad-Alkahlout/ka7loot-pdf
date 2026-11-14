<?php

namespace App\Services\Upload;

use App\Models\UploadFile;
use App\Services\Image\HeicConverterService;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class UploadThumbnailService
{
    public function __construct(
        protected HeicConverterService $heicConverter,
    ) {}

    /**
     * Generate a thumbnail JPEG for an uploaded file using HeicConverterService and GD resize.
     * Output is stored at {directory}/{sessionId}/{fileId}.thumb.jpg.
     *
     * @return string Relative path on the uploads disk
     */
    public function generateThumbnail(UploadFile $file): string
    {
        $diskName = config('uploads.disk', 'local');
        $disk = Storage::disk($diskName);
        $baseDir = config('uploads.directory', 'uploads');

        $sessionId = (string) $file->upload_session_id;
        $sourceRelativePath = (string) ($file->storage_path ?: "{$baseDir}/{$sessionId}/{$file->id}.bin");

        if (! $disk->exists($sourceRelativePath)) {
            throw new RuntimeException("Source upload file not found on disk: {$sourceRelativePath}");
        }

        $sourceAbsolutePath = $disk->path($sourceRelativePath);
        $thumbRelativePath = "{$baseDir}/{$sessionId}/{$file->id}.thumb.jpg";
        $thumbAbsolutePath = $disk->path($thumbRelativePath);

        $tempRawRelative = "{$baseDir}/{$sessionId}/{$file->id}.".bin2hex(random_bytes(8)).'.raw.jpg';
        $tempRawAbsolute = $disk->path($tempRawRelative);

        try {
            // 1. Convert HEIC to intermediate raw JPEG
            $this->heicConverter->convertToJpeg($sourceAbsolutePath, $tempRawAbsolute, 70);

            if (! is_file($tempRawAbsolute) || filesize($tempRawAbsolute) === 0) {
                throw new RuntimeException('HEIC conversion produced empty output.');
            }

            // 2. Resize to max_px (default 200) using GD
            $maxPx = (int) config('uploads.thumbnails.max_px', 200);

            if (extension_loaded('gd') && ($srcImg = @imagecreatefromjpeg($tempRawAbsolute))) {
                $origW = imagesx($srcImg);
                $origH = imagesy($srcImg);
                $scale = min($maxPx / max(1, $origW), $maxPx / max(1, $origH), 1.0);
                $thumbW = max(1, (int) round($origW * $scale));
                $thumbH = max(1, (int) round($origH * $scale));

                $thumbImg = imagecreatetruecolor($thumbW, $thumbH);
                imagecopyresampled($thumbImg, $srcImg, 0, 0, 0, 0, $thumbW, $thumbH, $origW, $origH);
                imagejpeg($thumbImg, $thumbAbsolutePath, 75);

                imagedestroy($srcImg);
                imagedestroy($thumbImg);
                @unlink($tempRawAbsolute);
            } else {
                @rename($tempRawAbsolute, $thumbAbsolutePath);
            }

            if (! is_file($thumbAbsolutePath) || filesize($thumbAbsolutePath) === 0) {
                throw new RuntimeException('Thumbnail resizing failed to produce output.');
            }

            return $thumbRelativePath;
        } finally {
            if (is_file($tempRawAbsolute)) {
                @unlink($tempRawAbsolute);
            }
        }
    }

    /**
     * Get the relative storage path for a thumbnail.
     */
    public function getThumbnailRelativePath(UploadFile $file): string
    {
        $baseDir = config('uploads.directory', 'uploads');

        return "{$baseDir}/{$file->upload_session_id}/{$file->id}.thumb.jpg";
    }

    /**
     * Delete thumbnail from disk if present.
     */
    public function deleteThumbnail(UploadFile $file): bool
    {
        $disk = Storage::disk(config('uploads.disk', 'local'));
        $thumbPath = $this->getThumbnailRelativePath($file);

        if ($disk->exists($thumbPath)) {
            return $disk->delete($thumbPath);
        }

        return false;
    }
}
