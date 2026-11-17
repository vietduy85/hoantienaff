<?php

namespace Tests\Feature;

use App\Models\AffiliateOrderItem;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\AddLiveTag\ShopeeApiSyncService;
use App\Services\AddLiveTag\ShopeeInvalidCommissionAlert;
use App\Services\Push\WebPushSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Mockery;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\StubsAddLiveTagApi;
use Tests\TestCase;

/**
 * AddLiveTag trả status_code=cancelled cho cả "đơn bị hủy" lẫn "đơn vẫn giao nhưng Shopee hủy
 * hoa hồng". commission_status tách hai trường hợp: "Không hợp lệ" = hủy đơn thật; còn lại
 * ("Chưa chốt", "Chờ trả hoa hồng") = hoa hồng không hợp lệ ⇒ hiển thị "Không hợp lệ" và báo admin.
 */
class ShopeeInvalidCommissionTest extends TestCase
{
    use RefreshDatabase;
    use StubsAddLiveTagApi;

    private User $buyer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-11-04 10:00:00', 'Asia/Ho_Chi_Minh'));
        $this->buyer = User::factory()->create(['username' => 'buyer01']);
    }

    private function apiRow(string $orderSn, string $statusCode, string $commissionStatus, int $orderValue = 371478): array
    {
        return [
            'order_sn' => $orderSn,
            'item_url' => 'https://addlivetag.com/product/?item_id=28429406926',
            'item_name' => 'Bộ quần áo trẻ em',
            'status_code' => $statusCode,
            'commission_status' => $commissionStatus,
            'price' => 232174,
            'qty' => 2,
            'order_value' => $orderValue,
            'commission' => 0,
            'sub_id1' => 'buyer01',
            'purchase_time' => Carbon::parse('2026-11-02 23:28:42')->timestamp,
            'complete_time' => 0,
        ];
    }

    private function adminWithDevice(): User
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        Permission::create(['name' => 'withdrawals.view']);
        Role::create(['name' => 'Admin']);
        $admin = User::factory()->create();
        $admin->assignRole('Admin');
        $admin->givePermissionTo('withdrawals.view');
        PushSubscription::create([
            'user_id' => $admin->id,
            'endpoint' => 'https://push.example/1',
            'endpoint_hash' => hash('sha256', 'https://push.example/1'),
            'public_key' => 'k',
            'auth_token' => 'a',
        ]);

        return $admin;
    }

    public function test_commission_invalid_rule(): void
    {
        $this->assertTrue(AffiliateOrderItem::commissionInvalid('Đã hủy', 'Chưa chốt'));
        $this->assertTrue(AffiliateOrderItem::commissionInvalid('Đã hủy', 'Chờ trả hoa hồng'));
        $this->assertFalse(AffiliateOrderItem::commissionInvalid('Đã hủy', 'Không hợp lệ'));
        $this->assertFalse(AffiliateOrderItem::commissionInvalid('Đã hủy', null));
        $this->assertFalse(AffiliateOrderItem::commissionInvalid('Hoàn thành', 'Chờ trả hoa hồng'));
    }

    public function test_sync_stores_commission_status_and_alerts_admin_once(): void
    {
        $admin = $this->adminWithDevice();

        $push = Mockery::mock(WebPushSender::class);
        $push->shouldReceive('send')->once()->withArgs(fn ($subs, $title, $body, $url) => $subs->count() === 1
            && str_contains($title, '1 đơn Shopee không hợp lệ')
            && str_contains($body, 'SP-INVALID')
            && str_contains($url, 'order-sync'))->andReturn(1);
        $this->app->instance(WebPushSender::class, $push);

        $this->stubAddLiveTagApi([
            $this->apiRow('SP-INVALID', 'cancelled', 'Chưa chốt'),
            $this->apiRow('SP-CANCELLED', 'cancelled', 'Không hợp lệ', 0),
        ]);

        $result = app(ShopeeApiSyncService::class)->run();
        $this->assertTrue($result['success']);
        $this->assertSame(1, $result['commission_invalid']);

        $invalid = AffiliateOrderItem::where('order_id', 'SP-INVALID')->firstOrFail();
        $this->assertSame('Đã hủy', $invalid->affiliate_status);
        $this->assertSame('Chưa chốt', $invalid->commission_status);
        $this->assertSame('Không hợp lệ', $invalid->displayStatus());

        $cancelled = AffiliateOrderItem::where('order_id', 'SP-CANCELLED')->firstOrFail();
        $this->assertSame('Đã hủy', $cancelled->displayStatus());

        // Lần đồng bộ sau: DB đã ghi nhận ⇒ không báo lại (Mockery once()).
        $again = app(ShopeeApiSyncService::class)->run();
        $this->assertSame(0, $again['commission_invalid']);

        $this->actingAs($admin)->get(route('admin.tiktok-order-sync.index'))
            ->assertOk()
            ->assertSee('data-testid="shopee-invalid-commission-alert"', false)
            ->assertSee('1 đơn Shopee không hợp lệ')
            ->assertSee('SP-INVALID');
    }

    public function test_existing_row_gets_commission_status_without_counting_as_update(): void
    {
        $this->stubAddLiveTagApi([$this->apiRow('SP-OLD', 'cancelled', 'Chờ trả hoa hồng')]);
        app(ShopeeApiSyncService::class)->run();

        // Giả lập dòng cũ (trước khi có cột): xóa commission_status, rồi đồng bộ lại.
        AffiliateOrderItem::where('order_id', 'SP-OLD')->update(['commission_status' => null]);

        $result = app(ShopeeApiSyncService::class)->run();

        $this->assertSame(0, $result['plan_update']);
        $this->assertSame(0, $result['plan_protected']);
        $this->assertSame('Chờ trả hoa hồng', AffiliateOrderItem::where('order_id', 'SP-OLD')->value('commission_status'));
    }

    public function test_dry_run_counts_but_does_not_alert(): void
    {
        $push = Mockery::mock(WebPushSender::class);
        $push->shouldNotReceive('send');
        $this->app->instance(WebPushSender::class, $push);

        $this->stubAddLiveTagApi([$this->apiRow('SP-DRY', 'cancelled', 'Chưa chốt')]);

        $result = app(ShopeeApiSyncService::class)->run(dryRun: true);

        $this->assertSame(1, $result['commission_invalid']);
        $this->assertSame(0, AffiliateOrderItem::count());
    }

    public function test_user_order_pages_show_invalid_label_and_filter(): void
    {
        $this->stubAddLiveTagApi([
            $this->apiRow('SP-INVALID', 'cancelled', 'Chưa chốt'),
            $this->apiRow('SP-CANCELLED', 'cancelled', 'Không hợp lệ', 0),
        ]);
        app(ShopeeApiSyncService::class)->run();

        $this->actingAs($this->buyer)->get(route('orders.index'))
            ->assertOk()
            ->assertSee('Không hợp lệ')
            ->assertSee('Đã hủy');

        $this->actingAs($this->buyer)->get(route('orders.index', ['status' => 'Không hợp lệ']))
            ->assertOk()
            ->assertSee('SP-INVALID')
            ->assertDontSee('SP-CANCELLED');

        $this->actingAs($this->buyer)->get(route('orders.index', ['status' => 'Đã hủy']))
            ->assertOk()
            ->assertSee('SP-CANCELLED')
            ->assertDontSee('SP-INVALID');

        $this->actingAs($this->buyer)->get(route('orders.show', 'SP-INVALID'))
            ->assertOk()
            ->assertSee('Không hợp lệ')
            ->assertSee('không tính hoa hồng cho đơn này');
    }

    public function test_screen_lists_only_invalid_orders_from_last_7_days(): void
    {
        foreach (['SP-IN' => '2026-10-28 08:00:00', 'SP-OUT' => '2026-10-27 20:00:00'] as $orderId => $orderedAt) {
            AffiliateOrderItem::factory()->create([
                'platform' => 'Shopee',
                'order_id' => $orderId,
                'affiliate_status' => AffiliateOrderItem::STATUS_CANCELLED,
                'commission_status' => 'Chưa chốt',
                'ordered_at' => $orderedAt,
            ]);
        }

        $orders = app(ShopeeInvalidCommissionAlert::class)->recent();

        $this->assertSame(['SP-IN'], $orders->pluck('order_id')->all());
    }
}
