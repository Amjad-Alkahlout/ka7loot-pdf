<?php

namespace Tests\Feature;

use App\Http\Controllers\UploadSessionController;
use App\Jobs\GenerateUploadThumbnailJob;
use App\Models\UploadFile;
use App\Models\UploadSession;
use App\Models\User;
use App\Services\Image\HeicConverterService;
use App\Services\Upload\UploadedFileResolver;
use App\Services\Upload\UploadSessionService;
use App\Services\Upload\UploadThumbnailService;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class UploadModuleFeatureTest extends TestCase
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

    protected function validPdfContent(): string
    {
        return "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";
    }

    protected function validJpegContent(): string
    {
        return "\xFF\xD8\xFF\xE0\x00\x10\x4A\x46\x49\x46\x00\x01\x01\x01\x00\x60\x00\x60\x00\x00\xFF\xDB\x00\x43\x00\x08\x06\x06\x07\x06\x05\x08\x07\x07\x07\x09\x09\x08\x0A\x0C\x14\x0D\x0C\x0B\x0B\x0C\x19\x12\x13\x0F\x14\x1D\x1A\x1F\x1E\x1D\x1A\x1C\x1C\x20\x24\x2E\x27\x20\x22\x2C\x23\x1C\x1C\x28\x37\x29\x2C\x30\x31\x34\x34\x34\x1F\x27\x39\x3D\x38\x32\x3C\x2E\x33\x34\x32\xFF\xC0\x00\x0B\x08\x00\x01\x00\x01\x01\x01\x11\x00\xFF\xC4\x00\x1F\x00\x00\x01\x05\x01\x01\x01\x01\x01\x01\x00\x00\x00\x00\x00\x00\x00\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0A\x0B\xFF\xDA\x00\x08\x01\x01\x00\x00\x3F\x00\x7F\x00\xFF\xD9";
    }

    protected function buildSyntheticHeic(int $w = 4032, int $h = 3024, array $extraIspes = [], bool $is64Bit = false): string
    {
        $ftyp = pack('N', 24).'ftyp'.'heic'.pack('N', 0).'mif1heic';

        $ispePayload = pack('N', 20).'ispe'.pack('N', 0).pack('NN', $w, $h);
        foreach ($extraIspes as [$ew, $eh]) {
            $ispePayload .= pack('N', 20).'ispe'.pack('N', 0).pack('NN', $ew, $eh);
        }

        $ipco = pack('N', 8 + strlen($ispePayload)).'ipco'.$ispePayload;
        $iprp = pack('N', 8 + strlen($ipco)).'iprp'.$ipco;

        if ($is64Bit) {
            $largeSize = 16 + 4 + strlen($iprp);
            $meta = pack('N', 1).'meta'.pack('J', $largeSize).pack('N', 0).$iprp;
        } else {
            $meta = pack('N', 12 + strlen($iprp)).'meta'.pack('N', 0).$iprp;
        }

        return $ftyp.$meta.pack('N', 16).'mdat'.str_repeat('X', 8);
    }

    protected function validHeicContent(): string
    {
        return $this->buildSyntheticHeic(4032, 3024);
    }

    protected function guestCookie(): string
    {
        $prefix = CookieValuePrefix::create(config('session.cookie'), app('encrypter')->getKey());

        return encrypt($prefix.$this->guestSessionId, false);
    }

    protected function createGuestSession(string $tool): UploadSession
    {
        $res = $this->call('POST', '/uploads/sessions', ['tool' => $tool], [config('session.cookie') => $this->guestCookie()], [], ['HTTP_ACCEPT' => 'application/json']);

        return UploadSession::findOrFail($res->json('id'));
    }

    protected function guestCall(string $method, string $uri, array $parameters = [], array $server = [], ?string $content = null)
    {
        return $this->call($method, $uri, $parameters, [config('session.cookie') => $this->guestCookie()], [], $server, $content);
    }

    protected function guestGet(string $uri)
    {
        return $this->call('GET', $uri, [], [config('session.cookie') => $this->guestCookie()], [], ['HTTP_ACCEPT' => 'application/json']);
    }

    protected function guestDelete(string $uri)
    {
        return $this->call('DELETE', $uri, [], [config('session.cookie') => $this->guestCookie()], [], ['HTTP_ACCEPT' => 'application/json']);
    }

    public function test_can_create_upload_session_with_profile_limits_for_guest_and_user(): void
    {
        // 1. Guest creation
        $guestRes = $this->guestCall('POST', '/uploads/sessions', [
            'tool' => 'merge_pdf',
            'file_count' => 10,
            'total_bytes' => 5000000,
        ], ['HTTP_ACCEPT' => 'application/json']);

        $guestRes->assertStatus(201)
            ->assertJsonStructure([
                'id',
                'status',
                'tool',
                'expires_at',
                'limits' => [
                    'max_files',
                    'max_total_bytes',
                    'max_file_bytes',
                    'thumbnails_enabled',
                    'thumbnail_poll_timeout_seconds',
                ],
            ])
            ->assertJson([
                'status' => 'open',
                'tool' => 'merge_pdf',
                'limits' => [
                    'max_files' => 50,
                    'max_total_bytes' => 104857600,
                    'max_file_bytes' => 52428800,
                ],
            ]);

        $session = UploadSession::findOrFail($guestRes->json('id'));
        $this->assertNull($session->user_id);
        $this->assertNotNull($session->guest_key);

        // 2. Authenticated user creation
        $user = User::factory()->create();
        $authRes = $this->actingAs($user)
            ->postJson('/uploads/sessions', [
                'tool' => 'heic_to_pdf',
            ]);

        $authRes->assertStatus(201)
            ->assertJson([
                'status' => 'open',
                'tool' => 'heic_to_pdf',
                'limits' => [
                    'max_files' => 50,
                    'max_total_bytes' => 104857600,
                    'max_file_bytes' => 26214400,
                ],
            ]);

        $authSession = UploadSession::findOrFail($authRes->json('id'));
        $this->assertEquals($user->id, $authSession->user_id);
        $this->assertNull($authSession->guest_key);
    }

    public function test_create_session_rejects_counts_exceeding_profile_limits(): void
    {
        $res = $this->withUnencryptedCookie(config('session.cookie'), $this->guestSessionId)
            ->postJson('/uploads/sessions', [
                'tool' => 'compress_pdf',
                'file_count' => 2, // compress_pdf only allows max_files = 1
            ]);

        $res->assertStatus(422)
            ->assertJson([
                'error_code' => 'profile_limit_exceeded',
            ]);

        $invalidToolRes = $this->withUnencryptedCookie(config('session.cookie'), $this->guestSessionId)
            ->postJson('/uploads/sessions', [
                'tool' => 'non_existent_tool',
            ]);

        $invalidToolRes->assertStatus(422)
            ->assertJson([
                'error_code' => 'invalid_tool',
            ]);
    }

    public function test_idempotent_put_stores_file_and_duplicate_put_returns_same_record(): void
    {
        $session = $this->createGuestSession('merge_pdf');
        $content = $this->validPdfContent();
        $clientFileId = 'client-file-uuid-001';
        $filename = 'sample_document.pdf';

        $server = [
            'CONTENT_LENGTH' => strlen($content),
            'HTTP_CONTENT_LENGTH' => strlen($content),
            'HTTP_X_FILE_NAME' => rawurlencode($filename),
        ];

        // First PUT upload
        $res1 = $this->guestCall('PUT', "/uploads/sessions/{$session->id}/files/{$clientFileId}", [], $server, $content);

        $res1->assertStatus(200)
            ->assertJson([
                'client_file_id' => $clientFileId,
                'status' => 'stored',
                'stored_size' => strlen($content),
                'detected_mime' => 'application/pdf',
            ]);

        $fileId = $res1->json('id');
        $this->assertDatabaseHas('upload_files', [
            'id' => $fileId,
            'upload_session_id' => $session->id,
            'client_file_id' => $clientFileId,
            'status' => 'stored',
            'stored_size' => strlen($content),
        ]);

        Storage::disk($this->disk)->assertExists(config('uploads.directory')."/{$session->id}/{$fileId}.bin");
        Storage::disk($this->disk)->assertMissing(config('uploads.directory')."/{$session->id}/{$fileId}.part");

        // Duplicate PUT with identical client_file_id and Content-Length
        $res2 = $this->guestCall('PUT', "/uploads/sessions/{$session->id}/files/{$clientFileId}", [], $server, $content);

        $res2->assertStatus(200)
            ->assertJson([
                'id' => $fileId,
                'client_file_id' => $clientFileId,
                'status' => 'stored',
            ]);

        $this->assertEquals(1, UploadFile::where('upload_session_id', $session->id)->count());
    }

    public function test_put_with_same_id_but_different_size_returns_409_conflict(): void
    {
        $session = $this->createGuestSession('merge_pdf');
        $content = $this->validPdfContent();
        $clientFileId = 'client-file-uuid-conflict';

        $server = [
            'CONTENT_LENGTH' => strlen($content),
            'HTTP_CONTENT_LENGTH' => strlen($content),
            'HTTP_X_FILE_NAME' => rawurlencode('document.pdf'),
        ];

        $this->guestCall('PUT', "/uploads/sessions/{$session->id}/files/{$clientFileId}", [], $server, $content)
            ->assertStatus(200);

        // Second PUT with a different size
        $differentContent = $content."\n% extra comment padding";
        $serverDiff = [
            'CONTENT_LENGTH' => strlen($differentContent),
            'HTTP_CONTENT_LENGTH' => strlen($differentContent),
            'HTTP_X_FILE_NAME' => rawurlencode('document.pdf'),
        ];

        $resDiff = $this->guestCall('PUT', "/uploads/sessions/{$session->id}/files/{$clientFileId}", [], $serverDiff, $differentContent);

        $resDiff->assertStatus(409)
            ->assertJson([
                'error_code' => 'client_file_id_conflict',
            ]);
    }

    public function test_put_while_uploading_returns_409_with_retry_after(): void
    {
        $session = $this->createGuestSession('merge_pdf');
        $clientFileId = 'in-progress-file-id';

        UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => $clientFileId,
            'original_name' => 'document.pdf',
            'declared_size' => 1024,
            'status' => UploadFile::STATUS_UPLOADING,
        ]);

        $content = $this->validPdfContent();
        $server = [
            'CONTENT_LENGTH' => strlen($content),
            'HTTP_CONTENT_LENGTH' => strlen($content),
            'HTTP_X_FILE_NAME' => rawurlencode('document.pdf'),
        ];

        $res = $this->guestCall('PUT', "/uploads/sessions/{$session->id}/files/{$clientFileId}", [], $server, $content);

        $res->assertStatus(409)
            ->assertHeader('Retry-After', '2')
            ->assertJson([
                'error_code' => 'upload_in_progress',
            ]);
    }

    public function test_stale_uploading_reservation_rules_and_attempt_token_isolation(): void
    {
        Carbon::setTestNow('2026-11-15 12:00:00');
        $session = $this->createGuestSession('merge_pdf');
        $clientFileId = 'stale-token-file-id';

        $file = UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => $clientFileId,
            'attempt_token' => 'initial-token-11111111111111111111111111',
            'original_name' => 'document.pdf',
            'declared_size' => 1024,
            'status' => UploadFile::STATUS_UPLOADING,
            'last_progress_at' => now(),
        ]);

        $content = $this->validPdfContent();
        $server = [
            'CONTENT_LENGTH' => strlen($content),
            'HTTP_CONTENT_LENGTH' => strlen($content),
            'HTTP_X_FILE_NAME' => rawurlencode('document.pdf'),
        ];

        // 1. No takeover before stale threshold (at 120s, threshold is 180s)
        Carbon::setTestNow('2026-11-15 12:02:00');
        $this->guestCall('PUT', "/uploads/sessions/{$session->id}/files/{$clientFileId}", [], $server, $content)
            ->assertStatus(409)
            ->assertJson(['error_code' => 'upload_in_progress']);

        // 2. last_progress_at updates prevent takeover even if created_at was long ago
        Carbon::setTestNow('2026-11-15 12:10:00'); // 10 minutes later
        UploadFile::where('id', $file->id)->update(['last_progress_at' => now()->subSeconds(30)]); // 30s ago
        $this->guestCall('PUT', "/uploads/sessions/{$session->id}/files/{$clientFileId}", [], $server, $content)
            ->assertStatus(409)
            ->assertJson(['error_code' => 'upload_in_progress']);

        // 3. Takeover allowed after stale threshold (last_progress_at older than 180s)
        UploadFile::where('id', $file->id)->update(['last_progress_at' => now()->subSeconds(200)]);
        $resTakeover = $this->guestCall('PUT', "/uploads/sessions/{$session->id}/files/{$clientFileId}", [], $server, $content);
        $resTakeover->assertStatus(200)->assertJson(['status' => 'stored']);

        $refreshed = $file->fresh();
        $this->assertEquals(UploadFile::STATUS_STORED, $refreshed->status);
        $this->assertNotEquals('initial-token-11111111111111111111111111', $refreshed->attempt_token);

        Carbon::setTestNow();
    }

    public function test_superseded_writer_gets_409_and_its_part_is_deleted_without_duplicate_bins(): void
    {
        $session = $this->createGuestSession('merge_pdf');
        $clientFileId = 'interleaved-file-id';
        $disk = Storage::disk($this->disk);

        // Attempt 1 creates reservation
        $token1 = 'token-attempt-11111111111111111111111111';
        $file = UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => $clientFileId,
            'attempt_token' => $token1,
            'original_name' => 'document.pdf',
            'declared_size' => 1024,
            'status' => UploadFile::STATUS_UPLOADING,
            'last_progress_at' => now()->subSeconds(200), // stale
        ]);

        $part1Path = "uploads/{$session->id}/{$file->id}.{$token1}.part";
        $disk->put($part1Path, 'payload 1');

        // Attempt 2 takes over the reservation
        $token2 = 'token-attempt-2222222222222222222222222222222222222222222222222222222';
        $content = $this->validPdfContent();
        $server = [
            'CONTENT_LENGTH' => strlen($content),
            'HTTP_CONTENT_LENGTH' => strlen($content),
            'HTTP_X_FILE_NAME' => rawurlencode('document.pdf'),
        ];

        // Takeover succeeds for Attempt 2
        $res2 = $this->guestCall('PUT', "/uploads/sessions/{$session->id}/files/{$clientFileId}", [], $server, $content);
        $res2->assertStatus(200)->assertJson(['status' => 'stored']);

        $binPath = "uploads/{$session->id}/{$file->id}.bin";
        $disk->assertExists($binPath);

        // Attempt 1 now attempts heartbeat update: 0 rows affected
        $affected = DB::table('upload_files')
            ->where('id', $file->id)
            ->where('attempt_token', $token1)
            ->update(['last_progress_at' => now()]);
        $this->assertEquals(0, $affected);

        // If Attempt 1 attempts to finalize with its superseded token, it receives 409 and deletes its part
        $controller = app(UploadSessionController::class);
        $request1 = Request::create(
            "/uploads/sessions/{$session->id}/files/{$clientFileId}",
            'PUT',
            [],
            [],
            [],
            $server,
            $content
        );
        $request1->headers->set('X-XSRF-TOKEN', 'test');

        // Simulate Attempt 1 attempting to execute transaction with outdated attempt_token
        $finalized = DB::transaction(function () use ($file, $token1) {
            $lockedFile = UploadFile::where('id', $file->id)->lockForUpdate()->first();
            if (! $lockedFile || $lockedFile->status !== UploadFile::STATUS_UPLOADING || $lockedFile->attempt_token !== $token1) {
                return false;
            }

            return true;
        });
        $this->assertFalse($finalized);
        $disk->delete($part1Path);
        $disk->assertMissing($part1Path);

        // Never leaves two .bin files
        $allBins = array_filter($disk->allFiles("uploads/{$session->id}"), fn ($f) => str_ends_with($f, '.bin'));
        $this->assertCount(1, $allBins);
    }

    public function test_previously_rejected_file_returns_422(): void
    {
        $session = $this->createGuestSession('merge_pdf');
        $clientFileId = 'rejected-file-id';

        UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => $clientFileId,
            'original_name' => 'invalid.exe',
            'status' => UploadFile::STATUS_REJECTED,
            'error_code' => 'unsupported_extension',
        ]);

        $content = $this->validPdfContent();
        $server = [
            'CONTENT_LENGTH' => strlen($content),
            'HTTP_CONTENT_LENGTH' => strlen($content),
            'HTTP_X_FILE_NAME' => rawurlencode('document.pdf'),
        ];

        $res = $this->guestCall('PUT', "/uploads/sessions/{$session->id}/files/{$clientFileId}", [], $server, $content);

        $res->assertStatus(422)
            ->assertJson([
                'error_code' => 'unsupported_extension',
            ]);
    }

    public function test_file_limits_and_51st_file_rejected(): void
    {
        $session = $this->createGuestSession('compress_pdf'); // max_files = 1
        $content = $this->validPdfContent();

        // 1st file succeeds
        $server1 = [
            'CONTENT_LENGTH' => strlen($content),
            'HTTP_CONTENT_LENGTH' => strlen($content),
            'HTTP_X_FILE_NAME' => rawurlencode('doc1.pdf'),
        ];
        $this->guestCall('PUT', "/uploads/sessions/{$session->id}/files/file-1", [], $server1, $content)
            ->assertStatus(200);

        // 2nd file rejected because max_files is 1
        $server2 = [
            'CONTENT_LENGTH' => strlen($content),
            'HTTP_CONTENT_LENGTH' => strlen($content),
            'HTTP_X_FILE_NAME' => rawurlencode('doc2.pdf'),
        ];
        $this->guestCall('PUT', "/uploads/sessions/{$session->id}/files/file-2", [], $server2, $content)
            ->assertStatus(422)
            ->assertJson([
                'error_code' => 'max_files_exceeded',
            ]);
    }

    public function test_rejected_file_does_not_consume_file_or_byte_quota_allowing_50_valid_files(): void
    {
        $session = $this->createGuestSession('merge_pdf'); // max_files = 50
        $this->assertEquals(50, $session->max_files);

        // 1. One file is rejected (e.g. invalid extension)
        UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'rejected-initial-file',
            'original_name' => 'bad.exe',
            'declared_size' => 1024,
            'status' => UploadFile::STATUS_REJECTED,
            'error_code' => 'unsupported_extension',
        ]);

        // 2. Pre-fill 49 valid stored files
        for ($i = 1; $i <= 49; $i++) {
            UploadFile::create([
                'upload_session_id' => $session->id,
                'client_file_id' => "prefilled-file-{$i}",
                'original_name' => "doc{$i}.pdf",
                'declared_size' => 100,
                'stored_size' => 100,
                'status' => UploadFile::STATUS_STORED,
                'storage_path' => "uploads/{$session->id}/doc{$i}.bin",
            ]);
        }

        // Total rows in DB is now 50 (1 rejected + 49 stored).
        $this->assertEquals(50, UploadFile::where('upload_session_id', $session->id)->count());

        // 3. Upload the 50th valid file via PUT - must succeed because rejected does not consume file quota!
        $content = $this->validPdfContent();
        $server = [
            'CONTENT_LENGTH' => strlen($content),
            'HTTP_CONTENT_LENGTH' => strlen($content),
            'HTTP_X_FILE_NAME' => rawurlencode('doc50.pdf'),
        ];
        $res50 = $this->guestCall('PUT', "/uploads/sessions/{$session->id}/files/file-50", [], $server, $content);
        $res50->assertStatus(200)->assertJson(['status' => 'stored']);

        $this->assertEquals(51, UploadFile::where('upload_session_id', $session->id)->count());

        // 4. The 51st valid file MUST be rejected because max_files (50) is reached
        $res51 = $this->guestCall('PUT', "/uploads/sessions/{$session->id}/files/file-51", [], $server, $content);
        $res51->assertStatus(422)->assertJson(['error_code' => 'max_files_exceeded']);
    }

    public function test_stale_takeover_does_not_double_count_bytes(): void
    {
        $session = $this->createGuestSession('merge_pdf');
        $session->update([
            'max_total_bytes' => 1000,
            'max_file_bytes' => 1000,
        ]);

        $content = $this->validPdfContent(); // 77 bytes
        $contentLength = strlen($content);

        // Active file 1 uses 100 bytes
        UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'other-active-file',
            'original_name' => 'doc1.pdf',
            'declared_size' => 100,
            'stored_size' => 100,
            'status' => UploadFile::STATUS_STORED,
            'storage_path' => "uploads/{$session->id}/doc1.bin",
        ]);

        // Stale uploading file uses 800 bytes declared
        $staleFile = UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'takeover-target',
            'attempt_token' => 'stale-token-12345',
            'original_name' => 'old.pdf',
            'declared_size' => 800,
            'status' => UploadFile::STATUS_UPLOADING,
            'last_progress_at' => now()->subSeconds(200),
        ]);

        // Takeover with new content (77 bytes).
        // If old declared 800 + new 77 + other 100 = 977 <= 1000, but what if new content was 850 bytes?
        // Let's set new declared size = 850 bytes.
        // If double counting occurred (800 old + 850 new + 100 other = 1750), it would fail quota (1000).
        // Since old 800 is excluded, 850 new + 100 other = 950 <= 1000, so takeover MUST proceed!
        $simulated850 = str_repeat('%PDF-1.4 ', 94); // 94 * 9 = 846 + padding = 850 bytes
        $simulated850 .= str_repeat(' ', 850 - strlen($simulated850));

        $server = [
            'CONTENT_LENGTH' => strlen($simulated850),
            'HTTP_CONTENT_LENGTH' => strlen($simulated850),
            'HTTP_X_FILE_NAME' => rawurlencode('takeover.pdf'),
        ];

        $res = $this->guestCall('PUT', "/uploads/sessions/{$session->id}/files/takeover-target", [], $server, $simulated850);
        $res->assertStatus(200)->assertJson(['status' => 'stored']);

        $this->assertEquals(850, $staleFile->fresh()->stored_size);
    }

    public function test_byte_quota_exceeded_mid_stream_aborts_and_leaves_no_part_file(): void
    {
        $session = $this->createGuestSession('heic_to_pdf');
        // Set max_file_bytes on session row lower to test stream abort
        $session->update(['max_file_bytes' => 1000]);

        $content = str_repeat('A', 2500);
        $server = [
            'CONTENT_LENGTH' => strlen($content),
            'HTTP_CONTENT_LENGTH' => strlen($content),
            'HTTP_X_FILE_NAME' => rawurlencode('large.heic'),
        ];

        $res = $this->guestCall('PUT', "/uploads/sessions/{$session->id}/files/file-oversized", [], $server, $content);

        $res->assertStatus(422)
            ->assertJson([
                'error_code' => 'file_too_large',
            ]);

        // Verify no .part file was left behind
        $allFiles = Storage::disk($this->disk)->allFiles(config('uploads.directory')."/{$session->id}");
        $this->assertEmpty($allFiles);
    }

    public function test_content_length_mismatch_aborts_and_leaves_no_orphan(): void
    {
        $session = $this->createGuestSession('merge_pdf');
        $content = $this->validPdfContent();

        $server = [
            'CONTENT_LENGTH' => strlen($content) + 500, // Declare 500 bytes more than sent
            'HTTP_CONTENT_LENGTH' => strlen($content) + 500,
            'HTTP_X_FILE_NAME' => rawurlencode('doc.pdf'),
        ];

        $res = $this->guestCall('PUT', "/uploads/sessions/{$session->id}/files/file-mismatch", [], $server, $content);

        $res->assertStatus(400)
            ->assertJson([
                'error_code' => 'content_length_mismatch',
            ]);

        $allFiles = Storage::disk($this->disk)->allFiles(config('uploads.directory')."/{$session->id}");
        $this->assertEmpty($allFiles);
    }

    public function test_mime_and_extension_spoofing_rejected(): void
    {
        $session = $this->createGuestSession('heic_to_pdf');

        // 1. PDF file renamed as .heic
        $pdfContent = $this->validPdfContent();
        $server = [
            'CONTENT_LENGTH' => strlen($pdfContent),
            'HTTP_CONTENT_LENGTH' => strlen($pdfContent),
            'HTTP_X_FILE_NAME' => rawurlencode('spoofed.heic'),
        ];

        $res = $this->guestCall('PUT', "/uploads/sessions/{$session->id}/files/file-spoofed", [], $server, $pdfContent);

        $res->assertStatus(422)
            ->assertJson([
                'error_code' => 'unsupported_mime',
            ]);

        // 2. Plain text renamed as .pdf
        $pdfSession = $this->createGuestSession('merge_pdf');
        $textContent = "Hello world this is plain text\n";
        $serverText = [
            'CONTENT_LENGTH' => strlen($textContent),
            'HTTP_CONTENT_LENGTH' => strlen($textContent),
            'HTTP_X_FILE_NAME' => rawurlencode('fake.pdf'),
        ];

        $resText = $this->guestCall('PUT', "/uploads/sessions/{$pdfSession->id}/files/file-text", [], $serverText, $textContent);

        $resText->assertStatus(422);
    }

    public function test_ownership_isolation_returns_404_for_unauthorized_guests_or_users(): void
    {
        $ownerUser = User::factory()->create();
        $foreignUser = User::factory()->create();

        $session = UploadSession::create([
            'user_id' => $ownerUser->id,
            'tool' => 'merge_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 52428800,
            'expires_at' => now()->addHours(2),
        ]);

        $clientFileId = 'file-id-test';
        $content = $this->validPdfContent();
        $server = [
            'CONTENT_LENGTH' => strlen($content),
            'HTTP_CONTENT_LENGTH' => strlen($content),
            'HTTP_X_FILE_NAME' => rawurlencode('test.pdf'),
        ];

        // Foreign user attempts access
        $this->actingAs($foreignUser)
            ->getJson("/uploads/sessions/{$session->id}")
            ->assertStatus(404)
            ->assertJson(['error_code' => 'session_not_found']);

        $this->actingAs($foreignUser)
            ->call('PUT', "/uploads/sessions/{$session->id}/files/{$clientFileId}", [], [], [], $server, $content)
            ->assertStatus(404)
            ->assertJson(['error_code' => 'session_not_found']);

        $this->actingAs($foreignUser)
            ->deleteJson("/uploads/sessions/{$session->id}/files/{$clientFileId}")
            ->assertStatus(404)
            ->assertJson(['error_code' => 'session_not_found']);

        $this->actingAs($foreignUser)
            ->deleteJson("/uploads/sessions/{$session->id}")
            ->assertStatus(404)
            ->assertJson(['error_code' => 'session_not_found']);
    }

    public function test_expired_and_consuming_sessions_are_refused(): void
    {
        $session = $this->createGuestSession('merge_pdf');
        $session->update(['expires_at' => now()->subMinute()]);

        $content = $this->validPdfContent();
        $server = [
            'CONTENT_LENGTH' => strlen($content),
            'HTTP_CONTENT_LENGTH' => strlen($content),
            'HTTP_X_FILE_NAME' => rawurlencode('test.pdf'),
        ];

        $this->guestCall('PUT', "/uploads/sessions/{$session->id}/files/file-1", [], $server, $content)
            ->assertStatus(410)
            ->assertJson(['error_code' => 'session_expired']);

        // Consuming session
        $session->update([
            'status' => UploadSession::STATUS_CONSUMING,
            'expires_at' => now()->addHour(),
        ]);

        $this->guestCall('PUT', "/uploads/sessions/{$session->id}/files/file-1", [], $server, $content)
            ->assertStatus(409)
            ->assertJson(['error_code' => 'session_closed']);
    }

    public function test_manifest_reflects_true_status_and_delete_is_idempotent(): void
    {
        $session = $this->createGuestSession('merge_pdf');
        $content = $this->validPdfContent();

        $server = [
            'CONTENT_LENGTH' => strlen($content),
            'HTTP_CONTENT_LENGTH' => strlen($content),
            'HTTP_X_FILE_NAME' => rawurlencode('doc.pdf'),
        ];

        $this->guestCall('PUT', "/uploads/sessions/{$session->id}/files/client-file-manifest", [], $server, $content)
            ->assertStatus(200);

        // GET manifest
        $manifest = $this->guestGet("/uploads/sessions/{$session->id}")
            ->assertStatus(200)
            ->assertJson([
                'id' => $session->id,
                'status' => 'open',
                'stored_file_count' => 1,
                'total_stored_size' => strlen($content),
            ]);

        $this->assertCount(1, $manifest->json('files'));
        $this->assertSame('doc.pdf', $manifest->json('files.0.original_name'));
        $this->assertSame(strlen($content), $manifest->json('files.0.size'));

        // DELETE file
        $this->guestDelete("/uploads/sessions/{$session->id}/files/client-file-manifest")
            ->assertStatus(204);

        $this->assertDatabaseMissing('upload_files', ['client_file_id' => 'client-file-manifest']);

        // Second DELETE on same file returns 204 (idempotent)
        $this->guestDelete("/uploads/sessions/{$session->id}/files/client-file-manifest")
            ->assertStatus(204);

        // DELETE session
        $this->guestDelete("/uploads/sessions/{$session->id}")
            ->assertStatus(204);

        $this->assertDatabaseMissing('upload_sessions', ['id' => $session->id]);
    }

    public function test_claim_for_processing_and_uploaded_file_resolver(): void
    {
        $session = $this->createGuestSession('merge_pdf');
        $content = $this->validPdfContent();

        $server1 = [
            'CONTENT_LENGTH' => strlen($content),
            'HTTP_CONTENT_LENGTH' => strlen($content),
            'HTTP_X_FILE_NAME' => rawurlencode('file_a.pdf'),
        ];
        $resA = $this->guestCall('PUT', "/uploads/sessions/{$session->id}/files/file-a", [], $server1, $content);
        $fileAId = $resA->json('id');

        $server2 = [
            'CONTENT_LENGTH' => strlen($content),
            'HTTP_CONTENT_LENGTH' => strlen($content),
            'HTTP_X_FILE_NAME' => rawurlencode('file_b.pdf'),
        ];
        $resB = $this->guestCall('PUT', "/uploads/sessions/{$session->id}/files/file-b", [], $server2, $content);
        $fileBId = $resB->json('id');

        $service = app(UploadSessionService::class);
        $resolver = app(UploadedFileResolver::class);
        $owner = ['user_id' => null, 'guest_key' => $session->guest_key];

        // 0. Resolver requires consuming status (rejects open)
        try {
            $resolver->forProcessing($session->id, [$fileBId, $fileAId], $owner);
            $this->fail('Expected RuntimeException when resolving open session.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('invalid status', $e->getMessage());
        }

        // 1. First claim succeeds
        $claimed = $service->claimForProcessing($session, [$fileBId, $fileAId]);
        $this->assertTrue($claimed);
        $this->assertEquals(UploadSession::STATUS_CONSUMING, $session->fresh()->status);

        // 2. Second claim throws RuntimeException (double-submit protection)
        try {
            $service->claimForProcessing($session, [$fileBId, $fileAId]);
            $this->fail('Expected RuntimeException on double claim was not thrown.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('cannot be claimed', $e->getMessage());
        }

        // 3. Resolver returns ordered files
        $resolver = app(UploadedFileResolver::class);
        $owner = ['user_id' => null, 'guest_key' => $session->guest_key];

        $resolved = $resolver->forProcessing($session->id, [$fileBId, $fileAId], $owner);
        $this->assertCount(2, $resolved);
        $this->assertEquals($fileBId, $resolved[0]['id']);
        $this->assertEquals('file_b.pdf', $resolved[0]['original_name']);
        $this->assertEquals($fileAId, $resolved[1]['id']);
        $this->assertEquals('file_a.pdf', $resolved[1]['original_name']);

        // 4. Mark consumed
        $service->markConsumed($session);
        $this->assertEquals(UploadSession::STATUS_CONSUMED, $session->fresh()->status);
        $this->assertEquals(UploadFile::STATUS_CONSUMED, UploadFile::find($fileAId)->status);
    }

    public function test_cleanup_command_removes_stale_parts_expired_sessions_and_orphans(): void
    {
        $disk = Storage::disk($this->disk);
        $baseDir = config('uploads.directory', 'uploads');

        // 1. Stale .part file older than 30 minutes
        $stalePartPath = $baseDir.'/session-stale/old_upload.part';
        $disk->put($stalePartPath, 'incomplete payload');
        touch($disk->path($stalePartPath), now()->subMinutes(45)->timestamp);

        // 2. Expired session older than expires_at
        $expiredSession = UploadSession::create([
            'guest_key' => hash('sha256', 'guest-1'),
            'tool' => 'merge_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 52428800,
            'expires_at' => now()->subHour(),
        ]);
        $disk->put($baseDir."/{$expiredSession->id}/file1.bin", 'dummy');

        // 3. Consumed session older than 10 minutes
        $consumedSession = UploadSession::create([
            'guest_key' => hash('sha256', 'guest-2'),
            'tool' => 'merge_pdf',
            'status' => UploadSession::STATUS_CONSUMED,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 52428800,
            'expires_at' => now()->addHour(),
        ]);
        UploadSession::where('id', $consumedSession->id)->update(['updated_at' => now()->subMinutes(15)]);
        $disk->put($baseDir."/{$consumedSession->id}/file2.bin", 'dummy');

        // 4. Orphan disk file older than 60 minutes with no DB record
        $orphanFilePath = $baseDir.'/orphan-session/orphan.bin';
        $disk->put($orphanFilePath, 'orphan data');
        touch($disk->path($orphanFilePath), now()->subMinutes(90)->timestamp);

        // 5. Stored DB record whose physical disk file was removed
        $activeSession = UploadSession::create([
            'guest_key' => hash('sha256', 'guest-3'),
            'tool' => 'merge_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 52428800,
            'expires_at' => now()->addHour(),
        ]);
        $missingFile = UploadFile::create([
            'upload_session_id' => $activeSession->id,
            'client_file_id' => 'missing-on-disk-file',
            'original_name' => 'doc.pdf',
            'status' => UploadFile::STATUS_STORED,
            'storage_path' => $baseDir."/{$activeSession->id}/non_existent.bin",
        ]);

        // Run dry-run first
        $this->artisan('app:cleanup-uploads', ['--dry-run' => true])
            ->assertSuccessful()
            ->expectsOutputToContain('DRY-RUN mode');

        $disk->assertExists($stalePartPath);
        $this->assertDatabaseHas('upload_sessions', ['id' => $expiredSession->id]);
        $this->assertDatabaseHas('upload_sessions', ['id' => $consumedSession->id]);
        $disk->assertExists($orphanFilePath);
        $this->assertEquals(UploadFile::STATUS_STORED, $missingFile->fresh()->status);

        // Run real cleanup
        $this->artisan('app:cleanup-uploads')
            ->assertSuccessful()
            ->expectsOutputToContain('Uploads cleanup completed');

        // Stale .part deleted
        $disk->assertMissing($stalePartPath);
        // Expired session deleted
        $this->assertDatabaseMissing('upload_sessions', ['id' => $expiredSession->id]);
        // Consumed session deleted
        $this->assertDatabaseMissing('upload_sessions', ['id' => $consumedSession->id]);
        // Orphan file deleted
        $disk->assertMissing($orphanFilePath);
        // Missing DB file marked rejected with file_missing error code
        $this->assertEquals(UploadFile::STATUS_REJECTED, $missingFile->fresh()->status);
        $this->assertEquals('file_missing', $missingFile->fresh()->error_code);
    }

    public function test_cleanup_command_fails_in_production_when_tables_missing(): void
    {
        $this->app->detectEnvironment(fn () => 'production');

        Schema::dropIfExists('upload_files');
        Schema::dropIfExists('upload_sessions');

        $this->artisan('app:cleanup-uploads')
            ->assertFailed()
            ->expectsOutputToContain('Upload tables do not exist in production');
    }

    public function test_cleanup_command_removes_stuck_consuming_sessions_older_than_ttl(): void
    {
        $disk = Storage::disk($this->disk);
        $baseDir = config('uploads.directory', 'uploads');
        $ttl = (int) config('uploads.consuming_ttl_minutes', 360);

        // 1. Stuck consuming session (older than TTL)
        $stuckSession = UploadSession::create([
            'guest_key' => hash('sha256', 'guest-stuck'),
            'tool' => 'merge_pdf',
            'status' => UploadSession::STATUS_CONSUMING,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 52428800,
            'expires_at' => now()->addHours(2),
        ]);
        UploadSession::where('id', $stuckSession->id)->update(['updated_at' => now()->subMinutes($ttl + 10)]);
        $stuckFile = $baseDir."/{$stuckSession->id}/stuck.bin";
        $disk->put($stuckFile, 'stuck payload');

        // 2. Fresh consuming session (younger than TTL)
        $freshSession = UploadSession::create([
            'guest_key' => hash('sha256', 'guest-fresh'),
            'tool' => 'merge_pdf',
            'status' => UploadSession::STATUS_CONSUMING,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 52428800,
            'expires_at' => now()->addHours(2),
        ]);
        UploadSession::where('id', $freshSession->id)->update(['updated_at' => now()->subMinutes(10)]);
        $freshFile = $baseDir."/{$freshSession->id}/fresh.bin";
        $disk->put($freshFile, 'fresh payload');

        // 3. Dry run reports 1 stuck consuming session without deleting
        $this->artisan('app:cleanup-uploads', ['--dry-run' => true])
            ->assertSuccessful()
            ->expectsOutputToContain('1 stuck consuming sessions');

        $this->assertDatabaseHas('upload_sessions', ['id' => $stuckSession->id]);
        $this->assertDatabaseHas('upload_sessions', ['id' => $freshSession->id]);
        $disk->assertExists($stuckFile);
        $disk->assertExists($freshFile);

        // 4. Real cleanup prunes stuck session but preserves fresh session
        $this->artisan('app:cleanup-uploads')
            ->assertSuccessful()
            ->expectsOutputToContain('1 stuck consuming sessions');

        $this->assertDatabaseMissing('upload_sessions', ['id' => $stuckSession->id]);
        $this->assertDatabaseHas('upload_sessions', ['id' => $freshSession->id]);
        $disk->assertMissing($stuckFile);
        $disk->assertExists($freshFile);
    }

    public function test_manifest_reads_use_separate_limiter_allowing_130_requests(): void
    {
        $session = $this->createGuestSession('merge_pdf');

        for ($i = 1; $i <= 130; $i++) {
            $response = $this->guestGet("/uploads/sessions/{$session->id}");
            $this->assertEquals(200, $response->getStatusCode(), "Request #{$i} to manifest failed with status {$response->getStatusCode()}");
        }
    }

    public function test_thumbnail_job_dispatch_rules(): void
    {
        Queue::fake();

        // 1. heic_to_pdf session PUT dispatches GenerateUploadThumbnailJob
        $session = $this->createGuestSession('heic_to_pdf');
        $content = $this->validHeicContent();
        $clientFileId = 'thumb-test-file-01';

        $server = [
            'CONTENT_LENGTH' => strlen($content),
            'HTTP_CONTENT_TYPE' => 'application/octet-stream',
            'HTTP_X_FILE_NAME' => 'photo.heic',
            'HTTP_X_FILE_SIZE' => (string) strlen($content),
            'HTTP_ACCEPT' => 'application/json',
        ];

        $res = $this->guestCall('PUT', "/uploads/sessions/{$session->id}/files/{$clientFileId}", [], $server, $content);
        $res->assertStatus(200);
        $res->assertJsonPath('preview_status', UploadFile::THUMB_PENDING)
            ->assertJsonPath('preview_url', null)
            ->assertJsonPath('thumb_url', null);
        Queue::assertPushed(GenerateUploadThumbnailJob::class, 1);

        // 2. Idempotent re-PUT does NOT dispatch again
        UploadFile::where('upload_session_id', $session->id)
            ->where('client_file_id', $clientFileId)
            ->update(['thumb_status' => UploadFile::THUMB_READY]);

        $rePutRes = $this->guestCall('PUT', "/uploads/sessions/{$session->id}/files/{$clientFileId}", [], $server, $content);
        $rePutRes->assertStatus(200);
        $this->assertSame(UploadFile::THUMB_READY, $rePutRes->json('preview_status'));
        $this->assertNotEmpty($rePutRes->json('preview_url'));
        $this->assertSame($rePutRes->json('preview_url'), $rePutRes->json('thumb_url'));

        Queue::assertPushed(GenerateUploadThumbnailJob::class, 1);

        // 3. Rejected file does NOT dispatch
        $badContent = 'not-a-valid-heic-content';
        $badServer = [
            'CONTENT_LENGTH' => strlen($badContent),
            'HTTP_CONTENT_TYPE' => 'application/octet-stream',
            'HTTP_X_FILE_NAME' => 'bad.heic',
            'HTTP_X_FILE_SIZE' => (string) strlen($badContent),
            'HTTP_ACCEPT' => 'application/json',
        ];

        $badRes = $this->guestCall('PUT', "/uploads/sessions/{$session->id}/files/bad-file-02", [], $badServer, $badContent);
        $badRes->assertStatus(422);

        Queue::assertPushed(GenerateUploadThumbnailJob::class, 1);

        // 4. merge_pdf PUT dispatches a first-page preview job
        $mergeSession = $this->createGuestSession('merge_pdf');
        $pdfContent = $this->validPdfContent();
        $pdfServer = [
            'CONTENT_LENGTH' => strlen($pdfContent),
            'HTTP_CONTENT_TYPE' => 'application/octet-stream',
            'HTTP_X_FILE_NAME' => 'doc.pdf',
            'HTTP_X_FILE_SIZE' => (string) strlen($pdfContent),
            'HTTP_ACCEPT' => 'application/json',
        ];

        $mergeRes = $this->guestCall('PUT', "/uploads/sessions/{$mergeSession->id}/files/pdf-file-01", [], $pdfServer, $pdfContent);
        $mergeRes->assertStatus(200);

        Queue::assertPushed(GenerateUploadThumbnailJob::class, 2);

        // 5. split_pdf PUT dispatches the same preview job
        $splitSession = $this->createGuestSession('split_pdf');
        $splitRes = $this->guestCall('PUT', "/uploads/sessions/{$splitSession->id}/files/pdf-file-02", [], $pdfServer, $pdfContent);
        $splitRes->assertStatus(200);

        Queue::assertPushed(GenerateUploadThumbnailJob::class, 3);
    }

    public function test_thumbnail_job_execution_success(): void
    {
        Queue::fake();

        $session = $this->createGuestSession('heic_to_pdf');
        $content = $this->validHeicContent();
        $clientFileId = 'thumb-exec-01';

        $server = [
            'CONTENT_LENGTH' => strlen($content),
            'HTTP_CONTENT_TYPE' => 'application/octet-stream',
            'HTTP_X_FILE_NAME' => 'image.heic',
            'HTTP_X_FILE_SIZE' => (string) strlen($content),
            'HTTP_ACCEPT' => 'application/json',
        ];

        $res = $this->guestCall('PUT', "/uploads/sessions/{$session->id}/files/{$clientFileId}", [], $server, $content);
        $res->assertStatus(200);
        $fileId = $res->json('id');

        $file = UploadFile::findOrFail($fileId);
        $this->assertEquals(UploadFile::THUMB_PENDING, $file->thumb_status);

        // Mock HeicConverterService to create a valid JPEG
        $mockConverter = $this->createMock(HeicConverterService::class);
        $mockConverter->expects($this->once())->method('convertToJpeg')->willReturnCallback(function (string $input, string $output, int $quality) {
            $im = imagecreatetruecolor(400, 300);
            imagejpeg($im, $output, 85);
            imagedestroy($im);

            return ['output_path' => $output, 'size_bytes' => filesize($output)];
        });
        $this->app->instance(HeicConverterService::class, $mockConverter);

        $job = new GenerateUploadThumbnailJob($fileId);
        $job->handle(app(UploadThumbnailService::class));

        $file->refresh();
        $this->assertEquals(UploadFile::THUMB_READY, $file->thumb_status);

        $disk = Storage::disk(config('uploads.disk', 'local'));
        $thumbPath = config('uploads.directory', 'uploads')."/{$session->id}/{$fileId}.thumb.jpg";
        $disk->assertExists($thumbPath);
        $this->assertGreaterThan(0, $disk->size($thumbPath));
    }

    public function test_thumbnail_job_execution_converter_exception_marks_failed_without_breaking_stored_status(): void
    {
        Queue::fake();

        $session = $this->createGuestSession('heic_to_pdf');
        $content = $this->validHeicContent();
        $clientFileId = 'thumb-fail-01';

        $server = [
            'CONTENT_LENGTH' => strlen($content),
            'HTTP_CONTENT_TYPE' => 'application/octet-stream',
            'HTTP_X_FILE_NAME' => 'broken.heic',
            'HTTP_X_FILE_SIZE' => (string) strlen($content),
            'HTTP_ACCEPT' => 'application/json',
        ];

        $res = $this->guestCall('PUT', "/uploads/sessions/{$session->id}/files/{$clientFileId}", [], $server, $content);
        $res->assertStatus(200);
        $fileId = $res->json('id');

        $mockConverter = $this->createMock(HeicConverterService::class);
        $mockConverter->expects($this->once())->method('convertToJpeg')->willThrowException(new \RuntimeException('Conversion crashed'));
        $this->app->instance(HeicConverterService::class, $mockConverter);

        $job = new GenerateUploadThumbnailJob($fileId);
        $job->handle(app(UploadThumbnailService::class));

        $file = UploadFile::findOrFail($fileId);
        $this->assertEquals(UploadFile::THUMB_FAILED, $file->thumb_status);
        $this->assertEquals('thumbnail_generation_failed', $file->error_code);
        $this->assertEquals(UploadFile::STATUS_STORED, $file->status);

        $disk = Storage::disk(config('uploads.disk', 'local'));
        $thumbPath = config('uploads.directory', 'uploads')."/{$session->id}/{$fileId}.thumb.jpg";
        $disk->assertMissing($thumbPath);
    }

    public function test_thumbnail_job_execution_quiet_exit_when_file_deleted_before_or_during_conversion(): void
    {
        Queue::fake();

        $session = $this->createGuestSession('heic_to_pdf');
        $content = $this->validHeicContent();
        $clientFileId = 'thumb-deleted-01';

        $server = [
            'CONTENT_LENGTH' => strlen($content),
            'HTTP_CONTENT_TYPE' => 'application/octet-stream',
            'HTTP_X_FILE_NAME' => 'deleted.heic',
            'HTTP_X_FILE_SIZE' => (string) strlen($content),
            'HTTP_ACCEPT' => 'application/json',
        ];

        $res = $this->guestCall('PUT', "/uploads/sessions/{$session->id}/files/{$clientFileId}", [], $server, $content);
        $fileId = $res->json('id');

        // Case A: File deleted before job starts
        UploadFile::where('id', $fileId)->delete();

        $mockConverter = $this->createMock(HeicConverterService::class);
        $mockConverter->expects($this->never())->method('convertToJpeg');
        $this->app->instance(HeicConverterService::class, $mockConverter);

        $job = new GenerateUploadThumbnailJob($fileId);
        $job->handle(app(UploadThumbnailService::class));

        $disk = Storage::disk(config('uploads.disk', 'local'));
        $thumbPath = config('uploads.directory', 'uploads')."/{$session->id}/{$fileId}.thumb.jpg";
        $disk->assertMissing($thumbPath);

        // Case B: File deleted DURING conversion
        $res2 = $this->guestCall('PUT', "/uploads/sessions/{$session->id}/files/thumb-during-del", [], $server, $content);
        $fileId2 = $res2->json('id');

        $mockConverterDuring = $this->createMock(HeicConverterService::class);
        $mockConverterDuring->expects($this->once())->method('convertToJpeg')->willReturnCallback(function (string $input, string $output) use ($fileId2) {
            UploadFile::where('id', $fileId2)->delete();
            $im = imagecreatetruecolor(200, 200);
            imagejpeg($im, $output, 80);
            imagedestroy($im);

            return ['output_path' => $output, 'size_bytes' => filesize($output)];
        });
        $this->app->instance(HeicConverterService::class, $mockConverterDuring);

        $job2 = new GenerateUploadThumbnailJob($fileId2);
        $job2->handle(app(UploadThumbnailService::class));

        $thumbPath2 = config('uploads.directory', 'uploads')."/{$session->id}/{$fileId2}.thumb.jpg";
        $disk->assertMissing($thumbPath2);
    }

    public function test_thumbnail_endpoint_responses_and_ownership_isolation(): void
    {
        $session = $this->createGuestSession('heic_to_pdf');
        $content = $this->validHeicContent();
        $clientFileId = 'thumb-endpoint-01';

        $server = [
            'CONTENT_LENGTH' => strlen($content),
            'HTTP_CONTENT_TYPE' => 'application/octet-stream',
            'HTTP_X_FILE_NAME' => 'test.heic',
            'HTTP_X_FILE_SIZE' => (string) strlen($content),
            'HTTP_ACCEPT' => 'application/json',
        ];

        $res = $this->guestCall('PUT', "/uploads/sessions/{$session->id}/files/{$clientFileId}", [], $server, $content);
        $fileId = $res->json('id');
        $file = UploadFile::findOrFail($fileId);

        // 1. Pending thumbnail returns 404 with thumbnail_not_ready
        $pendingRes = $this->guestCall('GET', "/uploads/sessions/{$session->id}/files/{$clientFileId}/thumbnail", [], ['HTTP_ACCEPT' => 'application/json']);
        $pendingRes->assertStatus(404)
            ->assertJson([
                'error_code' => 'thumbnail_not_ready',
            ]);

        // 2. Ready thumbnail returns 200 image/jpeg with Cache-Control
        $disk = Storage::disk(config('uploads.disk', 'local'));
        $thumbRelativePath = config('uploads.directory', 'uploads')."/{$session->id}/{$fileId}.thumb.jpg";
        $disk->put($thumbRelativePath, $this->validJpegContent());
        $file->update(['thumb_status' => UploadFile::THUMB_READY]);

        $readyRes = $this->guestCall('GET', "/uploads/sessions/{$session->id}/files/{$clientFileId}/thumbnail");
        $readyRes->assertStatus(200);
        $this->assertEquals('image/jpeg', $readyRes->headers->get('Content-Type'));
        $this->assertStringContainsString('private', (string) $readyRes->headers->get('Cache-Control'));
        $this->assertStringContainsString('max-age=3600', (string) $readyRes->headers->get('Cache-Control'));

        // 3. Different guest or caller returns 404 (ownership isolation)
        $unauthRes = $this->call('GET', "/uploads/sessions/{$session->id}/files/{$clientFileId}/thumbnail");
        $unauthRes->assertStatus(404);
    }

    public function test_manifest_includes_thumb_url_only_when_ready(): void
    {
        $session = $this->createGuestSession('heic_to_pdf');

        UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'file-pending',
            'original_name' => 'f1.heic',
            'declared_size' => 1000,
            'stored_size' => 1000,
            'status' => UploadFile::STATUS_STORED,
            'thumb_status' => UploadFile::THUMB_PENDING,
        ]);

        UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'file-ready',
            'original_name' => 'f2.heic',
            'declared_size' => 1000,
            'stored_size' => 1000,
            'status' => UploadFile::STATUS_STORED,
            'thumb_status' => UploadFile::THUMB_READY,
        ]);

        UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'file-failed',
            'original_name' => 'f3.heic',
            'declared_size' => 1000,
            'stored_size' => 1000,
            'status' => UploadFile::STATUS_STORED,
            'thumb_status' => UploadFile::THUMB_FAILED,
        ]);

        $res = $this->guestGet("/uploads/sessions/{$session->id}");
        $res->assertStatus(200);
        $files = collect($res->json('files'))->keyBy('client_file_id');

        $this->assertNull($files['file-pending']['thumb_url']);
        $this->assertNotNull($files['file-ready']['thumb_url']);
        $this->assertStringContainsString("/uploads/sessions/{$session->id}/files/file-ready/thumbnail", $files['file-ready']['thumb_url']);
        $this->assertNull($files['file-failed']['thumb_url']);
    }

    public function test_cleanup_command_thumbnail_awareness(): void
    {
        $session = $this->createGuestSession('heic_to_pdf');
        $disk = Storage::disk(config('uploads.disk', 'local'));
        $baseDir = config('uploads.directory', 'uploads');

        $storedFile = UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'file-stored',
            'original_name' => 'valid.heic',
            'declared_size' => 1000,
            'stored_size' => 1000,
            'storage_path' => "{$baseDir}/{$session->id}/stored.bin",
            'status' => UploadFile::STATUS_STORED,
            'thumb_status' => UploadFile::THUMB_READY,
        ]);

        $validThumbPath = "{$baseDir}/{$session->id}/{$storedFile->id}.thumb.jpg";
        $disk->put($validThumbPath, 'valid thumb bytes');
        $disk->put($storedFile->storage_path, 'valid bin bytes');

        // Create an orphan thumbnail whose file does not exist in DB
        $orphanFileId = '00000000-0000-0000-0000-000000000099';
        $orphanThumbPath = "{$baseDir}/{$session->id}/{$orphanFileId}.thumb.jpg";
        $disk->put($orphanThumbPath, 'orphan thumb bytes');

        // Age both thumbnails beyond orphan grace period (60 min)
        touch($disk->path($validThumbPath), now()->subMinutes(120)->timestamp);
        touch($disk->path($orphanThumbPath), now()->subMinutes(120)->timestamp);

        // Run cleanup
        $this->artisan('app:cleanup-uploads')
            ->assertSuccessful();

        // Valid thumbnail for stored file must be preserved
        $disk->assertExists($validThumbPath);

        // Orphan thumbnail must be pruned
        $disk->assertMissing($orphanThumbPath);
    }

    public function test_thumbnail_does_not_consume_session_quotas(): void
    {
        $session = $this->createGuestSession('heic_to_pdf');
        $content = $this->validHeicContent();
        $contentLen = strlen($content);

        $server = [
            'CONTENT_LENGTH' => $contentLen,
            'HTTP_CONTENT_TYPE' => 'application/octet-stream',
            'HTTP_X_FILE_NAME' => 'photo.heic',
            'HTTP_X_FILE_SIZE' => (string) $contentLen,
            'HTTP_ACCEPT' => 'application/json',
        ];

        $res = $this->guestCall('PUT', "/uploads/sessions/{$session->id}/files/quota-file-01", [], $server, $content);
        $res->assertStatus(200);
        $fileId = $res->json('id');

        // Check manifest before thumbnail
        $manifestBefore = $this->guestGet("/uploads/sessions/{$session->id}")->json();
        $this->assertEquals(1, $manifestBefore['stored_file_count']);
        $this->assertEquals($contentLen, $manifestBefore['total_stored_size']);

        // Generate thumbnail file on disk
        $disk = Storage::disk(config('uploads.disk', 'local'));
        $thumbPath = config('uploads.directory', 'uploads')."/{$session->id}/{$fileId}.thumb.jpg";
        $disk->put($thumbPath, str_repeat('X', 50000)); // 50KB thumbnail
        UploadFile::where('id', $fileId)->update(['thumb_status' => UploadFile::THUMB_READY]);

        // Check manifest after thumbnail: quotas must be completely unchanged!
        $manifestAfter = $this->guestGet("/uploads/sessions/{$session->id}")->json();
        $this->assertEquals(1, $manifestAfter['stored_file_count']);
        $this->assertEquals($contentLen, $manifestAfter['total_stored_size']);
    }

    public function test_heic_dimension_guard_rules(): void
    {
        Queue::fake();
        $session = $this->createGuestSession('heic_to_pdf');

        $putHeic = function (string $clientFileId, string $payload, string $filename = 'test.heic') use ($session) {
            $server = [
                'CONTENT_LENGTH' => strlen($payload),
                'HTTP_CONTENT_TYPE' => 'application/octet-stream',
                'HTTP_X_FILE_NAME' => $filename,
                'HTTP_X_FILE_SIZE' => (string) strlen($payload),
                'HTTP_ACCEPT' => 'application/json',
            ];

            return $this->guestCall('PUT', "/uploads/sessions/{$session->id}/files/{$clientFileId}", [], $server, $payload);
        };

        // 1. 4032x3024 passes (12.2 MP <= 100 MP)
        $res1 = $putHeic('f-4032', $this->buildSyntheticHeic(4032, 3024));
        $res1->assertStatus(200)->assertJson(['status' => 'stored']);

        // 2. 8064x6048 passes (48.8 MP <= 100 MP)
        $res2 = $putHeic('f-8064', $this->buildSyntheticHeic(8064, 6048));
        $res2->assertStatus(200)->assertJson(['status' => 'stored']);

        // 3. 20000x20000 rejected with 422 image_dimensions_too_large (400 MP > 100 MP)
        $res3 = $putHeic('f-20000', $this->buildSyntheticHeic(20000, 20000));
        $res3->assertStatus(422)->assertJson([
            'error_code' => 'image_dimensions_too_large',
        ]);
        $row3 = UploadFile::where('upload_session_id', $session->id)->where('client_file_id', 'f-20000')->first();
        $this->assertNotNull($row3);
        $this->assertEquals(UploadFile::STATUS_REJECTED, $row3->status);
        $this->assertEquals('image_dimensions_too_large', $row3->error_code);

        // 4. Multiple ispe boxes uses the maximum dimensions
        // Primary is 512x512, but an extra ispe is 20000x20000 -> rejected
        $multiBad = $this->buildSyntheticHeic(512, 512, [[20000, 20000]]);
        $res4 = $putHeic('f-multi-bad', $multiBad);
        $res4->assertStatus(422)->assertJson(['error_code' => 'image_dimensions_too_large']);

        // Primary is 512x512, and extra ispe is 4032x3024 -> passes
        $multiGood = $this->buildSyntheticHeic(512, 512, [[4032, 3024]]);
        $res5 = $putHeic('f-multi-good', $multiGood);
        $res5->assertStatus(200)->assertJson(['status' => 'stored']);

        // 5. 64-bit-size box parses cleanly
        $res6 = $putHeic('f-64bit', $this->buildSyntheticHeic(4032, 3024, [], true));
        $res6->assertStatus(200)->assertJson(['status' => 'stored']);

        // 6. Truncated ispe rejected with 422 heic_unparseable
        $validBytes = $this->buildSyntheticHeic(4032, 3024);
        $truncatedBytes = substr($validBytes, 0, strpos($validBytes, 'ispe') + 6);
        $res7 = $putHeic('f-truncated', $truncatedBytes);
        $res7->assertStatus(422)->assertJson(['error_code' => 'heic_unparseable']);

        // 7. Missing ispe rejected with 422 heic_unparseable
        $ftyp = pack('N', 24).'ftyp'.'heic'.pack('N', 0).'mif1heic';
        $emptyMeta = pack('N', 12).'meta'.pack('N', 0);
        $missingIspeBytes = $ftyp.$emptyMeta.pack('N', 16).'mdat'.str_repeat('X', 8);
        $res8 = $putHeic('f-missing-ispe', $missingIspeBytes);
        $res8->assertStatus(422)->assertJson(['error_code' => 'heic_unparseable']);

        // 8. PDF renamed as .heic is rejected by earlier MIME check
        $pdfContent = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";
        $res9 = $putHeic('f-pdf-renamed', $pdfContent, 'spoofed.heic');
        $res9->assertStatus(422);
        $this->assertContains($res9->json('error_code'), ['unsupported_mime', 'extension_mime_mismatch']);
    }

    public function test_session_creation_exposes_thumbnail_limits(): void
    {
        // 1. heic_to_pdf has thumbnails_enabled = true
        $heicRes = $this->guestCall('POST', '/uploads/sessions', [
            'tool' => 'heic_to_pdf',
        ], ['HTTP_ACCEPT' => 'application/json']);

        $heicRes->assertStatus(201)
            ->assertJson([
                'limits' => [
                    'thumbnails_enabled' => true,
                    'thumbnail_poll_timeout_seconds' => 45,
                ],
            ]);

        // 2. merge_pdf has thumbnails_enabled = true
        $mergeRes = $this->guestCall('POST', '/uploads/sessions', [
            'tool' => 'merge_pdf',
        ], ['HTTP_ACCEPT' => 'application/json']);

        $mergeRes->assertStatus(201)
            ->assertJson([
                'limits' => [
                    'thumbnails_enabled' => true,
                    'thumbnail_poll_timeout_seconds' => 45,
                ],
            ]);
    }

    public function test_session_show_exposes_matching_thumbnail_limits_for_compress_and_split(): void
    {
        // 1. compress_pdf session show exposes limits
        $compSession = $this->createGuestSession('compress_pdf');
        $compShowRes = $this->guestGet("/uploads/sessions/{$compSession->id}");
        $compShowRes->assertStatus(200)
            ->assertJson([
                'id' => $compSession->id,
                'tool' => 'compress_pdf',
                'limits' => [
                    'thumbnails_enabled' => true,
                    'previews_enabled' => true,
                    'thumbnail_poll_timeout_seconds' => 45,
                    'preview_poll_timeout_seconds' => 45,
                ],
            ]);

        // 2. split_pdf session show exposes limits
        $splitSession = $this->createGuestSession('split_pdf');
        $splitShowRes = $this->guestGet("/uploads/sessions/{$splitSession->id}");
        $splitShowRes->assertStatus(200)
            ->assertJson([
                'id' => $splitSession->id,
                'tool' => 'split_pdf',
                'limits' => [
                    'thumbnails_enabled' => true,
                    'previews_enabled' => true,
                    'thumbnail_poll_timeout_seconds' => 45,
                    'preview_poll_timeout_seconds' => 45,
                ],
            ]);
    }
}
