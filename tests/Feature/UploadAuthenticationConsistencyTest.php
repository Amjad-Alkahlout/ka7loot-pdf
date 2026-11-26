<?php

namespace Tests\Feature;

use App\Exceptions\InvalidClerkSessionException;
use App\Exceptions\DailyQuotaExceededException;
use App\Livewire\Tools\HeicToPdfComponent;
use App\Livewire\Tools\JpgToPdfComponent;
use App\Livewire\Tools\MergePdfComponent;
use App\Models\DailyFileQuota;
use App\Models\FileJob;
use App\Models\FileQuotaReservation;
use App\Models\UploadFile;
use App\Models\UploadSession;
use App\Models\User;
use App\Services\Auth\ClerkSessionService;
use App\Services\File\DailyFileQuotaService;
use App\Services\Upload\UploadSessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

class UploadAuthenticationConsistencyTest extends TestCase
{
    use RefreshDatabase;

    protected string $disk = 'local';

    protected function setUp(): void
    {
        parent::setUp();

        $this->disk = config('uploads.disk', 'local');
        Storage::fake($this->disk);
        Storage::fake(config('fileprocessor.storage.disk', 'local'));

        Config::set('clerk.jwt_key', null);
        Config::set('clerk.issuer', 'https://test.clerk.accounts.dev');
        Config::set('clerk.authorized_parties', ['http://localhost:8000']);
        Config::set('fileprocessor.daily_quota.guest', 20);
        Config::set('fileprocessor.daily_quota.authenticated', 50);
        Config::set('uploads.drivers.heic_to_pdf', 'api');
        Config::set('uploads.driver_heic_to_pdf', 'api');
    }

    protected function buildSyntheticHeic(int $w = 4032, int $h = 3024): string
    {
        $ftyp = pack('N', 24).'ftyp'.'heic'.pack('N', 0).'mif1heic';
        $ispePayload = pack('N', 20).'ispe'.pack('N', 0).pack('NN', $w, $h);
        $ipco = pack('N', 8 + strlen($ispePayload)).'ipco'.$ispePayload;
        $iprp = pack('N', 8 + strlen($ipco)).'iprp'.$ipco;
        $meta = pack('N', 12 + strlen($iprp)).'meta'.pack('N', 0).$iprp;

        return $ftyp.$meta.pack('N', 16).'mdat'.str_repeat('X', 8);
    }

    protected function buildSyntheticJpeg(): string
    {
        return "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x01\x00\x60\x00\x60\x00\x00\xFF\xDB\x00C\x00\x08\x06\x06\x07\x06\x05\x08\x07\x07\x07\x09\x09\x08\x0A\x0C\x14\x0D\x0C\x0B\x0B\x0C\x19\x12\x13\x0F\x14\x1D\x1A\x1F\x1E\x1D\x1A\x1C\x1C $.' \",#\x1C\x1C(7),01444\x1F'9=82<.342\xFF\xC0\x00\x0B\x08\x00\x0A\x00\x0A\x01\x01\x11\x00\xFF\xDA\x00\x08\x01\x01\x00\x00?\x00\xBF\x00\xFF\xD9";
    }

    protected function buildSyntheticPdf(): string
    {
        return "%PDF-1.4\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] >>\nendobj\nxref\n0 4\n0000000000 65535 f \n0000000010 00000 n \n0000000060 00000 n \n0000000117 00000 n \ntrailer\n<< /Size 4 /Root 1 0 R >>\nstartxref\n190\n%%EOF\n";
    }

