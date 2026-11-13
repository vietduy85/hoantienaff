<?php

namespace Tests\Feature;

use App\Models\AffiliateAccount;
use App\Models\LinkRequest;
use App\Models\SocialReel;
use App\Models\SocialReelComment;
use App\Models\Setting;
use App\Models\User;
use App\Services\AffiliateCacheService;
use App\Services\ProductDataService;
use App\Services\Social\ReelCommentService;
use App\Services\UrlResolverService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Khi dán link Shopee: tạo link thường + link riêng cho Reels Facebook / Instagram,
 * mỗi link dùng Affiliate ID của đúng kênh; comment Reels đăng link của kênh tương ứng.
 */
class AffiliateChannelLinksTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'addlivetag.com/api/v1/shopee-link.php*';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config([
            'services.meta.reels_enabled' => true,
            'services.meta.reels_mode' => 'queue',
        ]);

        $this->user = User::factory()->create(['username' => 'member01']);

        Setting::set('affiliate.dashboard.strategy', 'direct');
        Setting::set('affiliate.direct.shopee_affiliate_id', '11111');
        Setting::set('affiliate.direct.resolve_shortlink', 'false');
        config(['app.affiliate_timing' => false]);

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

    /** @param  array<int, string>  $platforms */
    private function account(array $platforms, string $id, bool $default = true): AffiliateAccount
    {
        $account = AffiliateAccount::create([
            'platform' => $platforms[0],
            'name' => 'TK '.$id,
            'external_id' => $id,
            'is_active' => true,
        ]);
        $account->syncPlatforms($platforms, $default ? $platforms : []);

        return $account;
    }

    private function create(array $extra = []): LinkRequest
    {
        $response = $this->actingAs($this->user)->postJson('/link-requests', [
            'original_url' => 'https://shopee.vn/Probe-i.37528463.25467355711',
        ] + $extra);

        $response->assertOk()->assertJson(['success' => true]);

        return LinkRequest::findOrFail($response->json('request_id'));
    }

    /**
     * API AddLiveTag giả: link ngắn riêng cho từng `aff_id` được yêu cầu (`https://s.shopee.vn/S{aff_id}`).
     * ID trong $noCookie giống tài khoản chưa có cookie ở AddLiveTag: 404 no_cookie_account.
     *
     * @param  list<string>  $noCookie
     */
    private function enableAddLiveTag(array $noCookie = []): void
    {
        config([
            'services.addlivetag.api_key' => 'test-key',
            'services.addlivetag.shopee_link_url' => 'https://addlivetag.com/api/v1/shopee-link.php',
        ]);
        Setting::set('affiliate.shopee.link_source', 'addlivetag');

        Http::fake([self::API => function (Request $request) use ($noCookie) {
            $aff = (string) ($request->data()['aff_id'] ?? '99999');

            if (in_array($aff, $noCookie, true)) {
                return Http::response(['ok' => false, 'error' => 'no_cookie_account'], 404);
            }

            return Http::response([
                'ok' => true,
                'account' => ['id' => 1, 'aff_id' => $aff],
                'data' => [['ok' => true, 'type' => 'shopee', 'short_link' => 'https://s.shopee.vn/S'.$aff, 'long_link' => 'https://shopee.vn/x', 'error' => '']],
            ]);
        }]);
    }

    #[Test]
    public function creates_a_separate_link_per_reel_channel_with_the_channel_affiliate_id(): void
    {
        $this->account(['shopee'], '22222');
        $facebookAccount = $this->account(['facebook'], '33333');
        $this->account(['instagram'], '44444');

        $link = $this->create();

        $this->assertStringContainsString('affiliate_id=22222', $link->affiliate_url);
        $this->assertSame(['facebook', 'instagram'], array_keys($link->channel_links));

        $facebook = $link->channel_links['facebook'];
        $instagram = $link->channel_links['instagram'];
        $this->assertStringContainsString('affiliate_id=33333', $facebook['url']);
        $this->assertStringContainsString('affiliate_id=44444', $instagram['url']);

        // Cùng sản phẩm và cùng Sub ID: đơn vẫn quy về đúng người dùng.
        foreach ([$link->affiliate_url, $facebook['url'], $instagram['url']] as $url) {
            $this->assertStringContainsString('sub_id=member01', $url);
            $this->assertStringContainsString(rawurlencode('https://shopee.vn/Probe-i.37528463.25467355711'), $url);
        }

        $this->assertSame($facebookAccount->id, $facebook['account_id']);
    }

    #[Test]
    public function fast_mode_also_creates_channel_links(): void
    {
        $this->account(['shopee'], '22222');
        $this->account(['facebook'], '33333');

        $link = $this->create(['fast_mode' => 1]);

        $this->assertStringContainsString('affiliate_id=33333', $link->channel_links['facebook']['url']);
        $this->assertArrayNotHasKey('instagram', $link->channel_links);
    }

    #[Test]
    public function no_channel_ids_means_no_extra_links_and_unchanged_behaviour(): void
    {
        $this->account(['shopee'], '22222');

        $link = $this->create();

        $this->assertNull($link->channel_links);
        $this->assertStringContainsString('affiliate_id=22222', $link->affiliate_url);
        $this->assertSame($link->affiliate_url, $link->urlForChannel('facebook'));
    }

    #[Test]
    public function channel_using_the_same_id_as_the_normal_link_gets_no_separate_link(): void
    {
        $this->account(['shopee', 'facebook'], '22222');

        $link = $this->create();

        $this->assertNull($link->channel_links);
    }

    #[Test]
    public function an_id_assigned_to_the_user_overrides_the_channel_default(): void
    {
        $this->account(['shopee'], '22222');
        $this->account(['facebook'], '33333');
        $mine = $this->account(['facebook'], '55555', false);
        DB::table('affiliate_account_user')->insert([
            'user_id' => $this->user->id, 'platform' => 'facebook', 'affiliate_account_id' => $mine->id,
        ]);

        $link = $this->create();

        $this->assertStringContainsString('affiliate_id=55555', $link->channel_links['facebook']['url']);
    }

    #[Test]
    public function a_disabled_channel_id_falls_back_to_the_normal_link(): void
    {
        $this->account(['shopee'], '22222');
        $fb = $this->account(['facebook'], '33333');
        $fb->update(['is_active' => false]);

        $this->assertNull($this->create()->channel_links);
    }

    #[Test]
    public function addlivetag_is_called_once_per_distinct_id_with_aff_id_and_every_link_is_short(): void
    {
        $this->account(['shopee'], '22222');
        $this->account(['facebook'], '33333');
        $this->account(['instagram'], '44444');
        $this->enableAddLiveTag();

        $link = $this->create();

        // 3 ID khác nhau ⇒ 3 lần gọi, mỗi lần kèm aff_id của ID đó và sub1 của người dùng.
        Http::assertSentCount(3);
        foreach (['22222', '33333', '44444'] as $aff) {
            Http::assertSent(fn (Request $r) => ($r->data()['aff_id'] ?? null) === $aff && ($r->data()['sub1'] ?? '') !== '');
        }

        $this->assertSame('https://s.shopee.vn/S22222', $link->affiliate_url);
        $this->assertSame('https://s.shopee.vn/S33333', $link->channel_links['facebook']['url']);
        $this->assertSame('https://s.shopee.vn/S44444', $link->channel_links['instagram']['url']);
    }

    #[Test]
    public function channels_sharing_one_id_reuse_a_single_api_call(): void
    {
        $this->account(['shopee'], '22222');
        $this->account(['facebook', 'instagram'], '33333');
        $this->enableAddLiveTag();

        $link = $this->create();

        Http::assertSentCount(2); // 22222 và 33333; Instagram dùng lại kết quả của Facebook
        $this->assertSame('https://s.shopee.vn/S33333', $link->channel_links['facebook']['url']);
        $this->assertSame('https://s.shopee.vn/S33333', $link->channel_links['instagram']['url']);
    }

    #[Test]
    public function an_id_without_cookie_at_addlivetag_falls_back_to_a_long_link_without_blocking_the_others(): void
    {
        $this->account(['shopee'], '22222');
        $this->account(['facebook'], '33333');
        $this->account(['instagram'], '44444');
        $this->enableAddLiveTag(noCookie: ['33333']);

        $link = $this->create();

        // Facebook (33333) không có cookie ⇒ link an_redir đầy đủ, đúng affiliate_id; ID khác vẫn là link ngắn.
        $this->assertStringContainsString('an_redir', $link->channel_links['facebook']['url']);
        $this->assertStringContainsString('affiliate_id=33333', $link->channel_links['facebook']['url']);
        $this->assertSame('https://s.shopee.vn/S22222', $link->affiliate_url);
        $this->assertSame('https://s.shopee.vn/S44444', $link->channel_links['instagram']['url']);
    }

    #[Test]
    public function a_short_link_for_another_account_is_never_accepted(): void
    {
        $this->account(['shopee'], '22222');
        $this->account(['facebook'], '33333');
        config([
            'services.addlivetag.api_key' => 'test-key',
            'services.addlivetag.shopee_link_url' => 'https://addlivetag.com/api/v1/shopee-link.php',
        ]);
        Setting::set('affiliate.shopee.link_source', 'addlivetag');
        // API bỏ qua aff_id và luôn trả tài khoản 22222 (vd bản API cũ).
        Http::fake([self::API => Http::response([
            'ok' => true,
            'account' => ['id' => 1, 'aff_id' => '22222'],
            'data' => [['ok' => true, 'type' => 'shopee', 'short_link' => 'https://s.shopee.vn/Only22222', 'long_link' => 'x', 'error' => '']],
        ])]);

        $link = $this->create();

        $this->assertSame('https://s.shopee.vn/Only22222', $link->affiliate_url);
        $this->assertStringContainsString('an_redir', $link->channel_links['facebook']['url']);
        $this->assertStringContainsString('affiliate_id=33333', $link->channel_links['facebook']['url']);
    }

    #[Test]
    public function a_network_error_during_parallel_calls_falls_back_to_long_links_and_trips_the_breaker(): void
    {
        $this->account(['shopee'], '22222');
        $this->account(['facebook'], '33333');
        config([
            'services.addlivetag.api_key' => 'test-key',
            'services.addlivetag.shopee_link_url' => 'https://addlivetag.com/api/v1/shopee-link.php',
        ]);
        Setting::set('affiliate.shopee.link_source', 'addlivetag');
        Http::fake([self::API => fn () => throw new \Illuminate\Http\Client\ConnectionException('timeout')]);

        $link = $this->create();

        // Các ID gọi song song đều lỗi mạng ⇒ link an_redir đúng ID, link vẫn tạo xong.
        $this->assertStringContainsString('affiliate_id=22222', $link->affiliate_url);
        $this->assertStringContainsString('an_redir', $link->channel_links['facebook']['url']);
        $this->assertStringContainsString('affiliate_id=33333', $link->channel_links['facebook']['url']);
        $this->assertTrue(Cache::has('addlivetag_shopee_link_breaker'));
    }
    #[Test]
    public function reels_comment_posts_the_link_of_its_own_channel(): void
    {
        $this->account(['shopee'], '22222');
        $this->account(['facebook'], '33333');
        $this->account(['instagram'], '44444');

        $link = $this->create();
        $link->update(['product_name' => 'Sản phẩm thử']);

        foreach (['facebook', 'instagram'] as $i => $channel) {
            SocialReel::create([
                'platform' => $channel, 'media_id' => '90'.$i, 'permalink' => 'https://example.test/reel/'.$i,
                'is_active' => true, 'verified_at' => now(),
            ]);
            app(ReelCommentService::class)->commentForLink($link->fresh(), $channel);
        }

        $facebookMessage = SocialReelComment::where('platform', 'facebook')->value('message');
        $instagramMessage = SocialReelComment::where('platform', 'instagram')->value('message');

        $this->assertStringContainsString('affiliate_id=33333', $facebookMessage);
        $this->assertStringNotContainsString('affiliate_id=44444', $facebookMessage);
        $this->assertStringContainsString('affiliate_id=44444', $instagramMessage);
        $this->assertStringNotContainsString('affiliate_id=22222', $instagramMessage);
    }

    #[Test]
    public function reels_comment_falls_back_to_the_normal_link_for_links_without_channel_links(): void
    {
        $link = LinkRequest::create([
            'user_id' => $this->user->id,
            'original_url' => 'https://shopee.vn/product/1/2',
            'platform' => 'Shopee',
            'affiliate_url' => 'https://s.shopee.vn/legacy',
            'status' => 'completed',
            'product_name' => 'Cũ',
            'item_id' => '102',
        ]);
        SocialReel::create([
            'platform' => 'facebook', 'media_id' => '901', 'permalink' => 'https://example.test/reel/1',
            'is_active' => true, 'verified_at' => now(),
        ]);

        app(ReelCommentService::class)->commentForLink($link, 'facebook');

        $this->assertStringContainsString('https://s.shopee.vn/legacy', SocialReelComment::value('message'));
    }
}
