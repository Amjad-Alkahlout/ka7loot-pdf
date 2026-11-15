<?php

namespace Tests\Feature;

use App\Jobs\GenerateUploadPreviewJob;
use App\Jobs\GenerateUploadThumbnailJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class UploadQueueRoutingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['queue.default' => 'database']);
        config(['queue.connections.database.queue' => 'default']);
    }

    public function test_job_dispatched_without_on_queue_is_stored_on_default_queue(): void
    {
        dispatch(function () {
            // noop
        });

        $job = DB::table('jobs')->latest('id')->first();
        $this->assertNotNull($job);
        $this->assertEquals('default', $job->queue);
    }

    public function test_generate_upload_thumbnail_job_is_stored_on_thumbnails_queue(): void
    {
        GenerateUploadThumbnailJob::dispatch('test-file-id-1');

        $job = DB::table('jobs')->latest('id')->first();
        $this->assertNotNull($job);
        $this->assertEquals('thumbnails', $job->queue);
    }

    public function test_generate_upload_preview_job_is_stored_on_configured_preview_queue(): void
    {
        GenerateUploadPreviewJob::dispatch('test-file-id-2');

        $job = DB::table('jobs')->latest('id')->first();
        $this->assertNotNull($job);
        $this->assertEquals('thumbnails', $job->queue);
    }
}
