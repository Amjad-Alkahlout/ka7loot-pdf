<?php

namespace Tests\Feature;

use App\Actions\File\DispatchFileJobAction;
use App\Enums\JobStatus;
use App\Enums\ToolType;
use App\Jobs\GenerateUploadThumbnailJob;
use App\Jobs\ProcessFileJob;
use App\Models\FileJob;
use App\Models\UploadFile;
use App\Models\UploadSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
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
            'id' => (string) \Illuminate\Support\Str::uuid(),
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

    public function test_uploads_doctor_reports_all_required_queues(): void
    {
        $this->artisan('uploads:doctor')
            ->expectsOutputToContain('Queue: [default]')
            ->expectsOutputToContain('Queue: [heavy]')
            ->expectsOutputToContain('Queue: [thumbnails]')
            ->assertSuccessful();
    }
}
