<?php

namespace Tests\Feature;

use App\Models\UploadFile;
use App\Models\UploadSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UploadDevHarnessTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        parent::tearDown();
    }

    public function test_dev_harness_routes_are_not_accessible_when_harness_disabled(): void
    {
        config(['uploads.harness_enabled' => false]);

        $this->get('/dev/upload-harness')->assertStatus(404);
        $this->get('/dev/upload-harness/harness.js')->assertStatus(404);
        $this->get('/dev/upload-harness/upload-queue.js')->assertStatus(404);
        $this->get('/dev/upload-harness/state/dummy-id')->assertStatus(404);
        $this->post('/dev/upload-harness/expire/dummy-id')->assertStatus(404);
    }

    public function test_dev_harness_routes_are_not_accessible_in_production_environment(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        config(['uploads.harness_enabled' => true]);

        // Re-load routes to re-evaluate environment condition
        require base_path('routes/web.php');

        $this->get('/dev/upload-harness')->assertStatus(404);
        $this->get('/dev/upload-harness/state/dummy-id')->assertStatus(404);
        $this->post('/dev/upload-harness/expire/dummy-id')->assertStatus(404);
    }

    public function test_dev_harness_routes_work_when_enabled_in_local_environment(): void
    {
        $this->app->detectEnvironment(fn () => 'local');
        config(['uploads.harness_enabled' => true]);

        // Re-load routes to register the gated group
        require base_path('routes/web.php');

        // 1. GET harness HTML page
        $resHtml = $this->get('/dev/upload-harness');
        $resHtml->assertStatus(200);
        $resHtml->assertSee('Upload Queue Dev Harness');

        // 2. GET JS assets
        $resHarnessJs = $this->get('/dev/upload-harness/harness.js');
        $resHarnessJs->assertStatus(200);
        $resHarnessJs->assertHeader('Content-Type', 'application/javascript');

        $resQueueJs = $this->get('/dev/upload-harness/upload-queue.js');
        $resQueueJs->assertStatus(200);
        $resQueueJs->assertHeader('Content-Type', 'application/javascript');

        // 3. Create test session and files
        $session = UploadSession::create([
            'tool' => 'heic_to_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 26214400,
            'expires_at' => now()->addHours(2),
            'owner_hash' => 'test-owner-hash',
        ]);

        $file = UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'client-harness-file-1',
            'original_name' => 'photo.heic',
            'declared_size' => 2048,
            'status' => UploadFile::STATUS_STORED,
            'stored_size' => 2048,
            'thumb_status' => 'ready',
        ]);

        // 4. GET state endpoint
        $resState = $this->get("/dev/upload-harness/state/{$session->id}");
        $resState->assertStatus(200);
        $resState->assertJson([
            'session' => [
                'id' => $session->id,
                'status' => 'open',
                'tool' => 'heic_to_pdf',
            ],
            'files' => [
                [
                    'client_file_id' => 'client-harness-file-1',
                    'original_name' => 'photo.heic',
                    'status' => 'stored',
                    'thumb_status' => 'ready',
                ],
            ],
            'disk' => [
                'part_files' => [],
                'bin_files' => [],
                'thumbnail_files' => [],
                'orphans' => [],
            ],
        ]);

        // 5. POST expire endpoint
        $resExpire = $this->post("/dev/upload-harness/expire/{$session->id}");
        $resExpire->assertStatus(200)->assertJson(['success' => true]);

        $this->assertTrue($session->fresh()->isExpired());
    }
}
