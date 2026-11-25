<?php

namespace App\Services\ShopeeFood;

use App\Services\AddLiveTag\ConversionsClient;
use App\Services\ShopeeFood\DTOs\ShopeeFoodCheckout;
use App\Services\ShopeeFood\DTOs\ShopeeFoodOrder;
use App\Services\ShopeeFood\DTOs\ShopeeFoodOrderItem;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Lấy đơn ShopeeFood bằng API key AddLiveTag DÙNG CHUNG với Shopee
 * (conversions.php?type=items&source=food, header X-API-Key) — không cần cookie, không hết hạn.
 *
 * Dữ liệu trả về là từng DÒNG MÓN (cùng khuôn đơn Shopee), được gom theo checkout_id rồi dựng thành
 * đúng DTO của đường cookie ⇒ phần gán user, tính tiền hoàn, ghi DB, cộng/thu hồi ví dùng chung.
 *
 * Khác đường cookie (đã đối chiếu với đơn thật 23/11/2026):
 *  - Tiền là VND (làm tròn đồng), KHÔNG nhân 100000; tỉ lệ hoa hồng không có ⇒ tính = commission / order_value.
 *  - Không có promotion_id ⇒ khoá dòng = "i{item_id}p{price}" (+ "n{k}" khi trùng món + giá trong
 *    cùng checkout). item_id có thể lặp (biến thể khác giá) nên luôn kèm giá. Thiếu item_id ⇒ dòng INVALID.
 *  - Không có tên quán ⇒ tra theo shop_id (ShopeeFoodStoreService, có cache).
 *  - status_code: completed ⇒ 2 (Hoàn thành), cancelled ⇒ 3 (Đã hủy), còn lại ⇒ 1 (Đang xử lý).
 */
class ShopeeFoodApiKeySource
{
    public const SOURCE = 'food';

    public function __construct(
        private readonly ConversionsClient $client,
        private readonly ShopeeFoodOrderNormalizer $normalizer,
        private readonly ShopeeFoodStoreService $stores,
    ) {}

    public static function enabled(): bool
    {
        return config('services.shopeefood.sync_source', 'api_key') === 'api_key';
    }

    public static function systemApiKey(): string
    {
        return trim((string) config('services.addlivetag.api_key', ''));
    }

    /**
     * @return ShopeeFoodCheckout[]
     *
     * @throws ShopeeFoodException
     */
    public function fetchCheckouts(?string $from, ?string $to, ?string $apiKey = null): array
    {
        $key = $apiKey !== null && trim($apiKey) !== '' ? trim($apiKey) : self::systemApiKey();
        $tz = config('app.timezone', 'Asia/Ho_Chi_Minh');
        $from = $from !== null && $from !== '' ? $from : Carbon::now($tz)->subDays((int) config('services.shopeefood.lookback_days', 45))->format('Y-m-d');
        $to = $to !== null && $to !== '' ? $to : Carbon::now($tz)->addDay()->format('Y-m-d');

        try {
            $fetched = $this->client->withApiKey($key)->withSource(self::SOURCE)->fetch(from: $from, to: $to);
        } catch (Throwable $e) {
            throw new ShopeeFoodException('AddLiveTag (API key) lỗi khi lấy đơn ShopeeFood: '.$e->getMessage(), kind: 'api_key_request', previous: $e);
        }

        return $this->toCheckouts((array) ($fetched['items'] ?? []));
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return ShopeeFoodCheckout[]
     */
    public function toCheckouts(array $rows): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $checkoutId = trim((string) ($row['checkout_id'] ?? ''));
            if ($checkoutId !== '' && is_array($row)) {
                $groups[$checkoutId][] = $row;
            }
        }

        $checkouts = [];
        foreach ($groups as $checkoutId => $lines) {
            $checkouts[] = $this->toCheckout((string) $checkoutId, $lines);
        }

