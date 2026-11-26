<?php

namespace App\Livewire\Tools;

use App\Enums\ToolType;
use App\Services\Pdf\PdfSplitService;
use App\Livewire\Tools\Concerns\UsesApiUploads;
use Illuminate\Validation\ValidationException;

class SplitPdfComponent extends BaseToolComponent
{
    use UsesApiUploads;

    public string $filename = '';
    public int $fileSizeBytes = 0;
    public string $fileSizeFormatted = '';

    /** Split mode: range, every_n, or all */
    public string $mode = 'range';

    /** Custom page ranges, e.g. 1-5, 8, 10-12 */
    public string $range = '1';

    /** Interval for every_n mode */
    public int|string|null $everyN = 2;

    public ?string $rangeError = null;

    public ?string $everyNError = null;

    /**
     * Page count is retained for split calculations.
     */
    public int $pageCount = 0;

    /**
     * Map of page number to split group info.
     *
     * @var array<int, array<string, mixed>>
     */
    public array $pageGroupMap = [];

    /**
     * Summary text for the split action button.
     */
    public string $submitSummaryText = '';

    public function mount(): void
    {
        $this->restoreActiveJob();
        $this->pageGroupMap = $this->getPageGroupMap();
        $this->submitSummaryText = $this->getSubmitSummaryText();
    }

    protected function getUploadToolKey(): string
    {
        return 'split_pdf';
    }

    protected function getToolType(): ToolType
    {
        return ToolType::SPLIT_PDF;
    }

    /**
     * Prepare PDF-specific options using the actual uploaded file.
     *
     * @param array<int, array<string, mixed>> $resolvedFiles
     */
    protected function prepareOptionsForResolvedFiles(array $resolvedFiles): void
    {
        if (count($resolvedFiles) !== 1) {
            throw ValidationException::withMessages([
                'files' => ['Exactly one PDF file is required for splitting.'],
            ]);
        }

        $filePath = $resolvedFiles[0]['absolute_path'];

        $this->pageCount = app(PdfSplitService::class)->getPageCount($filePath);

        if ($this->pageCount < 1) {
            throw ValidationException::withMessages([
                'files' => ['The uploaded PDF contains no pages.'],
            ]);
        }
    }

    /**
     * Validate component options prior to committing the upload session.
     *
     * @param array<string> $orderedFileIds
     */
    protected function validateOptionsBeforeCommit(array $orderedFileIds = []): void
    {
        if (count($orderedFileIds) !== 1) {
            throw ValidationException::withMessages([
                'files' => ['Exactly one PDF file is required for splitting.'],
            ]);
        }

        $this->validateActiveMode();

        if ($this->mode === 'range' && $this->rangeError) {
            throw ValidationException::withMessages([
                'range' => [$this->rangeError],
            ]);
        }

        if ($this->mode === 'every_n' && $this->everyNError) {
            throw ValidationException::withMessages([
                'everyN' => [$this->everyNError],
            ]);
        }
    }

    protected function buildJobInputMetadata(array $storedFiles, int $totalBytes): array
    {
        $groups = $this->getSplitGroups();

        $selectedPagesCount = 0;
        foreach ($groups as $group) {
            $selectedPagesCount += count($group['pages'] ?? []);
        }

        return [
            'file'                => $storedFiles[0],
            'clean_name'          => pathinfo($storedFiles[0], PATHINFO_FILENAME),
            'mode'                => $this->mode,
            'range'               => $this->range,
            'every_n'             => $this->everyN,
            'page_count'          => $this->pageCount,
            'groups_count'        => count($groups),
            'selected_page_count' => $selectedPagesCount ?: $this->pageCount,
            'ip'                  => request()->ip(),
        ];
    }

    public function setMode(string $newMode): void
    {
        if (in_array($newMode, ['range', 'every_n', 'all'], true)) {
            $this->mode = $newMode;
            $this->validateActiveMode();
        }
    }

    public function updatedRange(): void
    {
        $this->validateRange();
        $this->pageGroupMap = $this->getPageGroupMap();
        $this->submitSummaryText = $this->getSubmitSummaryText();
    }

    public function updatedEveryN(): void
    {
        $this->validateEveryN();
        $this->pageGroupMap = $this->getPageGroupMap();
        $this->submitSummaryText = $this->getSubmitSummaryText();
    }

    public function updatedPageCount(): void
    {
        $this->pageGroupMap = $this->getPageGroupMap();
        $this->submitSummaryText = $this->getSubmitSummaryText();
    }

