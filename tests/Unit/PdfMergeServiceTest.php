<?php

namespace Tests\Unit;

use App\Services\Pdf\PdfMergeService;
use App\Services\Pdf\RotatableFpdi;
use App\Services\System\SystemBinaryDetector;
use FPDF;
use Mockery;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class PdfMergeServiceTest extends TestCase
{
    protected string $testDir;
    protected SystemBinaryDetector $detector;

    protected function setUp(): void
    {
        parent::setUp();
        $this->testDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pdf_merge_test_' . uniqid('', true);
        if (!is_dir($this->testDir)) {
            mkdir($this->testDir, 0777, true);
        }
        $this->detector = app(SystemBinaryDetector::class);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->testDir)) {
            $files = glob($this->testDir . '/*');
            foreach ($files as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
            @rmdir($this->testDir);
        }
        parent::tearDown();
    }

    protected function createSamplePdf(string $filename, int $pages = 2): string
    {
        $path = $this->testDir . DIRECTORY_SEPARATOR . $filename;
        $pdf = new FPDF();

        for ($i = 1; $i <= $pages; $i++) {
            $pdf->AddPage();
            $pdf->SetFont('Arial', 'B', 16);
            $pdf->Cell(40, 10, "Document: {$filename} - Page {$i}");
        }

        $pdf->Output($path, 'F');
        return $path;
    }

    protected function createPermissionsEncryptedPdf(string $filename, int $pages = 2): string
    {
        $plain = $this->createSamplePdf('temp_plain_' . $filename, $pages);
        $encrypted = $this->testDir . DIRECTORY_SEPARATOR . $filename;
        $gsPath = $this->detector->getGhostscriptPath();

        $process = new Process([
            $gsPath,
            '-sDEVICE=pdfwrite',
            '-dCompatibilityLevel=1.7',
            '-dNOPAUSE',
            '-dQUIET',
            '-dBATCH',
            '-sOwnerPassword=secret123',
            '-sUserPassword=',
            '-dEncryptionR=3',
            '-dKeyLength=128',
            '-dPermissions=-3904',
            "-sOutputFile={$encrypted}",
            $plain,
        ]);
        $process->run();
        @unlink($plain);

        $this->assertTrue($process->isSuccessful(), "Ghostscript failed to create encrypted PDF: " . $process->getErrorOutput());
        $this->assertFileExists($encrypted);

        // Verify FPDI alone rejects it directly
        $threw = false;
        try {
            $fpdi = new RotatableFpdi();
            $fpdi->setSourceFile($encrypted);
        } catch (\Throwable $e) {
            $threw = true;
            $this->assertStringContainsString('encrypted', strtolower($e->getMessage()));
        }
        $this->assertTrue($threw, "Precondition failed: Encrypted PDF must be rejected by FPDI without normalization.");

        return $encrypted;
    }

    public function test_merge_multiple_normal_unencrypted_pdfs(): void
    {
        $service = new PdfMergeService($this->detector);
        $doc1 = $this->createSamplePdf('normal1.pdf', 2);
        $doc2 = $this->createSamplePdf('normal2.pdf', 3);
        $output = $this->testDir . DIRECTORY_SEPARATOR . 'merged_normal.pdf';

        $result = $service->merge([$doc1, $doc2], $output);

        $this->assertFileExists($output);
        $this->assertSame(5, $result['total_pages']);
        $this->assertSame(2, $result['files_count']);
        $this->assertGreaterThan(0, $result['size_bytes']);

        $reader = new RotatableFpdi();
        $count = $reader->setSourceFile($output);
        $this->assertSame(5, $count);
    }

    public function test_merge_permissions_encrypted_pdf_with_ghostscript_normalization(): void
    {
        $service = new PdfMergeService($this->detector);
        $doc1 = $this->createSamplePdf('normal.pdf', 2);
        $doc2 = $this->createPermissionsEncryptedPdf('encrypted.pdf', 3);
        $output = $this->testDir . DIRECTORY_SEPARATOR . 'merged_with_encrypted.pdf';

        $result = $service->merge([$doc1, $doc2], $output);

        $this->assertFileExists($output);
        $this->assertSame(5, $result['total_pages']);
        $this->assertSame(2, $result['files_count']);

        $reader = new RotatableFpdi();
        $count = $reader->setSourceFile($output);
        $this->assertSame(5, $count);
    }

    public function test_merge_mix_of_normal_and_encrypted_pdfs_in_order(): void
    {
        $service = new PdfMergeService($this->detector);
        $doc1 = $this->createSamplePdf('mix1_normal.pdf', 2);
        $doc2 = $this->createPermissionsEncryptedPdf('mix2_encrypted.pdf', 4);
        $doc3 = $this->createSamplePdf('mix3_normal.pdf', 1);
        $output = $this->testDir . DIRECTORY_SEPARATOR . 'merged_mix.pdf';

        $result = $service->merge([$doc1, $doc2, $doc3], $output);

        $this->assertFileExists($output);
        $this->assertSame(7, $result['total_pages']);
        $this->assertSame(3, $result['files_count']);

        $reader = new RotatableFpdi();
        $count = $reader->setSourceFile($output);
        $this->assertSame(7, $count);
    }

    public function test_ghostscript_unavailable_throws_meaningful_exception(): void
    {
        $mockDetector = Mockery::mock(SystemBinaryDetector::class);
        $mockDetector->shouldReceive('hasGhostscript')->andReturn(false);
        $mockDetector->shouldReceive('getGhostscriptPath')->andReturn(null);

        $service = new PdfMergeService($mockDetector);
        $doc1 = $this->createSamplePdf('doc1.pdf', 2);
        $doc2 = $this->createPermissionsEncryptedPdf('doc2_enc.pdf', 2);
        $output = $this->testDir . DIRECTORY_SEPARATOR . 'merged_fail.pdf';

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/Ghostscript is not available/i');

        $service->merge([$doc1, $doc2], $output);
    }

    public function test_ghostscript_normalization_failure_throws_meaningful_exception(): void
    {
        $mockDetector = Mockery::mock(SystemBinaryDetector::class);
        $mockDetector->shouldReceive('hasGhostscript')->andReturn(true);
        // Point to an invalid executable to simulate normalization failure
        $mockDetector->shouldReceive('getGhostscriptPath')->andReturn('non_existent_binary_xyz_123');

        $service = new PdfMergeService($mockDetector);
        $doc1 = $this->createSamplePdf('doc1.pdf', 2);
        $doc2 = $this->createPermissionsEncryptedPdf('doc2_enc.pdf', 2);
        $output = $this->testDir . DIRECTORY_SEPARATOR . 'merged_fail.pdf';

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/Ghostscript normalization failed/i');

        $service->merge([$doc1, $doc2], $output);
    }

    public function test_temporary_files_are_cleaned_up_after_success_and_failure(): void
    {
        $service = new PdfMergeService($this->detector);
        $doc1 = $this->createSamplePdf('clean1.pdf', 1);
        $doc2 = $this->createPermissionsEncryptedPdf('clean2_enc.pdf', 2);
        $output = $this->testDir . DIRECTORY_SEPARATOR . 'clean_out.pdf';

        $service->merge([$doc1, $doc2], $output);

        // Check system temp dir has no leftover pdf_merge_norm_* directories
        $tempPattern = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pdf_merge_norm_*';
        $leftovers = glob($tempPattern);
        $this->assertEmpty($leftovers, "Found leftover temporary directories after successful merge: " . json_encode($leftovers));
    }

    public function test_original_uploaded_files_remain_unchanged(): void
    {
        $service = new PdfMergeService($this->detector);
        $doc1 = $this->createSamplePdf('orig1.pdf', 2);
        $doc2 = $this->createPermissionsEncryptedPdf('orig2_enc.pdf', 3);

        $hash1Before = hash_file('sha256', $doc1);
        $hash2Before = hash_file('sha256', $doc2);

        $output = $this->testDir . DIRECTORY_SEPARATOR . 'merged_orig.pdf';
        $service->merge([$doc1, $doc2], $output);

        $this->assertSame($hash1Before, hash_file('sha256', $doc1), "Original file 1 was modified!");
        $this->assertSame($hash2Before, hash_file('sha256', $doc2), "Original file 2 was modified!");
    }

    public function test_merging_five_files_with_mixed_page_counts_succeeds(): void
    {
        $files = [
            $this->createSamplePdf('mixed_001.pdf', 32),
            $this->createSamplePdf('mixed_002.pdf', 36),
            $this->createSamplePdf('mixed_003.pdf', 100),
            $this->createSamplePdf('mixed_004.pdf', 3),
            $this->createSamplePdf('mixed_005.pdf', 21),
        ];

        $service = new PdfMergeService($this->detector);
        $output = $this->testDir . DIRECTORY_SEPARATOR . 'merged_mixed_five_files.pdf';

        $result = $service->merge($files, $output);

        $this->assertFileExists($output);
        $this->assertSame(5, $result['files_count']);
        // 32 + 36 + 100 + 3 + 21 = 192 total pages
        $this->assertSame(192, $result['total_pages']);
        $this->assertGreaterThan(0, $result['size_bytes']);

        $reader = new RotatableFpdi();
        $count = $reader->setSourceFile($output);
        $this->assertSame(192, $count);
    }
}
