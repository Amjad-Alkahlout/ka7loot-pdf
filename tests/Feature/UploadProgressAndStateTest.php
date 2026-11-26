<?php

namespace Tests\Feature;

use App\Livewire\Tools\CompressImageComponent;
use App\Livewire\Tools\CompressPdfComponent;
use App\Livewire\Tools\HeicToPdfComponent;
use App\Livewire\Tools\MergePdfComponent;
use App\Livewire\Tools\SplitPdfComponent;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class UploadProgressAndStateTest extends TestCase
{
    public function test_compress_pdf_renders_the_shared_api_upload_workflow(): void
    {
        $component = Livewire::test(CompressPdfComponent::class)
            ->assertViewIs('livewire.tools.compress-pdf-api')
            ->assertSet('jobStatus', 'empty')
            ->assertSee('apiUploader', false)
            ->assertSee("tool: 'compress_pdf'", false)
            ->assertSee("previews: 'server'", false);

        $this->assertFalse(property_exists($component->instance(), 'upload'));
    }

    public function test_arabic_and_english_translations_for_upload_progress(): void
    {
        app()->setLocale('en');
        $this->assertEquals('Uploading...', __('ui.uploading'));
        $this->assertEquals('Speed', __('ui.upload_speed'));
        $this->assertEquals('Est. Remaining', __('ui.time_remaining'));
        $this->assertEquals('Cancel Upload', __('ui.cancel_upload'));
        $this->assertEquals('Uploaded', __('ui.state_uploaded'));
        $this->assertEquals('Uploading', __('ui.state_uploading'));

        app()->setLocale('ar');
        foreach (['ui.uploading', 'ui.upload_speed', 'ui.time_remaining', 'ui.cancel_upload', 'ui.state_uploaded', 'ui.state_uploading'] as $key) {
            $translation = (string) __($key);
            $this->assertNotSame('', $translation);
            $this->assertMatchesRegularExpression('/[\x{0600}-\x{06FF}]/u', $translation);
        }
    }

    public function test_compress_pdf_cancel_resets_api_queue_state(): void
    {
        Livewire::test(CompressPdfComponent::class)
            ->set('jobStatus', 'processing')
            ->call('cancelToolUpload')
            ->assertSet('jobStatus', 'empty')
            ->assertDispatched('api-uploader-reset');
    }

    public function test_merge_pdf_uses_shared_api_uploads_and_multi_file_profile(): void
    {
        $component = Livewire::test(MergePdfComponent::class)
            ->assertViewIs('livewire.tools.merge-pdf-api')
            ->assertSee('apiUploader', false)
            ->assertSee("tool: 'merge_pdf'", false)
            ->assertSee("previews: 'server'", false);

        $this->assertFalse(property_exists($component->instance(), 'uploads'));
        $this->assertSame((int) config('fileprocessor.limits.max_batch_files'), config('uploads.profiles.merge_pdf.max_files'));
    }

    public function test_heic_to_pdf_uses_shared_api_session_profile_and_server_previews(): void
    {
        $component = Livewire::test(HeicToPdfComponent::class)
            ->assertViewIs('livewire.tools.heic-to-pdf-api')
            ->assertSee('apiUploader', false)
            ->assertSee("tool: 'heic_to_pdf'", false)
            ->assertSee("previews: 'server'", false);

        $this->assertFalse(property_exists($component->instance(), 'uploads'));
        $this->assertFalse(property_exists($component->instance(), 'newFiles'));
        $this->assertContains('heic_to_pdf', config('uploads.previews.enabled_profiles'));
        $this->assertContains('heic_to_pdf', config('uploads.thumbnails.enabled_profiles'));
    }

    public function test_state_separation_and_stepper(): void
    {
        Livewire::test(CompressImageComponent::class)
            ->assertViewIs('livewire.tools.compress-image-api')
            ->assertSet('jobStatus', 'empty')
            ->assertSee(__('ui.state_uploading'))
            ->assertSee(__('ui.state_uploaded'))
            ->assertSee(__('ui.state_processing'))
            ->assertSee(__('ui.state_completed'));
    }

    public function test_indeterminate_processing_indicator_without_fake_percentage(): void
    {
        Livewire::test(CompressPdfComponent::class)
            ->set('jobStatus', 'processing')
            ->set('statusMessage', 'Processing document...')
            ->assertSee('Processing document...')
            ->assertSee('animate-pulse')
            ->assertDontSee('50%')
            ->assertDontSee('75%');
    }

    public function test_upload_limits_and_counts_match_each_api_profile(): void
    {
        $pdfBytes = (int) config('fileprocessor.limits.max_pdf_size_kb') * 1024;
        $imageBytes = (int) config('fileprocessor.limits.max_image_size_kb') * 1024;
        $batchFiles = (int) config('fileprocessor.limits.max_batch_files');

        foreach (['compress_pdf', 'split_pdf'] as $tool) {
            $this->assertSame(1, config("uploads.profiles.{$tool}.max_files"));
            $this->assertSame($pdfBytes, config("uploads.profiles.{$tool}.max_file_bytes"));
        }

        $this->assertSame($batchFiles, config('uploads.profiles.merge_pdf.max_files'));
        $this->assertSame(1, config('uploads.profiles.compress_image.max_files'));
        $this->assertSame($imageBytes, config('uploads.profiles.compress_image.max_file_bytes'));
        $this->assertSame(50, (new CompressPdfComponent())->getMaxPdfSizeMb());
        $this->assertSame(50, (new SplitPdfComponent())->getMaxPdfSizeMb());
        $this->assertSame(25, (new CompressImageComponent())->getMaxImageSizeMb());
    }

    public function test_api_upload_reset_keeps_active_job_source_files_intact(): void
    {
        $disk = config('fileprocessor.storage.disk', 'local');
        Storage::fake($disk);
        $tempPath = config('fileprocessor.storage.temp_path', 'secure_temp');
        $jobId = 'test-job-uuid-12345';
        $storedFilename = 'source_document.pdf';

        Storage::disk($disk)->put("{$tempPath}/{$jobId}/{$storedFilename}", 'mock-pdf-content');

        Livewire::test(CompressPdfComponent::class)
            ->set('jobStatus', 'processing')
            ->call('resetUpload')
            ->assertDispatched('api-uploader-reset');

        $this->assertTrue(Storage::disk($disk)->exists("{$tempPath}/{$jobId}/{$storedFilename}"));
    }
}
