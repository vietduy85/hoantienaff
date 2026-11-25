<?php

namespace Tests\Feature\CreditCard;

use App\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Chuyển trang không tải lại trong module thẻ (resources/js/turbo-nav.js): layout chỉ in thẻ meta bật
 * Turbo cho trang module và theo công tắc config('credit_card.fast_nav') = off | admin | all.
 */
class FastNavTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        Role::findOrCreate('Admin');
        Role::findOrCreate('Member');
    }

    private function html(User $user, string $route): string
    {
        return $this->actingAs($user)->get(route($route))->assertOk()->getContent();
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    #[Test]
    public function switch_controls_who_gets_fast_navigation_on_module_pages(): void
    {
        $admin = $this->user('Admin');
        $member = $this->user('Member');
        $meta = '<meta name="cc-fast-nav" content="on">';

        config(['credit_card.fast_nav' => 'admin']);
        $html = $this->html($admin, 'credit-cards.settings');
        $this->assertTrue(str_contains($html, $meta), 'admin: thiếu meta cc-fast-nav');
        $this->assertTrue(str_contains($html, '<meta name="turbo-cache-control" content="no-cache">'), 'admin: thiếu turbo-cache-control');
        $this->assertTrue(str_contains($html, 'data-turbo-track="reload"'), 'admin: thiếu turbo-asset-version');
        $this->assertFalse(str_contains($this->html($member, 'credit-cards.settings'), $meta), 'member không được bật ở chế độ admin');

        config(['credit_card.fast_nav' => 'all']);
        $this->assertTrue(str_contains($this->html($member, 'credit-cards.settings'), $meta), 'all: member phải được bật');

        config(['credit_card.fast_nav' => 'off']);
        $this->assertFalse(str_contains($this->html($admin, 'credit-cards.settings'), $meta), 'off: không ai được bật');
    }

    #[Test]
    public function pages_outside_the_module_never_load_fast_navigation(): void
    {
        config(['credit_card.fast_nav' => 'all']);

        $this->assertFalse(str_contains($this->html($this->user('Admin'), 'wallet.index'), 'name="cc-fast-nav"'), 'trang ví không được bật');
    }

    #[Test]
    public function bell_list_is_rendered_once_for_pc_and_mobile(): void
    {
        $html = $this->html($this->user('Member'), 'wallet.index');

        $this->assertSame(1, substr_count($html, 'data-testid="bell-panel"'), 'chuông phải in đúng 1 lần');
    }
}
