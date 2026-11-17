<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class CleanupPreviewCacheTest extends TestCase
{
    use RefreshDatabase;

    private string $previewCacheDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previewCacheDir = storage_path('app' . DIRECTORY_SEPARATOR . 'pdf-preview-cache');
        if (! File::isDirectory($this->previewCacheDir)) {
            File::makeDirectory($this->previewCacheDir, 0755, true);
        }
    }

    protected function tearDown(): void
    {
        if (File::isDirectory($this->previewCacheDir)) {
            File::deleteDirectory($this->previewCacheDir);
        }
        parent::tearDown();
    }

    public function test_cleanup_expired_prunes_only_expired_preview_cache_files(): void
    {
        Config::set('fileprocessor.retention.preview_cache_retention_minutes', 120);

        $subDirOld = $this->previewCacheDir . DIRECTORY_SEPARATOR . 'hash_old';
        $subDirMixed = $this->previewCacheDir . DIRECTORY_SEPARATOR . 'hash_mixed';
        File::makeDirectory($subDirOld, 0755, true);
        File::makeDirectory($subDirMixed, 0755, true);

        $expiredFile1 = $subDirOld . DIRECTORY_SEPARATOR . 'p1_d150_q85_abc.jpg';
        $expiredFile2 = $subDirMixed . DIRECTORY_SEPARATOR . 'p1_d150_q85_old.jpg';
        $freshFile = $subDirMixed . DIRECTORY_SEPARATOR . 'p2_d150_q85_fresh.jpg';

        file_put_contents($expiredFile1, 'fake-jpeg-content-1');
        file_put_contents($expiredFile2, 'fake-jpeg-content-2');
        file_put_contents($freshFile, 'fake-jpeg-content-fresh');

        // Set mtime to 130 minutes ago for expired files (> 120 min retention)
        $pastTime = time() - (130 * 60);
        touch($expiredFile1, $pastTime);
        touch($expiredFile2, $pastTime);

        // Fresh file is 60 minutes ago (< 120 min retention)
        touch($freshFile, time() - (60 * 60));

        $this->artisan('app:cleanup-expired')
            ->expectsOutputToContain('2 expired preview cache files pruned')
            ->assertExitCode(0);

        clearstatcache();

        // Expired files should be deleted
        $this->assertFileDoesNotExist($expiredFile1);
        $this->assertFileDoesNotExist($expiredFile2);

        // Fresh file should be preserved
        $this->assertFileExists($freshFile);

        // Old subdir was completely empty so it should be deleted
        $this->assertDirectoryDoesNotExist($subDirOld);

        // Mixed subdir still contains freshFile so it should be preserved
        $this->assertDirectoryExists($subDirMixed);
    }

    public function test_cleanup_expired_handles_nonexistent_cache_directory_gracefully(): void
    {
        if (File::isDirectory($this->previewCacheDir)) {
            File::deleteDirectory($this->previewCacheDir);
        }

        $this->artisan('app:cleanup-expired')
            ->expectsOutputToContain('0 expired preview cache files pruned')
            ->assertExitCode(0);
    }
}
