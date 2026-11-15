<?php

namespace App\Console\Commands;

use App\Models\UploadFile;
use App\Models\UploadSession;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class CleanupUploadsCommand extends Command
{
    protected $signature = 'app:cleanup-uploads {--dry-run : Simulate cleanup without deleting files or database records}';

    protected $description = 'Prune stale part files, expired upload sessions, and reconcile orphaned storage files';

    public function handle(): int
    {
        $isDryRun = (bool) $this->option('dry-run');
        if ($isDryRun) {
            $this->info('Running uploads cleanup in DRY-RUN mode. No changes will be applied.');
        }

        if (! Schema::hasTable('upload_sessions') || ! Schema::hasTable('upload_files')) {
            if (app()->isProduction()) {
                $this->error('Upload tables do not exist in production.');

                return Command::FAILURE;
            }

            $this->info('Upload tables do not exist yet. Skipping cleanup.');

            return Command::SUCCESS;
        }

        $diskName = config('uploads.disk', 'local');
        $disk = Storage::disk($diskName);
        $baseDir = config('uploads.directory', 'uploads');

        $partTtlMinutes = (int) config('uploads.part_ttl_minutes', 30);
        $consumingTtlMinutes = (int) config('uploads.consuming_ttl_minutes', 360);
        $orphanGraceMinutes = (int) config('uploads.orphan_grace_minutes', 60);

        $stalePartsCount = 0;
        $expiredSessionsCount = 0;
        $stuckConsumingSessionsCount = 0;
        $consumedSessionsCount = 0;
        $orphanDiskFilesCount = 0;
        $missingDbFilesCount = 0;

        // 1. Delete .part files older than part_ttl_minutes
        if ($disk->exists($baseDir)) {
            $allFiles = $disk->allFiles($baseDir);
            $partCutoff = now()->subMinutes($partTtlMinutes)->timestamp;

            foreach ($allFiles as $filePath) {
                if (! str_ends_with($filePath, '.part')) {
                    continue;
                }

                $lastModified = $disk->lastModified($filePath);
                if ($lastModified < $partCutoff) {
                    $stalePartsCount++;
                    if (! $isDryRun) {
                        $disk->delete($filePath);

                        // If an uploading reservation row exists for this file, clean it up
                        $fileId = explode('.', basename($filePath))[0];
                        UploadFile::where('id', $fileId)
                            ->where('status', UploadFile::STATUS_UPLOADING)
                            ->delete();
                    }
                }
            }
        }

        // 2. Expire and delete open sessions past expires_at
        $expiredSessions = UploadSession::where('status', UploadSession::STATUS_OPEN)
            ->where('expires_at', '<', now())
            ->get();

        foreach ($expiredSessions as $session) {
            $expiredSessionsCount++;
            if (! $isDryRun) {
                $sessionDir = $baseDir.'/'.$session->id;
                $disk->deleteDirectory($sessionDir);
                $session->files()->delete();
                $session->delete();
            }
        }

        // 3. Delete stuck consuming sessions past consuming_ttl_minutes
        $stuckConsumingSessions = UploadSession::where('status', UploadSession::STATUS_CONSUMING)
            ->where('updated_at', '<', now()->subMinutes($consumingTtlMinutes))
            ->get();

        foreach ($stuckConsumingSessions as $session) {
            $stuckConsumingSessionsCount++;
            if (! $isDryRun) {
                $sessionDir = $baseDir.'/'.$session->id;
                $disk->deleteDirectory($sessionDir);
                $session->files()->delete();
                $session->delete();
            }
        }

        // 4. Delete consumed sessions past 10-minute grace period
        $consumedSessions = UploadSession::where('status', UploadSession::STATUS_CONSUMED)
            ->where('updated_at', '<', now()->subMinutes(10))
            ->get();

        foreach ($consumedSessions as $session) {
            $consumedSessionsCount++;
            if (! $isDryRun) {
                $sessionDir = $baseDir.'/'.$session->id;
                $disk->deleteDirectory($sessionDir);
                $session->files()->delete();
                $session->delete();
            }
        }

        // 5. Orphan scan: Disk -> DB (files older than orphan_grace_minutes with no DB record)
        if ($disk->exists($baseDir)) {
            $allDiskFiles = $disk->allFiles($baseDir);
            $orphanCutoff = now()->subMinutes($orphanGraceMinutes)->timestamp;

            foreach ($allDiskFiles as $diskFile) {
                if (str_ends_with($diskFile, '.part')) {
                    continue;
                }

                $modified = $disk->lastModified($diskFile);
                if ($modified < $orphanCutoff) {
                    $isOrphan = false;

                    if (str_ends_with($diskFile, '.thumb.jpg')) {
                        $fileId = basename($diskFile, '.thumb.jpg');
                        $isOrphan = ! UploadFile::where('id', $fileId)
                            ->where('status', UploadFile::STATUS_STORED)
                            ->exists();
                    } elseif (str_ends_with($diskFile, '.preview.jpg')) {
                        $fileId = basename($diskFile, '.preview.jpg');
                        $isOrphan = ! UploadFile::where('id', $fileId)
                            ->where('status', UploadFile::STATUS_STORED)
                            ->exists();
                    } else {
                        $isOrphan = ! UploadFile::where('storage_path', $diskFile)->exists();
                    }


                    if ($isOrphan) {
                        $orphanDiskFilesCount++;
                        if (! $isDryRun) {
                            $disk->delete($diskFile);
                        }
                    }
                }
            }

            // Remove any empty orphan session directories on disk
            $sessionDirectories = $disk->directories($baseDir);
            foreach ($sessionDirectories as $dir) {
                $sessionId = basename($dir);
                $hasSession = UploadSession::where('id', $sessionId)->exists();
                if (! $hasSession) {
                    $filesInDir = $disk->files($dir);
                    if (empty($filesInDir)) {
                        if (! $isDryRun) {
                            $disk->deleteDirectory($dir);
                        }
                    }
                }
            }
        }

        // 6. Orphan scan: DB -> Disk (stored records whose file is missing on disk)
        $storedFiles = UploadFile::where('status', UploadFile::STATUS_STORED)->get();
        foreach ($storedFiles as $storedFile) {
            $storagePath = (string) $storedFile->storage_path;
            if ($storagePath === '' || ! $disk->exists($storagePath)) {
                $missingDbFilesCount++;
                if (! $isDryRun) {
                    $storedFile->update([
                        'status' => UploadFile::STATUS_REJECTED,
                        'error_code' => 'file_missing',
                    ]);
                }
            }
        }

        $this->info(sprintf(
            'Uploads cleanup %s: %d stale part files, %d expired sessions, %d stuck consuming sessions, %d consumed sessions, %d orphan disk files, %d missing database records processed.',
            $isDryRun ? 'simulated' : 'completed',
            $stalePartsCount,
            $expiredSessionsCount,
            $stuckConsumingSessionsCount,
            $consumedSessionsCount,
            $orphanDiskFilesCount,
            $missingDbFilesCount
        ));

        return Command::SUCCESS;
    }
}
