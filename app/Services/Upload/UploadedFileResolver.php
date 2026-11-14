<?php

namespace App\Services\Upload;

use App\Models\UploadFile;
use App\Models\UploadSession;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class UploadedFileResolver
{
    /**
     * Resolve and verify uploaded files for backend tool processing in requested order.
     *
     * @param string $sessionId UploadSession UUID
     * @param array<string> $orderedFileIds Ordered list of file UUIDs (or client_file_ids)
     * @param array{user_id: int|null, guest_key: string|null} $owner Owner identity
     * @return array<int, array{
     *     id: string,
     *     original_name: string,
     *     absolute_path: string,
     *     size: int,
     *     mime: string
     * }>
     * @throws ModelNotFoundException
     * @throws RuntimeException
     */
    public function forProcessing(string $sessionId, array $orderedFileIds, array $owner): array
    {
        /** @var UploadSession|null $session */
        $session = UploadSession::find($sessionId);
        if (! $session) {
            throw (new ModelNotFoundException())->setModel(UploadSession::class, $sessionId);
        }

        $userId = $owner['user_id'] ?? null;
        $guestKey = $owner['guest_key'] ?? null;
        if (! $session->isOwnedBy($userId, $guestKey)) {
            throw (new ModelNotFoundException())->setModel(UploadSession::class, $sessionId);
        }

        if ($session->status !== UploadSession::STATUS_OPEN && $session->status !== UploadSession::STATUS_CONSUMING) {
            throw new RuntimeException("Upload session [{$sessionId}] is in invalid status [{$session->status}] for processing.");
        }

        if ($session->isExpired()) {
            throw new RuntimeException("Upload session [{$sessionId}] has expired.");
        }

        $files = UploadFile::where('upload_session_id', $session->id)->get();
        $filesById = [];
        $filesByClientId = [];

        foreach ($files as $file) {
            $filesById[$file->id] = $file;
            $filesByClientId[$file->client_file_id] = $file;
        }

        $disk = Storage::disk(config('uploads.disk', 'local'));
        $result = [];

        foreach ($orderedFileIds as $requestedId) {
            $file = $filesById[$requestedId] ?? $filesByClientId[$requestedId] ?? null;

            if (! $file) {
                throw new RuntimeException("File [{$requestedId}] not found in upload session [{$sessionId}].");
            }

            if ($file->status !== UploadFile::STATUS_STORED) {
                throw new RuntimeException("File [{$requestedId}] has invalid status [{$file->status}] and cannot be processed.");
            }

            if (! $file->storage_path) {
                throw new RuntimeException("File [{$requestedId}] has no recorded storage path.");
            }

            $absolutePath = $disk->path($file->storage_path);
            if (! file_exists($absolutePath)) {
                throw new RuntimeException("Physical file for [{$requestedId}] is missing at path [{$absolutePath}].");
            }

            $result[] = [
                'id' => (string) $file->id,
                'original_name' => (string) $file->original_name,
                'absolute_path' => $absolutePath,
                'size' => (int) ($file->stored_size ?? filesize($absolutePath)),
                'mime' => (string) ($file->detected_mime ?? 'application/octet-stream'),
            ];
        }

        return $result;
    }
}
