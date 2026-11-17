<?php

namespace Tests\Feature;

use App\Actions\File\SanitizeUploadedFileAction;
use App\Console\Commands\CleanupExpiredCommand;
use App\Enums\JobStatus;
use App\Enums\ToolType;
use App\Models\DailyFileQuota;
use App\Models\FileJob;
use App\Models\FileQuotaReservation;
use App\Models\ProcessedFile;
use App\Models\User;
use App\Services\File\DailyFileQuotaService;
use App\Services\File\FileStorageManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuditValidationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Validation 1: Does FileJob::booted() assign user_id for authenticated users?
     */
    public function test_authenticated_user_creation_populates_user_id(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $job = FileJob::create([
            'tool_type' => ToolType::MERGE_PDF,
            'status' => JobStatus::PENDING,
        ]);

        $this->assertSame($user->id, $job->user_id, 'FileJob::booted creating hook MUST set user_id for authenticated user');
        $this->assertNull($job->input_metadata['guest_session_key'] ?? null, 'Authenticated job should not have guest_session_key');
    }

    /**
     * Validation 1b: Does FileJob::booted() assign guest_session_key for guests?
     */
    public function test_guest_user_creation_populates_guest_session_key_and_null_user_id(): void
    {
        $job = FileJob::create([
            'tool_type' => ToolType::MERGE_PDF,
            'status' => JobStatus::PENDING,
        ]);

        $this->assertNull($job->user_id, 'Guest job must have null user_id');
        $this->assertNotNull($job->input_metadata['guest_session_key'] ?? null, 'Guest job MUST have guest_session_key assigned');
        $this->assertSame(FileJob::currentGuestSessionKey(), $job->input_metadata['guest_session_key']);
    }

    /**
     * Validation 1c: Do synchronous completed jobs (Edit, Sign, Protect, Unlock) consume quota?
     */
    public function test_synchronous_completed_job_creation_reserves_and_settles_quota(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $job = FileJob::create([
            'tool_type' => ToolType::PROTECT_PDF,
            'status' => JobStatus::COMPLETED,
            'input_metadata' => ['files' => ['doc.pdf']],
        ]);

        $reservation = FileQuotaReservation::where('file_job_id', $job->id)->first();
        $this->assertNotNull($reservation, 'Reservation MUST be created by FileJob::created hook');
        $this->assertSame('consumed', $reservation->status, 'Completed job reservation MUST be settled immediately to consumed');
        $this->assertSame(1, $reservation->consumed_units);

        $quota = DailyFileQuota::where('user_id', $user->id)->first();
        $this->assertNotNull($quota);
        $this->assertSame(1, $quota->consumed_count, 'Quota consumed count MUST be 1');
        $this->assertSame(0, $quota->reserved_count, 'Quota reserved count MUST be 0');
    }

    /**
     * Validation 2: Download Authorization behavior
     */
    public function test_authenticated_user_download_authorization(): void
    {
        $owner = User::factory()->create();
        $otherUser = User::factory()->create();

        $storage = app(FileStorageManager::class);
        $jobId = Str::uuid()->toString();
        $jobDir = $storage->getJobDirectory($jobId);
        $storedFilename = 'test_output.pdf';
        file_put_contents($jobDir . DIRECTORY_SEPARATOR . $storedFilename, '%PDF-1.4 dummy content');

        $this->actingAs($owner);
        $job = FileJob::create([
            'id' => $jobId,
            'tool_type' => ToolType::MERGE_PDF,
            'status' => JobStatus::COMPLETED,
            'download_token' => Str::random(48),
        ]);

        $file = ProcessedFile::create([
            'id' => Str::uuid()->toString(),
            'file_job_id' => $job->id,
            'original_name' => 'result.pdf',
            'stored_filename' => $storedFilename,
            'mime_type' => 'application/pdf',
            'original_size_bytes' => 100,
            'processed_size_bytes' => 100,
        ]);

        // 1. Owner can download
        $this->actingAs($owner)
            ->get("/download/{$job->download_token}/{$file->id}")
            ->assertOk();

        // 2. Different authenticated user CANNOT download
        $this->actingAs($otherUser)
            ->get("/download/{$job->download_token}/{$file->id}")
            ->assertNotFound();

        // 3. Unauthenticated guest CANNOT download user's job
        auth()->logout();
        $this->get("/download/{$job->download_token}/{$file->id}")
            ->assertNotFound();

        // Cleanup
        $storage->deleteJobDirectory($jobId);
    }

    /**
     * Validation 2b: Guest download behavior (Token-based capability)
     */
    public function test_guest_download_authorization_is_token_based(): void
    {
        $storage = app(FileStorageManager::class);
        $jobId = Str::uuid()->toString();
        $jobDir = $storage->getJobDirectory($jobId);
        $storedFilename = 'guest_output.pdf';
        file_put_contents($jobDir . DIRECTORY_SEPARATOR . $storedFilename, '%PDF-1.4 dummy content');

        $job = FileJob::create([
            'id' => $jobId,
            'tool_type' => ToolType::MERGE_PDF,
            'status' => JobStatus::COMPLETED,
            'download_token' => Str::random(48),
        ]);

        $file = ProcessedFile::create([
            'id' => Str::uuid()->toString(),
            'file_job_id' => $job->id,
            'original_name' => 'guest_result.pdf',
            'stored_filename' => $storedFilename,
            'mime_type' => 'application/pdf',
            'original_size_bytes' => 100,
            'processed_size_bytes' => 100,
        ]);

        // Guest with valid download token can download (Capability URL model)
        $this->get("/download/{$job->download_token}/{$file->id}")
            ->assertOk();

        // Invalid token is rejected
        $this->get("/download/invalid-token/{$file->id}")
            ->assertNotFound();

        // Cleanup
        $storage->deleteJobDirectory($jobId);
    }

    /**
     * Validation 7: Arabic filename sanitization
     */
    public function test_arabic_filename_sanitization(): void
    {
        $sanitizer = app(SanitizeUploadedFileAction::class);
        $tempFile = tempnam(sys_get_temp_dir(), 'pdf');
        file_put_contents($tempFile, "%PDF-1.4\n%dummy pdf content\n%%EOF");
        
        $uploadedFile = new UploadedFile(
            $tempFile,
            'تقرير_مالي_2026.pdf',
            'application/pdf',
            null,
            true
        );

        $result = $sanitizer->execute($uploadedFile, ['application/pdf']);

        // Check if Arabic letters were stripped
        $this->assertStringContainsString('تقرير', $result['original_name'], 'Sanitizer should retain Arabic letters');
        
        @unlink($tempFile);
    }
}
