<?php

namespace Tests\Feature;

use App\Exceptions\InvalidClerkSessionException;
use App\Livewire\Tools\HeicToPdfComponent;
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

    protected function buildSyntheticHeic(): string
    {
        $ftyp = pack('N', 24).'ftyp'.'heic'.pack('N', 0).'mif1heic';
        $ispePayload = pack('N', 20).'ispe'.pack('N', 0).pack('NN', 100, 100);
        $ipco = pack('N', 8 + strlen($ispePayload)).'ipco'.$ispePayload;
        $iprp = pack('N', 8 + strlen($ipco)).'iprp'.$ipco;
        $metaPayload = pack('N', 0).pack('N', 4).pack('N', 0).$iprp;
        $meta = pack('N', 8 + strlen($metaPayload)).'meta'.$metaPayload;
        $mdat = pack('N', 16).'mdat'.'testheic';

        return $ftyp.$meta.$mdat;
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
}
