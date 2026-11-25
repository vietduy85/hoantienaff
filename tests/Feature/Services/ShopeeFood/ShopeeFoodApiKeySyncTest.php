<?php

namespace Tests\Feature\Services\ShopeeFood;

use App\Models\AffiliateOrderItem;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\ShopeeFood\ShopeeFoodException;
use App\Services\ShopeeFood\ShopeeFoodOrderSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Đồng bộ ShopeeFood bằng API key AddLiveTag dùng chung với Shopee (conversions.php?source=food):
 * tiền VND (không /100000), khoá dòng theo món + giá, nhận lại dòng cũ của đường cookie (không trùng,
 * không cộng ví 2 lần), giữ số tiền khi chỉ lệch làm tròn, đồng bộ lặp lại không cộng/thu hồi trùng.
 */
class ShopeeFoodApiKeySyncTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://addlivetag.test/api/v1/conversions.php';

    /** @var list<array<string, mixed>> */
    private array $rows = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.shopeefood.sync_source' => 'api_key',
            'services.addlivetag.api_key' => 'TEST_ALT_KEY',
            'services.addlivetag.conversions_base_url' => self::URL,
            'services.addlivetag.page_delay_ms' => 0,
        ]);
        $this->app->forgetInstance(\App\Services\AddLiveTag\ConversionsClient::class);
        Cache::put('shopeefood:store:9348', 'Quán Vịt Quay', 3600);

        Http::preventStrayRequests();
        Http::fake([
            self::URL.'*' => function (Request $request) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
                $this->assertSame('food', $q['source'] ?? null);
                $this->assertSame('TEST_ALT_KEY', $request->header('X-API-Key')[0] ?? null);

                return Http::response(['ok' => true, 'meta' => ['total' => count($this->rows)], 'data' => (int) ($q['page'] ?? 1) === 1 ? $this->rows : []]);
            },
        ]);

        User::factory()->create(['username' => 'buyer1', 'wallet_balance' => 0, 'total_earned' => 0]);
    }

    private function row(array $attrs = []): array
    {
        return $attrs + [
            'purchase_time' => 1795145736, 'complete_time' => 0, 'click_time' => 1795145596,
            'checkout_id' => '1959156752', 'order_sn' => '', 'status' => 'Đã thanh toán', 'status_code' => 'paid',
            'commission_status' => 'Chưa chốt', 'affiliate' => 'acc', 'item_name' => 'Bánh bao chiên',
            'price' => 30000, 'qty' => 2, 'order_value' => 28764, 'commission' => 2589, 'mcn_fee' => 0,
            'item_id' => 177015258, 'shop_id' => 9348, 'utm' => 'buyer1----', 'sub_id1' => 'buyer1',
            'item_url' => 'https://shopeefood.vn/now-food/shop/9348',
        ];
    }

    private function sync(): \App\Services\ShopeeFood\ShopeeFoodSyncResult
    {
        return app(ShopeeFoodOrderSyncService::class)->runAll(persist: true, creditWallet: true);
    }

    private function credits(): int
    {
        return WalletTransaction::where('reference_type', 'affiliate_order_item')->where('type', WalletTransaction::TYPE_CASHBACK)->count();
    }

    public function test_new_order_is_saved_in_vnd_with_user_shop_and_rate_and_credited_once_when_completed(): void
    {
        $this->rows = [$this->row()];
        $this->sync();

        $item = AffiliateOrderItem::where('platform', 'ShopeeFood')->sole();
        $this->assertSame('1959156752', $item->order_id);
        $this->assertSame('1959156752:i177015258p30000', $item->shopee_food_line_key);
        $this->assertSame('buyer1', $item->username);
        $this->assertSame('Quán Vịt Quay', $item->shop_name);
        $this->assertEquals(28764, (float) $item->order_amount);
        $this->assertEquals(2589, (float) $item->total_product_commission);
        $this->assertEquals(9.0, (float) $item->shopee_commission_rate);
        $this->assertEquals(1294, (float) $item->cashback_amount); // floor(2589 × 50%)
        $this->assertSame('Đang xử lý', $item->affiliate_status);
        $this->assertSame(0, $this->credits());

        $this->rows = [$this->row(['status_code' => 'completed', 'status' => 'Hoàn thành', 'complete_time' => 1795177108])];
        $this->sync();
        $this->sync(); // đồng bộ lặp lại

        $this->assertSame(1, AffiliateOrderItem::where('platform', 'ShopeeFood')->count());
        $this->assertSame(1, $this->credits());
        $this->assertEquals(1294, (float) WalletTransaction::where('type', WalletTransaction::TYPE_CASHBACK)->value('amount'));
    }

    public function test_same_item_with_different_prices_are_separate_lines(): void
    {
        $this->rows = [
            $this->row(['item_id' => 160777872, 'price' => 10001, 'order_value' => 6876, 'commission' => 619]),
            $this->row(['item_id' => 160777872, 'price' => 59000, 'order_value' => 40563, 'commission' => 3651]),
            $this->row(['item_id' => 160777872, 'price' => 59000, 'order_value' => 40563, 'commission' => 3651]),
        ];
        $this->sync();
        $this->sync();

        $this->assertEqualsCanonicalizing([
            '1959156752:i160777872p10001', '1959156752:i160777872p59000', '1959156752:i160777872p59000n2',
        ], AffiliateOrderItem::where('platform', 'ShopeeFood')->pluck('shopee_food_line_key')->all());
    }

    public function test_line_without_item_id_is_invalid_and_never_saved(): void
    {
        $this->rows = [$this->row(['item_id' => ''])];
        $result = $this->sync();

        $this->assertSame(1, $result->invalidLines);
        $this->assertSame(0, AffiliateOrderItem::where('platform', 'ShopeeFood')->count());
    }

    public function test_legacy_cookie_row_is_adopted_not_duplicated_and_keeps_rounded_amounts(): void
    {
        $user = User::where('username', 'buyer1')->first();
        $legacy = AffiliateOrderItem::factory()->create([
            'platform' => 'ShopeeFood', 'order_id' => '1949679656', 'checkout_id' => '1949679656',
            'shopee_food_line_key' => '1949679656:0_0_1988784444', 'item_name' => 'KHOAI TÂY CHIÊN PHÔ MAI ',
            'item_price' => 68040, 'quantity' => 1, 'order_amount' => 54432, 'total_product_commission' => 4898.88,
            'net_commission' => 4898.88, 'cashback_amount' => 2449, 'cashback_rate' => 0.5, 'shop_name' => 'Tokyo Deli',
            'refund_amount' => 1000, 'affiliate_status' => 'Đang xử lý', 'user_id' => $user->id, 'username' => 'buyer1',
        ]);

        $this->rows = [$this->row([
            'checkout_id' => '1949679656', 'item_id' => 155948673, 'item_name' => 'KHOAI TÂY CHIÊN PHÔ MAI ',
            'price' => 68040, 'qty' => 1, 'order_value' => 54432, 'commission' => 4899, 'shop_id' => 4501,
            'status_code' => 'completed', 'status' => 'Hoàn thành', 'complete_time' => 1794572510,
        ])];
        Cache::put('shopeefood:store:4501', '', 3600);
        $this->sync();
        $this->sync();

        $this->assertSame(1, AffiliateOrderItem::where('platform', 'ShopeeFood')->count());
        $legacy->refresh();
        $this->assertSame('1949679656:i155948673p68040', $legacy->shopee_food_line_key);
        $this->assertSame('Hoàn thành', $legacy->affiliate_status);
        $this->assertEquals(4898.88, (float) $legacy->total_product_commission); // lệch làm tròn < 1đ ⇒ giữ
        $this->assertEquals(2449, (float) $legacy->cashback_amount);
        $this->assertEquals(1000, (float) $legacy->refund_amount); // API không có ⇒ không xoá
        $this->assertSame(1, $this->credits());
        $this->assertEquals(2449, (float) WalletTransaction::where('type', WalletTransaction::TYPE_CASHBACK)->value('amount'));
    }

    public function test_cancelled_after_credit_is_reversed_once(): void
    {
        $this->rows = [$this->row(['status_code' => 'completed', 'status' => 'Hoàn thành'])];
        $this->sync();
        $this->rows = [$this->row(['status_code' => 'cancelled', 'status' => 'Đã hủy'])];
        $this->sync();
        $this->sync();

        $this->assertSame(1, $this->credits());
        $this->assertSame(1, WalletTransaction::where('reference_type', 'affiliate_order_item')->where('type', WalletTransaction::TYPE_REFUND)->count());
        $this->assertSame('Đã hủy', AffiliateOrderItem::where('platform', 'ShopeeFood')->sole()->affiliate_status);
    }

    public function test_missing_api_key_fails_with_clear_message_and_cookie_is_not_needed(): void
    {
        config(['services.addlivetag.api_key' => '', 'services.shopeefood.cookie' => null]);

        $this->expectException(ShopeeFoodException::class);
        $this->expectExceptionMessage('API key AddLiveTag');
        app(ShopeeFoodOrderSyncService::class)->run(persist: false);
    }
}
