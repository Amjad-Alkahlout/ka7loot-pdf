<?php

namespace Tests\Feature;

use App\Enums\JobStatus;
use App\Enums\ToolType;
use App\Exceptions\DailyQuotaExceededException;
use App\Models\FileJob;
use App\Models\User;
use App\Services\File\DailyFileQuotaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\RateLimiter;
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
        Config::set('fileprocessor.daily_quota.guest_network_abuse.enabled', true);
        Config::set('fileprocessor.daily_quota.guest_network_abuse.max_operations_per_hour', 50);
        Config::set('fileprocessor.daily_quota.guest_network_abuse.decay_seconds', 3600);

        RateLimiter::clear('guest_network_abuse:127.0.0.1');
        RateLimiter::clear('guest_network_abuse:198.51.100.25');
    }

    public function test_guest_can_use_normal_daily_quota_up_to_20_units(): void
    {
        $summary = $this->quotaService->summary();
        $this->assertSame(20, $summary['limit']);
        $this->assertSame(20, $summary['remaining']);
        $this->assertTrue($summary['guest']);

        // Assert available for 20 units passes
        $this->quotaService->assertAvailable(20);

        // Assert available for 21 units throws
        $this->expectException(DailyQuotaExceededException::class);
        $this->quotaService->assertAvailable(21);
    }

    public function test_authenticated_user_quota_is_not_constrained_by_guest_network_abuse_limit(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        // Max out the guest network rate limiter
        $ip = '127.0.0.1';
        $key = 'guest_network_abuse:'.$ip;
        RateLimiter::increment($key, 3600, 100);
        $this->assertTrue(RateLimiter::tooManyAttempts($key, 50));

        // Authenticated user should still have 50 available units
        $summary = $this->quotaService->summary();
        $this->assertSame(50, $summary['limit']);
        $this->assertSame(50, $summary['remaining']);
        $this->assertFalse($summary['guest']);

        // Assert available must succeed for authenticated user despite exhausted guest IP bucket
        $this->quotaService->assertAvailable(50);
    }

    public function test_clearing_cookies_in_a_loop_is_blocked_by_network_abuse_protection(): void
    {
        Config::set('fileprocessor.daily_quota.guest_network_abuse.max_operations_per_hour', 10);

        // Simulate an attacker creating 10 single-file jobs and clearing cookies each time
        for ($i = 1; $i <= 10; $i++) {
            // New guest session (simulating cleared cookie)
            session()->forget('file_quota_guest_key');

            $this->quotaService->assertAvailable(1);

            FileJob::create([
                'tool_type' => ToolType::MERGE_PDF,
                'status' => JobStatus::PENDING,
            ]);
        }

        // On the 11th operation with a fresh session, network rate limit must trigger
        session()->forget('file_quota_guest_key');

        $this->expectException(DailyQuotaExceededException::class);
        $this->expectExceptionMessage('Guest network rate limit reached');

        $this->quotaService->assertAvailable(1);
    }

    public function test_multiple_legitimate_guests_on_shared_nat_can_operate_within_burst_limit(): void
    {
        // 50 operations allowed per hour on this IP
        Config::set('fileprocessor.daily_quota.guest_network_abuse.max_operations_per_hour', 50);

        // Guest A uses 15 operations
        session()->put('file_quota_guest_key', 'guest_nat_user_A');
        for ($i = 0; $i < 15; $i++) {
            FileJob::create(['tool_type' => ToolType::MERGE_PDF, 'status' => JobStatus::PENDING]);
        }

        // Guest B uses 15 operations from the same IP (total 30 <= 50)
        session()->put('file_quota_guest_key', 'guest_nat_user_B');
        for ($i = 0; $i < 15; $i++) {
            FileJob::create(['tool_type' => ToolType::MERGE_PDF, 'status' => JobStatus::PENDING]);
        }

        // Guest B should still have their remaining per-guest quota (20 - 15 = 5 remaining)
        $summaryB = $this->quotaService->summary();
        $this->assertSame(5, $summaryB['remaining']);
        $this->quotaService->assertAvailable(5);
    }

    public function test_retrying_an_existing_reservation_does_not_double_count_against_network_rate_limiter(): void
    {
        $key = 'guest_network_abuse:127.0.0.1';
        $initialAttempts = RateLimiter::attempts($key);

        $job = FileJob::create([
            'tool_type' => ToolType::MERGE_PDF,
            'status' => JobStatus::PENDING,
        ]);

        // Initial reservation increments network hits
        $reservation1 = $this->quotaService->reserveForJob($job);
        $this->assertSame($initialAttempts + 1, RateLimiter::attempts($key));

        // Retry calling reserveForJob with same job should NOT increment again
        $reservation2 = $this->quotaService->reserveForJob($job);
        $this->assertSame($initialAttempts + 1, RateLimiter::attempts($key));
        $this->assertSame($reservation1->id, $reservation2->id);
    }
}
