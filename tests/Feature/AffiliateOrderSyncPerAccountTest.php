<?php

namespace Tests\Feature;

use App\Models\AffiliateAccount;
use App\Models\AffiliateOrderItem;
use App\Models\Setting;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\AddLiveTag\ConversionsClient;
use App\Services\AddLiveTag\ShopeeApiSyncService;
use App\Services\Affiliate\OrderSyncSources;
use App\Services\ShopeeFood\ShopeeFoodClient;
use App\Services\ShopeeFood\ShopeeFoodException;
use App\Services\ShopeeFood\ShopeeFoodOrderSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Đồng bộ đơn Shopee / ShopeeFood theo TỪNG Affiliate ID: mỗi ID lấy đơn bằng API key / cookie riêng,
 * đơn được gắn nhãn ID để thống kê, còn cashback vẫn tính về người dùng như cũ.
 */
class AffiliateOrderSyncPerAccountTest extends TestCase
{
    use RefreshDatabase;

    private User $alice;

    private User $bob;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        // Mặc định không có khóa / cookie hệ thống: chỉ ID có thông tin riêng mới được đồng bộ.
        config(['services.addlivetag.api_key' => '', 'services.shopeefood.cookie' => null]);
        Setting::set('affiliate.direct.shopee_affiliate_id', '');

