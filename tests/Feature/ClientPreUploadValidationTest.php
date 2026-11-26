<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\App;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ClientPreUploadValidationTest extends TestCase
{
    /**
     * Test that limits in config match the required application defaults.
     */
    public function test_centralized_limits_configuration(): void
    {
        $this->assertSame(51200, config('fileprocessor.limits.max_pdf_size_kb'));
        $this->assertSame(25600, config('fileprocessor.limits.max_image_size_kb'));
        $this->assertSame(50, config('fileprocessor.limits.max_batch_files'));
        $this->assertSame(102400, config('fileprocessor.limits.max_total_batch_kb'));

        $pdfMb = (int) round(config('fileprocessor.limits.max_pdf_size_kb') / 1024);
        $imgMb = (int) round(config('fileprocessor.limits.max_image_size_kb') / 1024);
        $totalMb = (int) round(config('fileprocessor.limits.max_total_batch_kb') / 1024);

        $this->assertSame(50, $pdfMb);
        $this->assertSame(25, $imgMb);
        $this->assertSame(100, $totalMb);
    }

    /**
     * Test exact bilingual error messages for oversized PDF.
     */
    public function test_exact_bilingual_error_messages_for_pdf(): void
    {
        $pdfMb = (int) round(config('fileprocessor.limits.max_pdf_size_kb') / 1024);

        App::setLocale('ar');
        $arMessage = __('ui.error_file_too_large', ['size' => $pdfMb]);
        $this->assertSame('حجم الملف يتجاوز الحد المسموح وهو 50 ميجابايت.', $arMessage);

        App::setLocale('en');
        $enMessage = __('ui.error_file_too_large', ['size' => $pdfMb]);
        $this->assertSame('The file exceeds the maximum allowed size of 50 MB.', $enMessage);
    }

    /**
     * Test exact bilingual error messages for oversized image.
     */
    public function test_exact_bilingual_error_messages_for_image(): void
    {
        $imgMb = (int) round(config('fileprocessor.limits.max_image_size_kb') / 1024);

        App::setLocale('ar');
        $arMessage = __('ui.error_image_preupload_too_large', ['size' => $imgMb]);
        $this->assertSame('حجم الصورة يتجاوز الحد المسموح وهو 25 ميجابايت.', $arMessage);

        App::setLocale('en');
        $enMessage = __('ui.error_image_preupload_too_large', ['size' => $imgMb]);
        $this->assertSame('The image exceeds the maximum allowed size of 25 MB.', $enMessage);
    }

    /**
     * Test that migrated tool pages render the shared API uploader configuration.
     */
    public function test_tool_views_render_client_validation_directives(): void
    {
        $tools = [
            '/compress-pdf' => 'compress_pdf',
            '/compress-image' => 'compress_image',
            '/merge-pdf' => 'merge_pdf',
            '/split-pdf' => 'split_pdf',
            '/jpg-to-pdf' => 'jpg_to_pdf',
            '/heic-to-pdf' => 'heic_to_pdf',
        ];

        foreach ($tools as $uri => $tool) {
            $response = $this->get($uri);
            $response->assertStatus(200);

            $response->assertSee('apiUploader(', false);
            $response->assertSee("tool: '{$tool}'", false);
            $response->assertSee("previews: 'server'", false);
            $response->assertDontSee('fileUploadHandler', false);
            $response->assertDontSee('handleFileSelect', false);
            $response->assertSee('window.fileProcessorConfig', false);
        }
    }

    /**
     * Test Arabic API views render localized UI text and tool configuration.
     */
    public function test_arabic_tool_views_render_localized_error_payload(): void
    {
        $this->withSession(['locale' => 'ar']);
        App::setLocale('ar');

        $response = $this->get('/compress-pdf');
        $response->assertStatus(200);
        $response->assertSee(__('tools.compress_pdf.title'));
        $response->assertSee("tool: 'compress_pdf'", false);

        $imgResponse = $this->get('/compress-image');
        $imgResponse->assertStatus(200);
        $imgResponse->assertSee(__('ui.max_size_hint', ['size' => 25]));
        $imgResponse->assertSee("tool: 'compress_image'", false);
    }

    /**
     * Run Node.js client-side unit test suite for upload-progress validation.
     */
    public function test_client_side_javascript_validation_suite(): void
    {
        $process = new Process(['node', '--test', 'tests/Javascript/upload-progress-validation.test.js'], base_path());
        $process->run();

        $this->assertTrue(
            $process->isSuccessful(),
            "Node.js client validation tests failed:\n" . $process->getOutput() . "\n" . $process->getErrorOutput()
        );
    }
}
