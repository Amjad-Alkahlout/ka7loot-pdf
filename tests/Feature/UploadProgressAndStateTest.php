<?php

namespace Tests\Feature;

use App\Enums\JobStatus;
use App\Livewire\Tools\CompressImageComponent;
use App\Livewire\Tools\CompressPdfComponent;
use App\Livewire\Tools\HeicToPdfComponent;
use App\Livewire\Tools\JpgToPdfComponent;
use App\Livewire\Tools\MergePdfComponent;
use App\Livewire\Tools\SplitPdfComponent;
use App\Models\FileJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class UploadProgressAndStateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['uploads.drivers.heic_to_pdf' => 'livewire']);
    }

    public function test_upload_progress_component_is_rendered_with_event_listeners(): void
    {
        Livewire::test(CompressPdfComponent::class)
            ->assertSee('x-data="fileUploadHandler', false)
            ->assertSee('livewire-upload-start', false)
            ->assertSee('livewire-upload-progress', false)
            ->assertSee('livewire-upload-finish', false)
            ->assertSee('livewire-upload-error', false)
            ->assertSee(__('ui.cancel_upload'))
            ->assertSee(__('ui.upload_speed'))
            ->assertSee(__('ui.time_remaining'));
    }

    public function test_arabic_and_english_translations_for_upload_progress(): void
    {
        // English
        app()->setLocale('en');
        $this->assertEquals('Uploading...', __('ui.uploading'));
        $this->assertEquals('Speed', __('ui.upload_speed'));
        $this->assertEquals('Est. Remaining', __('ui.time_remaining'));
        $this->assertEquals('Cancel Upload', __('ui.cancel_upload'));
        $this->assertEquals('Uploaded', __('ui.state_uploaded'));
        $this->assertEquals('Uploading', __('ui.state_uploading'));

        // Arabic
        app()->setLocale('ar');
        $this->assertEquals('جارٍ الرفع...', __('ui.uploading'));
        $this->assertEquals('السرعة', __('ui.upload_speed'));
        $this->assertEquals('الوقت المتبقي التقريبي', __('ui.time_remaining'));
        $this->assertEquals('إلغاء الرفع', __('ui.cancel_upload'));
        $this->assertEquals('تم الرفع', __('ui.state_uploaded'));
        $this->assertEquals('جارٍ الرفع', __('ui.state_uploading'));
    }

    public function test_single_file_upload_transitions_to_uploaded_state(): void
    {
        app()->setLocale('en');
        $file = UploadedFile::fake()->create('document.pdf', 1024, 'application/pdf');

        Livewire::test(CompressPdfComponent::class)
            ->assertSet('jobStatus', 'empty')
            ->set('upload', $file)
            ->assertSet('jobStatus', 'uploaded')
            ->assertSee('document.pdf')
            ->assertSee(__('tools.compress_pdf.action'));
    }

    public function test_cancel_tool_upload_resets_state_and_upload(): void
    {
        $file = UploadedFile::fake()->create('document.pdf', 1024, 'application/pdf');

        Livewire::test(CompressPdfComponent::class)
            ->set('upload', $file)
            ->assertSet('jobStatus', 'uploaded')
            ->call('cancelToolUpload')
            ->assertSet('jobStatus', 'empty')
            ->assertSet('upload', null)
            ->assertSee(__('ui.select_files'));
    }

    public function test_multi_file_upload_transitions_to_uploaded_state_and_cancel(): void
    {
        $file1 = UploadedFile::fake()->create('doc1.pdf', 500, 'application/pdf');
        $file2 = UploadedFile::fake()->create('doc2.pdf', 600, 'application/pdf');

        Livewire::test(MergePdfComponent::class)
            ->assertSet('jobStatus', 'empty')
            ->set('uploads', [$file1, $file2])
            ->assertSet('jobStatus', 'uploaded')
            ->assertSee('doc1.pdf')
            ->assertSee('doc2.pdf')
            ->call('cancelToolUpload')
            ->assertSet('jobStatus', 'empty')
            ->assertSet('uploads', [])
            ->assertSee(__('ui.select_files'));
    }

    public function test_heic_batches_append_to_accepted_files_and_remove_individual_file(): void
    {
        $firstBatch = collect(range(1, 5))->map(
            fn (int $index) => UploadedFile::fake()->create("first-{$index}.heic", 100, 'image/heic')
        )->all();
        $secondBatch = collect(range(1, 3))->map(
            fn (int $index) => UploadedFile::fake()->create("second-{$index}.heic", 100, 'image/heic')
        )->all();

        $component = Livewire::test(HeicToPdfComponent::class)
            ->set('newFiles', $firstBatch)
            ->assertSet('newFiles', [])
            ->assertCount('uploads', 5)
            ->set('newFiles', $secondBatch)
            ->assertSet('newFiles', [])
            ->assertCount('uploads', 8)
            ->call('removeFile', 2)
            ->assertCount('uploads', 7);

        $component->assertSee(__('ui.files_selected', ['count' => 7]));
    }

    public function test_state_separation_and_stepper(): void
    {
        $file = UploadedFile::fake()->create('sample.png', 500, 'image/png');

        Livewire::test(CompressImageComponent::class)
            ->assertSet('jobStatus', 'empty')
            ->assertSee(__('ui.state_uploading'))
            ->assertSee(__('ui.state_uploaded'))
            ->assertSee(__('ui.state_processing'))
            ->assertSee(__('ui.state_completed'))
            ->set('upload', $file)
            ->assertSet('jobStatus', 'uploaded');
    }

    public function test_indeterminate_processing_indicator_without_fake_percentage(): void
    {
        $component = Livewire::test(CompressPdfComponent::class)
            ->set('jobStatus', 'processing')
            ->set('statusMessage', 'Processing document...');

        $component->assertSee('Processing document...')
            ->assertSee('animate-pulse')
            ->assertDontSee('50%')
            ->assertDontSee('75%');
    }

    public function test_upload_limits_displayed_dynamically_from_shared_config(): void
    {
        // PDF tools show 50 MB
        Livewire::test(CompressPdfComponent::class)
            ->assertSee('50 MB');

        Livewire::test(SplitPdfComponent::class)
            ->assertSee('50 MB');

        // Image tools show 25 MB
        Livewire::test(CompressImageComponent::class)
            ->assertSee('25 MB');
    }


    public function test_cancel_tool_upload_deletes_temporary_uploaded_files(): void
    {
        $deleted = false;
        $mockFile = new class($deleted) {
            public function __construct(public bool &$deletedRef) {}
            public function delete(): void { $this->deletedRef = true; }
            public function getRealPath(): ?string { return null; }
            public function getSize(): int { return 1024; }
        };

        $component = new CompressPdfComponent();
        $component->upload = $mockFile;

        $component->cancelToolUpload();

        $this->assertTrue($deleted, 'Temporary file delete() method must be called during cancelToolUpload');
        $this->assertNull($component->upload);
        $this->assertEquals('empty', $component->jobStatus);
    }

    public function test_heic_cancel_tool_upload_cleans_up_new_files_and_thumbnails(): void
    {
        $deletedUpload = false;
        $deletedNewFile = false;

        $mockUpload = new class($deletedUpload) {
            public function __construct(public bool &$ref) {}
            public function delete(): void { $this->ref = true; }
            public function getFilename(): string { return 'sample.heic'; }
            public function getRealPath(): ?string { return null; }
            public function getSize(): int { return 1024; }
        };

        $mockNewFile = new class($deletedNewFile) {
            public function __construct(public bool &$ref) {}
            public function delete(): void { $this->ref = true; }
            public function getFilename(): string { return 'sample2.heic'; }
            public function getRealPath(): ?string { return null; }
            public function getSize(): int { return 1024; }
        };

        $component = new HeicToPdfComponent();
        $component->uploads = [$mockUpload];
        $component->newFiles = [$mockNewFile];
        $component->jobStatus = 'uploaded';

        $component->cancelToolUpload();

        $this->assertTrue($deletedUpload, 'uploads must have delete() invoked');
        $this->assertTrue($deletedNewFile, 'newFiles must have delete() invoked');
        $this->assertEmpty($component->uploads);
        $this->assertEmpty($component->newFiles);
        $this->assertEquals('empty', $component->jobStatus);
    }

    public function test_removal_during_processing_is_ignored_for_heic(): void
    {
        $f1 = UploadedFile::fake()->create('first.heic', 100, 'image/heic');
        $f2 = UploadedFile::fake()->create('second.heic', 100, 'image/heic');

        $component = new HeicToPdfComponent();
        $component->uploads = [$f1, $f2];
        $component->jobStatus = 'processing';

        $component->removeUpload(0);

        $this->assertCount(2, $component->uploads, 'File list must remain unchanged when processing is active');
        $this->assertEquals('processing', $component->jobStatus, 'Job status must remain processing');
    }

    public function test_removal_during_processing_is_ignored_for_merge_pdf(): void
    {
        $f1 = UploadedFile::fake()->create('first.pdf', 100, 'application/pdf');
        $f2 = UploadedFile::fake()->create('second.pdf', 100, 'application/pdf');

        $component = new MergePdfComponent();
        $component->uploads = [$f1, $f2];
        $component->jobStatus = 'processing';

        $component->removeFile(0);

        $this->assertCount(2, $component->uploads, 'Merge PDF file list must remain unchanged when processing');
        $this->assertEquals('processing', $component->jobStatus, 'Merge PDF job status must remain processing');
    }

    public function test_removal_during_processing_is_ignored_for_jpg_to_pdf(): void
    {
        $f1 = UploadedFile::fake()->create('first.jpg', 100, 'image/jpeg');
        $f2 = UploadedFile::fake()->create('second.jpg', 100, 'image/jpeg');

        $component = new JpgToPdfComponent();
        $component->uploads = [$f1, $f2];
        $component->jobStatus = 'processing';

        $component->removeFile(0);

        $this->assertCount(2, $component->uploads, 'JPG to PDF file list must remain unchanged when processing');
        $this->assertEquals('processing', $component->jobStatus, 'JPG to PDF job status must remain processing');
    }

    public function test_resetting_heic_workflow_removes_thumbnails_and_is_idempotent(): void
    {
        $disk = Storage::disk(config('livewire.temporary_file_upload.disk', 'local'));
        $livewireDir = config('livewire.temporary_file_upload.directory') ?: 'livewire-tmp';

        $filename = 'heic-test-reset.heic';
        $thumbName = 'thumb_' . md5($filename) . '.jpg';
        $disk->put($livewireDir . '/' . $thumbName, 'fake-thumb-data');
        $this->assertTrue($disk->exists($livewireDir . '/' . $thumbName));

        $mockUpload = new class($filename) {
            public function __construct(private string $fn) {}
            public function getFilename(): string { return $this->fn; }
            public function getRealPath(): ?string { return null; }
            public function getSize(): int { return 1024; }
            public function delete(): void {}
        };

        $component = new HeicToPdfComponent();
        $component->uploads = [$mockUpload];
        $component->jobStatus = 'uploaded';

        // 1. Reset workflow removes thumbnail
        $component->resetWorkflow();

        $this->assertFalse($disk->exists($livewireDir . '/' . $thumbName), 'Thumbnail must be deleted after resetWorkflow');
        $this->assertEmpty($component->uploads);
        $this->assertEquals('empty', $component->jobStatus);

        // 2. Cleanup remains idempotent on repeat calls
        $component->resetWorkflow();
        $this->assertFalse($disk->exists($livewireDir . '/' . $thumbName));
        $this->assertEquals('empty', $component->jobStatus);
    }

    public function test_active_job_source_files_remain_available_after_temporary_cleanup(): void
    {
        $disk = Storage::disk(config('fileprocessor.storage.disk', 'local'));
        $tempPath = config('fileprocessor.storage.temp_path', 'secure_temp');
        $jobId = 'test-job-uuid-12345';
        $storedFilename = 'source_document.pdf';

        // Create job file in secure_temp
        $disk->put("{$tempPath}/{$jobId}/{$storedFilename}", 'mock-pdf-content');
        $this->assertTrue($disk->exists("{$tempPath}/{$jobId}/{$storedFilename}"));

        // Temporary file in livewire-tmp
        $tempUploadDeleted = false;
        $mockTempUpload = new class($tempUploadDeleted) {
            public function __construct(public bool &$ref) {}
            public function delete(): void { $this->ref = true; }
            public function getRealPath(): ?string { return null; }
            public function getSize(): int { return 100; }
        };

        $component = new CompressPdfComponent();
        $component->upload = $mockTempUpload;
        $component->fileJobId = $jobId;
        $component->jobStatus = 'processing';

        // Reset temporary upload
        $component->resetUpload();

        // The temporary uploaded file was deleted
        $this->assertTrue($tempUploadDeleted, 'Temporary livewire file must be deleted on resetUpload');

        // But the job's isolated storage directory must remain completely intact
        $this->assertTrue(
            $disk->exists("{$tempPath}/{$jobId}/{$storedFilename}"),
            'Job storage directory and source files must remain intact for active processing'
        );

        // Cleanup test file
        $disk->deleteDirectory("{$tempPath}/{$jobId}");
    }
}
