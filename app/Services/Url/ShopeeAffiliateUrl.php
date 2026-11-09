<?php

namespace App\Services\Url;

/**
 * Dựng link affiliate Shopee dạng `s.shopee.vn/an_redir` — CÙNG định dạng mà
 * `DirectLinkStrategy` và `DashboardCreateDirectLinkController` đang dùng (bỏ query
 * của link sản phẩm, gắn affiliate_id + sub_id), để link tạo hàng loạt khớp hệt link
 * người dùng tạo từng cái.
 */
final class ShopeeAffiliateUrl
{
    public static function build(string $landingUrl, string $affiliateId, string $subId): string
    {
        $cleanUrl = explode('?', $landingUrl)[0];

        return 'https://s.shopee.vn/an_redir'
            .'?origin_link='.rawurlencode($cleanUrl)
            .'&affiliate_id='.$affiliateId
            .'&sub_id='.$subId;
    }
}
