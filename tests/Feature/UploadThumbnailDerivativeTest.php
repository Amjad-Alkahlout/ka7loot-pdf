<?php

namespace Tests\Feature;

use App\Jobs\GenerateUploadThumbnailJob;
use App\Models\UploadFile;
use App\Models\UploadSession;
use App\Services\Image\HeicConverterService;
use App\Services\Pdf\PdfThumbnailService;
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
        $profile = config("uploads.profiles.{$tool}");

        return UploadSession::create([
            'guest_key' => hash('sha256', $this->guestSessionId),
            'tool' => $tool,
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => $profile['max_files'],
            'max_total_bytes' => $profile['max_total_bytes'],
            'max_file_bytes' => $profile['max_file_bytes'],
            'expires_at' => now()->addMinutes(60),
        ]);
    }

    protected function guestCall(string $method, string $uri, array $parameters = [], array $server = [])
    {
        $cookies = [config('session.cookie') => $this->guestCookie()];

        if (in_array(strtoupper($method), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            $csrf = $this->call('GET', '/csrf-token', [], $cookies, [], ['HTTP_ACCEPT' => 'application/json']);
            $server['HTTP_X_CSRF_TOKEN'] = $csrf->json('token');
        }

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

        $service = new UploadThumbnailService($mockConverter, $this->createMock(PdfThumbnailService::class));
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

    public function test_jpeg_and_png_uploads_generate_shared_derivatives_without_heic_conversion(): void
    {
        $session = $this->createGuestSession('jpg_to_pdf');
        $baseDir = config('uploads.directory', 'uploads');
        $disk = Storage::disk($this->disk);
        $mockConverter = $this->createMock(HeicConverterService::class);
        $mockConverter->expects($this->never())->method('convertToJpeg');
        $service = new UploadThumbnailService($mockConverter, $this->createMock(PdfThumbnailService::class));
        $this->app->instance(UploadThumbnailService::class, $service);

        $cases = [
            ['id' => 'jpg-preview-1', 'name' => 'photo.jpg', 'mime' => 'image/jpeg', 'encoder' => 'jpeg'],
            ['id' => 'png-preview-1', 'name' => 'photo.png', 'mime' => 'image/png', 'encoder' => 'png'],
        ];
        if (function_exists('imagewebp')) {
            $cases[] = ['id' => 'webp-preview-1', 'name' => 'photo.webp', 'mime' => 'image/webp', 'encoder' => 'webp'];
        }

        foreach ($cases as $case) {
            $sourcePath = "{$baseDir}/{$session->id}/{$case['id']}.bin";
            $tempPath = tempnam(sys_get_temp_dir(), 'upload-preview-');
            $image = imagecreatetruecolor(640, 480);
            $write = match ($case['encoder']) {
                'png' => imagepng($image, $tempPath),
                'webp' => imagewebp($image, $tempPath, 85),
                default => imagejpeg($image, $tempPath, 90),
            };
            imagedestroy($image);
            $this->assertTrue($write);
            $originalBytes = file_get_contents($tempPath);
            @unlink($tempPath);
            $disk->put($sourcePath, $originalBytes);

            $file = UploadFile::create([
                'id' => $case['id'],
                'upload_session_id' => $session->id,
                'client_file_id' => $case['id'].'-client',
                'original_name' => $case['name'],
                'declared_size' => strlen($originalBytes),
                'stored_size' => strlen($originalBytes),
                'detected_mime' => $case['mime'],
                'status' => UploadFile::STATUS_STORED,
                'thumb_status' => UploadFile::THUMB_PENDING,
                'storage_path' => $sourcePath,
            ]);

            (new GenerateUploadThumbnailJob($file->id))->handle($service);

            $disk->assertExists("{$baseDir}/{$session->id}/{$case['id']}.thumb.jpg");
            $disk->assertExists("{$baseDir}/{$session->id}/{$case['id']}.preview.jpg");
            $this->assertSame(UploadFile::THUMB_READY, $file->refresh()->thumb_status);
            $this->assertSame($originalBytes, $disk->get($sourcePath));

            $manifest = $this->guestCall('GET', "/uploads/sessions/{$session->id}");
            $manifest->assertStatus(200);
            $this->assertTrue($manifest->json('limits.previews_enabled'));
            $fileManifest = collect($manifest->json('files'))->firstWhere('id', $file->id);
            $this->assertNotNull($fileManifest);
            $this->assertNotNull($fileManifest['preview_url']);

            $this->guestCall('GET', "/uploads/sessions/{$session->id}/files/{$case['id']}-client/preview")
                ->assertStatus(200)
                ->assertHeader('Content-Type', 'image/jpeg');
            $this->guestCall('GET', "/uploads/sessions/{$session->id}/files/{$case['id']}-client/thumbnail")
                ->assertStatus(200)
                ->assertHeader('Content-Type', 'image/jpeg');
        }
    }

    public function test_transparent_png_and_webp_pixels_are_composited_onto_white_jpeg_derivatives(): void
    {
        $session = $this->createGuestSession('jpg_to_pdf');
        $baseDir = config('uploads.directory', 'uploads');
        $disk = Storage::disk($this->disk);
        $service = new UploadThumbnailService(
            $this->createMock(HeicConverterService::class),
            $this->createMock(PdfThumbnailService::class),
        );
        $cases = [
            ['id' => 'transparent-png-01', 'name' => 'transparent.png', 'mime' => 'image/png', 'encoder' => 'png'],
        ];
        if (function_exists('imagewebp')) {
            $cases[] = ['id' => 'transparent-webp-01', 'name' => 'transparent.webp', 'mime' => 'image/webp', 'encoder' => 'webp'];
        }

        foreach ($cases as $case) {
            $tempPath = tempnam(sys_get_temp_dir(), 'transparent-upload-');
            $source = imagecreatetruecolor(64, 64);
            imagealphablending($source, false);
            imagesavealpha($source, true);
            imagefill($source, 0, 0, imagecolorallocatealpha($source, 0, 0, 0, 127));
            imagefilledrectangle($source, 32, 32, 63, 63, imagecolorallocatealpha($source, 255, 0, 0, 0));
            $written = $case['encoder'] === 'png'
                ? imagepng($source, $tempPath)
                : imagewebp($source, $tempPath, 100);
            imagedestroy($source);
            $this->assertTrue($written);

            $originalBytes = file_get_contents($tempPath);
            $sourceInfo = getimagesize($tempPath);
            $this->assertSame($case['mime'], $sourceInfo['mime'] ?? null);
            @unlink($tempPath);

            $sourcePath = "{$baseDir}/{$session->id}/{$case['id']}.bin";
            $disk->put($sourcePath, $originalBytes);
            $file = UploadFile::create([
                'id' => $case['id'],
                'upload_session_id' => $session->id,
                'client_file_id' => $case['id'].'-client',
                'original_name' => $case['name'],
                'declared_size' => strlen($originalBytes),
                'stored_size' => strlen($originalBytes),
                'detected_mime' => $case['mime'],
                'status' => UploadFile::STATUS_STORED,
                'thumb_status' => UploadFile::THUMB_PENDING,
                'storage_path' => $sourcePath,
            ]);

            (new GenerateUploadThumbnailJob($file->id))->handle($service);

            foreach (["{$case['id']}.thumb.jpg", "{$case['id']}.preview.jpg"] as $derivativeName) {
                $derivative = imagecreatefromjpeg($disk->path("{$baseDir}/{$session->id}/{$derivativeName}"));
                $white = imagecolorat($derivative, 8, 8);
                $whiteRgb = [(($white >> 16) & 0xff), (($white >> 8) & 0xff), ($white & 0xff)];
                $this->assertGreaterThanOrEqual(235, min($whiteRgb), "Transparent pixels in {$derivativeName} should composite to white.");

                $red = imagecolorat($derivative, 48, 48);
                $this->assertGreaterThan(210, ($red >> 16) & 0xff, "Opaque red pixels in {$derivativeName} should remain visible.");
                $this->assertLessThan(50, ($red >> 8) & 0xff);
                $this->assertLessThan(50, $red & 0xff);
                imagedestroy($derivative);
            }

            $this->assertSame($originalBytes, $disk->get($sourcePath), 'Preview generation must not alter the original upload.');
        }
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

    public function test_pdf_job_generates_first_page_preview_and_thumbnail_without_decoding_as_heic(): void
    {
        $session = $this->createGuestSession('merge_pdf');
        $fileId = 'file-pdf-01';
        $baseDir = config('uploads.directory', 'uploads');
        $sourcePath = "{$baseDir}/{$session->id}/{$fileId}.bin";
        Storage::disk($this->disk)->put($sourcePath, '%PDF-1.7 test');

        $uploadFile = UploadFile::create([
            'id' => $fileId,
            'upload_session_id' => $session->id,
            'client_file_id' => 'client-pdf-01',
            'original_name' => 'document.pdf',
            'declared_size' => 100,
            'stored_size' => 100,
            'detected_mime' => 'application/pdf',
            'status' => UploadFile::STATUS_STORED,
            'thumb_status' => UploadFile::THUMB_PENDING,
            'storage_path' => $sourcePath,
        ]);

        $pdfThumbnail = $this->createMock(PdfThumbnailService::class);
        $pdfThumbnail->expects($this->exactly(2))
            ->method('renderPageToFile')
            ->willReturnCallback(function (string $source, string $output): bool {
                $image = imagecreatetruecolor(640, 480);
                imagejpeg($image, $output, 85);
                imagedestroy($image);

                return true;
            });

        $service = new UploadThumbnailService(
            $this->createMock(HeicConverterService::class),
            $pdfThumbnail,
        );
        $job = new GenerateUploadThumbnailJob($uploadFile->id);
        $job->handle($service);

        $disk = Storage::disk($this->disk);
        $disk->assertExists("{$baseDir}/{$session->id}/{$fileId}.thumb.jpg");
        $disk->assertExists("{$baseDir}/{$session->id}/{$fileId}.preview.jpg");
        $this->assertSame(UploadFile::THUMB_READY, $uploadFile->refresh()->thumb_status);
    }

    public function test_real_pdf_job_creates_browser_displayable_jpeg_derivatives(): void
    {
        $session = $this->createGuestSession('merge_pdf');
        $fileId = 'file-pdf-real-01';
        $baseDir = config('uploads.directory', 'uploads');
        $sourcePath = "{$baseDir}/{$session->id}/{$fileId}.bin";
        $disk = Storage::disk($this->disk);
        $disk->put($sourcePath, file_get_contents(base_path('tests/Fixtures/merge_doc_a.pdf')));

        $uploadFile = UploadFile::create([
            'id' => $fileId,
            'upload_session_id' => $session->id,
            'client_file_id' => 'client-pdf-real-01',
            'original_name' => 'document.pdf',
            'declared_size' => $disk->size($sourcePath),
            'stored_size' => $disk->size($sourcePath),
            'detected_mime' => 'application/pdf',
            'status' => UploadFile::STATUS_STORED,
            'thumb_status' => UploadFile::THUMB_PENDING,
            'storage_path' => $sourcePath,
        ]);

        (new GenerateUploadThumbnailJob($uploadFile->id))->handle($this->app->make(UploadThumbnailService::class));

        $this->assertSame(UploadFile::THUMB_READY, $uploadFile->refresh()->thumb_status);

        foreach (["{$fileId}.thumb.jpg", "{$fileId}.preview.jpg"] as $derivative) {
            $path = "{$baseDir}/{$session->id}/{$derivative}";
            $disk->assertExists($path);
            $imageInfo = getimagesize($disk->path($path));
            $this->assertNotFalse($imageInfo);
            $this->assertSame(IMAGETYPE_JPEG, $imageInfo[2]);
            $this->assertGreaterThan(0, $imageInfo[0]);
            $this->assertGreaterThan(0, $imageInfo[1]);
        }
    }

    public function test_container_injects_pdf_thumbnail_service_into_upload_thumbnail_service(): void
    {
        $service = $this->app->make(UploadThumbnailService::class);
        $pdfThumbnailProperty = new \ReflectionProperty($service, 'pdfThumbnail');

        $this->assertInstanceOf(PdfThumbnailService::class, $pdfThumbnailProperty->getValue($service));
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

    public function test_compress_pdf_session_dispatches_and_generates_derivatives(): void
    {
        $session = $this->createGuestSession('compress_pdf');
        $fileId = 'file-comp-01';
        $baseDir = config('uploads.directory', 'uploads');
        $sourcePath = "{$baseDir}/{$session->id}/{$fileId}.bin";
        Storage::disk($this->disk)->put($sourcePath, '%PDF-1.4 test');

        $uploadFile = UploadFile::create([
            'id' => $fileId,
            'upload_session_id' => $session->id,
            'client_file_id' => 'client-comp-01',
            'original_name' => 'document.pdf',
            'declared_size' => 100,
            'stored_size' => 100,
            'detected_mime' => 'application/pdf',
            'status' => UploadFile::STATUS_STORED,
            'thumb_status' => UploadFile::THUMB_PENDING,
            'storage_path' => $sourcePath,
        ]);

        $pdfThumbnail = $this->createMock(PdfThumbnailService::class);
        $pdfThumbnail->expects($this->exactly(2))
            ->method('renderPageToFile')
            ->willReturnCallback(function (string $source, string $output): bool {
                $image = imagecreatetruecolor(300, 400);
                imagejpeg($image, $output, 85);
                imagedestroy($image);

                return true;
            });

        $service = new UploadThumbnailService(
            $this->createMock(HeicConverterService::class),
            $pdfThumbnail,
        );
        $this->app->instance(UploadThumbnailService::class, $service);

        $job = new GenerateUploadThumbnailJob($uploadFile->id);
        $this->assertEquals('thumbnails', $job->queue);

        $job->handle($service);

        $thumbPath = "{$baseDir}/{$session->id}/{$fileId}.thumb.jpg";
        $previewPath = "{$baseDir}/{$session->id}/{$fileId}.preview.jpg";

        Storage::disk($this->disk)->assertExists($thumbPath);
        Storage::disk($this->disk)->assertExists($previewPath);

        $uploadFile->refresh();
        $this->assertEquals(UploadFile::THUMB_READY, $uploadFile->thumb_status);

        // Verify manifest exposes URLs
        $manifestRes = $this->guestCall('GET', "/uploads/sessions/{$session->id}");
        $manifestRes->assertStatus(200);
        $fileManifest = $manifestRes->json('files.0');
        $this->assertEquals(UploadFile::THUMB_READY, $fileManifest['thumb_status']);
        $this->assertNotNull($fileManifest['thumb_url']);
        $this->assertNotNull($fileManifest['preview_url']);
    }

    public function test_corrupted_heic_marks_thumb_status_failed_without_breaking_upload(): void
    {
        $session = $this->createGuestSession('heic_to_pdf');
        $fileId = 'file-corrupt-01';

        $disk = Storage::disk($this->disk);
        $baseDir = config('uploads.directory', 'uploads');
        $sourcePath = "{$baseDir}/{$session->id}/{$fileId}.bin";
        $disk->put($sourcePath, 'corrupted-binary-heic-data');

        $uploadFile = UploadFile::create([
            'id' => $fileId,
            'upload_session_id' => $session->id,
            'client_file_id' => 'client-corrupt-01',
            'original_name' => 'corrupt.heic',
            'declared_size' => 100,
            'stored_size' => 100,
            'detected_mime' => 'image/heic',
            'status' => UploadFile::STATUS_STORED,
            'thumb_status' => UploadFile::THUMB_PENDING,
            'storage_path' => $sourcePath,
        ]);

        $mockConverter = $this->createMock(HeicConverterService::class);
        $mockConverter->expects($this->once())
            ->method('convertToJpeg')
            ->willThrowException(new \RuntimeException('HEIC decode failed: corrupt box header'));

        $service = new UploadThumbnailService($mockConverter, $this->createMock(PdfThumbnailService::class));
        $this->app->instance(UploadThumbnailService::class, $service);

        $job = new GenerateUploadThumbnailJob($uploadFile->id);
        $job->handle($service);

        $uploadFile->refresh();
        $this->assertEquals(UploadFile::THUMB_FAILED, $uploadFile->thumb_status);
        $this->assertEquals('thumbnail_generation_failed', $uploadFile->error_code);

        // Preview endpoint gracefully returns 404 preview_not_ready instead of 500
        $previewRes = $this->guestCall('GET', "/uploads/sessions/{$session->id}/files/client-corrupt-01/preview");
        $previewRes->assertStatus(404);
        $this->assertEquals('preview_not_ready', $previewRes->json('error_code'));
    }

    public function test_repeated_preview_requests_use_cached_derivatives_without_redecoding(): void
    {
        $session = $this->createGuestSession('heic_to_pdf');
        $fileId = 'file-cached-01';

        $disk = Storage::disk($this->disk);
        $baseDir = config('uploads.directory', 'uploads');
        $sourcePath = "{$baseDir}/{$session->id}/{$fileId}.bin";
        $thumbPath = "{$baseDir}/{$session->id}/{$fileId}.thumb.jpg";
        $previewPath = "{$baseDir}/{$session->id}/{$fileId}.preview.jpg";

        $disk->put($sourcePath, 'sample-heic-bytes');
        $disk->put($thumbPath, 'cached-thumb-data');
        $disk->put($previewPath, 'cached-preview-data');

        UploadFile::create([
            'id' => $fileId,
            'upload_session_id' => $session->id,
            'client_file_id' => 'client-cached-01',
            'original_name' => 'photo.heic',
            'declared_size' => 100,
            'stored_size' => 100,
            'detected_mime' => 'image/heic',
            'status' => UploadFile::STATUS_STORED,
            'thumb_status' => UploadFile::THUMB_READY,
            'storage_path' => $sourcePath,
        ]);

        $mockConverter = $this->createMock(HeicConverterService::class);
        $mockConverter->expects($this->never())->method('convertToJpeg');
        $this->app->instance(HeicConverterService::class, $mockConverter);

        for ($i = 0; $i < 3; $i++) {
            $res = $this->guestCall('GET', "/uploads/sessions/{$session->id}/files/client-cached-01/preview");
            $res->assertStatus(200);
            $this->assertEquals('image/jpeg', $res->headers->get('Content-Type'));
            $this->assertStringContainsString('max-age=3600', (string) $res->headers->get('Cache-Control'));
        }
    }

    public function test_preview_authorization_prevents_foreign_session_access(): void
    {
        $sessionA = $this->createGuestSession('heic_to_pdf');
        $fileId = 'file-auth-01';

        $disk = Storage::disk($this->disk);
        $baseDir = config('uploads.directory', 'uploads');
        $previewPath = "{$baseDir}/{$sessionA->id}/{$fileId}.preview.jpg";
        $disk->put($previewPath, 'jpeg-bytes');

        UploadFile::create([
            'id' => $fileId,
            'upload_session_id' => $sessionA->id,
            'client_file_id' => 'client-auth-01',
            'original_name' => 'secret.heic',
            'declared_size' => 100,
            'stored_size' => 100,
            'detected_mime' => 'image/heic',
            'status' => UploadFile::STATUS_STORED,
            'thumb_status' => UploadFile::THUMB_READY,
            'storage_path' => "{$baseDir}/{$sessionA->id}/{$fileId}.bin",
        ]);

        // Attacker with different guest session cookie
        $attackerPrefix = CookieValuePrefix::create(config('session.cookie'), app('encrypter')->getKey());
        $attackerCookie = encrypt($attackerPrefix . 'attacker-guest-session-id-999', false);

        $res = $this->call(
            'GET',
            "/uploads/sessions/{$sessionA->id}/files/client-auth-01/preview",
            [],
            [config('session.cookie') => $attackerCookie]
        );

        $res->assertStatus(404);
        $this->assertEquals('session_not_found', $res->json('error_code'));
    }

    public function test_heic_preview_generation_preserves_original_file_intact(): void
    {
        $session = $this->createGuestSession('heic_to_pdf');
        $fileId = 'file-immut-01';

        $disk = Storage::disk($this->disk);
        $baseDir = config('uploads.directory', 'uploads');
        $sourcePath = "{$baseDir}/{$session->id}/{$fileId}.bin";
        $originalPayload = 'original-heic-immutable-content-12345';
        $disk->put($sourcePath, $originalPayload);
        $initialHash = hash('sha256', $originalPayload);

        $uploadFile = UploadFile::create([
            'id' => $fileId,
            'upload_session_id' => $session->id,
            'client_file_id' => 'client-immut-01',
            'original_name' => 'photo.heic',
            'declared_size' => strlen($originalPayload),
            'stored_size' => strlen($originalPayload),
            'detected_mime' => 'image/heic',
            'status' => UploadFile::STATUS_STORED,
            'thumb_status' => UploadFile::THUMB_PENDING,
            'storage_path' => $sourcePath,
        ]);

        $mockConverter = $this->createMock(HeicConverterService::class);
        $mockConverter->expects($this->once())
            ->method('convertToJpeg')
            ->willReturnCallback(function (string $input, string $output, int $quality) use ($originalPayload) {
                // Ensure input passed to converter has the exact original payload
                $this->assertEquals($originalPayload, file_get_contents($input));
                $img = imagecreatetruecolor(800, 600);
                imagejpeg($img, $output, $quality);
                imagedestroy($img);

                return ['output_path' => $output, 'size_bytes' => (int) filesize($output)];
            });

        $service = new UploadThumbnailService($mockConverter, $this->createMock(PdfThumbnailService::class));
        $service->generateThumbnail($uploadFile);

        // Verify the original source file on disk was not modified in any way
        $this->assertEquals($originalPayload, $disk->get($sourcePath));
        $this->assertEquals($initialHash, hash('sha256', $disk->get($sourcePath)));
    }

    public function test_heif_mime_variants_and_extensions_supported(): void
    {
        $variants = [
            ['mime' => 'image/heif', 'ext' => 'photo.heif'],
            ['mime' => 'image/heic-sequence', 'ext' => 'burst.heic'],
            ['mime' => 'image/heif-sequence', 'ext' => 'burst.heif'],
        ];

        foreach ($variants as $idx => $v) {
            $session = $this->createGuestSession('heic_to_pdf');
            $fileId = "file-variant-{$idx}";
            $baseDir = config('uploads.directory', 'uploads');
            $sourcePath = "{$baseDir}/{$session->id}/{$fileId}.bin";
            Storage::disk($this->disk)->put($sourcePath, "variant-payload-{$idx}");

            $uploadFile = UploadFile::create([
                'id' => $fileId,
                'upload_session_id' => $session->id,
                'client_file_id' => "client-var-{$idx}",
                'original_name' => $v['ext'],
                'declared_size' => 100,
                'stored_size' => 100,
                'detected_mime' => $v['mime'],
                'status' => UploadFile::STATUS_STORED,
                'thumb_status' => UploadFile::THUMB_PENDING,
                'storage_path' => $sourcePath,
            ]);

            $mockConverter = $this->createMock(HeicConverterService::class);
            $mockConverter->expects($this->once())
                ->method('convertToJpeg')
                ->willReturnCallback(function (string $input, string $output, int $quality) {
                    $img = imagecreatetruecolor(400, 300);
                    imagejpeg($img, $output, $quality);
                    imagedestroy($img);

                    return ['output_path' => $output, 'size_bytes' => (int) filesize($output)];
                });

            $service = new UploadThumbnailService($mockConverter, $this->createMock(PdfThumbnailService::class));
            $derivatives = $service->generateThumbnail($uploadFile);

            $this->assertArrayHasKey('thumb', $derivatives);
            $this->assertArrayHasKey('preview', $derivatives);
        }
    }
}
