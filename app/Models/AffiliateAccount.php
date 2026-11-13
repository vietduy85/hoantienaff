<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * Tài khoản Affiliate: tên gợi nhớ + ID dùng khi tạo link, dùng được cho NHIỀU kênh.
 *
 * Kênh dùng ID này và "ID mặc định của kênh" nằm ở bảng `affiliate_account_platforms`
 * (xem `platformLinks()`); các cột `platform` / `is_default` của chính bảng này là dữ liệu
 * cũ, code mới không đọc.
 *
 * Ý nghĩa "ID" theo kênh (xem PLATFORMS):
 *  - shopee / shopeefood / facebook / instagram: Affiliate ID Shopee
 *    (an_redir affiliate_id / utm_source=an_{id}); facebook, instagram là link mua qua Reels
 *  - tiktok: creator_username trên RioHub        } không quản lý trên giao diện,
 *  - lazada: user_token Lazada Affiliate         } mặc định dùng cấu hình hệ thống;
 *  - accesstrade: access token AccessTrade       } dữ liệu cũ (nếu có) vẫn được áp dụng
 *
 * external_id luôn lưu mã hoá; ID bí mật chỉ hiển thị dạng che (maskedId()).
 * Đồng bộ đơn KHÔNG dùng bảng này — vẫn chạy theo key cấu hình hệ thống.
 */
class AffiliateAccount extends Model
{
    public const SHOPEE = 'shopee';

    public const SHOPEEFOOD = 'shopeefood';

    public const FACEBOOK = 'facebook';

    public const INSTAGRAM = 'instagram';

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
        self::FACEBOOK => [
            'label' => 'Facebook Reels',
            'id_label' => 'Affiliate ID',
            'hint' => 'Affiliate ID Shopee dùng cho link mua qua Reels Facebook.',
            'secret' => false,
        ],
        self::INSTAGRAM => [
            'label' => 'Instagram Reels',
            'id_label' => 'Affiliate ID',
            'hint' => 'Affiliate ID Shopee dùng cho link mua qua Reels Instagram.',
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

    /**
     * Các kênh hiển thị và chọn được trên trang quản trị. TikTok / Lazada / AccessTrade
     * dùng API với tài khoản mặc định riêng nên chưa đưa vào.
     *
     * @var array<int, string>
     */
    public const MANAGED = [
        self::SHOPEE,
        self::SHOPEEFOOD,
        self::FACEBOOK,
        self::INSTAGRAM,
    ];

    protected $fillable = [
        'platform',
        'name',
        'external_id',
        'is_default',
        'is_active',
    ];

    /**
     * Thông tin đăng nhập lấy đơn (API key AddLiveTag, cookie ShopeeFood) không bao giờ được
     * serialize ra ngoài; chỉ ghi qua `forceFill()` ở trang quản trị.
     */
    protected $hidden = [
        'sync_api_key',
        'sync_cookie',
    ];

    protected function casts(): array
    {
        return [
            'external_id' => 'encrypted',
            'sync_api_key' => 'encrypted',
            'sync_cookie' => 'encrypted',
            'sync_cookie_updated_at' => 'datetime',
            'is_default' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /**
     * Affiliate ID theo tên tài khoản Shopee (trường `affiliate` trong API AddLiveTag), không phân biệt hoa thường.
     * Chưa migrate cột thì trả rỗng để đồng bộ chạy như cũ.
     *
     * @return array<string, int>
     */
    public static function idsByShopeeUsername(): array
    {
        if (! \Illuminate\Support\Facades\Schema::hasColumn('affiliate_accounts', 'shopee_username')) {
            return [];
        }

        return self::query()
            ->whereNotNull('shopee_username')
            ->where('shopee_username', '!=', '')
            ->get(['id', 'shopee_username'])
            ->mapWithKeys(fn (self $a) => [mb_strtolower(trim((string) $a->shopee_username)) => $a->id])
            ->all();
    }

    public function hasSyncApiKey(): bool
    {
        return trim((string) $this->sync_api_key) !== '';
    }

    public function hasSyncCookie(): bool
    {
        return trim((string) $this->sync_cookie) !== '';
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

    /** Tài khoản được dùng cho kênh này (theo bảng nối, không theo cột `platform` cũ). */
    public function scopeForPlatform(Builder $query, string $platform): Builder
    {
        return $query->whereIn('affiliate_accounts.id', AffiliateAccountPlatform::query()
            ->select('affiliate_account_id')
            ->where('platform', $platform));
    }

    public function platformLinks(): HasMany
    {
        return $this->hasMany(AffiliateAccountPlatform::class, 'affiliate_account_id');
    }

    /** @return array<int, string> các kênh đang dùng ID này */
    public function platformKeysUsed(): array
    {
        return $this->platformLinks->pluck('platform')->all();
    }

    public function usesPlatform(string $platform): bool
    {
        return $this->platformLinks->contains('platform', $platform);
    }

    public function isDefaultFor(string $platform): bool
    {
        return $this->platformLinks->contains(fn (AffiliateAccountPlatform $p) => $p->platform === $platform && $p->is_default);
    }

    /**
     * Đặt lại tập kênh của ID này. Kênh bị bỏ thì mất luôn vai trò mặc định và các
     * gán riêng cho người dùng ở kênh đó (không còn ý nghĩa). `$defaultFor` là các kênh
     * mà ID này được đặt làm mặc định (thay mặc định cũ của kênh).
     *
     * @param  array<int, string>  $platforms
     * @param  array<int, string>  $defaultFor
     */
    public function syncPlatforms(array $platforms, array $defaultFor = []): void
    {
        $platforms = array_values(array_unique($platforms));
        $defaultFor = array_values(array_intersect($defaultFor, $platforms));

        DB::transaction(function () use ($platforms, $defaultFor) {
            $this->platformLinks()->whereNotIn('platform', $platforms)->delete();

            DB::table('affiliate_account_user')
                ->where('affiliate_account_id', $this->id)
                ->whereNotIn('platform', $platforms)
                ->delete();

            foreach ($platforms as $platform) {
                $this->platformLinks()->firstOrCreate(['platform' => $platform], ['is_default' => false]);
            }

            foreach ($defaultFor as $platform) {
                AffiliateAccountPlatform::query()
                    ->where('platform', $platform)
                    ->where('affiliate_account_id', '!=', $this->id)
                    ->update(['is_default' => false]);

                $this->platformLinks()->where('platform', $platform)->update(['is_default' => true]);
            }

            // Cột cũ NOT NULL: giữ kênh đầu tiên cho tương thích, không dùng để quyết định gì.
            $this->forceFill(['platform' => $platforms[0] ?? $this->platform])->save();
        });

        $this->unsetRelation('platformLinks');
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
