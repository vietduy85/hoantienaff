<?php

namespace App\Support;

/**
 * Danh mục sự kiện thống kê truy cập (bảng `usage_events`).
 *
 * Chỉ các khoá khai báo ở đây mới được ghi: trình duyệt gửi tên sự kiện, máy chủ bỏ qua
 * mọi tên lạ (không tin dữ liệu từ client). Thêm nút cần đếm = thêm khoá ở đây rồi gắn
 * `data-track="<khoá>"` (bấm) hoặc `data-track-paste="<khoá>"` (dán) vào phần tử.
 *
 * Lượt xem trang: tra theo tên route trong VIEW_ROUTES, layout chính in thẻ meta
 * `usage-view` để trình duyệt gửi kèm (không ghi DB trong lúc render trang).
 */
final class UsageEvents
{
    /** Số ngày giữ dữ liệu chi tiết. */
    public const RETENTION_DAYS = 60;

    /** Mỗi lần gửi tối đa bấy nhiêu sự kiện. */
    public const MAX_BATCH = 50;

    /** Mở website (mỗi trình duyệt tối đa 1 lần/ngày) — dùng để đếm số người truy cập. */
    public const VISIT = 'visit';

    /** Bấm ô "Cài ứng dụng" (PWA) trong menu tài khoản (Avatar) — có ô tổng riêng trên trang thống kê. */
    public const PWA_INSTALL_CLICK = 'pwa_install_click';

    /** Nhóm → [khoá => nhãn]. Thứ tự ở đây là thứ tự hiển thị trên trang thống kê. */
    public const GROUPS = [
        'Tạo link' => [
            'link_paste' => 'Dán link vào ô tạo link',
            'link_create_click' => 'Bấm nút "Tạo link"',
            'buy_now_shopee' => 'Mua ngay – link Shopee',
            'buy_now_other' => 'Mua ngay – link sàn khác',
            'buy_now_facebook' => 'Mua ngay – Link Facebook',
            'buy_now_instagram' => 'Mua ngay – Link Instagram',
        ],
        'Ví tiền' => [
            'wallet_view' => 'Mở trang Ví tiền',
            'wallet_withdraw_click' => 'Bấm nút "Rút tiền"',
        ],
        'Thẻ tín dụng' => [
            'cc_view_index' => 'Mở Tổng quan thẻ',
            'cc_view_transactions' => 'Mở chi tiết giao dịch của thẻ',
            'cc_view_statements' => 'Mở Sao kê',
            'cc_view_reports' => 'Mở Báo cáo',
            'cc_view_compare' => 'Mở Lựa chọn thẻ',
            'cc_view_lookup' => 'Mở Tra cứu',
            'cc_view_cash_book' => 'Mở Sổ thu chi',
            'cc_view_settings' => 'Mở Cài đặt (các mục con)',
            'cc_tx_form_open' => 'Mở form nhập giao dịch',
            'cc_tx_saved' => 'Lưu giao dịch nhập tay',
            'cc_ai_image' => 'Nhập giao dịch bằng ảnh',
            'cc_ai_voice' => 'Nhập giao dịch bằng giọng nói',
        ],
        'Tài khoản' => [
            self::PWA_INSTALL_CLICK => 'Bấm "Cài ứng dụng" (menu Avatar)',
        ],
        'Tên miền' => [
            self::DOMAIN_OLD_VISIT => 'Truy cập web cũ hoantien.xyz',
            self::DOMAIN_NEW_VISIT => 'Truy cập web mới hoantienpro.vn',
        ],
    ];

    /** Mở web bằng tên miền cũ / mới (máy chủ tự ghi, tối đa 1 lần/người/ngày mỗi tên miền). */
    public const DOMAIN_OLD_VISIT = 'domain_old_visit';

    public const DOMAIN_NEW_VISIT = 'domain_new_visit';

    /** Sự kiện chỉ máy chủ được ghi (trình duyệt gửi lên bị bỏ qua); không tính vào "Lượt bấm / xem". */
    public const SERVER_ONLY = [self::DOMAIN_OLD_VISIT, self::DOMAIN_NEW_VISIT];

    /** Tên route (GET) → sự kiện xem trang. */
    public const VIEW_ROUTES = [
        'wallet.index' => 'wallet_view',
        'credit-cards.index' => 'cc_view_index',
        'credit-cards.transactions' => 'cc_view_transactions',
        'credit-cards.statements' => 'cc_view_statements',
        'credit-cards.reports' => 'cc_view_reports',
        'credit-cards.compare' => 'cc_view_compare',
        'credit-cards.lookup' => 'cc_view_lookup',
        'credit-cards.cash-book' => 'cc_view_cash_book',
        'credit-cards.manage' => 'cc_view_settings',
        'credit-cards.settings' => 'cc_view_settings',
        'credit-cards.policies' => 'cc_view_settings',
        'credit-cards.categories' => 'cc_view_settings',
        'credit-cards.cash-book.settings' => 'cc_view_settings',
    ];

    /** @return array<string, string> khoá => nhãn (không gồm `visit`). */
    public static function labels(): array
    {
        return array_merge(...array_values(self::GROUPS));
    }

    public static function isKnown(string $event): bool
    {
        return $event === self::VISIT
            || (array_key_exists($event, self::labels()) && ! in_array($event, self::SERVER_ONLY, true));
    }

    public const DEVICE_MOBILE = 'mobile';

    public const DEVICE_PC = 'pc';

    /**
     * Điện thoại / máy tính bảng ⇒ mobile, còn lại ⇒ pc. Không có User-Agent ⇒ null (không rõ).
     * Hạn chế: iPad để chế độ "trang web cho máy tính" gửi User-Agent của Mac ⇒ tính là pc.
     */
    public static function deviceFromUserAgent(?string $userAgent): ?string
    {
        if ($userAgent === null || trim($userAgent) === '') {
            return null;
        }

        return preg_match('/Mobi|Android|iPhone|iPad|iPod|Windows Phone|IEMobile|Opera Mini|BlackBerry|webOS/i', $userAgent)
            ? self::DEVICE_MOBILE
            : self::DEVICE_PC;
    }

    public static function viewEventFor(?string $routeName): ?string
    {
        return $routeName === null ? null : (self::VIEW_ROUTES[$routeName] ?? null);
    }
}
