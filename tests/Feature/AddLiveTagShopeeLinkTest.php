<?php

namespace Tests\Feature;

use App\Models\LinkRequest;
use App\Models\Setting;
use App\Models\User;
use App\Services\AffiliateCacheService;
use App\Services\ProductDataService;
use App\Services\UrlResolverService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Tạo link Shopee bằng API AddLiveTag (tùy chọn trong cấu hình admin), luôn có đường lui về an_redir. */
class AddLiveTagShopeeLinkTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'addlivetag.com/api/v1/shopee-link.php*';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config([
            'services.addlivetag.api_key' => 'test-key',
            'services.addlivetag.shopee_link_url' => 'https://addlivetag.com/api/v1/shopee-link.php',
        ]);

        $this->user = User::factory()->create(['username' => 'testuser']);

        Setting::set('affiliate.dashboard.strategy', 'direct');
        Setting::set('affiliate.direct.shopee_affiliate_id', '12345');
        Setting::set('affiliate.direct.resolve_shortlink', 'false');
        Setting::set('affiliate.shopee.link_source', 'addlivetag');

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

    private function apiOk(string $short = 'https://s.shopee.vn/AbC123xyz', string $aff = '12345'): array
    {
        return ['ok' => true, 'account' => ['id' => 1, 'aff_id' => $aff],
            'data' => [['input' => 'x', 'ok' => true, 'type' => 'shopee', 'short_link' => $short, 'long_link' => 'https://shopee.vn/x', 'error' => '']]];
    }

    private function create(string $url = 'https://shopee.vn/product/100/200')
    {
        return $this->actingAs($this->user)->postJson('/link-requests', ['original_url' => $url]);
    }

    #[Test]
    public function uses_api_short_link_with_user_subid_and_key_header(): void
    {
        Http::fake([self::API => Http::response($this->apiOk())]);

        $this->create()->assertOk()->assertJsonPath('affiliate_url', 'https://s.shopee.vn/AbC123xyz');

        $this->assertSame('https://s.shopee.vn/AbC123xyz', LinkRequest::first()->affiliate_url);
        Http::assertSent(function (Request $r) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

            return $r->hasHeader('X-API-Key', 'test-key')
                && ($q['sub1'] ?? null) === 'testuser'
                && ($q['url'] ?? null) === 'https://shopee.vn/product/100/200';
        });
    }

    #[Test]
    public function falls_back_to_an_redir_when_api_account_differs_from_configured_affiliate_id(): void
    {
        Http::fake([self::API => Http::response($this->apiOk(aff: '99999'))]);

        $this->create()->assertOk();

        $url = LinkRequest::first()->affiliate_url;
        $this->assertStringStartsWith('https://s.shopee.vn/an_redir?', $url);
        $this->assertStringContainsString('affiliate_id=12345', $url);
        $this->assertStringContainsString('sub_id=testuser', $url);
    }

    #[Test]
    public function api_http_error_falls_back_and_breaker_skips_api_on_next_request(): void
    {
        Http::fake([self::API => Http::response(['ok' => false, 'error' => 'boom'], 500)]);

        $this->create()->assertOk();
        $this->assertStringStartsWith('https://s.shopee.vn/an_redir?', LinkRequest::latest('id')->first()->affiliate_url);

        $this->create('https://shopee.vn/product/300/400')->assertOk();
        $this->assertStringStartsWith('https://s.shopee.vn/an_redir?', LinkRequest::latest('id')->first()->affiliate_url);

        Http::assertSentCount(1); // lần 2 không gọi API nữa trong thời gian breaker
    }

    #[Test]
    public function rate_limited_429_uses_the_long_link_and_pauses_the_api_for_retry_after(): void
    {
        Http::fake([self::API => Http::response(['ok' => false, 'error' => 'rate_limited'], 429, ['Retry-After' => '120'])]);

        // Quá giới hạn: link vẫn tạo được, dùng link dài đúng affiliate_id và sub_id.
        $this->create()->assertOk()->assertJson(['success' => true]);
        $first = LinkRequest::latest('id')->first();
        $this->assertStringStartsWith('https://s.shopee.vn/an_redir?', $first->affiliate_url);
        $this->assertStringContainsString('affiliate_id=12345', $first->affiliate_url);
        $this->assertStringContainsString('sub_id=testuser', $first->affiliate_url);
        $this->assertSame('completed', $first->status);

        // Trong thời gian Retry-After không gọi API thêm (tránh tăng số lần bị 429).
        $this->create('https://shopee.vn/product/300/400')->assertOk();
        Http::assertSentCount(1);

        // Breaker kéo dài theo Retry-After (120 giây), không chỉ 60 giây mặc định.
        $this->travel(90)->seconds();
        $this->create('https://shopee.vn/product/500/600')->assertOk();
        Http::assertSentCount(1);

        $this->travel(40)->seconds();
        $this->create('https://shopee.vn/product/700/800')->assertOk();
        Http::assertSentCount(2);
    }

    #[Test]
    public function api_exception_falls_back(): void
    {
        Http::fake([self::API => fn () => throw new \Illuminate\Http\Client\ConnectionException('timeout')]);

        $this->create()->assertOk();

        $this->assertStringStartsWith('https://s.shopee.vn/an_redir?', LinkRequest::first()->affiliate_url);
    }

    #[Test]
    public function per_url_error_falls_back_without_tripping_the_breaker(): void
    {
        Http::fake([self::API => Http::sequence()
            ->push(['ok' => true, 'account' => ['aff_id' => '12345'], 'data' => [['ok' => false, 'short_link' => '', 'error' => 'unsupported_url']]])
            ->push($this->apiOk())]);

        $this->create()->assertOk();
        $this->assertStringStartsWith('https://s.shopee.vn/an_redir?', LinkRequest::first()->affiliate_url);

        $this->create('https://shopee.vn/product/300/400')->assertOk();
        $this->assertSame('https://s.shopee.vn/AbC123xyz', LinkRequest::latest('id')->first()->affiliate_url);
    }

    #[Test]
    public function subid_with_special_characters_never_goes_through_api(): void
    {
        Http::fake([self::API => Http::response($this->apiOk())]);
        $this->user->update(['username' => 'test_user']);

        $this->create()->assertOk();

        $url = LinkRequest::first()->affiliate_url;
        $this->assertStringContainsString('sub_id=test_user', $url);
        Http::assertNothingSent();
    }

    #[Test]
    public function default_source_does_not_call_api(): void
    {
        Setting::set('affiliate.shopee.link_source', 'self');
        Http::fake();

        $this->create()->assertOk();

        $this->assertStringStartsWith('https://s.shopee.vn/an_redir?', LinkRequest::first()->affiliate_url);
        Http::assertNothingSent();
    }

    #[Test]
    public function missing_api_key_does_not_call_api(): void
    {
        config(['services.addlivetag.api_key' => '']);
        Http::fake();

        $this->create()->assertOk();

        $this->assertStringStartsWith('https://s.shopee.vn/an_redir?', LinkRequest::first()->affiliate_url);
        Http::assertNothingSent();
    }

    #[Test]
    public function admin_can_choose_source_and_old_forms_keep_current_value(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        Role::create(['name' => 'Admin']);
        $admin = User::factory()->create(['username' => 'admin']);
        $admin->assignRole('Admin');

        $base = ['extension_enabled' => 'false', 'dashboard_strategy' => 'direct', 'admin_strategy' => 'direct', 'affiliate_id' => '12345', 'resolve' => 'false'];

        $this->actingAs($admin)->put(route('admin.affiliate-config.update'), $base + ['shopee_link_source' => 'self'])->assertRedirect();
        $this->assertSame('self', Setting::get('affiliate.shopee.link_source'));

        $this->actingAs($admin)->put(route('admin.affiliate-config.update'), $base + ['shopee_link_source' => 'addlivetag'])->assertRedirect();
        $this->assertSame('addlivetag', Setting::get('affiliate.shopee.link_source'));

        // form cũ không gửi trường này: giữ nguyên
        $this->actingAs($admin)->put(route('admin.affiliate-config.update'), $base)->assertRedirect();
        $this->assertSame('addlivetag', Setting::get('affiliate.shopee.link_source'));

        // giá trị lạ bị từ chối
        $this->actingAs($admin)->put(route('admin.affiliate-config.update'), $base + ['shopee_link_source' => 'xyz'])->assertSessionHasErrors('shopee_link_source');

        $this->actingAs($admin)->get(route('admin.affiliate-config.index'))->assertOk()->assertSee('API AddLiveTag');
    }
}
