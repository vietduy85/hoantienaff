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

    private function account(string $platform, string $id, array $attrs = []): AffiliateAccount
    {
        return AffiliateAccount::create(array_merge([
            'platform' => $platform,
            'name' => 'TK '.$id,
            'external_id' => $id,
            'is_default' => false,
            'is_active' => true,
        ], $attrs));
    }

    private function assign(User $user, AffiliateAccount $account): void
    {
        DB::table('affiliate_account_user')->insert([
            'user_id' => $user->id,
            'platform' => $account->platform,
            'affiliate_account_id' => $account->id,
        ]);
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

    public function test_first_account_of_platform_becomes_default(): void
    {
        $this->actingAs($this->admin)->post(route('admin.affiliate-accounts.store'), [
            'platform' => 'shopee',
            'name' => 'TK chính',
            'external_id' => ' 22222 ',
            'is_default' => '0',
        ])->assertRedirect(route('admin.affiliate-accounts.index', ['platform' => 'shopee']));

        $this->actingAs($this->admin)->post(route('admin.affiliate-accounts.store'), [
            'platform' => 'shopee',
            'name' => 'TK phụ',
            'external_id' => '33333',
            'is_default' => '0',
        ]);

        $main = AffiliateAccount::where('name', 'TK chính')->firstOrFail();
        $sub = AffiliateAccount::where('name', 'TK phụ')->firstOrFail();

        $this->assertSame('22222', $main->external_id);
        $this->assertTrue($main->is_default);
        $this->assertFalse($sub->is_default);

        // ID lưu mã hoá trong DB.
        $this->assertNotSame('22222', DB::table('affiliate_accounts')->where('id', $main->id)->value('external_id'));
    }

    public function test_make_default_switches_default_within_platform_only(): void
    {
        $a = $this->account('shopee', '22222', ['is_default' => true]);
        $b = $this->account('shopee', '33333');
        $food = $this->account('shopeefood', '44444', ['is_default' => true]);

        $this->actingAs($this->admin)->post(route('admin.affiliate-accounts.default', $b))->assertRedirect();

        $this->assertFalse($a->fresh()->is_default);
        $this->assertTrue($b->fresh()->is_default);
        $this->assertTrue($food->fresh()->is_default);
    }

    public function test_duplicate_id_in_same_platform_is_rejected(): void
    {
        $this->account('shopee', '22222', ['is_default' => true]);

        $this->actingAs($this->admin)->post(route('admin.affiliate-accounts.store'), [
            'platform' => 'shopee',
            'name' => 'Trùng',
            'external_id' => '22222',
        ])->assertSessionHasErrors('external_id');

        $this->actingAs($this->admin)->post(route('admin.affiliate-accounts.store'), [
            'platform' => 'shopeefood',
            'name' => 'Khác sàn',
            'external_id' => '22222',
        ])->assertSessionHasNoErrors();
    }

    public function test_update_keeps_secret_token_when_left_blank_and_deactivate_clears_default(): void
    {
        $lazada = $this->account('lazada', 'lazada-secret-token-9876', ['is_default' => true]);

        $this->actingAs($this->admin)->put(route('admin.affiliate-accounts.update', $lazada), [
            'name' => 'Lazada mới',
            'external_id' => '',
            'is_active' => '0',
        ])->assertSessionHasNoErrors();

        $lazada->refresh();
        $this->assertSame('Lazada mới', $lazada->name);
        $this->assertSame('lazada-secret-token-9876', $lazada->external_id);
        $this->assertFalse($lazada->is_active);
        $this->assertFalse($lazada->is_default);
    }

    public function test_index_masks_secret_ids(): void
    {
        $this->account('accesstrade', 'at-secret-token-abcd1234', ['is_default' => true, 'name' => 'AT chính']);
        $this->account('shopee', '22222', ['is_default' => true]);

        $this->actingAs($this->admin)
            ->get(route('admin.affiliate-accounts.index'))
            ->assertOk()
            ->assertSee('22222')
            ->assertSee('••••••••1234')
            ->assertDontSee('at-secret-token-abcd1234');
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
        $shopee = $this->account('shopee', '33333');
        $tiktok = $this->account('tiktok', 'creator_b');

        $this->actingAs($this->admin)->put(route('admin.users.affiliate-accounts.assign', $this->member), [
            'accounts' => ['shopee' => $shopee->id, 'tiktok' => $tiktok->id, 'lazada' => ''],
        ])->assertRedirect(route('admin.users.show', $this->member));

        $this->assertDatabaseHas('affiliate_account_user', ['user_id' => $this->member->id, 'platform' => 'shopee', 'affiliate_account_id' => $shopee->id]);
        $this->assertDatabaseHas('affiliate_account_user', ['user_id' => $this->member->id, 'platform' => 'tiktok', 'affiliate_account_id' => $tiktok->id]);
        $this->assertDatabaseCount('affiliate_account_user', 2);

        // Bỏ chọn = quay về mặc định.
        $this->actingAs($this->admin)->put(route('admin.users.affiliate-accounts.assign', $this->member), [
            'accounts' => ['shopee' => $shopee->id],
        ]);
        $this->assertDatabaseCount('affiliate_account_user', 1);
    }

    public function test_assign_rejects_account_of_another_platform(): void
    {
        $food = $this->account('shopeefood', '44444');

        $this->actingAs($this->admin)->put(route('admin.users.affiliate-accounts.assign', $this->member), [
            'accounts' => ['shopee' => $food->id],
        ])->assertSessionHasErrors('accounts.shopee');

        $this->assertDatabaseCount('affiliate_account_user', 0);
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
