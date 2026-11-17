<?php

namespace Tests\Feature;

use App\Enums\JobStatus;
use App\Enums\ToolType;
use App\Jobs\ProcessFileJob;
use App\Livewire\Tools\MergePdfComponent;
use App\Models\DailyFileQuota;
use App\Models\FileJob;
use App\Models\FileQuotaReservation;
use App\Models\User;
use App\Services\File\DailyFileQuotaService;
use App\Services\File\FileStorageManager;
use App\Services\Pdf\PdfMergeService;
use Carbon\Carbon;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Livewire\Livewire;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class FakeMergePdfServiceForRetry extends PdfMergeService
{
    public int $callCount = 0;

    public int $failTimes = 0;

    public ?\Throwable $exceptionToThrow = null;

    public function merge(array $sourcePaths, string $outputPath): array
    {
        $this->callCount++;
        if ($this->callCount <= $this->failTimes) {
            throw $this->exceptionToThrow ?? new RuntimeException("Transient failure on attempt {$this->callCount}");
        }

        file_put_contents($outputPath, '%PDF-1.4 dummy merged content');

        return [
            'output_path' => $outputPath,
            'total_pages' => 2,
            'files_count' => count($sourcePaths),
            'size_bytes' => (int) filesize($outputPath),
        ];
    }
}

class ProcessFileJobRetryTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private DailyFileQuotaService $quotaService;

    private array $cleanupJobIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->actingAs($this->user);
        $this->quotaService = app(DailyFileQuotaService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        $storage = new FileStorageManager;
        foreach ($this->cleanupJobIds as $jobId) {
            $storage->deleteJobDirectory($jobId);
        }

        parent::tearDown();
    }

    private function createJobWithReservation(): FileJob
    {
        $job = FileJob::create([
            'user_id' => $this->user->id,
            'tool_type' => ToolType::MERGE_PDF,
            'status' => JobStatus::PENDING,
            'input_metadata' => [
                'files' => ['file1.pdf', 'file2.pdf'],
            ],
        ]);

        $this->cleanupJobIds[] = $job->id;

        $storage = app(FileStorageManager::class);
        $dir = $storage->getJobDirectory($job->id);
        file_put_contents($dir.DIRECTORY_SEPARATOR.'file1.pdf', '%PDF-1.4 sample 1');
        file_put_contents($dir.DIRECTORY_SEPARATOR.'file2.pdf', '%PDF-1.4 sample 2');

        return $job;
    }

    public function test_first_attempt_fails_status_remains_processing_and_quota_remains_reserved(): void
    {
        $job = $this->createJobWithReservation();
        $reservation = FileQuotaReservation::where('file_job_id', $job->id)->first();
        $this->assertSame('reserved', $reservation->status);

        $processJob = new ProcessFileJob($job->id);

        // Mock underlying queue job on attempt 1 of 3
        $queueJob = Mockery::mock(Job::class);
        $queueJob->shouldReceive('attempts')->andReturn(1);
        $queueJob->shouldReceive('maxTries')->andReturn(3);
        $processJob->setJob($queueJob);

        // Simulate failure by binding storage manager to throw
        $storage = Mockery::mock(FileStorageManager::class);
        $storage->shouldReceive('getJobDirectory')->andThrow(new RuntimeException('Temporary disk error'));
        $this->app->instance(FileStorageManager::class, $storage);

        try {
            $this->app->call([$processJob, 'handle']);
            $this->fail('Expected exception was not thrown');
        } catch (RuntimeException $e) {
            $this->assertSame('Temporary disk error', $e->getMessage());
        }

        // Fresh database checks
        $job->refresh();
        $reservation->refresh();

        // Must remain PROCESSING for retry, NOT FAILED
        $this->assertSame(JobStatus::PROCESSING, $job->status);
        // Quota reservation must remain reserved, NOT released
        $this->assertSame('reserved', $reservation->status);

        $quota = DailyFileQuota::where('user_id', $this->user->id)->first();
        $this->assertSame($reservation->units, (int) $quota->reserved_count);
        $this->assertSame(0, (int) $quota->consumed_count);
        $this->assertSame(0, (int) $quota->released_count);
    }

    public function test_terminal_attempt_fails_status_becomes_failed_and_quota_released_once(): void
    {
        $job = $this->createJobWithReservation();
        $reservation = FileQuotaReservation::where('file_job_id', $job->id)->first();

        $processJob = new ProcessFileJob($job->id);

        // Mock underlying queue job on terminal attempt 3 of 3
        $queueJob = Mockery::mock(Job::class);
        $queueJob->shouldReceive('attempts')->andReturn(3);
        $queueJob->shouldReceive('maxTries')->andReturn(3);
        $processJob->setJob($queueJob);

        $storage = Mockery::mock(FileStorageManager::class);
        $storage->shouldReceive('getJobDirectory')->andThrow(new RuntimeException('Fatal unrecoverable error'));
        $this->app->instance(FileStorageManager::class, $storage);

        try {
            $this->app->call([$processJob, 'handle']);
            $this->fail('Expected exception was not thrown');
        } catch (RuntimeException $e) {
            $this->assertSame('Fatal unrecoverable error', $e->getMessage());
        }

        $job->refresh();
        $reservation->refresh();
        $units = $reservation->units;

        // Transient error rethrown with NO state change
        $this->assertSame(JobStatus::PROCESSING, $job->status);
        $this->assertSame('reserved', $reservation->status);

        // failed() does the final transition idempotently
        $processJob->failed(new RuntimeException('Fatal unrecoverable error'));

        $job->refresh();
        $reservation->refresh();
        $this->assertSame(JobStatus::FAILED, $job->status);
        $this->assertSame('released', $reservation->status);

        $quota = DailyFileQuota::where('user_id', $this->user->id)->first();
        $this->assertSame(0, (int) $quota->reserved_count);
        $this->assertSame(0, (int) $quota->consumed_count);
        $this->assertSame($units, (int) $quota->released_count);

        // Idempotency: calling failed() repeatedly does not corrupt quota accounting
        $processJob->failed();
        $quota->refresh();
        $this->assertSame(0, (int) $quota->reserved_count);
        $this->assertSame(0, (int) $quota->consumed_count);
        $this->assertSame($units, (int) $quota->released_count);
    }

    public function test_successful_job_settles_quota_once_and_is_never_marked_failed_by_delayed_callback(): void
    {
        $job = $this->createJobWithReservation();
        $reservation = FileQuotaReservation::where('file_job_id', $job->id)->first();
        $units = $reservation->units;

        // Simulate successful completion
        $job->update(['status' => JobStatus::COMPLETED]);
        $this->quotaService->settle($job);

        $reservation->refresh();
        $this->assertSame('consumed', $reservation->status);

        $quota = DailyFileQuota::where('user_id', $this->user->id)->first();
        $this->assertSame(0, (int) $quota->reserved_count);
        $this->assertSame($units, (int) $quota->consumed_count);
        $this->assertSame(0, (int) $quota->released_count);

        // A delayed failure callback (e.g. from a timeout monitor or queued worker event)
        $processJob = new ProcessFileJob($job->id);
        $processJob->failed(new RuntimeException('Delayed worker cancellation event'));

        $job->refresh();
        $reservation->refresh();
        $quota->refresh();

        // Must remain COMPLETED
        $this->assertSame(JobStatus::COMPLETED, $job->status);
        // Quota must remain consumed
        $this->assertSame('consumed', $reservation->status);
        $this->assertSame($units, (int) $quota->consumed_count);
        $this->assertSame(0, (int) $quota->released_count);
    }

    public function test_job_fails_first_attempt_and_succeeds_second_attempt_consuming_quota_once(): void
    {
        $job = $this->createJobWithReservation();
        $reservation = FileQuotaReservation::where('file_job_id', $job->id)->first();
        $units = $reservation->units;

        $processJob = new ProcessFileJob($job->id);

        // Attempt 1 fails
        $queueJob1 = Mockery::mock(Job::class);
        $queueJob1->shouldReceive('attempts')->andReturn(1);
        $queueJob1->shouldReceive('maxTries')->andReturn(3);
        $processJob->setJob($queueJob1);

        $storage = Mockery::mock(FileStorageManager::class);
        $storage->shouldReceive('getJobDirectory')->once()->andThrow(new RuntimeException('Transient network storage hiccup'));
        $this->app->instance(FileStorageManager::class, $storage);

        try {
            $this->app->call([$processJob, 'handle']);
            $this->fail('Expected exception on attempt 1');
        } catch (RuntimeException $e) {
            $this->assertSame('Transient network storage hiccup', $e->getMessage());
        }

        // Verify status is still PROCESSING and reservation is still reserved
        $job->refresh();
        $reservation->refresh();
        $this->assertSame(JobStatus::PROCESSING, $job->status);
        $this->assertSame('reserved', $reservation->status);

        // Now Attempt 2: simulate success
        $job->update(['status' => JobStatus::COMPLETED]);
        $this->quotaService->settle($job);

        $job->refresh();
        $reservation->refresh();
        $this->assertSame(JobStatus::COMPLETED, $job->status);
        $this->assertSame('consumed', $reservation->status);

        $quota = DailyFileQuota::where('user_id', $this->user->id)->first();
        $this->assertSame(0, (int) $quota->reserved_count);
        $this->assertSame($units, (int) $quota->consumed_count);
        $this->assertSame(0, (int) $quota->released_count);
    }

    public function test_real_database_queue_transient_failure_then_success_leaves_status_processing_between_attempts_and_settles_once(): void
    {
        Config::set('queue.default', 'database');

        $fakeMerge = new FakeMergePdfServiceForRetry;
        $fakeMerge->failTimes = 1;
        $this->app->instance(PdfMergeService::class, $fakeMerge);

        $job = $this->createJobWithReservation();
        $reservation = FileQuotaReservation::where('file_job_id', $job->id)->first();
        $units = $reservation->units;

        ProcessFileJob::dispatch($job->id);

        // Attempt 1: Transient error occurs
        $this->artisan('queue:work', ['--once' => true, '--queue' => 'default']);

        $this->assertSame(1, $fakeMerge->callCount);
        $job->refresh();
        $reservation->refresh();

        // Between attempts, job must remain PROCESSING and quota must remain reserved
        $this->assertSame(JobStatus::PROCESSING, $job->status);
        $this->assertSame('reserved', $reservation->status);

        $quota = DailyFileQuota::where('user_id', $this->user->id)->first();
        $this->assertSame($units, (int) $quota->reserved_count);
        $this->assertSame(0, (int) $quota->consumed_count);
        $this->assertSame(0, (int) $quota->released_count);

        // Advance past backoff (first backoff is 5s)
        Carbon::setTestNow(now()->addSeconds(10));

        // Attempt 2: Service succeeds
        $this->artisan('queue:work', ['--once' => true, '--queue' => 'default']);

        $this->assertSame(2, $fakeMerge->callCount);
        $job->refresh();
        $reservation->refresh();
        $quota->refresh();

        // Job completes and quota settles exactly once
        $this->assertSame(JobStatus::COMPLETED, $job->status);
        $this->assertSame('consumed', $reservation->status);
        $this->assertSame(0, (int) $quota->reserved_count);
        $this->assertSame($units, (int) $quota->consumed_count);
        $this->assertSame(0, (int) $quota->released_count);
    }

    public function test_real_database_queue_all_attempts_fail_marks_failed_once_and_releases_quota_once(): void
    {
        Config::set('queue.default', 'database');

        $fakeMerge = new FakeMergePdfServiceForRetry;
        $fakeMerge->failTimes = 5; // Always fails with transient error
        $this->app->instance(PdfMergeService::class, $fakeMerge);

        $job = $this->createJobWithReservation();
        $reservation = FileQuotaReservation::where('file_job_id', $job->id)->first();
        $units = $reservation->units;

        ProcessFileJob::dispatch($job->id);

        // Attempt 1
        $this->artisan('queue:work', ['--once' => true, '--queue' => 'default']);
        $this->assertSame(1, $fakeMerge->callCount);
        $this->assertSame(JobStatus::PROCESSING, $job->fresh()->status);
        $this->assertSame('reserved', $reservation->fresh()->status);

        // Attempt 2 after backoff
        Carbon::setTestNow(now()->addSeconds(10));
        $this->artisan('queue:work', ['--once' => true, '--queue' => 'default']);
        $this->assertSame(2, $fakeMerge->callCount);
        $this->assertSame(JobStatus::PROCESSING, $job->fresh()->status);
        $this->assertSame('reserved', $reservation->fresh()->status);

        // Attempt 3 (terminal) after backoff
        Carbon::setTestNow(now()->addSeconds(30));
        $this->artisan('queue:work', ['--once' => true, '--queue' => 'default']);
        $this->assertSame(3, $fakeMerge->callCount);

        // All attempts exhausted -> FAILED once, quota released once
        $this->assertSame(JobStatus::FAILED, $job->fresh()->status);
        $this->assertSame('released', $reservation->fresh()->status);

        $quota = DailyFileQuota::where('user_id', $this->user->id)->first();
        $this->assertSame(0, (int) $quota->reserved_count);
        $this->assertSame(0, (int) $quota->consumed_count);
        $this->assertSame($units, (int) $quota->released_count);

        // No more jobs in queue
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_real_database_queue_deterministic_error_fails_after_exactly_one_attempt_with_no_retries(): void
    {
        Config::set('queue.default', 'database');

        $fakeMerge = new FakeMergePdfServiceForRetry;
        $fakeMerge->failTimes = 5;
        $fakeMerge->exceptionToThrow = new InvalidArgumentException('Corrupt or invalid PDF payload');
        $this->app->instance(PdfMergeService::class, $fakeMerge);

        $job = $this->createJobWithReservation();
        $reservation = FileQuotaReservation::where('file_job_id', $job->id)->first();
        $units = $reservation->units;

        ProcessFileJob::dispatch($job->id);

        // Attempt 1: Deterministic failure occurs
        $this->artisan('queue:work', ['--once' => true, '--queue' => 'default']);

        $this->assertSame(1, $fakeMerge->callCount);

        // Must immediately transition to FAILED and release quota
        $this->assertSame(JobStatus::FAILED, $job->fresh()->status);
        $this->assertSame('released', $reservation->fresh()->status);

        $quota = DailyFileQuota::where('user_id', $this->user->id)->first();
        $this->assertSame(0, (int) $quota->reserved_count);
        $this->assertSame(0, (int) $quota->consumed_count);
        $this->assertSame($units, (int) $quota->released_count);

        // Ensure no retries are scheduled
        $this->assertSame(0, DB::table('jobs')->count());

        // Attempting to run worker again does not execute the job a second time
        Carbon::setTestNow(now()->addSeconds(60));
        $this->artisan('queue:work', ['--once' => true, '--queue' => 'default']);
        $this->assertSame(1, $fakeMerge->callCount, 'Worker must not retry deterministic failure');
    }

    public function test_component_level_status_shown_to_user_is_never_failed_between_retry_attempts(): void
    {
        Config::set('queue.default', 'database');

        $fakeMerge = new FakeMergePdfServiceForRetry;
        $fakeMerge->failTimes = 1;
        $this->app->instance(PdfMergeService::class, $fakeMerge);

        $job = $this->createJobWithReservation();

        ProcessFileJob::dispatch($job->id);

        // Attempt 1 fails transiently
        $this->artisan('queue:work', ['--once' => true, '--queue' => 'default']);

        // Component polling between attempts: user sees 'processing', never 'failed'
        Livewire::test(MergePdfComponent::class)
            ->set('fileJobId', $job->id)
            ->call('pollJobStatus')
            ->assertSet('jobStatus', 'processing')
            ->assertNotSet('jobStatus', 'failed');

        // Attempt 2 succeeds
        Carbon::setTestNow(now()->addSeconds(10));
        $this->artisan('queue:work', ['--once' => true, '--queue' => 'default']);

        // Component polling after success: user sees 'completed'
        Livewire::test(MergePdfComponent::class)
            ->set('fileJobId', $job->id)
            ->call('pollJobStatus')
            ->assertSet('jobStatus', 'completed');
    }
}
