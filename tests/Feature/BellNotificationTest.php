<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Chuông thông báo cạnh avatar: đơn thời trang cần cào xu + thông báo chào mừng user mới (từ 15/11/2026).
 * Chào mừng chỉ Admin xem trước cho tới khi Setting notices.welcome.enabled = 'true'.
 */
class BellNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-20 10:00:00');
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        Role::create(['name' => 'Admin']);
        Role::create(['name' => 'Member']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function bell(User $user): string
    {
        $html = $this->actingAs($user)->get(route('wallet.index'))->assertOk()->getContent();
        $start = strpos($html, 'data-testid="pc-bell"');
        $this->assertNotFalse($start);

        return substr($html, $start, strpos($html, 'data-testid="account-menu"') - $start);
    }

    private function newMember(array $attrs = []): User
    {
        $user = User::factory()->create($attrs + ['name' => 'Trần Vinh', 'username' => 'vinh'.uniqid(), 'created_at' => '2026-11-16 08:00:00']);
        $user->assignRole('Member');

        return $user;
    }

    public function test_admin_previews_welcome_notices_and_sees_fashion_item(): void
    {
        $admin = User::factory()->create(['name' => 'Quản Trị', 'created_at' => '2026-01-01 00:00:00']);
        $admin->assignRole('Admin');

        $bell = $this->bell($admin);

        $this->assertStringContainsString('Chào mừng bạn Quản Trị đến với HoanTienPro.VN', $bell);
        $this->assertStringContainsString('kết hợp hoàn tiền Affiliate và tối ưu thẻ hoàn tiền', $bell);
        $this->assertStringContainsString('Bạn đã được cộng 1.000đ vào ví', $bell);
        $this->assertStringContainsString('nhập giao dịch thẻ bằng giọng nói và hình ảnh', $bell);
        // Nay lưu trong bảng user_notifications (đã đọc đồng bộ mọi thiết bị) — chỉ Admin có khi chưa bật.
        $this->assertSame(2, UserNotification::where('user_id', $admin->id)->whereIn('kind', ['welcome', 'welcome_bonus'])->count());
        // Admin luôn có ít nhất 1 mục đơn thời trang (để kiểm tra đường dẫn) — nay hiện cả trong chuông,
        // bấm vào mở thẳng link đích cào xu (cấu hình Admin) ở tab mới.
        $this->assertStringContainsString('Có 1 đơn hàng Shopee có thể được cào xu', $bell);
        $this->assertStringContainsString('Click để chuyển qua Shopee để xem đơn và cào xu (chỉ dùng trên điện thoại).', $bell);
        $this->assertStringContainsString('href="'.Setting::SHOPEE_FASHION_ALERT_DESTINATION_URL_DEFAULT.'" data-testid="bell-item" data-bell-id="shopee-fashion-1"', $bell);
        $this->assertStringContainsString('target="_blank"', $bell);

        // Số trên chuông = tổng mục (3), JS trừ dần mục đã đọc.
        $this->assertMatchesRegularExpression('/data-testid="bell-count"[^>]*>3</', $bell);
    }

    public function test_fashion_link_follows_admin_configured_destination(): void
    {
        Setting::set(Setting::SHOPEE_FASHION_ALERT_DESTINATION_URL, 'https://shp.ee/cau-hinh-moi');
        $admin = User::factory()->create(['created_at' => '2026-01-01 00:00:00']);
        $admin->assignRole('Admin');

        $this->assertStringContainsString('href="https://shp.ee/cau-hinh-moi" data-testid="bell-item"', $this->bell($admin));
    }

    public function test_new_member_sees_nothing_until_rollout_is_enabled(): void
    {
        $user = $this->newMember();
        app(WalletService::class)->creditWelcomeBonus($user);

        $bell = $this->bell($user);

        $this->assertStringNotContainsString('Chào mừng bạn', $bell);
        $this->assertStringContainsString('Chưa có thông báo mới.', $bell);
        $this->assertStringNotContainsString('data-testid="bell-count"', $bell);
    }

    public function test_after_rollout_new_member_sees_both_notices_with_real_bonus_amount(): void
    {
        Setting::set(Setting::WELCOME_NOTICES_ENABLED, 'true');
        $user = $this->newMember();
        app(WalletService::class)->creditWelcomeBonus($user);

        $bell = $this->bell($user);

        $this->assertStringContainsString('Chào mừng bạn Trần Vinh đến với HoanTienPro.VN', $bell);
        $this->assertStringContainsString('Bạn đã được cộng 1.000đ vào ví', $bell);
        $this->assertStringNotContainsString('Xem trước', $bell);
        $this->assertStringContainsString('data-testid="bell-count"', $bell);
    }

    public function test_bonus_notice_requires_an_actual_welcome_bonus_transaction(): void
    {
        Setting::set(Setting::WELCOME_NOTICES_ENABLED, 'true');
        $user = $this->newMember(); // không cộng tiền chào mừng

        $bell = $this->bell($user);

        $this->assertStringContainsString('Chào mừng bạn Trần Vinh', $bell);
        $this->assertStringNotContainsString('vào ví', $bell);
    }

    public function test_users_registered_before_15_11_or_long_ago_get_no_welcome(): void
    {
        Setting::set(Setting::WELCOME_NOTICES_ENABLED, 'true');

        $old = $this->newMember(['created_at' => '2026-11-14 23:59:59']);
        $this->assertStringNotContainsString('Chào mừng bạn', $this->bell($old));

        Carbon::setTestNow('2026-12-20 10:00:00'); // quá 30 ngày kể từ 16/11
        $expired = $this->newMember();
        $this->assertStringNotContainsString('Chào mừng bạn', $this->bell($expired));
    }
}
