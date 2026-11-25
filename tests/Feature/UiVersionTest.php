<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\SocialReel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Cơ chế 2 phiên bản giao diện trang chủ/menu: classic (giao diện 1) và new (giao diện 2).
 */
class UiVersionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        Role::create(['name' => 'Admin']);
        Role::create(['name' => 'Member']);

        $this->admin = User::factory()->create(['username' => 'ui-admin']);
        $this->admin->assignRole('Admin');
        $this->member = User::factory()->create(['username' => 'ui-member']);
        $this->member->assignRole('Member');

        config([
            'services.meta.reels_enabled' => true,
            'services.meta.page_id' => '111',
            'services.meta.page_token' => 'page-token',
            'services.meta.ig_user_id' => '222',
            'services.meta.ig_token' => 'ig-token',
        ]);
    }

    private function isV2(string $html): bool
    {
        return str_contains($html, 'data-testid="ui2-home"');
    }

    private function home(User $user, array $query = []): string
    {
        return $this->actingAs($user)->get(route('dashboard', $query))->assertOk()->getContent();
    }

    /** Đúng chuỗi mà @js() in vào x-data cho danh sách nền tảng Reels. */
    private function reelAttr(array $platforms): string
    {
        return 'reelPlatforms: '.\Illuminate\Support\Js::from($platforms)->toHtml();
    }

    private function reel(string $platform): void
    {
        SocialReel::create([
            'platform' => $platform,
            'media_id' => '9001',
            'permalink' => 'https://www.facebook.com/reel/9001',
            'is_active' => true,
            'verified_at' => now(),
        ]);
    }

    public function test_default_is_classic_for_everyone_and_keeps_old_markup(): void
    {
        foreach ([$this->admin, $this->member] as $user) {
            $html = $this->home($user);
            $this->assertFalse($this->isV2($html));
            $this->assertStringContainsString('Mua gì cũng được hoàn', $html);
            $this->assertStringContainsString('Add giỏ / Mua ngay', $html);
        }
    }

    public function test_admin_preview_shows_new_ui_only_to_admin(): void
    {
        Setting::set(Setting::UI_HOME_VERSION, 'admin_preview');

        $this->assertTrue($this->isV2($this->home($this->admin)));
        $this->assertFalse($this->isV2($this->home($this->member)));
    }

    public function test_new_mode_applies_to_everyone(): void
    {
        Setting::set(Setting::UI_HOME_VERSION, 'new');

        $this->assertTrue($this->isV2($this->home($this->member)));
        $this->assertTrue($this->isV2($this->home($this->admin)));
    }

    public function test_unknown_mode_falls_back_to_classic(): void
    {
        Setting::set(Setting::UI_HOME_VERSION, 'garbage');

        $this->assertFalse($this->isV2($this->home($this->admin)));
    }

    public function test_admin_query_override_is_remembered_in_session_and_resettable(): void
    {
        $this->assertTrue($this->isV2($this->home($this->admin, ['ui' => 'new'])));
        // Chuyển trang khác vẫn giữ lựa chọn (session).
        $this->actingAs($this->admin)->get(route('wallet.index'))->assertOk()->assertSee('data-testid="ui2-header"', false);
        $this->assertTrue($this->isV2($this->home($this->admin)));

        $this->assertFalse($this->isV2($this->home($this->admin, ['ui' => 'reset'])));

        Setting::set(Setting::UI_HOME_VERSION, 'new');
        $this->assertFalse($this->isV2($this->home($this->admin, ['ui' => 'classic'])));
    }

    public function test_query_override_is_ignored_for_non_admin(): void
    {
        $this->assertFalse($this->isV2($this->home($this->member, ['ui' => 'new'])));
    }

    public function test_new_bottom_nav_has_exactly_four_items_with_compare_inside_more(): void
    {
        Setting::set(Setting::UI_HOME_VERSION, 'new');
        $html = $this->home($this->member);

        $start = strpos($html, 'data-testid="bottom-nav"');
        $nav = substr($html, $start, strpos($html, '</nav>', $start) - $start);

        foreach (['Hoàn tiền AFF', 'Đơn &amp; Ví', 'Thẻ tín dụng', 'Thêm'] as $label) {
            $this->assertStringContainsString($label, $nav);
        }
        $this->assertSame(4, substr_count($nav, '<a href=') + substr_count($nav, '<button type="button"'));
        $this->assertStringNotContainsString('So sánh', $nav);
        // "So sánh" nằm trong sheet "Thêm" và route vẫn còn.
        $this->assertStringContainsString('href="'.route('credit-cards.compare').'"', $html);
        $this->assertStringContainsString('href="'.route('credit-cards.compare').'"', substr($html, 0, $start));
    }

    public function test_reel_rows_follow_admin_toggles_and_reel_availability(): void
    {
        Setting::set(Setting::UI_HOME_VERSION, 'new');

        // Chưa có Reels trong kho: không có nền tảng nào.
        $this->assertStringContainsString($this->reelAttr([]), $this->home($this->member));

        $this->reel('facebook');
        $this->reel('instagram');

        $html = $this->home($this->member);
        $this->assertStringContainsString($this->reelAttr(['facebook', 'instagram']), $html);

        Setting::set(Setting::UI_V2_SHOW_FACEBOOK, 'false');
        $this->assertStringContainsString($this->reelAttr(['instagram']), $this->home($this->member));

        Setting::set(Setting::UI_V2_SHOW_INSTAGRAM, 'false');
        $this->assertStringContainsString($this->reelAttr([]), $this->home($this->member));
    }

    public function test_new_ui_hides_fast_mode_and_links_facebook_guide_only_when_facebook_available(): void
    {
        Setting::set(Setting::UI_HOME_VERSION, 'new');

        $html = $this->home($this->member);
        $this->assertStringNotContainsString('id="fast_mode"', $html);
        $this->assertStringNotContainsString('data-testid="ui2-facebook-guide"', $html);

        $this->reel('facebook');
        $html = $this->home($this->member);
        $this->assertStringContainsString('data-testid="ui2-facebook-guide"', $html);
        $this->assertStringContainsString(route('guide.facebook-link'), $html);
        $this->assertStringContainsString('dismissFbGuide()', $html);
        $this->assertStringNotContainsString('id="fast_mode"', $html);
        // Hướng dẫn nằm trong dòng Link Facebook, sau nút Mua ngay của dòng đó.
        $this->assertGreaterThan(strpos($html, "reelQuick(p)"), strpos($html, 'data-testid="ui2-facebook-guide"'));

        // Giao diện cũ vẫn giữ Chế độ nhanh.
        Setting::set(Setting::UI_HOME_VERSION, 'classic');
        $this->assertStringContainsString('id="fast_mode"', $this->home($this->member));
    }

    public function test_facebook_guide_page_shows_steps_and_requires_login(): void
    {
        $this->get(route('guide.facebook-link'))->assertRedirect();

        $this->actingAs($this->member)->get(route('guide.facebook-link'))
            ->assertOk()
            ->assertSee('Mua ngay')
            ->assertSee('Tìm bình luận có tên sản phẩm của bạn')
            ->assertSee('cao hơn nhiều')
            ->assertSee('Mua Sắm Thông Minh')
            ->assertDontSee('Trái Cây Giá Sỉ');
    }

    public function test_classic_ui_keeps_reel_buttons_regardless_of_v2_toggles(): void
    {
        $this->reel('facebook');
        Setting::set(Setting::UI_V2_SHOW_FACEBOOK, 'false');

        $this->assertStringContainsString($this->reelAttr(['facebook']), $this->home($this->member));
    }

    public function test_new_ui_does_not_call_comment_api_on_page_load(): void
    {
        \Illuminate\Support\Facades\Http::fake();
        Setting::set(Setting::UI_HOME_VERSION, 'new');
        $this->reel('facebook');

        $this->home($this->member);

        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_admin_config_page_requires_admin_and_saves_settings(): void
    {
        $this->actingAs($this->member)->get(route('admin.ui-version.index'))->assertForbidden();
        $this->actingAs($this->member)->put(route('admin.ui-version.update'), ['mode' => 'new'])->assertForbidden();
        $this->assertNull(Setting::where('key', Setting::UI_HOME_VERSION)->value('value'));

        $this->actingAs($this->admin)->get(route('admin.ui-version.index'))->assertOk()->assertSee('data-testid="ui-version-form"', false);

        $this->actingAs($this->admin)->put(route('admin.ui-version.update'), [
            'mode' => 'admin_preview',
            'show_facebook' => '1',
        ])->assertRedirect(route('admin.ui-version.index'));

        $this->assertSame('admin_preview', Setting::get(Setting::UI_HOME_VERSION));
        $this->assertSame('true', Setting::get(Setting::UI_V2_SHOW_FACEBOOK));
        $this->assertSame('false', Setting::get(Setting::UI_V2_SHOW_INSTAGRAM));
    }

    public function test_admin_config_rejects_invalid_mode(): void
    {
        $this->actingAs($this->admin)->put(route('admin.ui-version.update'), ['mode' => 'hack'])
            ->assertSessionHasErrors('mode');
        $this->assertNull(Setting::where('key', Setting::UI_HOME_VERSION)->value('value'));
    }

    public function test_promo_multipliers_saved_by_admin_only_and_exposed_to_new_ui(): void
    {
        $this->actingAs($this->member)->put(route('admin.social-reels.promo'), ['multiplier_facebook' => '1,2'])->assertForbidden();
        $this->assertNull(Setting::where('key', Setting::REEL_MULTIPLIER_FACEBOOK)->value('value'));

        $this->actingAs($this->admin)->put(route('admin.social-reels.promo'), [
            'multiplier_facebook' => '1,2',
            'multiplier_instagram' => '',
        ])->assertRedirect(route('admin.social-reels.index'));

        $this->assertSame('1.2', Setting::get(Setting::REEL_MULTIPLIER_FACEBOOK));
        $this->assertSame(['facebook' => 1.2, 'instagram' => null], app(\App\Services\UiVersionService::class)->reelMultipliers());

        $this->actingAs($this->admin)->get(route('admin.social-reels.index'))->assertOk()->assertSee('data-testid="reel-promo"', false);
    }

    public function test_promo_multiplier_rejects_invalid_values(): void
    {
        foreach (['abc', '-1', '123', '1,234'] as $bad) {
            $this->actingAs($this->admin)->put(route('admin.social-reels.promo'), ['multiplier_facebook' => $bad])
                ->assertSessionHasErrors('multiplier_facebook');
        }
        $this->assertNull(Setting::where('key', Setting::REEL_MULTIPLIER_FACEBOOK)->value('value'));
    }

    public function test_promo_max_rate_defaults_to_seven_and_a_half_and_can_be_changed(): void
    {
        $ui = app(\App\Services\UiVersionService::class);
        $this->assertSame(['facebook' => 7.5, 'instagram' => 7.5], $ui->reelMaxRates());

        $this->actingAs($this->admin)->put(route('admin.social-reels.promo'), ['max_rate_facebook' => 'abc'])
            ->assertSessionHasErrors('max_rate_facebook');

        $this->actingAs($this->admin)->put(route('admin.social-reels.promo'), [
            'multiplier_facebook' => '3', 'multiplier_instagram' => '3',
            'max_rate_facebook' => '8,5', 'max_rate_instagram' => '',
        ])->assertRedirect(route('admin.social-reels.index'));
        $this->assertSame(['facebook' => 8.5, 'instagram' => 7.5], $ui->reelMaxRates());

        // Form chỉ gửi hệ số (không có ô trần) thì giữ nguyên trần đã lưu.
        $this->actingAs($this->admin)->put(route('admin.social-reels.promo'), ['multiplier_facebook' => '3']);
        $this->assertSame(8.5, $ui->reelMaxRates()['facebook']);

        $this->actingAs($this->admin)->get(route('admin.social-reels.index'))->assertOk()->assertSee('name="max_rate_facebook"', false);
    }

    public function test_new_ui_reel_rows_have_copy_buy_and_estimate_but_only_for_shopee(): void
    {
        Setting::set(Setting::UI_HOME_VERSION, 'new');
        $html = $this->home($this->member);

        $this->assertStringContainsString("reelQuick(p, 'copy')", $html);
        $this->assertStringContainsString('reelQuick(p)', $html);
        $this->assertStringContainsString('reelEstimate(p)', $html);
        $this->assertStringContainsString("result.platform === 'Shopee'", $html);
        $this->assertStringNotContainsString('Tiền hoàn sẽ được cộng vào ví', $html);
    }

    public function test_operator_sees_new_ui_in_admin_preview_but_cannot_open_config(): void
    {
        Role::create(['name' => 'Operator']);
        $operator = User::factory()->create(['username' => 'ui-operator']);
        $operator->assignRole('Operator');

        $this->assertFalse($this->isV2($this->home($operator)));

        Setting::set(Setting::UI_HOME_VERSION, 'admin_preview');
        $this->assertTrue($this->isV2($this->home($operator)));
        $this->assertFalse($this->isV2($this->home($this->member)));

        $this->assertFalse($this->isV2($this->home($operator, ['ui' => 'classic'])));
        $this->actingAs($operator)->get(route('admin.ui-version.index'))->assertForbidden();
    }
}
