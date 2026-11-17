<?php

namespace Tests\Feature;

use App\Exceptions\InvalidClerkSessionException;
use App\Models\User;
use App\Services\Auth\ClerkSessionService;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ClerkProfileCacheTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_PRIVATE_KEY = "-----BEGIN PRIVATE KEY-----\n".
        "MIIEvQIBADANBgkqhkiG9w0BAQEFAASCBKcwggSjAgEAAoIBAQCc/0SoEjRKYT7D\n".
        "UJERMR/ZLvL9pepWsRgEx/mFqjWRAaghR7nzW1R0V2l4Gx9OotynV93D2rwGoKH4\n".
        "/1fbSM0IrCTq/XDbMBtd4pEswzqcHcRlYkh9WoNqQI3eTEesbI96UGBV8J1oNbs7\n".
        "OpC7Oe1OA8ORkeaGZrDXW/pVolbVCEZu2EcWT5SdF75qVVoiqG51FYlXBFGTF59K\n".
        "wK8H6Ae5cG8O+oT7ALvLR6n+qlFkKnAXaGoxDrXV74gXAXcyK8BprPoR2N/mQsgG\n".
        "iei+011277KPppfMdqq7MQB4iW2KPb722KCYZ8gTYzdnDfmWrnLb2lcWAR5dE3me\n".
        "t0kSnckTAgMBAAECggEAA8M0589PdRXvwEojYLtB0YKOpEJnC9tbt0Qk5cvpHcl8\n".
        "e54EINfGi1LScnilnaRQFoMH1eA1EZg5Z9bKIZqAvBGhjsP2D0kJBZqsV8347Uyt\n".
        "9kPYn9h0bS6DTBmCotvCjwrsnWKmidKbn7ATu3gcdI6ApDU1JJn4zbxGeB+NPdG7\n".
        "1BdXfdcV0KGHcZEiANOR0luHnQbQRTqL7SroQ2C5MLfxshx+NIQjmoj4mzaqKUtC\n".
        "xv0hmKmRixJKWhAJLpHxDaOjVYtZ4mizN56HojkBkwHywGqbSB7nBI6ZBj8hVAwm\n".
        "Bu8hZr0VzyQy4JqBQJn+aKrYVsZy59gzZpvCQ8V7gQKBgQDbgRAXCrwM7py7e4fF\n".
        "jwiEMePs95YcSFLSoVM+rmcZ9Twedy32UGAoPDa9c114aTbCADSdSJG9WKDI9dID\n".
        "l/0fTQ/5plmOBVR7JbIFBq9uGNp3G0pQvkuM2Vw39Pwn3OyeZLdmzOL51hFYh2S1\n".
        "TKzW03FpBBpnMwH+WSELWw03MwKBgQC3Garqy6h7xPXPLh8YR9fTv0azmTbjbdMb\n".
        "3vVzGYksq1Sa/nP+G8XxKSDZMfq7pgQNqoKlAA+PpDrNG0WJI3YL+4q+CQ8Iz8gR\n".
        "FeHx+WeD7Y8nroHdyAjopW63OB8biUCXxeAclKybPwjC7m5ffcn55OV2lOdrYqkZ\n".
        "4HInoHGmoQKBgQDGfZQOMg/Q5ejnBJLHDEuYNwEz5MNiOehjPazoLo9fAsrlhcIT\n".
        "TaVWXPTnJi5s1z/D+KmbXOclQMLMVrYdt9AWAPqkN1AeRCWb4n9zWhNDTMgpEo2G\n".
        "LD5nVJq2oxtt9LInnU3XcQkDARfYZT6lT3uwG64fV62EirSPyws9mI1/zwKBgDEV\n".
        "x3UUTcGIZqE46wsWT2yrjWeePlGv4nVJSyGlCdoYwCCg8DWB+omRDgZL2LyvX8zO\n".
        "FiHnp0RJsZ3EntqJ0B6cO3CAezBQi4DRDfZRdweuCr+Hj7cF5iWAG/MwL16xZ8iI\n".
        "OnFPBgrEVjPzuVEOJrRAQaeNeZCXLWALhG7NG0qhAoGAE3EIQkVtuQ2j5w5Vf1FT\n".
        "/mlowZNO1rbz59FJ9XubTTdSpjl3vablmrag7hDEwqTKdXFH0nz2LHBJJSkH5OiU\n".
        "kpYMqDyhIroiRjeMhlLj+awUrssTOk456SvuWAhXp3OzawTT3Qnz0hcZxZs4UdkF\n".
        "61eL4fnqDM44hKAabaD6Gio=\n".
        '-----END PRIVATE KEY-----';

    private const TEST_PUBLIC_KEY = "-----BEGIN PUBLIC KEY-----\n".
        "MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAnP9EqBI0SmE+w1CRETEf\n".
        "2S7y/aXqVrEYBMf5hao1kQGoIUe581tUdFdpeBsfTqLcp1fdw9q8BqCh+P9X20jN\n".
        "CKwk6v1w2zAbXeKRLMM6nB3EZWJIfVqDakCN3kxHrGyPelBgVfCdaDW7OzqQuznt\n".
        "TgPDkZHmhmaw11v6VaJW1QhGbthHFk+UnRe+alVaIqhudRWJVwRRkxefSsCvB+gH\n".
        "uXBvDvqE+wC7y0ep/qpRZCpwF2hqMQ611e+IFwF3MivAaaz6Edjf5kLIBonovtNd\n".
        "du+yj6aXzHaquzEAeIltij2+9tigmGfIE2M3Zw35lq5y29pXFgEeXRN5nrdJEp3J\n".
        "EwIDAQAB\n".
        '-----END PUBLIC KEY-----';

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('clerk.jwt_key', self::TEST_PUBLIC_KEY);
        Config::set('clerk.issuer', 'https://clerk.test.example');
        Config::set('clerk.authorized_parties', ['https://app.test.example']);
        Config::set('clerk.secret_key', 'sk_test_mock_clerk_secret');
        Config::set('clerk.api_url', 'https://api.clerk.com/v1');
        Config::set('services.clerk.profile_cache_ttl', 300);
        Cache::flush();
    }

    private function makeToken(array $customClaims = [], ?int $exp = null): string
    {
        $payload = array_merge([
            'iss' => 'https://clerk.test.example',
            'sub' => 'user_test_cache_123',
            'azp' => 'https://app.test.example',
            'iat' => time() - 10,
            'nbf' => time() - 10,
            'exp' => $exp ?? (time() + 3600),
        ], $customClaims);

        return JWT::encode($payload, self::TEST_PRIVATE_KEY, 'RS256');
    }

    private function mockProfileResponse(string $clerkId = 'user_test_cache_123', string $email = 'cached@example.com'): array
    {
        return [
            'id' => $clerkId,
            'first_name' => 'Cache',
            'last_name' => 'Tester',
            'primary_email_address_id' => 'email_123',
            'email_addresses' => [
                [
                    'id' => 'email_123',
                    'email_address' => $email,
                    'verification' => [
                        'status' => 'verified',
                    ],
                ],
            ],
            'unsafe_metadata' => ['role' => 'admin', 'notes' => 'internal only'],
            'private_metadata' => ['secret_flag' => true],
            'phone_numbers' => ['+15551234567'],
        ];
    }

    public function test_first_request_fetches_profile_and_second_request_uses_cache(): void
    {
        $token = $this->makeToken();

        Http::fake([
            'https://api.clerk.com/v1/users/*' => Http::response($this->mockProfileResponse(), 200),
        ]);

        $service = app(ClerkSessionService::class);

        // 1. First resolution should hit external HTTP API
        $identity1 = $service->resolve($token);
        $this->assertSame('user_test_cache_123', $identity1['subject']);
        $this->assertSame('cached@example.com', $identity1['email']);
        $this->assertSame('Cache Tester', $identity1['name']);
        Http::assertSentCount(1);

        // 2. Second resolution with same token must use cache (no new HTTP request)
        $identity2 = $service->resolve($token);
        $this->assertSame('user_test_cache_123', $identity2['subject']);
        $this->assertSame('cached@example.com', $identity2['email']);
        Http::assertSentCount(1);
    }

    public function test_store_only_fields_the_app_uses(): void
    {
        $token = $this->makeToken();

        Http::fake([
            'https://api.clerk.com/v1/users/*' => Http::response($this->mockProfileResponse(), 200),
        ]);

        $service = app(ClerkSessionService::class);
        $service->resolve($token);

        $cacheKey = $service->cacheKey('user_test_cache_123');
        $cached = Cache::get($cacheKey);

        $this->assertIsArray($cached);
        $this->assertArrayHasKey('id', $cached);
        $this->assertArrayHasKey('first_name', $cached);
        $this->assertArrayHasKey('last_name', $cached);
        $this->assertArrayHasKey('primary_email_address_id', $cached);
        $this->assertArrayHasKey('email_addresses', $cached);

        // Must NOT store unused sensitive fields
        $this->assertArrayNotHasKey('unsafe_metadata', $cached);
        $this->assertArrayNotHasKey('private_metadata', $cached);
        $this->assertArrayNotHasKey('phone_numbers', $cached);
    }

    public function test_request_after_ttl_expiration_fetches_fresh_profile(): void
    {
        $token = $this->makeToken();

        Http::fake([
            'https://api.clerk.com/v1/users/*' => Http::response($this->mockProfileResponse(), 200),
        ]);

        $service = app(ClerkSessionService::class);

        $service->resolve($token);
        Http::assertSentCount(1);

        // Travel 301 seconds into the future (past 300s TTL)
        $this->travel(301)->seconds();

        $service->resolve($token);
        Http::assertSentCount(2);
    }

    public function test_invalid_and_expired_jwts_remain_rejected_without_hitting_cache(): void
    {
        Http::fake([
            'https://api.clerk.com/v1/users/*' => Http::response($this->mockProfileResponse(), 200),
        ]);

        $service = app(ClerkSessionService::class);

        // Expired token
        $expiredToken = $this->makeToken([], time() - 50);

        $this->expectException(InvalidClerkSessionException::class);
        $service->resolve($expiredToken);

        Http::assertSentCount(0);
    }

    public function test_failed_lookup_is_negative_cached_for_30_seconds_with_sentinel(): void
    {
        $token = $this->makeToken();

        Http::fake([
            'https://api.clerk.com/v1/users/*' => Http::response(['error' => 'Not found'], 404),
        ]);

        $service = app(ClerkSessionService::class);

        // Request 1: fails and writes sentinel to cache
        try {
            $service->resolve($token);
            $this->fail('Expected InvalidClerkSessionException');
        } catch (InvalidClerkSessionException $e) {
            $this->assertStringContainsString('could not be verified', $e->getMessage());
        }

        Http::assertSentCount(1);

        $cacheKey = $service->cacheKey('user_test_cache_123');
        $this->assertTrue(Cache::has($cacheKey));
        $this->assertSame(['__clerk_not_found' => true], Cache::get($cacheKey));

        // Request 2 (within 30s): fails immediately via sentinel without external HTTP request
        try {
            $service->resolve($token);
            $this->fail('Expected InvalidClerkSessionException on cached failure');
        } catch (InvalidClerkSessionException $e) {
            $this->assertStringContainsString('could not be verified', $e->getMessage());
        }

        Http::assertSentCount(1); // Still 1! No new HTTP call!

        // Travel 31 seconds into the future: sentinel expired
        $this->travel(31)->seconds();

        try {
            $service->resolve($token);
            $this->fail('Expected InvalidClerkSessionException after expiry');
        } catch (InvalidClerkSessionException $e) {
            $this->assertStringContainsString('could not be verified', $e->getMessage());
        }

        Http::assertSentCount(2); // Fresh HTTP request was attempted
    }

    public function test_delete_user_and_logout_invalidates_profile_cache(): void
    {
        $token = $this->makeToken();

        Http::fake([
            'https://api.clerk.com/v1/users/*' => Http::sequence()
                ->push($this->mockProfileResponse(), 200)
                ->push(['deleted' => true], 200)
                ->push($this->mockProfileResponse(), 200),
        ]);

        $service = app(ClerkSessionService::class);
        $service->resolve($token);

        $cacheKey = $service->cacheKey('user_test_cache_123');
        $this->assertTrue(Cache::has($cacheKey));

        // Delete user invalidates cache
        $service->deleteUser('user_test_cache_123');
        $this->assertFalse(Cache::has($cacheKey));

        // Resolve again to re-populate cache
        $service->resolve($token);
        $this->assertTrue(Cache::has($cacheKey));

        // Server-side logout invalidates cache
        $user = User::firstOrCreate(
            ['clerk_id' => 'user_test_cache_123'],
            ['name' => 'Cache Tester', 'email' => 'cached@example.com']
        );
        $this->actingAs($user);

        $this->post('/auth/logout');
        $this->assertFalse(Cache::has($cacheKey));
    }

    public function test_authenticated_flow_http_call_counts_disabled_vs_enabled_ttl(): void
    {
        $token = $this->makeToken();
        $clerkId = 'user_test_cache_123';

        // Helper to execute flow: 12 PUTs, 6 GETs, 6 Livewire/poll requests
        $runFlow = function () use ($token) {
            $service = app(ClerkSessionService::class);
            $count = 0;

            // 12 upload PUTs
            for ($i = 1; $i <= 12; $i++) {
                $service->resolve($token);
            }

            // 6 manifest GETs
            for ($i = 1; $i <= 6; $i++) {
                $service->resolve($token);
            }

            // 6 Livewire status polls
            for ($i = 1; $i <= 6; $i++) {
                $service->resolve($token);
            }
        };

        // --- Run 1: Cache Disabled (TTL 0) ---
        Config::set('services.clerk.profile_cache_ttl', 0);
        Cache::flush();
        Http::fake([
            'https://api.clerk.com/v1/users/*' => Http::response($this->mockProfileResponse($clerkId), 200),
        ]);

        $runFlow();
        $countDisabled = Http::recorded()->count();

        // --- Run 2: Cache Enabled (TTL 300) ---
        Config::set('services.clerk.profile_cache_ttl', 300);
        Cache::flush();
        Http::fake([
            'https://api.clerk.com/v1/users/*' => Http::response($this->mockProfileResponse($clerkId), 200),
        ]);

        $runFlow();
        $countEnabled = Http::recorded()->count();

        // Output results for verification
        fwrite(STDOUT, "\n[F3 Report] Clerk HTTP calls with cache disabled (TTL 0): {$countDisabled}\n");
        fwrite(STDOUT, "[F3 Report] Clerk HTTP calls with cache enabled (TTL 300): {$countEnabled}\n");

        $this->assertSame(24, $countDisabled, 'Flow of 24 requests must make 24 Clerk HTTP calls when cache is disabled');
        $this->assertSame(1, $countEnabled, 'Flow of 24 requests must make exactly 1 Clerk HTTP call when cache is enabled');
    }
}