    public function test_valid_clerk_cookie_jwt_receives_authenticated_50_files_quota(): void
    {
        $service = Mockery::mock(ClerkSessionService::class);
        $service->shouldReceive('token')->zeroOrMoreTimes()->andReturn('valid-cookie-jwt');
        $service->shouldReceive('resolve')->with('valid-cookie-jwt')->andReturn([
            'subject' => 'clerk_cookie_user_50',
            'claims' => new \stdClass,
            'email' => 'cookie_user@example.com',
            'name' => 'Cookie User',
        ]);
        $this->app->instance(ClerkSessionService::class, $service);

        $response = $this->withUnencryptedCookie('__session', 'valid-cookie-jwt')
            ->postJson('/uploads/sessions', ['tool' => 'heic_to_pdf']);

        $response->assertStatus(201)
            ->assertJson([
                'limits' => [
                    'max_files' => 50,
                ],
            ]);

        $sessionId = $response->json('id');
        $this->assertDatabaseHas('upload_sessions', [
            'id' => $sessionId,
            'max_files' => 50,
            'guest_key' => null,
        ]);

        $createdSession = UploadSession::find($sessionId);
        $this->assertNotNull($createdSession->user_id);
    }

    public function test_valid_clerk_bearer_jwt_receives_authenticated_50_files_quota(): void
    {
        $service = Mockery::mock(ClerkSessionService::class);
        $service->shouldReceive('token')->zeroOrMoreTimes()->andReturn('valid-bearer-jwt');
        $service->shouldReceive('resolve')->with('valid-bearer-jwt')->andReturn([
            'subject' => 'clerk_bearer_user_50',
            'claims' => new \stdClass,
            'email' => 'bearer_user@example.com',
            'name' => 'Bearer User',
        ]);
        $this->app->instance(ClerkSessionService::class, $service);

        $response = $this->withHeader('Authorization', 'Bearer valid-bearer-jwt')
            ->postJson('/uploads/sessions', ['tool' => 'heic_to_pdf']);

        $response->assertStatus(201)
            ->assertJson([
                'limits' => [
                    'max_files' => 50,
                ],
            ]);

        $sessionId = $response->json('id');
        $this->assertDatabaseHas('upload_sessions', [
            'id' => $sessionId,
            'max_files' => 50,
            'guest_key' => null,
        ]);
    }

    public function test_missing_credentials_resolves_as_guest_with_20_files_quota(): void
    {
        $response = $this->postJson('/uploads/sessions', ['tool' => 'heic_to_pdf']);

        $response->assertStatus(201)
            ->assertJson([
                'limits' => [
                    'max_files' => 20,
                ],
            ]);

        $sessionId = $response->json('id');
        $this->assertDatabaseHas('upload_sessions', [
            'id' => $sessionId,
            'user_id' => null,
            'max_files' => 20,
        ]);

        $createdSession = UploadSession::find($sessionId);
        $this->assertNotNull($createdSession->guest_key);
    }

    public function test_invalid_jwt_returns_401_and_is_never_downgraded_to_guest(): void
    {
        $service = Mockery::mock(ClerkSessionService::class);
        $service->shouldReceive('token')->zeroOrMoreTimes()->andReturn('invalid-tampered-token');
        $service->shouldReceive('resolve')->with('invalid-tampered-token')
            ->andThrow(new InvalidClerkSessionException('Token signature invalid'));
        $this->app->instance(ClerkSessionService::class, $service);

        $response = $this->withUnencryptedCookie('__session', 'invalid-tampered-token')
            ->postJson('/uploads/sessions', ['tool' => 'heic_to_pdf']);

        $response->assertStatus(401);
    }

    public function test_expired_jwt_returns_401_and_is_never_downgraded_to_guest(): void
    {
        $service = Mockery::mock(ClerkSessionService::class);
        $service->shouldReceive('token')->zeroOrMoreTimes()->andReturn('expired-token');
        $service->shouldReceive('resolve')->with('expired-token')
            ->andThrow(new InvalidClerkSessionException('Token expired'));
        $this->app->instance(ClerkSessionService::class, $service);

        $response = $this->withHeader('Authorization', 'Bearer expired-token')
            ->postJson('/uploads/sessions', ['tool' => 'heic_to_pdf']);

        $response->assertStatus(401);
    }

