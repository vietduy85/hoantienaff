<?php

namespace App\Services\Social;

use App\Models\AffiliateAccount;
use App\Models\AffiliateAccountPlatform;
use App\Models\LinkRequest;
use App\Models\Setting;
use App\Models\SocialReel;
use App\Services\Affiliate\AffiliateAccountResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reels theo Affiliate ID: mỗi lúc chỉ MỘT ID "đang chạy" cho Facebook / Instagram (= ID mặc định của kênh
 * Facebook ở trang Affiliate ID). Kho Reels, Page + hồ sơ trình duyệt của bot, hệ số khuyến mãi và token API
 * Facebook được lưu riêng theo từng ID; chuyển ID là chuyển cả bộ.
 *
 * Cấu hình riêng lưu ở `settings` với khoá "<khoá cũ>@acc<id>". Cấu hình cũ (khoá không hậu tố) và Reels chưa
 * gán ID thuộc về ID đang chạy lúc bắt đầu dùng tính năng này (legacyId), nên không phải nhập lại.
 */
class ReelAccounts
{
    public const CHANNELS = [AffiliateAccount::FACEBOOK, AffiliateAccount::INSTAGRAM];

    private const LEGACY_KEY = 'social.reels.legacy_account_id';

    private static ?bool $reelColumn = null;

    public function __construct(private readonly AffiliateAccountResolver $resolver) {}

    /** ID đang chạy Reels; null = kênh Facebook chưa chọn ID (link Facebook dùng chung link thường). */
    public function activeId(): ?int
    {
        return $this->active()?->id;
    }

    public function active(): ?AffiliateAccount
    {
        return $this->resolver->defaultFor(AffiliateAccount::FACEBOOK);
    }

    /** Các ID chọn được để chạy Reels. */
    public function choices(): Collection
    {
        return AffiliateAccount::query()->active()->forPlatform(AffiliateAccount::FACEBOOK)->orderBy('name')->get();
    }

    /** ID của link đã tạo trên kênh này (lưu trong channel_links lúc tạo link); không có thì ID đang chạy. */
    public function idForLink(LinkRequest $link, string $platform): ?int
    {
        $id = $link->channel_links[$platform]['account_id'] ?? null;

        return $id !== null ? (int) $id : $this->activeId();
    }

    /**
     * ID sở hữu cấu hình cũ (khoá không hậu tố) và Reels chưa gán ID: ID mặc định của kênh Facebook / Instagram
     * lần đầu được hỏi (chốt lại, chuyển ID sau đó không đổi).
     *
     * @return list<int>
     */
    public function legacyIds(): array
    {
        $stored = Setting::get(self::LEGACY_KEY);

        if ($stored === null) {
            $stored = collect(self::CHANNELS)->map(fn ($p) => $this->resolver->defaultFor($p)?->id)->filter()->unique()->implode(',');
            Setting::set(self::LEGACY_KEY, $stored);
        }

        return array_values(array_filter(array_map('intval', explode(',', (string) $stored))));
    }

    /** ID này dùng cấu hình cũ khi chưa lưu riêng (kể cả giá trị trong .env). */
    public function isLegacy(?int $accountId = null): bool
    {
        $accountId ??= $this->activeId();

        return $accountId === null || in_array($accountId, $this->legacyIds(), true);
    }

    /** Đọc cấu hình của một ID (mặc định ID đang chạy); null = ID đó chưa lưu. */
    public function get(string $key, ?int $accountId = null): ?string
    {
        $accountId ??= $this->activeId();

        if ($accountId === null) {
            return Setting::get($key);
        }

        $own = Setting::get(self::scoped($key, $accountId));

        if ($own !== null) {
            return (string) $own;
        }

        return $this->isLegacy($accountId) ? Setting::get($key) : null;
    }

    public function set(string $key, ?string $value, ?int $accountId = null): void
    {
        $accountId ??= $this->activeId();

        Setting::set($accountId === null ? $key : self::scoped($key, $accountId), $value ?? '');
    }

    /** Chuyển ID chạy Reels: ID này thành mặc định của kênh Facebook và Instagram (link Facebook mới dùng ID này). */
    public function switchTo(AffiliateAccount $account): void
    {
        $this->legacyIds(); // chốt chủ cấu hình cũ trước khi đổi

        DB::transaction(function () use ($account) {
            foreach (self::CHANNELS as $platform) {
                AffiliateAccountPlatform::query()->where('platform', $platform)->update(['is_default' => false]);
                AffiliateAccountPlatform::query()->updateOrCreate(
                    ['affiliate_account_id' => $account->id, 'platform' => $platform],
                    ['is_default' => true],
                );
            }
        });
    }

    /** Reels thuộc một ID (Reels chưa gán ID thuộc ID cũ). Chưa chạy migration thì không lọc. */
    public function scopeReels(Builder $query, ?int $accountId): Builder
    {
        if (! self::hasReelColumn() || $accountId === null) {
            return $query;
        }

        return $query->where(fn (Builder $q) => $q->where('affiliate_account_id', $accountId)
            ->when($this->isLegacy($accountId), fn (Builder $q) => $q->orWhereNull('affiliate_account_id')));
    }

    /** Reels của ID đang chạy. */
    public function reels(): Builder
    {
        return $this->scopeReels(SocialReel::query(), $this->activeId());
    }

    /** Thuộc tính gán Reels mới cho ID đang chạy (bỏ qua khi chưa chạy migration). */
    public function newReelAttributes(): array
    {
        return self::hasReelColumn() && $this->activeId() !== null ? ['affiliate_account_id' => $this->activeId()] : [];
    }

    public static function hasReelColumn(): bool
    {
        return self::$reelColumn ??= Schema::hasColumn('social_reels', 'affiliate_account_id');
    }

    /** Test đổi schema giữa chừng thì gọi để đọc lại. */
    public static function flushSchemaCache(): void
    {
        self::$reelColumn = null;
    }

    private static function scoped(string $key, int $accountId): string
    {
        return $key.'@acc'.$accountId;
    }
}
