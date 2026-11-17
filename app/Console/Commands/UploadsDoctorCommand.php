<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Throwable;

class UploadsDoctorCommand extends Command
{
    protected $signature = 'uploads:doctor';

    protected $description = 'Perform read-only pre-flight health checks for the upload module';

    public function handle(): int
    {
        $hasFailure = false;
        $this->info('Running uploads doctor pre-flight checks...');

        // 1. Check upload migrations
        $hasUploadSessions = Schema::hasTable('upload_sessions');
        $hasUploadFiles = Schema::hasTable('upload_files');
        $hasAttemptToken = $hasUploadFiles && Schema::hasColumn('upload_files', 'attempt_token');
        $hasLastProgressAt = $hasUploadFiles && Schema::hasColumn('upload_files', 'last_progress_at');

        if (! $hasUploadSessions || ! $hasUploadFiles || ! $hasAttemptToken || ! $hasLastProgressAt) {
            $this->error('FAIL: Upload migrations have not been applied.');
            $hasFailure = true;
        } else {
            $this->info('PASS: Upload migrations have run successfully.');
        }

        // 2. Check upload disk writability
        $diskName = config('uploads.disk', 'local');
        $baseDir = config('uploads.directory', 'uploads');
        try {
            $disk = Storage::disk($diskName);
            $probePath = $baseDir.'/.doctor_probe_'.bin2hex(random_bytes(8)).'.tmp';
            $disk->put($probePath, 'health_check');

            if (! $disk->exists($probePath) || $disk->get($probePath) !== 'health_check') {
                throw new \RuntimeException("Failed to read back probe file from disk [{$diskName}].");
            }

            $disk->delete($probePath);
            $this->info("PASS: Upload disk [{$diskName}] is writable.");
        } catch (Throwable $e) {
            $this->error("FAIL: Upload disk [{$diskName}] is not writable: ".$e->getMessage());
            $hasFailure = true;
        }

        // 3. Check driver flags
        $drivers = config('uploads.drivers', []);
        $this->line('Checking driver flags:');
        foreach ($drivers as $tool => $driver) {
            $this->line(" - {$tool}: {$driver}");
            if (! in_array($driver, ['livewire', 'api'], true)) {
                $this->error("FAIL: Invalid driver [{$driver}] configured for tool [{$tool}]. Expected 'livewire' or 'api'.");
                $hasFailure = true;
            }
        }

        // 4. Check for pending jobs older than 60s
        $queueConnection = config('queue.default');
        $queueTable = config("queue.connections.{$queueConnection}.table", 'jobs');

        if (Schema::hasTable($queueTable)) {
            $threshold = now()->subSeconds(60)->timestamp;
            $oldJobs = DB::table($queueTable)
                ->where('available_at', '<=', $threshold)
                ->whereNull('reserved_at')
                ->select('queue', DB::raw('count(*) as count'))
                ->groupBy('queue')
                ->get();

            if ($oldJobs->isNotEmpty()) {
                foreach ($oldJobs as $oldJob) {
                    $this->warn("WARN: Queue [{$oldJob->queue}] has {$oldJob->count} pending job(s) older than 60s.");
                }
            } else {
                $this->info('PASS: No stale pending jobs older than 60s found.');
            }
        }

        // 5. Audit queue routing and worker coverage
        $this->line('Auditing configured queue definitions:');
        $defaultQueue = (string) config('fileprocessor.queues.default_queue', 'default');
        $heavyQueue = (string) config('fileprocessor.queues.heavy_queue', 'heavy');
        $thumbQueue = (string) config('uploads.thumbnails.queue', 'thumbnails');
        $previewQueue = (string) config('uploads.previews.queue', 'thumbnails');

        $configuredQueues = array_unique([$defaultQueue, $heavyQueue, $thumbQueue, $previewQueue]);
        foreach ($configuredQueues as $qName) {
            $this->line(" - Queue: [{$qName}]");
        }

        $workerQueuesEnv = env('WORKER_QUEUES');
        if ($workerQueuesEnv) {
            $activeWorkerQueues = array_map('trim', explode(',', (string) $workerQueuesEnv));
            $missingQueues = array_diff($configuredQueues, $activeWorkerQueues);
            if (! empty($missingQueues)) {
                $this->warn('WARN: Configured queue(s) missing from WORKER_QUEUES: '.implode(', ', $missingQueues));
            } else {
                $this->info('PASS: All configured queues are covered in WORKER_QUEUES.');
            }
        } else {
            $this->line('NOTE: Queue definitions verified (heavy, default, thumbnails). Active process monitoring (Supervisor/Docker/systemd) is required to ensure workers are running.');
        }

        // 6. Check queue worker heartbeat when enabled
        if (config('uploads.heartbeat.enabled', false)) {
            $heartbeatQueues = (array) config('uploads.heartbeat.queues', ['heavy', 'default', 'thumbnails']);
            $staleSeconds = (int) config('uploads.heartbeat.stale_seconds', 180);
            $now = now()->timestamp;

            $this->line('Checking queue worker heartbeats:');
            foreach ($heartbeatQueues as $qName) {
                $lastHeartbeat = Cache::get("queue_heartbeat:{$qName}");
                if ($lastHeartbeat === null) {
                    $this->warn("WARN: Queue [{$qName}] heartbeat is missing.");
                } else {
                    $age = $now - (int) $lastHeartbeat;
                    if ($age > $staleSeconds) {
                        $this->warn("WARN: Queue [{$qName}] heartbeat is older than {$staleSeconds}s (last seen {$age}s ago).");
                    } else {
                        $this->info("PASS: Queue [{$qName}] heartbeat is active ({$age}s ago).");
                    }
                }
            }
        }

        if ($hasFailure) {
            $this->error('Upload doctor checks failed.');

            return Command::FAILURE;
        }

        $this->info('All upload health checks passed.');

        return Command::SUCCESS;
    }
}
