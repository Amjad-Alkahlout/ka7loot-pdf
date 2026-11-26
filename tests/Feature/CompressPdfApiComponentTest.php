<?php

namespace Tests\Feature;

use App\Enums\JobStatus;
use App\Enums\ToolType;
use App\Jobs\ProcessFileJob;
use App\Livewire\Tools\CompressPdfComponent;
use App\Models\FileJob;
use App\Models\UploadFile;
use App\Models\UploadSession;
use App\Models\User;
use App\Services\System\SystemBinaryDetector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class CompressPdfApiComponentTest extends TestCase
{
    use RefreshDatabase;

    protected string $disk = 'local';

    protected function setUp(): void
    {
        parent::setUp();
        $this->disk = config('uploads.disk', 'local');
        Storage::fake($this->disk);
        Storage::fake(config('fileprocessor.storage.disk', 'local'));
    }

    public function test_render_always_returns_api_view(): void
    {
        Livewire::test(CompressPdfComponent::class)
            ->assertViewIs('livewire.tools.compress-pdf-api');
    }

    protected function buildSyntheticPdf(string $title = 'Doc'): string
    {
        $body = "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n3 0 obj<</Type/Page/MediaBox[0 0 300 144]/Parent 2 0 R/Resources<<>>>>endobj\nxref\n0 4\n0000000000 65535 f \n0000000009 00000 n \n0000000052 00000 n \n0000000101 00000 n \ntrailer<</Size 4/Root 1 0 R>>\nstartxref\n178\n%%EOF\n";
        // Pad to ensure predictable size for target size testing (e.g. 500 KB)
        return $body . str_repeat("% padding data\n", 30000);
    }

    protected function createUploadSession(int $fileSize = 0, ?string $content = null): array
    {
        if (! session()->isStarted()) {
            session()->start();
        }
        $guestKey = hash('sha256', (string) session()->getId());

        $session = UploadSession::create([
            'guest_key' => $guestKey,
            'tool' => 'compress_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 1,
            'max_total_bytes' => 52428800,
            'max_file_bytes' => 52428800,
            'expires_at' => now()->addMinutes(60),
        ]);

        $pdfContent = $content ?? $this->buildSyntheticPdf();
        $storedSize = $fileSize > 0 ? $fileSize : strlen($pdfContent);
        $disk = Storage::disk($this->disk);
        $directory = config('uploads.directory', 'uploads').'/'.$session->id;

        $file = UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'client-comp-01',
            'original_name' => 'sample_large.pdf',
            'status' => UploadFile::STATUS_STORED,
            'stored_size' => $storedSize,
            'detected_mime' => 'application/pdf',
            'storage_path' => "{$directory}/comp1.bin",
        ]);
        $disk->put("{$directory}/comp1.bin", $pdfContent);

        return [$session, $file, $storedSize];
    }

    public function test_reset_upload_dispatches_event(): void
    {
        Livewire::test(CompressPdfComponent::class)
            ->call('resetUpload')
            ->assertDispatched('api-uploader-reset');
    }

    public function test_commit_api_upload_happy_path_preset(): void
    {
        Queue::fake();

        [$session, $file, $size] = $this->createUploadSession();

        $testable = Livewire::test(CompressPdfComponent::class)
            ->set('compressionMethod', 'preset')
            ->set('level', 'extreme')
            ->call('commitApiUpload', $session->id, ['client-comp-01']);

        $testable->assertSet('jobStatus', 'processing');
        $jobId = $testable->get('fileJobId');
        $this->assertNotNull($jobId);

        $job = FileJob::find($jobId);
        $this->assertNotNull($job);
        $this->assertSame(ToolType::COMPRESS_PDF, $job->tool_type);
        $this->assertSame(JobStatus::PENDING, $job->status);
        $this->assertSame('preset', $job->input_metadata['compression_method']);
        $this->assertSame('extreme', $job->input_metadata['compression_level']);

        Queue::assertPushed(ProcessFileJob::class, function ($job) use ($jobId) {
            return $job->fileJobId === $jobId;
        });
    }

    public function test_commit_api_upload_happy_path_target_size(): void
    {
        Queue::fake();

        $detector = $this->createMock(SystemBinaryDetector::class);
        $detector->method('hasGhostscript')->willReturn(true);
        $this->app->instance(SystemBinaryDetector::class, $detector);

        [$session, $file, $size] = $this->createUploadSession();

        // Original size is ~460KB, target size 200KB (< original)
        $testable = Livewire::test(CompressPdfComponent::class)
            ->set('compressionMethod', 'target')
            ->set('targetValue', '200')
            ->set('targetUnit', 'kb')
            ->set('targetPriority', 'smallest')
            ->call('commitApiUpload', $session->id, ['client-comp-01']);

        $testable->assertSet('jobStatus', 'processing');
        $jobId = $testable->get('fileJobId');
        $this->assertNotNull($jobId);

        $job = FileJob::find($jobId);
        $this->assertSame('target', $job->input_metadata['compression_method']);
        $this->assertSame(200 * 1024, $job->input_metadata['target_size_bytes']);
        $this->assertSame('smallest', $job->input_metadata['target_priority']);
        $this->assertSame('smallest', $job->input_metadata['priority']);

        Queue::assertPushed(ProcessFileJob::class);
    }

    public function test_target_size_validation_rejects_size_greater_than_or_equal_to_original(): void
    {
        Queue::fake();

        $detector = $this->createMock(SystemBinaryDetector::class);
        $detector->method('hasGhostscript')->willReturn(true);
        $this->app->instance(SystemBinaryDetector::class, $detector);

        [$session, $file, $size] = $this->createUploadSession();

        // Original size is ~460KB; request target size 5 MB which is larger than original
        Livewire::test(CompressPdfComponent::class)
            ->set('compressionMethod', 'target')
            ->set('targetValue', '5')
            ->set('targetUnit', 'mb')
            ->set('targetPriority', 'balanced')
            ->call('commitApiUpload', $session->id, ['client-comp-01'])
            ->assertHasErrors(['targetValue']);

        Queue::assertNothingPushed();
    }

    public function test_target_size_validation_rejects_below_minimum(): void
    {
        $detector = $this->createMock(SystemBinaryDetector::class);
        $detector->method('hasGhostscript')->willReturn(true);
        $this->app->instance(SystemBinaryDetector::class, $detector);

        [$session, $file, $size] = $this->createUploadSession();

        Livewire::test(CompressPdfComponent::class)
            ->set('compressionMethod', 'target')
            ->set('targetValue', '5') // 5 KB is < 10 KB minimum
            ->set('targetUnit', 'kb')
            ->call('commitApiUpload', $session->id, ['client-comp-01'])
            ->assertHasErrors(['targetValue']);
    }

    public function test_validation_requires_exactly_one_file(): void
    {
        [$session, $file, $size] = $this->createUploadSession();

        Livewire::test(CompressPdfComponent::class)
            ->set('compressionMethod', 'preset')
            ->call('commitApiUpload', $session->id, ['client-comp-01', 'client-comp-02'])
            ->assertHasErrors(['files']);
    }

    public function test_unauthorized_user_cannot_commit_foreign_session(): void
    {
        Queue::fake();

        $session = UploadSession::create([
            'guest_key' => 'foreign-key-123',
            'tool' => 'compress_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 1,
            'max_total_bytes' => 52428800,
            'max_file_bytes' => 52428800,
            'expires_at' => now()->addMinutes(60),
        ]);

        $testable = Livewire::test(CompressPdfComponent::class)
            ->set('compressionMethod', 'preset')
            ->call('commitApiUpload', $session->id, ['client-comp-01']);

        $testable->assertSet('jobStatus', 'failed');
        Queue::assertNothingPushed();
    }

    public function test_restore_active_job_on_mount(): void
    {
        $job = FileJob::create([
            'id' => 'comp-job-123',
            'tool_type' => ToolType::COMPRESS_PDF,
            'status' => JobStatus::COMPLETED,
            'download_token' => 'token-123',
            'input_metadata' => ['files' => ['doc.pdf']],
            'expires_at' => now()->addHour(),
        ]);

        session()->put('active_file_job_compress_pdf', $job->id);

        Livewire::test(CompressPdfComponent::class)
            ->assertSet('fileJobId', 'comp-job-123')
            ->assertSet('jobStatus', 'completed');
    }

    public function test_compress_pdf_end_to_end_job_processing_preset(): void
    {
        [$session, $file, $size] = $this->createUploadSession();

        $component = Livewire::test(CompressPdfComponent::class)
            ->set('compressionMethod', 'preset')
            ->set('level', 'recommended')
            ->call('commitApiUpload', $session->id, ['client-comp-01']);

        $jobId = $component->get('fileJobId');
        $this->assertNotNull($jobId);

        $job = FileJob::findOrFail($jobId);
        // The fixture is below the synchronous dispatch threshold, so the
        // shared dispatcher executes it before commitApiUpload returns.
        $this->assertSame(JobStatus::COMPLETED, $job->status);
        $component->call('pollJobStatus')->assertSet('jobStatus', 'completed');

        $processed = \App\Models\ProcessedFile::where('file_job_id', $job->id)->first();
        $this->assertNotNull($processed);
        $this->assertSame('application/pdf', $processed->mime_type);
        $this->assertStringContainsString('_compressed.pdf', $processed->original_name);

        $storage = app(\App\Services\File\FileStorageManager::class);
        $jobDir = $storage->getJobDirectory($jobId);
        $outputFile = $jobDir . DIRECTORY_SEPARATOR . $processed->stored_filename;

        $this->assertFileExists($outputFile);
        $this->assertGreaterThan(0, filesize($outputFile));
        $this->assertNotNull($job->input_metadata['engine'] ?? null);
    }

    public function test_compress_pdf_end_to_end_job_processing_target_size(): void
    {
        $detector = $this->createMock(SystemBinaryDetector::class);
        $detector->method('hasGhostscript')->willReturn(true);
        $this->app->instance(SystemBinaryDetector::class, $detector);

        [$session, $file, $size] = $this->createUploadSession();

        $targetService = $this->createMock(\App\Services\Pdf\PdfTargetSizeCompressionService::class);
        $targetService->expects($this->once())
            ->method('compressToTarget')
            ->willReturnCallback(function (string $source, string $outPath, int $targetBytes, string $priority) {
                file_put_contents($outPath, "%PDF-1.4\n% compressed target pdf");

                return [
                    'success' => true,
                    'processed_size' => filesize($outPath),
                    'savings_percent' => 50.0,
                    'target_status' => 'achieved',
                    'target_achieved' => true,
                    'target_size' => $targetBytes,
                    'iterations' => 2,
                    'explanation' => 'Target reached.',
                    'diagnostics' => [],
                ];
            });
        $this->app->instance(\App\Services\Pdf\PdfTargetSizeCompressionService::class, $targetService);

        $component = Livewire::test(CompressPdfComponent::class)
            ->set('compressionMethod', 'target')
            ->set('targetValue', '150')
            ->set('targetUnit', 'kb')
            ->set('targetPriority', 'balanced')
            ->call('commitApiUpload', $session->id, ['client-comp-01']);

        $jobId = $component->get('fileJobId');
        $this->assertNotNull($jobId);

        $job = FileJob::findOrFail($jobId);
        $this->assertSame(JobStatus::COMPLETED, $job->status);
        $component->call('pollJobStatus')->assertSet('jobStatus', 'completed');

        $processed = \App\Models\ProcessedFile::where('file_job_id', $job->id)->first();
        $this->assertNotNull($processed);
        $this->assertSame('achieved', $job->input_metadata['target_status']);
    }

    public function test_compress_pdf_source_file_remains_unchanged(): void
    {
        [$session, $file, $size] = $this->createUploadSession();
        $disk = Storage::disk($this->disk);
        $originalHash = hash('sha256', $disk->get($file->storage_path));

        Livewire::test(CompressPdfComponent::class)
            ->set('compressionMethod', 'preset')
            ->set('level', 'recommended')
            ->call('commitApiUpload', $session->id, ['client-comp-01']);

        $disk->assertExists($file->storage_path);
        $afterHash = hash('sha256', $disk->get($file->storage_path));
        $this->assertSame($originalHash, $afterHash, 'Source file must remain unaltered after compression.');
    }

    public function test_compress_pdf_consecutive_processing_larger_then_smaller_document(): void
    {
        Queue::fake();

        $detector = $this->createMock(SystemBinaryDetector::class);
        $detector->method('hasGhostscript')->willReturn(true);
        $this->app->instance(SystemBinaryDetector::class, $detector);

        // Step 1: Upload a 500KB document with 250KB target
        [$session1, $file1, $size1] = $this->createUploadSession(500 * 1024);

        $testable = Livewire::test(CompressPdfComponent::class)
            ->set('compressionMethod', 'target')
            ->set('targetValue', '250')
            ->set('targetUnit', 'kb')
            ->set('targetPriority', 'balanced')
            ->call('commitApiUpload', $session1->id, ['client-comp-01']);

        $testable->assertSet('jobStatus', 'processing');

        // Step 2: Reset workflow (user clicks "Process another file")
        $testable->call('resetWorkflow');
        $testable->assertSet('jobStatus', 'empty');
        $this->assertSame(0, $testable->get('fileSizeBytes'));
        $this->assertSame('preset', $testable->get('compressionMethod'));
        $this->assertNull($testable->get('targetValue'));

        // Step 3: Upload a 100KB document
        [$session2, $file2, $size2] = $this->createUploadSession(100 * 1024);

        // Step 4: Commit with 50KB target (smaller than 100KB, should succeed without stale 500KB state)
        $testable->set('compressionMethod', 'target')
            ->set('targetValue', '50')
            ->set('targetUnit', 'kb')
            ->set('targetPriority', 'balanced')
            ->call('commitApiUpload', $session2->id, ['client-comp-01']);

        $testable->assertSet('jobStatus', 'processing');
        $jobId2 = $testable->get('fileJobId');
        $this->assertNotNull($jobId2);

        $job2 = FileJob::find($jobId2);
        $this->assertNotNull($job2);
        $this->assertSame(50 * 1024, $job2->input_metadata['target_size_bytes']);
    }
}
