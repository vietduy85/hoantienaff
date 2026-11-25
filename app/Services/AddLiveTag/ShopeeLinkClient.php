<?php

namespace App\Services\AddLiveTag;

use App\Models\Setting;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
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

    /** Khi API báo 429 (quá 30 request/phút/key): lưu thời điểm (unix) API nhận lại, để nơi gọi biết chờ bao lâu. */
    private const RATE_LIMIT_KEY = 'addlivetag_shopee_link_rate_limited_until';

    /** Còn bao nhiêu giây nữa API mới nhận lại sau khi báo 429 (0 = không bị giới hạn). */
    public function rateLimitedSeconds(): int
    {
        return max(0, (int) Cache::get(self::RATE_LIMIT_KEY, 0) - time());
    }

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
     * @param  string|null  $affId  Affiliate ID cần tạo link (tham số `aff_id` của API: chọn tài khoản theo ID,
     *                              trong các tài khoản có cookie lưu ở addlivetag.com của chủ key). Bỏ trống = tài
     *                              khoản đầu tiên còn cookie. Nơi gọi vẫn so `aff_id` trả về với ID mong muốn.
     * @return array{short_link: string, aff_id: string}|null
     */
    public function generate(string $productUrl, string $subId, ?string $affId = null): ?array
    {
        $affId = $affId !== null ? trim($affId) : null;
        $affId = $affId === '' ? null : $affId;

        $query = $this->query($productUrl, $subId, $affId);
        if ($query === null) {
            return null;
        }

        try {
            $response = $this->prepare(Http::acceptJson())
                ->get((string) config('services.addlivetag.shopee_link_url'), $query);
        } catch (\Throwable $e) {
            $this->trip('exception', $e::class, null);

            return null;
        }

        return $this->parse($response, $affId);
    }

    /**
     * Như generate() cho nhiều Affiliate ID, các request chạy SONG SONG (Http::pool) nên tổng thời gian
     * chỉ ≈ một lần gọi. Mỗi ID xử lý y như generate() (breaker, kiểm tra kết quả); khóa '' = không truyền aff_id.
     *
     * @param  list<string>  $affIds
     * @return array<string, array{short_link: string, aff_id: string}|null>
     */
    public function generateMany(string $productUrl, string $subId, array $affIds): array
    {
        $affIds = array_values(array_unique(array_map(fn ($id) => trim((string) $id), $affIds)));

        if (count($affIds) < 2) {
            return array_combine($affIds, array_map(fn ($id) => $this->generate($productUrl, $subId, $id), $affIds));
        }

        $results = array_fill_keys($affIds, null);
        $queries = [];
        foreach ($affIds as $id) {
            $query = $this->query($productUrl, $subId, $id === '' ? null : (string) $id);
            if ($query !== null) {
                $queries[$id] = $query;
            }
        }

        if ($queries === []) {
            return $results;
        }

        $url = (string) config('services.addlivetag.shopee_link_url');

        try {
            $responses = Http::pool(function (Pool $pool) use ($queries, $url) {
                foreach ($queries as $id => $query) {
                    $this->prepare($pool->as((string) $id))->get($url, $query);
                }
            });
        } catch (\Throwable $e) {
            $this->trip('exception', $e::class, null);

            return $results;
        }

        foreach (array_keys($queries) as $id) {
            $affId = (string) $id === '' ? null : (string) $id;
            $response = $responses[$id] ?? null;

            // Http::pool trả về exception (vd ConnectionException) thay vì ném ra.
            if (! $response instanceof Response) {
                $this->trip('exception', $response instanceof \Throwable ? $response::class : 'unknown', null);

                continue;
            }

            $results[$id] = $this->parse($response, $affId);
        }

        return $results;
    }

    /** Tham số gọi API, hoặc null khi không được gọi (SubID không hợp lệ / đang tạm ngưng). */
    private function query(string $productUrl, string $subId, ?string $affId): ?array
    {
        // API bỏ ký tự ngoài [A-Za-z0-9] khỏi SubID (a_b -> ab) làm lệch đối soát đơn theo username:
        // gặp SubID như vậy thì không dùng API.
        if ($subId !== '' && ! preg_match('/^[A-Za-z0-9]+$/', $subId)) {
            return null;
        }

        if (Cache::has(self::BREAKER_KEY) || ($affId !== null && Cache::has(self::BREAKER_KEY.':'.$affId))) {
            return null;
        }

        $query = ['url' => $productUrl];
        if ($affId !== null) {
            $query['aff_id'] = $affId;
        }
        if ($subId !== '') {
            $query['sub1'] = $subId;
        }

        return $query;
    }

    private function prepare(PendingRequest $request): PendingRequest
    {
        return $request->withHeaders(['X-API-Key' => (string) config('services.addlivetag.api_key')])
            ->acceptJson()
            ->connectTimeout((int) config('services.addlivetag.shopee_link_connect_timeout', 3))
            ->timeout((int) config('services.addlivetag.shopee_link_timeout', 6));
    }

    /** @return array{short_link: string, aff_id: string}|null */
    private function parse(Response $response, ?string $affId): ?array
    {
        if (! $response->successful() || $response->json('ok') !== true) {
            $this->trip('http_'.$response->status(), (string) $response->json('error'), $affId, $response->status(), (int) $response->header('Retry-After'));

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

    /**
     * 404 (không có tài khoản với aff_id này) / 422 (cookie hết hạn) chỉ liên quan RIÊNG ID đó: chỉ tạm
     * ngưng ID đó, các ID khác vẫn gọi được. Mọi lỗi khác (mạng, 401, 429, 5xx) tạm ngưng toàn bộ.
     */
    private function trip(string $reason, string $detail, ?string $affId, ?int $status = null, int $retryAfter = 0): void
    {
        $perAccount = $affId !== null && in_array($status, [404, 422], true);

        // 429 (quá 30 request/phút/key): tôn trọng Retry-After của API (tối đa 5 phút), tối thiểu như mọi lỗi khác.
        $seconds = $status === 429
            ? max(self::BREAKER_SECONDS, min(300, $retryAfter))
            : self::BREAKER_SECONDS;

        Cache::put($perAccount ? self::BREAKER_KEY.':'.$affId : self::BREAKER_KEY, 1, $seconds);
        if ($status === 429) {
            Cache::put(self::RATE_LIMIT_KEY, time() + $seconds, $seconds);
        }
        // Không ghi API key hay URL đầy đủ vào log.
        Log::warning('[AddLiveTag] shopee-link lỗi, tạm dùng link direct', ['reason' => $reason, 'detail' => $detail]);
    }
}
