<?php

namespace App\Services\Pdf;

use App\Services\System\SystemBinaryDetector;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Process\Process;

class PdfMergeService
{
    public function __construct(
        protected ?SystemBinaryDetector $detector = null,
    ) {
        $this->detector = $detector ?? app(SystemBinaryDetector::class);
    }

    /**
     * Merge multiple PDF documents into a single output PDF.
     *
     * @param array<string> $sourcePaths Array of absolute paths to source PDF files in order
     * @param string $outputPath Absolute path to output merged PDF
     * @return array{
     *     output_path: string,
     *     total_pages: int,
     *     files_count: int,
     *     size_bytes: int
     * }
     */
    public function merge(array $sourcePaths, string $outputPath): array
    {
        if (count($sourcePaths) < 2) {
            throw new InvalidArgumentException("At least two PDF files are required for merging.");
        }

        foreach ($sourcePaths as $path) {
            if (!file_exists($path)) {
                throw new InvalidArgumentException("Source PDF not found: {$path}");
            }
        }

        $pdf = new RotatableFpdi();
        $totalPages = 0;
        $temporaryFiles = [];

        try {
            foreach ($sourcePaths as $filePath) {
                $effectivePath = $filePath;

                try {
                    $pageCount = $pdf->setSourceFile($effectivePath);
                } catch (\Throwable $e) {
                    if ($this->isNormalizableParserError($e)) {
                        if (!$this->detector?->hasGhostscript()) {
                            throw new RuntimeException("Cannot parse PDF '{$filePath}': document requires Ghostscript normalization, but Ghostscript is not available ({$e->getMessage()}).", 0, $e);
                        }

                        $effectivePath = $this->normalizeWithGhostscript($filePath);
                        $temporaryFiles[] = $effectivePath;
                        $pageCount = $pdf->setSourceFile($effectivePath);
                    } else {
                        throw $e;
                    }
                }

                for ($pageNo = 1; $pageNo <= $pageCount; $pageNo++) {
                    $templateId = $pdf->importPage($pageNo);
                    $size = $pdf->getTemplateSize($templateId);

                    $pdf->AddPage($size['orientation'], [$size['width'], $size['height']]);
                    $pdf->useTemplate($templateId);
                    $totalPages++;
                }
            }

            $pdf->Output($outputPath, 'F');

            return [
                'output_path' => $outputPath,
                'total_pages' => $totalPages,
                'files_count' => count($sourcePaths),
                'size_bytes'  => (int) filesize($outputPath),
            ];
        } catch (\Throwable $e) {
            if ($e instanceof InvalidArgumentException) {
                throw $e;
            }
            if ($e instanceof RuntimeException && (str_contains($e->getMessage(), 'requires Ghostscript') || str_contains($e->getMessage(), 'Ghostscript normalization failed'))) {
                throw $e;
            }
            throw new RuntimeException("PDF merge failed: {$e->getMessage()}", 0, $e);
        } finally {
            $this->cleanupTemporaryFiles($temporaryFiles);
        }
    }

    /**
     * Determine whether an exception from FPDI indicates an unsupported parser feature
     * (such as standard permissions encryption, cross-reference streams, or compression)
     * that can be resolved via Ghostscript normalization.
     */
    protected function isNormalizableParserError(\Throwable $e): bool
    {
        $msg = strtolower($e->getMessage());

        return str_contains($msg, 'encrypted')
            || str_contains($msg, 'compression technique')
            || str_contains($msg, 'fpdi')
            || str_contains($msg, 'cross-reference')
            || str_contains($msg, 'stream');
    }

    /**
     * Normalize a source PDF using Ghostscript to convert modern stream compression,
     * cross-reference streams, or permissions encryption into standard PDF 1.4 objects.
     */
    protected function normalizeWithGhostscript(string $sourcePath): string
    {
        $gsPath = $this->detector?->getGhostscriptPath();
        if (!$gsPath) {
            throw new RuntimeException("Ghostscript binary not available for PDF normalization.");
        }

        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pdf_merge_norm_' . uniqid('', true) . '_' . bin2hex(random_bytes(4));
        if (!is_dir($tmpDir)) {
            mkdir($tmpDir, 0777, true);
        }

        $outPath = $tmpDir . DIRECTORY_SEPARATOR . 'normalized.pdf';

        $process = new Process([
            $gsPath,
            '-sDEVICE=pdfwrite',
            '-dCompatibilityLevel=1.4',
            '-dNOPAUSE',
            '-dQUIET',
            '-dBATCH',
            "-sOutputFile={$outPath}",
            $sourcePath,
        ]);
        $process->setTimeout(60);
        $process->run();

        if (!$process->isSuccessful() || !file_exists($outPath) || filesize($outPath) === 0) {
            $err = trim($process->getErrorOutput() ?: $process->getOutput());
            @unlink($outPath);
            @rmdir($tmpDir);
            throw new RuntimeException("Ghostscript normalization failed for '{$sourcePath}': {$err}");
        }

        return $outPath;
    }

    /**
     * Clean up any temporary normalized files and their directories.
     *
     * @param array<string> $temporaryFiles
     */
    protected function cleanupTemporaryFiles(array $temporaryFiles): void
    {
        foreach ($temporaryFiles as $tempPath) {
            if (file_exists($tempPath)) {
                @unlink($tempPath);
                $parentDir = dirname($tempPath);
                if (is_dir($parentDir) && str_contains(basename($parentDir), 'pdf_merge_norm_')) {
                    @rmdir($parentDir);
                }
            }
        }
    }
}

