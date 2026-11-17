<?php

use App\Jobs\QueueHeartbeatJob;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('app:cleanup-expired')->everyFifteenMinutes();
Schedule::command('app:cleanup-uploads')->everyFifteenMinutes()->onOneServer();

if (config('uploads.heartbeat.enabled', false)) {
    foreach (config('uploads.heartbeat.queues', ['heavy', 'default', 'thumbnails']) as $queue) {
        Schedule::job(new QueueHeartbeatJob($queue))->everyMinute();
    }
}
