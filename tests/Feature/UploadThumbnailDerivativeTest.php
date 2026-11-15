<?php

namespace Tests\Feature;

use App\Jobs\GenerateUploadThumbnailJob;
use App\Models\UploadFile;
use App\Models\UploadSession;
use App\Services\Image\HeicConverterService;
use App\Services\Upload\UploadThumbnailService;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class UploadThumbnailDerivativeTest extends TestCase
{
    use RefreshDatabase;

    protected string $disk = 'local';

    protected string $guestSessionId = 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2';

    protected function setUp(): void
    {
        parent::setUp();
        $this->disk = config('uploads.disk', 'local');
        Storage::fake($this->disk);
    }

    protected function guestCookie(): string
    {
        $prefix = CookieValuePrefix::create(config('session.cookie'), app('encrypter')->getKey());

        return encrypt($prefix.$this->guestSessionId, false);
    }

    protected function createGuestSession(string $tool = 'heic_to_pdf'): UploadSession
    {
        $res = $this->call('POST', '/uploads/sessions', ['tool' => $tool], [config('session.cookie') => $this->guestCookie()], [], ['HTTP_ACCEPT' => 'application/json']);

        return UploadSession::findOrFail($res->json('id'));
    }

    protected function guestCall(string $method, string $uri, array $parameters = [], array $server = [])
    {
        $cookies = [config('session.cookie') => $this->guestCookie()];

        return $this->call($method, $uri, $parameters, $cookies, [], $server);
    }

    public function test_single_job_generates_two_derivatives_from_one_decode(): void
    {
        $session = $this->createGuestSession('heic_to_pdf');
        $fileId = 'file-test-01';

        $disk = Storage::disk($this->disk);
        $baseDir = config('uploads.directory', 'uploads');
        $sourcePath = "{$baseDir}/{$session->id}/{$fileId}.bin";
        $disk->put($sourcePath, 'fake-heic-bytes');

        $uploadFile = UploadFile::create([
            'id' => $fileId,
            'upload_session_id' => $session->id,
            'client_file_id' => 'client-01',
            'original_name' => 'photo.heic',
            'declared_size' => 100,
            'stored_size' => 100,
            'detected_mime' => 'image/heic',
            'status' => UploadFile::STATUS_STORED,
            'thumb_status' => UploadFile::THUMB_PENDING,
            'storage_path' => $sourcePath,
        ]);

        $mockConverter = $this->createMock(HeicConverterService::class);
        // Assert single decode: convertToJpeg called exactly once
        $mockConverter->expects($this->once())
            ->method('convertToJpeg')
            ->willReturnCallback(function (string $input, string $output, int $quality) {
                // High-resolution image: 3840 x 2160
                $img = imagecreatetruecolor(3840, 2160);
                imagejpeg($img, $output, $quality);
                imagedestroy($img);

                return ['output_path' => $output, 'size_bytes' => (int) filesize($output)];
            });

        $service = new UploadThumbnailService($mockConverter);
        $this->app->instance(UploadThumbnailService::class, $service);

        $job = new GenerateUploadThumbnailJob($uploadFile->id);
        $this->assertEquals('thumbnails', $job->queue);

        $job->handle($service);

        $thumbPath = "{$baseDir}/{$session->id}/{$fileId}.thumb.jpg";
        $previewPath = "{$baseDir}/{$session->id}/{$fileId}.preview.jpg";

        $disk->assertExists($thumbPath);
        $disk->assertExists($previewPath);

        // Check small derivative dimensions: long edge <= 320 px
        $thumbImg = imagecreatefromjpeg($disk->path($thumbPath));
        $this->assertLessThanOrEqual(320, max(imagesx($thumbImg), imagesy($thumbImg)));
        $this->assertEquals(320, max(imagesx($thumbImg), imagesy($thumbImg)));
        imagedestroy($thumbImg);

        // Check medium derivative dimensions: long edge <= 1600 px
        $previewImg = imagecreatefromjpeg($disk->path($previewPath));
        $this->assertLessThanOrEqual(1600, max(imagesx($previewImg), imagesy($previewImg)));
        $this->assertEquals(1600, max(imagesx($previewImg), imagesy($previewImg)));
        imagedestroy($previewImg);

        $uploadFile->refresh();
        $this->assertEquals(UploadFile::THUMB_READY, $uploadFile->thumb_status);
    }

    public function test_existing_routes_and_manifest_fields_work_with_both_derivatives(): void
    {
        $session = $this->createGuestSession('heic_to_pdf');
        $fileId = 'file-test-02';

        $disk = Storage::disk($this->disk);
        $baseDir = config('uploads.directory', 'uploads');
        $sourcePath = "{$baseDir}/{$session->id}/{$fileId}.bin";
        $thumbPath = "{$baseDir}/{$session->id}/{$fileId}.thumb.jpg";
        $previewPath = "{$baseDir}/{$session->id}/{$fileId}.preview.jpg";

        $disk->put($sourcePath, 'fake-heic');
        $disk->put($thumbPath, 'fake-thumb-jpeg');
        $disk->put($previewPath, 'fake-preview-jpeg');

        UploadFile::create([
            'id' => $fileId,
            'upload_session_id' => $session->id,
            'client_file_id' => 'client-02',
            'original_name' => 'photo2.heic',
            'declared_size' => 100,
            'stored_size' => 100,
            'detected_mime' => 'image/heic',
            'status' => UploadFile::STATUS_STORED,
            'thumb_status' => UploadFile::THUMB_READY,
            'storage_path' => $sourcePath,
        ]);

        // 1. Session manifest includes both thumb_url and preview_url
        $manifestRes = $this->guestCall('GET', "/uploads/sessions/{$session->id}");
        $manifestRes->assertStatus(200);
        $fileManifest = $manifestRes->json('files.0');
        $this->assertEquals(UploadFile::THUMB_READY, $fileManifest['thumb_status']);
        $this->assertStringContainsString("/uploads/sessions/{$session->id}/files/client-02/thumbnail", $fileManifest['thumb_url']);
        $this->assertStringContainsString("/uploads/sessions/{$session->id}/files/client-02/preview", $fileManifest['preview_url']);

        // 2. Thumbnail endpoint serves thumbnail file
        $thumbRes = $this->guestCall('GET', "/uploads/sessions/{$session->id}/files/client-02/thumbnail");
        $thumbRes->assertStatus(200);
        $this->assertEquals('image/jpeg', $thumbRes->headers->get('Content-Type'));

        // 3. Preview endpoint serves preview file
        $previewRes = $this->guestCall('GET', "/uploads/sessions/{$session->id}/files/client-02/preview");
        $previewRes->assertStatus(200);
        $this->assertEquals('image/jpeg', $previewRes->headers->get('Content-Type'));
    }

    public function test_per_file_delete_removes_both_derivatives(): void
    {
        $session = $this->createGuestSession('heic_to_pdf');
        $fileId = 'file-test-03';

        $disk = Storage::disk($this->disk);
        $baseDir = config('uploads.directory', 'uploads');
        $partPath = "{$baseDir}/{$session->id}/{$fileId}.part";
        $binPath = "{$baseDir}/{$session->id}/{$fileId}.bin";
        $thumbPath = "{$baseDir}/{$session->id}/{$fileId}.thumb.jpg";
        $previewPath = "{$baseDir}/{$session->id}/{$fileId}.preview.jpg";

        $disk->put($partPath, 'part-data');
        $disk->put($binPath, 'bin-data');
        $disk->put($thumbPath, 'thumb-data');
        $disk->put($previewPath, 'preview-data');

        UploadFile::create([
            'id' => $fileId,
            'upload_session_id' => $session->id,
            'client_file_id' => 'client-03',
            'original_name' => 'photo3.heic',
            'declared_size' => 100,
            'stored_size' => 100,
            'detected_mime' => 'image/heic',
            'status' => UploadFile::STATUS_STORED,
            'thumb_status' => UploadFile::THUMB_READY,
            'storage_path' => $binPath,
        ]);

        $deleteRes = $this->guestCall('DELETE', "/uploads/sessions/{$session->id}/files/client-03");
        $deleteRes->assertStatus(204);

        $disk->assertMissing($partPath);
        $disk->assertMissing($binPath);
        $disk->assertMissing($thumbPath);
        $disk->assertMissing($previewPath);
        $this->assertDatabaseMissing('upload_files', ['id' => $fileId]);
    }

    public function test_session_delete_removes_all_derivatives(): void
    {
        $session = $this->createGuestSession('heic_to_pdf');
        $fileId = 'file-test-04';

        $disk = Storage::disk($this->disk);
        $baseDir = config('uploads.directory', 'uploads');
        $sessionDir = "{$baseDir}/{$session->id}";
        $binPath = "{$sessionDir}/{$fileId}.bin";
        $thumbPath = "{$sessionDir}/{$fileId}.thumb.jpg";
        $previewPath = "{$sessionDir}/{$fileId}.preview.jpg";

        $disk->put($binPath, 'bin-data');
        $disk->put($thumbPath, 'thumb-data');
        $disk->put($previewPath, 'preview-data');

        UploadFile::create([
            'id' => $fileId,
            'upload_session_id' => $session->id,
            'client_file_id' => 'client-04',
            'original_name' => 'photo4.heic',
            'declared_size' => 100,
            'stored_size' => 100,
            'detected_mime' => 'image/heic',
            'status' => UploadFile::STATUS_STORED,
            'thumb_status' => UploadFile::THUMB_READY,
            'storage_path' => $binPath,
        ]);

        $deleteRes = $this->guestCall('DELETE', "/uploads/sessions/{$session->id}");
        $deleteRes->assertStatus(204);

        $disk->assertMissing($sessionDir);
        $disk->assertMissing($thumbPath);
        $disk->assertMissing($previewPath);
        $this->assertDatabaseMissing('upload_sessions', ['id' => $session->id]);
        $this->assertDatabaseMissing('upload_files', ['upload_session_id' => $session->id]);
    }

    public function test_session_expiry_removes_all_derivatives(): void
    {
        $session = $this->createGuestSession('heic_to_pdf');
        $fileId = 'file-test-05';

        $disk = Storage::disk($this->disk);
        $baseDir = config('uploads.directory', 'uploads');
        $sessionDir = "{$baseDir}/{$session->id}";
        $thumbPath = "{$sessionDir}/{$fileId}.thumb.jpg";
        $previewPath = "{$sessionDir}/{$fileId}.preview.jpg";

        $disk->put($thumbPath, 'thumb-data');
        $disk->put($previewPath, 'preview-data');

        UploadFile::create([
            'id' => $fileId,
            'upload_session_id' => $session->id,
            'client_file_id' => 'client-05',
            'original_name' => 'photo5.heic',
            'declared_size' => 100,
            'stored_size' => 100,
            'detected_mime' => 'image/heic',
            'status' => UploadFile::STATUS_STORED,
            'thumb_status' => UploadFile::THUMB_READY,
            'storage_path' => "{$sessionDir}/{$fileId}.bin",
        ]);

        // Set session to expired
        $session->update([
            'expires_at' => now()->subMinutes(10),
            'status' => UploadSession::STATUS_OPEN,
        ]);

        Artisan::call('app:cleanup-uploads');

        $disk->assertMissing($sessionDir);
        $disk->assertMissing($thumbPath);
        $disk->assertMissing($previewPath);
        $this->assertDatabaseMissing('upload_sessions', ['id' => $session->id]);
    }

    public function test_orphan_scan_removes_orphaned_derivatives(): void
    {
        $disk = Storage::disk($this->disk);
        $baseDir = config('uploads.directory', 'uploads');
        $fakeSessionId = 'orphan-session-99';
        $sessionDir = "{$baseDir}/{$fakeSessionId}";
        $orphanThumb = "{$sessionDir}/orphan-01.thumb.jpg";
        $orphanPreview = "{$sessionDir}/orphan-01.preview.jpg";

        config(['uploads.orphan_grace_minutes' => 5]);
        $disk->put($orphanThumb, 'orphan-thumb-data');
        $disk->put($orphanPreview, 'orphan-preview-data');

        // Touch files to be older than orphan grace minutes
        touch($disk->path($orphanThumb), time() - 3600);
        touch($disk->path($orphanPreview), time() - 3600);

        Artisan::call('app:cleanup-uploads');

        $disk->assertMissing($orphanThumb);
        $disk->assertMissing($orphanPreview);
    }
}
