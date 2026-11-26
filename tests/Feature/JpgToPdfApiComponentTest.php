<?php

namespace Tests\Feature;

use App\Enums\JobStatus;
use App\Enums\ToolType;
use App\Jobs\ProcessFileJob;
use App\Livewire\Tools\JpgToPdfComponent;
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

class JpgToPdfApiComponentTest extends TestCase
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

    protected function buildSyntheticJpeg(): string
    {
        return "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x01\x00\x60\x00\x60\x00\x00\xFF\xDB\x00C\x00\x08\x06\x06\x07\x06\x05\x08\x07\x07\x07\x09\x09\x08\x0A\x0C\x14\x0D\x0C\x0B\x0B\x0C\x19\x12\x13\x0F\x14\x1D\x1A\x1F\x1E\x1D\x1A\x1C\x1C $.' \",#\x1C\x1C(7),01444\x1F'9=82<.342\xFF\xC0\x00\x0B\x08\x00\x0A\x00\x0A\x01\x01\x11\x00\xFF\xDA\x00\x08\x01\x01\x00\x00?\x00\xBF\x00\xFF\xD9";
    }

    protected function buildSyntheticPng(): string
    {
        return "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15c4\x00\x00\x00\nIDATx\x9cc\x00\x01\x00\x00\x05\x00\x01\r\n-\xb4\x00\x00\x00\x00IEND\xaeB`\x82";
    }

    public function test_render_always_uses_shared_api_upload_view(): void
    {
        Livewire::test(JpgToPdfComponent::class)
            ->assertViewIs('livewire.tools.jpg-to-pdf-api')
            ->assertDontSee('wire:model="uploads"', false);
    }

    public function test_reset_upload_dispatches_shared_api_reset_event(): void
    {
        Livewire::test(JpgToPdfComponent::class)
            ->call('resetUpload')
            ->assertDispatched('api-uploader-reset');
    }

    public function test_commit_api_upload_happy_path_guest(): void
    {
        Queue::fake();

        if (! session()->isStarted()) {
            session()->start();
        }
        $guestKey = hash('sha256', (string) session()->getId());

        $session = UploadSession::create([
            'guest_key' => $guestKey,
            'tool' => 'jpg_to_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 26214400,
            'expires_at' => now()->addMinutes(60),
        ]);

        $jpgContent = $this->buildSyntheticJpeg();
        $pngContent = $this->buildSyntheticPng();
        $disk = Storage::disk($this->disk);
        $directory = config('uploads.directory', 'uploads').'/'.$session->id;

        $file1 = UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'client-1',
            'original_name' => 'first.jpg',
            'status' => UploadFile::STATUS_STORED,
            'stored_size' => strlen($jpgContent),
            'detected_mime' => 'image/jpeg',
            'storage_path' => "{$directory}/f1.bin",
        ]);
        $disk->put("{$directory}/f1.bin", $jpgContent);

        $file2 = UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'client-2',
            'original_name' => 'second.png',
            'status' => UploadFile::STATUS_STORED,
            'stored_size' => strlen($pngContent),
            'detected_mime' => 'image/png',
            'storage_path' => "{$directory}/f2.bin",
        ]);
        $disk->put("{$directory}/f2.bin", $pngContent);

        // Commit in reverse order: client-2 first, then client-1
        $component = Livewire::test(JpgToPdfComponent::class)
            ->set('pageSize', 'letter')
            ->set('orientation', 'landscape')
            ->set('margin', 20.0)
            ->call('commitApiUpload', $session->id, ['client-2', 'client-1']);

        $component->assertSet('jobStatus', 'processing');
        $jobId = $component->get('fileJobId');
        $this->assertNotNull($jobId);

        $job = FileJob::findOrFail($jobId);
        $this->assertSame(ToolType::JPG_TO_PDF, $job->tool_type);
        $this->assertSame(JobStatus::PENDING, $job->status);

        $metadata = $job->input_metadata;
        $this->assertSame('letter', $metadata['page_size']);
        $this->assertSame('landscape', $metadata['orientation']);
        $this->assertEquals(20.0, $metadata['margin']);
        $this->assertSame('images_document.pdf', $metadata['output_filename']);

        // Order-preserving names
        $expectedFiles = [
            "001_{$file2->id}.png",
            "002_{$file1->id}.jpg",
        ];
        $this->assertSame($expectedFiles, $metadata['files']);

        // Check job directory files exist
        $tempPath = config('fileprocessor.storage.temp_path', 'secure_temp');
        $targetDisk = Storage::disk(config('fileprocessor.storage.disk', 'local'));
        $targetDisk->assertExists("{$tempPath}/{$jobId}/001_{$file2->id}.png");
        $targetDisk->assertExists("{$tempPath}/{$jobId}/002_{$file1->id}.jpg");

        // Verify session and files marked consumed
        $this->assertSame(UploadSession::STATUS_CONSUMED, $session->fresh()->status);
        $this->assertSame(UploadFile::STATUS_CONSUMED, $file1->fresh()->status);
        $this->assertSame(UploadFile::STATUS_CONSUMED, $file2->fresh()->status);

        Queue::assertPushed(ProcessFileJob::class);
    }

    public function test_commit_api_upload_fails_on_foreign_session(): void
    {

        $session = UploadSession::create([
            'guest_key' => 'foreign-guest-key',
            'tool' => 'jpg_to_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 26214400,
            'expires_at' => now()->addMinutes(60),
        ]);

        Livewire::test(JpgToPdfComponent::class)
            ->call('commitApiUpload', $session->id, ['client-1'])
            ->assertSet('jobStatus', 'failed')
            ->assertSet('errorMessage', __('ui.error_processing_generic'));

        $this->assertSame(UploadSession::STATUS_OPEN, $session->fresh()->status);
    }

    public function test_commit_api_upload_fails_on_not_open_session(): void
    {

        if (! session()->isStarted()) {
            session()->start();
        }
        $guestKey = hash('sha256', (string) session()->getId());

        $session = UploadSession::create([
            'guest_key' => $guestKey,
            'tool' => 'jpg_to_pdf',
            'status' => UploadSession::STATUS_CONSUMED,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 26214400,
            'expires_at' => now()->addMinutes(60),
        ]);

        Livewire::test(JpgToPdfComponent::class)
            ->call('commitApiUpload', $session->id, ['client-1'])
            ->assertSet('jobStatus', 'failed');

        $this->assertSame(UploadSession::STATUS_CONSUMED, $session->fresh()->status);
    }

    public function test_commit_api_upload_fails_on_missing_or_non_stored_id(): void
    {

        if (! session()->isStarted()) {
            session()->start();
        }
        $guestKey = hash('sha256', (string) session()->getId());

        $session = UploadSession::create([
            'guest_key' => $guestKey,
            'tool' => 'jpg_to_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 26214400,
            'expires_at' => now()->addMinutes(60),
        ]);

        UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'client-rejected',
            'original_name' => 'bad.jpg',
            'status' => UploadFile::STATUS_REJECTED,
            'declared_size' => 100,
        ]);

        Livewire::test(JpgToPdfComponent::class)
            ->call('commitApiUpload', $session->id, ['client-rejected'])
            ->assertSet('jobStatus', 'failed');

        $this->assertSame(UploadSession::STATUS_OPEN, $session->fresh()->status);
    }

    public function test_commit_api_upload_quota_exceeded_releases_claim(): void
    {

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
            'tool' => 'jpg_to_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 26214400,
            'expires_at' => now()->addMinutes(60),
        ]);

        $jpgContent = $this->buildSyntheticJpeg();
        $disk = Storage::disk($this->disk);
        $directory = config('uploads.directory', 'uploads').'/'.$session->id;

        UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'f1',
            'original_name' => '1.jpg',
            'status' => UploadFile::STATUS_STORED,
            'stored_size' => strlen($jpgContent),
            'detected_mime' => 'image/jpeg',
            'storage_path' => "{$directory}/f1.bin",
        ]);
        $disk->put("{$directory}/f1.bin", $jpgContent);

        UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'f2',
            'original_name' => '2.jpg',
            'status' => UploadFile::STATUS_STORED,
            'stored_size' => strlen($jpgContent),
            'detected_mime' => 'image/jpeg',
            'storage_path' => "{$directory}/f2.bin",
        ]);
        $disk->put("{$directory}/f2.bin", $jpgContent);

        // Attempting to commit 2 files when only 1 remaining in quota
        Livewire::test(JpgToPdfComponent::class)
            ->call('commitApiUpload', $session->id, ['f1', 'f2'])
            ->assertSet('jobStatus', 'failed');

        // Claim must be released back to open
        $this->assertSame(UploadSession::STATUS_OPEN, $session->fresh()->status);
    }

    public function test_commit_api_upload_file_deleted_between_upload_and_commit(): void
    {

        if (! session()->isStarted()) {
            session()->start();
        }
        $guestKey = hash('sha256', (string) session()->getId());

        $session = UploadSession::create([
            'guest_key' => $guestKey,
            'tool' => 'jpg_to_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 26214400,
            'expires_at' => now()->addMinutes(60),
        ]);

        $directory = config('uploads.directory', 'uploads').'/'.$session->id;

        UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'client-1',
            'original_name' => '1.jpg',
            'status' => UploadFile::STATUS_STORED,
            'stored_size' => 100,
            'detected_mime' => 'image/jpeg',
            'storage_path' => "{$directory}/f1.bin",
        ]);
        // Do NOT put file into disk -> triggers copy failure

        Livewire::test(JpgToPdfComponent::class)
            ->call('commitApiUpload', $session->id, ['client-1'])
            ->assertSet('jobStatus', 'failed');

        $this->assertSame(UploadSession::STATUS_OPEN, $session->fresh()->status);
    }

    public function test_commit_api_upload_double_commit_second_fails_cleanly(): void
    {
        Queue::fake();

        if (! session()->isStarted()) {
            session()->start();
        }
        $guestKey = hash('sha256', (string) session()->getId());

        $session = UploadSession::create([
            'guest_key' => $guestKey,
            'tool' => 'jpg_to_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 26214400,
            'expires_at' => now()->addMinutes(60),
        ]);

        $jpgContent = $this->buildSyntheticJpeg();
        $disk = Storage::disk($this->disk);
        $directory = config('uploads.directory', 'uploads').'/'.$session->id;

        UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'f1',
            'original_name' => '1.jpg',
            'status' => UploadFile::STATUS_STORED,
            'stored_size' => strlen($jpgContent),
            'detected_mime' => 'image/jpeg',
            'storage_path' => "{$directory}/f1.bin",
        ]);
        $disk->put("{$directory}/f1.bin", $jpgContent);

        $component = Livewire::test(JpgToPdfComponent::class)
            ->call('commitApiUpload', $session->id, ['f1'])
            ->assertSet('jobStatus', 'processing');

        $this->assertSame(UploadSession::STATUS_CONSUMED, $session->fresh()->status);

        // Second commit on same session
        $component2 = Livewire::test(JpgToPdfComponent::class)
            ->call('commitApiUpload', $session->id, ['f1'])
            ->assertSet('jobStatus', 'failed');

        $this->assertSame(UploadSession::STATUS_CONSUMED, $session->fresh()->status);
    }

    public function test_commit_api_upload_authenticated_user_variant(): void
    {
        Queue::fake();

        $user = User::factory()->create();

        $session = UploadSession::create([
            'user_id' => $user->id,
            'tool' => 'jpg_to_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 26214400,
            'expires_at' => now()->addMinutes(60),
        ]);

        $jpgContent = $this->buildSyntheticJpeg();
        $disk = Storage::disk($this->disk);
        $directory = config('uploads.directory', 'uploads').'/'.$session->id;

        $file1 = UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'client-1',
            'original_name' => 'auth.jpg',
            'status' => UploadFile::STATUS_STORED,
            'stored_size' => strlen($jpgContent),
            'detected_mime' => 'image/jpeg',
            'storage_path' => "{$directory}/f1.bin",
        ]);
        $disk->put("{$directory}/f1.bin", $jpgContent);

        $component = Livewire::actingAs($user)
            ->test(JpgToPdfComponent::class)
            ->call('commitApiUpload', $session->id, ['client-1']);

        $component->assertSet('jobStatus', 'processing');
        $jobId = $component->get('fileJobId');
        $this->assertNotNull($jobId);

        $job = FileJob::findOrFail($jobId);
        $this->assertSame($user->id, $job->user_id);
        $this->assertSame(UploadSession::STATUS_CONSUMED, $session->fresh()->status);
    }

    public function test_commit_rejects_empty_or_duplicate_file_order(): void
    {

        Livewire::test(JpgToPdfComponent::class)
            ->call('commitApiUpload', 'unused-session', [])
            ->assertHasErrors(['files']);

        Livewire::test(JpgToPdfComponent::class)
            ->call('commitApiUpload', 'unused-session', ['same-id', 'same-id'])
            ->assertHasErrors(['files']);
    }

    public function test_commit_rejects_invalid_conversion_options(): void
    {

        Livewire::test(JpgToPdfComponent::class)
            ->set('pageSize', 'tabloid')
            ->call('commitApiUpload', 'unused-session', ['file-1'])
            ->assertHasErrors(['pageSize']);

        Livewire::test(JpgToPdfComponent::class)
            ->set('orientation', 'diagonal')
            ->call('commitApiUpload', 'unused-session', ['file-1'])
            ->assertHasErrors(['orientation']);

        Livewire::test(JpgToPdfComponent::class)
            ->set('margin', 51)
            ->call('commitApiUpload', 'unused-session', ['file-1'])
            ->assertHasErrors(['margin']);
    }

    public function test_commit_rejects_corrupt_image_bytes_and_releases_session_claim(): void
    {

        if (! session()->isStarted()) {
            session()->start();
        }
        $guestKey = hash('sha256', (string) session()->getId());
        $session = UploadSession::create([
            'guest_key' => $guestKey,
            'tool' => 'jpg_to_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 26214400,
            'expires_at' => now()->addMinutes(60),
        ]);

        $path = config('uploads.directory', 'uploads').'/'.$session->id.'/corrupt.bin';
        Storage::disk($this->disk)->put($path, 'not a JPEG image');
        UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'corrupt-client-file',
            'original_name' => 'corrupt.jpg',
            'status' => UploadFile::STATUS_STORED,
            'stored_size' => 16,
            'detected_mime' => 'image/jpeg',
            'storage_path' => $path,
        ]);

        Livewire::test(JpgToPdfComponent::class)
            ->call('commitApiUpload', $session->id, ['corrupt-client-file'])
            ->assertHasErrors(['files']);

        $this->assertSame(UploadSession::STATUS_OPEN, $session->fresh()->status);
    }
}
