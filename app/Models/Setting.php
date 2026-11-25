<?php

namespace App\Models;

use Illuminate\Cache\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class Setting extends Model
{
    public const EXTENSION_SHORTLINK_ENABLED = 'extension_shortlink_enabled';

    /**
     * Link cào xu Shopee trong thông báo trên trang chủ:
     * - destination_url: URL ĐÍCH (href) — nơi trình duyệt mở khi người dùng
     *   nhấn vào liên kết. Admin thay đổi khi Shopee đổi link.
     * - display_url: URL HIỂN THỊ — chuỗi người dùng thấy trên giao diện.
     * Hai giá trị này KHÁC NHAU và được lưu độc lập.
     */
    public const SHOPEE_FASHION_ALERT_DESTINATION_URL = 'shopee_fashion_alert.destination_url';
    public const SHOPEE_FASHION_ALERT_DISPLAY_URL = 'shopee_fashion_alert.display_url';

    public const SHOPEE_FASHION_ALERT_DESTINATION_URL_DEFAULT = 'https://shp.ee/622xrhjpx85';
    public const SHOPEE_FASHION_ALERT_DISPLAY_URL_DEFAULT = 'https://s.shopee.vn/1BFBNN81J';

    /**
     * Cơ chế 2 phiên bản giao diện trang chủ/menu (xem App\Services\UiVersionService).
     * Hàng Facebook/Instagram của giao diện mới bật/tắt độc lập (mặc định bật).
     */
    public const UI_HOME_VERSION = 'ui.home_version';
    public const UI_V2_SHOW_FACEBOOK = 'ui.v2.show_facebook';
    public const UI_V2_SHOW_INSTAGRAM = 'ui.v2.show_instagram';

    /** Khuyến mãi Reels: hoàn tiền gấp X lần tỉ lệ Shopee (chỉ để HIỂN THỊ ước tính, không đụng ví/đơn). */
    public const REEL_MULTIPLIER_FACEBOOK = 'social.reel.multiplier.facebook';
    public const REEL_MULTIPLIER_INSTAGRAM = 'social.reel.multiplier.instagram';

    /** Trần tỉ lệ HH Sàn (%) sau khi nhân hệ số khuyến mãi. Để trống = ReelRefundEstimator::DEFAULT_MAX_RATE (7,5%). */
    public const REEL_MAX_RATE_FACEBOOK = 'social.reel.max_rate.facebook';
    public const REEL_MAX_RATE_INSTAGRAM = 'social.reel.max_rate.instagram';

    /** Thông báo chào mừng ở chuông cho user mới: 'true' = mọi user mới; khác = chỉ Admin xem trước. */
    public const WELCOME_NOTICES_ENABLED = 'notices.welcome.enabled';

    /** Thông báo sự kiện ở chuông (đơn, ví, rút tiền, thẻ): 'true' = mọi user; khác = chỉ Admin xem trước. */
    public const EVENT_NOTICES_ENABLED = 'notices.events.enabled';

    /** Mốc bật thông báo sự kiện (Y-m-d H:i:s): sự kiện trước mốc này không thông báo cho user thường. */
    public const EVENT_NOTICES_SINCE = 'notices.events.since';

    protected $fillable = [
        'key',
        'value',
    ];

    public static function extensionShortlinkEnabled(): bool
    {
        return static::get(self::EXTENSION_SHORTLINK_ENABLED, 'false') === 'true';
    }

    public static function shopeeFashionAlertDestinationUrl(): string
    {
        return (string) static::get(self::SHOPEE_FASHION_ALERT_DESTINATION_URL, self::SHOPEE_FASHION_ALERT_DESTINATION_URL_DEFAULT);
    }

    public static function shopeeFashionAlertDisplayUrl(): string
    {
        return (string) static::get(self::SHOPEE_FASHION_ALERT_DISPLAY_URL, self::SHOPEE_FASHION_ALERT_DISPLAY_URL_DEFAULT);
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        return static::cache()->rememberForever("setting.{$key}", function () use ($key, $default) {
            return static::where('key', $key)->value('value') ?? $default;
        });
    }

    public static function set(string $key, mixed $value): void
    {
        static::updateOrCreate(['key' => $key], ['value' => $value]);
        static::cache()->forget("setting.{$key}");
    }

    protected static function cache(): Repository
    {
        return Cache::store();
    }
}