    public function test_same_authenticated_user_owns_session_across_endpoints(): void
    {
        $user = User::factory()->create(['clerk_id' => 'user_owner_consistent']);

        $service = Mockery::mock(ClerkSessionService::class);
        $service->shouldReceive('token')->zeroOrMoreTimes()->andReturn('valid-token');
        $service->shouldReceive('resolve')->zeroOrMoreTimes()->with('valid-token')->andReturn([
            'subject' => 'user_owner_consistent',
            'claims' => new \stdClass,
            'email' => $user->email,
            'name' => $user->name,
        ]);
        $this->app->instance(ClerkSessionService::class, $service);

        // 1. Create session as User A
        $createRes = $this->withHeader('Authorization', 'Bearer valid-token')
            ->postJson('/uploads/sessions', ['tool' => 'heic_to_pdf']);
        $createRes->assertStatus(201);
        $sessionId = $createRes->json('id');

        // 2. GET manifest as User A
        $manifestRes = $this->withHeader('Authorization', 'Bearer valid-token')
            ->getJson("/uploads/sessions/{$sessionId}");
        $manifestRes->assertOk()->assertJson(['id' => $sessionId]);

        // 3. DELETE file idempotently as User A
        $deleteFileRes = $this->withHeader('Authorization', 'Bearer valid-token')
            ->deleteJson("/uploads/sessions/{$sessionId}/files/nonexistent");
        $deleteFileRes->assertNoContent();

        // 4. DELETE session as User A
        $deleteRes = $this->withHeader('Authorization', 'Bearer valid-token')
            ->deleteJson("/uploads/sessions/{$sessionId}");
        $deleteRes->assertNoContent();
    }

    public function test_cross_user_session_access_is_denied(): void
    {
        $userA = User::factory()->create(['clerk_id' => 'user_a']);
        $userB = User::factory()->create(['clerk_id' => 'user_b']);

        // Session created by User A
        $session = UploadSession::create([
            'user_id' => $userA->id,
            'guest_key' => null,
            'tool' => 'heic_to_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 26214400,
            'expires_at' => now()->addMinutes(120),
        ]);

        // User B attempts to access User A's session
        $this->actingAs($userB)
            ->getJson("/uploads/sessions/{$session->id}")
            ->assertStatus(404)
            ->assertJson(['error_code' => 'session_not_found']);

        // Guest attempts to access User A's session
        $this->getJson("/uploads/sessions/{$session->id}")
            ->assertStatus(404)
            ->assertJson(['error_code' => 'session_not_found']);
    }

    public function test_user_logging_out_invalidates_session_access(): void
    {
        $user = User::factory()->create(['clerk_id' => 'user_logout_test']);

        $session = UploadSession::create([
            'user_id' => $user->id,
            'guest_key' => null,
            'tool' => 'heic_to_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 26214400,
            'expires_at' => now()->addMinutes(120),
        ]);

        // User is logged in
        $this->actingAs($user)
            ->getJson("/uploads/sessions/{$session->id}")
            ->assertOk();

        // User logs out
        $this->post('/auth/logout')->assertRedirect('/');

        // Subsequent request without auth cannot access User A's session
        $this->getJson("/uploads/sessions/{$session->id}")
            ->assertStatus(404)
            ->assertJson(['error_code' => 'session_not_found']);
    }

