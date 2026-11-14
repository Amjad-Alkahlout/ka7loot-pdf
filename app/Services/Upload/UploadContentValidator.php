<?php

namespace App\Services\Upload;

class UploadContentValidator
{
    /**
     * Validate an uploaded file at an absolute filesystem path against a tool profile.
     *
     * @param  string  $path  Absolute filesystem path to stored file
     * @param  string  $originalFilename  Client-provided original file name
     * @param array{
     *     allowed_extensions: array<string>,
     *     allowed_mimes: array<string>,
     *     max_file_bytes: int
     * } $profile
     * @return array{
     *     valid: bool,
     *     error_code?: string,
     *     message?: string,
     *     mime?: string,
     *     size?: int,
     *     sha256?: string
     * }
     */
    public function validate(string $path, string $originalFilename, array $profile): array
    {
        if (! file_exists($path) || ! is_readable($path)) {
            return [
                'valid' => false,
                'error_code' => 'file_unreadable',
                'message' => 'The uploaded file could not be read from storage.',
            ];
        }

        // 1. Extension allow-list check
        $extension = strtolower(pathinfo($originalFilename, PATHINFO_EXTENSION));
        $allowedExtensions = array_map('strtolower', $profile['allowed_extensions'] ?? []);

        if (! $extension || ! in_array($extension, $allowedExtensions, true)) {
            return [
                'valid' => false,
                'error_code' => 'unsupported_extension',
                'message' => 'The file extension is not permitted for this tool.',
            ];
        }

        // 2. Measure actual size from stored bytes on disk
        $sizeBytes = filesize($path);
        if ($sizeBytes === false || $sizeBytes === 0) {
            return [
                'valid' => false,
                'error_code' => 'empty_file',
                'message' => 'The uploaded file is empty (0 bytes).',
            ];
        }

        $maxFileBytes = (int) ($profile['max_file_bytes'] ?? 0);
        if ($maxFileBytes > 0 && $sizeBytes > $maxFileBytes) {
            return [
                'valid' => false,
                'error_code' => 'file_too_large',
                'message' => "The file exceeds the maximum allowed file size of {$maxFileBytes} bytes.",
            ];
        }

        // 3. Inspect magic bytes via finfo
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $detectedMime = $finfo ? finfo_file($finfo, $path) : null;
        if ($finfo) {
            finfo_close($finfo);
        }

        if (! $detectedMime) {
            return [
                'valid' => false,
                'error_code' => 'mime_detection_failed',
                'message' => 'Unable to determine the MIME type of the uploaded file.',
            ];
        }

        // Normalize JPEG aliases
        if ($detectedMime === 'image/pjpeg' || $detectedMime === 'image/jpg') {
            $detectedMime = 'image/jpeg';
        }

        // 4. Inspect ISO-BMFF box brand for HEIC/HEIF containers
        if (
            in_array($detectedMime, ['application/octet-stream', 'application/octetstream', 'video/mp4', 'application/mp4'], true)
            || str_starts_with($detectedMime, 'image/')
        ) {
            $heicMime = $this->detectHeicMime($path);
            if ($heicMime !== null) {
                $detectedMime = $heicMime;
            }
        }

        // 5. Allowed MIME list check for the tool profile
        $allowedMimes = array_map('strtolower', $profile['allowed_mimes'] ?? []);
        if (! in_array(strtolower($detectedMime), $allowedMimes, true)) {
            return [
                'valid' => false,
                'error_code' => 'unsupported_mime',
                'message' => "The detected MIME type ({$detectedMime}) is not supported for this tool.",
            ];
        }

        // 6. Cross-validate extension matches MIME family to prevent spoofing
        if (! $this->extensionMatchesMime($extension, $detectedMime)) {
            return [
                'valid' => false,
                'error_code' => 'extension_mime_mismatch',
                'message' => 'The file extension does not match its detected content format.',
            ];
        }

        $sha256 = hash_file('sha256', $path);

        return [
            'valid' => true,
            'mime' => $detectedMime,
            'size' => (int) $sizeBytes,
            'sha256' => $sha256 ?: null,
        ];
    }

    /**
     * Inspect ISO Base Media File header for HEIC / HEIF compatibility brands.
     */
    protected function detectHeicMime(string $path): ?string
    {
        $handle = @fopen($path, 'rb');
        if (! $handle) {
            return null;
        }

        try {
            $header = fread($handle, 32);
        } finally {
            fclose($handle);
        }

        if ($header === false || strlen($header) < 12 || substr($header, 4, 4) !== 'ftyp') {
            return null;
        }

        $brands = [];
        $majorBrand = substr($header, 8, 4);
        if ($majorBrand !== false) {
            $brands[] = $majorBrand;
        }

        $minorAndCompatible = substr($header, 16);
        for ($offset = 0; $offset + 4 <= strlen($minorAndCompatible); $offset += 4) {
            $brands[] = substr($minorAndCompatible, $offset, 4);
        }

        foreach ($brands as $brand) {
            if (in_array($brand, ['heic', 'heix', 'hevc', 'hevx', 'mif1', 'msf1'], true)) {
                return str_starts_with($brand, 'mif') || str_starts_with($brand, 'msf')
                    ? 'image/heif'
                    : 'image/heic';
            }
        }

        return null;
    }

    /**
     * Verify that extension is compatible with the detected MIME type.
     */
    protected function extensionMatchesMime(string $extension, string $mime): bool
    {
        $map = [
            'application/pdf' => ['pdf'],
            'image/jpeg' => ['jpg', 'jpeg'],
            'image/png' => ['png'],
            'image/webp' => ['webp'],
            'image/heic' => ['heic', 'heif'],
            'image/heif' => ['heic', 'heif'],
            'image/heic-sequence' => ['heic', 'heif'],
            'image/heif-sequence' => ['heic', 'heif'],
        ];

        $validExtensions = $map[strtolower($mime)] ?? [];

        return in_array(strtolower($extension), $validExtensions, true);
    }
}
