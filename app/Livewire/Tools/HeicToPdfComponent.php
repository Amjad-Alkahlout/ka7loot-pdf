<?php

namespace App\Livewire\Tools;

use App\Enums\ToolType;
use App\Livewire\Tools\Concerns\UsesApiUploads;
use Illuminate\Validation\ValidationException;

class HeicToPdfComponent extends BaseToolComponent
{
    use UsesApiUploads;

    public string $pageSize = 'a4';

    public string $orientation = 'auto';

    public float $margin = 10.0;

    public function mount(): void
    {
        $this->restoreActiveJob();
    }

    protected function getUploadToolKey(): string
    {
        return 'heic_to_pdf';
    }

    protected function getToolType(): ToolType
    {
        return ToolType::HEIC_TO_PDF;
    }

    protected function validateOptionsBeforeCommit(array $orderedFileIds = []): void
    {
        $maxFiles = (int) config('fileprocessor.limits.max_batch_files', 50);

        if (count($orderedFileIds) < 1) {
            throw ValidationException::withMessages([
                'files' => ['At least one HEIC image is required for conversion.'],
            ]);
        }

        if (count($orderedFileIds) > $maxFiles) {
            throw ValidationException::withMessages([
                'files' => [__('ui.error_too_many_files', ['max' => $maxFiles])],
            ]);
        }

        $this->validate([
            'pageSize' => 'required|in:a4,letter,legal,fit',
            'orientation' => 'required|in:portrait,landscape,auto',
            'margin' => 'required|numeric|min:0|max:50',
        ]);
    }

    protected function buildJobInputMetadata(array $storedFiles, int $totalBytes): array
    {
        return [
            'files' => $storedFiles,
            'page_size' => $this->pageSize,
            'orientation' => $this->orientation,
            'margin' => $this->margin,
            'output_filename' => 'heic_images_document.pdf',
            'ip' => request()->ip(),
        ];
    }

    public function render()
    {
        return view('livewire.tools.heic-to-pdf-api')
            ->layout('layouts.app', [
                'title' => __('tools.heic_to_pdf.title'),
                'description' => __('tools.heic_to_pdf.desc'),
            ]);
    }
}
