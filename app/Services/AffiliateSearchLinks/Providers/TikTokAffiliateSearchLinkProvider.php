<?php

namespace App\Services\AffiliateSearchLinks\Providers;

use App\Models\AffiliateAccount;
use App\Models\User;
use App\Services\Affiliate\AffiliateAccountResolver;
use App\Services\AffiliateSearchLinks\Contracts\AffiliateSearchLinkProvider;
use App\Services\RioHub\RioHubClient;
use App\Services\RioHub\RioHubException;
use App\Services\TikTok\TikTokServiceException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class TikTokAffiliateSearchLinkProvider implements AffiliateSearchLinkProvider
{
    private const CACHE_TTL = 300;

    public function __construct(
        private readonly RioHubClient $client,
    ) {}

    public function platform(): string
    {
        return 'tiktok';
    }

    public function buildSearchUrl(string $keyword): string
    {
        return 'https://shop.tiktok.com/vn/search?q=' . urlencode(trim($keyword));
    }

    public function getAffiliateSearchLink(string $keyword, ?string $username = null): array
    {
        $searchUrl = $this->buildSearchUrl($keyword);

        return Cache::remember(
            $this->cacheKey($keyword, $username),
            self::CACHE_TTL,
            fn () => $this->fetchAffiliateLink($keyword, $searchUrl, $username),
        );
    }

    private function fetchAffiliateLink(string $keyword, string $searchUrl, ?string $username): array
    {
        try {
            $creator = $this->creatorFor($username);

            $subId = app(\App\Services\Affiliate\AffiliateSubId::class)->subIdForUsername($username, 'tiktok');

            $response = $creator !== null
                ? $this->client->createAffiliateLink($searchUrl, $subId, $creator)
                : $this->client->createAffiliateLink($searchUrl, $subId);

            $data = $response->getResult();

            $affiliateUrl = $data['affiliate_link'] ?? $data['url'] ?? '';

            if ($affiliateUrl === '') {
                Log::info('[TikTokSearch] RioHub returned empty affiliate_link for search URL', [
                    'keyword'    => $keyword,
                    'search_url' => $searchUrl,
                ]);

                return [
                    'search_url'    => $searchUrl,
                    'affiliate_url' => null,
                    'status'        => 'unavailable',
                ];
            }

            return [
                'search_url'    => $searchUrl,
                'affiliate_url' => $affiliateUrl,
                'status'        => 'ready',
            ];
        } catch (RioHubException|TikTokServiceException $e) {
            Log::warning('[TikTokSearch] affiliate link creation failed for search URL', [
                'keyword'    => $keyword,
                'search_url' => $searchUrl,
                'error'      => $e->getMessage(),
            ]);

            return [
                'search_url'    => $searchUrl,
                'affiliate_url' => null,
                'status'        => 'unavailable',
            ];
        } catch (\Throwable $e) {
            Log::warning('[TikTokSearch] unexpected error for search URL', [
                'keyword'    => $keyword,
                'search_url' => $searchUrl,
                'error'      => $e->getMessage(),
            ]);

            return [
                'search_url'    => $searchUrl,
                'affiliate_url' => null,
                'status'        => 'unavailable',
            ];
        }
    }

    /** creator_username của tài khoản Affiliate gán cho user (null = creator trong .env). */
    private function creatorFor(?string $username): ?string
    {
        // Lỗi tra tài khoản không được làm hỏng link tìm kiếm — quay về creator trong .env.
        try {
            $user = ($username !== null && $username !== '') ? User::where('username', $username)->first() : null;

            return app(AffiliateAccountResolver::class)->externalIdFor($user, AffiliateAccount::TIKTOK);
        } catch (\Throwable) {
            return null;
        }
    }

    private function cacheKey(string $keyword, ?string $username): string
    {
        $userPart = $username ?? '';

        return 'affiliate_search:tiktok:' . md5(mb_strtolower(trim($keyword)) . '|' . $userPart);
    }
}