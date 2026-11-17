<?php

namespace App\Services\Social;

use App\Models\Setting;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * Cấu hình Meta Graph API (Facebook Page / Instagram Professional) cho Kho Reels.
 *
 * Admin sửa ở Admin > Kho Reels. Giá trị lưu ở bảng `settings`; token được MÃ HOÁ khi lưu,
 * không bao giờ trả ra giao diện (chỉ 4 ký tự cuối), không ghi log. Chưa lưu gì thì dùng
 * giá trị trong `.env` (`services.meta.*`).
 *
 * Page / Instagram và token lưu riêng theo Affiliate ID đang chạy Reels (ReelAccounts); App ID/Secret
 * và công tắc bật/tắt dùng chung. `.env` chỉ là giá trị dự phòng của ID cũ (legacy).
 */
class MetaConfig
{
    /** Khoá lưu riêng theo Affiliate ID. */
    private const PER_ACCOUNT = [self::KEY_PAGE_ID, self::KEY_PAGE_TOKEN, self::KEY_IG_USER_ID, self::KEY_IG_TOKEN, self::KEY_TOKEN_INFO];

    public function __construct(private readonly ReelAccounts $accounts) {}

    public const KEY_ENABLED = 'social.meta.reels_enabled';

    public const KEY_PAGE_ID = 'social.meta.page_id';

    public const KEY_PAGE_TOKEN = 'social.meta.page_token';

    public const KEY_IG_USER_ID = 'social.meta.ig_user_id';

    public const KEY_IG_TOKEN = 'social.meta.ig_token';

    public const KEY_APP_ID = 'social.meta.app_id';

    public const KEY_APP_SECRET = 'social.meta.app_secret';

    public const KEY_TOKEN_INFO = 'social.meta.token_info';

    public function appId(): string
    {
        return $this->plain(self::KEY_APP_ID, 'services.meta.app_id');
    }

    public function appSecret(): string
    {
        return $this->secret(self::KEY_APP_SECRET, 'services.meta.app_secret');
    }

    public function maskedAppSecret(): ?string
    {
        return $this->mask($this->appSecret());
    }

    /**
     * Kết quả lần "Kết nối nhanh" gần nhất (không chứa token).
     *
     * @return array{page_name?: string, connected_at?: string, expires_at?: int}|null
     */
    public function tokenInfo(): ?array
    {
        $info = json_decode((string) $this->read(self::KEY_TOKEN_INFO), true);

        return is_array($info) ? $info : null;
    }

    /** @param  array{page_name: string, connected_at: string, expires_at: int}|null  $info */
    public function recordTokenInfo(?array $info): void
    {
        $this->write(self::KEY_TOKEN_INFO, $info === null ? '' : json_encode($info));
    }

    public function enabled(): bool
    {
        return match ((string) Setting::get(self::KEY_ENABLED, '')) {
            'true' => true,
            'false' => false,
            default => (bool) config('services.meta.reels_enabled'),
        };
    }

    public function pageId(): string
    {
        return $this->plain(self::KEY_PAGE_ID, 'services.meta.page_id');
    }

    public function pageToken(): string
    {
        return $this->secret(self::KEY_PAGE_TOKEN, 'services.meta.page_token');
    }

    public function igUserId(): string
    {
        return $this->plain(self::KEY_IG_USER_ID, 'services.meta.ig_user_id');
    }

    /** Trống = dùng token Page (IG Professional gắn với Page). */
    public function igToken(): string
    {
        $own = $this->secret(self::KEY_IG_TOKEN, 'services.meta.ig_token');

        return $own !== '' ? $own : $this->pageToken();
    }

    public function hasOwnIgToken(): bool
    {
        return $this->secret(self::KEY_IG_TOKEN, 'services.meta.ig_token') !== '';
    }

    public function maskedPageToken(): ?string
    {
        return $this->mask($this->pageToken());
    }

    public function maskedIgToken(): ?string
    {
        return $this->mask($this->secret(self::KEY_IG_TOKEN, 'services.meta.ig_token'));
    }

    /**
     * Lưu cấu hình. Token để trống (null/'') = giữ nguyên; muốn xoá thì truyền `clear_*` = true.
     *
     * @param  array{enabled?: bool, page_id?: ?string, page_token?: ?string, ig_user_id?: ?string, ig_token?: ?string, clear_page_token?: bool, clear_ig_token?: bool}  $data
     */
    public function save(array $data): void
    {
        if (array_key_exists('enabled', $data)) {
            Setting::set(self::KEY_ENABLED, $data['enabled'] ? 'true' : 'false');
        }

        foreach ([self::KEY_PAGE_ID => 'page_id', self::KEY_IG_USER_ID => 'ig_user_id', self::KEY_APP_ID => 'app_id'] as $key => $field) {
            if (array_key_exists($field, $data)) {
                $this->write($key, trim((string) $data[$field]));
            }
        }

        foreach ([self::KEY_PAGE_TOKEN => 'page_token', self::KEY_IG_TOKEN => 'ig_token', self::KEY_APP_SECRET => 'app_secret'] as $key => $field) {
            if (! empty($data['clear_'.$field])) {
                $this->write($key, '');
            } elseif (filled($data[$field] ?? null)) {
                $this->write($key, Crypt::encryptString(trim((string) $data[$field])));
            }
        }
    }

    private function read(string $key): string
    {
        return (string) (in_array($key, self::PER_ACCOUNT, true) ? $this->accounts->get($key) : Setting::get($key, ''));
    }

    private function write(string $key, string $value): void
    {
        in_array($key, self::PER_ACCOUNT, true) ? $this->accounts->set($key, $value) : Setting::set($key, $value);
    }

    /** Giá trị `.env` chỉ dự phòng cho cấu hình dùng chung và cho ID cũ, không áp sang ID khác. */
    private function fallback(string $key, string $configKey): string
    {
        return ! in_array($key, self::PER_ACCOUNT, true) || $this->accounts->isLegacy() ? trim((string) config($configKey)) : '';
    }

    private function plain(string $key, string $configKey): string
    {
        $stored = trim($this->read($key));

        return $stored !== '' ? $stored : $this->fallback($key, $configKey);
    }

    private function secret(string $key, string $configKey): string
    {
        $stored = $this->read($key);

        if ($stored !== '') {
            try {
                return trim(Crypt::decryptString($stored));
            } catch (Throwable) {
                // Giá trị không mã hoá hợp lệ (APP_KEY đổi / nhập tay): coi như chưa cấu hình.
                return '';
            }
        }

        return $this->fallback($key, $configKey);
    }

    private function mask(string $token): ?string
    {
        return $token === '' ? null : '••••••••'.mb_substr($token, -4);
    }
}
