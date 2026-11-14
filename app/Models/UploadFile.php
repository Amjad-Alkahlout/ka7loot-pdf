<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UploadFile extends Model
{
    use HasUuids;

    public const STATUS_UPLOADING = 'uploading';

    public const STATUS_STORED = 'stored';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_CONSUMED = 'consumed';

    public const THUMB_NONE = 'none';

    public const THUMB_PENDING = 'pending';

    public const THUMB_READY = 'ready';

    public const THUMB_FAILED = 'failed';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id',
        'upload_session_id',
        'client_file_id',
        'original_name',
        'declared_size',
        'stored_size',
        'detected_mime',
        'sha256',
        'status',
        'error_code',
        'storage_path',
        'thumb_status',
        'attempt_token',
        'last_progress_at',
    ];

    protected $casts = [
        'declared_size' => 'integer',
        'stored_size' => 'integer',
        'last_progress_at' => 'datetime',
    ];

    public function session(): BelongsTo
    {
        return $this->belongsTo(UploadSession::class, 'upload_session_id');
    }

    public function isStored(): bool
    {
        return $this->status === self::STATUS_STORED;
    }
}
