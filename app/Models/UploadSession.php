<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class UploadSession extends Model
{
    use HasUuids;

    public const STATUS_OPEN = 'open';

    public const STATUS_CONSUMING = 'consuming';

    public const STATUS_CONSUMED = 'consumed';

    public const STATUS_EXPIRED = 'expired';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id',
        'user_id',
        'guest_key',
        'tool',
        'status',
        'max_files',
        'max_total_bytes',
        'max_file_bytes',
        'expires_at',
    ];

    protected $casts = [
        'max_files' => 'integer',
        'max_total_bytes' => 'integer',
        'max_file_bytes' => 'integer',
        'expires_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function files(): HasMany
    {
        return $this->hasMany(UploadFile::class, 'upload_session_id');
    }

    public function isExpired(): bool
    {
        return $this->status === self::STATUS_EXPIRED || ($this->expires_at && $this->expires_at->isPast());
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_OPEN && ! $this->isExpired();
    }

    public function isOwnedBy(?int $userId, ?string $guestKey): bool
    {
        if ($this->user_id !== null) {
            return $userId !== null && (int) $this->user_id === (int) $userId;
        }

        if ($this->guest_key !== null) {
            return $guestKey !== null && hash_equals((string) $this->guest_key, (string) $guestKey);
        }

        return false;
    }
}
