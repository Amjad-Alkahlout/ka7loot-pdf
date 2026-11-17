<?php

namespace App\Livewire\Tools;

use App\Actions\File\DispatchFileJobAction;
use App\Actions\File\SanitizeUploadedFileAction;
use App\Enums\CompressionLevel;
use App\Enums\JobStatus;
use App\Enums\ToolType;
use App\Models\FileJob;
use App\Services\File\FileStorageManager;
use App\Services\Pdf\PdfSplitService;
use App\Services\System\SystemBinaryDetector;
use App\Livewire\Tools\Concerns\UsesApiUploads;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

class CompressPdfComponent extends BaseToolComponent
{
    use UsesApiUploads;

    /** @var \Livewire\Features\SupportFileUploads\TemporaryUploadedFile|null */
    public $upload = null;

    public function mount(): void
    {
        $this->restoreActiveJob();
    }

    protected function getUploadToolKey(): string
    {
        return 'compress_pdf';
    }

    protected function getUploadDriverFlag(): string
    {
        return 'uploads.drivers.compress_pdf';
    }

    protected function getToolType(): ToolType
    {
        return ToolType::COMPRESS_PDF;
    }

    protected function getUploadDisabledErrorMessage(): string
    {
        return 'API upload driver is not enabled for Compress PDF.';
    }