        return $checkouts;
    }

    /** @param  list<array<string, mixed>>  $lines */
    private function toCheckout(string $checkoutId, array $lines): ShopeeFoodCheckout
    {
        $first = $lines[0];

        $utmContent = isset($first['utm']) && is_scalar($first['utm']) ? (string) $first['utm'] : null;
        $utm = ShopeeFoodUtmContentParser::parse($utmContent);
        // utm trống nhưng API có sẵn sub_id1 ⇒ coi như FORMAT A với sub_id1 đó.
        $apiSubId1 = trim((string) ($first['sub_id1'] ?? ''));
        if ($utm['format'] === null && $apiSubId1 !== '') {
            $utm['format'] = 'A';
            $utm['sub_id1'] = $apiSubId1;
        }

        $items = [];
        $net = 0.0;
        foreach ($this->withLineIds($lines) as [$lineId, $row]) {
            $commission = $this->decimal($row['commission'] ?? null);
            $orderValue = $this->decimal($row['order_value'] ?? null);
            $net += (float) $commission;
            $shopId = isset($row['shop_id']) && $row['shop_id'] !== '' ? (string) $row['shop_id'] : null;

            $items[] = new ShopeeFoodOrderItem(
                checkoutId: $checkoutId,
                promotionId: $lineId,
                itemId: isset($row['item_id']) && $row['item_id'] !== '' ? (string) $row['item_id'] : null,
                itemName: isset($row['item_name']) ? (string) $row['item_name'] : null,
                shopName: $this->shopName($shopId),
                shopId: $shopId,
                itemPrice: $this->decimal($row['price'] ?? null),
                quantity: isset($row['qty']) && $row['qty'] !== '' ? (int) $row['qty'] : null,
                actualAmount: $orderValue,
                refundedAmount: 0.0,
                platformCommissionRate: $commission !== null && $orderValue !== null && $orderValue > 0
                    ? round($commission / $orderValue * 100, 2) : null,
                itemCommission: $commission,
                affiliateItemStatus: null,
                displayItemStatus: (string) ($row['status'] ?? ''),
                settledAt: null,
                paidAt: null,
                raw: $row,
            );
        }

        return new ShopeeFoodCheckout(
            checkoutId: $checkoutId,
            conversionStatus: $this->conversionStatus((string) ($first['status_code'] ?? '')),
            checkoutCap: null,
            isShopeeCapped: false,
            cappedCommission: null,
            affiliateNetCommission: $net,
            utmContent: $utmContent,
            utmFormat: $utm['format'],
            subId1: $utm['sub_id1'],
            subId2: $utm['sub_id2'],
            subId3: $utm['sub_id3'],
            subId4: $utm['sub_id4'],
            subId5: $utm['sub_id5'],
            contentId: $utm['content_id'],
            clickedAt: $this->normalizer->timestamp($first['click_time'] ?? null),
            purchasedAt: $this->normalizer->timestamp($first['purchase_time'] ?? null),
            completedAt: $this->normalizer->timestamp($first['complete_time'] ?? null),
            orders: [new ShopeeFoodOrder(checkoutId: $checkoutId, orderSn: null, completedAt: $this->normalizer->timestamp($first['complete_time'] ?? null), fraudCompletedAt: null, items: $items, raw: [])],
            raw: ['source' => 'addlivetag_api_key', 'lines' => count($lines)],
        );
    }

    /**
     * Khoá dòng ổn định: "i{item_id}p{price}"; trùng món + giá trong cùng checkout ⇒ thêm "n2", "n3"…
     * theo thứ tự (qty, order_value, commission) để không phụ thuộc thứ tự API trả về.
     * Thiếu item_id ⇒ null (dòng INVALID, không bịa khoá).
     *
     * @param  list<array<string, mixed>>  $lines
     * @return list<array{0: ?string, 1: array<string, mixed>}>
     */
    private function withLineIds(array $lines): array
    {
        $base = function (array $row): ?string {
            $itemId = trim((string) ($row['item_id'] ?? ''));

            return $itemId === '' ? null : 'i'.$itemId.'p'.$this->decimalKey($row['price'] ?? null);
        };

        usort($lines, fn ($a, $b) => [$base($a) ?? '', (int) ($a['qty'] ?? 0), (float) ($a['order_value'] ?? 0), (float) ($a['commission'] ?? 0)]
            <=> [$base($b) ?? '', (int) ($b['qty'] ?? 0), (float) ($b['order_value'] ?? 0), (float) ($b['commission'] ?? 0)]);

        $seen = [];
        $out = [];
        foreach ($lines as $row) {
            $id = $base($row);
            if ($id !== null) {
                $seen[$id] = ($seen[$id] ?? 0) + 1;
                if ($seen[$id] > 1) {
                    $id .= 'n'.$seen[$id];
                }
            }
            $out[] = [$id, $row];
        }

        return $out;
    }

    private function conversionStatus(string $statusCode): int
    {
        return match (strtolower(trim($statusCode))) {
            'completed' => 2,
            'cancelled', 'canceled' => 3,
            default => 1,
        };
    }

    private function shopName(?string $shopId): ?string
    {
        if ($shopId === null) {
            return null;
        }

        try {
            return $this->stores->storeName($shopId);
        } catch (Throwable) {
            return null;
        }
    }

    private function decimal(mixed $value): ?float
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }

        return (float) $value;
    }

    private function decimalKey(mixed $value): string
    {
        $v = $this->decimal($value);

        return $v === null ? 'x' : rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
    }
}