        $this->alice = User::factory()->create(['username' => 'alice123', 'wallet_balance' => 0, 'total_earned' => 0]);
        $this->bob = User::factory()->create(['username' => 'bob456', 'wallet_balance' => 0, 'total_earned' => 0]);
    }

    // ─── Helpers ─────────────────────────────────────────────────

    private function account(string $name, string $affiliateId, array $secrets = []): AffiliateAccount
    {
        $account = AffiliateAccount::create([
            'platform' => 'shopee', 'name' => $name, 'external_id' => $affiliateId, 'is_active' => true,
        ]);
        $account->syncPlatforms(AffiliateAccount::MANAGED);

        if ($secrets !== []) {
            $account->forceFill($secrets)->save();
        }

        return $account->fresh();
    }

    private function shopeeRow(string $orderSn, string $subId, array $overrides = []): array
    {
        return array_merge([
            'order_sn' => $orderSn,
            'checkout_id' => 'CO-'.$orderSn,
            'purchase_time' => '2026-10-06 10:00:00',
            'complete_time' => '2026-10-07 08:00:00',
            'click_time' => '2026-10-05 09:00:00',
            'item_url' => 'https://addlivetag.com/product/?item_id=111222333',
            'item_name' => 'Test product',
            'price' => 100000,
            'qty' => 1,
            'order_value' => 100000,
            'commission' => 10000,
            'mcn_fee' => 0,
            'sub_id1' => $subId,
            'status_code' => 'completed',
            'commission_status' => 'Đã chốt',
        ], $overrides);
    }

    /**
     * Client AddLiveTag giả: trả đơn theo API key đang dùng ('' = khóa hệ thống). Giá trị là Throwable thì ném lỗi.
     *
     * @param  array<string, list<array<string, mixed>>|\Throwable>  $byKey
     */
    private function stubShopee(array $byKey): void
    {
        $this->app->instance(ConversionsClient::class, new class($byKey) extends ConversionsClient
        {
            public function __construct(private readonly array $byKey, private readonly string $key = '') {}

            public function withApiKey(string $apiKey): static
            {
                return new static($this->byKey, $apiKey);
            }

            public function fetch(?string $from = null, ?string $to = null, ?string $orderId = null, int $page = 1, ?int $pageSizeOverride = null): array
            {
                $rows = $this->byKey[$this->key] ?? [];

                if ($rows instanceof \Throwable) {
                    throw $rows;
                }

                return ['items' => $rows, 'truncated' => false, 'pages_fetched' => 1];
            }
        });
    }

    private function credits(): int
    {
        return WalletTransaction::where('reference_type', 'affiliate_order_item')
            ->where('type', WalletTransaction::TYPE_CASHBACK)
            ->where('status', WalletTransaction::STATUS_COMPLETED)
            ->count();
    }

    // ─── Nguồn lấy đơn ───────────────────────────────────────────

    public function test_sources_default_to_a_single_system_source_labeled_with_the_matching_id(): void
    {
        config(['services.addlivetag.api_key' => 'SYSTEM-KEY']);
        Setting::set('affiliate.direct.shopee_affiliate_id', '11111');
        $main = $this->account('ID chính', '11111');
        $this->account('ID phụ', '22222');

        $sources = app(OrderSyncSources::class)->shopee();

        $this->assertCount(1, $sources);
        $this->assertNull($sources[0]['secret']);
        $this->assertSame($main->id, $sources[0]['account']->id);
    }

    public function test_sources_add_one_per_id_with_own_key_and_dedupe_the_system_key(): void
    {
        config(['services.addlivetag.api_key' => 'SYSTEM-KEY']);
        $a = $this->account('ID A', '11111', ['sync_api_key' => 'SYSTEM-KEY']);
        $b = $this->account('ID B', '22222', ['sync_api_key' => 'KEY-B']);

        $sources = app(OrderSyncSources::class)->shopee();

        // Khóa hệ thống trùng key của ID A ⇒ đó là ID A, không lấy đơn hai lần.
        $this->assertCount(2, $sources);
        $this->assertNull($sources[0]['secret']);
        $this->assertSame($a->id, $sources[0]['account']->id);
        $this->assertSame('KEY-B', $sources[1]['secret']);
        $this->assertSame($b->id, $sources[1]['account']->id);
    }

    public function test_sources_skip_the_empty_system_credential_when_ids_have_their_own(): void
    {
        $a = $this->account('ID A', '11111', ['sync_api_key' => 'KEY-A', 'sync_cookie' => 'a=1']);

        $shopee = app(OrderSyncSources::class)->shopee();
        $food = app(OrderSyncSources::class)->shopeeFood();

        $this->assertCount(1, $shopee);
        $this->assertSame('KEY-A', $shopee[0]['secret']);
        $this->assertSame($a->id, $shopee[0]['account']->id);
        $this->assertCount(1, $food);
        $this->assertSame('a=1', $food[0]['secret']);
    }

    public function test_credentials_are_encrypted_at_rest_and_never_serialized(): void
    {
        $a = $this->account('ID A', '11111', ['sync_api_key' => 'KEY-SECRET-123', 'sync_cookie' => 'spc=COOKIE-SECRET']);

        $raw = (array) \DB::table('affiliate_accounts')->where('id', $a->id)->first(['sync_api_key', 'sync_cookie']);

        $this->assertStringNotContainsString('KEY-SECRET-123', (string) $raw['sync_api_key']);
        $this->assertStringNotContainsString('COOKIE-SECRET', (string) $raw['sync_cookie']);
        $this->assertSame('KEY-SECRET-123', $a->sync_api_key);
        $this->assertArrayNotHasKey('sync_api_key', $a->toArray());
        $this->assertArrayNotHasKey('sync_cookie', $a->toArray());
    }

    // ─── Shopee ──────────────────────────────────────────────────

    public function test_each_key_labels_its_orders_and_cashback_still_goes_to_the_users(): void
    {
        $a = $this->account('ID A', '11111', ['sync_api_key' => 'KEY-A']);
        $b = $this->account('ID B', '22222', ['sync_api_key' => 'KEY-B']);
        $this->stubShopee([
            'KEY-A' => [$this->shopeeRow('ORD-A', 'alice123')],
            'KEY-B' => [$this->shopeeRow('ORD-B', 'bob456', ['item_url' => 'https://addlivetag.com/product/?item_id=444555666'])],
        ]);

        $result = app(ShopeeApiSyncService::class)->runAll();

        $this->assertTrue($result['success']);
        $this->assertSame(2, $result['applied_created']);
        $this->assertSame(2, $result['credit']['credited']);
        $this->assertCount(2, $result['accounts']);

        $orderA = AffiliateOrderItem::where('order_id', 'ORD-A')->firstOrFail();
        $orderB = AffiliateOrderItem::where('order_id', 'ORD-B')->firstOrFail();

        $this->assertSame($a->id, $orderA->affiliate_account_id);
        $this->assertSame($b->id, $orderB->affiliate_account_id);

        // Cashback về đúng người dùng, đúng một lần, đúng số tiền trên đơn.
        $this->assertSame($this->alice->id, $orderA->user_id);
        $this->assertSame($this->bob->id, $orderB->user_id);
        $this->assertSame(2, $this->credits());
        $this->assertEquals((float) $orderA->cashback_amount, (float) $this->alice->fresh()->wallet_balance);
        $this->assertEquals((float) $orderB->cashback_amount, (float) $this->bob->fresh()->wallet_balance);
        $this->assertGreaterThan(0, (float) $orderA->cashback_amount);

        // Chạy lại: không tạo trùng, không cộng ví lần nữa.
        $again = app(ShopeeApiSyncService::class)->runAll();

        $this->assertSame(0, $again['applied_created']);
        $this->assertSame(0, $again['credit']['credited']);
        $this->assertSame(2, AffiliateOrderItem::count());
        $this->assertSame(2, $this->credits());
    }

    public function test_default_system_source_is_labeled_with_the_account_matching_the_system_id(): void
    {
        config(['services.addlivetag.api_key' => 'SYSTEM-KEY']);
        Setting::set('affiliate.direct.shopee_affiliate_id', '11111');
        $main = $this->account('ID chính', '11111');
        $this->stubShopee(['' => [$this->shopeeRow('ORD-1', 'alice123')]]);

        $result = app(ShopeeApiSyncService::class)->runAll();

        $this->assertTrue($result['success']);
        $this->assertSame($main->id, AffiliateOrderItem::where('order_id', 'ORD-1')->value('affiliate_account_id'));
        $this->assertSame(1, $this->credits());
    }

    public function test_without_any_matching_account_orders_stay_unlabeled_and_sync_is_unchanged(): void
    {
        config(['services.addlivetag.api_key' => 'SYSTEM-KEY']);
        $this->stubShopee(['' => [$this->shopeeRow('ORD-1', 'alice123')]]);

        $result = app(ShopeeApiSyncService::class)->runAll();

        $this->assertTrue($result['success']);
        $this->assertNull(AffiliateOrderItem::where('order_id', 'ORD-1')->value('affiliate_account_id'));
        $this->assertSame(1, $this->credits());
    }

    public function test_a_failing_source_does_not_block_the_others_and_is_reported(): void
    {
        $this->account('ID A', '11111', ['sync_api_key' => 'KEY-A']);
        $this->account('ID B', '22222', ['sync_api_key' => 'KEY-B']);
        $this->stubShopee([
            'KEY-A' => [$this->shopeeRow('ORD-A', 'alice123')],
            'KEY-B' => new \RuntimeException('AddLiveTag conversions HTTP 500 KEY-B'),
        ]);

        $result = app(ShopeeApiSyncService::class)->runAll();

        $this->assertFalse($result['success']);
        $this->assertSame('failed', $result['sync_state']);
        $this->assertStringContainsString('ID B', (string) $result['error']);
        // Không để lộ API key trong thông báo lỗi.
        $this->assertStringNotContainsString('KEY-B', (string) $result['error']);

        // Nguồn còn lại vẫn ghi đơn và cộng cashback.
        $this->assertSame(1, AffiliateOrderItem::count());
        $this->assertSame(1, $this->credits());
    }

    public function test_existing_unlabeled_rows_get_the_label_without_changing_money_or_status(): void
    {
        $a = $this->account('ID A', '11111', ['sync_api_key' => 'KEY-A']);
        // Khóa hệ thống ('') lấy đơn trước khi có nhãn.
        $this->stubShopee(['' => [$this->shopeeRow('ORD-A', 'alice123')]]);

        // Đơn đã được đồng bộ và cộng ví từ trước khi có nhãn.
        app(ShopeeApiSyncService::class)->run(apiKey: null, affiliateAccountId: null);
        $row = AffiliateOrderItem::where('order_id', 'ORD-A')->firstOrFail();
        $this->assertNull($row->affiliate_account_id);
        $before = $row->only(['cashback_amount', 'affiliate_status', 'total_product_commission', 'updated_at']);
        $balance = (float) $this->alice->fresh()->wallet_balance;

        $this->stubShopee(['' => [], 'KEY-A' => [$this->shopeeRow('ORD-A', 'alice123')]]);
        app(ShopeeApiSyncService::class)->runAll();

        $row = $row->fresh();
        $this->assertSame($a->id, $row->affiliate_account_id);
        $this->assertEquals($before['cashback_amount'], $row->cashback_amount);
        $this->assertSame($before['affiliate_status'], $row->affiliate_status);
        $this->assertEquals($before['total_product_commission'], $row->total_product_commission);
        $this->assertSame((string) $before['updated_at'], (string) $row->updated_at);
        $this->assertSame($balance, (float) $this->alice->fresh()->wallet_balance);
        $this->assertSame(1, $this->credits());
    }

    public function test_an_order_already_labeled_is_not_moved_to_another_id(): void
    {
        $a = $this->account('ID A', '11111', ['sync_api_key' => 'KEY-A']);
        $this->account('ID B', '22222', ['sync_api_key' => 'KEY-B']);
        $row = $this->shopeeRow('ORD-A', 'alice123');
        $this->stubShopee(['KEY-A' => [$row], 'KEY-B' => [$row]]);

        $result = app(ShopeeApiSyncService::class)->runAll();

        $this->assertTrue($result['success']);
        $this->assertSame(1, AffiliateOrderItem::count());
        $this->assertSame($a->id, AffiliateOrderItem::value('affiliate_account_id'));
        $this->assertSame(1, $this->credits());
    }

    // ─── ShopeeFood ──────────────────────────────────────────────

    private function foodCheckout(string $id, string $utm): array
    {
        return [
            'checkout_id' => $id,
            'conversion_status' => 2,
            'is_shopee_capped' => false,
            'checkout_cap' => 0,
            'capped_commission' => 0,
            'affiliate_net_commission' => '45000000',
            'utm_content' => $utm,
            'orders' => [['order_sn' => '', 'items' => [[
                'promotion_id' => 'P1', 'item_id' => 11, 'item_name' => 'Pho', 'shop_name' => 'Quan Pho',
                'actual_amount' => 500000000, 'platform_commission_rate' => 9000,
                'item_commission' => 45000000, 'affiliate_item_status' => 0,
            ]]]],
        ];
    }

    /** @param  array<string, list<array<string, mixed>>>  $byCookie */
    private function fakeFood(array $byCookie): void
    {
        Http::fake(function (Request $request) use ($byCookie) {
            $list = $byCookie[$request->header('X-SPF-Cookie')[0] ?? ''] ?? [];

            return Http::response(['code' => 0, 'msg' => 'success', 'data' => [
                'total_count' => count($list), 'page_size' => 100, 'list' => $list,
            ]]);
        });
    }

    private function foodService(): ShopeeFoodOrderSyncService
    {
        return new ShopeeFoodOrderSyncService(new ShopeeFoodClient);
    }

    public function test_shopeefood_each_cookie_labels_its_lines_and_credits_the_users(): void
    {
        $a = $this->account('ID A', '11111', ['sync_cookie' => 'spc=A']);
        $b = $this->account('ID B', '22222', ['sync_cookie' => 'spc=B']);
        $this->fakeFood([
            'spc=A' => [$this->foodCheckout('CA', 'alice123----')],
            'spc=B' => [$this->foodCheckout('CB', 'bob456----')],
        ]);

        $result = $this->foodService()->runAll(persist: true, creditWallet: true);

        $this->assertSame(0, $result->errors);
        $this->assertSame(2, $result->inserted);
        $this->assertSame(2, $result->cashbackCredited);

        $this->assertSame($a->id, AffiliateOrderItem::where('platform', 'ShopeeFood')->where('checkout_id', 'CA')->value('affiliate_account_id'));
        $this->assertSame($b->id, AffiliateOrderItem::where('platform', 'ShopeeFood')->where('checkout_id', 'CB')->value('affiliate_account_id'));
        $this->assertSame(2, $this->credits());
        $this->assertGreaterThan(0, (float) $this->alice->fresh()->wallet_balance);
        $this->assertGreaterThan(0, (float) $this->bob->fresh()->wallet_balance);

        // Chạy lại: không tạo trùng, không cộng ví lần nữa.
        $again = $this->foodService()->runAll(persist: true, creditWallet: true);

        $this->assertSame(0, $again->inserted);
        $this->assertSame(0, $again->cashbackCredited);
        $this->assertSame(2, $this->credits());
    }

    public function test_shopeefood_one_failing_cookie_does_not_block_the_other(): void
    {
        $this->account('ID A', '11111', ['sync_cookie' => 'spc=A']);
        $this->account('ID B', '22222', ['sync_cookie' => 'spc=B']);
        Http::fake(function (Request $request) {
            if (($request->header('X-SPF-Cookie')[0] ?? '') === 'spc=B') {
                return Http::response('<html></html>', 500);
            }

            return Http::response(['code' => 0, 'msg' => 'success', 'data' => [
                'total_count' => 1, 'page_size' => 100, 'list' => [$this->foodCheckout('CA', 'alice123----')],
            ]]);
        });

        $result = $this->foodService()->runAll(persist: true, creditWallet: true);

        $this->assertSame(1, $result->inserted);
        $this->assertSame(1, $result->errors);
        $this->assertStringContainsString('ID B', implode(' ', $result->errorsDetail));
        $this->assertSame(1, $this->credits());
    }

    public function test_shopeefood_throws_when_every_source_fails(): void
    {
        $this->account('ID A', '11111', ['sync_cookie' => 'spc=A']);
        Http::fake(['*' => Http::response('<html></html>', 500)]);

        $this->expectException(ShopeeFoodException::class);

        $this->foodService()->runAll(persist: true, creditWallet: true);
    }

    // ─── Gắn nhãn đơn cũ ─────────────────────────────────────────

    private function legacyOrder(string $platform, string $orderId, ?int $accountId = null): AffiliateOrderItem
    {
        return AffiliateOrderItem::create([
            'order_id' => $orderId, 'order_status' => 'Hoàn thành', 'checkout_id' => 'C-'.$orderId,
            'ordered_at' => '2026-10-06 10:00:00', 'shop_name' => '', 'shop_id' => 0, 'item_id' => 1, 'item_name' => 'x',
            'model_id' => 0, 'item_price' => 100000, 'quantity' => 1, 'order_amount' => 100000, 'refund_amount' => 0,
            'commission_type' => '', 'shopee_commission_rate' => 0, 'seller_commission_rate' => 0, 'shopee_commission' => 0,
            'xtra_commission' => 0, 'order_commission_shopee' => 0, 'order_commission_seller' => 0, 'mcn_management_fee' => 0,
            'agreed_commission_rate' => 0, 'import_batch' => 'T1', 'source_file' => 't', 'first_imported_at' => now(), 'total_product_commission' => 10000, 'total_order_commission' => 10000,
            'net_commission' => 10000, 'affiliate_status' => 'Hoàn thành', 'platform' => $platform,
            'user_id' => $this->alice->id, 'username' => 'alice123', 'cashback_rate' => 50, 'cashback_amount' => 5000,
            'affiliate_account_id' => $accountId,
        ]);
    }

    public function test_backfill_previews_by_default_and_changes_nothing(): void
    {
        Setting::set('affiliate.direct.shopee_affiliate_id', '11111');
        $this->account('ID chính', '11111');
        $order = $this->legacyOrder('Shopee', 'OLD-1');

        $this->artisan('affiliate:backfill-order-accounts')->assertSuccessful();

        $this->assertNull($order->fresh()->affiliate_account_id);
    }

    public function test_backfill_apply_labels_only_empty_rows_and_leaves_money_and_timestamps_alone(): void
    {
        Setting::set('affiliate.direct.shopee_affiliate_id', '11111');
        $main = $this->account('ID chính', '11111');
        $other = $this->account('ID phụ', '22222');

        $old = $this->legacyOrder('Shopee', 'OLD-1');
        $food = $this->legacyOrder('ShopeeFood', 'OLD-2');
        $labeled = $this->legacyOrder('Shopee', 'OLD-3', $other->id);
        $tiktok = $this->legacyOrder('TikTok', 'OLD-4');
        $before = $old->fresh()->only(['cashback_amount', 'affiliate_status', 'total_product_commission', 'updated_at']);

        $this->artisan('affiliate:backfill-order-accounts', ['--apply' => true])->assertSuccessful();

        $this->assertSame($main->id, $old->fresh()->affiliate_account_id);
        $this->assertSame($main->id, $food->fresh()->affiliate_account_id);
        // Nhãn có sẵn giữ nguyên; sàn khác (TikTok) không bị đụng.
        $this->assertSame($other->id, $labeled->fresh()->affiliate_account_id);
        $this->assertNull($tiktok->fresh()->affiliate_account_id);

        $after = $old->fresh();
        $this->assertEquals($before['cashback_amount'], $after->cashback_amount);
        $this->assertSame($before['affiliate_status'], $after->affiliate_status);
        $this->assertEquals($before['total_product_commission'], $after->total_product_commission);
        $this->assertSame((string) $before['updated_at'], (string) $after->updated_at);
        $this->assertSame(0, $this->credits());

        // Chạy lại an toàn.
        $this->artisan('affiliate:backfill-order-accounts', ['--apply' => true])->assertSuccessful();
        $this->assertSame($main->id, $old->fresh()->affiliate_account_id);
    }

    public function test_backfill_refuses_when_no_account_matches_the_system_id(): void
    {
        Setting::set('affiliate.direct.shopee_affiliate_id', '99999');
        $this->account('ID khác', '11111');
        $order = $this->legacyOrder('Shopee', 'OLD-1');

        $this->artisan('affiliate:backfill-order-accounts', ['--apply' => true])->assertFailed();

        $this->assertNull($order->fresh()->affiliate_account_id);
    }

    // ─── Trang quản trị ──────────────────────────────────────────

    public function test_order_sync_page_shows_per_id_stats_and_an_affiliate_id_column(): void
    {
        $a = $this->account('ID Alpha', '11111', ['sync_api_key' => 'KEY-A']);
        $b = $this->account('ID Beta', '22222', ['sync_api_key' => 'KEY-B']);
        $this->stubShopee([
            'KEY-A' => [$this->shopeeRow('ORD-A', 'alice123')],
            'KEY-B' => [$this->shopeeRow('ORD-B', 'bob456', ['item_url' => 'https://addlivetag.com/product/?item_id=444555666'])],
        ]);
        app(ShopeeApiSyncService::class)->runAll();
        // Một đơn cũ chưa phân loại.
        AffiliateOrderItem::where('order_id', 'ORD-B')->update(['affiliate_account_id' => null]);

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        Role::findOrCreate('Admin', 'web');
        $admin = User::factory()->create();
        $admin->assignRole('Admin');

        $html = $this->actingAs($admin)->get(route('admin.tiktok-order-sync.index', ['month' => 10, 'year' => 2026]))
            ->assertOk()->getContent();

        // Thống kê riêng theo ID ở bảng đếm đơn và bảng hoa hồng tháng.
        $this->assertStringContainsString('daily-orders-shopee-account-'.$a->id, $html);
        $this->assertStringContainsString('daily-orders-shopee-account-'.$b->id, $html);
        $this->assertStringNotContainsString('daily-orders-shopee-account-none', $html);
        $this->assertStringNotContainsString('Chưa phân loại', $html);
        $this->assertStringContainsString('commission-Shopee-account-'.$a->id, $html);
        $this->assertStringContainsString('ID Alpha', $html);
        $this->assertStringContainsString('ID Beta', $html);
        $this->assertStringContainsString('daily-orders-shopeefood-account-'.$a->id, $html);

        // Cột Affiliate ID ở đơn gần đây, và nguồn lấy đơn ở thẻ trạng thái.
        $this->assertStringContainsString('data-testid="order-affiliate-account"', $html);
        $this->assertStringContainsString('data-testid="shopee-sync-sources"', $html);
        // Không bao giờ lộ API key.
        $this->assertStringNotContainsString('KEY-A', $html);
        $this->assertStringNotContainsString('KEY-B', $html);
    }

    public function test_per_id_stats_add_up_to_the_platform_totals(): void
    {
        $a = $this->account('ID A', '11111', ['sync_api_key' => 'KEY-A']);
        $b = $this->account('ID B', '22222', ['sync_api_key' => 'KEY-B']);
        $this->stubShopee([
            'KEY-A' => [$this->shopeeRow('ORD-A', 'alice123'), $this->shopeeRow('ORD-A2', 'alice123', ['checkout_id' => 'CO-2'])],
            'KEY-B' => [$this->shopeeRow('ORD-B', 'bob456', ['item_url' => 'https://addlivetag.com/product/?item_id=444555666'])],
        ]);
        app(ShopeeApiSyncService::class)->runAll();

        $stats = app(\App\Services\Affiliate\OrderSyncAccountStats::class)->build(
            now(), \Carbon\Carbon::parse('2026-10-01'), \Carbon\Carbon::parse('2026-11-01'),
        );

        $byId = collect($stats['Shopee'])->keyBy('id');

        $this->assertSame(2, $byId[$a->id]['stats']['total']);
        $this->assertSame(1, $byId[$b->id]['stats']['total']);
        $this->assertSame(3, array_sum(array_column(array_column($stats['Shopee'], 'stats'), 'total')));
        $this->assertSame(2, (int) $byId[$a->id]['finance']->total_orders);
        $this->assertSame(1, (int) $byId[$b->id]['finance']->total_orders);
        $this->assertEquals(
            AffiliateOrderItem::where('platform', 'Shopee')->sum('cashback_amount'),
            $byId[$a->id]['finance']->total_cashback + $byId[$b->id]['finance']->total_cashback,
        );
    }
}
