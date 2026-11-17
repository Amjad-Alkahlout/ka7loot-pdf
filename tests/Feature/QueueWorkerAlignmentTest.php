<?php

namespace Tests\Feature;

use App\Actions\File\DispatchFileJobAction;
use App\Enums\JobStatus;
use App\Enums\ToolType;
use App\Jobs\GenerateUploadThumbnailJob;
use App\Jobs\ProcessFileJob;
use App\Jobs\QueueHeartbeatJob;
use App\Models\FileJob;
use App\Models\UploadFile;
use App\Models\UploadSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class QueueWorkerAlignmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_heavy_tool_is_dispatched_to_heavy_queue(): void
    {
        Queue::fake();

        $job = FileJob::create([
            'tool_type' => ToolType::COMPRESS_PDF, // isHeavy() === true
            'status' => JobStatus::PENDING,
        ]);

        $action = app(DispatchFileJobAction::class);
        $action->execute($job, totalSizeKb: 20480);

        Queue::assertPushedOn(config('fileprocessor.queues.heavy_queue', 'heavy'), ProcessFileJob::class);
    }

    public function test_all_heavy_tools_route_to_heavy_queue(): void
    {
        $heavyTools = [
            ToolType::COMPRESS_PDF,
            ToolType::PDF_TO_JPG,
            ToolType::PDF_TO_PNG,
        ];

        foreach (ToolType::cases() as $tool) {
            if (in_array($tool, $heavyTools, true)) {
                $this->assertTrue($tool->isHeavy(), "Tool {$tool->value} must be marked isHeavy()");
            } else {
                $this->assertFalse($tool->isHeavy(), "Tool {$tool->value} must NOT be marked isHeavy()");
            }
        }

        Queue::fake();
        $action = app(DispatchFileJobAction::class);

        foreach ($heavyTools as $tool) {
            $job = FileJob::create([
                'tool_type' => $tool,
                'status' => JobStatus::PENDING,
            ]);
            $action->execute($job, totalSizeKb: 1024);
        }

        Queue::assertPushedOn(
            config('fileprocessor.queues.heavy_queue', 'heavy'),
            ProcessFileJob::class
        );
        Queue::assertPushed(ProcessFileJob::class, count($heavyTools));
    }

    public function test_standard_large_job_is_dispatched_to_default_queue(): void
    {
        Queue::fake();

        $job = FileJob::create([
            'tool_type' => ToolType::MERGE_PDF, // isHeavy() === false
            'status' => JobStatus::PENDING,
        ]);

        $action = app(DispatchFileJobAction::class);
        $action->execute($job, totalSizeKb: 15360, pageCount: 10);

        Queue::assertPushedOn(config('fileprocessor.queues.default_queue', 'default'), ProcessFileJob::class);
    }

    public function test_thumbnail_job_is_dispatched_to_thumbnails_queue(): void
    {
        Queue::fake();

        $session = UploadSession::create([
            'tool' => 'heic_to_pdf',
            'status' => 'pending',
            'max_files' => 20,
            'max_file_bytes' => 10485760,
            'max_total_bytes' => 52428800,
            'expires_at' => now()->addHour(),
        ]);

        $file = UploadFile::create([
            'id' => (string) Str::uuid(),
            'upload_session_id' => $session->id,
            'client_file_id' => 'client_thumb_1',
            'original_name' => 'photo.heic',
            'detected_mime' => 'image/heic',
            'declared_size' => 1024,
            'stored_size' => 1024,
            'storage_path' => 'uploads/test.heic',
            'status' => 'stored',
        ]);

        GenerateUploadThumbnailJob::dispatch($file->id);

        Queue::assertPushedOn(config('uploads.thumbnails.queue', 'thumbnails'), GenerateUploadThumbnailJob::class);
    }

    public function test_every_worker_command_in_repo_covers_every_dispatchable_queue(): void
    {
        $requiredQueues = [
            (string) config('fileprocessor.queues.heavy_queue', 'heavy'),
            (string) config('fileprocessor.queues.default_queue', 'default'),
            (string) config('uploads.thumbnails.queue', 'thumbnails'),
        ];

        // 1. composer.json
        $composerJson = file_get_contents(base_path('composer.json'));
        foreach ($requiredQueues as $q) {
            $this->assertStringContainsString($q, $composerJson, "composer.json missing queue [{$q}]");
        }

        // 2. scripts/dev-worker.ps1
        $devWorkerScript = file_get_contents(base_path('scripts/dev-worker.ps1'));
        foreach ($requiredQueues as $q) {
            $this->assertStringContainsString($q, $devWorkerScript, "scripts/dev-worker.ps1 missing queue [{$q}]");
        }

        // 3. tests/e2e/global-setup.js
        $globalSetupJs = file_get_contents(base_path('tests/e2e/global-setup.js'));
        foreach ($requiredQueues as $q) {
            $this->assertStringContainsString($q, $globalSetupJs, "tests/e2e/global-setup.js missing queue [{$q}]");
        }

        // 4. compose.yaml (root)
        $composeYaml = file_get_contents(base_path('compose.yaml'));
        foreach ($requiredQueues as $q) {
            $this->assertStringContainsString($q, $composeYaml, "compose.yaml missing queue [{$q}]");
        }

        // 5. deploy/azure/compose.yaml (combined coverage of worker + worker-thumbnails)
        $azureCompose = file_get_contents(base_path('deploy/azure/compose.yaml'));
        foreach ($requiredQueues as $q) {
            $this->assertStringContainsString($q, $azureCompose, "deploy/azure/compose.yaml missing queue [{$q}]");
        }

        // 6. docs/uploads-rollout.md
        $docs = file_get_contents(base_path('docs/uploads-rollout.md'));
        foreach ($requiredQueues as $q) {
            $this->assertStringContainsString($q, $docs, "docs/uploads-rollout.md missing queue [{$q}]");
        }
    }

    public function test_uploads_doctor_reports_all_required_queues(): void
    {
        $this->artisan('uploads:doctor')
            ->expectsOutputToContain('Queue: [default]')
            ->expectsOutputToContain('Queue: [heavy]')
            ->expectsOutputToContain('Queue: [thumbnails]')
            ->assertSuccessful();
    }

    public function test_queue_heartbeat_job_writes_cache_heartbeat(): void
    {
        Cache::forget('queue_heartbeat:heavy');

        $job = new QueueHeartbeatJob('heavy');
        $this->assertSame('heavy', $job->queueName);
        $this->assertSame('heavy', $job->queue);
        $this->assertSame('heavy', $job->uniqueId());
        $this->assertSame(1, $job->tries);

        $job->handle();

        $this->assertNotNull(Cache::get('queue_heartbeat:heavy'));
        $this->assertGreaterThanOrEqual(now()->subSeconds(2)->timestamp, (int) Cache::get('queue_heartbeat:heavy'));
    }

    public function test_uploads_doctor_warns_when_heartbeat_is_missing_or_stale(): void
    {
        Config::set('uploads.heartbeat.enabled', true);
        Config::set('uploads.heartbeat.queues', ['heavy', 'default']);
        Config::set('uploads.heartbeat.stale_seconds', 180);

        // Case 1: Missing heartbeat
        Cache::forget('queue_heartbeat:heavy');
        Cache::forget('queue_heartbeat:default');

        $this->artisan('uploads:doctor')
            ->expectsOutputToContain('WARN: Queue [heavy] heartbeat is missing.')
            ->expectsOutputToContain('WARN: Queue [default] heartbeat is missing.')
            ->assertSuccessful();

        // Case 2: Stale heartbeat (> 180s)
        Cache::put('queue_heartbeat:heavy', now()->subSeconds(250)->timestamp, 600);
        Cache::put('queue_heartbeat:default', now()->timestamp, 600);

        $this->artisan('uploads:doctor')
            ->expectsOutputToContain('WARN: Queue [heavy] heartbeat is older than 180s')
            ->expectsOutputToContain('PASS: Queue [default] heartbeat is active')
            ->assertSuccessful();
    }
}
