<?php

namespace App\Livewire\Tools;

use App\Enums\ToolType;
use App\Livewire\Tools\Concerns\UsesApiUploads;
use Illuminate\Validation\ValidationException;

class JpgToPdfComponent extends BaseToolComponent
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
        return 'jpg_to_pdf';
    }

    protected function getToolType(): ToolType
    {
        return ToolType::JPG_TO_PDF;
    }

    protected function validateOptionsBeforeCommit(array $orderedFileIds = []): void
    {
        $maxFiles = (int) config('uploads.profiles.jpg_to_pdf.max_files', 50);

        if (count($orderedFileIds) < 1) {
            throw ValidationException::withMessages([
                'files' => [__('validation.required', ['attribute' => __('ui.files')])],
            ]);
        }

        if (count($orderedFileIds) > $maxFiles) {
            throw ValidationException::withMessages([
                'files' => [__('ui.error_too_many_files', ['max' => $maxFiles])],
            ]);
        }

        $normalizedIds = array_map(static fn ($id) => is_string($id) ? trim($id) : '', $orderedFileIds);
        if (in_array('', $normalizedIds, true) || count(array_unique($normalizedIds)) !== count($normalizedIds)) {
            throw ValidationException::withMessages([
                'files' => [__('ui.error_upload_corrupt')],
            ]);
        }

        $this->validate([
            'pageSize'    => 'required|in:a4,letter,legal,fit',
            'orientation' => 'required|in:portrait,landscape,auto',
            'margin'      => 'required|numeric|min:0|max:50',
        ]);
    }

    /**
     * Validate actual uploaded image bytes before copying them to a processing job.
     *
     * @param array<int, array<string, mixed>> $resolvedFiles
     */
    protected function prepareOptionsForResolvedFiles(array $resolvedFiles): void
    {
        $allowedMimes = config('uploads.profiles.jpg_to_pdf.allowed_mimes', []);

        foreach ($resolvedFiles as $file) {
            $path = (string) ($file['absolute_path'] ?? '');
            $expectedMime = strtolower((string) ($file['mime'] ?? ''));
            $imageInfo = $path !== '' && is_file($path) ? @getimagesize($path) : false;
            $actualMime = strtolower((string) ($imageInfo['mime'] ?? ''));

            if (
                $imageInfo === false
                || ! in_array($expectedMime, $allowedMimes, true)
                || $actualMime !== $expectedMime
                || (int) ($imageInfo[0] ?? 0) < 1
                || (int) ($imageInfo[1] ?? 0) < 1
            ) {
                throw ValidationException::withMessages([
                    'files' => [__('ui.error_upload_corrupt')],
                ]);
            }
        }
    }

    protected function buildJobInputMetadata(array $storedFiles, int $totalBytes): array
    {
        return [
            'files'           => $storedFiles,
            'page_size'       => $this->pageSize,
            'orientation'     => $this->orientation,
            'margin'          => $this->margin,
            'output_filename' => 'images_document.pdf',
            'ip'              => request()->ip(),
        ];
    }

    public function render()
    {
        return view('livewire.tools.jpg-to-pdf-api')
            ->layout('layouts.app', [
                'title'       => __('tools.jpg_to_pdf.title'),
                'description' => __('tools.jpg_to_pdf.desc'),
            ]);
    }
}
