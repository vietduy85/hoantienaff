<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Một thông báo ở chuông của user. Xem App\Services\Notifications\UserNotificationSync.
 */
class UserNotification extends Model
{
    public const CATEGORY_AFF = 'aff';

    public const CATEGORY_CARD = 'card';

    /** Thông báo giữ tối đa N ngày (tính theo thời điểm sự kiện). */
    public const KEEP_DAYS = 30;

    protected $fillable = [
        'user_id', 'category', 'kind', 'dedupe_key', 'icon', 'title', 'body', 'url', 'external', 'read_at',
        'created_at', 'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'external' => 'boolean',
            'read_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
