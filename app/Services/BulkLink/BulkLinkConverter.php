<?php

namespace App\Services\BulkLink;

use App\Models\AffiliateAccount;
use App\Models\Setting;
use App\Models\User;
use App\Services\AccessTrade\AccessTradeConfig;
use App\Services\AddLiveTag\ShopeeLinkClient;
use App\Services\Affiliate\AffiliateSubId;
use App\Services\AccessTrade\AccessTradeException;
use App\Services\AccessTrade\AccessTradeLinkService;
use App\Services\Affiliate\AffiliateAccountResolver;
use App\Services\Lazada\LazadaException;
use App\Services\Lazada\LazadaProductService;
use App\Services\Lazada\LazadaUrlParser;
use App\Services\ShopeeFood\ShopeeFoodAffiliateLinkService;
use App\Services\TikTok\TikTokAffiliateService;
use App\Services\Url\PlatformResolver;
use App\Services\Url\ResolvedTarget;
use App\Services\Url\ShopeeAffiliateUrl;
use App\Services\UrlResolverService;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Đổi MỌI link sản phẩm trong một đoạn văn bản thành link affiliate, giữ nguyên phần chữ còn lại.
 *
 * ---------------------------------------------------------------------------
 * KHÔNG VIẾT LẠI LUẬT TẠO LINK — GỌI ĐÚNG SERVICE CỦA TỪNG SÀN
 * ---------------------------------------------------------------------------
 *   Shopee      → resolver link rút gọn, rồi gọi API AddLiveTag (`ShopeeLinkClient`) lấy link NGẮN
 *                 `s.shopee.vn/xxxx`. Chỉ khi API không trả được link hợp lệ hoặc sai tài khoản mới
 *                 quay về `an_redir` (dài) như DirectLinkStrategy — và kết quả ghi rõ link nào là direct.
 *   ShopeeFood  → ShopeeFoodAffiliateLinkService (deep link theo id quán)
 *   TikTok Shop → TikTokAffiliateService (RioHub)
 *   Lazada      → LazadaProductService (getlink, không lấy chi tiết sản phẩm)
 *   AccessTrade → AccessTradeLinkService (chỉ khi đã bật + có token)
 * Tài khoản Affiliate (ID/token) chọn theo `AffiliateAccountResolver` của NGƯỜI ĐANG TẠO
 * (gán riêng → mặc định → cấu hình hệ thống), sub_id là của chính họ — nên đơn phát sinh
 * từ các link này được ghi nhận về tài khoản của người tạo.
 *
 * ---------------------------------------------------------------------------
 * AN TOÀN KHI GỌI API NGOÀI
 * ---------------------------------------------------------------------------
 *  - Mỗi link GIỐNG NHAU chỉ gọi một lần dù xuất hiện nhiều lần trong văn bản.
 *  - Tối đa MAX_LINKS link khác nhau mỗi lần và TIME_BUDGET giây; phần còn lại giữ nguyên
 *    và báo "chưa xử lý" để admin bấm lại — không gọi dồn làm Lazada/RioHub chặn.
 *  - Link lỗi KHÔNG làm hỏng cả đoạn: giữ nguyên link gốc và nêu lý do.
 *  - Không ghi `link_requests`: công cụ này chỉ trả văn bản, không tạo bản ghi nào.
 */
class BulkLinkConverter
{
    public const MAX_LINKS = 30;

    public const TIME_BUDGET_SECONDS = 75;

    /** Lớn nhất số giây phải chờ API link ngắn (429) trong lần chạy hiện tại. */
    private int $retryAfter = 0;

    public function __construct(
        private readonly LinkExtractor $extractor,
        private readonly PlatformResolver $platforms,
        private readonly UrlResolverService $urlResolver,
        private readonly AffiliateAccountResolver $accounts,
        private readonly ShopeeFoodAffiliateLinkService $shopeeFood,
        private readonly TikTokAffiliateService $tiktok,
        private readonly LazadaUrlParser $lazadaUrls,
        private readonly LazadaProductService $lazada,
        private readonly AccessTradeLinkService $accessTrade,
        private readonly AccessTradeConfig $accessTradeConfig,
        private readonly ShopeeLinkClient $addLiveTagLink,
        private readonly AffiliateSubId $subIds,
    ) {}

