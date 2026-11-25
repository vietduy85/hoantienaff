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
    /**
     * Trang "cào xu / hoàn xu" (shopee.vn/cashback/<mã>, games.shopee.vn/...): chỉ mở được trong app Shopee
     * khi đi qua universal-link của games.shopee.vn và có `__dsrn__=1` (đã thử trên điện thoại 22/11/2026:
     * bỏ query thì app không vào được trang).
     */
    private const CASHBACK_PATH = '#^/(?:universal-link/)?cashback/([A-Za-z0-9]+)/?$#';

    public static function build(string $landingUrl, string $affiliateId, string $subId): string
    {
        $cleanUrl = self::landing($landingUrl);

        return 'https://s.shopee.vn/an_redir'
            .'?origin_link='.rawurlencode($cleanUrl)
            .'&affiliate_id='.$affiliateId
            .'&sub_id='.$subId;
    }

    /**
     * Trang đích để tạo link affiliate: bỏ query (tham số theo dõi / affiliate của người khác).
     * Riêng trang cào xu: dựng lại link mở app `games.shopee.vn/universal-link/cashback/<mã>?__dsrn__=1`.
     * Gọi lại trên kết quả cho ra đúng kết quả đó.
     */
    public static function landing(string $url): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $path = (string) parse_url($url, PHP_URL_PATH);

        if (($host === 'shopee.vn' || str_ends_with($host, '.shopee.vn')) && preg_match(self::CASHBACK_PATH, $path, $m)) {
            return 'https://games.shopee.vn/universal-link/cashback/'.$m[1].'?__dsrn__=1';
        }

        return explode('?', $url)[0];
    }
}
