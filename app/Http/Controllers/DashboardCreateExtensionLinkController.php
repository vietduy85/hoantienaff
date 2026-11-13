<?php

namespace App\Http\Controllers;

use App\Models\LinkRequest;
use App\Services\AffiliateCacheService;
use App\Services\AffiliateLinkService;
use App\Services\CashbackCalculator;
use App\Services\ProductDataService;
use App\Services\Url\PlatformResolver;
use App\Services\UrlResolverService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class DashboardCreateExtensionLinkController extends Controller
{
    public function __construct(
        private readonly ProductDataService $productData,
        private readonly CashbackCalculator $cashbackCalculator,
        private readonly AffiliateCacheService $cacheService,
        private readonly UrlResolverService $urlResolver,
        private readonly AffiliateLinkService $affiliateLinkService,
        private readonly PlatformResolver $platformResolver,
    ) {}

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'original_url' => ['required', 'url', 'max:2048'],
        ]);

        $user = auth()->user();
        $target = $this->platformResolver->resolve($validated['original_url']);
        $platform = $target->platform;
        $isShopee = $target->isShopee();

        $link = LinkRequest::create([
            'user_id' => $user->id,
            'original_url' => $validated['original_url'],
            'platform' => $platform,
            'status' => $isShopee ? 'processing' : 'completed',
        ]);

        if ($isShopee) {
            $resolvedUrl = $this->urlResolver->resolve($validated['original_url']);

            if ($resolvedUrl === null || ! $this->urlResolver->isShopeeLanding($resolvedUrl)) {
                Log::warning('[Resolver] Could not resolve Shopee short link to a landing URL', [
                    'original_url' => $validated['original_url'],
                    'resolved_url' => $resolvedUrl,
                ]);

                $error = 'Không lấy được sản phẩm Shopee từ link rút gọn. Vui lòng thử lại.';

                $link->update([
                    'status' => 'failed',
                    'notes' => $error,
                ]);

                if ($request->expectsJson() || $request->ajax()) {
                    return response()->json([
                        'success' => false,
                        'error' => $error,
                        'request_id' => $link->id,
                        'platform' => $platform,
                    ], 422);
                }

                return redirect()->route('dashboard')->with('error', $error);
            }

            $itemId = $this->cacheService->extractItemId($resolvedUrl);
            $cached = $itemId ? $this->cacheService->get($itemId) : null;

            if ($cached) {
                if (config('app.affiliate_timing')) {
                    Log::info('[CACHE]', [
                        'item_id' => $cached->item_id,
                        'status' => 'HIT',
                    ]);
                }

                $link->update([
                    'item_id' => $cached->item_id,
                    'shop_id' => $cached->shop_id,
                    'estimated_cashback' => $cached->estimated_cashback,
                    'user_estimated_cashback' => $cached->user_estimated_cashback,
                    'cashback_rate' => $cached->cashback_rate,
                    'product_name' => $cached->product_name,
                    'product_price' => $cached->product_price,
                    'product_link' => $cached->product_link,
                    'seller_commission' => $cached->seller_commission,
                    'shopee_commission' => $cached->shopee_commission,
                    'rating' => $cached->rating,
                    'product_image' => $cached->product_image,
                    'shop_name' => $cached->shop_name,
                    'sales' => $cached->sales,
                    'is_xtra' => $cached->is_xtra,
                    'data_source' => $cached->data_source,
                    'affiliate_url' => $cached->affiliate_url,
                ]);
            } else {
                if ($itemId) {
                    $this->cacheService->logMiss($itemId);

                    $link->update(['item_id' => $itemId]);
                }

                $linkId = $link->id;
                $resolvedUrlClone = $resolvedUrl;
                $itemIdClone = $itemId;

                dispatch(function () use ($resolvedUrlClone, $itemIdClone, $linkId) {
                    if (config('app.affiliate_timing')) {
                        Log::info('[CACHE] ProductData URL', [
                            'url' => $resolvedUrlClone,
                            'item_id' => $itemIdClone,
                        ]);
                    }

                    $refreshStart = config('app.affiliate_timing') ? microtime(true) : null;
                    $productDataService = app(ProductDataService::class);
                    $productData = $productDataService->getByUrl($resolvedUrlClone);
                    if ($refreshStart !== null) {
                        Log::info('[CACHE-Timing] Refresh Cache', [
                            'item_id' => $itemIdClone,
                            'elapsed_ms' => (int) ((microtime(true) - $refreshStart) * 1000),
                        ]);
                    }

                    if (($productData['success'] ?? false)) {
                        $commission = (float) ($productData['commission'] ?? 0);
                        $price = (float) ($productData['product_price'] ?? 0);
                        $cashbackCalculator = app(CashbackCalculator::class);
                        $cashback = $cashbackCalculator->calculate($commission, $price);

                        LinkRequest::where('id', $linkId)->update([
                            'item_id' => $productData['item_id'],
                            'shop_id' => $productData['shop_id'],
                            'estimated_cashback' => $commission,
                            'user_estimated_cashback' => $cashback['user_estimated_cashback'],
                            'cashback_rate' => $cashback['cashback_rate'],
                            'product_name' => $productData['product_name'],
                            'product_price' => $productData['product_price'],
                            'product_link' => $productData['product_link'],
                            'seller_commission' => $productData['seller_commission'],
                            'shopee_commission' => $productData['shopee_commission'],
                            'rating' => $productData['rating'],
                            'product_image' => $productData['product_image'],
                            'shop_name' => $productData['shop_name'],
                            'sales' => $productData['sales'],
                            'is_xtra' => $productData['is_xtra'],
                            'data_source' => $productData['data_source'],
                        ]);

                        $resolvedItemId = $productData['item_id'] ?? $itemIdClone;
                        // Giá <= 0 (API trả bản dự phòng thiếu giá): không ghi cache để lần sau gọi lại API.
                        if ($resolvedItemId && $price > 0) {
                            $cacheService = app(AffiliateCacheService::class);
                            $cacheService->put($resolvedItemId, [
                                'shop_id' => $productData['shop_id'],
                                'product_name' => $productData['product_name'],
                                'product_price' => $productData['product_price'],
                                'seller_commission' => $productData['seller_commission'],
                                'shopee_commission' => $productData['shopee_commission'],
                                'estimated_cashback' => $commission,
                                'user_estimated_cashback' => $cashback['user_estimated_cashback'],
                                'cashback_rate' => $cashback['cashback_rate'],
                                'rating' => $productData['rating'],
                                'sales' => $productData['sales'],
                                'product_image' => $productData['product_image'],
                                'product_link' => $productData['product_link'],
                                'shop_name' => $productData['shop_name'],
                                'is_xtra' => $productData['is_xtra'],
                                'data_source' => $productData['data_source'],
                            ]);
                        }
                    }
                })->afterResponse();
            }
        }

        if ($isShopee) {
            $this->affiliateLinkService->handle($link, 'dashboard');

            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'success' => true,
                    'request_id' => $link->id,
                    'platform' => $platform,
                ]);
            }

            return redirect()->route('dashboard')
                ->with('success', 'Đã nhận link. Đang tạo affiliate link...');
        }

        // Extension Worker only creates Shopee links. Any other platform
        // (TikTok/Lazada/unsupported/spoof) must NOT be reported as
        // `completed` with an empty affiliate_url.
        $error = 'Phương thức Extension Worker chỉ hỗ trợ Shopee. Vui lòng chuyển sang Direct Link để tạo link nền tảng này.';

        $link->update([
            'status' => 'failed',
            'notes' => $error,
        ]);

        Log::info('[ExtensionLink] Unsupported platform for extension strategy', [
            'url' => $validated['original_url'],
            'host' => $target->host,
            'strategy' => $target->strategy,
            'user_id' => $user->id,
        ]);

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'success' => false,
                'error' => $error,
                'request_id' => $link->id,
                'platform' => $platform,
            ], 422);
        }

        return redirect()->route('dashboard')->with('error', $error);
    }
}