    /**
     * @param  list<string>|null  $only  "Chuyển đổi tiếp": CHỈ xử lý các link này (link chưa xử lý / lỗi của lần trước).
     *                                   Link khác trong văn bản (gồm link affiliate vừa tạo) giữ nguyên và không báo lại —
     *                                   tránh đổi lần hai một link đã là link affiliate.
     */
    public function convert(string $text, User $user, ?array $only = null): BulkLinkResult
    {
        $found = $this->extractor->extract($text);
        $this->retryAfter = 0;

        if ($only !== null) {
            $only = array_flip($only);
            $found = array_values(array_filter($found, fn (array $m) => isset($only[$m['url']])));
        }

        /** @var array<string, array<string, mixed>> $items url => dòng kết quả */
        $items = [];
        $attempted = 0;
        $startedAt = microtime(true);

        foreach ($found as $match) {
            $url = $match['url'];

            if (isset($items[$url])) {
                $items[$url]['occurrences']++;

                continue;
            }

            $target = $this->platforms->resolve($url);

            if (! $this->isSupported($target)) {
                $items[$url] = $this->item($url, $target->platform, BulkLinkResult::SKIPPED, null, 'Không phải link sàn được hỗ trợ — giữ nguyên.');

                continue;
            }

            if ($attempted >= self::MAX_LINKS || (microtime(true) - $startedAt) > self::TIME_BUDGET_SECONDS) {
                $items[$url] = $this->item($url, $target->platform, BulkLinkResult::PENDING, null,
                    'Chưa xử lý (mỗi lần tối đa '.self::MAX_LINKS.' link) — bấm "Chuyển đổi tiếp" để xử lý.');

                continue;
            }

            $attempted++;
            $items[$url] = $this->convertOne($url, $target, $user);
        }

        return new BulkLinkResult($this->rebuild($text, $found, $items), array_values($items), count($found), $this->retryAfter);
    }

    /**
     * Ghép lại văn bản: thay từ CUỐI về ĐẦU để vị trí các link phía trước không bị lệch.
     *
     * @param  list<array{url: string, start: int, length: int}>  $found
     * @param  array<string, array<string, mixed>>  $items
     */
    private function rebuild(string $text, array $found, array $items): string
    {
        foreach (array_reverse($found) as $match) {
            $item = $items[$match['url']] ?? null;

            if ($item === null || $item['status'] !== BulkLinkResult::CONVERTED || ! $item['affiliate_url']) {
                continue;
            }

            $text = substr_replace($text, $item['affiliate_url'], $match['start'], $match['length']);
        }

        return $text;
    }

    private function isSupported(ResolvedTarget $target): bool
    {
        return $target->isShopee()
            || $target->isShopeeFood()
            || $target->isLazada()
            || $target->isTikTok()
            || $target->isAccessTrade();
    }

    /** @return array<string, mixed> */
    private function convertOne(string $url, ResolvedTarget $target, User $user): array
    {
        try {
            $out = match (true) {
                $target->isShopee() => $this->toShopee($url, $user),
                $target->isShopeeFood() => $this->toShopeeFood($url, $user),
                $target->isTikTok() => $this->toTikTok($url, $user),
                $target->isLazada() => $this->toLazada($url, $user),
                default => $this->toAccessTrade($url, $target, $user),
            };

            // Shopee trả thêm "link ngắn (API) hay direct" + ghi chú; các sàn khác chỉ trả link.
            $via = null;
            $note = null;

            if (is_array($out)) {
                [$via, $note] = [$out['via'], $out['note']];
                $out = $out['url'];
            }

            return $this->item($url, $target->platform, BulkLinkResult::CONVERTED, $out, $note, $via);
        } catch (BulkLinkRateLimited $e) {
            $this->retryAfter = max($this->retryAfter, $e->seconds);

            return $this->item($url, $target->platform, BulkLinkResult::PENDING, null, $e->getMessage());
        } catch (BulkLinkException $e) {
            return $this->item($url, $target->platform, BulkLinkResult::FAILED, null, $e->getMessage());
        } catch (LazadaException $e) {
            return $this->item($url, $target->platform, BulkLinkResult::FAILED, null, $e->getUserMessage());
        } catch (AccessTradeException $e) {
            return $this->item($url, $target->platform, BulkLinkResult::FAILED, null, $this->accessTradeConfig->scrub($e->getUserMessage()));
        } catch (Throwable $e) {
            // Không đưa message gốc ra giao diện: có thể chứa chi tiết request/khoá.
            Log::warning('[BulkLink] convert failed', [
                'platform' => $target->platform,
                'host' => $target->host,
                'error' => $e::class,
            ]);

            return $this->item($url, $target->platform, BulkLinkResult::FAILED, null, 'Lỗi hệ thống khi tạo link — thử lại sau.');
        }
    }

