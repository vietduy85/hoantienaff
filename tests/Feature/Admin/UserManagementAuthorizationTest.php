<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class UserManagementAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private User $member;
    private User $viewer;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();

        Permission::create(['name' => 'users.view']);

        Role::create(['name' => 'Admin']);
        Role::create(['name' => 'Member']);

        $this->member = User::factory()->create(['username' => 'member']);
        $this->member->assignRole('Member');

        $this->viewer = User::factory()->create(['username' => 'viewer']);
        $this->viewer->givePermissionTo('users.view');

        $this->admin = User::factory()->create(['username' => 'admin']);
        $this->admin->assignRole('Admin');
        $this->admin->givePermissionTo('users.view');

        $this->viewedUser = User::factory()->create(['username' => 'target']);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('admin.users.index'))
            ->assertRedirect(route('login'));

        $this->get(route('admin.users.show', $this->viewedUser))
            ->assertRedirect(route('login'));
    }

    public function test_member_without_permission_gets_403(): void
    {
        $this->actingAs($this->member)
            ->get(route('admin.users.index'))
            ->assertForbidden();

        $this->actingAs($this->member)
            ->get(route('admin.users.show', $this->viewedUser))
            ->assertForbidden();
    }

    public function test_viewer_with_permission_can_view(): void
    {
        $this->actingAs($this->viewer)
            ->get(route('admin.users.index'))
            ->assertOk();

        $this->actingAs($this->viewer)
            ->get(route('admin.users.show', $this->viewedUser))
            ->assertOk();
    }

    public function test_admin_can_view(): void
    {
        $this->actingAs($this->admin)
            ->get(route('admin.users.index'))
            ->assertOk();

        $this->actingAs($this->admin)
            ->get(route('admin.users.show', $this->viewedUser))
            ->assertOk();
    }

    public function test_index_shows_new_users_links_and_buy_now_clicks_per_period(): void
    {
        // Thứ Năm 19/11 15:00 ⇒ hôm qua cùng kỳ = 18/11 00:00–15:00; tuần từ thứ Hai 16/11.
        \Illuminate\Support\Carbon::setTestNow('2026-11-19 15:00:00');

        try {
            // Người dùng tạo ở setUp có created_at = 19/11 15:00 (bây giờ) ⇒ nằm ngoài [đầu ngày, bây giờ) — đẩy về tháng 9.
            User::query()->update(['created_at' => '2026-09-01 00:00:00']);
            $ann = User::factory()->create();
            $ann->forceFill(['created_at' => '2026-11-19 08:00:00'])->save();
            User::factory()->create()->forceFill(['created_at' => '2026-11-18 16:00:00'])->save(); // hôm qua SAU 15:00 ⇒ không so ngày
            User::factory()->create()->forceFill(['created_at' => '2026-10-10 10:00:00'])->save(); // tháng trước, cùng kỳ

            \App\Models\LinkRequest::create(['user_id' => $ann->id, 'original_url' => 'https://shopee.vn/x', 'platform' => 'Shopee', 'status' => 'completed'])
                ->forceFill(['created_at' => '2026-11-19 09:00:00'])->save();

            $ev = fn (string $e, string $at) => \App\Models\UsageEvent::create(['user_id' => $ann->id, 'event' => $e, 'occurred_at' => $at]);
            $ev('buy_now_shopee', '2026-11-19 10:00:00');
            $ev('buy_now_shopee', '2026-11-19 11:00:00');
            $ev('buy_now_shopee', '2026-11-18 10:00:00');
            $ev('buy_now_facebook', '2026-11-19 12:00:00');
            $ev('buy_now_other', '2026-11-19 12:00:00'); // không tính

            $response = $this->actingAs($this->admin)->get(route('admin.users.index'))
                ->assertOk()
                ->assertSee('Bấm Mua ngay – Link Facebook');
            $activity = $response->viewData('activity');
            $pick = fn (string $period) => array_map(fn ($m) => [$m['now'], $m['prev']], $activity[$period]['metrics']);

            $this->assertSame(['users' => [1, 0], 'links' => [1, 0], 'buy_shopee' => [2, 1], 'buy_facebook' => [1, 0]], $pick('day'));
            $this->assertSame(['users' => [2, 0], 'links' => [1, 0], 'buy_shopee' => [3, 0], 'buy_facebook' => [1, 0]], $pick('week'));
            $this->assertSame(['users' => [2, 1], 'links' => [1, 0], 'buy_shopee' => [3, 0], 'buy_facebook' => [1, 0]], $pick('month'));

            // Trang 2 không tính lại thống kê.
            $this->assertNull($this->actingAs($this->admin)->get(route('admin.users.index', ['page' => 2]))->viewData('activity'));
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }
    }

    public function test_index_totals_link_users_buyers_and_users_not_back_for_7_days(): void
    {
        \Illuminate\Support\Carbon::setTestNow('2026-11-25 10:00:00');

        try {
            User::query()->update(['created_at' => '2026-10-01 00:00:00']); // 4 người ở setUp: đều đăng ký > 7 ngày
            $newbie = User::factory()->create(['created_at' => '2026-11-22 00:00:00']); // < 7 ngày ⇒ không xét "quay lại"

            $link = fn (User $u, string $at) => \App\Models\LinkRequest::create(['user_id' => $u->id, 'original_url' => 'https://shopee.vn/x', 'platform' => 'Shopee', 'status' => 'completed'])
                ->forceFill(['created_at' => $at])->save();
            $link($this->member, '2026-11-24 09:00:00');  // tạo link gần đây ⇒ có quay lại
            $link($this->member, '2026-11-01 09:00:00');
            $link($newbie, '2026-11-22 09:00:00');

            \App\Models\UsageEvent::create(['user_id' => $this->viewer->id, 'event' => 'visit', 'occurred_at' => '2026-11-20 08:00:00']); // trong 7 ngày
            \App\Models\UsageEvent::create(['user_id' => $this->admin->id, 'event' => 'visit', 'occurred_at' => '2026-11-10 08:00:00']);  // đã lâu

            $cashback = fn (User $u, array $attrs = []) => \App\Models\WalletTransaction::factory()->create(array_merge([
                'user_id' => $u->id, 'type' => \App\Models\WalletTransaction::TYPE_CASHBACK, 'direction' => \App\Models\WalletTransaction::DIRECTION_CREDIT,
                'status' => \App\Models\WalletTransaction::STATUS_COMPLETED, 'reference_type' => 'affiliate_order_item', 'reference_id' => 1, 'amount' => 1000,
            ], $attrs));
            $cashback($this->member);
            $cashback($this->member, ['reference_id' => 2]);
            $cashback($this->viewer, ['reference_type' => 'manual', 'reference_id' => 3]);                 // không phải từ đơn hàng
            $cashback($this->admin, ['reference_id' => 4, 'status' => \App\Models\WalletTransaction::STATUS_PENDING]); // chưa vào ví

            $response = $this->actingAs($this->admin)->get(route('admin.users.index'))
                ->assertOk()
                ->assertSee('data-testid="users-totals"', false)
                ->assertSee('Không quay lại ≥ 7 ngày');

            $this->assertSame([
                'users' => 5, 'link_users' => 2, 'buyer_users' => 1, 'eligible' => 4, 'inactive' => 2, 'days' => 7,
                'active' => 1, 'active_days' => 3,
            ], $response->viewData('totals'));
            // Không quay lại: admin (lần cuối 10/11) + target (chưa từng).
            // Thường xuyên (từ 22/11 10:00): chỉ member (link 24/11); newbie tạo link 22/11 09:00 — trước mốc 3 ngày.
            $response->assertSee('Thường xuyên (3 ngày)');

            $this->assertNull($this->actingAs($this->admin)->get(route('admin.users.index', ['page' => 2]))->viewData('totals'));
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }
    }

    public function test_index_search_and_role_filter(): void
    {
        $this->actingAs($this->viewer)
            ->get(route('admin.users.index', ['search' => 'viewer']))
            ->assertOk()
            ->assertSee('viewer');

        $this->actingAs($this->viewer)
            ->get(route('admin.users.index', ['role' => 'Member']))
            ->assertOk()
            ->assertSee('member');
    }
}