    public function test_livewire_commit_binds_to_authenticated_user(): void
    {
        $user = User::factory()->create(['clerk_id' => 'user_livewire_commit']);

        $disk = Storage::disk($this->disk);
        $directory = config('uploads.directory', 'uploads').'/test-session-auth';

        $session = UploadSession::create([
            'id' => 'test-session-auth',
            'user_id' => $user->id,
            'guest_key' => null,
            'tool' => 'heic_to_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 26214400,
            'expires_at' => now()->addMinutes(120),
        ]);

        $heicContent = $this->buildSyntheticHeic();
        $file = UploadFile::create([
            'upload_session_id' => $session->id,
            'client_file_id' => 'auth-client-1',
            'attempt_token' => 'attempt-token-1',
            'original_name' => 'sample.heic',
            'declared_size' => strlen($heicContent),
            'stored_size' => strlen($heicContent),
            'status' => UploadFile::STATUS_STORED,
            'detected_mime' => 'image/heic',
            'storage_path' => "{$directory}/auth.bin",
        ]);
        $disk->put("{$directory}/auth.bin", $heicContent);

        $testable = Livewire::actingAs($user)
            ->test(HeicToPdfComponent::class)
            ->call('commitApiUpload', $session->id, ['auth-client-1']);

        $jobId = $testable->get('fileJobId');
        $this->assertNotNull($jobId);

        $job = FileJob::where('user_id', $user->id)->first();
        $this->assertNotNull($job);
        $this->assertSame($user->id, $job->user_id);

        $reservation = FileQuotaReservation::where('file_job_id', $job->id)->first();
        $this->assertNotNull($reservation);
        $this->assertSame('user', $reservation->subject_type);
        $this->assertSame($user->id, $reservation->user_id);
    }

    public function test_authenticated_ownership_and_lifecycle_across_all_tools(): void
    {
        $userA = User::factory()->create(['clerk_id' => 'user_lifecycle_a']);
        $userB = User::factory()->create(['clerk_id' => 'user_lifecycle_b']);

        $tools = [
            'heic_to_pdf' => ['name' => 'sample.heic', 'data' => $this->buildSyntheticHeic(), 'mime' => 'image/heic'],
            'jpg_to_pdf' => ['name' => 'sample.jpg', 'data' => $this->buildSyntheticJpeg(), 'mime' => 'image/jpeg'],
            'merge_pdf' => ['name' => 'sample.pdf', 'data' => $this->buildSyntheticPdf(), 'mime' => 'application/pdf'],
        ];

        foreach ($tools as $toolKey => $toolData) {
            // 1. User A creates session
            $createRes = $this->actingAs($userA)
                ->postJson('/uploads/sessions', ['tool' => $toolKey]);

            $createRes->assertStatus(201)
                ->assertJson(['limits' => ['max_files' => 50]]);

            $sessionId = $createRes->json('id');
            $this->assertDatabaseHas('upload_sessions', [
                'id' => $sessionId,
                'user_id' => $userA->id,
                'guest_key' => null,
                'max_files' => 50,
                'tool' => $toolKey,
            ]);

            // 2. User A uploads a chunk file (PUT)
            $putRes = $this->actingAs($userA)
                ->call(
                    'PUT',
                    "/uploads/sessions/{$sessionId}/files/file-1",
                    [],
                    [],
                    [],
                    [
                        'CONTENT_TYPE' => 'application/octet-stream',
                        'HTTP_CONTENT_LENGTH' => strlen($toolData['data']),
                        'HTTP_X_FILE_NAME' => rawurlencode($toolData['name']),
                        'HTTP_X_FILE_SIZE' => strlen($toolData['data']),
                        'HTTP_X_CLIENT_FILE_ID' => 'file-1',
                        'HTTP_X_FILE_LAST_MODIFIED' => 1700000000000,
                        'HTTP_ATTEMPT_TOKEN' => 'att-1',
                    ],
                    $toolData['data']
                );
            $putRes->assertStatus(200);

            // 3. User A can GET manifest
            $this->actingAs($userA)
                ->getJson("/uploads/sessions/{$sessionId}")
                ->assertOk()
                ->assertJson(['id' => $sessionId]);

            // 4. Cross-User B access is denied across all endpoints
            $this->actingAs($userB)
                ->getJson("/uploads/sessions/{$sessionId}")
                ->assertStatus(404)
                ->assertJson(['error_code' => 'session_not_found']);

            $this->actingAs($userB)
                ->call(
                    'PUT',
                    "/uploads/sessions/{$sessionId}/files/file-2",
                    [],
                    [],
                    [],
                    [
                        'CONTENT_TYPE' => 'application/octet-stream',
                        'HTTP_CONTENT_LENGTH' => strlen($toolData['data']),
                        'HTTP_X_FILE_NAME' => rawurlencode($toolData['name']),
                    ],
                    $toolData['data']
                )
                ->assertStatus(404)
                ->assertJson(['error_code' => 'session_not_found']);

            $this->actingAs($userB)
                ->deleteJson("/uploads/sessions/{$sessionId}/files/file-1")
                ->assertStatus(404)
                ->assertJson(['error_code' => 'session_not_found']);

            $this->actingAs($userB)
                ->deleteJson("/uploads/sessions/{$sessionId}")
                ->assertStatus(404)
                ->assertJson(['error_code' => 'session_not_found']);

            // 5. User A can delete file and session
            $this->actingAs($userA)
                ->deleteJson("/uploads/sessions/{$sessionId}/files/file-1")
                ->assertNoContent();

            $this->actingAs($userA)
                ->deleteJson("/uploads/sessions/{$sessionId}")
                ->assertNoContent();
        }
    }

