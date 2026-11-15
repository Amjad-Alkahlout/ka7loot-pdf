<?php

namespace App\Services\Upload;

use App\Models\UploadFile;
use App\Models\UploadSession;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;

class UploadSessionService
{
    /**
     * Resolve the owner credentials (user ID or hashed guest key) from the current request.
     *
     * @return array{user_id: int|null, guest_key: string|null}
     */
    public function resolveOwner(Request $request): array
    {
        if ($user = $request->user()) {
            return [
                'user_id' => (int) $user->id,
                'guest_key' => null,
            ];
        }

        $sessionId = '';
        if ($request->hasSession()) {
            $sessionId = (string) $request->session()->getId();
            if ($sessionId === '') {
                $request->session()->start();
                $sessionId = (string) $request->session()->getId();
            }
        } elseif (session()->isStarted()) {
            $sessionId = (string) session()->getId();
        } else {
            session()->start();
            $sessionId = (string) session()->getId();
        }

        return [
            'user_id' => null,
            'guest_key' => hash('sha256', $sessionId),
        ];
    }

    /**
     * Create an upload session with snapshotted tool profile limits.
     *
     * @param  array{user_id: int|null, guest_key: string|null}  $owner
     *
     * @throws InvalidArgumentException
     */
    public function createSession(string $tool, array $owner, ?int $declaredCount = null, ?int $declaredBytes = null, ?int $maxFilesOverride = null): UploadSession
    {
        $profile = config("uploads.profiles.{$tool}");
        if (! is_array($profile)) {
            throw new InvalidArgumentException("Unknown or unsupported upload tool profile: [{$tool}].");
        }

        $maxFiles = $maxFilesOverride !== null ? $maxFilesOverride : (int) ($profile['max_files'] ?? 50);
        $maxTotalBytes = (int) ($profile['max_total_bytes'] ?? 104857600);
        $maxFileBytes = (int) ($profile['max_file_bytes'] ?? 26214400);

        if ($declaredCount !== null && $declaredCount > $maxFiles) {
            throw new InvalidArgumentException("Declared file count ({$declaredCount}) exceeds profile limit of {$maxFiles}.");
        }

        if ($declaredBytes !== null && $declaredBytes > $maxTotalBytes) {
            throw new InvalidArgumentException("Declared total bytes ({$declaredBytes}) exceeds profile limit of {$maxTotalBytes}.");
        }

        $userId = $owner['user_id'] ?? null;
        $guestKey = $owner['guest_key'] ?? null;

        if ($userId === null && ($guestKey === null || $guestKey === '')) {
            throw new InvalidArgumentException('Upload session must belong to an authenticated user or a valid guest key.');
        }

        $ttlMinutes = (int) config('uploads.session_ttl_minutes', 120);

        return UploadSession::create([
            'user_id' => $userId,
            'guest_key' => $userId ? null : $guestKey,
            'tool' => $tool,
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => $maxFiles,
            'max_total_bytes' => $maxTotalBytes,
            'max_file_bytes' => $maxFileBytes,
            'expires_at' => now()->addMinutes($ttlMinutes),
        ]);
    }

    /**
     * Slide the expiration timestamp forward.
     */
    public function touch(UploadSession $session): void
    {
        $ttlMinutes = (int) config('uploads.session_ttl_minutes', 120);
        $session->expires_at = now()->addMinutes($ttlMinutes);
        $session->save();
    }

    /**
     * Mark the upload session expired.
     */
    public function markExpired(UploadSession $session): void
    {
        $session->status = UploadSession::STATUS_EXPIRED;
        $session->save();
    }

    /**
     * Atomically transition session from open to consuming.
     * Prevents race conditions and double-submits.
     *
     * @param  array<string>  $orderedIds
     *
     * @throws RuntimeException
     */
    public function claimForProcessing(UploadSession $session, array $orderedIds = []): bool
    {
        $affected = UploadSession::where('id', $session->id)
            ->where('status', UploadSession::STATUS_OPEN)
            ->where('expires_at', '>', now())
            ->update([
                'status' => UploadSession::STATUS_CONSUMING,
                'updated_at' => now(),
            ]);

        if ($affected === 0) {
            throw new RuntimeException('Upload session cannot be claimed for processing: invalid status or expired.');
        }

        $session->refresh();

        return true;
    }

    /**
     * Atomically transition session from consuming back to open.
     */
    public function releaseClaim(UploadSession $session): bool
    {
        $affected = UploadSession::where('id', $session->id)
            ->where('status', UploadSession::STATUS_CONSUMING)
            ->update([
                'status' => UploadSession::STATUS_OPEN,
                'updated_at' => now(),
            ]);

        if ($affected === 0) {
            return false;
        }

        $session->refresh();

        return true;
    }

    /**
     * Transition session and its files to consumed status after processing completes.
     */
    public function markConsumed(UploadSession $session): void
    {
        $session->status = UploadSession::STATUS_CONSUMED;
        $session->save();

        UploadFile::where('upload_session_id', $session->id)
            ->where('status', UploadFile::STATUS_STORED)
            ->update([
                'status' => UploadFile::STATUS_CONSUMED,
                'updated_at' => now(),
            ]);
    }
}
