<?php

namespace Tests\Feature;

use App\Jobs\ProcessFileJob;
use App\Livewire\Tools\CompressImageComponent;
use App\Models\UploadFile;
use App\Models\UploadSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class CompressImagePixelSafetyTest extends TestCase
{
    use RefreshDatabase;

    private string $disk;

    protected function setUp(): void
    {
        parent::setUp();

        $this->disk = config('uploads.disk', 'local');
        Storage::fake($this->disk);
        Storage::fake(config('fileprocessor.storage.disk', 'local'));
    }

    public function test_image_at_the_50_megapixel_limit_is_accepted(): void
    {
        Queue::fake();

        [$session, $file] = $this->createUpload(10_000, 5_000);

        Livewire::test(CompressImageComponent::class)
            ->call('commitApiUpload', $session->id, [$file->client_file_id])
            ->assertSet('jobStatus', 'processing')
            ->assertHasNoErrors();

        Queue::assertPushed(ProcessFileJob::class);
    }

    public function test_image_over_the_50_megapixel_limit_is_rejected_before_dispatch(): void
    {
        Queue::fake();

        [$session, $file] = $this->createUpload(10_001, 5_000);

        Livewire::test(CompressImageComponent::class)
            ->call('commitApiUpload', $session->id, [$file->client_file_id])
            ->assertHasErrors(['files']);

        Queue::assertNotPushed(ProcessFileJob::class);
        $this->assertSame(UploadSession::STATUS_OPEN, $session->fresh()->status);
    }

    public function test_unreadable_image_dimensions_are_rejected_before_dispatch(): void
    {
        Queue::fake();

        [$session, $file] = $this->createUpload(0, 0, 'not an image');

        Livewire::test(CompressImageComponent::class)
            ->call('commitApiUpload', $session->id, [$file->client_file_id])
            ->assertHasErrors(['files']);

        Queue::assertNotPushed(ProcessFileJob::class);
        $this->assertSame(UploadSession::STATUS_OPEN, $session->fresh()->status);
    }

    /** @return array{UploadSession, UploadFile} */
    private function createUpload(int $width, int $height, ?string $contents = null): array
    {
        if (! session()->isStarted()) {
            session()->start();
        }

        $guestKey = hash('sha256', (string) session()->getId());
        $session = UploadSession::create([
            'guest_key' => $guestKey,
            'tool' => 'compress_image',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 1,
            'max_total_bytes' => 25 * 1024 * 1024,
            'max_file_bytes' => 25 * 1024 * 1024,
            'expires_at' => now()->addMinutes(60),
        ]);

        $contents ??= $this->pngHeader($width, $height);
        $storagePath = config('uploads.directory', 'uploads').'/'.$session->id.'/image.bin';
        Storage::disk($this->disk)->put($storagePath, $contents);

        $file = UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'pixel-safety-image',
            'original_name' => 'image.png',
            'status' => UploadFile::STATUS_STORED,
            'stored_size' => strlen($contents),
            'detected_mime' => 'image/png',
            'storage_path' => $storagePath,
        ]);

        return [$session, $file];
    }

    private function pngHeader(int $width, int $height): string
    {
        return "\x89PNG\r\n\x1a\n"
            .pack('N', 13)
            .'IHDR'
            .pack('N2', $width, $height)
            .chr(8).chr(2).chr(0).chr(0).chr(0)
            .pack('N', 0);
    }
}
