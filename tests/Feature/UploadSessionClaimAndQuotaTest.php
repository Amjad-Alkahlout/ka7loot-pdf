<?php

namespace Tests\Feature;

use App\Models\DailyFileQuota;
use App\Models\UploadSession;
use App\Models\User;
use App\Services\File\DailyFileQuotaService;
use App\Services\Upload\UploadSessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UploadSessionClaimAndQuotaTest extends TestCase
{
    use RefreshDatabase;

    public function test_release_claim_successfully_transitions_consuming_to_open(): void
    {
        $service = app(UploadSessionService::class);
        $session = UploadSession::create([
            'guest_key' => 'test-guest',
            'tool' => 'heic_to_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 26214400,
            'expires_at' => now()->addMinutes(60),
        ]);

        $this->assertTrue($service->claimForProcessing($session));
        $this->assertSame(UploadSession::STATUS_CONSUMING, $session->fresh()->status);

        $released = $service->releaseClaim($session);
        $this->assertTrue($released);
        $this->assertSame(UploadSession::STATUS_OPEN, $session->fresh()->status);
    }

    public function test_release_claim_returns_false_on_wrong_state(): void
    {
        $service = app(UploadSessionService::class);
        $session = UploadSession::create([
            'guest_key' => 'test-guest',
            'tool' => 'heic_to_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 26214400,
            'expires_at' => now()->addMinutes(60),
        ]);

        // Wrong state: session is OPEN, not CONSUMING
        $this->assertFalse($service->releaseClaim($session));
        $this->assertSame(UploadSession::STATUS_OPEN, $session->fresh()->status);

        // Wrong state: session is CONSUMED
        $session->update(['status' => UploadSession::STATUS_CONSUMED]);
        $this->assertFalse($service->releaseClaim($session));
        $this->assertSame(UploadSession::STATUS_CONSUMED, $session->fresh()->status);
    }

    public function test_release_claim_is_atomic_under_concurrent_calls(): void
    {
        $service = app(UploadSessionService::class);
        $session = UploadSession::create([
            'guest_key' => 'test-guest',
            'tool' => 'heic_to_pdf',
            'status' => UploadSession::STATUS_CONSUMING,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 26214400,
            'expires_at' => now()->addMinutes(60),
        ]);

        $first = $service->releaseClaim($session);
        $second = $service->releaseClaim($session);

        $this->assertTrue($first);
        $this->assertFalse($second);
        $this->assertSame(UploadSession::STATUS_OPEN, $session->fresh()->status);
    }

    public function test_guest_early_quota_check_rejects_exceeded_file_count_with_remaining(): void
    {
        // Default guest quota is 20
        $response = $this->postJson(route('uploads.sessions.store'), [
            'tool' => 'heic_to_pdf',
            'file_count' => 25,
        ]);

        $response->assertStatus(422);
        $response->assertJson([
            'error_code' => 'daily_quota_exceeded',
            'remaining' => 20,
        ]);
    }

    public function test_guest_early_quota_check_stores_min_of_profile_and_remaining(): void
    {
        // Pre-consume 5 files in quota
        $quotaService = app(DailyFileQuotaService::class);
        $subject = $quotaService->subject();
        DailyFileQuota::create([
            'usage_date' => $quotaService->usageDate(),
            'subject_type' => $subject['type'],
            'subject_key' => $subject['key'],
            'consumed_count' => 5,
        ]);

        $summaryBefore = $quotaService->summary();
        $this->assertSame(15, $summaryBefore['remaining']);

        $response = $this->postJson(route('uploads.sessions.store'), [
            'tool' => 'heic_to_pdf',
            'file_count' => 10,
        ]);

        $response->assertStatus(201);
        $sessionId = $response->json('id');
        $session = UploadSession::findOrFail($sessionId);

        // Profile max_files is 50, remaining quota is 15 -> snapshot max_files should be 15
        $this->assertSame(15, $session->max_files);
        $response->assertJsonPath('limits.max_files', 15);

        // Quota is NOT consumed at session creation
        $summaryAfter = $quotaService->summary();
        $this->assertSame(15, $summaryAfter['remaining']);
        $this->assertSame(5, $summaryAfter['used']);
        $this->assertSame(0, $summaryAfter['reserved']);
    }

    public function test_authenticated_early_quota_check_rejects_exceeded_file_count(): void
    {
        $user = User::factory()->create();

        // Auth quota is 50
        $response = $this->actingAs($user)->postJson(route('uploads.sessions.store'), [
            'tool' => 'heic_to_pdf',
            'file_count' => 55,
        ]);

        $response->assertStatus(422);
        $response->assertJson([
            'error_code' => 'daily_quota_exceeded',
            'remaining' => 50,
        ]);
    }

    public function test_authenticated_early_quota_check_stores_min_of_profile_and_remaining(): void
    {
        $user = User::factory()->create();

        // Pre-consume 40 files in quota
        $quotaService = app(DailyFileQuotaService::class);
        DailyFileQuota::create([
            'usage_date' => $quotaService->usageDate(),
            'subject_type' => 'user',
            'subject_key' => 'user:'.$user->id,
            'user_id' => $user->id,
            'consumed_count' => 40,
        ]);

        $response = $this->actingAs($user)->postJson(route('uploads.sessions.store'), [
            'tool' => 'heic_to_pdf',
            'file_count' => 5,
        ]);

        $response->assertStatus(201);
        $sessionId = $response->json('id');
        $session = UploadSession::findOrFail($sessionId);

        // 50 limit - 40 used = 10 remaining. Profile is 50. min(50, 10) = 10.
        $this->assertSame(10, $session->max_files);
        $response->assertJsonPath('limits.max_files', 10);
    }
}
