<?php

namespace Tests\Feature;

use App\Enums\JobStatus;
use App\Enums\ToolType;
use App\Jobs\ProcessFileJob;
use App\Livewire\Tools\CompressImageComponent;
use App\Livewire\Tools\CompressPdfComponent;
use App\Livewire\Tools\SplitPdfComponent;
use App\Models\FileJob;
use App\Models\UploadFile;
use App\Models\UploadSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class RemainingToolsApiComponentTest extends TestCase
{
    use RefreshDatabase;

    protected string $disk = 'local';

    protected function setUp(): void
    {
        parent::setUp();
        $this->disk = config('uploads.disk', 'local');
        Storage::fake($this->disk);
        Storage::fake(config('fileprocessor.storage.disk', 'local'));
    }

    protected function buildSyntheticPdf(): string
    {
        return "%PDF-1.4\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n"
            ."2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n"
            ."3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] >>\nendobj\n"
            ."xref\n0 4\n0000000000 65535 f \n0000000009 00000 n \n0000000058 00000 n \n0000000115 00000 n \n"
            ."trailer\n<< /Size 4 /Root 1 0 R >>\nstartxref\n185\n%%EOF";
    }

    protected function buildSyntheticJpeg(): string
    {
        return "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x01\x00`\x00`\x00\x00\xFF\xDB\x00C\x00\x08\x06\x06\x07\x06\x05\x08\x07\x07\x07\t\t\x08\n\x0C\x14\r\x0C\x0B\x0B\x0C\x19\x12\x13\x0F\x14\x1D\x1A\x1F\x1E\x1D\x1A\x1C\x1C $.' \",#\x1C\x1C(7),01444\x1F'9=82<.342\xFF\xC0\x00\x0B\x08\x00\x01\x00\x01\x01\x01\x11\x00\xFF\xC4\x00\x1F\x00\x00\x01\x05\x01\x01\x01\x01\x01\x01\x00\x00\x00\x00\x00\x00\x00\x00\x01\x02\x03\x04\x05\x06\x07\x08\t\n\x0B\xFF\xDA\x00\x08\x01\x01\x00\x00?\x00\xBF\x00\xFF\xD9";
    }

    public function test_compress_pdf_always_renders_api_view(): void
    {
        Livewire::test(CompressPdfComponent::class)
            ->assertViewIs('livewire.tools.compress-pdf-api');
    }

    public function test_split_pdf_always_renders_api_view(): void
    {
        Livewire::test(SplitPdfComponent::class)
            ->assertViewIs('livewire.tools.split-pdf-api');
    }

    public function test_compress_image_always_renders_api_view(): void
    {
        Livewire::test(CompressImageComponent::class)
            ->assertViewIs('livewire.tools.compress-image-api');
    }

    public function test_commit_api_upload_happy_path_compress_pdf(): void
    {
        Queue::fake();

        if (! session()->isStarted()) {
            session()->start();
        }
        $guestKey = hash('sha256', (string) session()->getId());

        $session = UploadSession::create([
            'guest_key' => $guestKey,
            'tool' => 'compress_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 1,
            'max_total_bytes' => 52428800,
            'max_file_bytes' => 52428800,
            'expires_at' => now()->addMinutes(60),
        ]);

        $pdfContent = $this->buildSyntheticPdf();
        $disk = Storage::disk($this->disk);
        $directory = config('uploads.directory', 'uploads').'/'.$session->id;

        $file = UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'compress-client-1',
            'original_name' => 'doc.pdf',
            'status' => UploadFile::STATUS_STORED,
            'stored_size' => strlen($pdfContent),
            'detected_mime' => 'application/pdf',
            'storage_path' => "{$directory}/doc.bin",
        ]);
        $disk->put("{$directory}/doc.bin", $pdfContent);

        $testable = Livewire::test(CompressPdfComponent::class)
            ->set('compressionMethod', 'preset')
            ->set('level', 'recommended')
            ->call('commitApiUpload', $session->id, ['compress-client-1']);

        $testable->assertSet('jobStatus', 'processing');
        $jobId = $testable->get('fileJobId');
        $this->assertNotNull($jobId);

        $job = FileJob::find($jobId);
        $this->assertSame(ToolType::COMPRESS_PDF, $job->tool_type);
        $this->assertSame(JobStatus::PENDING, $job->status);
        $this->assertSame('recommended', $job->input_metadata['compression_level']);
        Queue::assertPushed(ProcessFileJob::class);
    }

    public function test_commit_api_upload_happy_path_split_pdf(): void
    {
        Queue::fake();

        if (! session()->isStarted()) {
            session()->start();
        }
        $guestKey = hash('sha256', (string) session()->getId());

        $session = UploadSession::create([
            'guest_key' => $guestKey,
            'tool' => 'split_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 1,
            'max_total_bytes' => 52428800,
            'max_file_bytes' => 52428800,
            'expires_at' => now()->addMinutes(60),
        ]);

        $pdfContent = $this->buildSyntheticPdf();
        $disk = Storage::disk($this->disk);
        $directory = config('uploads.directory', 'uploads').'/'.$session->id;

        $file = UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'split-client-1',
            'original_name' => 'book.pdf',
            'status' => UploadFile::STATUS_STORED,
            'stored_size' => strlen($pdfContent),
            'detected_mime' => 'application/pdf',
            'storage_path' => "{$directory}/book.bin",
        ]);
        $disk->put("{$directory}/book.bin", $pdfContent);

        $testable = Livewire::test(SplitPdfComponent::class)
            ->set('mode', 'range')
            ->set('range', '1')
            ->call('commitApiUpload', $session->id, ['split-client-1']);

        $testable->assertSet('jobStatus', 'processing');
        $jobId = $testable->get('fileJobId');
        $this->assertNotNull($jobId);

        $job = FileJob::find($jobId);
        $this->assertSame(ToolType::SPLIT_PDF, $job->tool_type);
        $this->assertSame('range', $job->input_metadata['mode']);
        $this->assertSame('1', $job->input_metadata['range']);
        Queue::assertPushed(ProcessFileJob::class);
    }

    public function test_commit_api_upload_happy_path_compress_image(): void
    {
        Queue::fake();

        if (! session()->isStarted()) {
            session()->start();
        }
        $guestKey = hash('sha256', (string) session()->getId());

        $session = UploadSession::create([
            'guest_key' => $guestKey,
            'tool' => 'compress_image',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 1,
            'max_total_bytes' => 26214400,
            'max_file_bytes' => 26214400,
            'expires_at' => now()->addMinutes(60),
        ]);

        $jpgContent = $this->buildSyntheticJpeg();
        $disk = Storage::disk($this->disk);
        $directory = config('uploads.directory', 'uploads').'/'.$session->id;

        $file = UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'img-client-1',
            'original_name' => 'photo.jpg',
            'status' => UploadFile::STATUS_STORED,
            'stored_size' => strlen($jpgContent),
            'detected_mime' => 'image/jpeg',
            'storage_path' => "{$directory}/photo.bin",
        ]);
        $disk->put("{$directory}/photo.bin", $jpgContent);

        $testable = Livewire::test(CompressImageComponent::class)
            ->set('compressionMethod', 'preset')
            ->set('level', 'extreme')
            ->call('commitApiUpload', $session->id, ['img-client-1']);

        $testable->assertSet('jobStatus', 'processing');
        $jobId = $testable->get('fileJobId');
        $this->assertNotNull($jobId);

        $job = FileJob::find($jobId);
        $this->assertSame(ToolType::COMPRESS_IMAGE, $job->tool_type);
        $this->assertSame('extreme', $job->input_metadata['compression_level']);
        Queue::assertPushed(ProcessFileJob::class);
    }

    public function test_compress_image_target_commit_preserves_default_priority_and_original_name(): void
    {
        Queue::fake();

        if (! session()->isStarted()) {
            session()->start();
        }
        $guestKey = hash('sha256', (string) session()->getId());

        $session = UploadSession::create([
            'guest_key' => $guestKey,
            'tool' => 'compress_image',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 1,
            'max_total_bytes' => 26214400,
            'max_file_bytes' => 26214400,
            'expires_at' => now()->addMinutes(60),
        ]);

        $jpgContent = $this->buildSyntheticJpeg().str_repeat(' ', 30 * 1024);
        $disk = Storage::disk($this->disk);
        $directory = config('uploads.directory', 'uploads').'/'.$session->id;

        UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'img-client-target',
            'original_name' => 'original-name.jpg',
            'status' => UploadFile::STATUS_STORED,
            'stored_size' => strlen($jpgContent),
            'detected_mime' => 'image/jpeg',
            'storage_path' => "{$directory}/photo.bin",
        ]);
        $disk->put("{$directory}/photo.bin", $jpgContent);

        $testable = Livewire::test(CompressImageComponent::class)
            ->set('compressionMethod', 'target')
            ->set('targetPriority', 'smallest')
            ->call('commitApiUpload', $session->id, ['img-client-target']);

        $testable->assertSet('jobStatus', 'processing');
        $job = FileJob::find($testable->get('fileJobId'));

        $this->assertNotNull($job);
        $this->assertSame('original-name', $job->input_metadata['clean_name']);
        $this->assertSame('smallest', $job->input_metadata['target_priority']);
        $this->assertSame(20 * 1024, $job->input_metadata['target_size_bytes']);
        Queue::assertPushed(ProcessFileJob::class);
    }
}