    protected function validateOptionsBeforeCommit(array $orderedFileIds = []): void
    {
        if (count($orderedFileIds) !== 1) {
            throw \Illuminate\Validation\ValidationException::withMessages([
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
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'compressionMethod' => [__('tools.compress_pdf.ghostscript_required_target')],
                ]);
            }

            if (! is_numeric($this->targetValue) || (float) $this->targetValue <= 0) {
                throw \Illuminate\Validation\ValidationException::withMessages([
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
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'targetValue' => [__('tools.validation_target_min', ['min' => $minKb])],
                ]);
            }

            if ($targetBytes > $maxMb * 1024 * 1024) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'targetValue' => [__('tools.validation_target_max', ['max' => $maxMb])],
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
            'ip'                 => request()->ip(),
        ];
    }

    public string $filename = '';
    public int $fileSizeBytes = 0;
    public string $fileSizeFormatted = '';
    public int $pageCount = 1;

    public string $compressionMethod = 'preset'; // 'preset' | 'target'
    public string $level = 'recommended';

    public ?string $targetValue = null;
    public string $targetUnit = 'mb'; // 'mb' | 'kb'
    public string $targetPriority = 'balanced'; // 'max_quality' | 'balanced' | 'smallest'

    public function updatedUpload(): void
    {
        $maxPdfKb = config('fileprocessor.limits.max_pdf_size_kb', 51200);

        $this->validate([
            'upload' => "required|file|max:{$maxPdfKb}",
        ]);

        if ($this->upload) {
            $this->jobStatus = 'uploaded';
            $this->filename = $this->upload->getClientOriginalName();
            $this->fileSizeBytes = (int) $this->upload->getSize();
            $this->fileSizeFormatted = $this->formatFileSize($this->fileSizeBytes);

            try {
                $pdfSplit = app(PdfSplitService::class);
                $this->pageCount = max(1, $pdfSplit->getPageCount($this->upload->getRealPath()));
            } catch (\Throwable $e) {
                $this->pageCount = 1;
            }

            if (! session()->has('preview_session_id')) {
                session()->put('preview_session_id', session()->getId());
            }

            // Set sensible default target size (approx. 50% of original)
            if (empty($this->targetValue)) {
                $sizeKb = $this->upload->getSize() / 1024;
                if ($sizeKb > 1024) {
                    $this->targetUnit = 'mb';
                    $this->targetValue = (string) round(($sizeKb / 1024) * 0.5, 1);
                } else {
                    $this->targetUnit = 'kb';
                    $this->targetValue = (string) max(20, (int) round($sizeKb * 0.5));
                }
            }
        }
    }

    public function cancelToolUpload(): void
    {
        parent::cancelToolUpload();
        $this->filename = '';
        $this->fileSizeBytes = 0;
        $this->fileSizeFormatted = '';
        $this->pageCount = 1;
    }

    public function getPreviewUrl(int $page = 1, int $dpi = 120): string
    {
        if (! $this->upload) {
            return '';
        }

        $sessionId = (string) (session()->get('preview_session_id') ?: session()->getId());
        session()->put('preview_session_id', $sessionId);

        return URL::temporarySignedRoute(
            'tools.pdf-preview',
            now()->addHour(),
            [
                'filename'   => $this->upload->getFilename(),
                'page'       => $page,
                'dpi'        => $dpi,
                'session_id' => $sessionId,
            ]
        );
    }

    public function getHighResPreviewUrl(int $page = 1): string
    {
        return $this->getPreviewUrl($page, 200);
    }

    public function process(
        SanitizeUploadedFileAction $sanitizer,
        FileStorageManager $storage,
        DispatchFileJobAction $dispatcher,
        SystemBinaryDetector $detector
    ): void {
        $maxPdfKb = config('fileprocessor.limits.max_pdf_size_kb', 51200);

        $this->validate([
            'upload'            => "required|file|max:{$maxPdfKb}",
            'compressionMethod' => 'required|in:preset,target',
        ]);

        $targetBytes = null;

        if ($this->compressionMethod === 'preset') {
            $this->validate([
                'level' => 'required|in:low,recommended,extreme',
            ]);
        } else {
            // Target size mode requires Ghostscript
            if (!$detector->hasGhostscript()) {
                $this->addError('compressionMethod', __('tools.compress_pdf.ghostscript_required_target'));
                return;
            }

            if (!is_numeric($this->targetValue) || (float) $this->targetValue <= 0) {
                $this->addError('targetValue', __('tools.validation_target_positive'));
                return;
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
                $this->addError('targetValue', __('tools.validation_target_min', ['min' => $minKb]));
                return;
            }

            if ($targetBytes > $maxMb * 1024 * 1024) {
                $this->addError('targetValue', __('tools.validation_target_max', ['max' => $maxMb]));
                return;
            }

            $originalBytes = $this->upload->getSize();
            if ($targetBytes >= $originalBytes) {
                $this->addError('targetValue', __('tools.validation_target_already_smaller'));
                return;
            }
        }

        $this->jobStatus = 'processing';
        $this->statusMessage = __('ui.status_processing');

        try {
            $jobId = Str::uuid()->toString();
            $storage->getJobDirectory($jobId);

            $sanitized = $sanitizer->execute($this->upload, ['application/pdf']);
            $this->upload->storeAs(config('fileprocessor.storage.temp_path', 'secure_temp') . "/{$jobId}", $sanitized['safe_filename'], config('fileprocessor.storage.disk', 'local'));

            $job = FileJob::create([
                'id'             => $jobId,
                'tool_type'      => ToolType::COMPRESS_PDF,
                'status'         => JobStatus::PENDING,
                'download_token' => Str::random(48),
                'input_metadata' => [
                    'file'               => $sanitized['safe_filename'],
                    'clean_name'         => pathinfo($sanitized['original_name'], PATHINFO_FILENAME),
                    'compression_method' => $this->compressionMethod,
                    'compression_level'  => $this->level,
                    'target_size_bytes'  => $targetBytes,
                    'target_value'       => $this->targetValue,
                    'target_unit'        => $this->targetUnit,
                    'target_priority'    => $this->targetPriority,
                    'ip'                 => request()->ip(),
                ],
                'expires_at'     => now()->addMinutes(config('fileprocessor.retention.job_retention_minutes', 60)),
            ]);

            $this->fileJobId = $job->id;
            $dispatcher->execute($job, (int) round($this->upload->getSize() / 1024));

            $this->pollJobStatus();
        } catch (\Throwable $e) {
            $this->jobStatus = 'failed';
            $this->errorMessage = $this->reportToolFailure($e);
        }
    }

    public function render(SystemBinaryDetector $detector)
    {
        $view = config('uploads.drivers.compress_pdf') === 'api'
            ? 'livewire.tools.compress-pdf-api'
            : 'livewire.tools.compress-pdf-component';

        return view($view, [
            'hasGhostscript' => $detector->hasGhostscript(),
        ])->layout('layouts.app', [
            'title'       => __('tools.compress_pdf.title'),
            'description' => __('tools.compress_pdf.desc'),
        ]);
    }
}
