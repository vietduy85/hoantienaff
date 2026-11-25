<?php

namespace App\Services\Strategies;

use App\Contracts\AffiliateLinkStrategy;
use App\Models\AffiliateAccount;
use App\Models\LinkRequest;
use App\Models\Setting;
use App\Services\Affiliate\AffiliateAccountResolver;
use App\Services\Affiliate\ShopeeLinkSetBuilder;
use App\Services\UrlResolverService;
use Illuminate\Support\Facades\Log;

class DirectLinkStrategy implements AffiliateLinkStrategy
{
    public function __construct(
        private readonly UrlResolverService $urlResolver,
        private readonly AffiliateAccountResolver $affiliateAccounts,
    ) {}

    public function handle(LinkRequest $linkRequest): void
    {
        $account = $this->affiliateAccounts->forUser($linkRequest->user, AffiliateAccount::SHOPEE);

        $originalUrl = $linkRequest->original_url;

        $mustResolve = $this->urlResolver->isShortLink($originalUrl);
        $mayResolve = Setting::get('affiliate.direct.resolve_shortlink', 'true') === 'true';

        if ($mustResolve || ($mayResolve && $this->urlResolver->needsResolution($originalUrl))) {
            $resolved = $this->urlResolver->resolve($originalUrl);

            if ($resolved === null || ! $this->urlResolver->isShopeeLanding($resolved)) {
                Log::warning('[Resolver] Could not resolve Shopee short link to a landing URL', [
                    'original_url' => $originalUrl,
                    'resolved_url' => $resolved,
                ]);

                $linkRequest->update([
                    'status' => 'failed',
                    'notes' => 'Không lấy được sản phẩm Shopee từ link rút gọn. Vui lòng thử lại.',
                ]);

                return;
            }

            $originalUrl = $resolved;
        }

        $cleanUrl = \App\Services\Url\ShopeeAffiliateUrl::landing($originalUrl);

        // Link thường + link riêng kênh Reels (nếu kênh có Affiliate ID khác). Chiến lược direct không gọi API.
        $set = app(ShopeeLinkSetBuilder::class)->build($cleanUrl, $linkRequest->user, false);

        $linkRequest->update([
            'affiliate_url' => $set['affiliate_url'],
            'affiliate_account_id' => $account?->id,
            'status' => 'completed',
        ] + ($set['channel_links'] !== null ? ['channel_links' => $set['channel_links']] : []));
    }
}
