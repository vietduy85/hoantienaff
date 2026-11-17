<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Reels trong kho do admin nhập tay. Chỉ Reels đã xác minh thuộc Page Facebook /
 * Instagram Professional của HoanTien (verified_at) và đang bật mới được comment.
 */
class SocialReel extends Model
{
    public const FACEBOOK = 'facebook';

    public const INSTAGRAM = 'instagram';

    public const PLATFORMS = [self::FACEBOOK => 'Facebook', self::INSTAGRAM => 'Instagram'];

    protected $fillable = [
        'platform',
        'affiliate_account_id',
        'media_id',
        'permalink',
        'title',
        'keywords',
        'is_active',
        'verified_at',
        'verify_error',
        'usage_count',
        'last_comment_at',
        'created_by',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'verified_at' => 'datetime',
        'last_comment_at' => 'datetime',
        'usage_count' => 'integer',
    ];

    public function comments(): HasMany
    {
        return $this->hasMany(SocialReelComment::class);
    }

    /** Affiliate ID sở hữu Reels (xem ReelAccounts); null = Reels cũ, thuộc ID đang chạy lúc bắt đầu chia theo ID. */
    public function affiliateAccount(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(AffiliateAccount::class);
    }

    public function scopeUsable(Builder $query): Builder
    {
        return $query->where('is_active', true)->whereNotNull('verified_at')->whereNotNull('media_id');
    }

    /** @return list<string> từ khoá thường, đã bỏ khoảng trắng thừa. */
    public function keywordList(): array
    {
        return array_values(array_filter(array_map(
            fn ($k) => mb_strtolower(trim($k)),
            explode(',', (string) $this->keywords)
        )));
    }

    public function platformLabel(): string
    {
        return self::PLATFORMS[$this->platform] ?? $this->platform;
    }
}
