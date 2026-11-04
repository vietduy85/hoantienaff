<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Điền mã ngành Shopee (shopee_cat_id, shopee_root_cat_id, category_l1..l3) cho dòng đơn Shopee còn thiếu,
 * bằng Product Data Batch API (tối đa 100 item mỗi lượt, đọc kho cache nên không tốn quota nguồn).
 *
 * Mỗi item_id chỉ hỏi một lần; item API không biết (not_found) được đánh dấu đã kiểm tra để không hỏi
 * lại liên tục. Item bị `skipped` (hết quota nguồn) để lần đồng bộ sau hỏi tiếp.
 */
class ShopeeOrderCategoryFiller
{
    private const BATCH_PATH = '/product-data/product-data-batch.php';

    private const BATCH_SIZE = 100;

    /** Item not_found được hỏi lại sau chừng này ngày (API có thể bổ sung dữ liệu). */
    private const RECHECK_DAYS = 7;

    /**
     * @return array{items: int, filled_items: int, rows: int, not_found: int, pending: int}
     */
    public function fill(int $maxItems = 300): array
    {
        $report = ['items' => 0, 'filled_items' => 0, 'rows' => 0, 'not_found' => 0, 'pending' => 0];
        $apiKey = trim((string) config('services.addlivetag.api_key', ''));

        if ($apiKey === '') {
            return $report;
        }

        $itemIds = DB::table('affiliate_order_items')
            ->where('platform', 'Shopee')
            ->whereNotNull('item_id')
            ->whereNull('shopee_root_cat_id')
            ->where(fn ($q) => $q->whereNull('shopee_category_checked_at')
                ->orWhere('shopee_category_checked_at', '<', now()->subDays(self::RECHECK_DAYS)))
            ->orderByDesc('ordered_at')
            ->distinct()
            ->limit($maxItems)
            ->pluck('item_id')
            ->map(fn ($id) => (string) $id)
            ->unique()
            ->values();

        $report['items'] = $itemIds->count();
        $url = rtrim((string) config('services.addlivetag.base_url', 'https://data.addlivetag.com'), '/').self::BATCH_PATH;

        foreach ($itemIds->chunk(self::BATCH_SIZE) as $chunk) {
            try {
                $json = Http::withHeaders(['X-API-Key' => $apiKey])->timeout(60)
                    ->post($url, ['item_ids' => $chunk->values()->all()])
                    ->throw()
                    ->json();
            } catch (\Throwable $e) {
                Log::warning('[ShopeeCategory] batch request failed', ['message' => $e->getMessage()]);
                $report['pending'] += $chunk->count();

                continue;
            }

            foreach ((array) ($json['products'] ?? []) as $product) {
                $this->applyProduct($product, $report);
            }
        }

        return $report;
    }

    /** @param  array<string, mixed>  $product */
    private function applyProduct(array $product, array &$report): void
    {
        $itemId = (string) ($product['itemId'] ?? $product['input'] ?? '');
        $info = $product['productInfo'] ?? [];
        $catIds = array_values(array_filter((array) ($info['catIds'] ?? []), 'is_numeric'));
        $status = (string) ($product['status'] ?? '');

        if ($itemId === '') {
            return;
        }

        if ($catIds !== []) {
            $path = array_values((array) ($info['catPath'] ?? []));
            $report['rows'] += DB::table('affiliate_order_items')
                ->where('platform', 'Shopee')
                ->where('item_id', $itemId)
                ->update([
                    'shopee_cat_id' => (int) end($catIds),
                    'shopee_root_cat_id' => (int) $catIds[0],
                    // Tên danh mục chỉ điền khi trống: giữ tên từ file CSV Shopee nếu đã có.
                    'category_l1' => $this->keepOrFill('category_l1', $path[0] ?? null),
                    'category_l2' => $this->keepOrFill('category_l2', $path[1] ?? null),
                    'category_l3' => $this->keepOrFill('category_l3', $path[2] ?? null),
                    'shopee_category_checked_at' => now(),
                ]);
            $report['filled_items']++;

            return;
        }

        if ($status === 'not_found') {
            DB::table('affiliate_order_items')->where('platform', 'Shopee')->where('item_id', $itemId)
                ->update(['shopee_category_checked_at' => now()]);
            $report['not_found']++;

            return;
        }

        $report['pending']++;
    }

    private function keepOrFill(string $column, ?string $value): \Illuminate\Contracts\Database\Query\Expression
    {
        if ($value === null || $value === '') {
            return DB::raw($column);
        }

        return DB::raw("COALESCE(NULLIF({$column}, ''), ".DB::getPdo()->quote(mb_substr($value, 0, 255)).')');
    }
}
