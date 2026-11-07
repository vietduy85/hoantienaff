<?php

namespace Tests\Feature\Admin;

use App\Models\Setting;
use App\Models\User;
use App\Services\Affiliate\AffiliateSubId;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Sửa thiết lập tạo link ngay trên thẻ nền tảng (tab Connect Partner AFF). */
class AffiliateProviderSettingsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        Role::create(['name' => 'Admin']);
        $this->admin = User::factory()->create(['username' => 'admin']);
        $this->admin->assignRole('Admin');

        config(['services.addlivetag.api_key' => 'test-key']);
        Setting::set('affiliate.direct.shopee_affiliate_id', '12345');
    }

    private function save(string $platform, array $data)
    {
        return $this->actingAs($this->admin)->put(route('admin.affiliate-config.provider.update', $platform), $data);
    }

    #[Test]
    public function shopee_method_can_be_switched_between_direct_and_addlivetag(): void
    {
        $this->save('shopee', ['method' => 'addlivetag', 'subid_mode' => 'username'])
            ->assertRedirect(route('admin.affiliate-config.index', ['tab' => 'partner']))
            ->assertSessionHas('success');
        $this->assertSame('addlivetag', Setting::get('affiliate.shopee.link_source'));
        $this->assertSame('direct', Setting::get('affiliate.dashboard.strategy'));

        $this->save('shopee', ['method' => 'direct', 'subid_mode' => 'username']);
        $this->assertSame('self', Setting::get('affiliate.shopee.link_source'));
    }

    #[Test]
    public function addlivetag_cannot_be_chosen_without_an_api_key(): void
    {
        config(['services.addlivetag.api_key' => '']);

        $this->save('shopee', ['method' => 'addlivetag', 'subid_mode' => 'username'])->assertSessionHas('error');

        $this->assertNull(Setting::get('affiliate.shopee.link_source'));
    }

    #[Test]
    public function extension_requires_the_extension_to_be_enabled(): void
    {
        Setting::set(Setting::EXTENSION_SHORTLINK_ENABLED, 'false');
        $this->save('shopee', ['method' => 'extension', 'subid_mode' => 'username'])->assertSessionHas('error');
        $this->assertNotSame('extension', Setting::get('affiliate.dashboard.strategy'));

        Setting::set(Setting::EXTENSION_SHORTLINK_ENABLED, 'true');
        $this->save('shopee', ['method' => 'extension', 'subid_mode' => 'username'])->assertSessionHas('success');
        $this->assertSame('extension', Setting::get('affiliate.dashboard.strategy'));
    }

    #[Test]
    public function subid_mode_is_saved_per_platform_independently(): void
    {
        $subIds = app(AffiliateSubId::class);

        $this->save('tiktok', ['subid_mode' => 'code'])->assertSessionHas('success');
        $this->save('lazada', ['subid_mode' => 'code']);
        $this->assertEqualsCanonicalizing(['tiktok', 'lazada'], $subIds->enabledPlatforms());

        $this->save('tiktok', ['subid_mode' => 'username']);
        $this->assertSame(['lazada'], $subIds->enabledPlatforms());

        // Lưu một sàn không đụng tới thiết lập phương thức Shopee
        $this->assertNull(Setting::get('affiliate.shopee.link_source'));
    }

    #[Test]
    public function validation_unknown_platform_and_permissions(): void
    {
        $this->save('shopee', ['method' => 'direct', 'subid_mode' => 'bogus'])->assertSessionHasErrors('subid_mode');
        $this->save('shopee', ['method' => 'bogus', 'subid_mode' => 'code'])->assertSessionHasErrors('method');
        $this->save('accesstrade', ['subid_mode' => 'code'])->assertNotFound();

        $user = User::factory()->create(['username' => 'khach']);
        $this->actingAs($user)->put(route('admin.affiliate-config.provider.update', 'tiktok'), ['subid_mode' => 'code'])->assertForbidden();
        $this->assertSame([], app(AffiliateSubId::class)->enabledPlatforms());
    }

    #[Test]
    public function partner_tab_shows_an_editable_form_for_each_supported_platform(): void
    {
        $html = $this->actingAs($this->admin)->get(route('admin.affiliate-config.index', ['tab' => 'partner']))
            ->assertOk()->getContent();

        foreach (['shopee', 'tiktok', 'lazada', 'shopeefood'] as $platform) {
            $this->assertStringContainsString(route('admin.affiliate-config.provider.update', $platform), $html);
        }
        $this->assertStringNotContainsString('affiliate-config/providers/accesstrade', $html);
        $this->assertStringContainsString('Chọn phương thức tạo link', $html);
        $this->assertStringContainsString('Mã ẩn', $html);
    }
}
