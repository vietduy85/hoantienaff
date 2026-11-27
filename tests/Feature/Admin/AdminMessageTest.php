<?php

namespace Tests\Feature\Admin;

use App\Models\AdminMessage;
use App\Models\AffiliateOrderItem;
use App\Models\LinkRequest;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AdminMessageTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        Role::create(['name' => 'Admin']);
        Role::create(['name' => 'Operator']);

        $this->admin = User::factory()->create(['name' => 'Quản trị']);
        $this->admin->assignRole('Admin');
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'audience' => 'all',
            'title' => 'Shopee hoàn tiền x2 hôm nay',
            'body' => 'Tạo link trước khi mua nhé.',
            'url' => '/dashboard',
            'icon' => '🔥',
            'push' => '0',
        ], $overrides);
    }

    private function rowsFor(AdminMessage $m)
    {
        return UserNotification::query()->where('dedupe_key', $m->dedupeKey())->get();
    }

    public function test_only_admin_can_open_and_send(): void
    {
        $user = User::factory()->create();
        $operator = User::factory()->create();
        $operator->assignRole('Operator');

        foreach ([$user, $operator] as $who) {
            $this->actingAs($who)->get(route('admin.messages.index'))->assertForbidden();
            $this->actingAs($who)->post(route('admin.messages.store'), $this->payload())->assertForbidden();
            $this->actingAs($who)->get(route('admin.messages.search-users', ['q' => 'ab']))->assertForbidden();
        }

        $this->assertSame(0, AdminMessage::count());
        $this->assertSame(0, UserNotification::count());

        $this->actingAs($this->admin)->get(route('admin.messages.index'))
            ->assertOk()
            ->assertSee('data-testid="message-form"', false)
            ->assertSee('Gửi tin nhắn')
            ->assertSee('Gửi tới 3 người'); // số in sẵn từ máy chủ: admin + user + operator
    }

    public function test_menu_link_only_for_admin(): void
    {
        $this->actingAs($this->admin)->get(route('dashboard'))->assertOk()
            ->assertSee(route('admin.messages.index'), false);

        $operator = User::factory()->create();
        $operator->assignRole('Operator');
        $this->actingAs($operator)->get(route('dashboard'))->assertOk()
            ->assertDontSee(route('admin.messages.index'), false);
    }

    public function test_send_to_all_users_writes_one_bell_row_each_and_shows_in_bell(): void
    {
        $others = User::factory()->count(3)->create();

        $this->actingAs($this->admin)->post(route('admin.messages.store'), $this->payload())
            ->assertRedirect(route('admin.messages.index'))
            ->assertSessionHas('success');

        $m = AdminMessage::firstOrFail();
        $this->assertSame('all', $m->audience);
        $this->assertSame(4, $m->recipient_count);
        $this->assertSame($this->admin->id, $m->created_by);

        $rows = $this->rowsFor($m);
        $this->assertCount(4, $rows);
        $this->assertEqualsCanonicalizing(
            $others->pluck('id')->push($this->admin->id)->all(),
            $rows->pluck('user_id')->all()
        );
        $this->assertSame(AdminMessage::KIND, $rows->first()->kind);
        $this->assertFalse($rows->first()->external);

        $this->actingAs($others->first())->get(route('dashboard'))->assertOk()
            ->assertSee('Shopee hoàn tiền x2 hôm nay')
            ->assertSee('Tạo link trước khi mua nhé.');
    }

    public function test_send_to_segment_link_users_only(): void
    {
        $withLink = User::factory()->create();
        $noLink = User::factory()->create();
        LinkRequest::create(['user_id' => $withLink->id, 'original_url' => 'https://shopee.vn/x', 'platform' => 'Shopee', 'status' => 'completed']);

        $this->actingAs($this->admin)->post(route('admin.messages.store'), $this->payload([
            'audience' => 'segment', 'segment' => 'link_users',
        ]))->assertRedirect();

        $m = AdminMessage::firstOrFail();
        $this->assertSame('link_users', $m->segment);
        $this->assertSame([$withLink->id], $this->rowsFor($m)->pluck('user_id')->all());
        $this->assertSame(0, UserNotification::where('user_id', $noLink->id)->count());
    }

    public function test_segment_shopee_low_rate_only_recent_25_without_any_75(): void
    {
        $target = User::factory()->create();      // 2.5% trong 30 ngày, chưa có 7.5%
        $hasHigh = User::factory()->create();     // 2.5% gần đây nhưng từng có 7.5% (60 ngày trước)
        $old = User::factory()->create();         // 2.5% nhưng đã quá 30 ngày
        $tiktok = User::factory()->create();      // 2.5% nhưng không phải Shopee
        $highOnly = User::factory()->create();    // chỉ 7.5%

        $item = function (User $u, string $platform, string $rate, int $daysAgo, string $id) {
            AffiliateOrderItem::create([
                'platform' => $platform, 'order_id' => $id, 'order_status' => 'Hoàn thành', 'checkout_id' => '',
                'content_id' => '', 'shop_name' => '', 'shop_id' => 0, 'item_id' => 1, 'item_name' => 'i', 'model_id' => 0,
                'item_price' => 100, 'quantity' => 1, 'order_amount' => 100, 'refund_amount' => 0, 'commission_type' => 'x',
                'shopee_commission_rate' => $rate, 'shopee_commission' => 0, 'seller_commission_rate' => 0, 'xtra_commission' => 0,
                'total_product_commission' => 0, 'order_commission_shopee' => 0, 'order_commission_seller' => 0,
                'total_order_commission' => 0, 'mcn_management_fee_rate' => 0, 'mcn_management_fee' => 0,
                'agreed_commission_rate' => 0, 'net_commission' => 0, 'affiliate_status' => 'Hoàn thành',
                'import_batch' => 't', 'user_id' => $u->id, 'username' => $u->username, 'cashback_amount' => 0,
                'first_imported_at' => now(), 'ordered_at' => now()->subDays($daysAgo),
            ]);
        };
        $item($target, 'Shopee', '2.50', 3, 'a1');
        $item($target, 'Shopee', '7.00', 5, 'a2');
        $item($hasHigh, 'Shopee', '2.50', 2, 'b1');
        $item($hasHigh, 'Shopee', '7.50', 60, 'b2');
        $item($old, 'Shopee', '2.50', 31, 'c1');
        $item($tiktok, 'TikTok', '2.50', 1, 'd1');
        $item($highOnly, 'Shopee', '7.50', 1, 'e1');

        $this->actingAs($this->admin)->post(route('admin.messages.store'), $this->payload([
            'audience' => 'segment', 'segment' => 'shopee_low_rate',
        ]))->assertRedirect();

        $m = AdminMessage::firstOrFail();
        $this->assertSame([$target->id], $this->rowsFor($m)->pluck('user_id')->all());
    }

    public function test_send_to_picked_users_ignores_unknown_ids(): void
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        User::factory()->create(); // không được chọn

        $this->actingAs($this->admin)->post(route('admin.messages.store'), $this->payload([
            'audience' => 'users', 'user_ids' => [$a->id, $b->id, $b->id, 999999],
        ]))->assertRedirect();

        $m = AdminMessage::firstOrFail();
        $this->assertSame(2, $m->recipient_count);
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $m->recipient_ids);
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $this->rowsFor($m)->pluck('user_id')->all());
    }

    public function test_no_recipient_is_rejected_without_saving(): void
    {
        $this->actingAs($this->admin)->post(route('admin.messages.store'), $this->payload([
            'audience' => 'users', 'user_ids' => [999999],
        ]))->assertSessionHasErrors('audience');

        $this->actingAs($this->admin)->post(route('admin.messages.store'), $this->payload([
            'audience' => 'segment', 'segment' => 'not-a-segment',
        ]))->assertSessionHasErrors('segment');

        $this->assertSame(0, AdminMessage::count());
        $this->assertSame(0, UserNotification::count());
    }

    public function test_unsafe_link_and_missing_title_are_rejected(): void
    {
        foreach (['javascript:alert(1)', 'data:text/html,x', '//evil.example', 'shopee.vn'] as $bad) {
            $this->actingAs($this->admin)->post(route('admin.messages.store'), $this->payload(['url' => $bad]))
                ->assertSessionHasErrors('url');
        }
        $this->actingAs($this->admin)->post(route('admin.messages.store'), $this->payload(['title' => '']))
            ->assertSessionHasErrors('title');

        $this->assertSame(0, AdminMessage::count());
    }

    public function test_external_link_opens_in_new_tab_and_html_is_escaped(): void
    {
        $user = User::factory()->create();

        $this->actingAs($this->admin)->post(route('admin.messages.store'), $this->payload([
            'audience' => 'users', 'user_ids' => [$user->id],
            'title' => '<script>alert(1)</script>Khuyến mãi',
            'url' => 'https://shopee.vn/sale',
        ]))->assertRedirect();

        $row = UserNotification::where('user_id', $user->id)->firstOrFail();
        $this->assertTrue($row->external);

        $this->actingAs($user)->get(route('dashboard'))->assertOk()
            ->assertDontSee('<script>alert(1)</script>Khuyến mãi', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;Khuyến mãi', false);
    }

    public function test_test_send_goes_only_to_admin_and_is_not_saved_in_history(): void
    {
        $user = User::factory()->create();

        $this->actingAs($this->admin)->post(route('admin.messages.test'), $this->payload())
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame(0, AdminMessage::count());
        $this->assertSame(1, UserNotification::where('user_id', $this->admin->id)->where('kind', AdminMessage::KIND)->count());
        $this->assertSame(0, UserNotification::where('user_id', $user->id)->count());
    }

    public function test_revoke_removes_rows_from_every_bell_but_keeps_history(): void
    {
        User::factory()->count(2)->create();
        $this->actingAs($this->admin)->post(route('admin.messages.store'), $this->payload())->assertRedirect();
        $m = AdminMessage::firstOrFail();

        // Thông báo khác của user không bị ảnh hưởng.
        UserNotification::query()->insert([
            'user_id' => $this->admin->id, 'dedupe_key' => 'order:1', 'category' => 'aff', 'kind' => 'order_new',
            'title' => 'Đơn mới', 'external' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($this->admin)->post(route('admin.messages.revoke', $m))->assertRedirect(route('admin.messages.index'));

        $this->assertCount(0, $this->rowsFor($m));
        $this->assertNotNull($m->fresh()->revoked_at);
        $this->assertSame(1, UserNotification::where('dedupe_key', 'order:1')->count());

        $this->actingAs($this->admin)->get(route('admin.messages.index'))->assertOk()->assertSee('Đã thu hồi');
    }

    public function test_history_shows_read_count(): void
    {
        $user = User::factory()->create();
        $this->actingAs($this->admin)->post(route('admin.messages.store'), $this->payload())->assertRedirect();
        $m = AdminMessage::firstOrFail();

        UserNotification::where('user_id', $user->id)->where('dedupe_key', $m->dedupeKey())->update(['read_at' => now()]);

        $this->actingAs($this->admin)->get(route('admin.messages.index'))->assertOk()
            ->assertSee('Đã đọc 1 (50%)');
    }

    public function test_search_users_by_name_email_or_id(): void
    {
        $u = User::factory()->create(['name' => 'Nguyễn Văn Tìm', 'email' => 'tim.kiem@example.com']);

        $this->actingAs($this->admin)->getJson(route('admin.messages.search-users', ['q' => 'Văn Tìm']))
            ->assertOk()->assertJsonPath('users.0.id', $u->id);
        $this->actingAs($this->admin)->getJson(route('admin.messages.search-users', ['q' => 'tim.kiem']))
            ->assertOk()->assertJsonPath('users.0.id', $u->id);
        $this->actingAs($this->admin)->getJson(route('admin.messages.search-users', ['q' => (string) $u->id]))
            ->assertOk()->assertJsonFragment(['id' => $u->id]);
        $this->actingAs($this->admin)->getJson(route('admin.messages.search-users', ['q' => 'x']))
            ->assertOk()->assertJsonCount(0, 'users');
    }
}
