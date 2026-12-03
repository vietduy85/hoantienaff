<?php

namespace Tests\Feature\Admin;

use App\Models\AffiliateOrderItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\StubsAddLiveTagApi;
use Tests\TestCase;

/**
 * Trang Admin → Đồng bộ đơn: số đơn theo ngày/tháng và tổng/hoàn thành/đã hủy được gộp thành
 * 1–2 truy vấn (trước là 32 truy vấn). Test này đối chiếu với CÁCH ĐẾM CŨ (mỗi sàn × mỗi khung
 * một câu) trên dữ liệu có bẫy: ranh giới ngày/tháng, nhiều dòng cùng đơn, cùng mã đơn khác sàn,
 * ordered_at NULL, đơn ngoài mọi khung, trạng thái khác.
 */
class OrderSyncCountsTest extends TestCase
{
    use RefreshDatabase;
    use StubsAddLiveTagApi;

    private const PLATFORMS = ['tiktok' => 'TikTok', 'lazada' => 'Lazada', 'shopeefood' => 'ShopeeFood', 'shopee' => 'Shopee'];

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->stubAddLiveTagApi();
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        Role::create(['name' => 'Admin']);
        $this->admin = User::factory()->create(['username' => 'admin']);
        $this->admin->assignRole('Admin');
    }

    private function item(string $platform, string $orderId, ?string $orderedAt, string $status = 'Chờ xử lý'): void
    {
        AffiliateOrderItem::factory()->create([
            'platform' => $platform,
            'order_id' => $orderId,
            'ordered_at' => $orderedAt,
            'affiliate_status' => $status,
            'user_id' => $this->admin->id,
        ]);
    }

    private function seedTrickyOrders(): void
    {
        // Hôm nay 01/12/2026 ⇒ hôm qua 30/11, hôm kia 29/11; tháng này 12, tháng trước 11.
        $this->item('Shopee', 'SP-1', '2026-12-01 00:00:00', 'Hoàn thành');   // đúng mốc đầu hôm nay
        $this->item('Shopee', 'SP-1', '2026-12-01 00:05:00', 'Hoàn thành');   // dòng thứ 2 cùng đơn
        $this->item('Shopee', 'SP-2', '2026-11-30 23:59:59', 'Đã hủy');       // cuối hôm qua
        $this->item('Shopee', 'SP-3', '2026-11-29 00:00:00');                 // đầu hôm kia
        $this->item('Shopee', 'SP-4', '2026-11-28 23:59:59');                 // trước hôm kia, vẫn tháng trước
        $this->item('Shopee', 'SP-5', '2026-11-01 00:00:00', 'Hoàn thành');   // đầu tháng trước
        $this->item('Shopee', 'SP-6', '2026-10-31 23:59:59');                 // ngoài mọi khung
        $this->item('Shopee', 'SP-7', null, 'Đã hủy');                        // không có ngày
        $this->item('TikTok', 'SP-1', '2026-12-01 08:00:00');                 // cùng mã đơn, sàn khác
        $this->item('TikTok', 'TT-1', '2026-11-30 10:00:00', 'Hoàn thành');
        $this->item('TikTok', 'TT-1', '2026-11-30 10:00:00', 'Đã hủy');
        $this->item('Lazada', 'LZ-1', '2026-11-15 12:00:00', 'Đã hủy');
        $this->item('Lazada', 'LZ-2', '2026-12-02 00:00:00');                 // ngày mai: ngoài khung hôm nay
        $this->item('ShopeeFood', 'SF-1', '2026-11-29 09:00:00');
        $this->item('ShopeeFood', 'SF-2', '2026-11-29 18:00:00', 'Hoàn thành');
        $this->item('AccessTrade', 'AT-1', '2026-12-01 09:00:00', 'Hoàn thành'); // sàn khác, không đếm
    }

    /** Cách đếm CŨ: mỗi sàn × khung một truy vấn. */
    private function legacyCount(string $platform, string $start, string $end): int
    {
        return (int) AffiliateOrderItem::query()
            ->where('platform', $platform)
            ->whereNotNull('ordered_at')
            ->where('ordered_at', '>=', $start)
            ->where('ordered_at', '<', $end)
            ->distinct()
            ->count(DB::raw('order_id'));
    }

    public function test_daily_monthly_and_status_counts_match_legacy_per_query_counting(): void
    {
        $this->travelTo(Carbon::parse('2026-12-01 09:30:00', 'Asia/Ho_Chi_Minh'));
        $this->seedTrickyOrders();

        $response = $this->actingAs($this->admin)
            ->get(route('admin.tiktok-order-sync.index'))
            ->assertOk();

        $daily = $response->viewData('dailyOrders');
        $monthly = $response->viewData('monthlyOrders');
        $stats = $response->viewData('stats');

        foreach (self::PLATFORMS as $key => $platform) {
            $t = $this->legacyCount($platform, '2026-12-01 00:00:00', '2026-12-02 00:00:00');
            $y = $this->legacyCount($platform, '2026-11-30 00:00:00', '2026-12-01 00:00:00');
            $b = $this->legacyCount($platform, '2026-11-29 00:00:00', '2026-11-30 00:00:00');
            $this->assertSame([
                'today' => $t,
                'yesterday' => $y,
                'day_before' => $b,
                'diff' => $b === 0 ? null : $y - $b,
                'pct' => $b === 0 ? null : round((($y - $b) / $b) * 100, 1),
            ], $daily[$key], "daily {$platform}");

            $this->assertSame($this->legacyCount($platform, '2026-12-01 00:00:00', '2027-01-01 00:00:00'), $monthly[$key]['this_month'], "this_month {$platform}");
            $this->assertSame($this->legacyCount($platform, '2026-11-01 00:00:00', '2026-12-01 00:00:00'), $monthly[$key]['last_month'], "last_month {$platform}");

            $this->assertSame([
                'total' => AffiliateOrderItem::where('platform', $platform)->count(),
                'settled' => AffiliateOrderItem::where('platform', $platform)->where('affiliate_status', 'Hoàn thành')->count(),
                'refunded' => AffiliateOrderItem::where('platform', $platform)->where('affiliate_status', 'Đã hủy')->count(),
            ], $stats[$key], "stats {$platform}");
        }

        // Số cụ thể (để chắc phép đối chiếu không cùng sai):
        $this->assertSame(['today' => 1, 'yesterday' => 1, 'day_before' => 1, 'diff' => 0, 'pct' => 0.0], $daily['shopee']);
        $this->assertSame(['this_month' => 1, 'last_month' => 4], array_intersect_key($monthly['shopee'], ['this_month' => 0, 'last_month' => 0]));
        $this->assertSame(['total' => 8, 'settled' => 3, 'refunded' => 2], $stats['shopee']);
        $this->assertSame(['today' => 1, 'yesterday' => 1, 'day_before' => 0, 'diff' => null, 'pct' => null], $daily['tiktok']);
        $this->assertSame(['total' => 3, 'settled' => 1, 'refunded' => 1], $stats['tiktok']);
        $this->assertSame(['today' => 0, 'yesterday' => 0, 'day_before' => 2, 'diff' => -2, 'pct' => -100.0], $daily['shopeefood']);
        $this->assertSame(1, $monthly['lazada']['this_month']); // LZ-2 ngày mai vẫn thuộc tháng 12
        $this->assertSame(1, $monthly['lazada']['last_month']);
        $this->assertSame(0, $daily['lazada']['today']);
    }

    public function test_counts_are_zero_and_page_renders_without_orders(): void
    {
        $this->travelTo(Carbon::parse('2026-12-01 09:30:00', 'Asia/Ho_Chi_Minh'));

        $response = $this->actingAs($this->admin)
            ->get(route('admin.tiktok-order-sync.index'))
            ->assertOk();

        foreach (array_keys(self::PLATFORMS) as $key) {
            $this->assertSame(['today' => 0, 'yesterday' => 0, 'day_before' => 0, 'diff' => null, 'pct' => null], $response->viewData('dailyOrders')[$key]);
            $this->assertSame(['this_month' => 0, 'last_month' => 0, 'diff' => null, 'pct' => null], $response->viewData('monthlyOrders')[$key]);
            $this->assertSame(['total' => 0, 'settled' => 0, 'refunded' => 0], $response->viewData('stats')[$key]);
        }
    }

    public function test_page_issues_far_fewer_queries_than_before(): void
    {
        $this->travelTo(Carbon::parse('2026-12-01 09:30:00', 'Asia/Ho_Chi_Minh'));
        $this->seedTrickyOrders();

        $countQueries = 0;
        DB::listen(function ($q) use (&$countQueries): void {
            if (str_contains($q->sql, 'affiliate_order_items') && preg_match('/count\(|sum\(case when platform/i', $q->sql)
                && ! str_contains($q->sql, 'affiliate_account_id') && ! str_contains($q->sql, 'ROW_NUMBER')) {
                $countQueries++;
            }
        });

        $this->actingAs($this->admin)->get(route('admin.tiktok-order-sync.index'))->assertOk();

        // Trước: 20 câu đếm theo khung + 12 câu tổng/hoàn thành/đã hủy = 32. Giờ: 1 + 1.
        $this->assertLessThanOrEqual(4, $countQueries, "So cau dem: {$countQueries}");
    }
}
