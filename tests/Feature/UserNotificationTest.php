<?php

namespace Tests\Feature;

use App\Models\AffiliateOrderItem;
use App\Models\Announcement;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\WalletTransaction;
use App\Models\WithdrawRequest;
use App\Services\Notifications\UserNotificationSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Thông báo sự kiện ở chuông (bảng user_notifications): chỉ đọc dữ liệu đơn/ví/rút tiền, chống trùng,
 * gộp theo đơn, bật dần (chỉ Admin khi chưa bật), tự xoá sau 30 ngày, đánh dấu đã đọc đúng chủ.
 */
class UserNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-20 10:00:00');
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        Role::create(['name' => 'Admin']);
        Role::create(['name' => 'Member']);
        Setting::set(Setting::EVENT_NOTICES_ENABLED, 'true');
        Setting::set(Setting::EVENT_NOTICES_SINCE, '2026-11-01 00:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function member(array $attrs = []): User
    {
        $user = User::factory()->create($attrs + ['username' => 'u'.uniqid(), 'created_at' => '2026-01-01 00:00:00']);
        $user->assignRole('Member');

        return $user;
    }

    private function sync(User $user): void
    {
        app(UserNotificationSync::class)->syncNow($user);
    }

    private function kinds(User $user): array
    {
        return UserNotification::where('user_id', $user->id)->orderBy('id')->pluck('kind')->all();
    }

    private function item(User $user, array $attrs = []): AffiliateOrderItem
    {
        return AffiliateOrderItem::factory()->create($attrs + [
            'user_id' => $user->id, 'username' => $user->username, 'order_id' => 'ORD1',
            'order_amount' => 100000, 'cashback_amount' => 5000, 'ordered_at' => now()->subDay(),
            'affiliate_status' => 'Đang xử lý', 'shop_name' => 'Shop A',
        ]);
    }

    private function tx(User $user, array $attrs): WalletTransaction
    {
        return WalletTransaction::factory()->create($attrs + [
            'user_id' => $user->id, 'username' => $user->username, 'status' => 'completed', 'direction' => 'credit',
        ]);
    }

    public function test_not_enabled_only_admin_gets_event_notifications(): void
    {
        Setting::set(Setting::EVENT_NOTICES_ENABLED, 'false');
        $member = $this->member();
        $admin = $this->member();
        $admin->assignRole('Admin');
        $this->item($member);
        $this->item($admin, ['order_id' => 'ORD9']);

        $this->sync($member);
        $this->sync($admin);

        $this->assertSame([], $this->kinds($member));
        $this->assertContains('order_new', $this->kinds($admin));
    }

    public function test_new_order_is_one_notification_per_order_and_idempotent(): void
    {
        $user = $this->member();
        $this->item($user, ['item_id' => '1', 'order_amount' => 100000, 'cashback_amount' => 5000]);
        $this->item($user, ['item_id' => '2', 'order_amount' => 50000, 'cashback_amount' => 2500]);

        $this->sync($user);
        $this->sync($user);

        $rows = UserNotification::where('user_id', $user->id)->where('kind', 'order_new')->get();
        $this->assertCount(1, $rows);
        $this->assertSame('Đã ghi nhận đơn Shopee #ORD1', $rows[0]->title);
        $this->assertSame('Giá trị 150.000đ · dự kiến hoàn 7.500đ · Shop A', $rows[0]->body);
        $this->assertSame(route('orders.show', 'ORD1'), $rows[0]->url);
    }

    public function test_events_before_rollout_mark_are_not_notified(): void
    {
        $user = $this->member();
        $old = $this->item($user);
        $old->forceFill(['created_at' => '2026-10-31 23:00:00', 'updated_at' => '2026-10-31 23:00:00'])->save();

        $this->sync($user);

        $this->assertSame([], $this->kinds($user));
    }

    public function test_cancelled_order_only_when_every_item_is_cancelled(): void
    {
        $user = $this->member();
        $this->item($user, ['order_id' => 'ALL', 'item_id' => '1', 'affiliate_status' => 'Đã hủy']);
        $this->item($user, ['order_id' => 'ALL', 'item_id' => '2', 'affiliate_status' => 'Đã hủy']);
        $this->item($user, ['order_id' => 'PART', 'item_id' => '1', 'affiliate_status' => 'Đã hủy']);
        $this->item($user, ['order_id' => 'PART', 'item_id' => '2', 'affiliate_status' => 'Hoàn thành']);
        $this->item($user, ['order_id' => 'INV', 'affiliate_status' => 'Đã hủy', 'commission_status' => 'Chưa chốt']);

        $this->sync($user);

        $titles = UserNotification::where('user_id', $user->id)->where('kind', 'order_cancelled')->pluck('title')->sort()->values()->all();
        $this->assertSame(['Đơn Shopee #ALL đã bị hủy', 'Đơn Shopee #INV không được tính hoa hồng'], $titles);
    }

    public function test_cashback_is_grouped_per_order_and_refreshed_when_more_is_credited(): void
    {
        $user = $this->member();
        $a = $this->item($user, ['item_id' => '1']);
        $b = $this->item($user, ['item_id' => '2']);
        $this->tx($user, ['type' => 'cashback', 'amount' => 3000, 'reference_type' => 'affiliate_order_item', 'reference_id' => $a->id]);

        $this->sync($user);
        $row = UserNotification::where('user_id', $user->id)->where('kind', 'cashback_credited')->sole();
        $this->assertSame('+3.000đ tiền hoàn đơn #ORD1 đã vào ví', $row->title);
        $row->forceFill(['read_at' => now()])->save();

        $this->tx($user, ['type' => 'cashback', 'amount' => 2000, 'reference_type' => 'affiliate_order_item', 'reference_id' => $b->id]);
        $this->sync($user);

        $row->refresh();
        $this->assertSame('+5.000đ tiền hoàn đơn #ORD1 đã vào ví', $row->title);
        $this->assertNull($row->read_at, 'Cộng thêm tiền ⇒ hiện lại là chưa đọc');
        $this->assertSame(1, UserNotification::where('user_id', $user->id)->where('kind', 'cashback_credited')->count());
    }

    public function test_withdraw_referral_adjustment_and_reversal(): void
    {
        $user = $this->member();
        WithdrawRequest::factory()->create(['user_id' => $user->id, 'username' => $user->username, 'amount' => 200000, 'bank_name' => 'BIDV', 'bank_account' => '1234567890', 'status' => 'paid', 'processed_at' => now()]);
        WithdrawRequest::factory()->create(['user_id' => $user->id, 'username' => $user->username, 'amount' => 50000, 'status' => 'rejected', 'note' => 'Sai số tài khoản', 'processed_at' => now()]);
        WithdrawRequest::factory()->create(['user_id' => $user->id, 'username' => $user->username, 'status' => 'pending']);
        $this->tx($user, ['type' => 'referral', 'amount' => 10000, 'reference_type' => 'referral', 'reference_id' => 1]);
        $this->tx($user, ['type' => 'adjustment', 'direction' => 'credit', 'amount' => 7000, 'reference_type' => 'manual', 'description' => 'Bù đơn lỗi']);
        $item = $this->item($user);
        $this->tx($user, ['type' => 'refund', 'direction' => 'debit', 'amount' => 5000, 'reference_type' => 'affiliate_order_item', 'reference_id' => $item->id]);

        $this->sync($user);

        $by = UserNotification::where('user_id', $user->id)->get()->keyBy('kind');
        $this->assertSame('Rút tiền thành công 200.000đ', $by['withdraw_paid']->title);
        $this->assertSame('Đã chuyển khoản về BIDV ••7890.', $by['withdraw_paid']->body);
        $this->assertSame('Yêu cầu rút 50.000đ bị từ chối', $by['withdraw_rejected']->title);
        $this->assertStringContainsString('Lý do: Sai số tài khoản', $by['withdraw_rejected']->body);
        $this->assertSame('+10.000đ thưởng giới thiệu bạn bè', $by['referral_bonus']->title);
        $this->assertSame('Ví được cộng 7.000đ', $by['wallet_adjusted']->title);
        $this->assertSame('Lý do: Bù đơn lỗi', $by['wallet_adjusted']->body);
        $this->assertSame('Thu hồi 5.000đ tiền hoàn đơn #ORD1', $by['cashback_reversed']->title);
        $this->assertSame(2, UserNotification::where('user_id', $user->id)->where('kind', 'like', 'withdraw_%')->count());
    }

    public function test_ai_low_balance_once_per_week_only_while_still_low(): void
    {
        $user = $this->member(['wallet_balance' => 150]);
        $this->tx($user, ['type' => 'adjustment', 'direction' => 'debit', 'amount' => 20, 'balance_after' => 150, 'reference_type' => 'gemini_usage_log', 'reference_id' => 1]);
        $this->tx($user, ['type' => 'adjustment', 'direction' => 'debit', 'amount' => 20, 'balance_after' => 130, 'reference_type' => 'gemini_usage_log', 'reference_id' => 2]);

        $this->sync($user);
        $this->sync($user);

        $row = UserNotification::where('user_id', $user->id)->where('kind', 'ai_balance_low')->sole();
        $this->assertSame('Số dư ví sắp hết: còn 150đ', $row->title);
        $this->assertSame(UserNotification::CATEGORY_CARD, $row->category);

        $rich = $this->member(['wallet_balance' => 5000]); // đã có thêm tiền ⇒ không nhắc
        $this->tx($rich, ['type' => 'adjustment', 'direction' => 'debit', 'amount' => 20, 'balance_after' => 100, 'reference_type' => 'gemini_usage_log', 'reference_id' => 3]);
        $this->sync($rich);
        $this->assertNotContains('ai_balance_low', $this->kinds($rich));
    }

    public function test_announcement_goes_to_bell(): void
    {
        $user = $this->member();
        Announcement::create(['content' => 'Hoàn gấp đôi qua Reels, xem {link}', 'link_text' => 'tại đây', 'url' => 'https://hoantien.xyz/x', 'open_new_tab' => true, 'is_active' => true, 'color' => 'amber']);

        $this->sync($user);

        $row = UserNotification::where('user_id', $user->id)->where('kind', 'announcement')->sole();
        $this->assertSame('Hoàn gấp đôi qua Reels, xem tại đây', $row->title);
        $this->assertTrue($row->external);
    }

    public function test_notifications_older_than_30_days_are_deleted_and_hidden(): void
    {
        $user = $this->member();
        UserNotification::create(['user_id' => $user->id, 'category' => 'aff', 'kind' => 'x', 'dedupe_key' => 'old', 'title' => 'Cũ', 'created_at' => now()->subDays(31)]);
        UserNotification::create(['user_id' => $user->id, 'category' => 'aff', 'kind' => 'x', 'dedupe_key' => 'new', 'title' => 'Mới', 'created_at' => now()->subDays(29)]);

        $this->sync($user);

        $this->assertSame(['new'], UserNotification::where('user_id', $user->id)->pluck('dedupe_key')->all());
    }

    public function test_mark_read_only_affects_own_notifications(): void
    {
        $user = $this->member();
        $other = $this->member();
        $mine = UserNotification::create(['user_id' => $user->id, 'category' => 'aff', 'kind' => 'x', 'dedupe_key' => 'a', 'title' => 'A']);
        UserNotification::create(['user_id' => $user->id, 'category' => 'aff', 'kind' => 'x', 'dedupe_key' => 'b', 'title' => 'B']);
        $theirs = UserNotification::create(['user_id' => $other->id, 'category' => 'aff', 'kind' => 'x', 'dedupe_key' => 'c', 'title' => 'C']);

        $this->actingAs($user)->postJson(route('notifications.read', $theirs->id))->assertOk();
        $this->assertNull($theirs->fresh()->read_at);

        $this->actingAs($user)->postJson(route('notifications.read', $mine->id))->assertOk();
        $this->assertNotNull($mine->fresh()->read_at);

        $this->actingAs($user)->postJson(route('notifications.read-all'))->assertOk();
        $this->assertSame(0, UserNotification::where('user_id', $user->id)->whereNull('read_at')->count());
        $this->assertNull($theirs->fresh()->read_at);
    }

    public function test_bell_shows_unread_count_and_more_button(): void
    {
        $user = $this->member();
        foreach (range(1, 7) as $i) {
            UserNotification::create(['user_id' => $user->id, 'category' => 'aff', 'kind' => 'x', 'dedupe_key' => 'k'.$i, 'title' => 'Thông báo số '.$i, 'url' => 'https://hoantien.xyz/', 'read_at' => $i === 1 ? now() : null, 'created_at' => now()->subMinutes($i)]);
        }

        $html = $this->actingAs($user)->get(route('wallet.index'))->assertOk()->getContent();
        $bell = substr($html, strpos($html, 'data-testid="pc-bell"'), 20000);

        $this->assertMatchesRegularExpression('/data-testid="bell-count"[^>]*>6</', $bell);
        $this->assertStringContainsString('Thông báo số 7', $bell);
        $this->assertStringContainsString('Xem thêm (2)', $bell);
        $this->assertStringContainsString('Thông báo tự xoá sau 30 ngày', $bell);
    }

    public function test_guest_cannot_mark_read(): void
    {
        $this->postJson(route('notifications.read-all'))->assertUnauthorized();
    }
}
