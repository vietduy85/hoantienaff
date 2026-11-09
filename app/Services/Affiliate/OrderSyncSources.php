<?php

namespace App\Services\Affiliate;

use App\Models\AffiliateAccount;
use App\Models\AffiliateAccountPlatform;
use App\Models\Setting;
use App\Services\ShopeeFood\ShopeeFoodClient;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Danh sách "nguồn lấy đơn" Shopee / ShopeeFood: mỗi nguồn là một thông tin đăng nhập
 * (API key AddLiveTag hoặc cookie ShopeeFood) gắn với một Affiliate ID.
 *
 * Dữ liệu đơn từ API KHÔNG có trường nào cho biết đơn thuộc ID nào, nên ID chỉ biết được qua
 * thông tin đăng nhập đã dùng để lấy đơn. Mỗi nguồn trả về:
 *   - `account`: Affiliate ID gắn nhãn cho đơn lấy được (null = chưa phân loại)
 *   - `label`:   tên hiển thị trong log / báo cáo (không bao giờ chứa key hay cookie)
 *   - `secret`:  thông tin đăng nhập RIÊNG của ID; null nghĩa là dùng thông tin hệ thống đang chạy
 *                (client mặc định) — đường cũ, giữ nguyên hành vi khi chưa cấu hình ID nào.
 *
 * Nguồn hệ thống LUÔN đứng đầu danh sách (kể cả khi key trống) để hành vi cũ không đổi.
 * Chỉ gắn nhãn, không bao giờ ảnh hưởng hoa hồng, cashback hay ví.
 *
 * Gắn nhãn cho nguồn hệ thống: ID có thông tin đăng nhập TRÙNG nguồn hệ thống; nếu không có thì ID
 * có Affiliate ID khớp cấu hình hệ thống (`affiliate.direct.shopee_affiliate_id`) và chưa có
 * thông tin đăng nhập riêng; nếu cũng không có thì để trống.
 */
class OrderSyncSources
{
    public const SHOPEE = 'shopee';

    public const SHOPEEFOOD = 'shopeefood';

    /**
     * @return list<array{account: ?AffiliateAccount, label: string, secret: ?string}>
     */
    public function shopee(): array
    {
        return $this->build(
            column: 'sync_api_key',
            systemSecret: trim((string) config('services.addlivetag.api_key', '')),
            hasOwn: fn (AffiliateAccount $a) => $a->hasSyncApiKey(),
            secretOf: fn (AffiliateAccount $a) => trim((string) $a->sync_api_key),
        );
    }

    /**
     * @return list<array{account: ?AffiliateAccount, label: string, secret: ?string}>
     */
    public function shopeeFood(): array
    {
        return $this->build(
            column: 'sync_cookie',
            // Cùng nguồn cookie mà client đồng bộ ShopeeFood đang dùng (file mã hoá hoặc config).
            systemSecret: trim((string) (app(ShopeeFoodClient::class)->getCookie() ?? '')),
            hasOwn: fn (AffiliateAccount $a) => $a->hasSyncCookie(),
            secretOf: fn (AffiliateAccount $a) => trim((string) $a->sync_cookie),
        );
    }

    /**
     * @param  \Closure(AffiliateAccount): bool  $hasOwn
     * @param  \Closure(AffiliateAccount): string  $secretOf
     * @return list<array{account: ?AffiliateAccount, label: string, secret: ?string}>
     */
    private function build(string $column, string $systemSecret, \Closure $hasOwn, \Closure $secretOf): array
    {
        $accounts = $this->accounts($column);

        $own = $accounts->filter($hasOwn)->values();
        $matchingSystem = $systemSecret !== ''
            ? $own->first(fn (AffiliateAccount $a) => $secretOf($a) === $systemSecret)
            : null;

        $systemAccount = $matchingSystem ?? $this->accountMatchingSystemId($accounts->reject($hasOwn));

        $sources = [];

        // Nguồn hệ thống luôn có khi chưa ID nào có thông tin riêng (giữ hành vi cũ, kể cả báo lỗi thiếu
        // key). Khi các ID đã có thông tin riêng mà hệ thống không còn thông tin nào thì bỏ qua nguồn này
        // để không báo lỗi "thiếu key" oan.
        if ($systemSecret !== '' || $own->isEmpty()) {
            $sources[] = [
                'account' => $systemAccount,
                'label' => $systemAccount !== null ? $systemAccount->name : 'Cấu hình hệ thống',
                'secret' => null,
            ];
        }

        foreach ($own as $account) {
            if ($matchingSystem !== null && $account->is($matchingSystem)) {
                continue;
            }

            $sources[] = ['account' => $account, 'label' => $account->name, 'secret' => $secretOf($account)];
        }

        return $sources;
    }

    /** Tài khoản có Affiliate ID khớp cấu hình hệ thống (ID mà thông tin hệ thống đang lấy đơn). */
    public function systemAccount(): ?AffiliateAccount
    {
        return $this->accountMatchingSystemId($this->accounts(null));
    }

    private function accountMatchingSystemId(Collection $accounts): ?AffiliateAccount
    {
        $systemId = trim((string) Setting::get('affiliate.direct.shopee_affiliate_id', ''));

        if ($systemId === '') {
            return null;
        }

        return $accounts->first(fn (AffiliateAccount $a) => trim((string) $a->external_id) === $systemId);
    }

    /**
     * ID Shopee (chưa gồm dữ liệu cũ của TikTok / Lazada / AccessTrade). Chưa migrate thì trả rỗng
     * để chỉ còn nguồn hệ thống, đồng bộ vẫn chạy như trước.
     *
     * @return Collection<int, AffiliateAccount>
     */
    private function accounts(?string $requiredColumn): Collection
    {
        if (! Schema::hasTable('affiliate_accounts')
            || ($requiredColumn !== null && ! Schema::hasColumn('affiliate_accounts', $requiredColumn))
        ) {
            return collect();
        }

        if (! Schema::hasTable('affiliate_account_platforms')) {
            return collect();
        }

        return AffiliateAccount::query()
            ->whereIn('affiliate_accounts.id', AffiliateAccountPlatform::query()
                ->select('affiliate_account_id')
                ->whereIn('platform', AffiliateAccount::MANAGED))
            ->orderBy('affiliate_accounts.id')
            ->get();
    }
}
