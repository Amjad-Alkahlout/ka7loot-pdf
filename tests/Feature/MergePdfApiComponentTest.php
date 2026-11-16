<?php

namespace Tests\Feature;

use App\Enums\JobStatus;
use App\Enums\ToolType;
use App\Jobs\ProcessFileJob;
use App\Livewire\Tools\MergePdfComponent;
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

class MergePdfApiComponentTest extends TestCase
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

    protected function buildSyntheticPdf(string $title = 'Doc'): string
    {
        return "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n3 0 obj<</Type/Page/MediaBox[0 0 300 144]/Parent 2 0 R/Resources<<>>>>endobj\nxref\n0 4\n0000000000 65535 f \n0000000009 00000 n \n0000000052 00000 n \n0000000101 00000 n \ntrailer<</Size 4/Root 1 0 R>>\nstartxref\n178\n%%EOF\n";
    }

    public function test_render_returns_legacy_view_when_flag_is_off(): void
    {
        config(['uploads.drivers.merge_pdf' => 'livewire']);

        Livewire::test(MergePdfComponent::class)
            ->assertViewIs('livewire.tools.merge-pdf-component');
    }

    public function test_render_returns_api_view_when_flag_is_api(): void
    {
        config(['uploads.drivers.merge_pdf' => 'api']);

        Livewire::test(MergePdfComponent::class)
            ->assertViewIs('livewire.tools.merge-pdf-api');
    }

    public function test_commit_api_upload_refuses_when_flag_is_off(): void
    {
        config(['uploads.drivers.merge_pdf' => 'livewire']);

        Livewire::test(MergePdfComponent::class)
            ->call('commitApiUpload', 'any-session', ['file-1', 'file-2'])
            ->assertSet('jobStatus', 'failed')
            ->assertSet('errorMessage', 'API upload driver is not enabled for Merge PDF.');
    }

    public function test_reset_upload_dispatches_event_when_flag_is_api(): void
    {
        config(['uploads.drivers.merge_pdf' => 'api']);

        Livewire::test(MergePdfComponent::class)
            ->call('resetUpload')
            ->assertDispatched('api-uploader-reset');
    }

    public function test_commit_api_upload_happy_path_guest(): void
    {
        config(['uploads.drivers.merge_pdf' => 'api']);
        Queue::fake();

        if (! session()->isStarted()) {
            session()->start();
        }
        $guestKey = hash('sha256', (string) session()->getId());

        $session = UploadSession::create([
            'guest_key' => $guestKey,
            'tool' => 'merge_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 52428800,
            'expires_at' => now()->addMinutes(60),
        ]);

        $pdfContent = $this->buildSyntheticPdf();
        $disk = Storage::disk($this->disk);
        $directory = config('uploads.directory', 'uploads').'/'.$session->id;

        $file1 = UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'client-1',
            'original_name' => 'first.pdf',
            'status' => UploadFile::STATUS_STORED,
            'stored_size' => strlen($pdfContent),
            'detected_mime' => 'application/pdf',
            'storage_path' => "{$directory}/f1.bin",
        ]);
        $disk->put("{$directory}/f1.bin", $pdfContent);

        $file2 = UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'client-2',
            'original_name' => 'second.pdf',
            'status' => UploadFile::STATUS_STORED,
            'stored_size' => strlen($pdfContent),
            'detected_mime' => 'application/pdf',
            'storage_path' => "{$directory}/f2.bin",
        ]);
        $disk->put("{$directory}/f2.bin", $pdfContent);

        // Commit in reverse order: client-2 first, then client-1
        $component = Livewire::test(MergePdfComponent::class)
            ->call('commitApiUpload', $session->id, ['client-2', 'client-1']);

        $component->assertSet('jobStatus', 'processing');
        $jobId = $component->get('fileJobId');
        $this->assertNotNull($jobId);

        $job = FileJob::findOrFail($jobId);
        $this->assertSame(ToolType::MERGE_PDF, $job->tool_type);
        $this->assertSame(JobStatus::PENDING, $job->status);

        $metadata = $job->input_metadata;
        $this->assertSame('merged_document.pdf', $metadata['output_filename']);

        // Order-preserving names
        $expectedFiles = [
            "001_{$file2->id}.pdf",
            "002_{$file1->id}.pdf",
        ];
        $this->assertSame($expectedFiles, $metadata['files']);

        // Check job directory files exist
        $tempPath = config('fileprocessor.storage.temp_path', 'secure_temp');
        $targetDisk = Storage::disk(config('fileprocessor.storage.disk', 'local'));
        $targetDisk->assertExists("{$tempPath}/{$jobId}/001_{$file2->id}.pdf");
        $targetDisk->assertExists("{$tempPath}/{$jobId}/002_{$file1->id}.pdf");

        // Verify session and files marked consumed
        $this->assertSame(UploadSession::STATUS_CONSUMED, $session->fresh()->status);
        $this->assertSame(UploadFile::STATUS_CONSUMED, $file1->fresh()->status);
        $this->assertSame(UploadFile::STATUS_CONSUMED, $file2->fresh()->status);

        Queue::assertPushed(ProcessFileJob::class);
    }

    public function test_commit_api_upload_fails_on_foreign_session(): void
    {
        config(['uploads.drivers.merge_pdf' => 'api']);

        $session = UploadSession::create([
            'guest_key' => 'foreign-guest-key',
            'tool' => 'merge_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 52428800,
            'expires_at' => now()->addMinutes(60),
        ]);

        Livewire::test(MergePdfComponent::class)
            ->call('commitApiUpload', $session->id, ['client-1', 'client-2'])
            ->assertSet('jobStatus', 'failed')
            ->assertSet('errorMessage', __('ui.error_processing_generic'));

        $this->assertSame(UploadSession::STATUS_OPEN, $session->fresh()->status);
    }

    public function test_commit_api_upload_fails_on_not_open_session(): void
    {
        config(['uploads.drivers.merge_pdf' => 'api']);

        if (! session()->isStarted()) {
            session()->start();
        }
        $guestKey = hash('sha256', (string) session()->getId());

        $session = UploadSession::create([
            'guest_key' => $guestKey,
            'tool' => 'merge_pdf',
            'status' => UploadSession::STATUS_CONSUMED,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 52428800,
            'expires_at' => now()->addMinutes(60),
        ]);

        Livewire::test(MergePdfComponent::class)
            ->call('commitApiUpload', $session->id, ['client-1', 'client-2'])
            ->assertSet('jobStatus', 'failed');

        $this->assertSame(UploadSession::STATUS_CONSUMED, $session->fresh()->status);
    }

    public function test_commit_api_upload_fails_on_missing_or_non_stored_id(): void
    {
        config(['uploads.drivers.merge_pdf' => 'api']);

        if (! session()->isStarted()) {
            session()->start();
        }
        $guestKey = hash('sha256', (string) session()->getId());

        $session = UploadSession::create([
            'guest_key' => $guestKey,
            'tool' => 'merge_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 52428800,
            'expires_at' => now()->addMinutes(60),
        ]);

        UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'client-rejected',
            'original_name' => 'bad.pdf',
            'status' => UploadFile::STATUS_REJECTED,
            'declared_size' => 100,
        ]);

        Livewire::test(MergePdfComponent::class)
            ->call('commitApiUpload', $session->id, ['client-rejected', 'client-2'])
            ->assertSet('jobStatus', 'failed');

        $this->assertSame(UploadSession::STATUS_OPEN, $session->fresh()->status);
    }

    public function test_commit_api_upload_quota_exceeded_releases_claim(): void
    {
        config(['uploads.drivers.merge_pdf' => 'api']);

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
            'tool' => 'merge_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 52428800,
            'expires_at' => now()->addMinutes(60),
        ]);

        $pdfContent = $this->buildSyntheticPdf();
        $disk = Storage::disk($this->disk);
        $directory = config('uploads.directory', 'uploads').'/'.$session->id;

        UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'f1',
            'original_name' => '1.pdf',
            'status' => UploadFile::STATUS_STORED,
            'stored_size' => strlen($pdfContent),
            'detected_mime' => 'application/pdf',
            'storage_path' => "{$directory}/f1.bin",
        ]);
        $disk->put("{$directory}/f1.bin", $pdfContent);

        UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'f2',
            'original_name' => '2.pdf',
            'status' => UploadFile::STATUS_STORED,
            'stored_size' => strlen($pdfContent),
            'detected_mime' => 'application/pdf',
            'storage_path' => "{$directory}/f2.bin",
        ]);
        $disk->put("{$directory}/f2.bin", $pdfContent);

        // Attempting to commit 2 files when only 1 remaining in quota
        Livewire::test(MergePdfComponent::class)
            ->call('commitApiUpload', $session->id, ['f1', 'f2'])
            ->assertSet('jobStatus', 'failed');

        // Claim must be released back to open
        $this->assertSame(UploadSession::STATUS_OPEN, $session->fresh()->status);
    }

    public function test_commit_api_upload_file_deleted_between_upload_and_commit(): void
    {
        config(['uploads.drivers.merge_pdf' => 'api']);

        if (! session()->isStarted()) {
            session()->start();
        }
        $guestKey = hash('sha256', (string) session()->getId());

        $session = UploadSession::create([
            'guest_key' => $guestKey,
            'tool' => 'merge_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 52428800,
            'expires_at' => now()->addMinutes(60),
        ]);

        $directory = config('uploads.directory', 'uploads').'/'.$session->id;

        UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'f1',
            'original_name' => '1.pdf',
            'status' => UploadFile::STATUS_STORED,
            'stored_size' => 100,
            'detected_mime' => 'application/pdf',
            'storage_path' => "{$directory}/f1.bin",
        ]);
        UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'f2',
            'original_name' => '2.pdf',
            'status' => UploadFile::STATUS_STORED,
            'stored_size' => 100,
            'detected_mime' => 'application/pdf',
            'storage_path' => "{$directory}/f2.bin",
        ]);
        // Do NOT put files into disk -> triggers copy failure

        Livewire::test(MergePdfComponent::class)
            ->call('commitApiUpload', $session->id, ['f1', 'f2'])
            ->assertSet('jobStatus', 'failed');

        $this->assertSame(UploadSession::STATUS_OPEN, $session->fresh()->status);
    }

    public function test_commit_api_upload_double_commit_second_fails_cleanly(): void
    {
        config(['uploads.drivers.merge_pdf' => 'api']);
        Queue::fake();

        if (! session()->isStarted()) {
            session()->start();
        }
        $guestKey = hash('sha256', (string) session()->getId());

        $session = UploadSession::create([
            'guest_key' => $guestKey,
            'tool' => 'merge_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 52428800,
            'expires_at' => now()->addMinutes(60),
        ]);

        $pdfContent = $this->buildSyntheticPdf();
        $disk = Storage::disk($this->disk);
        $directory = config('uploads.directory', 'uploads').'/'.$session->id;

        UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'f1',
            'original_name' => '1.pdf',
            'status' => UploadFile::STATUS_STORED,
            'stored_size' => strlen($pdfContent),
            'detected_mime' => 'application/pdf',
            'storage_path' => "{$directory}/f1.bin",
        ]);
        $disk->put("{$directory}/f1.bin", $pdfContent);

        UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'f2',
            'original_name' => '2.pdf',
            'status' => UploadFile::STATUS_STORED,
            'stored_size' => strlen($pdfContent),
            'detected_mime' => 'application/pdf',
            'storage_path' => "{$directory}/f2.bin",
        ]);
        $disk->put("{$directory}/f2.bin", $pdfContent);

        $component = Livewire::test(MergePdfComponent::class)
            ->call('commitApiUpload', $session->id, ['f1', 'f2'])
            ->assertSet('jobStatus', 'processing');

        $this->assertSame(UploadSession::STATUS_CONSUMED, $session->fresh()->status);

        // Second commit on same session
        $component2 = Livewire::test(MergePdfComponent::class)
            ->call('commitApiUpload', $session->id, ['f1', 'f2'])
            ->assertSet('jobStatus', 'failed');

        $this->assertSame(UploadSession::STATUS_CONSUMED, $session->fresh()->status);
    }

    public function test_commit_api_upload_authenticated_user_variant(): void
    {
        config(['uploads.drivers.merge_pdf' => 'api']);
        Queue::fake();

        $user = User::factory()->create();

        $session = UploadSession::create([
            'user_id' => $user->id,
            'tool' => 'merge_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 52428800,
            'expires_at' => now()->addMinutes(60),
        ]);

        $pdfContent = $this->buildSyntheticPdf();
        $disk = Storage::disk($this->disk);
        $directory = config('uploads.directory', 'uploads').'/'.$session->id;

        UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'f1',
            'original_name' => 'auth1.pdf',
            'status' => UploadFile::STATUS_STORED,
            'stored_size' => strlen($pdfContent),
            'detected_mime' => 'application/pdf',
            'storage_path' => "{$directory}/f1.bin",
        ]);
        $disk->put("{$directory}/f1.bin", $pdfContent);

        UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'f2',
            'original_name' => 'auth2.pdf',
            'status' => UploadFile::STATUS_STORED,
            'stored_size' => strlen($pdfContent),
            'detected_mime' => 'application/pdf',
            'storage_path' => "{$directory}/f2.bin",
        ]);
        $disk->put("{$directory}/f2.bin", $pdfContent);

        $component = Livewire::actingAs($user)
            ->test(MergePdfComponent::class)
            ->call('commitApiUpload', $session->id, ['f1', 'f2']);

        $component->assertSet('jobStatus', 'processing');
        $jobId = $component->get('fileJobId');
        $this->assertNotNull($jobId);

        $job = FileJob::findOrFail($jobId);
        $this->assertSame($user->id, $job->user_id);
        $this->assertSame(UploadSession::STATUS_CONSUMED, $session->fresh()->status);
    }
}
