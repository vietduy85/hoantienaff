<?php

namespace Tests\Feature;

use App\Models\UsageEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class UsageStatsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        foreach (['Admin', 'Operator', 'Member'] as $role) {
            Role::create(['name' => $role]);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function userWithRole(?string $role = null): User
    {
        $user = User::factory()->create();
        if ($role) {
            $user->assignRole($role);
        }

        return $user;
    }

    private function event(User $user, string $event, string $at): void
    {
        UsageEvent::create(['user_id' => $user->id, 'event' => $event, 'occurred_at' => $at]);
    }

    public function test_store_saves_known_events_and_ignores_unknown_ones(): void
    {
        Carbon::setTestNow('2026-11-13 10:00:00');
        $user = $this->userWithRole();

        $this->actingAs($user)
            ->postJson(route('usage-events.store'), ['events' => ['link_paste', 'buy_now_shopee', 'hack<script>', 'visit']])
            ->assertNoContent();

        $this->assertSame(
            ['buy_now_shopee', 'link_paste', 'visit'],
            UsageEvent::where('user_id', $user->id)->orderBy('event')->pluck('event')->all()
        );
        $this->assertSame('2026-11-13 10:00:00', UsageEvent::first()->occurred_at->toDateTimeString());
    }

    public function test_store_records_device_type_from_user_agent(): void
    {
        $user = $this->userWithRole();
        $agents = [
            'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148' => 'mobile',
            'Mozilla/5.0 (Linux; Android 14; SM-S918B) AppleWebKit/537.36 Chrome/120.0 Mobile Safari/537.36' => 'mobile',
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120.0 Safari/537.36' => 'pc',
            'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) AppleWebKit/605.1.15 Version/17.0 Safari/605.1.15' => 'pc',
        ];

        foreach ($agents as $agent => $expected) {
            UsageEvent::query()->delete();
            $this->actingAs($user)
                ->withHeader('User-Agent', $agent)
                ->postJson(route('usage-events.store'), ['events' => ['visit']])
                ->assertNoContent();
            $this->assertSame($expected, UsageEvent::first()->device, $agent);
        }

        $this->assertNull(\App\Support\UsageEvents::deviceFromUserAgent(''));
    }

    public function test_store_requires_login_and_limits_batch_size(): void
    {
        $this->postJson(route('usage-events.store'), ['events' => ['link_paste']])->assertUnauthorized();

        $this->actingAs($this->userWithRole())
            ->postJson(route('usage-events.store'), ['events' => array_fill(0, 51, 'link_paste')])
            ->assertUnprocessable();

        $this->assertSame(0, UsageEvent::count());
    }

    public function test_layout_prints_tracker_meta_only_for_logged_in_users_and_view_event_by_route(): void
    {
        $user = $this->userWithRole();

        $html = $this->actingAs($user)->get(route('wallet.index'))->assertOk()->getContent();
        $this->assertStringContainsString('name="usage-track" content="'.route('usage-events.store').'"', $html);
        $this->assertStringContainsString('<meta name="usage-view" content="wallet_view">', $html);
    }

    public function test_admin_and_operator_can_view_stats_but_members_cannot(): void
    {
        $this->actingAs($this->userWithRole('Admin'))->get(route('admin.usage-stats.index'))->assertOk();
        $this->actingAs($this->userWithRole('Operator'))->get(route('admin.usage-stats.index'))->assertOk();
        $this->actingAs($this->userWithRole('Member'))->get(route('admin.usage-stats.index'))->assertForbidden();
    }

    public function test_stats_count_visitors_and_clicks_per_event_within_the_selected_range(): void
    {
        Carbon::setTestNow('2026-11-13 10:00:00');
        $admin = $this->userWithRole('Admin');
        $a = $this->userWithRole();
        $b = $this->userWithRole();

        $this->event($a, 'visit', '2026-11-13 08:00:00');
        $this->event($a, 'link_paste', '2026-11-13 08:01:00');
        $this->event($a, 'link_paste', '2026-11-13 08:02:00');
        $this->event($b, 'link_paste', '2026-11-12 23:59:59');
        $this->event($b, 'buy_now_facebook', '2026-11-12 21:00:00');
        // Ngoài khoảng 7 ngày (07/11 → 13/11).
        $this->event($b, 'link_paste', '2026-11-06 23:59:59');

        $response = $this->actingAs($admin)->get(route('admin.usage-stats.index', ['range' => '7']))->assertOk();

        $response->assertViewHas('visitors', 2);
        $response->assertViewHas('clicks', 4);
        $groups = $response->viewData('groups');
        $paste = collect($groups['Tạo link'])->firstWhere('key', 'link_paste');
        $this->assertSame(['total' => 3, 'users' => 2], ['total' => $paste['total'], 'users' => $paste['users']]);
        $this->assertSame(1, collect($groups['Tạo link'])->firstWhere('key', 'buy_now_facebook')['total']);

        $daily = collect($response->viewData('daily'))->keyBy('day');
        $this->assertCount(7, $daily);
        $this->assertSame(['users' => 1, 'total' => 2], ['users' => $daily['2026-11-13']['users'], 'total' => $daily['2026-11-13']['total']]);
        $this->assertSame(['users' => 1, 'total' => 2], ['users' => $daily['2026-11-12']['users'], 'total' => $daily['2026-11-12']['total']]);

        $today = $this->actingAs($admin)->get(route('admin.usage-stats.index', ['range' => 'today']))->assertOk();
        $today->assertViewHas('visitors', 1);
        $today->assertViewHas('clicks', 2);
    }

    public function test_custom_range_inputs_show_vietnamese_dates_and_submit_iso_values(): void
    {
        $html = $this->actingAs($this->userWithRole('Admin'))
            ->get(route('admin.usage-stats.index', ['range' => 'custom', 'from' => '2026-11-01', 'to' => '2026-11-20']))
            ->assertOk()
            ->getContent();

        // Ô gõ hiện dd/mm/yyyy (không theo ngôn ngữ trình duyệt); ô ẩn gửi Y-m-d như ô date cũ.
        $this->assertStringContainsString('value="01/11/2026"', $html);
        $this->assertStringContainsString('value="20/11/2026"', $html);
        $this->assertMatchesRegularExpression('/type="hidden" name="from" value="2026-11-01"/', $html);
        $this->assertMatchesRegularExpression('/type="hidden" name="to" value="2026-11-20"/', $html);
    }

    public function test_install_app_tile_counts_people_who_clicked_install(): void
    {
        Carbon::setTestNow('2026-11-13 10:00:00');
        $admin = $this->userWithRole('Admin');
        $a = $this->userWithRole();
        $b = $this->userWithRole();

        $this->actingAs($a)
            ->postJson(route('usage-events.store'), ['events' => ['pwa_install_click']])
            ->assertNoContent();
        $this->event($a, 'pwa_install_click', '2026-11-13 08:05:00');
        $this->event($b, 'pwa_install_click', '2026-11-12 08:00:00');
        // Ngoài khoảng 7 ngày.
        $this->event($b, 'pwa_install_click', '2026-11-01 08:00:00');

        $response = $this->actingAs($admin)->get(route('admin.usage-stats.index', ['range' => '7']))->assertOk();
        $response->assertViewHas('installUsers', 2);
        $response->assertViewHas('installClicks', 3);
        $response->assertSee('data-testid="usage-install"', false);
        $response->assertSee('Bấm "Cài ứng dụng" (menu Avatar)');
    }

    public function test_install_app_tile_in_account_menu_is_tracked(): void
    {
        config(['pwa.enabled' => true]);

        $html = $this->actingAs($this->userWithRole())->get(route('wallet.index'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/data-testid="pwa-install-tile"[^>]*data-track="pwa_install_click"/', $html);
    }

    public function test_daily_breakdown_for_one_event_and_custom_range(): void
    {
        Carbon::setTestNow('2026-11-13 10:00:00');
        $admin = $this->userWithRole('Admin');
        $a = $this->userWithRole();

        $this->event($a, 'cc_ai_image', '2026-11-01 09:00:00');
        $this->event($a, 'cc_ai_image', '2026-11-01 09:05:00');
        $this->event($a, 'cc_tx_saved', '2026-11-01 09:06:00');

        $response = $this->actingAs($admin)->get(route('admin.usage-stats.index', [
            'range' => 'custom', 'from' => '2026-11-01', 'to' => '2026-11-02', 'event' => 'cc_ai_image',
        ]))->assertOk();

        $daily = collect($response->viewData('daily'))->keyBy('day');
        $this->assertSame(['2026-11-01', '2026-11-02'], $daily->keys()->all());
        $this->assertSame(2, $daily['2026-11-01']['total']);
        $this->assertSame(1, $daily['2026-11-01']['users']);
        $response->assertSee('Theo ngày: Nhập giao dịch bằng ảnh');
    }

    public function test_hourly_slots_count_links_buy_now_and_orders_per_three_hours(): void
    {
        Carbon::setTestNow('2026-11-13 10:00:00');
        $admin = $this->userWithRole('Admin');
        $a = $this->userWithRole();

        foreach (['2026-11-12 19:10:00', '2026-11-12 20:59:00', '2026-11-13 08:00:00', '2026-11-01 19:00:00'] as $at) {
            \Illuminate\Support\Facades\DB::table('link_requests')->insert([
                'user_id' => $a->id, 'original_url' => 'https://s.shopee.vn/x', 'platform' => 'shopee', 'created_at' => $at, 'updated_at' => $at,
            ]);
        }
        $this->event($a, 'buy_now_shopee', '2026-11-12 21:00:00');
        $this->event($a, 'buy_now_other', '2026-11-12 23:59:00');
        $this->event($a, 'link_paste', '2026-11-12 21:30:00');

        // Đơn A có 2 dòng sản phẩm = 1 đơn; đơn B cùng mã nhưng sàn khác = đơn riêng; đơn không gắn khách bị bỏ.
        $rows = [
            ['Shopee', 'A', 'i1', $a->id, '2026-11-12 19:30:00'],
            ['Shopee', 'A', 'i2', $a->id, '2026-11-12 19:30:00'],
            ['TikTok', 'A', 'i1', $a->id, '2026-11-12 20:00:00'],
            ['Shopee', 'C', 'i1', $a->id, '2026-11-13 01:00:00'],
            ['Shopee', 'D', 'i1', null, '2026-11-12 19:00:00'],
        ];
        foreach ($rows as [$platform, $order, $item, $user, $at]) {
            \App\Models\AffiliateOrderItem::factory()->create([
                'platform' => $platform, 'order_id' => $order, 'item_id' => $item, 'user_id' => $user, 'ordered_at' => $at,
            ]);
        }

        $response = $this->actingAs($admin)->get(route('admin.usage-stats.index', ['range' => '7']))->assertOk();
        $hourly = $response->viewData('hourly');

        $this->assertSame('18h–21h', $hourly['slots'][6]);
        $this->assertSame([0, 0, 1, 0, 0, 0, 2, 0], $hourly['metrics']['links']['values']);
        $this->assertSame([0, 0, 0, 0, 0, 0, 0, 2], $hourly['metrics']['buy']['values']);
        $this->assertSame([1, 0, 0, 0, 0, 0, 2, 0], $hourly['metrics']['orders']['values']);
        $this->assertSame(6, $hourly['metrics']['orders']['peak']);
        $response->assertSee('data-testid="usage-hourly-orders"', false)->assertSee('Theo khung giờ (mỗi 3 tiếng)');
    }

    public function test_prune_removes_events_older_than_sixty_days(): void
    {
        Carbon::setTestNow('2026-11-13 10:00:00');
        $a = $this->userWithRole();

        $this->event($a, 'visit', '2026-09-13 23:59:59');
        $this->event($a, 'visit', '2026-09-14 00:00:00');

        Artisan::call('model:prune', ['--model' => [UsageEvent::class]]);

        $this->assertSame(['2026-09-14 00:00:00'], UsageEvent::pluck('occurred_at')->map->toDateTimeString()->all());
    }
}
