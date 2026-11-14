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

        // 7. Inspect HEIC/HEIF ISO-BMFF dimensions to protect against decompression bombs
        if (in_array(strtolower($detectedMime), ['image/heic', 'image/heif', 'image/heic-sequence', 'image/heif-sequence'], true)) {
            $heicValidation = $this->validateHeicDimensions($path);
            if (! $heicValidation['valid']) {
                return $heicValidation;
            }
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

    /**
     * Inspect ISO-BMFF structure of a HEIC/HEIF file to guard against oversized image dimensions.
     *
     * @return array{
     *     valid: bool,
     *     error_code?: string,
     *     message?: string,
     *     max_pixels?: int,
     *     width?: int,
     *     height?: int
     * }
     */
    public function validateHeicDimensions(string $path): array
    {
        $maxMegapixels = (int) config('uploads.heic.max_megapixels', 100);
        $maxHeaderBytes = (int) config('uploads.heic.max_header_bytes', 2097152);
        $strict = (bool) config('uploads.heic.strict_header_parse', true);

        $handle = @fopen($path, 'rb');
        if (! $handle) {
            return [
                'valid' => ! $strict,
                'error_code' => 'heic_unparseable',
                'message' => 'Unable to read HEIC file header for dimension inspection.',
            ];
        }

        try {
            $buffer = fread($handle, $maxHeaderBytes);
        } finally {
            fclose($handle);
        }

        if ($buffer === false || strlen($buffer) < 16) {
            return [
                'valid' => ! $strict,
                'error_code' => 'heic_unparseable',
                'message' => 'HEIC file header is too short or unreadable.',
            ];
        }

        $ispes = [];
        $malformed = false;

        $this->parseIsoBmffBoxes($buffer, 0, strlen($buffer), [], $ispes, $malformed);

        if ($malformed || empty($ispes)) {
            if ($strict) {
                return [
                    'valid' => false,
                    'error_code' => 'heic_unparseable',
                    'message' => 'Unable to parse valid HEIC image spatial extents (ispe) from file header.',
                ];
            }

            return ['valid' => true];
        }

        $maxPixelsAllowed = $maxMegapixels * 1000000;
        $maxFoundArea = 0;
        $maxWidth = 0;
        $maxHeight = 0;

        foreach ($ispes as $ispe) {
            $w = $ispe['width'];
            $h = $ispe['height'];
            if ($w <= 0 || $h <= 0) {
                if ($strict) {
                    return [
                        'valid' => false,
                        'error_code' => 'heic_unparseable',
                        'message' => 'HEIC image declared invalid non-positive dimensions.',
                    ];
                }

                continue;
            }

            $area = $w * $h;
            if ($area > $maxFoundArea) {
                $maxFoundArea = $area;
                $maxWidth = $w;
                $maxHeight = $h;
            }
        }

        if ($maxFoundArea > $maxPixelsAllowed) {
            return [
                'valid' => false,
                'error_code' => 'image_dimensions_too_large',
                'message' => "The image dimensions ({$maxWidth}x{$maxHeight}) exceed the maximum allowed limit of {$maxMegapixels} megapixels.",
            ];
        }

        return [
            'valid' => true,
            'max_pixels' => $maxFoundArea,
            'width' => $maxWidth,
            'height' => $maxHeight,
        ];
    }

    /**
     * Recursively walk ISO-BMFF boxes up to the bounded buffer limit.
     *
     * @param  array<string>  $path
     * @param  array<array{width: int, height: int, path: string}>  $ispes
     */
    protected function parseIsoBmffBoxes(
        string &$bytes,
        int $offset,
        int $end,
        array $path,
        array &$ispes,
        bool &$malformed
    ): void {
        while ($offset + 8 <= $end) {
            $u = unpack('Nsize/a4type', substr($bytes, $offset, 8));
            if (! $u) {
                $malformed = true;

                return;
            }

            $size = $u['size'];
            $type = $u['type'];
            $hdrSize = 8;

            if ($size === 1) {
                if ($offset + 16 > $end) {
                    $malformed = true;

                    return;
                }
                $u64 = unpack('Jlargesize', substr($bytes, $offset + 8, 8));
                if (! $u64) {
                    $malformed = true;

                    return;
                }
                $size = $u64['largesize'];
                $hdrSize = 16;
            } elseif ($size === 0) {
                $size = $end - $offset;
            }

            if ($size < $hdrSize) {
                $malformed = true;

                return;
            }

            $boxEnd = $offset + $size;
            if ($boxEnd > $end) {
                $boxEnd = $end;
            }

            $payloadOffset = $offset + $hdrSize;
            $currentPath = array_merge($path, [$type]);

            if ($type === 'meta') {
                // FullBox: 4 bytes version + flags
                if ($payloadOffset + 4 <= $boxEnd) {
                    $this->parseIsoBmffBoxes($bytes, $payloadOffset + 4, $boxEnd, $currentPath, $ispes, $malformed);
                } else {
                    $malformed = true;

                    return;
                }
            } elseif ($type === 'iprp' || $type === 'ipco') {
                $this->parseIsoBmffBoxes($bytes, $payloadOffset, $boxEnd, $currentPath, $ispes, $malformed);
            } elseif ($type === 'ispe') {
                // FullBox: 4 bytes version/flags, then width (u32), height (u32) = 12 bytes
                if ($payloadOffset + 12 <= $boxEnd) {
                    $d = unpack('Nverflags/Nwidth/Nheight', substr($bytes, $payloadOffset, 12));
                    if ($d) {
                        $ispes[] = [
                            'width' => (int) $d['width'],
                            'height' => (int) $d['height'],
                            'path' => implode(' > ', $currentPath),
                        ];
                    } else {
                        $malformed = true;
                    }
                } else {
                    $malformed = true;
                }
            }

            $offset += $size;
        }
    }
}