    /**
     * Toggle a page in the selected range.
     */
    public function togglePage(int $page): void
    {
        if ($this->mode !== 'range' || $this->pageCount < 1) {
            return;
        }

        if ($page < 1 || $page > $this->pageCount) {
            return;
        }

        $currentPages = [];

        try {
            $pdfSplit = app(PdfSplitService::class);

            $currentPages = $pdfSplit->parsePageRange(
                $this->range,
                $this->pageCount
            );
        } catch (\Throwable $e) {
            $currentPages = [];
        }

        if (in_array($page, $currentPages, true)) {
            $currentPages = array_values(
                array_filter($currentPages, fn ($p) => $p !== $page)
            );
        } else {
            $currentPages[] = $page;
        }

        $this->range = empty($currentPages)
            ? ''
            : $this->buildRangeStringFromPages($currentPages);

        $this->validateRange();
        $this->pageGroupMap = $this->getPageGroupMap();
        $this->submitSummaryText = $this->getSubmitSummaryText();
    }

    /**
     * Validate custom page ranges.
     */
    public function validateRange(): bool
    {
        $this->rangeError = null;

        if ($this->pageCount < 1) {
            return true;
        }

        $trimmed = trim($this->range);

        if ($trimmed === '') {
            $this->rangeError = __('tools.split_pdf.error_empty_range');

            return false;
        }

        $parts = explode(',', $trimmed);
        $allPages = [];
        $seen = [];
        $duplicates = [];

        foreach ($parts as $part) {
            $part = trim($part);

            if ($part === '') {
                continue;
            }

            if (str_contains($part, '-')) {
                if (! preg_match('/^(\d+)\s*-\s*(\d+)$/', $part, $m)) {
                    $this->rangeError = __('tools.split_pdf.error_invalid_format', [
                        'part' => $part,
                    ]);

                    return false;
                }

                $start = (int) $m[1];
                $end = (int) $m[2];

                if ($start <= 0 || $end <= 0) {
                    $this->rangeError = __('tools.split_pdf.error_invalid_format', [
                        'part' => $part,
                    ]);

                    return false;
                }

                if ($start > $end) {
                    $this->rangeError = __('tools.split_pdf.error_invalid_interval', [
                        'part' => $part,
                    ]);

                    return false;
                }

                if ($start > $this->pageCount) {
                    $this->rangeError = __('tools.split_pdf.error_page_exceeds', [
                        'page' => $start,
                        'max' => $this->pageCount,
                    ]);

                    return false;
                }

                if ($end > $this->pageCount) {
                    $this->rangeError = __('tools.split_pdf.error_page_exceeds', [
                        'page' => $end,
                        'max' => $this->pageCount,
                    ]);

                    return false;
                }

                for ($i = $start; $i <= $end; $i++) {
                    if (isset($seen[$i])) {
                        $duplicates[] = $i;
                    }

                    $seen[$i] = true;
                    $allPages[] = $i;
                }
            } else {
                if (! preg_match('/^\d+$/', $part)) {
                    $this->rangeError = __('tools.split_pdf.error_invalid_format', [
                        'part' => $part,
                    ]);

                    return false;
                }

                $page = (int) $part;

                if ($page <= 0) {
                    $this->rangeError = __('tools.split_pdf.error_invalid_format', [
                        'part' => $part,
                    ]);

                    return false;
                }

                if ($page > $this->pageCount) {
                    $this->rangeError = __('tools.split_pdf.error_page_exceeds', [
                        'page' => $page,
                        'max' => $this->pageCount,
                    ]);

                    return false;
                }

                if (isset($seen[$page])) {
                    $duplicates[] = $page;
                }

                $seen[$page] = true;
                $allPages[] = $page;
            }
        }

        if (! empty($duplicates)) {
            $dupStr = implode(', ', array_unique($duplicates));

            $this->rangeError = __('tools.split_pdf.error_duplicate_pages', [
                'pages' => $dupStr,
            ]);

            return false;
        }

        if (empty($allPages)) {
            $this->rangeError = __('tools.split_pdf.error_empty_range');

            return false;
        }

        return true;
    }

    /**
     * Validate every_n mode.
     */
    public function validateEveryN(): bool
    {
        $this->everyNError = null;

        if ($this->pageCount < 1) {
            return true;
        }

        $n = (int) $this->everyN;

        if ($n < 1 || $n > $this->pageCount) {
            $this->everyNError = __('tools.split_pdf.error_every_n_invalid', [
                'max' => $this->pageCount,
            ]);

            return false;
        }

        return true;
    }

