<?php

namespace Tests\Feature;

use App\Models\UsageEvent;
use App\Models\User;
use App\Support\UsageEvents;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Thống kê "còn mở web cũ hoantien.xyz / web mới hoantienpro.vn": máy chủ tự ghi,
 * 1 dòng/người/ngày mỗi tên miền; trang Thống kê truy cập liệt kê được từng người.
 */
class DomainVisitStatsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        foreach (['Admin', 'Operator', 'Member'] as $role) {
            Role::create(['name' => $role]);
        }
        config(['services.google.redirect' => 'https://hoantienpro.vn/auth/google/callback']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function eventCount(User $user, string $event): int
    {
        return UsageEvent::where('user_id', $user->id)->where('event', $event)->count();
    }

    public function test_logged_in_user_on_old_domain_is_recorded_once_per_day_and_redirected(): void
    {
        Carbon::setTestNow('2026-12-02 09:00:00');
        $user = User::factory()->create();

        $this->actingAs($user)->get('https://hoantien.xyz/dashboard')
            ->assertRedirectContains('https://hoantienpro.vn/chuyen-ten-mien?to='.rawurlencode('/dashboard'));
        $this->actingAs($user)->get('https://hoantien.xyz/vi');

        $this->assertSame(1, $this->eventCount($user, UsageEvents::DOMAIN_OLD_VISIT));

        Carbon::setTestNow('2026-12-03 09:00:00');
        $this->flushSession();
        $this->actingAs($user)->get('https://hoantien.xyz/dashboard');

        $this->assertSame(2, $this->eventCount($user, UsageEvents::DOMAIN_OLD_VISIT));
    }

    public function test_logged_in_user_on_new_domain_is_recorded_once_per_day(): void
    {
        Carbon::setTestNow('2026-12-02 09:00:00');
        $user = User::factory()->create();

        $this->actingAs($user)->get('https://hoantienpro.vn/');
        $this->flushSession();
        $this->actingAs($user)->get('https://hoantienpro.vn/');

        $this->assertSame(1, $this->eventCount($user, UsageEvents::DOMAIN_NEW_VISIT));
        $this->assertSame(0, $this->eventCount($user, UsageEvents::DOMAIN_OLD_VISIT));
    }

    public function test_guests_are_not_recorded(): void
    {
        $this->get('https://hoantien.xyz/');
        $this->get('https://hoantienpro.vn/');

        $this->assertSame(0, UsageEvent::count());
    }

    public function test_browser_cannot_submit_domain_events(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->postJson(route('usage-events.store'), ['events' => [UsageEvents::DOMAIN_OLD_VISIT, UsageEvents::DOMAIN_NEW_VISIT]])
            ->assertNoContent();

        $this->assertSame(0, UsageEvent::count());
    }

    public function test_admin_sees_domain_rows_and_list_of_users_still_on_old_domain(): void
    {
        Carbon::setTestNow('2026-12-02 09:00:00');
        $admin = User::factory()->create();
        $admin->assignRole('Admin');
        $old = User::factory()->create(['username' => 'khachcu01']);
        $new = User::factory()->create(['username' => 'khachmoi01']);
        UsageEvent::create(['user_id' => $old->id, 'event' => UsageEvents::DOMAIN_OLD_VISIT, 'occurred_at' => now()]);
        UsageEvent::create(['user_id' => $new->id, 'event' => UsageEvents::DOMAIN_NEW_VISIT, 'occurred_at' => now()]);

        $this->actingAs($admin)->get(route('admin.usage-stats.index'))
            ->assertOk()
            ->assertSee('Truy cập web cũ hoantien.xyz')
            ->assertSee('Truy cập web mới hoantienpro.vn')
            ->assertSee('data-testid="usage-row-'.UsageEvents::DOMAIN_OLD_VISIT.'"', false)
            // Không tính vào "Lượt bấm / xem".
            ->assertSee('data-testid="usage-clicks">0<', false);

        $this->actingAs($admin)->get(route('admin.usage-stats.index', ['event' => UsageEvents::DOMAIN_OLD_VISIT]))
            ->assertOk()
            ->assertSee('Người dùng: Truy cập web cũ hoantien.xyz')
            ->assertSee('khachcu01')
            ->assertDontSee('khachmoi01');
    }
}
