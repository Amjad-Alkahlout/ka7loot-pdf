<?php

namespace Tests\Feature;

use App\Enums\JobStatus;
use App\Enums\ToolType;
use App\Jobs\ProcessFileJob;
use App\Livewire\Tools\MergePdfComponent;
use App\Models\DailyFileQuota;
use App\Models\FileJob;
use App\Models\ProcessedFile;
use App\Models\UploadFile;
use App\Models\UploadSession;
use App\Models\User;
use App\Services\File\DailyFileQuotaService;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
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

    public function test_render_always_returns_api_view(): void
    {
        Livewire::test(MergePdfComponent::class)
            ->assertViewIs('livewire.tools.merge-pdf-api');
    }

    public function test_reset_upload_dispatches_event(): void
    {
        Livewire::test(MergePdfComponent::class)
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

    protected string $guestSessionId = 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2';

    protected function guestCookie(): string
    {
        $prefix = CookieValuePrefix::create(config('session.cookie'), app('encrypter')->getKey());

        return encrypt($prefix.$this->guestSessionId, false);
    }

    protected function createGuestSession(string $tool = 'merge_pdf'): UploadSession
    {
        $cookies = [config('session.cookie') => $this->guestCookie()];
        $csrf = $this->call('GET', '/csrf-token', [], $cookies, [], ['HTTP_ACCEPT' => 'application/json']);
        $csrf->assertOk();

        $res = $this->call(
            'POST',
            '/uploads/sessions',
            ['tool' => $tool],
            $cookies,
            [],
            ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrf->json('token')]
        );
        $res->assertSuccessful();
        $this->assertNotEmpty($res->json('id'));

        return UploadSession::findOrFail($res->json('id'));
    }

    protected function guestCall(string $method, string $uri, array $parameters = [], array $server = [])
    {
        $cookies = [config('session.cookie') => $this->guestCookie()];
        if (in_array(strtoupper($method), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            $csrf = $this->call('GET', '/csrf-token', [], $cookies, [], ['HTTP_ACCEPT' => 'application/json']);
            $csrf->assertOk();
            $server['HTTP_X_CSRF_TOKEN'] = $csrf->json('token');
        }

        return $this->call($method, $uri, $parameters, $cookies, [], $server);
    }

    public function test_merge_pdf_commit_requires_at_least_two_files(): void
    {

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

        Livewire::test(MergePdfComponent::class)
            ->call('commitApiUpload', $session->id, ['f1'])
            ->assertHasErrors(['files']);
    }

    public function test_merge_pdf_commit_preserves_custom_file_order(): void
    {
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

        $createdFiles = [];
        foreach (['f1' => 'doc_1.pdf', 'f2' => 'doc_2.pdf', 'f3' => 'doc_3.pdf'] as $id => $name) {
            $createdFiles[$id] = UploadFile::create([
                'upload_session_id' => $session->id,
                'client_file_id' => $id,
                'original_name' => $name,
                'status' => UploadFile::STATUS_STORED,
                'stored_size' => strlen($pdfContent),
                'detected_mime' => 'application/pdf',
                'storage_path' => "{$directory}/{$id}.bin",
            ]);
            $disk->put("{$directory}/{$id}.bin", $pdfContent);
        }

        // Commit with reordered sequence: f3, f1, f2
        $component = Livewire::test(MergePdfComponent::class)
            ->call('commitApiUpload', $session->id, ['f3', 'f1', 'f2']);

        $component->assertSet('jobStatus', 'processing');
        $jobId = $component->get('fileJobId');
        $job = FileJob::findOrFail($jobId);

        $this->assertCount(3, $job->input_metadata['files']);
        $this->assertStringContainsString($createdFiles['f3']->id, $job->input_metadata['files'][0]);
        $this->assertStringContainsString($createdFiles['f1']->id, $job->input_metadata['files'][1]);
        $this->assertStringContainsString($createdFiles['f2']->id, $job->input_metadata['files'][2]);
    }

    public function test_merge_pdf_manifest_returns_preview_and_thumbnail_urls_for_each_file(): void
    {
        $session = $this->createGuestSession('merge_pdf');

        foreach (['client-f1', 'client-f2'] as $clientFileId) {
            UploadFile::create([
                'upload_session_id' => $session->id,
                'client_file_id' => $clientFileId,
                'original_name' => "{$clientFileId}.pdf",
                'status' => UploadFile::STATUS_STORED,
                'stored_size' => 1024,
                'detected_mime' => 'application/pdf',
                'thumb_status' => UploadFile::THUMB_READY,
                'storage_path' => "uploads/{$session->id}/{$clientFileId}.bin",
            ]);
        }

        $response = $this->guestCall('GET', "/uploads/sessions/{$session->id}");

        $response->assertStatus(200);
        $files = $response->json('files');
        $this->assertCount(2, $files);

        foreach ($files as $file) {
            $this->assertSame(UploadFile::THUMB_READY, $file['thumb_status']);
            $this->assertSame(UploadFile::PREVIEW_READY, $file['preview_status']);
            $this->assertStringContainsString("/uploads/sessions/{$session->id}/files/{$file['client_file_id']}/thumbnail", $file['thumb_url']);
            $this->assertStringContainsString("/uploads/sessions/{$session->id}/files/{$file['client_file_id']}/preview", $file['preview_url']);
        }
    }

    public function test_merge_pdf_thumbnail_and_preview_endpoints_serve_jpeg_derivatives(): void
    {
        $session = $this->createGuestSession('merge_pdf');

        $fileId = 'file-merge-01';
        $clientFileId = 'client-merge-01';
        $directory = config('uploads.directory', 'uploads').'/'.$session->id;
        $disk = Storage::disk($this->disk);

        UploadFile::create([
            'id' => $fileId,
            'upload_session_id' => $session->id,
            'client_file_id' => $clientFileId,
            'original_name' => 'doc.pdf',
            'status' => UploadFile::STATUS_STORED,
            'stored_size' => 1024,
            'detected_mime' => 'application/pdf',
            'thumb_status' => UploadFile::THUMB_READY,
            'storage_path' => "{$directory}/{$fileId}.bin",
        ]);

        $img = imagecreatetruecolor(100, 100);
        ob_start();
        imagejpeg($img);
        $jpegData = ob_get_clean();
        imagedestroy($img);

        $disk->put("{$directory}/{$fileId}.thumb.jpg", $jpegData);
        $disk->put("{$directory}/{$fileId}.preview.jpg", $jpegData);

        $thumbRes = $this->guestCall('GET', "/uploads/sessions/{$session->id}/files/{$clientFileId}/thumbnail");
        $thumbRes->assertStatus(200);
        $this->assertSame('image/jpeg', $thumbRes->headers->get('Content-Type'));

        $previewRes = $this->guestCall('GET', "/uploads/sessions/{$session->id}/files/{$clientFileId}/preview");
        $previewRes->assertStatus(200);
        $this->assertSame('image/jpeg', $previewRes->headers->get('Content-Type'));
    }

    public function test_merge_pdf_thumbnail_and_preview_enforce_session_ownership(): void
    {
        $session = UploadSession::create([
            'guest_key' => hash('sha256', 'legitimate-session'),
            'tool' => 'merge_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 52428800,
            'expires_at' => now()->addMinutes(60),
        ]);

        $fileId = 'file-merge-02';
        $clientFileId = 'client-merge-02';

        UploadFile::create([
            'id' => $fileId,
            'upload_session_id' => $session->id,
            'client_file_id' => $clientFileId,
            'original_name' => 'doc.pdf',
            'status' => UploadFile::STATUS_STORED,
            'stored_size' => 1024,
            'detected_mime' => 'application/pdf',
            'thumb_status' => UploadFile::THUMB_READY,
            'storage_path' => "uploads/{$session->id}/{$fileId}.bin",
        ]);

        $unauthorizedCookie = [config('session.cookie') => $this->guestCookie()];

        $resThumb = $this->call(
            'GET',
            "/uploads/sessions/{$session->id}/files/{$clientFileId}/thumbnail",
            [],
            $unauthorizedCookie
        );
        $resThumb->assertStatus(404);

        $resPrev = $this->call(
            'GET',
            "/uploads/sessions/{$session->id}/files/{$clientFileId}/preview",
            [],
            $unauthorizedCookie
        );
        $resPrev->assertStatus(404);
    }

    public function test_merge_pdf_end_to_end_job_processing_creates_merged_pdf(): void
    {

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

        $pdfA = file_get_contents(base_path('tests/Fixtures/merge_doc_a.pdf'));
        $pdfB = file_get_contents(base_path('tests/Fixtures/merge_doc_b.pdf'));

        $disk = Storage::disk($this->disk);
        $directory = config('uploads.directory', 'uploads').'/'.$session->id;

        UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'doc_a',
            'original_name' => 'merge_doc_a.pdf',
            'status' => UploadFile::STATUS_STORED,
            'stored_size' => strlen($pdfA),
            'detected_mime' => 'application/pdf',
            'storage_path' => "{$directory}/doc_a.bin",
        ]);
        $disk->put("{$directory}/doc_a.bin", $pdfA);

        UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'doc_b',
            'original_name' => 'merge_doc_b.pdf',
            'status' => UploadFile::STATUS_STORED,
            'stored_size' => strlen($pdfB),
            'detected_mime' => 'application/pdf',
            'storage_path' => "{$directory}/doc_b.bin",
        ]);
        $disk->put("{$directory}/doc_b.bin", $pdfB);

        $component = Livewire::test(MergePdfComponent::class)
            ->call('commitApiUpload', $session->id, ['doc_a', 'doc_b']);

        $jobId = $component->get('fileJobId');
        $this->assertNotNull($jobId);

        $job = FileJob::findOrFail($jobId);
        $this->assertSame(JobStatus::COMPLETED, $job->status);
        $component->assertSet('jobStatus', 'completed');

        $processed = ProcessedFile::where('file_job_id', $job->id)->first();
        $this->assertNotNull($processed);
        $this->assertSame('application/pdf', $processed->mime_type);
        $this->assertSame('merged_document.pdf', $processed->original_name);

        $storage = app(\App\Services\File\FileStorageManager::class);
        $jobDir = $storage->getJobDirectory($jobId);
        $outputFile = $jobDir . DIRECTORY_SEPARATOR . $processed->stored_filename;

        $this->assertFileExists($outputFile);
        $this->assertGreaterThan(0, filesize($outputFile));
    }
}
