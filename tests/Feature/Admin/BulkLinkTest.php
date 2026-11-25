<?php

namespace Tests\Feature\Admin;

use App\Models\AffiliateAccount;
use App\Models\Setting;
use App\Models\User;
use App\Services\Lazada\LazadaProductService;
use App\Services\Lazada\DTOs\LazadaProductLinkDTO;
use App\Services\TikTok\DTOs\TikTokAffiliateLinkDTO;
use App\Services\TikTok\TikTokAffiliateService;
use App\Services\TikTok\TikTokServiceException;
use App\Services\UrlResolverService;
use App\Services\Affiliate\AffiliateSubId;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class BulkLinkTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        foreach (['Admin', 'Operator', 'Member'] as $role) {
            Role::create(['name' => $role]);
        }

        $this->admin = User::factory()->create(['username' => 'adminuser']);
        $this->admin->assignRole('Admin');

        Setting::set('affiliate.direct.shopee_affiliate_id', '11111');
        Setting::set('affiliate.direct.resolve_shortlink', 'true');

        // Không bao giờ gọi API thật trong test: mặc định không có API key AddLiveTag (⇒ link direct);
        // test về API tự bật key + Http::fake.
        config(['services.addlivetag.api_key' => null]);
        Http::preventStrayRequests();
    }

    private function useAddLiveTagApi(array $response, int $status = 200): void
    {
        config([
            'services.addlivetag.api_key' => 'test-key',
            'services.addlivetag.shopee_link_url' => 'https://addlivetag.test/shopee-link.php',
        ]);

        Http::fake(['addlivetag.test/*' => Http::response($response, $status)]);
    }

    private function apiOk(string $short = 'https://s.shopee.vn/AbC123', string $affId = '11111'): array
    {
        return ['ok' => true, 'data' => [['ok' => true, 'short_link' => $short]], 'account' => ['aff_id' => $affId]];
    }

    private function aff(string $landing, string $id = '11111'): string
    {
        return 'https://s.shopee.vn/an_redir?origin_link='.rawurlencode($landing).'&affiliate_id='.$id.'&sub_id=adminuser';
    }

    private function convertText(string $text): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->admin)->postJson(route('admin.bulk-links.convert'), ['text' => $text]);
    }

    /** Resolver giả: link rút gọn → trang sản phẩm; link khác không cần resolve. */
    private function fakeResolver(?string $resolvedTo = 'https://shopee.vn/product/1/2?d_id=x', ?int $times = null): void
    {
        $this->mock(UrlResolverService::class, function ($mock) use ($resolvedTo, $times) {
            $mock->shouldReceive('isShortLink')->andReturnUsing(fn ($u) => str_contains($u, 'shp.ee') || str_contains($u, 's.shopee.vn'));
            $mock->shouldReceive('needsResolution')->andReturn(false);
            $mock->shouldReceive('isShopeeLanding')->andReturnUsing(fn ($u) => is_string($u) && str_contains($u, 'shopee.vn'));
            $expect = $mock->shouldReceive('resolve')->andReturn($resolvedTo);
            if ($times !== null) {
                $expect->times($times);
            }
        });
    }

    // ─── Quyền truy cập ─────────────────────────────────────────

    public function test_admin_and_operator_can_open_the_page_but_members_and_guests_cannot(): void
    {
        $operator = User::factory()->create();
        $operator->assignRole('Operator');
        $member = User::factory()->create();
        $member->assignRole('Member');

        $this->actingAs($this->admin)->get(route('admin.bulk-links.index'))->assertOk()->assertSee('data-testid="bulk-link-tool"', false);
        $this->actingAs($operator)->get(route('admin.bulk-links.index'))->assertOk();
        $this->actingAs($member)->get(route('admin.bulk-links.index'))->assertForbidden();
        $this->actingAs($member)->postJson(route('admin.bulk-links.convert'), ['text' => 'x https://vn.shp.ee/a'])->assertForbidden();

        auth()->logout();
        $this->get(route('admin.bulk-links.index'))->assertRedirect();
    }

    public function test_menu_entry_is_shown_to_admin(): void
    {
        $this->actingAs($this->admin)->get(route('admin.bulk-links.index'))->assertSee('Tạo link hàng loạt');
    }

    public function test_pasting_converts_and_copies_by_default_with_an_opt_out(): void
    {
        $this->actingAs($this->admin)->get(route('admin.bulk-links.index'))
            ->assertSee('@paste="onPaste()"', false)
            ->assertSee('data-testid="bulk-auto-paste"', false)
            ->assertSee('Dán vào là tự chuyển đổi và sao chép');
    }

    // ─── Chuyển đổi Shopee ──────────────────────────────────────

    public function test_returns_the_whole_text_with_only_the_product_link_replaced(): void
    {
        $this->fakeResolver('https://shopee.vn/product/1/2?d_id=x');

        $text = "Săn deal hôm nay 🔥\nMua ngay 👉 https://vn.shp.ee/abc123. Hết là hết!\n\nCảm ơn cả nhà.";

        $res = $this->convertText($text)->assertOk()->assertJsonPath('success', true);

        $expected = "Săn deal hôm nay 🔥\nMua ngay 👉 ".$this->aff('https://shopee.vn/product/1/2').". Hết là hết!\n\nCảm ơn cả nhà.";

        $this->assertSame($expected, $res->json('output'));
        $this->assertSame(1, $res->json('counts.converted'));
    }

    public function test_the_same_link_is_converted_once_but_replaced_everywhere(): void
    {
        $this->fakeResolver('https://shopee.vn/product/1/2', 1);

        $res = $this->convertText('A https://vn.shp.ee/dup B https://vn.shp.ee/dup C')->assertOk();

        $aff = $this->aff('https://shopee.vn/product/1/2');
        $this->assertSame("A {$aff} B {$aff} C", $res->json('output'));
        $this->assertCount(1, $res->json('items'));
        $this->assertSame(2, $res->json('items.0.occurrences'));
    }

    public function test_unsupported_links_and_plain_text_are_left_untouched(): void
    {
        $this->fakeResolver();

        $text = 'Fanpage https://www.facebook.com/hoantien và zalo https://zalo.me/123 — không có sản phẩm';

        $res = $this->convertText($text)->assertOk();

        $this->assertSame($text, $res->json('output'));
        $this->assertSame(2, $res->json('counts.skipped'));
        $this->assertSame(0, $res->json('counts.converted'));
    }

    public function test_a_link_that_cannot_be_resolved_stays_as_it_was_and_is_reported(): void
    {
        $this->fakeResolver(null);

        $text = 'Hỏng: https://vn.shp.ee/loi và cả https://www.facebook.com/x';
        $res = $this->convertText($text)->assertOk();

        $this->assertSame($text, $res->json('output'), 'Link lỗi phải được giữ nguyên, không làm mất nội dung.');
        $this->assertSame('failed', $res->json('items.0.status'));
        $this->assertStringContainsString('Không lấy được sản phẩm Shopee', $res->json('items.0.message'));
    }

    public function test_a_failing_link_does_not_stop_the_others(): void
    {
        $this->mock(UrlResolverService::class, function ($mock) {
            $mock->shouldReceive('isShortLink')->andReturn(true);
            $mock->shouldReceive('needsResolution')->andReturn(false);
            $mock->shouldReceive('isShopeeLanding')->andReturn(true);
            $mock->shouldReceive('resolve')->andReturnUsing(fn ($u) => str_contains($u, 'bad') ? null : 'https://shopee.vn/product/7/8');
        });

        $res = $this->convertText('https://vn.shp.ee/bad | https://vn.shp.ee/good')->assertOk();

        $this->assertSame('https://vn.shp.ee/bad | '.$this->aff('https://shopee.vn/product/7/8'), $res->json('output'));
        $this->assertSame(1, $res->json('counts.converted'));
        $this->assertSame(1, $res->json('counts.failed'));
    }

    public function test_at_most_30_distinct_links_are_processed_per_run(): void
    {
        $this->fakeResolver();

        $links = collect(range(1, 31))->map(fn ($i) => "https://shopee.vn/product/1/{$i}");
        $res = $this->convertText($links->implode("\n"))->assertOk();

        $this->assertSame(30, $res->json('counts.converted'));
        $this->assertSame(1, $res->json('counts.pending'));

        // Link thứ 31 giữ nguyên để admin bấm lại xử lý tiếp.
        $this->assertStringEndsWith('https://shopee.vn/product/1/31', $res->json('output'));
        $this->assertStringContainsString($this->aff('https://shopee.vn/product/1/1'), $res->json('output'));
    }

    /** 36 link: lần 1 xử lý 30, "Chuyển đổi tiếp" gửi văn bản kết quả + 6 link còn lại ⇒ xử lý đủ, link đã đổi không bị đổi lần hai. */
    public function test_continue_converts_only_the_remaining_links_on_the_output_text(): void
    {
        $this->fakeResolver();

        $links = collect(range(1, 36))->map(fn ($i) => "https://shopee.vn/product/1/{$i}");
        $first = $this->convertText($links->implode("\n"))->assertOk();
        $this->assertSame(6, $first->json('counts.pending'));

        $remaining = collect($first->json('items'))->whereIn('status', ['pending', 'failed'])->pluck('url')->values()->all();
        $this->assertCount(6, $remaining);

        $second = $this->actingAs($this->admin)->postJson(route('admin.bulk-links.convert'), [
            'text' => $first->json('output'),
            'only' => $remaining,
        ])->assertOk();

        $this->assertSame(6, $second->json('counts.converted'));
        $this->assertCount(6, $second->json('items'), 'Chỉ báo các link được làm lại.');
        $this->assertSame(0, $second->json('counts.pending'));

        $expected = $links->map(fn ($u) => $this->aff($u))->implode("\n");
        $this->assertSame($expected, $second->json('output'), 'Đủ 36 link affiliate, không link nào bị đổi lần hai.');
    }

    public function test_continue_validates_the_only_list(): void
    {
        $this->actingAs($this->admin)->postJson(route('admin.bulk-links.convert'), ['text' => 'x', 'only' => 'abc'])
            ->assertStatus(422)->assertJsonValidationErrors('only');
    }

    public function test_page_auto_sends_remaining_links_in_batches_and_keeps_a_manual_retry(): void
    {
        $this->actingAs($this->admin)->get(route('admin.bulk-links.index'))
            ->assertSee("await this.drain(['pending'])", false)
            ->assertSee('data-testid="bulk-progress"', false)
            ->assertSee('data-testid="bulk-retry"', false)
            ->assertSee('tự chia thành nhiều đợt');
    }

    /** 75 link ⇒ trình duyệt gửi 3 đợt (30 + 30 + 15), mỗi đợt dùng văn bản kết quả của đợt trước. */
    public function test_three_batches_produce_the_full_result(): void
    {
        $this->fakeResolver();

        $links = collect(range(1, 75))->map(fn ($i) => "https://shopee.vn/product/2/{$i}");
        $res = $this->convertText($links->implode(' '))->assertOk();
        $rounds = 1;

        while ($pending = collect($res->json('items'))->where('status', 'pending')->pluck('url')->values()->all()) {
            $output = $res->json('output');
            $res = $this->actingAs($this->admin)->postJson(route('admin.bulk-links.convert'), ['text' => $output, 'only' => $pending])->assertOk();
            $rounds++;
            $this->assertLessThanOrEqual(3, $rounds);
        }

        $this->assertSame(3, $rounds);
        $this->assertSame($links->map(fn ($u) => $this->aff($u))->implode(' '), $res->json('output'));
    }

    public function test_uses_the_affiliate_account_of_the_person_converting(): void
    {
        $this->fakeResolver('https://shopee.vn/product/1/2');

        AffiliateAccount::create([
            'platform' => 'shopee', 'name' => 'TK phụ', 'external_id' => '22222', 'is_active' => true,
        ])->syncPlatforms(['shopee'], ['shopee']);

        $res = $this->convertText('https://vn.shp.ee/abc')->assertOk();

        $this->assertSame($this->aff('https://shopee.vn/product/1/2', '22222'), $res->json('output'));
    }

    public function test_missing_affiliate_id_is_reported_not_silently_ignored(): void
    {
        $this->fakeResolver();
        Setting::set('affiliate.direct.shopee_affiliate_id', '');

        $res = $this->convertText('https://vn.shp.ee/abc')->assertOk();

        $this->assertSame('https://vn.shp.ee/abc', $res->json('output'));
        $this->assertStringContainsString('Chưa cấu hình Affiliate ID Shopee', $res->json('items.0.message'));
    }

    // ─── Shopee qua API AddLiveTag (link ngắn) ──────────────────

    public function test_shopee_links_use_the_addlivetag_api_short_link(): void
    {
        $this->fakeResolver('https://shopee.vn/product/1/2?d_id=x');
        $this->useAddLiveTagApi($this->apiOk('https://s.shopee.vn/AbC123'));

        $res = $this->convertText('Mua: https://vn.shp.ee/abc nhé!')->assertOk();

        $this->assertSame('Mua: https://s.shopee.vn/AbC123 nhé!', $res->json('output'));
        $this->assertSame('addlivetag', $res->json('items.0.via'));
        $this->assertNull($res->json('items.0.message'));

        // API nhận link sản phẩm đã resolve, BỎ query, kèm SubID của người tạo và API key.
        Http::assertSent(function (HttpRequest $r) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

            return $q['url'] === 'https://shopee.vn/product/1/2'
                && $q['sub1'] === 'adminuser'
                && $r->header('X-API-Key') === ['test-key'];
        });
    }

    /**
     * Trang cào xu (shopee.vn/cashback/<mã>): bỏ query thì app Shopee không mở được (thử trên điện thoại 22/11/2026).
     * Phải dựng lại dạng mở app games.shopee.vn/universal-link/cashback/<mã>?__dsrn__=1, bỏ affiliate của người khác.
     */
    public function test_cashback_coin_page_keeps_the_app_universal_link_and_dsrn_flag(): void
    {
        $resolved = 'https://shopee.vn/cashback/21d1a1a022792bdd?__dsrn__=1&mmp_pid=an_17386390412&stm_medium=referral'
            .'&stm_source=rw&utm_content=cashbackvn----&utm_medium=affiliates&utm_source=an_17386390412';
        $landing = 'https://games.shopee.vn/universal-link/cashback/21d1a1a022792bdd?__dsrn__=1';

        // Direct (không có API key).
        $this->fakeResolver($resolved);
        $res = $this->convertText('Cào xu: https://s.shopee.vn/8AXpKQ7x0X')->assertOk();
        $this->assertSame('Cào xu: '.$this->aff($landing), $res->json('output'));
        $this->assertStringNotContainsString('17386390412', $res->json('output'));

        // Qua API AddLiveTag.
        $this->useAddLiveTagApi($this->apiOk('https://s.shopee.vn/XuXu1'));
        $this->convertText('https://s.shopee.vn/8AXpKQ7x0X')->assertOk()->assertJsonPath('output', 'https://s.shopee.vn/XuXu1');
        Http::assertSent(function (HttpRequest $r) use ($landing) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

            return $q['url'] === $landing;
        });
    }

    public function test_shop_collection_page_still_drops_the_query(): void
    {
        $this->fakeResolver('https://shopee.vn/clp/shopcollections/25131458?mmp_pid=an_17386390412&utm_source=an_17386390412');

        $this->convertText('https://s.shopee.vn/AUvToOul1q')->assertOk()
            ->assertJsonPath('output', $this->aff('https://shopee.vn/clp/shopcollections/25131458'));
    }

    public function test_landing_helper_is_idempotent_and_only_touches_cashback_pages(): void
    {
        $landing = \App\Services\Url\ShopeeAffiliateUrl::landing('https://games.shopee.vn/universal-link/cashback/abc123?__dsrn__=1&utm_source=an_1');
        $this->assertSame('https://games.shopee.vn/universal-link/cashback/abc123?__dsrn__=1', $landing);
        $this->assertSame($landing, \App\Services\Url\ShopeeAffiliateUrl::landing($landing));
        $this->assertSame('https://shopee.vn/product/1/2', \App\Services\Url\ShopeeAffiliateUrl::landing('https://shopee.vn/product/1/2?d_id=x'));
        $this->assertSame('https://evil.example/cashback/abc', \App\Services\Url\ShopeeAffiliateUrl::landing('https://evil.example/cashback/abc?x=1'));
    }

    public function test_the_api_is_used_even_when_the_dashboard_link_source_is_set_to_direct(): void
    {
        Setting::set('affiliate.shopee.link_source', 'self');
        $this->fakeResolver();
        $this->useAddLiveTagApi($this->apiOk());

        $this->convertText('https://vn.shp.ee/abc')->assertOk()->assertJsonPath('items.0.via', 'addlivetag');
    }

    public function test_api_link_on_a_different_affiliate_account_is_rejected_in_favour_of_direct(): void
    {
        $this->fakeResolver('https://shopee.vn/product/1/2');
        $this->useAddLiveTagApi($this->apiOk('https://s.shopee.vn/Other', '99999'));

        $res = $this->convertText('https://vn.shp.ee/abc')->assertOk();

        $this->assertSame($this->aff('https://shopee.vn/product/1/2'), $res->json('output'));
        $this->assertSame('direct', $res->json('items.0.via'));
        $this->assertStringContainsString('tài khoản khác', $res->json('items.0.message'));
    }

    public function test_api_failure_falls_back_to_direct_and_is_flagged_and_not_retried_for_every_link(): void
    {
        Cache::forget('addlivetag_shopee_link_breaker');
        $this->fakeResolver('https://shopee.vn/product/1/2');
        $this->useAddLiveTagApi(['ok' => false, 'error' => 'boom'], 500);

        $res = $this->convertText("https://vn.shp.ee/a1\nhttps://vn.shp.ee/a2\nhttps://vn.shp.ee/a3")->assertOk();

        $this->assertSame(3, $res->json('counts.converted'));
        $this->assertSame('direct', $res->json('items.2.via'));
        $this->assertStringContainsString('không trả được link', $res->json('items.0.message'));
        // Ngắt mạch của ShopeeLinkClient: sau lần lỗi đầu, các link sau KHÔNG gọi lại API (khỏi chờ timeout ×N).
        Http::assertSentCount(1);
    }

    /**
     * Thật 25/11/2026: đợt 2 gửi ngay sau đợt 1 ⇒ API 429 (30 link/phút) ⇒ từ link 31 ra link DÀI.
     * Giờ: 429 ⇒ link để "chưa xử lý" + retry_after, không ra link dài; hết hạn chờ thì ra link ngắn.
     */
    public function test_rate_limited_api_leaves_links_pending_with_retry_after_instead_of_long_links(): void
    {
        Cache::forget('addlivetag_shopee_link_breaker');
        Cache::forget('addlivetag_shopee_link_rate_limited_until');
        $this->fakeResolver('https://shopee.vn/product/1/2');
        config([
            'services.addlivetag.api_key' => 'test-key',
            'services.addlivetag.shopee_link_url' => 'https://addlivetag.test/shopee-link.php',
        ]);
        Http::fake(['addlivetag.test/*' => Http::sequence()
            ->push(['ok' => false, 'error' => 'rate_limited'], 429, ['Retry-After' => '40'])
            ->push($this->apiOk('https://s.shopee.vn/Late1'))
            ->push($this->apiOk('https://s.shopee.vn/Late2')),
        ]);

        $text = "https://vn.shp.ee/a1\nhttps://vn.shp.ee/a2";
        $res = $this->convertText($text)->assertOk();

        $this->assertSame($text, $res->json('output'), 'Không được ra link direct dài khi chỉ là bị giới hạn tần suất.');
        $this->assertSame(2, $res->json('counts.pending'));
        $this->assertGreaterThanOrEqual(55, $res->json('retry_after'));
        $this->assertStringContainsString('30 link/phút', $res->json('items.0.message'));
        Http::assertSentCount(1); // link thứ 2 không gọi API khi đang bị giới hạn

        // Hết thời gian chờ ⇒ đợt sau ra link ngắn.
        Cache::forget('addlivetag_shopee_link_breaker');
        Cache::forget('addlivetag_shopee_link_rate_limited_until');
        $again = $this->actingAs($this->admin)->postJson(route('admin.bulk-links.convert'), [
            'text' => $res->json('output'),
            'only' => ['https://vn.shp.ee/a1', 'https://vn.shp.ee/a2'],
        ])->assertOk();

        $this->assertSame("https://s.shopee.vn/Late1\nhttps://s.shopee.vn/Late2", $again->json('output'));
        $this->assertSame(0, $again->json('retry_after'));
    }

    public function test_without_an_api_key_it_uses_direct_and_says_so(): void
    {
        $this->fakeResolver('https://shopee.vn/product/1/2');

        $res = $this->convertText('https://vn.shp.ee/abc')->assertOk();

        $this->assertSame($this->aff('https://shopee.vn/product/1/2'), $res->json('output'));
        $this->assertSame('direct', $res->json('items.0.via'));
        $this->assertStringContainsString('API key', $res->json('items.0.message'));
        Http::assertNothingSent();
    }

    public function test_hidden_subid_is_used_when_the_platform_has_it_enabled(): void
    {
        Setting::set(AffiliateSubId::SETTING_PLATFORMS, 'shopee');
        $code = app(AffiliateSubId::class)->codeFor($this->admin);
        $this->assertNotSame('adminuser', $code);

        $this->fakeResolver('https://shopee.vn/product/1/2');
        $this->useAddLiveTagApi($this->apiOk());
        $this->convertText('https://vn.shp.ee/abc')->assertOk();

        Http::assertSent(function (HttpRequest $r) use ($code) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

            return ($q['sub1'] ?? null) === $code;
        });

        // Không có API: link direct cũng phải mang mã ẩn, không lộ username.
        config(['services.addlivetag.api_key' => null]);
        $out = $this->convertText('https://vn.shp.ee/xyz')->json('output');

        $this->assertStringContainsString('sub_id='.$code, $out);
        $this->assertStringNotContainsString('adminuser', $out);
    }

    // ─── Các sàn khác ───────────────────────────────────────────

    public function test_shopeefood_link_is_converted_with_the_admins_sub_id(): void
    {
        $res = $this->convertText('Quán ngon: https://shopeefood.vn/now-food/shop/757850?shareChannel=copy_link')->assertOk();

        $this->assertSame(1, $res->json('counts.converted'));
        $out = $res->json('output');
        $this->assertStringStartsWith('Quán ngon: https://shopeefood.shopee.vn/now-food/shop/757850?', $out);
        $this->assertStringContainsString('utm_source=an_11111', $out);
        $this->assertStringContainsString('utm_content=adminuser', $out);
    }

    public function test_tiktok_and_lazada_links_use_their_own_services(): void
    {
        $this->mock(TikTokAffiliateService::class, function ($mock) {
            $mock->shouldReceive('createAffiliateLink')->once()->andReturn(
                new TikTokAffiliateLinkDTO(affiliateUrl: 'https://vt.tiktok.com/AFF1/', productId: '1', productName: null, originalUrl: null, raw: []),
            );
        });
        $this->mock(LazadaProductService::class, function ($mock) {
            $mock->shouldReceive('createLink')->once()->andReturn(
                new LazadaProductLinkDTO('9', null, null, null, null, null, null, 'https://c.lazada.vn/t/c.AFF2'),
            );
        });

        $text = 'TT https://www.tiktok.com/view/product/123 | LZ https://www.lazada.vn/products/ao-i123456789-s456.html';
        $res = $this->convertText($text)->assertOk();

        $this->assertSame('TT https://vt.tiktok.com/AFF1/ | LZ https://c.lazada.vn/t/c.AFF2', $res->json('output'));
        $this->assertSame(2, $res->json('counts.converted'));
    }

    public function test_a_failing_platform_service_keeps_the_original_link_with_a_safe_message(): void
    {
        $this->mock(TikTokAffiliateService::class, function ($mock) {
            $mock->shouldReceive('createAffiliateLink')->andThrow(new TikTokServiceException('secret-api-key-123 boom', 0));
        });

        $text = 'https://www.tiktok.com/view/product/123';
        $res = $this->convertText($text)->assertOk();

        $this->assertSame($text, $res->json('output'));
        $this->assertSame('failed', $res->json('items.0.status'));
        $this->assertStringNotContainsString('secret-api-key-123', json_encode($res->json()), 'Không được lộ chi tiết lỗi của API ngoài.');
    }

    // ─── Kiểm tra đầu vào ───────────────────────────────────────

    public function test_validates_the_text(): void
    {
        $this->actingAs($this->admin)->postJson(route('admin.bulk-links.convert'), ['text' => ''])->assertStatus(422)->assertJsonValidationErrors('text');
        $this->actingAs($this->admin)->postJson(route('admin.bulk-links.convert'), ['text' => str_repeat('a', 20001)])->assertStatus(422);
    }

    public function test_text_without_any_link_is_returned_unchanged(): void
    {
        $res = $this->convertText('Chỉ có chữ, không có link nào.')->assertOk();

        $this->assertSame('Chỉ có chữ, không có link nào.', $res->json('output'));
        $this->assertSame(0, $res->json('counts.unique'));
    }
}