    /**
     * @return array{url: string, via: string, note: ?string}
     */
    private function toShopee(string $url, User $user): array
    {
        $account = $this->accounts->forUser($user, AffiliateAccount::SHOPEE);
        $affiliateId = trim((string) $account?->external_id);

        if ($affiliateId === '') {
            $affiliateId = trim((string) Setting::get('affiliate.direct.shopee_affiliate_id', ''));
        }

        if ($affiliateId === '') {
            throw new BulkLinkException('Chưa cấu hình Affiliate ID Shopee.');
        }

        $apiKey = filled(config('services.addlivetag.api_key'));
        $this->assertNotRateLimited($apiKey);

        // Giống DirectLinkStrategy: link rút gọn BẮT BUỘC resolve; link khác resolve khi bật cấu hình.
        $mustResolve = $this->urlResolver->isShortLink($url);
        $mayResolve = Setting::get('affiliate.direct.resolve_shortlink', 'true') === 'true';

        if ($mustResolve || ($mayResolve && $this->urlResolver->needsResolution($url))) {
            $resolved = $this->urlResolver->resolve($url);

            if ($resolved === null || ! $this->urlResolver->isShopeeLanding($resolved)) {
                throw new BulkLinkException('Không lấy được sản phẩm Shopee từ link này.');
            }

            $url = $resolved;
        }

        $subId = $this->subIds->subIdFor($user, 'shopee', (string) ($user->username ?? ''));

        // Ưu tiên API AddLiveTag → link ngắn s.shopee.vn/xxxx (cùng cách dashboard làm). Công cụ này dùng
        // API bất cứ khi nào có API key, KHÔNG phụ thuộc lựa chọn "nguồn link" của người dùng thường.
        // Chỉ nhận link khi API tạo trên ĐÚNG tài khoản affiliate đang áp dụng — nếu không, hoa hồng sẽ
        // về tài khoản khác. Mọi trường hợp còn lại quay về direct và ghi rõ lý do.
        $note = null;

        if (! $apiKey) {
            $note = 'Chưa cấu hình API key AddLiveTag nên dùng link direct (dài).';
        } else {
            // Gửi `aff_id` để API tạo đúng trên Affiliate ID đang áp dụng (cần cookie của ID đó ở addlivetag.com).
            $viaApi = $this->addLiveTagLink->generate(ShopeeAffiliateUrl::landing($url), $subId, $affiliateId);

            // Vừa chạm giới hạn 30 link/phút: để link chờ đợt sau, KHÔNG quay về link dài.
            if ($viaApi === null) {
                $this->assertNotRateLimited(true);
            }

            if ($viaApi === null) {
                $note = 'API AddLiveTag không trả được link nên dùng link direct (dài).';
            } elseif ($viaApi['aff_id'] !== $affiliateId) {
                $note = 'API AddLiveTag tạo link trên tài khoản khác với tài khoản đang áp dụng nên dùng link direct (dài).';
            } else {
                return ['url' => $viaApi['short_link'], 'via' => 'addlivetag', 'note' => null];
            }
        }

        return ['url' => ShopeeAffiliateUrl::build($url, $affiliateId, $subId), 'via' => 'direct', 'note' => $note];
    }

