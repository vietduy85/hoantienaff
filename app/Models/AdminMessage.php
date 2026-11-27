<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Một lần Admin gửi tin tới chuông thông báo (Quản trị → Gửi tin nhắn).
 * Xem App\Services\Notifications\AdminMessageService.
 */
class AdminMessage extends Model
{
    public const AUDIENCE_ALL = 'all';

    public const AUDIENCE_SEGMENT = 'segment';

    public const AUDIENCE_USERS = 'users';

    /** Loại dòng ở user_notifications của tin Admin. */
    public const KIND = 'admin_message';

    public const DEFAULT_ICON = '📩';

    protected $fillable = [
        'title', 'body', 'url', 'icon', 'audience', 'segment', 'recipient_ids', 'recipient_count',
        'push', 'push_sent', 'created_by', 'revoked_at',
    ];

    protected function casts(): array
    {
        return [
            'recipient_ids' => 'array',
            'recipient_count' => 'integer',
            'push' => 'boolean',
            'push_sent' => 'integer',
            'revoked_at' => 'datetime',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function dedupeKey(): string
    {
        return 'msg:'.$this->id;
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }
}