    public function validateActiveMode(): bool
    {
        if ($this->mode === 'range') {
            return $this->validateRange();
        }

        if ($this->mode === 'every_n') {
            return $this->validateEveryN();
        }

        return true;
    }

    /**
     * Generate split groups for the preview.
     */
    public function getSplitGroups(): array
    {
        if ($this->pageCount < 1) {
            return [];
        }

        $pdfSplit = app(PdfSplitService::class);

        try {
            if ($this->mode === 'range') {
                if (! $this->validateRange()) {
                    return [];
                }

                return $pdfSplit->parseRangeGroups(
                    $this->range,
                    $this->pageCount
                );
            }

            if ($this->mode === 'every_n') {
                if (! $this->validateEveryN()) {
                    return [];
                }

                return $pdfSplit->generateEveryNGroups(
                    $this->pageCount,
                    (int) $this->everyN
                );
            }

            if ($this->mode === 'all') {
                return $pdfSplit->generateIndividualGroups($this->pageCount);
            }
        } catch (\Throwable $e) {
            return [];
        }

        return [];
    }

    /**
     * Map each page to its split group.
     */
    public function getPageGroupMap(): array
    {
        $groups = $this->getSplitGroups();
        $map = [];

        foreach ($groups as $group) {
            $colorIdx = ($group['id'] - 1) % 6;

            foreach ($group['pages'] as $page) {
                $map[$page] = [
                    'id'         => $group['id'],
                    'label'      => $group['label'],
                    'colorIndex' => $colorIdx,
                ];
            }
        }

        return $map;
    }

    /**
     * Summary for the submit button.
     */
    public function getSubmitSummaryText(): string
    {
        $groups = $this->getSplitGroups();
        $groupCount = count($groups);

        $selectedPagesCount = 0;
        foreach ($groups as $group) {
            $selectedPagesCount += count($group['pages'] ?? []);
        }

        if ($selectedPagesCount === 0) {
            $selectedPagesCount = $this->pageCount;
        }

        if ($groupCount <= 1) {
            return __('tools.split_pdf.btn_summary_single', [
                'pages' => $selectedPagesCount,
            ]);
        }

        return __('tools.split_pdf.btn_summary_multiple', [
            'count' => $groupCount,
            'pages' => $selectedPagesCount,
        ]);
    }

    public function getPageGroupMapProperty(): array
    {
        return $this->getPageGroupMap();
    }

    public function resetState(): void
    {
        parent::resetState();

        $this->filename = '';
        $this->fileSizeBytes = 0;
        $this->fileSizeFormatted = '';
        $this->pageCount = 0;
        $this->range = '1';
        $this->everyN = 2;
        $this->rangeError = null;
        $this->everyNError = null;
        $this->pageGroupMap = [];
        $this->submitSummaryText = '';
        $this->mode = 'range';
    }

    public function cancelToolUpload(): void
    {
        parent::cancelToolUpload();

        $this->resetState();
    }

    protected function formatFileSize(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 1) . ' MB';
        }

        return number_format(max(1, round($bytes / 1024))) . ' KB';
    }

    protected function buildRangeStringFromPages(array $pages): string
    {
        sort($pages);

        $pages = array_values(array_unique($pages));

        if (empty($pages)) {
            return '';
        }

        $ranges = [];
        $start = $pages[0];
        $prev = $start;

        for ($i = 1; $i < count($pages); $i++) {
            if ($pages[$i] === $prev + 1) {
                $prev = $pages[$i];
            } else {
                $ranges[] = ($start === $prev)
                    ? (string) $start
                    : "{$start}-{$prev}";

                $start = $pages[$i];
                $prev = $start;
            }
        }

        $ranges[] = ($start === $prev)
            ? (string) $start
            : "{$start}-{$prev}";

        return implode(', ', $ranges);
    }

    public function render()
    {
        $this->pageGroupMap = $this->getPageGroupMap();
        $this->submitSummaryText = $this->getSubmitSummaryText();

        return view('livewire.tools.split-pdf-api', [
            'splitGroups'       => $this->getSplitGroups(),
            'pageGroupMap'      => $this->pageGroupMap,
            'submitSummaryText' => $this->submitSummaryText,
        ])->layout('layouts.app', [
            'title'       => __('tools.split_pdf.title'),
            'description' => __('tools.split_pdf.desc'),
        ]);
    }
}
