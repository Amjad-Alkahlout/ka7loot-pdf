<?php

namespace App\Livewire\Tools;

use App\Enums\ToolType;
use App\Livewire\Tools\Concerns\UsesApiUploads;
use Illuminate\Validation\ValidationException;

class MergePdfComponent extends BaseToolComponent
{
    use UsesApiUploads;

    /** Defensive property in case client attempts to sync pageCount */
    public int $pageCount = 0;

    public function mount(): void
    {
        $this->restoreActiveJob();
    }

    protected function getUploadToolKey(): string
    {
        return 'merge_pdf';
    }

    protected function getToolType(): ToolType
    {
        return ToolType::MERGE_PDF;
    }

    protected function validateOptionsBeforeCommit(array $orderedFileIds = []): void
    {
        if (count($orderedFileIds) < 2) {
            throw ValidationException::withMessages([
                'files' => ['At least two PDF files are required for merging.'],
            ]);
        }
    }

    protected function buildJobInputMetadata(array $storedFiles, int $totalBytes): array
    {
        return [
            'files'           => $storedFiles,
            'output_filename' => 'merged_document.pdf',
            'ip'              => request()->ip(),
        ];
    }

    public function render()
    {
        return view('livewire.tools.merge-pdf-api')
            ->layout('layouts.app', [
                'title'       => __('tools.merge_pdf.title'),
                'description' => __('tools.merge_pdf.desc'),
            ]);
    }
}
