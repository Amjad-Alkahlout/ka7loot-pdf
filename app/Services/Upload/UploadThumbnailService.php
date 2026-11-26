<?php

namespace App\Services\Upload;

use App\Models\UploadFile;
use App\Services\Image\HeicConverterService;
use App\Services\Pdf\PdfThumbnailService;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\ImageManager;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class UploadThumbnailService
{
    public function __construct(
        protected HeicConverterService $heicConverter,
        protected PdfThumbnailService $pdfThumbnail,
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

        if ($this->isPdf($file, $sourceAbsolutePath)) {
            if (! $this->pdfThumbnail->renderPageToFile($sourceAbsolutePath, $previewAbsolutePath, 1, 120, 85)) {
                throw new RuntimeException('PDF first-page preview could not be generated.');
            }

            if (! $this->pdfThumbnail->renderPageToFile($sourceAbsolutePath, $thumbAbsolutePath, 1, 72, 75)) {
                throw new RuntimeException('PDF thumbnail could not be generated.');
            }

            return [
                'thumb' => $thumbRelativePath,
                'preview' => $previewRelativePath,
            ];
        }

        $mime = strtolower((string) ($file->detected_mime ?? ''));
        $isHeic = in_array($mime, ['image/heic', 'image/heif', 'image/heic-sequence', 'image/heif-sequence'], true);
        $nativeImageMimes = ['image/jpeg', 'image/png', 'image/webp'];
        if (! $isHeic && ! in_array($mime, $nativeImageMimes, true)) {
            throw new RuntimeException("Unsupported image preview MIME type: {$mime}");
        }

        $sourceForDecode = $sourceAbsolutePath;
        $tempRawAbsolute = null;
        if ($isHeic) {
            $tempRawRelative = "{$baseDir}/{$sessionId}/{$file->id}.".bin2hex(random_bytes(8)).'.raw.jpg';
            $tempRawAbsolute = $disk->path($tempRawRelative);
            $sourceForDecode = $tempRawAbsolute;
        } else {
            $sourceInfo = @getimagesize($sourceAbsolutePath);
            if (! $sourceInfo || strtolower((string) ($sourceInfo['mime'] ?? '')) !== $mime) {
                throw new RuntimeException('Uploaded image content does not match its detected MIME type.');
            }

            if ((int) $sourceInfo[0] * (int) $sourceInfo[1] > 50_000_000) {
                throw new RuntimeException('Image dimensions exceed safe preview processing limits.');
            }
        }

        $im = null;
        $smallIm = null;
        $medIm = null;
        $derivativesReady = false;

        try {
            if ($isHeic) {
                $conversion = $this->heicConverter->convertToJpeg($sourceAbsolutePath, $sourceForDecode, 90);
                if (! is_file($sourceForDecode) || filesize($sourceForDecode) === 0 || empty($conversion['size_bytes'])) {
                    throw new RuntimeException('HEIC decode produced empty output.');
                }
            }

            if (! is_file($sourceForDecode) || filesize($sourceForDecode) === 0) {
                throw new RuntimeException($isHeic ? 'HEIC decode produced empty output.' : 'Uploaded image is empty.');
            }

            // Intervention's shared GD decoder auto-orients JPEGs from EXIF.
            $image = (new ImageManager(new GdDriver()))->read($sourceForDecode);
            $im = $image->core()->native();
            if (! $im) {
                throw new RuntimeException('Failed to decode uploaded image for preview generation.');
            }

            $origW = imagesx($im);
            $origH = imagesy($im);
            $maxDim = max($origW, $origH);

            // Small derivative: long edge 320 px, JPEG q75
            $scaleSmall = $maxDim > 320 ? 320 / $maxDim : 1.0;
            $smallW = max(1, (int) round($origW * $scaleSmall));
            $smallH = max(1, (int) round($origH * $scaleSmall));
            $smallIm = imagecreatetruecolor($smallW, $smallH);
            if ($smallIm) {
                imagealphablending($smallIm, true);
                imagefill($smallIm, 0, 0, imagecolorallocate($smallIm, 255, 255, 255));
            }
            if (! $smallIm || ! imagecopyresampled($smallIm, $im, 0, 0, 0, 0, $smallW, $smallH, $origW, $origH) || ! imagejpeg($smallIm, $thumbAbsolutePath, 75)) {
                throw new RuntimeException('Failed to write image thumbnail derivative.');
            }

            // Medium derivative: long edge 1600 px, JPEG q80
            $scaleMed = $maxDim > 1600 ? 1600 / $maxDim : 1.0;
            $medW = max(1, (int) round($origW * $scaleMed));
            $medH = max(1, (int) round($origH * $scaleMed));
            $medIm = imagecreatetruecolor($medW, $medH);
            if ($medIm) {
                imagealphablending($medIm, true);
                imagefill($medIm, 0, 0, imagecolorallocate($medIm, 255, 255, 255));
            }
            if (! $medIm || ! imagecopyresampled($medIm, $im, 0, 0, 0, 0, $medW, $medH, $origW, $origH) || ! imagejpeg($medIm, $previewAbsolutePath, 80)) {
                throw new RuntimeException('Failed to write image preview derivative.');
            }

            $derivativesReady = true;
            return [
                'thumb' => $thumbRelativePath,
                'preview' => $previewRelativePath,
            ];
        } finally {
            if (! $derivativesReady) {
                $disk->delete([$thumbRelativePath, $previewRelativePath]);
            }
            if ($smallIm) {
                imagedestroy($smallIm);
            }
            if ($medIm) {
                imagedestroy($medIm);
            }
            if ($im) {
                imagedestroy($im);
            }
            if ($tempRawAbsolute && is_file($tempRawAbsolute)) {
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

    protected function isPdf(UploadFile $file, string $sourceAbsolutePath = ''): bool
    {
        if ($file->detected_mime === 'application/pdf') {
            return true;
        }

        if (strtolower(pathinfo((string) $file->original_name, PATHINFO_EXTENSION)) === 'pdf') {
            return true;
        }

        if ($sourceAbsolutePath !== '' && is_file($sourceAbsolutePath) && filesize($sourceAbsolutePath) >= 5) {
            return @file_get_contents($sourceAbsolutePath, false, null, 0, 5) === '%PDF-';
        }

        return false;
    }
}
