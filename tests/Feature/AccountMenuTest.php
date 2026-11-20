<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AccountMenuTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        Role::create(['name' => 'Admin']);
        Role::create(['name' => 'Member']);
    }

    private function menu(User $user): string
    {
        $html = $this->actingAs($user)->get(route('wallet.index'))->assertOk()->getContent();
        $start = strpos($html, 'data-testid="account-menu"');
        $this->assertNotFalse($start);

        return substr($html, $start);
    }

    public function test_install_app_tile_and_guide_follow_the_pwa_switch(): void
    {
        $user = User::factory()->create();
        $user->assignRole('Member');

        config(['pwa.enabled' => true]);
        $html = $this->actingAs($user)->get(route('wallet.index'))->assertOk()->getContent();
        $this->assertStringContainsString('data-testid="pwa-install-tile"', $html);
        $this->assertStringContainsString('data-testid="pwa-install-guide"', $html);
        $this->assertStringContainsString('Cài app Hoàn Tiền', $html);
        $this->assertStringContainsString("addEventListener('beforeinstallprompt'", $html);

        config(['pwa.enabled' => false]);
        $html = $this->actingAs($user)->get(route('wallet.index'))->assertOk()->getContent();
        $this->assertStringNotContainsString('data-testid="pwa-install-tile"', $html);
        $this->assertStringNotContainsString('data-testid="pwa-install-guide"', $html);
    }

    public function test_menu_links_and_user_info_for_regular_user(): void
    {
        $user = User::factory()->create(['name' => 'Dương Duy', 'email' => 'duy@example.test']);
        $user->assignRole('Member');

        $menu = $this->menu($user);

        $this->assertStringContainsString('duy@example.test', $menu);
        $this->assertStringContainsString('>DD<', $menu);
        foreach (['profile.edit', 'dashboard', 'wallet.index', 'referrals.index', 'orders.index', 'guide.index', 'price-comparison.index', 'promotion-news.index'] as $name) {
            $this->assertStringContainsString('href="'.route($name).'"', $menu, $name);
        }
        $this->assertStringContainsString('href="https://hoantien.xyz/thetindung"', $menu);
        $this->assertStringContainsString('showSupport = true', $menu);
        $this->assertStringContainsString('href="https://www.facebook.com/duong.n.duy"', $menu);
        $this->assertStringContainsString('Sắp có', $menu);
        $this->assertStringContainsString('action="'.route('logout').'"', $menu);
        $this->assertStringContainsString('name="_token"', $menu);
    }

    public function test_utility_pages_keep_app_menu_for_logged_in_users_only(): void
    {
        $user = User::factory()->create();
        $user->assignRole('Member');

        foreach (['price-comparison.index', 'promotion-news.index'] as $name) {
            $this->actingAs($user)->get(route($name))->assertOk()
                ->assertSee('data-testid="account-menu"', false)
                ->assertSee('data-testid="pc-utilities"', false);
        }

        auth()->logout();
        foreach (['price-comparison.index', 'promotion-news.index'] as $name) {
            $this->get(route($name))->assertOk()->assertDontSee('data-testid="account-menu"', false);
        }
    }

    public function test_admin_block_hidden_for_regular_user_and_visible_for_admin(): void
    {
        $member = User::factory()->create();
        $member->assignRole('Member');
        $this->assertStringNotContainsString('data-testid="nav-admin-menu"', $this->menu($member));
        $this->assertStringNotContainsString(route('admin.users.index'), $this->menu($member));

        $admin = User::factory()->create();
        $admin->assignRole('Admin');
        $menu = $this->menu($admin);
        $this->assertStringContainsString('data-testid="nav-admin-menu"', $menu);
        $this->assertStringContainsString('href="'.route('admin.affiliate-config.index').'"', $menu);
        $this->assertMatchesRegularExpression('/\d+ mục/', $menu);
    }
}
