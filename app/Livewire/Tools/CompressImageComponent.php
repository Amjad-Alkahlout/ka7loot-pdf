<?php

namespace App\Livewire\Tools;

use App\Enums\ToolType;
use App\Livewire\Tools\Concerns\UsesApiUploads;
use Illuminate\Validation\ValidationException;

class CompressImageComponent extends BaseToolComponent
{
    use UsesApiUploads;

    private const MAX_IMAGE_PIXELS = 50_000_000;

    public string $compressionMethod = 'preset';

    public string $level = 'recommended';

    public ?string $targetValue = null;

    public string $targetUnit = 'kb';

    public string $targetPriority = 'balanced';

    public ?string $filename = null;

    public ?int $fileSizeBytes = null;

    public ?string $fileSizeFormatted = null;

    public ?int $imageWidth = null;

    public ?int $imageHeight = null;

    public function mount(): void
    {
        $this->restoreActiveJob();
    }

    protected function getUploadToolKey(): string
    {
        return 'compress_image';
    }

    protected function getToolType(): ToolType
    {
        return ToolType::COMPRESS_IMAGE;
    }

    protected function resolveFileExtension(array $resolvedFile): string
    {
        $extension = strtolower(pathinfo((string) ($resolvedFile['original_name'] ?? ''), PATHINFO_EXTENSION));

        // UploadContentValidator checks the extension against the actual MIME before
        // the file reaches this resolver, so keeping it preserves .jpg/.jpeg naming.
        if (in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            return $extension;
        }

        return match (strtolower((string) ($resolvedFile['mime'] ?? ''))) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => 'jpg',
        };
    }

    protected function validateOptionsBeforeCommit(array $orderedFileIds = []): void
    {
        if (count($orderedFileIds) !== 1) {
            throw ValidationException::withMessages([
                'files' => ['Exactly one image file is required for compression.'],
            ]);
        }

        $this->validate([
            'compressionMethod' => 'required|in:preset,target',
        ]);

        if ($this->compressionMethod === 'preset') {
            $this->validate([
                'level' => 'required|in:low,recommended,extreme',
            ]);

            return;
        }

        $this->validate([
            'targetUnit' => 'required|in:kb,mb',
            'targetPriority' => 'required|in:max_quality,balanced,smallest',
        ]);

        // The first validation runs before the server resolves the stored file.
        // The legacy target default is populated after resolution below.
        if (($this->targetValue === null || trim($this->targetValue) === '') && $this->fileSizeBytes === null) {
            return;
        }

        if (! is_numeric($this->targetValue) || (float) $this->targetValue <= 0) {
            throw ValidationException::withMessages([
                'targetValue' => [__('tools.validation_target_positive')],
            ]);
        }

        $targetBytes = $this->targetSizeBytes();
        $minKb = (int) config('fileprocessor.target_compression.min_target_kb', 10);
        $maxMb = (int) config('fileprocessor.target_compression.max_target_mb', 50);

        if ($targetBytes < $minKb * 1024) {
            throw ValidationException::withMessages([
                'targetValue' => [__('tools.validation_target_min', ['min' => $minKb])],
            ]);
        }

        if ($targetBytes > $maxMb * 1024 * 1024) {
            throw ValidationException::withMessages([
                'targetValue' => [__('tools.validation_target_max', ['max' => $maxMb])],
            ]);
        }

        if ($this->fileSizeBytes !== null && $targetBytes >= $this->fileSizeBytes) {
            throw ValidationException::withMessages([
                'targetValue' => [__('tools.validation_target_already_smaller')],
            ]);
        }
    }

    protected function prepareOptionsForResolvedFiles(array $resolvedFiles): void
    {
        $file = $resolvedFiles[0] ?? null;
        if (! $file) {
            return;
        }

        $this->filename = (string) ($file['original_name'] ?? 'image');
        $this->fileSizeBytes = (int) ($file['size'] ?? 0);
        $this->fileSizeFormatted = $this->formatFileSize($this->fileSizeBytes);

        $dimensions = @getimagesize((string) ($file['absolute_path'] ?? ''));
        if (! $dimensions || ! isset($dimensions[0], $dimensions[1]) || $dimensions[0] < 1 || $dimensions[1] < 1) {
            throw ValidationException::withMessages([
                'files' => [__('tools.compress_image.invalid_dimensions')],
            ]);
        }

        $width = (int) $dimensions[0];
        $height = (int) $dimensions[1];

        if ($width > intdiv(self::MAX_IMAGE_PIXELS, $height)) {
            throw ValidationException::withMessages([
                'files' => [__('tools.compress_image.pixel_limit', ['max' => self::MAX_IMAGE_PIXELS / 1_000_000])],
            ]);
        }

        $this->imageWidth = $width;
        $this->imageHeight = $height;

        if ($this->compressionMethod === 'target' && empty($this->targetValue)) {
            $sizeKb = $this->fileSizeBytes / 1024;
            if ($sizeKb > 1024) {
                $this->targetUnit = 'mb';
                $this->targetValue = (string) round(($sizeKb / 1024) * 0.5, 1);
            } else {
                $this->targetUnit = 'kb';
                $this->targetValue = (string) max(20, (int) round($sizeKb * 0.5));
            }
        }
    }

    protected function buildJobInputMetadata(array $storedFiles, int $totalBytes): array
    {
        return [
            'file' => $storedFiles[0],
            'clean_name' => pathinfo($this->filename ?? $storedFiles[0], PATHINFO_FILENAME),
            'compression_method' => $this->compressionMethod,
            'compression_level' => $this->level,
            'target_size_bytes' => $this->compressionMethod === 'target' ? $this->targetSizeBytes() : null,
            'target_value' => $this->targetValue,
            'target_unit' => $this->targetUnit,
            'target_priority' => $this->targetPriority,
            'ip' => request()->ip(),
        ];
    }

    protected function resetToolSpecificFileMetadata(): void
    {
        $this->filename = null;
        $this->fileSizeBytes = null;
        $this->fileSizeFormatted = null;
        $this->imageWidth = null;
        $this->imageHeight = null;
    }

    private function targetSizeBytes(): int
    {
        $value = (float) $this->targetValue;

        return $this->targetUnit === 'mb'
            ? (int) round($value * 1024 * 1024)
            : (int) round($value * 1024);
    }

    public function render()
    {
        return view('livewire.tools.compress-image-api')
            ->layout('layouts.app', [
                'title' => __('tools.compress_image.title'),
                'description' => __('tools.compress_image.desc'),
            ]);
    }
}
