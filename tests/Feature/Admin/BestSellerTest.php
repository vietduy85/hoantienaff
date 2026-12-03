<?php

namespace Tests\Feature\Admin;

use App\Models\AffiliateOrderItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class BestSellerTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        foreach (['Admin', 'Operator'] as $role) {
            Role::create(['name' => $role]);
        }
        $this->admin = User::factory()->create();
        $this->admin->assignRole('Admin');
        Carbon::setTestNow('2026-12-03 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function order(?int $user, string $order, int $item, string $cat, float $amount, string $status = 'Hoàn thành', string $at = '2026-12-01 10:00:00', string $name = 'SP'): void
    {
        AffiliateOrderItem::factory()->create([
            'platform' => 'Shopee', 'user_id' => $user, 'order_id' => $order, 'item_id' => $item, 'shop_id' => 9,
            'item_name' => $name.' '.$item, 'category_l1' => $cat, 'order_amount' => $amount, 'order_status' => $status, 'ordered_at' => $at,
        ]);
    }

    public function test_only_admin_can_open(): void
    {
        $op = User::factory()->create();
        $op->assignRole('Operator');
        $this->actingAs($op)->get(route('admin.best-sellers.index'))->assertForbidden();
        $this->actingAs(User::factory()->create())->get(route('admin.best-sellers.index'))->assertForbidden();
        $this->actingAs($this->admin)->get(route('admin.best-sellers.index'))->assertOk()->assertSee('Không có sản phẩm nào');
    }

    public function test_ranks_top_products_per_category_with_avg_orders_buyers_and_image(): void
    {
        [$u1, $u2] = [User::factory()->create()->id, User::factory()->create()->id];

        $this->order($u1, 'O1', 100, 'Sắc Đẹp', 200000);
        $this->order($u1, 'O2', 100, 'Sắc Đẹp', 100000);
        $this->order($u2, 'O3', 100, 'Sắc Đẹp', 300000);
        $this->order($u2, 'O4', 101, 'Sắc Đẹp', 50000);
        $this->order($u1, 'O5', 101, 'Sắc Đẹp', 50000, AffiliateOrderItem::STATUS_CANCELLED); // huỷ: bỏ
        $this->order(null, 'O6', 101, 'Sắc Đẹp', 50000);                                      // không gắn khách: bỏ
        $this->order($u1, 'O7', 101, 'Sắc Đẹp', 50000, 'Hoàn thành', '2026-08-01 10:00:00');  // ngoài 30 ngày
        $this->order($u1, 'O8', 200, 'Mẹ & Bé', 80000);
        foreach (range(1, 11) as $i) {
            $this->order($u2, 'M'.$i, 300 + $i, 'Mẹ & Bé', 10000);
        }
        DB::table('link_requests')->insert(['user_id' => $u1, 'item_id' => '100', 'original_url' => 'x', 'platform' => 'shopee', 'product_image' => 'https://cf.shopee.vn/file/abc', 'created_at' => now(), 'updated_at' => now()]);

        $res = $this->actingAs($this->admin)->get(route('admin.best-sellers.index'))->assertOk();
        $cats = $res->viewData('categories');

        $this->assertSame(['Mẹ & Bé', 'Sắc Đẹp'], $cats->pluck('name')->all());
        $this->assertCount(10, $cats[0]['products']);
        $beauty = $cats[1]['products'];
        $this->assertSame([100, 101], $beauty->pluck('item_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(3, (int) $beauty[0]->orders);
        $this->assertSame(2, (int) $beauty[0]->buyers);
        $this->assertEqualsWithDelta(200000, $beauty[0]->avg, 0.01);
        $this->assertSame('https://cf.shopee.vn/file/abc', $beauty[0]->image);
        $this->assertSame('https://shopee.vn/product/9/100', $beauty[0]->url);
        $this->assertSame(1, (int) $beauty[1]->orders);

        $res->assertSee('https://cf.shopee.vn/file/abc', false)->assertSee('200.000 đ');

        $all = $this->actingAs($this->admin)->get(route('admin.best-sellers.index', ['range' => 'all']))->viewData('categories');
        $this->assertSame(2, (int) $all->firstWhere('name', 'Sắc Đẹp')['products'][1]->orders);
    }

    public function test_top_orders_and_top_buyers_across_all_categories(): void
    {
        $users = User::factory()->count(3)->create()->pluck('id');

        // 101: 3 đơn của 1 người; 102: 2 đơn của 2 người; 103: 1 đơn. Khác ngành nhau.
        foreach (['A1', 'A2', 'A3'] as $o) {
            $this->order($users[0], $o, 101, 'Sắc Đẹp', 1000);
        }
        $this->order($users[1], 'B1', 102, 'Mẹ & Bé', 1000);
        $this->order($users[2], 'B2', 102, 'Mẹ & Bé', 1000);
        $this->order($users[0], 'C1', 103, '', 1000);
        foreach (range(1, 25) as $i) {
            $this->order($users[0], 'Z'.$i, 500 + $i, 'Khác', 10);
        }

        $res = $this->actingAs($this->admin)->get(route('admin.best-sellers.index', ['view' => 'orders']))->assertOk();
        $top = $res->viewData('top');
        $this->assertCount(20, $top);
        $this->assertSame([101, 102], $top->take(2)->pluck('item_id')->map(fn ($v) => (int) $v)->all());
        $res->assertSee('tất cả các ngành')->assertSee('Sắc Đẹp')->assertSee('aria-selected="true" data-testid="best-seller-view-orders"', false);

        $top = $this->actingAs($this->admin)->get(route('admin.best-sellers.index', ['view' => 'buyers']))->viewData('top');
        $this->assertSame([102, 101], $top->take(2)->pluck('item_id')->map(fn ($v) => (int) $v)->all());

        // Tìm kiếm vẫn áp dụng cho bảng chung; ngành trống hiện "Chưa phân ngành".
        $this->order($users[0], 'D1', 104, '', 1000, name: 'Ốp lưng');
        $this->actingAs($this->admin)->get(route('admin.best-sellers.index', ['view' => 'buyers', 'q' => 'Ốp']))
            ->assertSee('Chưa phân ngành')->assertSee('name="view" value="buyers"', false);
    }

    public function test_search_filters_by_name_or_category(): void
    {
        $u = User::factory()->create()->id;
        $this->order($u, 'A', 1, 'Sắc Đẹp', 1000, name: 'Son môi');
        $this->order($u, 'B', 2, 'Mẹ & Bé', 1000, name: 'Bỉm');

        $cats = $this->actingAs($this->admin)->get(route('admin.best-sellers.index', ['q' => 'son']))->viewData('categories');
        $this->assertSame(['Sắc Đẹp'], $cats->pluck('name')->all());

        $cats = $this->actingAs($this->admin)->get(route('admin.best-sellers.index', ['q' => 'mẹ']))->viewData('categories');
        $this->assertSame([2], $cats->pluck('products')->flatten(1)->pluck('item_id')->map(fn ($v) => (int) $v)->all());

        $this->actingAs($this->admin)->get(route('admin.best-sellers.index', ['q' => 'không có']))->assertSee('Không có sản phẩm nào');
    }

    public function test_menu_shows_best_seller_only_for_admin(): void
    {
        $this->actingAs($this->admin)->get(route('dashboard'))->assertSee(route('admin.best-sellers.index'), false);
        $op = User::factory()->create();
        $op->assignRole('Operator');
        $this->actingAs($op)->get(route('dashboard'))->assertDontSee(route('admin.best-sellers.index'), false);
    }
}
