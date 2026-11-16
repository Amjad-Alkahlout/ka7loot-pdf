<?php

namespace Tests\Feature;

use App\Enums\JobStatus;
use App\Enums\ToolType;
use App\Jobs\ProcessFileJob;
use App\Models\DailyFileQuota;
use App\Models\FileJob;
use App\Models\FileQuotaReservation;
use App\Models\User;
use App\Services\File\DailyFileQuotaService;
use App\Services\File\FileStorageManager;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class ProcessFileJobRetryTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private DailyFileQuotaService $quotaService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->actingAs($this->user);
        $this->quotaService = app(DailyFileQuotaService::class);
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

        // Terminal failure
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
}
