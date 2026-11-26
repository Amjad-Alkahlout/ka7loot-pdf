<?php

namespace Tests\Feature;

use App\Enums\JobStatus;
use App\Enums\ToolType;
use App\Jobs\ProcessFileJob;
use App\Livewire\Tools\HeicToPdfComponent;
use App\Models\FileJob;
use App\Models\UploadFile;
use App\Models\UploadSession;
use App\Models\User;
use App\Services\Upload\UploadSessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class DualIncidentResilienceTest extends TestCase
{
    use RefreshDatabase;

    protected string $disk = 'local';

    protected function setUp(): void
    {
        parent::setUp();

        $this->disk = config('uploads.disk', 'local');
        Storage::fake($this->disk);
        Storage::fake(config('fileprocessor.storage.disk', 'local'));

        Config::set('clerk.jwt_key', null);
        Config::set('clerk.issuer', 'https://test.clerk.accounts.dev');
        Config::set('clerk.authorized_parties', ['http://localhost:8000']);
        Config::set('fileprocessor.daily_quota.guest', 20);
        Config::set('fileprocessor.daily_quota.authenticated', 50);
        Config::set('fileprocessor.queues.sync_threshold_pages', 2);
        Config::set('uploads.drivers.heic_to_pdf', 'api');
    }

    protected function buildSyntheticHeic(int $w = 4032, int $h = 3024): string
    {
        $ftyp = pack('N', 24).'ftyp'.'heic'.pack('N', 0).'mif1heic';
        $ispePayload = pack('N', 20).'ispe'.pack('N', 0).pack('NN', $w, $h);
        $ipco = pack('N', 8 + strlen($ispePayload)).'ipco'.$ispePayload;
        $iprp = pack('N', 8 + strlen($ipco)).'iprp'.$ipco;
        $meta = pack('N', 12 + strlen($iprp)).'meta'.pack('N', 0).$iprp;

        return $ftyp.$meta.pack('N', 16).'mdat'.str_repeat('X', 8);
    }

    protected function createStoredHeicSession(User $user, int $fileCount = 3): array
    {
        $session = UploadSession::create([
            'user_id' => $user->id,
            'guest_key' => null,
            'tool' => 'heic_to_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 26214400,
            'expires_at' => now()->addHour(),
        ]);

        $disk = Storage::disk($this->disk);
        $dir = "uploads/{$session->id}";
        $content = $this->buildSyntheticHeic();
        $fileIds = [];

        for ($i = 1; $i <= $fileCount; $i++) {
            $clientFileId = "client-heic-{$i}";
            $path = "{$dir}/heic_{$i}.bin";
            $disk->put($path, $content);

            UploadFile::create([
                'upload_session_id' => $session->id,
                'client_file_id' => $clientFileId,
                'attempt_token' => "att-{$i}",
                'original_name' => "IMG_000{$i}.HEIC",
                'declared_size' => strlen($content),
                'stored_size' => strlen($content),
                'status' => UploadFile::STATUS_STORED,
                'preview_status' => UploadFile::PREVIEW_READY,
                'detected_mime' => 'image/heic',
                'storage_path' => $path,
            ]);

            $fileIds[] = $clientFileId;
        }

        return [$session, $fileIds];
    }

    public function test_commit_creates_exactly_one_file_job_and_dispatches_exactly_one_queue_job(): void
    {
        Queue::fake();

        $user = User::factory()->create(['clerk_id' => 'user_clerk_single_job']);
        [$session, $fileIds] = $this->createStoredHeicSession($user, 3);

        $component = Livewire::actingAs($user)
            ->test(HeicToPdfComponent::class)
            ->set('pageSize', 'a4')
            ->set('orientation', 'auto')
            ->set('margin', 10.0)
            ->call('commitApiUpload', $session->id, $fileIds);

        $fileJobId = $component->get('fileJobId');
        $this->assertNotNull($fileJobId);

        // Exactly one FileJob in database
        $this->assertEquals(1, FileJob::where('id', $fileJobId)->count());
        $fileJob = FileJob::find($fileJobId);
        $this->assertEquals(ToolType::HEIC_TO_PDF, $fileJob->tool_type);
        $this->assertEquals(JobStatus::PENDING, $fileJob->status);
        $this->assertEquals(3, count($fileJob->input_metadata['files']));

        // Exactly one ProcessFileJob dispatched to the default queue
        Queue::assertPushed(ProcessFileJob::class, 1);
        Queue::assertPushedOn('default', ProcessFileJob::class);

        // Upload session marked consumed
        $session->refresh();
        $this->assertEquals(UploadSession::STATUS_CONSUMED, $session->status);
    }

    public function test_duplicate_commit_attempt_on_consumed_session_is_rejected_without_duplicate_job(): void
    {
        Queue::fake();

        $user = User::factory()->create(['clerk_id' => 'user_clerk_no_dup']);
        [$session, $fileIds] = $this->createStoredHeicSession($user, 3);

        // First commit
        $component = Livewire::actingAs($user)
            ->test(HeicToPdfComponent::class)
            ->call('commitApiUpload', $session->id, $fileIds);

        $firstJobId = $component->get('fileJobId');
        $this->assertNotNull($firstJobId);
        Queue::assertPushed(ProcessFileJob::class, 1);

        // Attempting a second commit with the same session must fail cleanly
        $component2 = Livewire::actingAs($user)
            ->test(HeicToPdfComponent::class)
            ->call('commitApiUpload', $session->id, $fileIds);

        $component2->assertSet('jobStatus', 'failed');

        // Total FileJobs remains 1, no duplicate job created
        $this->assertEquals(1, FileJob::where('tool_type', ToolType::HEIC_TO_PDF)->count());
        Queue::assertPushed(ProcessFileJob::class, 1);
    }

    public function test_reset_workflow_cleans_validation_errors_and_session_job_state(): void
    {
        $user = User::factory()->create(['clerk_id' => 'user_clerk_reset']);
        [$session, $fileIds] = $this->createStoredHeicSession($user, 1);

        $component = Livewire::actingAs($user)
            ->test(HeicToPdfComponent::class)
            ->call('commitApiUpload', $session->id, $fileIds);

        $this->assertNotNull($component->get('fileJobId'));

        // Reset workflow
        $component->call('resetWorkflow');

        $component->assertSet('fileJobId', null)
            ->assertSet('jobStatus', 'empty')
            ->assertSet('errorMessage', null);

        // Session tracking key must be cleared
        $this->assertNull(session()->get('active_file_job_heic_to_pdf'));
    }

    public function test_session_service_atomic_claim_prevents_concurrent_duplicate_commits(): void
    {
        $user = User::factory()->create(['clerk_id' => 'user_clerk_concurrency']);
        [$session, $fileIds] = $this->createStoredHeicSession($user, 2);

        $service = app(UploadSessionService::class);

        // First claim succeeds
        $firstClaim = $service->claimForProcessing($session, $fileIds);
        $this->assertTrue($firstClaim);
        $session->refresh();
        $this->assertEquals(UploadSession::STATUS_CONSUMING, $session->status);

        // Concurrent second claim must throw exception and fail
        $this->expectException(\RuntimeException::class);
        $service->claimForProcessing($session, $fileIds);
    }
}