    public function test_guest_receives_20_files_limit_across_all_tools(): void
    {
        $tools = config('uploads.daily_quota_tools', ['heic_to_pdf']);

        foreach ($tools as $toolKey) {
            $response = $this->postJson('/uploads/sessions', ['tool' => $toolKey]);

            $response->assertStatus(201)
                ->assertJson([
                    'limits' => [
                        'max_files' => 20,
                    ],
                ]);

            $sessionId = $response->json('id');
            $this->assertDatabaseHas('upload_sessions', [
                'id' => $sessionId,
                'user_id' => null,
                'max_files' => 20,
                'tool' => $toolKey,
            ]);

            $created = UploadSession::find($sessionId);
            $this->assertNotNull($created->guest_key);
        }
    }

    public function test_livewire_commit_binds_to_authenticated_user_across_jpg_and_merge(): void
    {
        $user = User::factory()->create(['clerk_id' => 'user_jpg_merge_commit']);
        $disk = Storage::disk($this->disk);

        // JPG commit
        $jpgSession = UploadSession::create([
            'id' => 'session-jpg-auth',
            'user_id' => $user->id,
            'guest_key' => null,
            'tool' => 'jpg_to_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 26214400,
            'expires_at' => now()->addMinutes(120),
        ]);
        $jpgContent = $this->buildSyntheticJpeg();
        $jpgDir = config('uploads.directory', 'uploads').'/session-jpg-auth';
        UploadFile::create([
            'upload_session_id' => $jpgSession->id,
            'client_file_id' => 'jpg-client-1',
            'attempt_token' => 'att-jpg-1',
            'original_name' => 'photo.jpg',
            'declared_size' => strlen($jpgContent),
            'stored_size' => strlen($jpgContent),
            'status' => UploadFile::STATUS_STORED,
            'detected_mime' => 'image/jpeg',
            'storage_path' => "{$jpgDir}/file.bin",
        ]);
        $disk->put("{$jpgDir}/file.bin", $jpgContent);

        $testableJpg = Livewire::actingAs($user)
            ->test(JpgToPdfComponent::class)
            ->call('commitApiUpload', $jpgSession->id, ['jpg-client-1']);

        $jpgJobId = $testableJpg->get('fileJobId');
        $this->assertNotNull($jpgJobId);
        $jpgJob = FileJob::find($jpgJobId);
        $this->assertSame($user->id, $jpgJob->user_id);
        $jpgRes = FileQuotaReservation::where('file_job_id', $jpgJobId)->first();
        $this->assertNotNull($jpgRes);
        $this->assertSame('user', $jpgRes->subject_type);
        $this->assertSame($user->id, $jpgRes->user_id);

        // Merge commit
        $mergeSession = UploadSession::create([
            'id' => 'session-merge-auth',
            'user_id' => $user->id,
            'guest_key' => null,
            'tool' => 'merge_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 26214400,
            'expires_at' => now()->addMinutes(120),
        ]);
        $pdfContent = $this->buildSyntheticPdf();
        $mergeDir = config('uploads.directory', 'uploads').'/session-merge-auth';
        UploadFile::create([
            'upload_session_id' => $mergeSession->id,
            'client_file_id' => 'pdf-client-1',
            'attempt_token' => 'att-merge-1',
            'original_name' => 'doc1.pdf',
            'declared_size' => strlen($pdfContent),
            'stored_size' => strlen($pdfContent),
            'status' => UploadFile::STATUS_STORED,
            'detected_mime' => 'application/pdf',
            'storage_path' => "{$mergeDir}/f1.bin",
        ]);
        UploadFile::create([
            'upload_session_id' => $mergeSession->id,
            'client_file_id' => 'pdf-client-2',
            'attempt_token' => 'att-merge-2',
            'original_name' => 'doc2.pdf',
            'declared_size' => strlen($pdfContent),
            'stored_size' => strlen($pdfContent),
            'status' => UploadFile::STATUS_STORED,
            'detected_mime' => 'application/pdf',
            'storage_path' => "{$mergeDir}/f2.bin",
        ]);
        $disk->put("{$mergeDir}/f1.bin", $pdfContent);
        $disk->put("{$mergeDir}/f2.bin", $pdfContent);

        $testableMerge = Livewire::actingAs($user)
            ->test(MergePdfComponent::class)
            ->call('commitApiUpload', $mergeSession->id, ['pdf-client-1', 'pdf-client-2']);

        $mergeJobId = $testableMerge->get('fileJobId');
        $this->assertNotNull($mergeJobId);
        $mergeJob = FileJob::find($mergeJobId);
        $this->assertSame($user->id, $mergeJob->user_id);
        $mergeRes = FileQuotaReservation::where('file_job_id', $mergeJobId)->first();
        $this->assertNotNull($mergeRes);
        $this->assertSame('user', $mergeRes->subject_type);
        $this->assertSame($user->id, $mergeRes->user_id);
    }

