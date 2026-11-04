<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ProductDataService
{
    /**
     * Endpoint path only — the host comes from `services.addlivetag.base_url`
     * (env `ADDLIVETAG_BASE_URL`) so it is deployment-configurable.
     */
    private const API_PATH = '/product-data/product-data.php';

    private const RETRY_TIMES = 2;

    private const TIMEOUT = 10;

    private const CONNECT_TIMEOUT = 5;

    /**
     * Ngành hàng gốc (catIds[0]) thuộc nhóm THỜI TRANG: HH Sàn cố định 7% ở mọi tier tài khoản.
     * Đối chiếu 615 sản phẩm đã có đơn (09–10/2026): Phụ kiện & trang sức nữ, Thời trang nam,
     * Giày dép nam, Túi ví nữ, Thời trang nữ, Giày dép nữ, Đồng hồ, Thời trang trẻ em.
     * Dùng id thay cho tên vì `catPath` bỏ qua cấp chưa có tên, phần tử đầu không chắc là ngành gốc.
     */
    public const FASHION_ROOT_CAT_IDS = [100009, 100011, 100012, 100016, 100017, 100532, 100534, 100633];

    /** Ngoài thời trang, Thể thao & du lịch cũng được HH Sàn 7%. */
    public const FIXED_RATE_ROOT_CAT_IDS = [...self::FASHION_ROOT_CAT_IDS, 100015, 100637];

    public function getByUrl(string $url): array
    {
        $ids = $this->extractProductIds($url);

        if ($ids === null || $ids['item_id'] === null) {
            return ['success' => false];
        }

        return $this->getByItemId($ids['item_id'], $ids['shop_id']);
    }

    private function extractProductIds(string $url): ?array
    {
        $path = parse_url($url, PHP_URL_PATH) ?? '';
        $query = parse_url($url, PHP_URL_QUERY) ?? '';

        // ?item_id=... or ?itemId=...
        parse_str($query, $params);

        if (isset($params['item_id']) && ctype_digit((string) $params['item_id'])) {
            return [
                'shop_id' => isset($params['shop_id']) && ctype_digit((string) $params['shop_id'])
                    ? (int) $params['shop_id'] : null,
                'item_id' => (int) $params['item_id'],
            ];
        }

        if (isset($params['itemId']) && ctype_digit((string) $params['itemId'])) {
            return [
                'shop_id' => isset($params['shopId']) && ctype_digit((string) $params['shopId'])
                    ? (int) $params['shopId'] : null,
                'item_id' => (int) $params['itemId'],
            ];
        }

        // /product/<shop>/<item>
        if (preg_match('#/product/(\d+)/(\d+)#', $path, $m)) {
            return [
                'shop_id' => (int) $m[1],
                'item_id' => (int) $m[2],
            ];
        }

        // /opaanlp/<shop>/<item>
        if (preg_match('#/opaanlp/(\d+)/(\d+)#', $path, $m)) {
            return [
                'shop_id' => (int) $m[1],
                'item_id' => (int) $m[2],
            ];
        }

        // -i.<shop>.<item> in path
        if (preg_match('#\-i\.(\d+)\.(\d+)#', $path, $m)) {
            return [
                'shop_id' => (int) $m[1],
                'item_id' => (int) $m[2],
            ];
        }

        return null;
    }

    private function getByItemId(int $itemId, ?int $shopId = null): array
    {
        $apiKey = (string) config('services.addlivetag.api_key', '');

        if ($apiKey === '') {
            Log::warning('ProductDataService: missing API key', [
                'item_id' => $itemId,
                'provider' => 'addlivetag',
            ]);

            return ['success' => false, 'reason' => 'missing_api_key'];
        }

        try {
            $response = Http::withHeaders(['X-API-Key' => $apiKey])
                ->retry(self::RETRY_TIMES, 500, function (\Throwable $e) use ($itemId) {
                    Log::warning('ProductDataService: retrying after exception', [
                        'item_id' => $itemId,
                        'message' => $e->getMessage(),
                    ]);

                    return true;
                })
                ->timeout(self::TIMEOUT)
                ->get(self::apiUrl(), ['item_id' => $itemId]);

            if ($response->failed()) {
                Log::warning('ProductDataService: HTTP error', [
                    'item_id' => $itemId,
                    'status' => $response->status(),
                ]);

                return ['success' => false];
            }

            $json = $response->json();

            if (($json['status'] ?? '') !== 'success') {
                Log::warning('ProductDataService: API returned non-success status', [
                    'item_id' => $itemId,
                    'status' => $json['status'] ?? 'unknown',
                ]);

                return ['success' => false];
            }

            $result = $this->mapResponse($json);

            if (!empty($json['warning'])) {
                Log::info('ProductDataService: API warning', [
                    'item_id' => $itemId,
                    'warning' => $json['warning'],
                ]);
            }

            return $result;
        } catch (\Throwable $e) {
            Log::warning('ProductDataService: unrecoverable exception', [
                'item_id' => $itemId,
                'message' => $e->getMessage(),
            ]);

            return ['success' => false];
        }
    }

    /**
     * Host comes from config (env ADDLIVETAG_BASE_URL); path is fixed.
     */
    private function apiUrl(): string
    {
        $base = rtrim((string) config('services.addlivetag.base_url', 'https://data.addlivetag.com'), '/');

        return $base . self::API_PATH;
    }

    private function mapResponse(array $json): array
    {
        $info = $this->applyAccountTier($json['productInfo'] ?? []);

        $commission = (int) ($info['commission'] ?? 0);

        $shopeeRate = isset($info['shopeeRate']) ? (float) $info['shopeeRate'] : null;
        $sellerRate = isset($info['sellerRate']) ? (float) $info['sellerRate'] : null;
        if ($shopeeRate !== null && ($shopeeRate < 0 || $shopeeRate > 1)) {
            if ($shopeeRate > 1 && $shopeeRate <= 100) {
                $shopeeRate = $shopeeRate / 100;
            } else {
                $shopeeRate = null;
            }
        }
        if ($sellerRate !== null && ($sellerRate < 0 || $sellerRate > 1)) {
            if ($sellerRate > 1 && $sellerRate <= 100) {
                $sellerRate = $sellerRate / 100;
            } else {
                $sellerRate = null;
            }
        }

        return [
            'success'              => true,
            'item_id'              => $info['itemId'] ?? null,
            'shop_id'              => $info['shopId'] ?? null,
            'product_name'         => $info['productName'] ?? null,
            'product_price'        => $info['price'] ?? null,
            'commission'           => $commission,
            'seller_commission'    => $info['sellerComFinal'] ?? null,
            'shopee_commission'    => $info['shopeeComFinal'] ?? null,
            'shopee_commission_rate' => $shopeeRate,
            'seller_commission_rate' => $sellerRate,
            'shopee_rate_percent'  => $info['shopeeRatePercent'] ?? null,
            'seller_rate_percent'  => $info['sellerRatePercent'] ?? null,
            'total_rate_percent'   => $info['totalRatePercent'] ?? null,
            'shopee_rate_source'   => $info['shopeeRateSource'] ?? null,
            'has_seller_commission' => $info['hasSellerCommission'] ?? null,
            'has_shopee_commission' => $info['hasShopeeCommission'] ?? null,
            'is_xtra'              => !empty($info['isXtra']),
            'rating'               => $info['rating'] ?? null,
            'product_image'        => $info['imageUrl'] ?? null,
            'product_link'         => $info['productLink'] ?? null,
            'shop_name'            => $info['shopName'] ?? null,
            'sales'                => $info['sales'] ?? null,
            'data_source'          => $info['dataSource'] ?? null,
            'cat_id'               => $info['catId'] ?? null,
            'cat_ids'              => $info['catIds'] ?? [],
            'cat_path'             => $info['catPath'] ?? [],
            'is_fashion'           => self::isFashionCategory($info['catIds'] ?? []),
            'api_shopee_rate_percent' => $info['apiShopeeRatePercent'] ?? null,
        ];
    }

    /** @param  array<int, int|string>  $catIds */
    public static function isFashionCategory(array $catIds): bool
    {
        return isset($catIds[0]) && in_array((int) $catIds[0], self::FASHION_ROOT_CAT_IDS, true);
    }

    /**
     * Tính lại HH Sàn theo tier tài khoản mình (config services.addlivetag.shopee_*): ngành 7% giữ 7%,
     * ngành khác về mức cơ bản, trần theo cap. HH Sàn 0% (ngành không có HH Sàn) và HH Xtra giữ nguyên.
     * Không có catIds (chưa rõ ngành) thì để nguyên số API.
     *
     * @param  array<string, mixed>  $info
     * @return array<string, mixed>
     */
    private function applyAccountTier(array $info): array
    {
        $catIds = $info['catIds'] ?? [];
        $apiRate = isset($info['shopeeRatePercent']) ? (float) $info['shopeeRatePercent'] : null;

        if (! isset($catIds[0]) || $apiRate === null || $apiRate <= 0) {
            return $info;
        }

        $rate = in_array((int) $catIds[0], self::FIXED_RATE_ROOT_CAT_IDS, true)
            ? (float) config('services.addlivetag.shopee_fashion_rate', 7)
            : (float) config('services.addlivetag.shopee_base_rate', 2.5);
        $cap = (int) config('services.addlivetag.shopee_cap', 40000);

        $price = (float) ($info['price'] ?? 0);
        $shopeeCom = (int) min(round($price * $rate / 100), $cap);
        $sellerCom = (int) ($info['sellerComFinal'] ?? 0);

        $info['apiShopeeRatePercent'] = $apiRate;
        $info['shopeeRatePercent'] = $rate;
        $info['shopeeRate'] = $rate / 100;
        $info['shopeeComFinal'] = $shopeeCom;
        $info['commission'] = $shopeeCom + $sellerCom;
        $info['totalRatePercent'] = $rate + (float) ($info['sellerRatePercent'] ?? 0);
        $info['shopeeRateSource'] = 'account_tier';

        return $info;
    }
}
