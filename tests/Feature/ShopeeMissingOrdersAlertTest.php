<?php

namespace Tests\Feature;

use App\Models\AffiliateOrderItem;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\AddLiveTag\ShopeeApiSyncService;
use App\Services\AddLiveTag\ShopeeMissingOrdersAlert;
use App\Services\Push\WebPushSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Mockery;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ShopeeMissingOrdersAlertTest extends TestCase
{
    use RefreshDatabase;

    private function at(string $time): void
    {
        $this->travelTo(Carbon::parse($time, 'Asia/Ho_Chi_Minh'));
    }

    private function shopeeOrder(string $orderedAt): void
    {
        AffiliateOrderItem::factory()->create([
            'platform' => 'Shopee',
            'order_id' => 'SP-'.uniqid(),
            'ordered_at' => $orderedAt,
        ]);
    }

    public function test_missing_only_after_noon_and_when_yesterday_has_no_orders(): void
    {
        $alert = app(ShopeeMissingOrdersAlert::class);

        $this->at('2026-11-02 11:59:00');
        $this->assertNull($alert->missingDate());

        $this->at('2026-11-02 12:00:00');
        $this->assertSame('2026-11-01', $alert->missingDate()?->format('Y-m-d'));

        $this->shopeeOrder('2026-11-01 22:48:00');
        $this->assertNull($alert->missingDate());
    }

    public function test_orders_of_other_platforms_or_days_do_not_count(): void
    {
        $this->at('2026-11-02 13:00:00');
        $this->shopeeOrder('2026-10-31 23:59:00');
        AffiliateOrderItem::factory()->create(['platform' => 'Lazada', 'order_id' => 'LZ-1', 'ordered_at' => '2026-11-01 10:00:00']);

        $this->assertNotNull(app(ShopeeMissingOrdersAlert::class)->missingDate());
    }

    public function test_push_is_sent_to_admin_devices_once_per_day(): void
    {
        $this->at('2026-11-02 13:00:00');
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        Permission::create(['name' => 'withdrawals.view']);
        $admin = User::factory()->create();
        $admin->givePermissionTo('withdrawals.view');
        PushSubscription::create([
            'user_id' => $admin->id,
            'endpoint' => 'https://push.example/1',
            'endpoint_hash' => hash('sha256', 'https://push.example/1'),
            'public_key' => 'k',
            'auth_token' => 'a',
        ]);

        $push = Mockery::mock(WebPushSender::class);
        $push->shouldReceive('send')->once()->withArgs(fn ($subs, $title, $body, $url) => $subs->count() === 1
            && str_contains($title, '01/11') && str_contains($url, 'order-sync'))->andReturn(1);
        $this->app->instance(WebPushSender::class, $push);

        $alert = app(ShopeeMissingOrdersAlert::class);
        $this->assertTrue($alert->notifyIfMissing());
        $this->assertFalse($alert->notifyIfMissing());
    }

    public function test_hourly_check_skips_api_when_orders_already_arrived(): void
    {
        $this->at('2026-11-02 14:00:00');
        $this->shopeeOrder('2026-11-01 09:00:00');

        $sync = Mockery::mock(ShopeeApiSyncService::class);
        $sync->shouldNotReceive('run');
        $this->app->instance(ShopeeApiSyncService::class, $sync);

        $this->artisan('affiliate:sync-all', ['--shopee-only' => true, '--if-shopee-missing' => true])
            ->expectsOutputToContain('không cần đồng bộ lại')
            ->assertSuccessful();
    }

    public function test_admin_order_sync_page_shows_banner_when_missing(): void
    {
        $this->at('2026-11-02 13:00:00');
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        Role::create(['name' => 'Admin']);
        $admin = User::factory()->create();
        $admin->assignRole('Admin');

        $this->actingAs($admin)->get(route('admin.tiktok-order-sync.index'))
            ->assertOk()
            ->assertSee('data-testid="shopee-missing-alert"', false)
            ->assertSee('Shopee chưa có đơn ngày 01/11');

        $this->shopeeOrder('2026-11-01 09:00:00');
        $this->actingAs($admin)->get(route('admin.tiktok-order-sync.index'))
            ->assertDontSee('data-testid="shopee-missing-alert"', false);
    }
}