    public function test_cross_user_cannot_commit_another_users_session(): void
    {
        $userA = User::factory()->create(['clerk_id' => 'user_owner_a']);
        $userB = User::factory()->create(['clerk_id' => 'user_intruder_b']);

        $session = UploadSession::create([
            'id' => 'session-protected-a',
            'user_id' => $userA->id,
            'guest_key' => null,
            'tool' => 'heic_to_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 26214400,
            'expires_at' => now()->addMinutes(120),
        ]);

        $component = Livewire::actingAs($userB)
            ->test(HeicToPdfComponent::class)
            ->call('commitApiUpload', $session->id, ['some-client-id']);

        $component->assertSet('jobStatus', 'failed');
        $this->assertNull($component->get('fileJobId'));
    }

    public function test_concurrent_commit_quota_safety_prevents_overcommit(): void
    {
        $user = User::factory()->create(['clerk_id' => 'user_concurrent_quota']);
        $quotaService = app(DailyFileQuotaService::class);

        // Daily limit is 50.
        $this->actingAs($user);

        // Job 1 reserves 30 units (created hook calls reserveForJob)
        $job1 = FileJob::create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'user_id' => $user->id,
            'tool_type' => \App\Enums\ToolType::HEIC_TO_PDF,
            'status' => \App\Enums\JobStatus::PENDING,
            'input_metadata' => ['files' => array_fill(0, 30, 'file.heic')],
        ]);

        $res1 = FileQuotaReservation::where('file_job_id', $job1->id)->first();
        $this->assertNotNull($res1);
        $this->assertSame(30, $res1->units);

        // Job 2 requests 25 units (30 + 25 = 55 > 50) -> must throw DailyQuotaExceededException
        $this->expectException(DailyQuotaExceededException::class);
        $job2 = FileJob::create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'user_id' => $user->id,
            'tool_type' => \App\Enums\ToolType::HEIC_TO_PDF,
            'status' => \App\Enums\JobStatus::PENDING,
            'input_metadata' => ['files' => array_fill(0, 25, 'file.heic')],
        ]);
    }

    public function test_valid_laravel_session_with_expired_clerk_cookie_allows_thumbnail_request_as_image_jpeg(): void
    {
        $user = User::factory()->create(['clerk_id' => 'user_clerk_thumb_test']);
        $this->actingAs($user);

        $sessionId = (string) \Illuminate\Support\Str::uuid();
        $session = UploadSession::create([
            'id' => $sessionId,
            'user_id' => $user->id,
            'tool' => 'merge_pdf',
            'status' => 'active',
            'max_files' => 50,
            'max_file_bytes' => 100 * 1024 * 1024,
            'max_total_bytes' => 500 * 1024 * 1024,
            'expires_at' => now()->addMinutes(60),
        ]);

        $fileId = (string) \Illuminate\Support\Str::uuid();
        $file = UploadFile::create([
            'id' => $fileId,
            'upload_session_id' => $session->id,
            'client_file_id' => 'client-file-thumb-1',
            'original_name' => 'document.pdf',
            'declared_size' => 1024,
            'stored_size' => 1024,
            'detected_mime' => 'application/pdf',
            'status' => UploadFile::STATUS_STORED,
            'thumb_status' => UploadFile::THUMB_READY,
            'storage_path' => 'uploads/'.$sessionId.'/'.$fileId.'.pdf',
        ]);

        $disk = Storage::disk($this->disk);
        $thumbPath = 'uploads/'.$sessionId.'/'.$fileId.'.thumb.jpg';
        $disk->put($thumbPath, $this->buildSyntheticJpeg());

        $service = Mockery::mock(ClerkSessionService::class);
        $service->shouldReceive('token')->zeroOrMoreTimes()->andReturn('expired-jwt');
        $service->shouldReceive('resolve')->with('expired-jwt')->andThrow(new InvalidClerkSessionException('Expired token'));
        $service->shouldReceive('forgetProfile')->zeroOrMoreTimes();
        $this->app->instance(ClerkSessionService::class, $service);

        $response = $this->withUnencryptedCookie('__session', 'expired-jwt')
            ->get('/uploads/sessions/'.$sessionId.'/files/client-file-thumb-1/thumbnail');

        $response->assertStatus(200);
        $this->assertStringContainsString('image/jpeg', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertTrue(Auth::check(), 'Valid Laravel session must not be destroyed by expired Clerk cookie.');
        $this->assertSame($user->id, Auth::id());
    }

    public function test_valid_laravel_session_with_expired_clerk_cookie_allows_preview_request_as_image_jpeg(): void
    {
        $user = User::factory()->create(['clerk_id' => 'user_clerk_preview_test']);
        $this->actingAs($user);

        $sessionId = (string) \Illuminate\Support\Str::uuid();
        $session = UploadSession::create([
            'id' => $sessionId,
            'user_id' => $user->id,
            'tool' => 'merge_pdf',
            'status' => 'active',
            'max_files' => 50,
            'max_file_bytes' => 100 * 1024 * 1024,
            'max_total_bytes' => 500 * 1024 * 1024,
            'expires_at' => now()->addMinutes(60),
        ]);

        $fileId = (string) \Illuminate\Support\Str::uuid();
        $file = UploadFile::create([
            'id' => $fileId,
            'upload_session_id' => $session->id,
            'client_file_id' => 'client-file-prev-1',
            'original_name' => 'document.pdf',
            'declared_size' => 1024,
            'stored_size' => 1024,
            'detected_mime' => 'application/pdf',
            'status' => UploadFile::STATUS_STORED,
            'thumb_status' => UploadFile::THUMB_READY,
            'storage_path' => 'uploads/'.$sessionId.'/'.$fileId.'.pdf',
        ]);

        $disk = Storage::disk($this->disk);
        $previewPath = 'uploads/'.$sessionId.'/'.$fileId.'.preview.jpg';
        $disk->put($previewPath, $this->buildSyntheticJpeg());

        $service = Mockery::mock(ClerkSessionService::class);
        $service->shouldReceive('token')->zeroOrMoreTimes()->andReturn('expired-jwt');
        $service->shouldReceive('resolve')->with('expired-jwt')->andThrow(new InvalidClerkSessionException('Expired token'));
        $service->shouldReceive('forgetProfile')->zeroOrMoreTimes();
        $this->app->instance(ClerkSessionService::class, $service);

        $response = $this->withUnencryptedCookie('__session', 'expired-jwt')
            ->get('/uploads/sessions/'.$sessionId.'/files/client-file-prev-1/preview');

        $response->assertStatus(200);
        $this->assertStringContainsString('image/jpeg', (string) $response->headers->get('Content-Type'));
        $this->assertTrue(Auth::check(), 'Valid Laravel session must not be destroyed by expired Clerk cookie.');
        $this->assertSame($user->id, Auth::id());
    }

    public function test_valid_laravel_session_with_expired_clerk_cookie_allows_manifest_request(): void
    {
        $user = User::factory()->create(['clerk_id' => 'user_clerk_manifest_test']);
        $this->actingAs($user);

        $sessionId = (string) \Illuminate\Support\Str::uuid();
        $session = UploadSession::create([
            'id' => $sessionId,
            'user_id' => $user->id,
            'tool' => 'merge_pdf',
            'status' => 'active',
            'max_files' => 50,
            'max_file_bytes' => 100 * 1024 * 1024,
            'max_total_bytes' => 500 * 1024 * 1024,
            'expires_at' => now()->addMinutes(60),
        ]);

        $service = Mockery::mock(ClerkSessionService::class);
        $service->shouldReceive('token')->zeroOrMoreTimes()->andReturn('expired-jwt');
        $service->shouldReceive('resolve')->with('expired-jwt')->andThrow(new InvalidClerkSessionException('Expired token'));
        $service->shouldReceive('forgetProfile')->zeroOrMoreTimes();
        $this->app->instance(ClerkSessionService::class, $service);

        $response = $this->withUnencryptedCookie('__session', 'expired-jwt')
            ->getJson('/uploads/sessions/'.$sessionId);

        $response->assertStatus(200)
            ->assertJsonPath('id', $sessionId);
        $this->assertTrue(Auth::check(), 'Valid Laravel session must remain intact.');
    }

    public function test_no_valid_laravel_session_with_expired_clerk_cookie_is_rejected_with_401(): void
    {
        $service = Mockery::mock(ClerkSessionService::class);
        $service->shouldReceive('token')->zeroOrMoreTimes()->andReturn('expired-jwt');
        $service->shouldReceive('resolve')->with('expired-jwt')->andThrow(new InvalidClerkSessionException('Expired token'));
        $service->shouldReceive('forgetProfile')->zeroOrMoreTimes();
        $this->app->instance(ClerkSessionService::class, $service);

        $response = $this->withUnencryptedCookie('__session', 'expired-jwt')
            ->getJson('/uploads/sessions/fake-session');

        $response->assertStatus(401)
            ->assertJson([
                'message' => 'Your sign-in session is invalid or expired. Please sign in again.',
            ]);
    }

    public function test_valid_bearer_token_belonging_to_different_user_is_rejected(): void
    {
        $userA = User::factory()->create(['clerk_id' => 'user_clerk_alice']);
        $this->actingAs($userA);

        $service = Mockery::mock(ClerkSessionService::class);
        $service->shouldReceive('token')->zeroOrMoreTimes()->andReturn('bearer-token-bob');
        $service->shouldReceive('resolve')->with('bearer-token-bob')->andReturn([
            'subject' => 'user_clerk_bob',
            'claims' => new \stdClass,
            'email' => 'bob@example.com',
            'name' => 'Bob User',
        ]);
        $service->shouldReceive('forgetProfile')->zeroOrMoreTimes();
        $this->app->instance(ClerkSessionService::class, $service);

        $response = $this->withHeader('Authorization', 'Bearer bearer-token-bob')
            ->getJson('/uploads/sessions/any-session');

        $response->assertStatus(401);
        $this->assertFalse(Auth::check(), 'Identity mismatch between Bearer token and session must terminate authentication.');
    }
}

