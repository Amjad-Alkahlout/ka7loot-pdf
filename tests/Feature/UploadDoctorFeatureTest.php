<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class UploadDoctorFeatureTest extends TestCase
{
    use RefreshDatabase;

    public function test_doctor_command_succeeds_when_all_checks_pass(): void
    {
        $this->artisan('uploads:doctor')
            ->expectsOutputToContain('PASS: Upload migrations have run successfully.')
            ->expectsOutputToContain('PASS: Upload disk [local] is writable.')
            ->expectsOutputToContain('All upload health checks passed.')
            ->assertExitCode(0);
    }

    public function test_doctor_command_fails_when_upload_tables_missing(): void
    {
        Schema::dropIfExists('upload_files');
        Schema::dropIfExists('upload_sessions');

        $this->artisan('uploads:doctor')
            ->expectsOutputToContain('FAIL: Upload migrations have not been applied.')
            ->assertExitCode(1);
    }

    public function test_doctor_command_fails_when_disk_not_writable(): void
    {
        config(['uploads.disk' => 'nonexistent_disk']);

        $this->artisan('uploads:doctor')
            ->expectsOutputToContain('FAIL: Upload disk [nonexistent_disk] is not writable')
            ->assertExitCode(1);
    }

    public function test_doctor_command_fails_when_driver_flag_is_invalid(): void
    {
        config(['uploads.drivers.heic_to_pdf' => 'invalid_driver_mode']);

        $this->artisan('uploads:doctor')
            ->expectsOutputToContain('FAIL: Invalid driver [invalid_driver_mode]')
            ->assertExitCode(1);
    }

    public function test_doctor_command_warns_when_pending_jobs_older_than_60s_exist(): void
    {
        config(['queue.default' => 'database']);

        // Insert a job created 120 seconds ago
        DB::table('jobs')->insert([
            'queue' => 'thumbnails',
            'payload' => json_encode(['job' => 'DummyJob']),
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => now()->subSeconds(120)->timestamp,
            'created_at' => now()->subSeconds(120)->timestamp,
        ]);

        $this->artisan('uploads:doctor')
            ->expectsOutputToContain('WARN: Queue [thumbnails] has 1 pending job(s) older than 60s.')
            ->assertExitCode(0);
    }
}
