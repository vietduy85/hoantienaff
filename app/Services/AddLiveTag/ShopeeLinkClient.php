<?php

namespace App\Services\AddLiveTag;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Tạo link Shopee qua API AddLiveTag (GET /api/v1/shopee-link.php, header X-API-Key).
 *
 * Dùng chung API key với đồng bộ đơn/Product Data (`services.addlivetag.api_key`).
 * `sub1` = SubID của user (ô SubID thứ nhất, cùng ô với `sub_id` của link an_redir),
 * nên importer đối soát đơn theo username vẫn đúng.
 *
 * KHÔNG BAO GIỜ làm hỏng việc tạo link: mọi lỗi (mạng, timeout, API từ chối, dữ liệu lạ)
 * trả null để nơi gọi quay về cách tạo link trực tiếp (an_redir) như cũ.
 */
class ShopeeLinkClient
{
    public const SETTING_SOURCE = 'affiliate.shopee.link_source';

    public const SOURCE_SELF = 'self';

    public const SOURCE_API = 'addlivetag';

    /** Sau một lần API sập/timeout, tạm bỏ qua API ngần này giây để người dùng khỏi phải chờ timeout lặp lại. */
    private const BREAKER_SECONDS = 60;

    private const BREAKER_KEY = 'addlivetag_shopee_link_breaker';

    public static function source(): string
    {
        return Setting::get(self::SETTING_SOURCE, self::SOURCE_SELF) === self::SOURCE_API
            ? self::SOURCE_API
            : self::SOURCE_SELF;
    }

    public function enabled(): bool
    {
        return self::source() === self::SOURCE_API && filled(config('services.addlivetag.api_key'));
    }

    /**
     * @return array{short_link: string, aff_id: string}|null
     */
    public function generate(string $productUrl, string $subId): ?array
    {
        // API bỏ ký tự ngoài [A-Za-z0-9] khỏi SubID (a_b -> ab) làm lệch đối soát đơn theo username:
        // gặp SubID như vậy thì không dùng API.
        if ($subId !== '' && ! preg_match('/^[A-Za-z0-9]+$/', $subId)) {
            return null;
        }

        if (Cache::has(self::BREAKER_KEY)) {
            return null;
        }

        $query = ['url' => $productUrl];
        if ($subId !== '') {
            $query['sub1'] = $subId;
        }

        try {
            $response = Http::withHeaders(['X-API-Key' => (string) config('services.addlivetag.api_key')])
                ->acceptJson()
                ->connectTimeout((int) config('services.addlivetag.shopee_link_connect_timeout', 3))
                ->timeout((int) config('services.addlivetag.shopee_link_timeout', 6))
                ->get((string) config('services.addlivetag.shopee_link_url'), $query);
        } catch (\Throwable $e) {
            $this->trip('exception', $e::class);

            return null;
        }

        if (! $response->successful() || $response->json('ok') !== true) {
            $this->trip('http_'.$response->status(), (string) $response->json('error'));

            return null;
        }

        $item = $response->json('data.0');
        $short = is_array($item) ? (string) ($item['short_link'] ?? '') : '';

        // Lỗi riêng của URL này (vd unsupported_url): không phải API sập, chỉ quay về cách cũ cho link này.
        if (! is_array($item) || ($item['ok'] ?? false) !== true || ! preg_match('#^https://s\.shopee\.vn/[A-Za-z0-9_-]+$#', $short)) {
            Log::info('[AddLiveTag] shopee-link không trả link hợp lệ', ['error' => is_array($item) ? ($item['error'] ?? null) : null]);

            return null;
        }

        return ['short_link' => $short, 'aff_id' => trim((string) $response->json('account.aff_id'))];
    }

    private function trip(string $reason, string $detail): void
    {
        Cache::put(self::BREAKER_KEY, 1, self::BREAKER_SECONDS);
        // Không ghi API key hay URL đầy đủ vào log.
        Log::warning('[AddLiveTag] shopee-link lỗi, tạm dùng link direct', ['reason' => $reason, 'detail' => $detail]);
    }
}
