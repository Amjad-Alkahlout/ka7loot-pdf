<?php

namespace App\Livewire\Tools;

use App\Enums\ToolType;
use App\Livewire\Tools\Concerns\UsesApiUploads;
use App\Services\System\SystemBinaryDetector;
use Illuminate\Validation\ValidationException;

class CompressPdfComponent extends BaseToolComponent
{
    use UsesApiUploads;

    public function mount(): void
    {
        $this->restoreActiveJob();
    }

    protected function getUploadToolKey(): string
    {
        return 'compress_pdf';
    }

    protected function getToolType(): ToolType
    {
        return ToolType::COMPRESS_PDF;
    }

    /**
     * Capture uploaded file properties after secure file resolution.
     *
     * @param array<int, array<string, mixed>> $resolvedFiles
     */
    protected function prepareOptionsForResolvedFiles(array $resolvedFiles): void
    {
        if (count($resolvedFiles) !== 1) {
            throw ValidationException::withMessages([
                'files' => ['Exactly one PDF file is required for compression.'],
            ]);
        }

        $this->fileSizeBytes = (int) ($resolvedFiles[0]['size'] ?? 0);
        $this->filename = (string) ($resolvedFiles[0]['original_name'] ?? '');
    }

    protected function validateOptionsBeforeCommit(array $orderedFileIds = []): void
    {
        if (count($orderedFileIds) !== 1) {
            throw ValidationException::withMessages([
                'files' => ['Exactly one PDF file is required for compression.'],
            ]);
        }

        $this->validate([
            'compressionMethod' => 'required|in:preset,target',
        ]);

        if ($this->compressionMethod === 'preset') {
            $this->validate([
                'level' => 'required|in:low,recommended,extreme',
            ]);
        } else {
            $detector = app(SystemBinaryDetector::class);
            if (! $detector->hasGhostscript()) {
                throw ValidationException::withMessages([
                    'compressionMethod' => [__('tools.compress_pdf.ghostscript_required_target')],
                ]);
            }

            if (! is_numeric($this->targetValue) || (float) $this->targetValue <= 0) {
                throw ValidationException::withMessages([
                    'targetValue' => [__('tools.validation_target_positive')],
                ]);
            }

            $this->validate([
                'targetUnit'     => 'required|in:kb,mb',
                'targetPriority' => 'required|in:max_quality,balanced,smallest',
            ]);

            $val = (float) $this->targetValue;
            $targetBytes = ($this->targetUnit === 'mb')
                ? (int) round($val * 1024 * 1024)
                : (int) round($val * 1024);

            $minKb = config('fileprocessor.target_compression.min_target_kb', 10);
            $maxMb = config('fileprocessor.target_compression.max_target_mb', 50);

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

            if ($this->fileSizeBytes > 0 && $targetBytes >= $this->fileSizeBytes) {
                throw ValidationException::withMessages([
                    'targetValue' => [__('tools.validation_target_already_smaller')],
                ]);
            }
        }
    }

    protected function buildJobInputMetadata(array $storedFiles, int $totalBytes): array
    {
        $targetBytes = null;
        if ($this->compressionMethod === 'target') {
            $val = (float) $this->targetValue;
            $targetBytes = ($this->targetUnit === 'mb')
                ? (int) round($val * 1024 * 1024)
                : (int) round($val * 1024);
        }

        return [
            'file'               => $storedFiles[0],
            'clean_name'         => pathinfo($storedFiles[0], PATHINFO_FILENAME),
            'compression_method' => $this->compressionMethod,
            'compression_level'  => $this->level,
            'target_size_bytes'  => $targetBytes,
            'target_value'       => $this->targetValue,
            'target_unit'        => $this->targetUnit,
            'target_priority'    => $this->targetPriority,
            'priority'           => $this->targetPriority,
            'ip'                 => request()->ip(),
        ];
    }

    public string $filename = '';
    public int $fileSizeBytes = 0;
    public string $compressionMethod = 'preset'; // 'preset' | 'target'
    public string $level = 'recommended';

    public ?string $targetValue = null;
    public string $targetUnit = 'mb'; // 'mb' | 'kb'
    public string $targetPriority = 'balanced'; // 'max_quality' | 'balanced' | 'smallest'

    public function resetState(): void
    {
        parent::resetState();

        $this->filename = '';
        $this->fileSizeBytes = 0;
        $this->compressionMethod = 'preset';
        $this->level = 'recommended';
        $this->targetValue = null;
        $this->targetUnit = 'mb';
        $this->targetPriority = 'balanced';
    }

    public function render(SystemBinaryDetector $detector)
    {
        return view('livewire.tools.compress-pdf-api', [
            'hasGhostscript' => $detector->hasGhostscript(),
        ])->layout('layouts.app', [
            'title'       => __('tools.compress_pdf.title'),
            'description' => __('tools.compress_pdf.desc'),
        ]);
    }
}

