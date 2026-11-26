<?php

namespace Tests\Unit;

use App\Enums\PageOrientation;
use App\Enums\PageSize;
use App\Services\Image\HeicConverterService;
use App\Services\Pdf\HeicToPdfService;
use App\Services\Pdf\JpgToPdfService;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class HeicToPdfServiceTest extends TestCase
{
    protected string $testDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->testDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'heic_to_pdf_unit_' . uniqid('', true);
        if (!is_dir($this->testDir)) {
            mkdir($this->testDir, 0777, true);
        }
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

    public function test_throws_exception_when_heic_paths_array_is_empty(): void
    {
        $service = app(HeicToPdfService::class);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('At least one HEIC image is required.');

        $service->convertFilesToPdf(
            [],
            $this->testDir . DIRECTORY_SEPARATOR . 'out.pdf',
            PageSize::A4,
            PageOrientation::AUTO,
            10.0,
            $this->testDir . DIRECTORY_SEPARATOR . 'temp'
        );
    }

    public function test_converts_heic_files_and_cleans_up_intermediate_jpegs(): void
    {
        $mockConverter = $this->createMock(HeicConverterService::class);
        $mockConverter->expects($this->exactly(2))
            ->method('convertToJpeg')
            ->willReturnCallback(function (string $input, string $output) {
                $img = imagecreatetruecolor(600, 400);
                imagejpeg($img, $output, 90);
                imagedestroy($img);

                return ['output_path' => $output, 'size_bytes' => (int) filesize($output)];
            });

        $jpgToPdf = app(JpgToPdfService::class);
        $service = new HeicToPdfService($mockConverter, $jpgToPdf);

        $outputPath = $this->testDir . DIRECTORY_SEPARATOR . 'final_document.pdf';
        $tempDir = $this->testDir . DIRECTORY_SEPARATOR . 'temp_conv';

        $res = $service->convertFilesToPdf(
            ['dummy1.heic', 'dummy2.heic'],
            $outputPath,
            PageSize::A4,
            PageOrientation::AUTO,
            10.0,
            $tempDir
        );

        $this->assertFileExists($outputPath);
        $this->assertSame($outputPath, $res['output_path']);
        $this->assertSame(2, $res['total_pages']);
        $this->assertGreaterThan(0, $res['size_bytes']);

        // Assert intermediate JPEGs were cleaned up
        $this->assertFileDoesNotExist($tempDir . DIRECTORY_SEPARATOR . 'converted_0.jpg');
        $this->assertFileDoesNotExist($tempDir . DIRECTORY_SEPARATOR . 'converted_1.jpg');
    }

    public function test_cleans_up_intermediate_jpegs_even_when_pdf_generation_fails(): void
    {
        $mockConverter = $this->createMock(HeicConverterService::class);
        $mockConverter->expects($this->once())
            ->method('convertToJpeg')
            ->willReturnCallback(function (string $input, string $output) {
                $img = imagecreatetruecolor(100, 100);
                imagejpeg($img, $output, 90);
                imagedestroy($img);

                return ['output_path' => $output, 'size_bytes' => (int) filesize($output)];
            });

        $mockJpgToPdf = $this->createMock(JpgToPdfService::class);
        $mockJpgToPdf->expects($this->once())
            ->method('convertImagesToPdf')
            ->willThrowException(new RuntimeException('PDF engine disk full simulation'));

        $service = new HeicToPdfService($mockConverter, $mockJpgToPdf);
        $tempDir = $this->testDir . DIRECTORY_SEPARATOR . 'fail_temp';

        try {
            $service->convertFilesToPdf(
                ['dummy.heic'],
                $this->testDir . DIRECTORY_SEPARATOR . 'fail.pdf',
                PageSize::LETTER,
                PageOrientation::PORTRAIT,
                0.0,
                $tempDir
            );
            $this->fail('Expected exception was not thrown');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('PDF engine disk full', $e->getMessage());
        }

        // Verify intermediate file was cleaned up despite exception
        $this->assertFileDoesNotExist($tempDir . DIRECTORY_SEPARATOR . 'converted_0.jpg');
    }

    public function test_real_heic_to_pdf_conversion_if_fixtures_exist(): void
    {
        $realFixture = 'C:\\heic-fixtures\\IMG_8050.HEIC';
        if (!file_exists($realFixture)) {
            $this->markTestSkipped('Real HEIC fixture not available.');
        }

        $service = app(HeicToPdfService::class);
        $outputPath = $this->testDir . DIRECTORY_SEPARATOR . 'real_output.pdf';
        $tempDir = $this->testDir . DIRECTORY_SEPARATOR . 'real_temp';

        $res = $service->convertFilesToPdf(
            [$realFixture],
            $outputPath,
            PageSize::A4,
            PageOrientation::AUTO,
            10.0,
            $tempDir
        );

        $this->assertFileExists($outputPath);
        $this->assertSame(1, $res['total_pages']);
        $this->assertGreaterThan(1000, $res['size_bytes']);

        $header = file_get_contents($outputPath, false, null, 0, 5);
        $this->assertSame('%PDF-', $header);
    }
}
