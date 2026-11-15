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
     * Generate two derivatives (small 320px q75 and medium 1600px q80) from a single HEIC decode.
     *
     * @return array{thumb: string, preview: string}
     */
    public function generateThumbnail(UploadFile $file): array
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
        $previewRelativePath = "{$baseDir}/{$sessionId}/{$file->id}.preview.jpg";
        $thumbAbsolutePath = $disk->path($thumbRelativePath);
        $previewAbsolutePath = $disk->path($previewRelativePath);

        $tempRawRelative = "{$baseDir}/{$sessionId}/{$file->id}.".bin2hex(random_bytes(8)).'.raw.jpg';
        $tempRawAbsolute = $disk->path($tempRawRelative);

        try {
            // 1. Single decode: Convert HEIC to high-quality master raw JPEG
            $this->heicConverter->convertToJpeg($sourceAbsolutePath, $tempRawAbsolute, 90);

            if (! is_file($tempRawAbsolute) || filesize($tempRawAbsolute) === 0) {
                throw new RuntimeException('HEIC decode produced empty output.');
            }

            // 2. Open master JPEG with GD
            $im = @imagecreatefromjpeg($tempRawAbsolute);
            if (! $im) {
                throw new RuntimeException('Failed to load decoded HEIC image for resizing.');
            }

            $origW = imagesx($im);
            $origH = imagesy($im);
            $maxDim = max($origW, $origH);

            // Small derivative: long edge 320 px, JPEG q75
            $scaleSmall = $maxDim > 320 ? 320 / $maxDim : 1.0;
            $smallW = max(1, (int) round($origW * $scaleSmall));
            $smallH = max(1, (int) round($origH * $scaleSmall));
            $smallIm = imagecreatetruecolor($smallW, $smallH);
            imagecopyresampled($smallIm, $im, 0, 0, 0, 0, $smallW, $smallH, $origW, $origH);
            imagejpeg($smallIm, $thumbAbsolutePath, 75);
            imagedestroy($smallIm);

            // Medium derivative: long edge 1600 px, JPEG q80
            $scaleMed = $maxDim > 1600 ? 1600 / $maxDim : 1.0;
            $medW = max(1, (int) round($origW * $scaleMed));
            $medH = max(1, (int) round($origH * $scaleMed));
            $medIm = imagecreatetruecolor($medW, $medH);
            imagecopyresampled($medIm, $im, 0, 0, 0, 0, $medW, $medH, $origW, $origH);
            imagejpeg($medIm, $previewAbsolutePath, 80);
            imagedestroy($medIm);

            imagedestroy($im);

            return [
                'thumb' => $thumbRelativePath,
                'preview' => $previewRelativePath,
            ];
        } finally {
            if (is_file($tempRawAbsolute)) {
                @unlink($tempRawAbsolute);
            }
        }
    }

    /**
     * Backward-compatible alias for generateThumbnail returning the preview path.
     */
    public function generatePreview(UploadFile $file): string
    {
        $res = $this->generateThumbnail($file);

        return $res['preview'];
    }

    public function getThumbnailRelativePath(UploadFile $file): string
    {
        $baseDir = config('uploads.directory', 'uploads');

        return "{$baseDir}/{$file->upload_session_id}/{$file->id}.thumb.jpg";
    }

    public function getPreviewRelativePath(UploadFile $file): string
    {
        $baseDir = config('uploads.directory', 'uploads');

        return "{$baseDir}/{$file->upload_session_id}/{$file->id}.preview.jpg";
    }

    public function deleteDerivatives(UploadFile $file): bool
    {
        $disk = Storage::disk(config('uploads.disk', 'local'));
        $thumbPath = $this->getThumbnailRelativePath($file);
        $previewPath = $this->getPreviewRelativePath($file);

        $deleted = false;
        if ($disk->exists($thumbPath)) {
            $deleted = $disk->delete($thumbPath) || $deleted;
        }
        if ($disk->exists($previewPath)) {
            $deleted = $disk->delete($previewPath) || $deleted;
        }

        return $deleted;
    }

    public function deleteThumbnail(UploadFile $file): bool
    {
        return $this->deleteDerivatives($file);
    }

    public function deletePreview(UploadFile $file): bool
    {
        return $this->deleteDerivatives($file);
    }
}
