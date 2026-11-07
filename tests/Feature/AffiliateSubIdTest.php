<?php

namespace Tests\Feature;

use App\Models\AffiliateOrderItem;
use App\Models\AffiliateSubIdMap;
use App\Models\LinkRequest;
use App\Models\Setting;
use App\Models\User;
use App\Services\Affiliate\AffiliateSubId;
use App\Services\AffiliateCacheService;
use App\Services\Lazada\LazadaUserResolver;
use App\Services\ProductDataService;
use App\Services\ShopeeFood\DTOs\ShopeeFoodCheckout;
use App\Services\ShopeeFood\ShopeeFoodUserResolver;
use App\Services\TikTok\DTOs\TikTokOrder;
use App\Services\TikTok\TikTokUserResolver;
use App\Services\UrlResolverService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\Fixture\LazadaConversionFixture;
use Tests\TestCase;

/** Mã ẩn thay username trong SubID: sinh mã, đối soát (mã + username cũ), và bật theo từng sàn. */
class AffiliateSubIdTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private User $other;

    private AffiliateSubId $subIds;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['username' => 'khach1']);
        $this->other = User::factory()->create(['username' => 'khach2']);
        $this->subIds = app(AffiliateSubId::class);
    }

    private function enable(string ...$platforms): void
    {
        Setting::set(AffiliateSubId::SETTING_PLATFORMS, implode(',', $platforms));
    }

    // ------------------------------------------------------------------ service

    #[Test]
    public function code_is_stable_random_alnum_and_never_a_valid_username(): void
    {
        $code = $this->subIds->codeFor($this->user);

        $this->assertSame($code, $this->subIds->codeFor($this->user));
        $this->assertNotSame($code, $this->subIds->codeFor($this->other));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{12}$/', $code);
        $this->assertStringNotContainsString('khach', strtolower($code));

        for ($i = 0; $i < 300; $i++) {
            $c = (new \ReflectionMethod($this->subIds, 'generateCode'))->invoke($this->subIds);
            // luôn có chữ hoa (username web chỉ [a-z0-9_]) và chữ số
            $this->assertMatchesRegularExpression('/[A-Z]/', $c);
            $this->assertMatchesRegularExpression('/[0-9]/', $c);
            $this->assertDoesNotMatchRegularExpression('/^[a-z0-9_]+$/', $c);
        }
    }

    #[Test]
    public function sub_id_is_legacy_username_until_platform_is_enabled(): void
    {
        $this->assertSame('khach1', $this->subIds->subIdFor($this->user, 'shopee', 'khach1'));
        $this->assertSame(0, AffiliateSubIdMap::count()); // chưa bật: không tạo mã nào

        $this->enable('shopee');
        $code = $this->subIds->subIdFor($this->user, 'shopee', 'khach1');
        $this->assertSame($this->subIds->codeFor($this->user), $code);
        $this->assertSame('khach1', $this->subIds->subIdFor($this->user, 'tiktok', 'khach1')); // sàn khác chưa bật
    }

    #[Test]
    public function resolve_finds_code_case_insensitively_and_still_finds_legacy_usernames(): void
    {
        $code = $this->subIds->codeFor($this->user);

        $byCode = $this->subIds->resolve($code);
        $this->assertSame($this->user->id, $byCode['user']->id);
        $this->assertSame('code', $byCode['via']);

        $this->assertSame($this->user->id, $this->subIds->resolve(strtolower($code))['user']->id);

        $legacy = $this->subIds->resolve('khach2');
        $this->assertSame($this->other->id, $legacy['user']->id);
        $this->assertSame('username', $legacy['via']);

        $this->assertNull($this->subIds->resolve('khongco'));
        $this->assertNull($this->subIds->resolve(''));
        $this->assertNull($this->subIds->resolve(null));
        $this->assertNull($this->subIds->resolve('ABCDEFGHJKMN')); // giống mã nhưng không có trong bảng
    }

    #[Test]
    public function a_code_is_never_taken_by_a_username_lookalike(): void
    {
        $code = $this->subIds->codeFor($this->user);
        // Kẻ khác không thể đăng ký username = mã (username web chỉ chữ thường); dù chèn thẳng vào DB, mã vẫn thắng.
        User::factory()->create(['username' => strtolower($code)]);

        $this->assertSame($this->user->id, $this->subIds->resolve($code)['user']->id);
    }

    // ------------------------------------------------------------------ đối soát

    #[Test]
    public function shopeefood_tiktok_and_lazada_resolvers_accept_the_code_and_the_old_forms(): void
    {
        $code = $this->subIds->codeFor($this->user);

        $sf = fn (string $sub) => (new ShopeeFoodUserResolver())->resolveWithDetail(new ShopeeFoodCheckout(
            checkoutId: 'C1', conversionStatus: 2, checkoutCap: null, isShopeeCapped: false, cappedCommission: null,
            affiliateNetCommission: null, utmContent: $sub.'----', utmFormat: 'A', subId1: $sub, subId2: '', subId3: '',
            subId4: '', subId5: '', contentId: null, clickedAt: null, purchasedAt: null, completedAt: null, orders: [], raw: [],
        ));
        $this->assertSame($this->user->id, $sf($code)['user_id']);
        $this->assertSame('khach1', $sf($code)['username']);
        $this->assertSame($this->other->id, $sf('khach2')['user_id']); // username cũ vẫn khớp

        User::factory()->create(['username' => 'tintuctonghop103']);
        $tt = fn (string $sub) => (new TikTokUserResolver())->resolve(TikTokOrder::fromArray(['order_id' => 'O', 'product_id' => 'P', 'sub_id' => $sub]));
        $this->assertSame([$this->user->id, 'khach1'], $tt($code));
        $this->assertSame([$this->other->id, 'khach2'], $tt('khach2'));

        $lz = fn (array $sub) => (new LazadaUserResolver())->resolveWithDetail(LazadaConversionFixture::record($sub));
        $viaCode = $lz(['subId1' => $code, 'subId2' => 'web']);
        $this->assertSame($this->user->id, $viaCode['user_id']);
        $this->assertSame('sub_id1_code', $viaCode['matched_by']);
        $this->assertSame($this->user->id, $lz(['subId1' => (string) $this->user->id, 'subId2' => 'khach1'])['user_id']); // cách cũ
        $this->assertNull($lz(['subId1' => 'ZzZzZzZzZz12', 'subId2' => ''])['user_id']); // mã lạ: không đoán
    }

    #[Test]
    public function addlivetag_api_sync_attributes_code_orders_to_the_real_user(): void
    {
        config(['services.addlivetag.page_delay_ms' => 0, 'services.addlivetag.max_sync_pages' => 5]);
        $code = $this->subIds->codeFor($this->user);

        Http::fakeSequence()
            ->push(['data' => [[
                'order_sn' => '261006AAA111', 'checkout_id' => 'CO-1', 'purchase_time' => '2026-10-06 10:00:00', 'complete_time' => 0,
                'click_time' => '2026-10-05 09:00:00', 'item_url' => 'https://addlivetag.com/product/?item_id=111222333',
                'item_name' => 'Test', 'price' => 100000, 'qty' => 1, 'order_value' => 100000, 'commission' => 10000, 'mcn_fee' => 0,
                'sub_id1' => $code, 'status_code' => 'completed', 'commission_status' => 'Đã chốt',
            ]]], 200)
            ->push(['data' => []], 200);

        $this->artisan('affiliate:addlivetag-sync', ['--apply' => true])->assertSuccessful();

        $row = AffiliateOrderItem::where('order_id', '261006AAA111')->firstOrFail();
        $this->assertSame($this->user->id, $row->user_id);
        $this->assertSame('khach1', $row->username);   // username thật, không phải mã
        $this->assertSame($code, $row->sub_id1);        // SubID gốc giữ nguyên để đối chiếu
    }

    // ------------------------------------------------------------------ tạo link

    private function prepareShopeeDirect(): void
    {
        Setting::set('affiliate.dashboard.strategy', 'direct');
        Setting::set('affiliate.direct.shopee_affiliate_id', '12345');
        Setting::set('affiliate.direct.resolve_shortlink', 'false');

        $resolver = $this->createMock(UrlResolverService::class);
        $resolver->method('resolve')->willReturnArgument(0);
        $resolver->method('isShopeeLanding')->willReturn(true);
        $this->app->instance(UrlResolverService::class, $resolver);

        $cache = $this->createMock(AffiliateCacheService::class);
        $cache->method('extractItemId')->willReturn(null);
        $this->app->instance(AffiliateCacheService::class, $cache);

        $product = $this->createMock(ProductDataService::class);
        $product->method('getByUrl')->willReturn(['success' => false]);
        $this->app->instance(ProductDataService::class, $product);
    }

    #[Test]
    public function shopee_direct_link_uses_username_by_default_and_code_when_enabled(): void
    {
        $this->prepareShopeeDirect();

        $this->actingAs($this->user)->postJson('/link-requests', ['original_url' => 'https://shopee.vn/product/1/2'])->assertOk();
        $this->assertStringContainsString('sub_id=khach1', LinkRequest::latest('id')->first()->affiliate_url);

        $this->enable('shopee');
        $this->actingAs($this->user)->postJson('/link-requests', ['original_url' => 'https://shopee.vn/product/1/2'])->assertOk();

        $url = LinkRequest::latest('id')->first()->affiliate_url;
        $this->assertStringContainsString('sub_id='.$this->subIds->codeFor($this->user), $url);
        $this->assertStringNotContainsString('khach1', $url); // không lộ username
    }

    #[Test]
    public function username_with_underscore_can_use_the_api_when_code_mode_is_on(): void
    {
        $this->prepareShopeeDirect();
        $this->user->update(['username' => 'khach_1']);
        $this->enable('shopee');
        Setting::set('affiliate.shopee.link_source', 'addlivetag');
        config(['services.addlivetag.api_key' => 'k', 'services.addlivetag.shopee_link_url' => 'https://addlivetag.com/api/v1/shopee-link.php']);

        Http::fake(['addlivetag.com/*' => Http::response(['ok' => true, 'account' => ['aff_id' => '12345'],
            'data' => [['ok' => true, 'short_link' => 'https://s.shopee.vn/AbC123xyz', 'error' => '']]])]);

        $this->actingAs($this->user)->postJson('/link-requests', ['original_url' => 'https://shopee.vn/product/1/2'])->assertOk();

        $this->assertSame('https://s.shopee.vn/AbC123xyz', LinkRequest::latest('id')->first()->affiliate_url);
        Http::assertSent(function ($r) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

            return ($q['sub1'] ?? null) === $this->subIds->codeFor($this->user);
        });
    }

    #[Test]
    public function unknown_platform_in_setting_is_ignored(): void
    {
        $this->enable('shopee', 'accesstrade', 'bogus');

        $this->assertSame(['shopee'], $this->subIds->enabledPlatforms());
    }

    // ------------------------------------------------------------------ tạo link: các sàn khác

    #[Test]
    public function shopeefood_link_uses_code_only_when_platform_enabled(): void
    {
        Setting::set('affiliate.direct.shopee_affiliate_id', '12345');
        Http::fake(['data.addlivetag.com/*' => Http::response(['status' => 'ok', 'data' => []], 200)]);
        $post = fn () => $this->actingAs($this->user)->postJson('/link-requests', ['original_url' => 'https://shopeefood.shopee.vn/now-food/shop/757850'])->assertOk();

        $post();
        $this->assertStringContainsString('utm_content=khach1', LinkRequest::latest('id')->first()->affiliate_url);

        $this->enable('shopeefood');
        $post();
        $url = LinkRequest::latest('id')->first()->affiliate_url;
        $this->assertStringContainsString('utm_content='.$this->subIds->codeFor($this->user), $url);
        $this->assertStringNotContainsString('khach1', $url);
    }

    #[Test]
    public function tiktok_link_sends_code_as_sub_id_only_when_enabled(): void
    {
        $sent = [];
        Http::fake(function ($request) use (&$sent) {
            $url = (string) $request->url();
            if (str_contains($url, '/partner/tiktok/affiliate/links')) {
                $sent[] = $request->data()['sub_id'] ?? null;

                return Http::response(['success' => true, 'affiliate_link' => 'https://riohub.vn/aff/x', 'product_id' => '9'], 200);
            }

            return Http::response(['products' => []], 200);
        });
        $post = fn () => $this->actingAs($this->user)->postJson('/link-requests', ['original_url' => 'https://tiktok.com/item/9'])->assertOk();

        $post();
        $this->enable('tiktok');
        $post();

        $this->assertSame(['khach1', $this->subIds->codeFor($this->user)], $sent);
    }

    #[Test]
    public function lazada_link_sends_id_and_username_by_default_and_code_plus_channel_when_enabled(): void
    {
        config([
            'cache.default' => 'array',
            'services.lazada.app_key' => '105000',
            'services.lazada.app_secret' => 'secret-secret-secret-secret-secret-32',
            'services.lazada.user_token' => 'ffffffffffffffffffffffffffffffff',
            'services.lazada.base_url' => 'https://api.lazada.vn/rest',
        ]);

        $sent = [];
        Http::fake(function ($request) use (&$sent) {
            $url = (string) $request->url();
            if (str_contains($url, '/marketing/getlink')) {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
                $sent[] = [$q['subId1'] ?? null, $q['subId2'] ?? null];

                return Http::response(['data' => ['urlBatchGetLinkInfoList' => [[
                    'originalUrl' => 'x', 'productId' => '123456789', 'productName' => null,
                    'regularPromotionLink' => 'https://c.lazada.vn/t/c.X', 'regularCommission' => '8.5%',
                ]]], 'success' => true], 200);
            }

            return Http::response(['data' => ['productList' => []], 'success' => true], 200);
        });

        $post = fn (string $u) => $this->actingAs($this->user)->postJson('/link-requests', ['original_url' => $u])->assertOk();

        $post('https://www.lazada.vn/products/ao-i123456789-s456.html');
        $this->enable('lazada');
        $post('https://www.lazada.vn/products/quan-i987654321-s111.html');

        $this->assertSame([(string) $this->user->id, 'khach1'], $sent[0]);
        $this->assertSame([$this->subIds->codeFor($this->user), 'web'], $sent[1]);
    }
}