    /**
     * API link ngắn đang bị giới hạn tần suất (429) ⇒ báo "chờ" để trình duyệt đợi rồi gửi lại.
     * Chỉ áp dụng cho 429: API sập / lỗi khác vẫn quay về link direct như trước (không chờ vô hạn).
     */
    private function assertNotRateLimited(bool $apiKey): void
    {
        $wait = $apiKey ? $this->addLiveTagLink->rateLimitedSeconds() : 0;

        if ($wait > 0) {
            throw new BulkLinkRateLimited($wait);
        }
    }

    private function toShopeeFood(string $url, User $user): string
    {
        $restaurantId = $this->shopeeFood->resolveRestaurantId($url);

        if ($restaurantId === null) {
            throw new BulkLinkException('Không lấy được quán ShopeeFood từ link này.');
        }

        $affiliateId = $this->accounts->externalIdFor($user, AffiliateAccount::SHOPEEFOOD);
        $subId = $this->subIds->subIdFor($user, 'shopeefood', $user->affiliateSubId());

        $built = $affiliateId !== null
            ? $this->shopeeFood->buildAffiliateUrl($restaurantId, $subId, $affiliateId)
            : $this->shopeeFood->buildAffiliateUrl($restaurantId, $subId);

        if ($built === null) {
            throw new BulkLinkException('Chưa cấu hình Affiliate ID cho ShopeeFood.');
        }

        return $built;
    }

    private function toTikTok(string $url, User $user): string
    {
        $creator = $this->accounts->externalIdFor($user, AffiliateAccount::TIKTOK);

        $affiliateUrl = trim($this->tiktok->createAffiliateLink($url, $this->subIds->subIdFor($user, 'tiktok', (string) $user->username), $creator)->getAffiliateUrl());

        if ($affiliateUrl === '') {
            throw new BulkLinkException('Sản phẩm TikTok này không hỗ trợ tạo link affiliate.');
        }

        return $affiliateUrl;
    }

    private function toLazada(string $url, User $user): string
    {
        $this->lazadaUrls->assertLazadaUrl($url);

        $token = $this->accounts->externalIdFor($user, AffiliateAccount::LAZADA);

        // Giống LazadaLinkEstimateService: bật mã ẩn thì subId1 = mã, subId2 = 'web'; tắt thì id + username.
        $useCode = $this->subIds->platformUsesCode('lazada');
        $subId1 = $useCode ? $this->subIds->subIdFor($user, 'lazada', (string) $user->id) : (string) $user->id;
        $subId2 = $useCode && $subId1 !== (string) $user->id ? 'web' : (string) $user->username;

        return $this->lazada
            ->createLink($url, $subId1, $subId2, false, $token)
            ->getAffiliateUrl();
    }

    private function toAccessTrade(string $url, ResolvedTarget $target, User $user): string
    {
        if (! $this->accessTradeConfig->enabled() || ! $this->accessTradeConfig->hasToken()) {
            throw new BulkLinkException('AccessTrade chưa được bật hoặc chưa có token.');
        }

        $token = $this->accounts->externalIdFor($user, AffiliateAccount::ACCESSTRADE);

        $result = $token !== null
            ? $this->accessTrade->createForUrl($url, $target->campaignId, $user->affiliateSubId(), $token)
            : $this->accessTrade->createForUrl($url, $target->campaignId, $user->affiliateSubId());

        return $result['affiliate_url'];
    }

    /** @return array<string, mixed> */
    private function item(string $url, string $platform, string $status, ?string $affiliateUrl, ?string $message, ?string $via = null): array
    {
        return [
            'url' => $url,
            'platform' => $platform,
            'status' => $status,
            'affiliate_url' => $affiliateUrl,
            'message' => $message,
            // 'addlivetag' = link ngắn từ API; 'direct' = link an_redir dài; null = sàn khác.
            'via' => $via,
            'occurrences' => 1,
        ];
    }
}
