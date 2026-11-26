<?php

namespace Tests\Feature;

use App\Enums\JobStatus;
use App\Enums\ToolType;
use App\Jobs\ProcessFileJob;
use App\Livewire\Tools\HeicToPdfComponent;
use App\Models\DailyFileQuota;
use App\Models\FileJob;
use App\Models\UploadFile;
use App\Models\UploadSession;
use App\Models\User;
use App\Services\File\DailyFileQuotaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class HeicToPdfApiComponentTest extends TestCase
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

    protected function buildSyntheticHeic(): string
    {
        $ftyp = pack('N', 24).'ftyp'.'heic'.pack('N', 0).'mif1heic';
        $ispePayload = pack('N', 20).'ispe'.pack('N', 0).pack('NN', 100, 100);
        $ipco = pack('N', 8 + strlen($ispePayload)).'ipco'.$ispePayload;
        $iprp = pack('N', 8 + strlen($ipco)).'iprp'.$ipco;
        $metaPayload = pack('N', 0).pack('N', 4).pack('N', 0).$iprp;
        $meta = pack('N', 8 + strlen($metaPayload)).'meta'.$metaPayload;
        $mdat = pack('N', 16).'mdat'.'testheic';

        return $ftyp.$meta.$mdat;
    }

    public function test_render_always_returns_api_view(): void
    {
        Livewire::test(HeicToPdfComponent::class)
            ->assertViewIs('livewire.tools.heic-to-pdf-api');
    }

    public function test_reset_upload_dispatches_event(): void
    {
        Livewire::test(HeicToPdfComponent::class)
            ->call('resetUpload')
            ->assertDispatched('api-uploader-reset');
    }

    public function test_commit_api_upload_requires_at_least_one_file(): void
    {
        if (! session()->isStarted()) {
            session()->start();
        }
        $guestKey = hash('sha256', (string) session()->getId());

        $session = UploadSession::create([
            'guest_key' => $guestKey,
            'tool' => 'heic_to_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 26214400,
            'expires_at' => now()->addMinutes(60),
        ]);

        Livewire::test(HeicToPdfComponent::class)
            ->call('commitApiUpload', $session->id, [])
            ->assertHasErrors(['files']);
    }

    public function test_commit_api_upload_happy_path_guest(): void
    {
        config(['uploads.drivers.heic_to_pdf' => 'api']);
        Queue::fake();

        // Ensure session has an ID so guest owner matches
        if (! session()->isStarted()) {
            session()->start();
        }
        $guestKey = hash('sha256', (string) session()->getId());

        $session = UploadSession::create([
            'guest_key' => $guestKey,
            'tool' => 'heic_to_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 26214400,
            'expires_at' => now()->addMinutes(60),
        ]);

        $heicContent = $this->buildSyntheticHeic();
        $disk = Storage::disk($this->disk);
        $directory = config('uploads.directory', 'uploads').'/'.$session->id;

        $file1 = UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'client-1',
            'original_name' => 'first.heic',
            'status' => UploadFile::STATUS_STORED,
            'stored_size' => strlen($heicContent),
            'detected_mime' => 'image/heic',
            'storage_path' => "{$directory}/f1.bin",
        ]);
        $disk->put("{$directory}/f1.bin", $heicContent);

        $file2 = UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'client-2',
            'original_name' => 'second.heic',
            'status' => UploadFile::STATUS_STORED,
            'stored_size' => strlen($heicContent),
            'detected_mime' => 'image/heic',
            'storage_path' => "{$directory}/f2.bin",
        ]);
        $disk->put("{$directory}/f2.bin", $heicContent);

        // Commit in reverse order: client-2 first, then client-1
        $component = Livewire::test(HeicToPdfComponent::class)
            ->set('pageSize', 'letter')
            ->set('orientation', 'landscape')
            ->set('margin', 20.0)
            ->call('commitApiUpload', $session->id, ['client-2', 'client-1']);

        $component->assertSet('jobStatus', 'processing');
        $jobId = $component->get('fileJobId');
        $this->assertNotNull($jobId);

        $job = FileJob::findOrFail($jobId);
        $this->assertSame(ToolType::HEIC_TO_PDF, $job->tool_type);
        $this->assertSame(JobStatus::PENDING, $job->status);

        $metadata = $job->input_metadata;
        $this->assertSame('letter', $metadata['page_size']);
        $this->assertSame('landscape', $metadata['orientation']);
        $this->assertEquals(20.0, $metadata['margin']);
        $this->assertSame('heic_images_document.pdf', $metadata['output_filename']);

        // Order-preserving names
        $expectedFiles = [
            "001_{$file2->id}.heic",
            "002_{$file1->id}.heic",
        ];
        $this->assertSame($expectedFiles, $metadata['files']);

        // Check job directory files exist
        $tempPath = config('fileprocessor.storage.temp_path', 'secure_temp');
        $targetDisk = Storage::disk(config('fileprocessor.storage.disk', 'local'));
        $targetDisk->assertExists("{$tempPath}/{$jobId}/001_{$file2->id}.heic");
        $targetDisk->assertExists("{$tempPath}/{$jobId}/002_{$file1->id}.heic");

        // Verify session and files marked consumed
        $this->assertSame(UploadSession::STATUS_CONSUMED, $session->fresh()->status);
        $this->assertSame(UploadFile::STATUS_CONSUMED, $file1->fresh()->status);
        $this->assertSame(UploadFile::STATUS_CONSUMED, $file2->fresh()->status);

        Queue::assertPushed(ProcessFileJob::class);
    }

    public function test_commit_api_upload_fails_on_foreign_session(): void
    {
        config(['uploads.drivers.heic_to_pdf' => 'api']);

        $session = UploadSession::create([
            'guest_key' => 'foreign-guest-key',
            'tool' => 'heic_to_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 26214400,
            'expires_at' => now()->addMinutes(60),
        ]);

        Livewire::test(HeicToPdfComponent::class)
            ->call('commitApiUpload', $session->id, ['client-1'])
            ->assertSet('jobStatus', 'failed')
            ->assertSet('errorMessage', __('ui.error_processing_generic'));

        $this->assertSame(UploadSession::STATUS_OPEN, $session->fresh()->status);
    }

    public function test_commit_api_upload_fails_on_not_open_session(): void
    {
        config(['uploads.drivers.heic_to_pdf' => 'api']);

        if (! session()->isStarted()) {
            session()->start();
        }
        $guestKey = hash('sha256', (string) session()->getId());

        $session = UploadSession::create([
            'guest_key' => $guestKey,
            'tool' => 'heic_to_pdf',
            'status' => UploadSession::STATUS_CONSUMED,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 26214400,
            'expires_at' => now()->addMinutes(60),
        ]);

        Livewire::test(HeicToPdfComponent::class)
            ->call('commitApiUpload', $session->id, ['client-1'])
            ->assertSet('jobStatus', 'failed');

        $this->assertSame(UploadSession::STATUS_CONSUMED, $session->fresh()->status);
    }

    public function test_commit_api_upload_fails_on_missing_or_non_stored_id(): void
    {
        config(['uploads.drivers.heic_to_pdf' => 'api']);

        if (! session()->isStarted()) {
            session()->start();
        }
        $guestKey = hash('sha256', (string) session()->getId());

        $session = UploadSession::create([
            'guest_key' => $guestKey,
            'tool' => 'heic_to_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 26214400,
            'expires_at' => now()->addMinutes(60),
        ]);

        UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'client-rejected',
            'original_name' => 'bad.heic',
            'status' => UploadFile::STATUS_REJECTED,
            'declared_size' => 100,
        ]);

        Livewire::test(HeicToPdfComponent::class)
            ->call('commitApiUpload', $session->id, ['client-rejected'])
            ->assertSet('jobStatus', 'failed');

        // Claim should have been released back to OPEN
        $this->assertSame(UploadSession::STATUS_OPEN, $session->fresh()->status);
    }

    public function test_commit_api_upload_quota_exceeded_releases_claim(): void
    {
        config(['uploads.drivers.heic_to_pdf' => 'api']);

        if (! session()->isStarted()) {
            session()->start();
        }
        $guestKey = hash('sha256', (string) session()->getId());

        // Pre-consume guest quota so only 1 remains
        $quotaService = app(DailyFileQuotaService::class);
        $subject = $quotaService->subject();
        DailyFileQuota::create([
            'usage_date' => $quotaService->usageDate(),
            'subject_type' => $subject['type'],
            'subject_key' => $subject['key'],
            'consumed_count' => 19, // Guest limit is 20, 1 remains
        ]);

        $session = UploadSession::create([
            'guest_key' => $guestKey,
            'tool' => 'heic_to_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 26214400,
            'expires_at' => now()->addMinutes(60),
        ]);

        $heicContent = $this->buildSyntheticHeic();
        $disk = Storage::disk($this->disk);
        $directory = config('uploads.directory', 'uploads').'/'.$session->id;

        UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'f1',
            'original_name' => '1.heic',
            'status' => UploadFile::STATUS_STORED,
            'stored_size' => strlen($heicContent),
            'detected_mime' => 'image/heic',
            'storage_path' => "{$directory}/f1.bin",
        ]);
        $disk->put("{$directory}/f1.bin", $heicContent);

        UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'f2',
            'original_name' => '2.heic',
            'status' => UploadFile::STATUS_STORED,
            'stored_size' => strlen($heicContent),
            'detected_mime' => 'image/heic',
            'storage_path' => "{$directory}/f2.bin",
        ]);
        $disk->put("{$directory}/f2.bin", $heicContent);

        // Attempting to commit 2 files when only 1 remaining in quota
        Livewire::test(HeicToPdfComponent::class)
            ->call('commitApiUpload', $session->id, ['f1', 'f2'])
            ->assertSet('jobStatus', 'failed');

        // Claim must be released back to open
        $this->assertSame(UploadSession::STATUS_OPEN, $session->fresh()->status);
    }

    public function test_commit_api_upload_file_deleted_between_upload_and_commit(): void
    {
        config(['uploads.drivers.heic_to_pdf' => 'api']);

        if (! session()->isStarted()) {
            session()->start();
        }
        $guestKey = hash('sha256', (string) session()->getId());

        $session = UploadSession::create([
            'guest_key' => $guestKey,
            'tool' => 'heic_to_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 26214400,
            'expires_at' => now()->addMinutes(60),
        ]);

        $directory = config('uploads.directory', 'uploads').'/'.$session->id;
        UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'f1',
            'original_name' => '1.heic',
            'status' => UploadFile::STATUS_STORED,
            'stored_size' => 100,
            'detected_mime' => 'image/heic',
            'storage_path' => "{$directory}/f1.bin",
        ]);
        // Do NOT put file on disk -> simulating missing physical file

        Livewire::test(HeicToPdfComponent::class)
            ->call('commitApiUpload', $session->id, ['f1'])
            ->assertSet('jobStatus', 'failed');

        $this->assertSame(UploadSession::STATUS_OPEN, $session->fresh()->status);
    }

    public function test_commit_api_upload_double_commit_second_fails_cleanly(): void
    {
        config(['uploads.drivers.heic_to_pdf' => 'api']);
        Queue::fake();

        if (! session()->isStarted()) {
            session()->start();
        }
        $guestKey = hash('sha256', (string) session()->getId());

        $session = UploadSession::create([
            'guest_key' => $guestKey,
            'tool' => 'heic_to_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 26214400,
            'expires_at' => now()->addMinutes(60),
        ]);

        $heicContent = $this->buildSyntheticHeic();
        $disk = Storage::disk($this->disk);
        $directory = config('uploads.directory', 'uploads').'/'.$session->id;

        UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'f1',
            'original_name' => '1.heic',
            'status' => UploadFile::STATUS_STORED,
            'stored_size' => strlen($heicContent),
            'detected_mime' => 'image/heic',
            'storage_path' => "{$directory}/f1.bin",
        ]);
        $disk->put("{$directory}/f1.bin", $heicContent);

        $component = Livewire::test(HeicToPdfComponent::class)
            ->call('commitApiUpload', $session->id, ['f1'])
            ->assertSet('jobStatus', 'processing');

        $this->assertSame(UploadSession::STATUS_CONSUMED, $session->fresh()->status);

        // Second commit on same session
        $component2 = Livewire::test(HeicToPdfComponent::class)
            ->call('commitApiUpload', $session->id, ['f1'])
            ->assertSet('jobStatus', 'failed');

        $this->assertSame(UploadSession::STATUS_CONSUMED, $session->fresh()->status);
    }

    public function test_commit_api_upload_authenticated_user_variant(): void
    {
        config(['uploads.drivers.heic_to_pdf' => 'api']);
        Queue::fake();

        $user = User::factory()->create();

        $session = UploadSession::create([
            'user_id' => $user->id,
            'tool' => 'heic_to_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 26214400,
            'expires_at' => now()->addMinutes(60),
        ]);

        $heicContent = $this->buildSyntheticHeic();
        $disk = Storage::disk($this->disk);
        $directory = config('uploads.directory', 'uploads').'/'.$session->id;

        $file = UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'auth-f1',
            'original_name' => 'auth.heic',
            'status' => UploadFile::STATUS_STORED,
            'stored_size' => strlen($heicContent),
            'detected_mime' => 'image/heic',
            'storage_path' => "{$directory}/auth.bin",
        ]);
        $disk->put("{$directory}/auth.bin", $heicContent);

        $component = $this->actingAs($user);
        Livewire::actingAs($user)
            ->test(HeicToPdfComponent::class)
            ->call('commitApiUpload', $session->id, ['auth-f1'])
            ->assertSet('jobStatus', 'processing');

        $jobId = Livewire::actingAs($user)->test(HeicToPdfComponent::class)->call('commitApiUpload', $session->id, ['auth-f1'])->get('fileJobId');
        // Check job has user_id
        $job = FileJob::where('user_id', $user->id)->first();
        $this->assertNotNull($job);
        $this->assertSame($user->id, $job->user_id);
    }

    public function test_heic_to_pdf_end_to_end_job_processing_creates_valid_pdf(): void
    {
        if (! session()->isStarted()) {
            session()->start();
        }
        $guestKey = hash('sha256', (string) session()->getId());

        $session = UploadSession::create([
            'guest_key' => $guestKey,
            'tool' => 'heic_to_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 26214400,
            'expires_at' => now()->addMinutes(60),
        ]);

        $heicContent = $this->buildSyntheticHeic();
        $disk = Storage::disk($this->disk);
        $directory = config('uploads.directory', 'uploads').'/'.$session->id;

        $file1 = UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'client-e2e-1',
            'original_name' => 'photo1.heic',
            'status' => UploadFile::STATUS_STORED,
            'stored_size' => strlen($heicContent),
            'detected_mime' => 'image/heic',
            'storage_path' => "{$directory}/f1.bin",
        ]);
        $disk->put("{$directory}/f1.bin", $heicContent);

        $mockConverter = $this->createMock(\App\Services\Image\HeicConverterService::class);
        $mockConverter->expects($this->once())
            ->method('convertToJpeg')
            ->willReturnCallback(function (string $input, string $output) {
                $img = imagecreatetruecolor(640, 480);
                imagejpeg($img, $output, 90);
                imagedestroy($img);

                return ['output_path' => $output, 'size_bytes' => (int) filesize($output)];
            });
        $this->app->instance(\App\Services\Image\HeicConverterService::class, $mockConverter);

        $component = Livewire::test(HeicToPdfComponent::class)
            ->set('pageSize', 'a4')
            ->set('orientation', 'auto')
            ->set('margin', 10.0)
            ->call('commitApiUpload', $session->id, ['client-e2e-1']);

        $jobId = $component->get('fileJobId');
        $this->assertNotNull($jobId);

        $fileJob = FileJob::findOrFail($jobId);
        $this->assertSame(JobStatus::COMPLETED, $fileJob->status);
        $component->assertSet('jobStatus', 'completed');

        $processed = $fileJob->processedFiles()->first();
        $this->assertNotNull($processed);
        $this->assertSame('heic_images_document.pdf', $processed->original_name);
        $this->assertSame('output_heic.pdf', $processed->stored_filename);
        $this->assertSame('application/pdf', $processed->mime_type);
        $this->assertGreaterThan(0, $processed->processed_size_bytes);

        // Verify download availability
        $storage = app(\App\Services\File\FileStorageManager::class);
        $jobDir = $storage->getJobDirectory($jobId);
        $outputFile = $jobDir . DIRECTORY_SEPARATOR . $processed->stored_filename;
        $this->assertFileExists($outputFile);
        $this->assertStringStartsWith('%PDF-', file_get_contents($outputFile, false, null, 0, 5));
    }

    public function test_heic_to_pdf_conversion_failure_leaves_system_in_recoverable_state(): void
    {
        if (! session()->isStarted()) {
            session()->start();
        }
        $guestKey = hash('sha256', (string) session()->getId());

        $session = UploadSession::create([
            'guest_key' => $guestKey,
            'tool' => 'heic_to_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 26214400,
            'expires_at' => now()->addMinutes(60),
        ]);

        $heicContent = $this->buildSyntheticHeic();
        $disk = Storage::disk($this->disk);
        $directory = config('uploads.directory', 'uploads').'/'.$session->id;

        UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'client-fail-1',
            'original_name' => 'photo1.heic',
            'status' => UploadFile::STATUS_STORED,
            'stored_size' => strlen($heicContent),
            'detected_mime' => 'image/heic',
            'storage_path' => "{$directory}/f1.bin",
        ]);
        $disk->put("{$directory}/f1.bin", $heicContent);

        $mockConverter = $this->createMock(\App\Services\Image\HeicConverterService::class);
        $mockConverter->expects($this->once())
            ->method('convertToJpeg')
            ->willThrowException(new \RuntimeException('Wasm memory heap limit reached'));
        $this->app->instance(\App\Services\Image\HeicConverterService::class, $mockConverter);

        $component = Livewire::test(HeicToPdfComponent::class)
            ->call('commitApiUpload', $session->id, ['client-fail-1']);

        $jobId = $component->get('fileJobId');
        $this->assertNotNull($jobId);

        $fileJob = FileJob::findOrFail($jobId);
        $this->assertSame(JobStatus::FAILED, $fileJob->status);
        $component->assertSet('jobStatus', 'failed');
        $this->assertNotEmpty($component->get('errorMessage'));

        // User can reset workflow cleanly after failure
        $component->call('resetWorkflow');
        $component->assertSet('jobStatus', 'empty');
        $this->assertNull(session()->get('active_file_job_heic_to_pdf'));
    }
}
