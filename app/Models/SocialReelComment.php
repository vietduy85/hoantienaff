<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Một lần comment link hoàn tiền lên Reels (mỗi link tối đa 1 lần / nền tảng). */
class SocialReelComment extends Model
{
    public const PENDING = 'pending';

    public const PUBLISHING = 'publishing';

    public const PUBLISHED = 'published';

    public const FAILED = 'failed';

    protected $fillable = [
        'social_reel_id',
        'link_request_id',
        'user_id',
        'platform',
        'page_name',
        'is_test',
        'message',
        'status',
        'platform_comment_id',
        'error',
        'published_at',
    ];

    protected $casts = [
        'is_test' => 'boolean',
        'published_at' => 'datetime',
    ];

    public function reel(): BelongsTo
    {
        return $this->belongsTo(SocialReel::class, 'social_reel_id');
    }

    public function linkRequest(): BelongsTo
    {
        return $this->belongsTo(LinkRequest::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Số giây từ lúc user bấm "Mua ngay" (tạo comment) tới lúc comment hiện trên Reels; null nếu chưa đăng / comment thử. */
    public function waitSeconds(): ?int
    {
        if ($this->is_test || $this->status !== self::PUBLISHED || $this->published_at === null || $this->created_at === null) {
            return null;
        }

        return (int) $this->created_at->diffInSeconds($this->published_at, true);
    }
}
