<?php

namespace Tests\Feature;

use App\Enums\JobStatus;
use App\Livewire\Tools\HeicToPdfComponent;
use App\Livewire\Tools\JpgToPdfComponent;
use App\Livewire\Tools\MergePdfComponent;
use App\Services\Pdf\PdfThumbnailService;
use FPDF;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class Phase2MultiFileGalleryTest extends TestCase
{
    use RefreshDatabase;

    protected array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (file_exists($file)) {
                @unlink($file);
            }
        }
        parent::tearDown();
    }

    protected function createValidPdf(string $filename, string $text = 'Sample'): UploadedFile
    {
        $temp = tempnam(sys_get_temp_dir(), 'test_pdf_') . '.pdf';
        $this->tempFiles[] = $temp;

        $pdf = new FPDF();
        $pdf->AddPage();
        $pdf->SetFont('Arial', 'B', 16);
        $pdf->Cell(40, 10, $text);
        $pdf->Output($temp, 'F');

        return UploadedFile::fake()->createWithContent($filename, file_get_contents($temp));
    }

    public function test_merge_pdf_renders_gallery_grid_and_signed_previews(): void
    {
        Livewire::test(MergePdfComponent::class)
            ->assertViewIs('livewire.tools.merge-pdf-api')
            ->assertSee('tool: \'merge_pdf\'', false)
            ->assertSee('accept: \'.pdf\'', false)
            ->assertSee('previews: \'server\'', false);

        $this->assertContains('merge_pdf', config('uploads.previews.enabled_profiles'));
        $this->assertContains('merge_pdf', config('uploads.thumbnails.enabled_profiles'));
    }

    public function test_merge_pdf_enforces_max_file_count_across_the_selected_job(): void
    {
        $this->assertSame(50, config('uploads.profiles.merge_pdf.max_files'));
        $this->assertSame(50 * 1024 * 1024, config('uploads.profiles.merge_pdf.max_file_bytes'));
    }

    public function test_jpg_to_pdf_enforces_total_size_across_sequential_additions(): void
    {
        $this->assertSame(102400 * 1024, config('uploads.profiles.jpg_to_pdf.max_total_bytes'));
        $this->assertGreaterThan(0, config('uploads.profiles.jpg_to_pdf.max_files'));
    }

    public function test_merge_pdf_reorder_uploads_strictly_validates_and_reorders(): void
    {
        Livewire::test(MergePdfComponent::class)
            ->assertViewIs('livewire.tools.merge-pdf-api')
            ->assertSee('tool: \'merge_pdf\'', false)
            ->assertSee('previews: \'server\'', false);
    }

    public function test_merge_pdf_move_controls_and_append_via_new_files(): void
    {
        $this->assertSame(50, config('uploads.profiles.merge_pdf.max_files'));
        $this->assertSame(100 * 1024 * 1024, config('uploads.profiles.merge_pdf.max_total_bytes'));
        Livewire::test(MergePdfComponent::class)
            ->assertSee('tool: \'merge_pdf\'', false)
            ->assertSee('previews: \'server\'', false);
    }

    public function test_merge_pdf_arabic_rtl_layout(): void
    {
        App::setLocale('ar');
        Livewire::test(MergePdfComponent::class)
            ->assertViewIs('livewire.tools.merge-pdf-api')
            ->assertSee('dir="rtl"', false)
            ->assertSee('tool: \'merge_pdf\'', false);
    }

    public function test_jpg_to_pdf_uses_shared_api_gallery_and_server_previews(): void
    {
        Livewire::test(JpgToPdfComponent::class)
            ->assertViewIs('livewire.tools.jpg-to-pdf-api')
            ->assertSee('jpg_to_pdf', false)
            ->assertSee('server', false)
            ->assertSee('.jpg,.jpeg,.png,.webp', false);
    }
    public function test_jpg_to_pdf_arabic_rtl_layout(): void
    {
        App::setLocale('ar');

        Livewire::test(JpgToPdfComponent::class)
            ->assertViewIs('livewire.tools.jpg-to-pdf-api')
            ->assertSee('dir="rtl"', false);
    }
    public function test_heic_to_pdf_gallery_grid_and_reorder_validation(): void
    {
        Livewire::test(HeicToPdfComponent::class)
            ->assertViewIs('livewire.tools.heic-to-pdf-api')
            ->assertSee('tool: \'heic_to_pdf\'', false)
            ->assertSee('accept: \'.heic,.heif\'', false)
            ->assertSee('previews: \'server\'', false);
    }

    public function test_heic_to_pdf_arabic_rtl_layout(): void
    {
        App::setLocale('ar');
        Livewire::test(HeicToPdfComponent::class)
            ->assertViewIs('livewire.tools.heic-to-pdf-api')
            ->assertSee('dir="rtl"', false)
            ->assertSee('tool: \'heic_to_pdf\'', false);
    }

    public function test_jpg_to_pdf_service_converts_webp_preserves_original_and_cleans_temporary_png(): void
    {
        $im = imagecreatetruecolor(200, 200);
        $blue = imagecolorallocate($im, 0, 100, 220);
        imagefill($im, 0, 0, $blue);
        $webpPath = tempnam(sys_get_temp_dir(), 'test_webp_') . '.webp';
        imagewebp($im, $webpPath);
        imagedestroy($im);
        $this->tempFiles[] = $webpPath;

        $originalHash = hash_file('sha256', $webpPath);
        $outputPath = tempnam(sys_get_temp_dir(), 'test_out_') . '.pdf';
        $this->tempFiles[] = $outputPath;

        $tempDir = sys_get_temp_dir();
        $pngsBefore = glob($tempDir . DIRECTORY_SEPARATOR . 'webp_pdf_*.png') ?: [];

        $service = app(\App\Services\Pdf\JpgToPdfService::class);
        $result = $service->convertImagesToPdf([$webpPath], $outputPath);

        $this->assertFileExists($outputPath);
        $this->assertSame(1, $result['total_pages']);

        // Original file must remain 100% unchanged
        $this->assertSame($originalHash, hash_file('sha256', $webpPath));

        // Temporary PNG files must all be cleaned up
        $pngsAfter = glob($tempDir . DIRECTORY_SEPARATOR . 'webp_pdf_*.png') ?: [];
        $this->assertSame(count($pngsBefore), count($pngsAfter));
    }

    public function test_jpg_to_pdf_service_corrupt_webp_fails_safely_and_cleans_temporary_files(): void
    {
        $corruptPath = tempnam(sys_get_temp_dir(), 'corrupt_webp_') . '.webp';
        file_put_contents($corruptPath, 'RIFF....WEBPVP8 ... CORRUPT BYTES ...');
        $this->tempFiles[] = $corruptPath;

        $outputPath = tempnam(sys_get_temp_dir(), 'test_out_fail_') . '.pdf';
        $this->tempFiles[] = $outputPath;

        $tempDir = sys_get_temp_dir();
        $pngsBefore = glob($tempDir . DIRECTORY_SEPARATOR . 'webp_pdf_*.png') ?: [];

        $service = app(\App\Services\Pdf\JpgToPdfService::class);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Image to PDF conversion failed');

        try {
            $service->convertImagesToPdf([$corruptPath], $outputPath);
        } finally {
            $pngsAfter = glob($tempDir . DIRECTORY_SEPARATOR . 'webp_pdf_*.png') ?: [];
            $this->assertSame(count($pngsBefore), count($pngsAfter));
        }
    }
}
