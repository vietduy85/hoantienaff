<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Tài khoản Affiliate theo sàn: tên gợi nhớ + ID dùng khi tạo link.
 *
 * Ý nghĩa "ID" theo sàn (xem PLATFORMS):
 *  - shopee / shopeefood: Affiliate ID Shopee (an_redir affiliate_id / utm_source=an_{id})
 *  - tiktok: creator_username trên RioHub
 *  - lazada: user_token Lazada Affiliate (bí mật)
 *  - accesstrade: access token AccessTrade (bí mật)
 *
 * external_id luôn lưu mã hoá; ID bí mật chỉ hiển thị dạng che (maskedId()).
 * Đồng bộ đơn KHÔNG dùng bảng này — vẫn chạy theo key cấu hình hệ thống.
 */
class AffiliateAccount extends Model
{
    public const SHOPEE = 'shopee';

    public const SHOPEEFOOD = 'shopeefood';

    public const TIKTOK = 'tiktok';

    public const LAZADA = 'lazada';

    public const ACCESSTRADE = 'accesstrade';

    /**
     * @var array<string, array{label: string, id_label: string, hint: string, secret: bool}>
     */
    public const PLATFORMS = [
        self::SHOPEE => [
            'label' => 'Shopee',
            'id_label' => 'Affiliate ID',
            'hint' => 'Affiliate ID trong Shopee Affiliate (VD: 17342330566).',
            'secret' => false,
        ],
        self::SHOPEEFOOD => [
            'label' => 'ShopeeFood',
            'id_label' => 'Affiliate ID',
            'hint' => 'Affiliate ID Shopee dùng cho link ShopeeFood (utm_source=an_{ID}).',
            'secret' => false,
        ],
        self::TIKTOK => [
            'label' => 'TikTok Shop',
            'id_label' => 'Creator username',
            'hint' => 'creator_username trên RioHub. API key RioHub dùng chung trong .env.',
            'secret' => false,
        ],
        self::LAZADA => [
            'label' => 'Lazada',
            'id_label' => 'User token',
            'hint' => 'userToken Lazada Affiliate. App key/secret dùng chung trong .env.',
            'secret' => true,
        ],
        self::ACCESSTRADE => [
            'label' => 'AccessTrade',
            'id_label' => 'Access token',
            'hint' => 'Access token tài khoản AccessTrade.',
            'secret' => true,
        ],
    ];

    protected $fillable = [
        'platform',
        'name',
        'external_id',
        'is_default',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'external_id' => 'encrypted',
            'is_default' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /** @return array<int, string> */
    public static function platformKeys(): array
    {
        return array_keys(self::PLATFORMS);
    }

    public static function platformLabel(string $platform): string
    {
        return self::PLATFORMS[$platform]['label'] ?? $platform;
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeForPlatform(Builder $query, string $platform): Builder
    {
        return $query->where('platform', $platform);
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'affiliate_account_user')
            ->withPivot('platform')
            ->withTimestamps();
    }

    public function isSecret(): bool
    {
        return (bool) (self::PLATFORMS[$this->platform]['secret'] ?? false);
    }

    /** ID an toàn để hiển thị: ID bí mật chỉ lộ 4 ký tự cuối. */
    public function maskedId(): string
    {
        $id = (string) $this->external_id;

        if (! $this->isSecret()) {
            return $id;
        }

        return '••••••••'.mb_substr($id, -4);
    }
}
