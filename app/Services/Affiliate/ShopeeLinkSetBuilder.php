<?php

namespace App\Services\Affiliate;

use App\Models\AffiliateAccount;
use App\Models\Setting;
use App\Models\User;
use App\Services\AddLiveTag\ShopeeLinkClient;
use App\Services\Url\ShopeeAffiliateUrl;

/**
 * Dựng bộ link affiliate của một sản phẩm Shopee: link THƯỜNG + link riêng cho kênh Reels
 * Facebook / Instagram, mỗi link dùng đúng Affiliate ID của kênh đó
 * (`AffiliateAccountResolver`: gán riêng user → mặc định kênh).
 *
 * Link kênh chỉ được tạo riêng khi kênh có ID KHÁC link thường. Kênh chưa có ID, hoặc trùng
 * ID link thường, không có khóa trong `channel_links` — nơi dùng tự rơi về link thường.
 *
 * AddLiveTag (nếu bật) được gọi MỘT lần cho mỗi Affiliate ID khác nhau, kèm `aff_id` để API chọn
 * đúng tài khoản (cần cookie của tài khoản đó đã lưu ở addlivetag.com). Link rút gọn chỉ được nhận khi
 * API trả đúng `aff_id` đã yêu cầu; ID chưa có cookie / API lỗi dùng link an_redir trực tiếp (nhận mọi
 * Affiliate ID). Sub ID dùng chung để đơn vẫn quy về đúng người dùng.
 */
class ShopeeLinkSetBuilder
{
    /** Kênh Reels có link riêng. */
    public const CHANNELS = [AffiliateAccount::FACEBOOK, AffiliateAccount::INSTAGRAM];

    public function __construct(
        private readonly AffiliateAccountResolver $accounts,
        private readonly ShopeeLinkClient $addLiveTag,
        private readonly AffiliateSubId $subIds,
    ) {}

    /**
     * @param  string  $cleanUrl  URL sản phẩm Shopee đã bỏ query
     * @return array{affiliate_url: string, channel_links: ?array<string, array{url: string, account_id: int}>}
     */
    public function build(string $cleanUrl, ?User $user, bool $useAddLiveTag = true): array
    {
        $mainId = $this->accounts->externalIdFor($user, AffiliateAccount::SHOPEE)
            ?? trim((string) Setting::get('affiliate.direct.shopee_affiliate_id', ''));
        $subId = $user !== null ? $this->subIds->subIdFor($user, 'shopee', $user->username ?? '') : '';

        $useApi = $useAddLiveTag && $this->addLiveTag->enabled();
        $apiByAffiliateId = [];

        // Mỗi Affiliate ID KHÁC NHAU gọi API đúng một lần (tham số `aff_id` chọn tài khoản); kênh dùng
        // chung ID (vd Facebook + Instagram) dùng lại kết quả. Tài khoản chưa có cookie ở AddLiveTag /
        // API lỗi ⇒ null ⇒ link an_redir đầy đủ cho ID đó.
        $apiFor = function (string $affiliateId) use ($useApi, $cleanUrl, $subId, &$apiByAffiliateId): ?array {
            if (! $useApi) {
                return null;
            }

            if (! array_key_exists($affiliateId, $apiByAffiliateId)) {
                $apiByAffiliateId[$affiliateId] = $this->addLiveTag->generate($cleanUrl, $subId, $affiliateId !== '' ? $affiliateId : null);
            }

            return $apiByAffiliateId[$affiliateId];
        };

        $urlFor = function (string $affiliateId) use ($apiFor, $cleanUrl, $subId): string {
            $api = $apiFor($affiliateId);

            // Chỉ nhận link rút gọn khi API tạo trên ĐÚNG Affiliate ID cần dùng (nếu không hoa hồng về tài khoản khác).
            if ($api !== null && ($affiliateId === '' || $api['aff_id'] === $affiliateId)) {
                return $api['short_link'];
            }

            return ShopeeAffiliateUrl::build($cleanUrl, $affiliateId, $subId);
        };

        $channels = [];

        foreach (self::CHANNELS as $channel) {
            $account = $this->accounts->forUser($user, $channel);
            $id = trim((string) $account?->external_id);

            if ($account === null || $id === '' || $id === $mainId) {
                continue;
            }

            $channels[$channel] = ['url' => $urlFor($id), 'account_id' => $account->id];
        }

        return [
            'affiliate_url' => $urlFor($mainId),
            'channel_links' => $channels === [] ? null : $channels,
        ];
    }
}
