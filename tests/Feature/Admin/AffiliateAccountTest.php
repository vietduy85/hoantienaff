<?php

namespace Tests\Feature\Admin;

use App\Models\AffiliateAccount;
use App\Models\LinkRequest;
use App\Models\Setting;
use App\Models\User;
use App\Services\Affiliate\AffiliateAccountResolver;
use App\Services\RioHub\RioHubClient;
use App\Services\ShopeeFood\ShopeeFoodAffiliateLinkService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AffiliateAccountTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        Role::create(['name' => 'Admin']);

        $this->admin = User::factory()->create(['username' => 'admin']);
        $this->admin->assignRole('Admin');

        $this->member = User::factory()->create(['username' => 'member01']);

        Setting::set('affiliate.dashboard.strategy', 'direct');
        Setting::set('affiliate.direct.shopee_affiliate_id', '11111');
        Setting::set('affiliate.direct.resolve_shortlink', 'false');
        config(['app.affiliate_timing' => false]);
    }

    /**
     * @param  string|array<int, string>  $platforms
     */
    private function account(string|array $platforms, string $id, array $attrs = []): AffiliateAccount
    {
        $platforms = (array) $platforms;
        $isDefault = (bool) ($attrs['is_default'] ?? false);
        unset($attrs['is_default']);

        $account = AffiliateAccount::create(array_merge([
            'platform' => $platforms[0],
            'name' => 'TK '.$id,
            'external_id' => $id,
            'is_active' => true,
        ], $attrs));

        $account->syncPlatforms($platforms, $isDefault ? $platforms : []);

        return $account;
    }

    private function assign(User $user, AffiliateAccount $account, ?string $platform = null): void
    {
        DB::table('affiliate_account_user')->insert([
            'user_id' => $user->id,
            'platform' => $platform ?? $account->platform,
            'affiliate_account_id' => $account->id,
        ]);
    }

    private function isDefault(AffiliateAccount $account, string $platform): bool
    {
        return $account->fresh()->load('platformLinks')->isDefaultFor($platform);
    }

    private function createShopeeLink(User $user): LinkRequest
    {
        $response = $this->actingAs($user)->postJson('/link-requests', [
            'original_url' => 'https://shopee.vn/Probe-i.37528463.25467355711',
            'fast_mode' => 1,
        ]);

        $response->assertOk()->assertJson(['success' => true]);

        return LinkRequest::findOrFail($response->json('request_id'));
    }

    // ─── Quản lý tài khoản ──────────────────────────────────────

    public function test_non_admin_cannot_open_module(): void
    {
        $this->actingAs($this->member)
            ->get(route('admin.affiliate-accounts.index'))
            ->assertForbidden();
    }

    public function test_new_id_is_usable_for_every_channel_but_not_applied_until_chosen(): void
    {
        $this->actingAs($this->admin)->post(route('admin.affiliate-accounts.store'), [
            'name' => 'TK chính',
            'external_id' => ' 22222 ',
        ])->assertRedirect(route('admin.affiliate-accounts.index'));

        $account = AffiliateAccount::where('name', 'TK chính')->firstOrFail()->load('platformLinks');

        $this->assertSame('22222', $account->external_id);
        $this->assertEqualsCanonicalizing(AffiliateAccount::MANAGED, $account->platformKeysUsed());

        // Chưa chọn cho kênh nào ⇒ hành vi tạo link không đổi.
        foreach (AffiliateAccount::MANAGED as $platform) {
            $this->assertFalse($account->isDefaultFor($platform));
        }
        $this->assertNull(app(AffiliateAccountResolver::class)->defaultFor('shopee'));

        // ID lưu mã hoá trong DB.
        $this->assertNotSame('22222', DB::table('affiliate_accounts')->where('id', $account->id)->value('external_id'));
    }

    public function test_store_requires_name_and_id(): void
    {
        $this->actingAs($this->admin)->post(route('admin.affiliate-accounts.store'), [])
            ->assertSessionHasErrors(['name', 'external_id']);

        $this->assertDatabaseCount('affiliate_accounts', 0);
    }

    public function test_channels_form_sets_which_id_each_channel_uses(): void
    {
        $a = $this->account(AffiliateAccount::MANAGED, '22222');
        $b = $this->account(AffiliateAccount::MANAGED, '33333');

        $this->actingAs($this->admin)->put(route('admin.affiliate-accounts.channels'), [
            'channels' => ['shopee' => $a->id, 'shopeefood' => $a->id, 'facebook' => $b->id, 'instagram' => ''],
        ])->assertSessionHasNoErrors()->assertRedirect(route('admin.affiliate-accounts.index'));

        $resolver = app(AffiliateAccountResolver::class);
        $this->assertSame('22222', $resolver->externalIdFor($this->member, 'shopee'));
        $this->assertSame('22222', $resolver->externalIdFor($this->member, 'shopeefood'));
        $this->assertSame('33333', $resolver->externalIdFor($this->member, 'facebook'));
        $this->assertNull($resolver->externalIdFor($this->member, 'instagram'));

        // Đổi lại: mỗi kênh chỉ có đúng một ID đang dùng.
        $this->actingAs($this->admin)->put(route('admin.affiliate-accounts.channels'), [
            'channels' => ['shopee' => $b->id, 'shopeefood' => $a->id, 'facebook' => $b->id, 'instagram' => $a->id],
        ]);

        $this->assertFalse($this->isDefault($a, 'shopee'));
        $this->assertTrue($this->isDefault($b, 'shopee'));
        $this->assertTrue($this->isDefault($a, 'shopeefood'));
        $this->assertTrue($this->isDefault($a, 'instagram'));
        $this->assertSame(4, DB::table('affiliate_account_platforms')->where('is_default', true)->count());
    }

    public function test_channels_form_clears_a_channel_left_empty(): void
    {
        $a = $this->account(AffiliateAccount::MANAGED, '22222', ['is_default' => true]);

        $this->actingAs($this->admin)->put(route('admin.affiliate-accounts.channels'), [
            'channels' => ['shopee' => $a->id, 'facebook' => ''],
        ])->assertSessionHasNoErrors();

        $this->assertTrue($this->isDefault($a, 'shopee'));
        $this->assertFalse($this->isDefault($a, 'facebook'));
    }

    public function test_channels_form_rejects_unknown_or_disabled_ids_and_changes_nothing(): void
    {
        $a = $this->account('shopee', '22222', ['is_default' => true]);
        $off = $this->account('shopee', '33333', ['is_active' => false]);

        $this->actingAs($this->admin)->put(route('admin.affiliate-accounts.channels'), [
            'channels' => ['shopee' => $off->id],
        ])->assertSessionHasErrors('channels.shopee');

        $this->actingAs($this->admin)->put(route('admin.affiliate-accounts.channels'), [
            'channels' => ['facebook' => 9999],
        ])->assertSessionHasErrors('channels.facebook');

        // Giao dịch bị huỷ: lựa chọn cũ còn nguyên.
        $this->assertTrue($this->isDefault($a, 'shopee'));
    }

    public function test_channels_form_requires_admin(): void
    {
        $a = $this->account('shopee', '22222');

        $this->actingAs($this->member)->put(route('admin.affiliate-accounts.channels'), [
            'channels' => ['shopee' => $a->id],
        ])->assertForbidden();
    }

    public function test_duplicate_id_is_rejected(): void
    {
        $this->account('shopee', '22222', ['is_default' => true]);

        $this->actingAs($this->admin)->post(route('admin.affiliate-accounts.store'), [
            'name' => 'Trùng',
            'external_id' => '22222',
        ])->assertSessionHasErrors('external_id');

        $this->assertDatabaseCount('affiliate_accounts', 1);
    }

    public function test_update_changes_name_and_id_but_keeps_channel_choices(): void
    {
        $a = $this->account(['shopee', 'facebook'], '22222', ['is_default' => true]);

        $this->actingAs($this->admin)->put(route('admin.affiliate-accounts.update', $a), [
            'name' => 'Đổi tên',
            'external_id' => '99999',
            'is_active' => '1',
        ])->assertSessionHasNoErrors();

        $a = $a->fresh()->load('platformLinks');
        $this->assertSame('Đổi tên', $a->name);
        $this->assertSame('99999', $a->external_id);
        $this->assertTrue($a->isDefaultFor('shopee'));
        $this->assertTrue($a->isDefaultFor('facebook'));
    }

    public function test_deactivating_an_id_clears_the_channels_using_it(): void
    {
        $a = $this->account(['shopee', 'facebook'], '22222', ['is_default' => true]);

        $this->actingAs($this->admin)->put(route('admin.affiliate-accounts.update', $a), [
            'name' => 'TK',
            'external_id' => '',
            'is_active' => '0',
        ])->assertSessionHasNoErrors();

        $this->assertFalse($a->fresh()->is_active);
        $this->assertSame('22222', $a->fresh()->external_id);
        $this->assertFalse($this->isDefault($a, 'shopee'));
        $this->assertFalse($this->isDefault($a, 'facebook'));
        $this->assertNull(app(AffiliateAccountResolver::class)->defaultFor('shopee'));
    }

    public function test_index_shows_which_id_each_channel_uses_at_the_top(): void
    {
        $a = $this->account(AffiliateAccount::MANAGED, '22222', ['name' => 'Shopee chính']);
        $b = $this->account(AffiliateAccount::MANAGED, '33333', ['name' => 'Facebook riêng']);
        $this->actingAs($this->admin)->put(route('admin.affiliate-accounts.channels'), [
            'channels' => ['shopee' => $a->id, 'shopeefood' => $a->id, 'facebook' => $b->id],
        ]);

        $html = $this->actingAs($this->admin)->get(route('admin.affiliate-accounts.index'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/affiliate-channel-shopee-current.*?Shopee chính/s', $html);
        $this->assertMatchesRegularExpression('/affiliate-channel-facebook-current.*?Facebook riêng/s', $html);
        $this->assertMatchesRegularExpression('/affiliate-channel-instagram-current.*?dùng chung link thường/s', $html);
        $this->assertStringContainsString('Facebook Reels', $html);
        $this->assertStringContainsString('Instagram Reels', $html);
    }

    public function test_index_lists_only_managed_platforms_and_hides_other_secret_ids(): void
    {
        $this->account('accesstrade', 'at-secret-token-abcd1234', ['is_default' => true, 'name' => 'AT chính']);
        $this->account(['shopee', 'facebook'], '22222', ['is_default' => true, 'name' => 'Shopee chính']);

        $this->actingAs($this->admin)
            ->get(route('admin.affiliate-accounts.index'))
            ->assertOk()
            ->assertSee('Shopee chính')
            ->assertSee('22222')
            ->assertDontSee('AT chính')
            ->assertDontSee('at-secret-token-abcd1234')
            ->assertDontSee('TikTok Shop');
    }

    // ─── Thông tin lấy đơn riêng của từng ID ────────────────────

    public function test_store_saves_sync_credentials_encrypted_and_normalizes_a_json_cookie(): void
    {
        $this->actingAs($this->admin)->post(route('admin.affiliate-accounts.store'), [
            'name' => 'ID có key',
            'external_id' => '22222',
            'sync_api_key' => ' KEY-ABC-123 ',
            'sync_cookie' => json_encode([['name' => 'SPC_EC', 'value' => 'aaa'], ['name' => 'SPC_ST', 'value' => 'bbb']]),
        ])->assertSessionHasNoErrors();

        $account = AffiliateAccount::where('name', 'ID có key')->firstOrFail();

        $this->assertSame('KEY-ABC-123', $account->sync_api_key);
        $this->assertSame('SPC_EC=aaa; SPC_ST=bbb', $account->sync_cookie);
        $this->assertNotNull($account->sync_cookie_updated_at);

        $raw = (array) DB::table('affiliate_accounts')->where('id', $account->id)->first(['sync_api_key', 'sync_cookie']);
        $this->assertStringNotContainsString('KEY-ABC-123', (string) $raw['sync_api_key']);
        $this->assertStringNotContainsString('SPC_EC', (string) $raw['sync_cookie']);
    }

    public function test_update_keeps_credentials_when_left_blank_and_can_clear_them(): void
    {
        $a = $this->account('shopee', '22222');
        $a->forceFill(['sync_api_key' => 'KEY-KEEP', 'sync_cookie' => 'a=1'])->save();

        $this->actingAs($this->admin)->put(route('admin.affiliate-accounts.update', $a), [
            'name' => 'Đổi tên', 'external_id' => '', 'is_active' => '1', 'sync_api_key' => '', 'sync_cookie' => '',
        ])->assertSessionHasNoErrors();

        $this->assertSame('KEY-KEEP', $a->fresh()->sync_api_key);
        $this->assertSame('a=1', $a->fresh()->sync_cookie);

        $this->actingAs($this->admin)->put(route('admin.affiliate-accounts.update', $a), [
            'name' => 'Đổi tên', 'external_id' => '', 'is_active' => '1',
            'clear_sync_api_key' => '1', 'clear_sync_cookie' => '1',
        ])->assertSessionHasNoErrors();

        $this->assertNull($a->fresh()->sync_api_key);
        $this->assertNull($a->fresh()->sync_cookie);
    }

    public function test_the_same_api_key_or_cookie_cannot_belong_to_two_ids(): void
    {
        $a = $this->account('shopee', '22222');
        $a->forceFill(['sync_api_key' => 'KEY-1', 'sync_cookie' => 'a=1'])->save();

        $this->actingAs($this->admin)->post(route('admin.affiliate-accounts.store'), [
            'name' => 'Trùng key', 'external_id' => '33333', 'sync_api_key' => 'KEY-1',
        ])->assertSessionHasErrors('sync_api_key');

        $this->actingAs($this->admin)->post(route('admin.affiliate-accounts.store'), [
            'name' => 'Trùng cookie', 'external_id' => '44444', 'sync_cookie' => 'a=1',
        ])->assertSessionHasErrors('sync_cookie');

        $this->assertDatabaseCount('affiliate_accounts', 1);
    }

    public function test_index_shows_credential_status_but_never_the_secrets(): void
    {
        $a = $this->account('shopee', '22222', ['name' => 'ID bí mật']);
        $a->forceFill(['sync_api_key' => 'KEY-TOP-SECRET', 'sync_cookie' => 'spc=COOKIE-TOP-SECRET', 'sync_cookie_updated_at' => now()])->save();

        $this->actingAs($this->admin)->get(route('admin.affiliate-accounts.index'))
            ->assertOk()
            ->assertSee('đã có API key riêng')
            ->assertSee('đã có cookie riêng')
            ->assertDontSee('KEY-TOP-SECRET')
            ->assertDontSee('COOKIE-TOP-SECRET');
    }

    public function test_legacy_hidden_platform_accounts_still_apply_to_link_creation(): void
    {
        $this->account('lazada', 'lazada-token', ['is_default' => true]);

        $this->assertSame('lazada-token', app(AffiliateAccountResolver::class)->externalIdFor($this->member, AffiliateAccount::LAZADA));
    }

    public function test_delete_account_removes_user_assignments(): void
    {
        $sub = $this->account('shopee', '33333');
        $this->assign($this->member, $sub);

        $this->actingAs($this->admin)->delete(route('admin.affiliate-accounts.destroy', $sub))->assertRedirect();

        $this->assertDatabaseMissing('affiliate_accounts', ['id' => $sub->id]);
        $this->assertDatabaseMissing('affiliate_account_user', ['user_id' => $this->member->id]);
    }

    // ─── Gán tài khoản cho người dùng ───────────────────────────

    public function test_admin_assigns_accounts_per_platform(): void
    {
        $shopee = $this->account(['shopee', 'facebook'], '33333');
        $instagram = $this->account('instagram', '55555');

        $this->actingAs($this->admin)->put(route('admin.users.affiliate-accounts.assign', $this->member), [
            'accounts' => ['shopee' => $shopee->id, 'facebook' => $shopee->id, 'instagram' => $instagram->id, 'shopeefood' => ''],
        ])->assertRedirect(route('admin.users.show', $this->member));

        $this->assertDatabaseHas('affiliate_account_user', ['user_id' => $this->member->id, 'platform' => 'shopee', 'affiliate_account_id' => $shopee->id]);
        $this->assertDatabaseHas('affiliate_account_user', ['user_id' => $this->member->id, 'platform' => 'facebook', 'affiliate_account_id' => $shopee->id]);
        $this->assertDatabaseHas('affiliate_account_user', ['user_id' => $this->member->id, 'platform' => 'instagram', 'affiliate_account_id' => $instagram->id]);
        $this->assertDatabaseCount('affiliate_account_user', 3);

        // Bỏ chọn = quay về mặc định.
        $this->actingAs($this->admin)->put(route('admin.users.affiliate-accounts.assign', $this->member), [
            'accounts' => ['shopee' => $shopee->id],
        ]);
        $this->assertDatabaseCount('affiliate_account_user', 1);
    }

    public function test_assign_rejects_account_that_does_not_serve_the_platform(): void
    {
        $food = $this->account('shopeefood', '44444');

        $this->actingAs($this->admin)->put(route('admin.users.affiliate-accounts.assign', $this->member), [
            'accounts' => ['shopee' => $food->id],
        ])->assertSessionHasErrors('accounts.shopee');

        $this->assertDatabaseCount('affiliate_account_user', 0);
    }

    public function test_assign_keeps_assignments_of_platforms_not_managed_here(): void
    {
        $tiktok = $this->account('tiktok', 'creator_b');
        $this->assign($this->member, $tiktok);

        $this->actingAs($this->admin)->put(route('admin.users.affiliate-accounts.assign', $this->member), [
            'accounts' => [],
        ])->assertRedirect();

        $this->assertDatabaseHas('affiliate_account_user', ['user_id' => $this->member->id, 'platform' => 'tiktok']);
    }

    public function test_user_detail_page_shows_affiliate_selector(): void
    {
        $this->account('shopee', '22222', ['is_default' => true, 'name' => 'TK chính']);
        Permission::create(['name' => 'users.view']);
        $this->admin->givePermissionTo('users.view');

        $this->actingAs($this->admin)
            ->get(route('admin.users.show', $this->member))
            ->assertOk()
            ->assertSee('data-testid="user-affiliate-accounts"', false)
            ->assertSee('Mặc định (TK chính)');
    }

    // ─── Tạo link theo tài khoản ────────────────────────────────

    public function test_shopee_link_falls_back_to_setting_without_accounts(): void
    {
        $link = $this->createShopeeLink($this->member);

        $this->assertStringContainsString('affiliate_id=11111', $link->affiliate_url);
        $this->assertNull($link->affiliate_account_id);
    }

    public function test_shopee_link_uses_default_account(): void
    {
        $default = $this->account('shopee', '22222', ['is_default' => true]);

        $link = $this->createShopeeLink($this->member);

        $this->assertStringContainsString('affiliate_id=22222', $link->affiliate_url);
        $this->assertStringContainsString('sub_id=member01', $link->affiliate_url);
        $this->assertSame($default->id, $link->affiliate_account_id);
    }

    public function test_shopee_link_uses_account_assigned_to_user(): void
    {
        $this->account('shopee', '22222', ['is_default' => true]);
        $assigned = $this->account('shopee', '33333');
        $this->assign($this->member, $assigned);

        $link = $this->createShopeeLink($this->member);
        $this->assertStringContainsString('affiliate_id=33333', $link->affiliate_url);
        $this->assertSame($assigned->id, $link->affiliate_account_id);

        // Người khác vẫn dùng tài khoản mặc định.
        $other = $this->createShopeeLink($this->admin);
        $this->assertStringContainsString('affiliate_id=22222', $other->affiliate_url);
    }

    public function test_inactive_assigned_account_falls_back_to_default(): void
    {
        $this->account('shopee', '22222', ['is_default' => true]);
        $assigned = $this->account('shopee', '33333', ['is_active' => false]);
        $this->assign($this->member, $assigned);

        $link = $this->createShopeeLink($this->member);

        $this->assertStringContainsString('affiliate_id=22222', $link->affiliate_url);
    }

    public function test_shopeefood_link_uses_shopeefood_account(): void
    {
        $this->account('shopee', '22222', ['is_default' => true]);
        $food = $this->account('shopeefood', '44444');
        $this->assign($this->member, $food);

        $id = app(AffiliateAccountResolver::class)->externalIdFor($this->member, AffiliateAccount::SHOPEEFOOD);
        $url = app(ShopeeFoodAffiliateLinkService::class)->buildAffiliateUrl('123456', 'member01', $id);

        $this->assertStringContainsString('utm_source=an_44444', $url);

        // Không truyền ID → vẫn dùng Affiliate ID trong settings như cũ.
        $legacy = app(ShopeeFoodAffiliateLinkService::class)->buildAffiliateUrl('123456', 'member01');
        $this->assertStringContainsString('utm_source=an_11111', $legacy);
    }

    private function createShopeeFoodLink(User $user): LinkRequest
    {
        $response = $this->actingAs($user)->postJson('/link-requests', [
            'original_url' => 'https://shopeefood.vn/now-food/shop/757850',
        ]);

        $response->assertOk()->assertJson(['success' => true]);

        return LinkRequest::findOrFail($response->json('request_id'));
    }

    public function test_shopeefood_link_end_to_end_uses_the_id_chosen_for_shopeefood_not_shopee(): void
    {
        $shopee = $this->account(AffiliateAccount::MANAGED, '22222', ['name' => 'ID Shopee']);
        $food = $this->account(AffiliateAccount::MANAGED, '44444', ['name' => 'ID Food']);
        $this->actingAs($this->admin)->put(route('admin.affiliate-accounts.channels'), [
            'channels' => ['shopee' => $shopee->id, 'shopeefood' => $food->id],
        ])->assertSessionHasNoErrors();

        $foodLink = $this->createShopeeFoodLink($this->member);
        $shopeeLink = $this->createShopeeLink($this->member);

        $this->assertStringContainsString('utm_source=an_44444', $foodLink->affiliate_url);
        $this->assertSame($food->id, $foodLink->affiliate_account_id);
        $this->assertStringContainsString('affiliate_id=22222', $shopeeLink->affiliate_url);
        $this->assertSame($shopee->id, $shopeeLink->affiliate_account_id);
    }

    public function test_shopeefood_link_uses_account_assigned_to_the_user(): void
    {
        $this->account(AffiliateAccount::MANAGED, '44444', ['is_default' => true]);
        $mine = $this->account(AffiliateAccount::MANAGED, '55555');
        $this->assign($this->member, $mine, 'shopeefood');

        $this->assertStringContainsString('utm_source=an_55555', $this->createShopeeFoodLink($this->member)->affiliate_url);
        $this->assertStringContainsString('utm_source=an_44444', $this->createShopeeFoodLink($this->admin)->affiliate_url);
    }

    public function test_shopeefood_link_ignores_a_disabled_assigned_account(): void
    {
        $this->account(AffiliateAccount::MANAGED, '44444', ['is_default' => true]);
        $mine = $this->account(AffiliateAccount::MANAGED, '55555', ['is_active' => false]);
        $this->assign($this->member, $mine, 'shopeefood');

        $this->assertStringContainsString('utm_source=an_44444', $this->createShopeeFoodLink($this->member)->affiliate_url);
    }

    public function test_shopeefood_link_falls_back_to_system_setting_when_no_usable_account(): void
    {
        $this->account(AffiliateAccount::MANAGED, '44444', ['is_default' => true, 'is_active' => false]);

        $this->assertStringContainsString('utm_source=an_11111', $this->createShopeeFoodLink($this->member)->affiliate_url);
    }

    public function test_riohub_uses_selected_creator_username(): void
    {
        config([
            'services.riohub.base_url' => 'https://riohub.test',
            'services.riohub.api_key' => 'k',
            'services.riohub.creator_username' => 'env_creator',
        ]);

        Http::fake(['*' => Http::response(['data' => ['affiliate_link' => 'https://vt.tiktok.com/x']], 200)]);

        $client = new RioHubClient;
        $client->createAffiliateLink('https://shop.tiktok.com/view/product/1', 'member01', 'creator_b');
        $client->createAffiliateLink('https://shop.tiktok.com/view/product/1', 'member01');

        $sent = Http::recorded()->map(fn ($pair) => $pair[0]);

        $this->assertSame('creator_b', $sent[0]['creator_username']);
        $this->assertSame('member01', $sent[0]['sub_id']);
        $this->assertSame('env_creator', $sent[1]['creator_username']);
    }
}
