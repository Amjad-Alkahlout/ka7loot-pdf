<?php

namespace Tests\Feature;

use App\Enums\JobStatus;
use App\Enums\ToolType;
use App\Exceptions\DailyQuotaExceededException;
use App\Models\FileJob;
use App\Models\User;
use App\Services\File\DailyFileQuotaService;
use App\Services\Upload\UploadSessionService;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\TestCase;

class GuestQuotaAbuseProtectionTest extends TestCase
{
    use RefreshDatabase;

    private DailyFileQuotaService $quotaService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->quotaService = app(DailyFileQuotaService::class);

        Config::set('fileprocessor.daily_quota.guest', 20);
        Config::set('fileprocessor.daily_quota.authenticated', 50);

        RateLimiter::clear('guest_ip_quota:127.0.0.1');
        RateLimiter::clear('guest_ip_quota:198.51.100.25');
        RateLimiter::clear('guest_ip_quota:2001:db8:85a3::/64');
    }

    public function test_limiter_disabled_by_default_has_no_effect(): void
    {
        // Default is 0 (disabled)
        Config::set('quota.guest_ip_hourly_limit', 0);
        Config::set('fileprocessor.quota.guest_ip_hourly_limit', 0);

        // Guest can reserve up to their normal daily quota without hitting any IP limit
        $job = FileJob::create([
            'tool_type' => ToolType::MERGE_PDF,
            'status' => JobStatus::PENDING,
            'input_metadata' => ['files' => array_fill(0, 20, 'test.pdf')],
        ]);

        $reservation = $this->quotaService->reserveForJob($job);
        $this->assertSame(20, $reservation->units);
        $this->assertSame('reserved', $reservation->status);
    }

    public function test_enabled_at_200_allows_5_guests_with_distinct_sessions_on_one_ip_to_each_reserve_20_files(): void
    {
        Config::set('quota.guest_ip_hourly_limit', 200);
        Config::set('fileprocessor.quota.guest_ip_hourly_limit', 200);

        for ($g = 1; $g <= 5; $g++) {
            session()->put('file_quota_guest_key', "guest_session_{$g}");
            $job = FileJob::create([
                'tool_type' => ToolType::MERGE_PDF,
                'status' => JobStatus::PENDING,
                'input_metadata' => ['files' => array_fill(0, 20, "test_{$g}.pdf")],
            ]);

            $reservation = $this->quotaService->reserveForJob($job);
            $this->assertSame(20, $reservation->units);
            $this->assertSame('reserved', $reservation->status);
        }

        // Total reserved across 5 guests is 100 units, which is within the 200 limit
    }

    public function test_cookie_clearing_loop_from_one_ip_is_blocked_at_limit(): void
    {
        Config::set('quota.guest_ip_hourly_limit', 200);
        Config::set('fileprocessor.quota.guest_ip_hourly_limit', 200);

        RateLimiter::clear($this->quotaService->resolveGuestIpKey());

        // 10 distinct guest sessions reserve 20 files each = 200 files
        for ($i = 1; $i <= 10; $i++) {
            session()->forget('file_quota_guest_key');
            $job = FileJob::create([
                'tool_type' => ToolType::MERGE_PDF,
                'status' => JobStatus::PENDING,
                'input_metadata' => ['files' => array_fill(0, 20, "attacker_{$i}.pdf")],
            ]);
            $this->quotaService->reserveForJob($job);
        }

        // 11th guest session trying to reserve 1 file on the same IP must be blocked
        session()->forget('file_quota_guest_key');
        $this->expectException(DailyQuotaExceededException::class);

        FileJob::create([
            'tool_type' => ToolType::MERGE_PDF,
            'status' => JobStatus::PENDING,
            'input_metadata' => ['files' => ['exceeded.pdf']],
        ]);
    }

    public function test_forged_x_forwarded_for_header_does_not_change_key_when_proxies_are_not_trusted(): void
    {
        Config::set('quota.guest_ip_hourly_limit', 200);
        Config::set('fileprocessor.quota.guest_ip_hourly_limit', 200);

        // Bind untrusted request with forged header
        $request = Request::create('/uploads/sessions', 'POST', [], [], [], [
            'REMOTE_ADDR' => '198.51.100.25',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.195', // Forged external client IP
        ]);
        $this->app->instance('request', $request);

        $key = $this->quotaService->resolveGuestIpKey();
        $this->assertSame('guest_ip_quota:198.51.100.25', $key);
        $this->assertStringNotContainsString('203.0.113.195', $key);
    }

    public function test_ipv6_is_reduced_to_its_64_prefix(): void
    {
        $ip1 = '2001:0db8:85a3:0000:0000:8a2e:0370:7334';
        $ip2 = '2001:0db8:85a3:0000:ffff:ffff:ffff:ffff';

        $key1 = $this->quotaService->resolveGuestIpKey($ip1);
        $key2 = $this->quotaService->resolveGuestIpKey($ip2);

        $this->assertSame($key1, $key2);
        $this->assertSame('guest_ip_quota:2001:db8:85a3::/64', $key1);
    }

    public function test_authenticated_users_are_never_limited(): void
    {
        Config::set('quota.guest_ip_hourly_limit', 10);
        Config::set('fileprocessor.quota.guest_ip_hourly_limit', 10);

        // Max out the guest IP bucket completely
        $key = $this->quotaService->resolveGuestIpKey('127.0.0.1');
        RateLimiter::increment($key, 3600, 50);

        $user = User::factory()->create();
        $this->actingAs($user);

        // Authenticated user can still reserve jobs
        $job = FileJob::create([
            'user_id' => $user->id,
            'tool_type' => ToolType::MERGE_PDF,
            'status' => JobStatus::PENDING,
            'input_metadata' => ['files' => array_fill(0, 15, 'user_file.pdf')],
        ]);

        $reservation = $this->quotaService->reserveForJob($job);
        $this->assertSame('reserved', $reservation->status);
        $this->assertSame(15, $reservation->units);
    }

    public function test_early_quota_check_at_session_creation_is_not_affected_by_limiter(): void
    {
        Config::set('quota.guest_ip_hourly_limit', 10);
        Config::set('fileprocessor.quota.guest_ip_hourly_limit', 10);

        // Max out the guest IP bucket completely
        $key = $this->quotaService->resolveGuestIpKey('127.0.0.1');
        RateLimiter::increment($key, 3600, 50);

        // Early quota check assertAvailable(1) must NOT be blocked
        $this->quotaService->assertAvailable(1);

        // Upload session creation must succeed without being blocked by IP rate limiter
        $sessionService = app(UploadSessionService::class);
        $session = $sessionService->createSession('heic_to_pdf', ['guest_key' => 'guest_session_test'], 5, 10240);
        $this->assertNotNull($session);
        $this->assertSame('open', $session->status);
    }

    public function test_limiter_is_not_consulted_during_session_creation_put_or_manifest(): void
    {
        Config::set('quota.guest_ip_hourly_limit', 10);
        Config::set('fileprocessor.quota.guest_ip_hourly_limit', 10);

        // Max out the guest IP bucket completely
        $key = $this->quotaService->resolveGuestIpKey('127.0.0.1');
        RateLimiter::increment($key, 3600, 50);
        $this->assertSame(50, RateLimiter::attempts($key));

        $guestSessionId = 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2';
        $prefix = CookieValuePrefix::create(config('session.cookie'), app('encrypter')->getKey());
        $guestCookie = encrypt($prefix.$guestSessionId, false);
        $cookies = [config('session.cookie') => $guestCookie];

        // 1. Session creation (POST /uploads/sessions) is not blocked
        $response = $this->call(
            'POST',
            '/uploads/sessions',
            ['tool' => 'merge_pdf'],
            $cookies,
            [],
            ['HTTP_ACCEPT' => 'application/json']
        );
        $response->assertStatus(201);
        $sessionId = $response->json('id');
        $this->assertNotNull($sessionId);

        // 2. Manifest check (GET /uploads/sessions/{session}) is not blocked
        $manifestResponse = $this->call(
            'GET',
            "/uploads/sessions/{$sessionId}",
            [],
            $cookies,
            [],
            ['HTTP_ACCEPT' => 'application/json']
        );
        $manifestResponse->assertOk();
        $this->assertSame('open', $manifestResponse->json('status'));

        // 3. PUT file upload (PUT /uploads/sessions/{session}/files/{clientFileId}) is not blocked
        $clientFileId = (string) Str::uuid();
        $content = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";
        $putResponse = $this->call(
            'PUT',
            "/uploads/sessions/{$sessionId}/files/{$clientFileId}",
            [],
            $cookies,
            [],
            [
                'HTTP_X_FILE_NAME' => 'test.pdf',
                'CONTENT_LENGTH' => strlen($content),
                'CONTENT_TYPE' => 'application/pdf',
                'HTTP_ACCEPT' => 'application/json',
            ],
            $content
        );
        $putResponse->assertOk();
        $this->assertSame('stored', $putResponse->json('status'));

        // The IP limiter attempts count must remain unchanged (50) - not incremented
        $this->assertSame(50, RateLimiter::attempts($key));
    }
}
