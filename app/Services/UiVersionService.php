<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\SocialReel;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Chọn phiên bản giao diện (classic = giao diện 1, new = giao diện 2) cho người đang đăng nhập.
 *
 * Chế độ toàn site (Setting::UI_HOME_VERSION):
 * - classic: mọi người dùng thấy giao diện 1 (mặc định).
 * - admin_preview: chỉ role Admin và Operator thấy giao diện 2 (giá trị giữ tên cũ để không đổi dữ liệu đã lưu).
 * - new: mọi người dùng thấy giao diện 2.
 *
 * Admin/Operator có thể xem thử nhanh bằng ?ui=classic|new (lưu trong session, chỉ hiệu lực với hai role này,
 * không đổi cấu hình toàn site); ?ui=reset xoá lựa chọn đó.
 */
class UiVersionService
{
    public const CLASSIC = 'classic';
    public const NEW = 'new';

    public const MODE_CLASSIC = 'classic';
    public const MODE_ADMIN_PREVIEW = 'admin_preview';
    public const MODE_NEW = 'new';

    public const MODES = [self::MODE_CLASSIC, self::MODE_ADMIN_PREVIEW, self::MODE_NEW];

    private const SESSION_KEY = 'ui_preview_version';

    public function __construct(private readonly Request $request) {}

    public function mode(): string
    {
        $mode = (string) Setting::get(Setting::UI_HOME_VERSION, self::MODE_CLASSIC);

        return in_array($mode, self::MODES, true) ? $mode : self::MODE_CLASSIC;
    }

    public function versionFor(?User $user): string
    {
        $isStaff = $user !== null && $user->hasRole(['Admin', 'Operator']);

        if ($isStaff) {
            $override = $this->adminOverride();
            if ($override !== null) {
                return $override;
            }
        }

        return match ($this->mode()) {
            self::MODE_NEW => self::NEW,
            self::MODE_ADMIN_PREVIEW => $isStaff ? self::NEW : self::CLASSIC,
            default => self::CLASSIC,
        };
    }

    public function isNew(?User $user): bool
    {
        return $this->versionFor($user) === self::NEW;
    }

    /**
     * Mã phiên bản trang = giao diện người này đang được xem + bản build JS/CSS.
     * Trang in mã này ra; tab mở lâu (iOS hiện lại HTML cũ khi mở lại tab, kể cả khi đã no-store)
     * hỏi lại server (route ui-build), khác mã thì tự tải lại trang (resources/js/stale-tab.js).
     */
    public function buildFor(?User $user): string
    {
        $manifest = public_path('build/manifest.json');
        $assets = is_file($manifest) ? substr((string) md5_file($manifest), 0, 10) : 'dev';

        return $this->versionFor($user).'-'.$assets;
    }

    /** Nền tảng Reels hiển thị thành hàng riêng ở giao diện 2: bật trong cấu hình VÀ có Reels dùng được trong kho. */
    public function reelPlatformsEnabled(array $available): array
    {
        $show = [
            SocialReel::FACEBOOK => $this->flag(Setting::UI_V2_SHOW_FACEBOOK),
            SocialReel::INSTAGRAM => $this->flag(Setting::UI_V2_SHOW_INSTAGRAM),
        ];

        return array_values(array_filter($available, fn ($p) => $show[$p] ?? false));
    }

    /**
     * Hệ số khuyến mãi Facebook/Instagram so với tỉ lệ Shopee (VD 1.2). Chưa cấu hình/không hợp lệ = null
     * (giao diện báo "Chưa có dữ liệu ước tính", không tự đặt số).
     * Lưu riêng theo Affiliate ID (mặc định ID đang chạy Reels): mỗi ID có chương trình khuyến mãi riêng.
     *
     * @return array{facebook: ?float, instagram: ?float}
     */
    public function reelMultipliers(?int $accountId = null): array
    {
        $accounts = app(\App\Services\Social\ReelAccounts::class);
        $read = function (string $key) use ($accounts, $accountId): ?float {
            $v = str_replace(',', '.', trim((string) $accounts->get($key, $accountId)));

            return is_numeric($v) && (float) $v > 0 ? (float) $v : null;
        };

        return [
            SocialReel::FACEBOOK => $read(Setting::REEL_MULTIPLIER_FACEBOOK),
            SocialReel::INSTAGRAM => $read(Setting::REEL_MULTIPLIER_INSTAGRAM),
        ];
    }

    /**
     * Trần tỉ lệ HH Sàn (%) sau khi nhân hệ số khuyến mãi, theo Affiliate ID như hệ số.
     * Chưa nhập / không hợp lệ = ReelRefundEstimator::DEFAULT_MAX_RATE (7,5%).
     *
     * @return array{facebook: float, instagram: float}
     */
    public function reelMaxRates(?int $accountId = null): array
    {
        $accounts = app(\App\Services\Social\ReelAccounts::class);
        $read = function (string $key) use ($accounts, $accountId): float {
            $v = str_replace(',', '.', trim((string) $accounts->get($key, $accountId)));

            return is_numeric($v) && (float) $v > 0 && (float) $v <= 100
                ? (float) $v
                : \App\Services\Social\ReelRefundEstimator::DEFAULT_MAX_RATE;
        };

        return [
            SocialReel::FACEBOOK => $read(Setting::REEL_MAX_RATE_FACEBOOK),
            SocialReel::INSTAGRAM => $read(Setting::REEL_MAX_RATE_INSTAGRAM),
        ];
    }

    public function flag(string $key): bool
    {
        return Setting::get($key, 'true') !== 'false';
    }

    private function adminOverride(): ?string
    {
        $session = $this->request->hasSession() ? $this->request->session() : null;
        $query = $this->request->query('ui');

        if ($session !== null && is_string($query)) {
            if ($query === 'reset') {
                $session->forget(self::SESSION_KEY);
            } elseif (in_array($query, [self::CLASSIC, self::NEW], true)) {
                $session->put(self::SESSION_KEY, $query);
            }
        }

        $stored = $session?->get(self::SESSION_KEY);

        return in_array($stored, [self::CLASSIC, self::NEW], true) ? $stored : null;
    }
}
