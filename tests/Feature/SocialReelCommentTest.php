<?php

namespace Tests\Feature;

use App\Models\LinkRequest;
use App\Models\SocialReel;
use App\Models\SocialReelComment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SocialReelCommentTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.meta.reels_enabled' => true,
            'services.meta.graph_url' => 'https://graph.test',
            'services.meta.graph_version' => 'v23.0',
            'services.meta.page_id' => '111',
            'services.meta.page_token' => 'page-token',
            'services.meta.ig_user_id' => '222',
            'services.meta.ig_token' => null,
            'services.meta.daily_limit_per_user' => 20,
            'services.meta.reels_mode' => 'api',
        ]);

        $this->user = User::factory()->create();
    }

    private function link(array $overrides = []): LinkRequest
    {
        return LinkRequest::create(array_merge([
            'user_id' => $this->user->id,
            'original_url' => 'https://shopee.vn/product/1/2',
            'platform' => 'Shopee',
            'affiliate_url' => 'https://s.shopee.vn/abc',
            'status' => 'completed',
            'product_name' => 'Nồi chiên không dầu 5L',
        ], $overrides));
    }

    private function reel(array $overrides = []): SocialReel
    {
        return SocialReel::create(array_merge([
            'platform' => SocialReel::FACEBOOK,
            'media_id' => '9001',
            'permalink' => 'https://www.facebook.com/reel/9001',
            'is_active' => true,
            'verified_at' => now(),
        ], $overrides));
    }

    private function postComment(LinkRequest $link, string $platform = 'facebook')
    {
        return $this->actingAs($this->user)->postJson(route('link-requests.reel-comment', $link), ['platform' => $platform]);
    }

    public function test_comment_is_published_on_owned_reel_and_returns_reel_url(): void
    {
        Http::fake(['graph.test/*' => Http::response(['id' => '9001_555'])]);
        $reel = $this->reel();
        $link = $this->link();

        $this->postComment($link)
            ->assertOk()
            ->assertJson(['ok' => true, 'status' => 'published', 'reel_url' => $reel->permalink]);

        Http::assertSent(function (HttpRequest $request) {
            return $request->url() === 'https://graph.test/v23.0/9001/comments'
                && $request->hasHeader('Authorization', 'Bearer page-token')
                && str_contains($request['message'], 'https://s.shopee.vn/abc')
                && str_contains($request['message'], 'liên kết tiếp thị liên kết')
                && ! str_contains($request->url(), 'page-token');
        });

        $comment = SocialReelComment::firstOrFail();
        $this->assertSame(SocialReelComment::PUBLISHED, $comment->status);
        $this->assertSame('9001_555', $comment->platform_comment_id);
        $this->assertSame(1, $reel->fresh()->usage_count);
    }

    public function test_second_click_does_not_comment_twice(): void
    {
        Http::fake(['graph.test/*' => Http::response(['id' => 'c1'])]);
        $this->reel();
        $link = $this->link();

        $this->postComment($link)->assertOk();
        $this->postComment($link)->assertOk()->assertJson(['status' => 'published']);

        Http::assertSentCount(1);
        $this->assertSame(1, SocialReelComment::count());
    }

    public function test_failed_api_call_is_recorded_and_can_be_retried(): void
    {
        Http::fakeSequence('graph.test/*')
            ->push(['error' => ['message' => '(#200) Permissions error', 'code' => 200]], 403)
            ->push(['id' => 'c2']);
        $this->reel();
        $link = $this->link();

        $this->postComment($link)->assertStatus(422)->assertJson(['ok' => false, 'status' => 'failed']);
        $this->assertSame(SocialReelComment::FAILED, SocialReelComment::firstOrFail()->status);
        $this->assertStringContainsString('Permissions error', SocialReelComment::firstOrFail()->error);

        $this->postComment($link)->assertOk()->assertJson(['status' => 'published']);
        $this->assertSame(1, SocialReelComment::count());
    }

    public function test_keyword_reel_is_preferred_and_unrelated_keyword_reels_are_never_used(): void
    {
        Http::fake(['graph.test/*' => Http::response(['id' => 'c3'])]);
        $this->reel(['media_id' => '1', 'permalink' => 'https://www.facebook.com/reel/1', 'keywords' => 'son môi, mỹ phẩm']);
        $match = $this->reel(['media_id' => '2', 'permalink' => 'https://www.facebook.com/reel/2', 'keywords' => 'nồi chiên']);
        $this->reel(['media_id' => '3', 'permalink' => 'https://www.facebook.com/reel/3']);

        $this->postComment($this->link())->assertJson(['reel_url' => $match->permalink]);

        // Sản phẩm không khớp từ khoá nào: chỉ dùng Reels chung (không từ khoá).
        $this->postComment($this->link(['product_name' => 'Áo thun nam']))
            ->assertJson(['reel_url' => 'https://www.facebook.com/reel/3']);
    }

    public function test_no_usable_reel_returns_message_without_calling_api(): void
    {
        Http::fake();
        $this->reel(['verified_at' => null]);
        $this->reel(['media_id' => '77', 'is_active' => false]);
        $this->reel(['media_id' => '78', 'keywords' => 'son môi']);

        $this->postComment($this->link())->assertStatus(422)->assertJson(['status' => 'no_reel']);

        Http::assertNothingSent();
        $this->assertSame(0, SocialReelComment::count());
    }

    public function test_user_cannot_comment_with_someone_elses_link(): void
    {
        Http::fake();
        $this->reel();
        $other = $this->link(['user_id' => User::factory()->create()->id]);

        $this->postComment($other)->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_disabled_feature_returns_404_and_hides_buttons(): void
    {
        config(['services.meta.reels_enabled' => false]);
        Http::fake();
        $this->reel();

        $this->postComment($this->link())->assertNotFound();
        $this->actingAs($this->user)->get(route('dashboard'))->assertOk()->assertSee('reelPlatforms: [],', false);
        Http::assertNothingSent();
    }

    public function test_dashboard_lists_only_platforms_with_usable_reels(): void
    {
        $this->reel();
        $this->reel(['platform' => SocialReel::INSTAGRAM, 'media_id' => '5', 'verified_at' => null]);

        $this->actingAs($this->user)->get(route('dashboard'))->assertOk()
            ->assertSee('reelPlatforms: '.\Illuminate\Support\Js::from(['facebook']).',', false);
    }

    public function test_daily_limit_blocks_new_comments(): void
    {
        config(['services.meta.daily_limit_per_user' => 1]);
        Http::fake(['graph.test/*' => Http::response(['id' => 'c4'])]);
        $this->reel();

        $this->postComment($this->link())->assertOk();
        $this->postComment($this->link())->assertStatus(422)->assertJson(['status' => 'limited']);
        Http::assertSentCount(1);
    }

    public function test_incomplete_link_is_rejected(): void
    {
        Http::fake();
        $this->reel();

        $this->postComment($this->link(['status' => 'processing', 'affiliate_url' => null]))
            ->assertStatus(422)->assertJson(['status' => 'unavailable']);
        Http::assertNothingSent();
    }

    public function test_instagram_uses_ig_media_endpoint(): void
    {
        Http::fake(['graph.test/*' => Http::response(['id' => 'ig-c'])]);
        $this->reel(['platform' => SocialReel::INSTAGRAM, 'media_id' => '1789', 'permalink' => 'https://www.instagram.com/reel/AbC/']);

        $this->postComment($this->link(), 'instagram')->assertOk()->assertJson(['reel_url' => 'https://www.instagram.com/reel/AbC/']);
        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://graph.test/v23.0/1789/comments');
    }

    public function test_preview_picks_reel_without_commenting_or_writing(): void
    {
        Http::fake();
        $reel = $this->reel();
        $link = $this->link();

        $this->actingAs($this->user)->getJson(route('link-requests.reel-preview', [$link, 'platform' => 'facebook']))
            ->assertOk()
            ->assertJson(['ok' => true, 'reel_id' => $reel->id, 'reel_url' => $reel->permalink]);

        Http::assertNothingSent();
        $this->assertSame(0, SocialReelComment::count());
        $this->assertSame(0, $reel->fresh()->usage_count);
    }

    public function test_preview_reports_unavailable_when_no_reel_or_link_not_ready_or_not_owner(): void
    {
        $link = $this->link();
        $this->actingAs($this->user)->getJson(route('link-requests.reel-preview', [$link, 'platform' => 'facebook']))
            ->assertOk()->assertJson(['ok' => false, 'reel_url' => null]);

        $this->reel();
        $pending = $this->link(['status' => 'pending']);
        $this->actingAs($this->user)->getJson(route('link-requests.reel-preview', [$pending, 'platform' => 'facebook']))
            ->assertOk()->assertJson(['ok' => false]);

        $other = User::factory()->create();
        $this->actingAs($other)->getJson(route('link-requests.reel-preview', [$link, 'platform' => 'facebook']))->assertNotFound();
        $this->actingAs($this->user)->getJson(route('link-requests.reel-preview', [$link, 'platform' => 'bad']))->assertStatus(422);
    }

    public function test_comment_uses_previewed_reel_id_and_ignores_invalid_ones(): void
    {
        Http::fake(['graph.test/*' => Http::response(['id' => 'c1'])]);
        $this->reel(['media_id' => '9001', 'permalink' => 'https://www.facebook.com/reel/9001']);
        $chosen = $this->reel(['media_id' => '9002', 'permalink' => 'https://www.facebook.com/reel/9002']);
        $link = $this->link();

        $this->actingAs($this->user)->postJson(route('link-requests.reel-comment', $link), ['platform' => 'facebook', 'reel_id' => $chosen->id])
            ->assertOk()->assertJson(['reel_url' => $chosen->permalink]);
        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://graph.test/v23.0/9002/comments');

        // Reels thuộc nền tảng khác (hoặc không tồn tại) không được dùng: quay về cách chọn thường.
        $ig = $this->reel(['platform' => SocialReel::INSTAGRAM, 'media_id' => '1789', 'permalink' => 'https://www.instagram.com/reel/AbC/']);
        $link2 = $this->link();
        $this->actingAs($this->user)->postJson(route('link-requests.reel-comment', $link2), ['platform' => 'facebook', 'reel_id' => $ig->id])
            ->assertOk();
        $this->assertSame('facebook', SocialReelComment::where('link_request_id', $link2->id)->firstOrFail()->platform);
        $this->assertNotSame($ig->id, SocialReelComment::where('link_request_id', $link2->id)->value('social_reel_id'));
    }

    public function test_preview_after_comment_returns_the_commented_reel(): void
    {
        Http::fake(['graph.test/*' => Http::response(['id' => 'c1'])]);
        $first = $this->reel(['media_id' => '9001', 'permalink' => 'https://www.facebook.com/reel/9001']);
        $this->reel(['media_id' => '9002', 'permalink' => 'https://www.facebook.com/reel/9002']);
        $link = $this->link();

        $this->postComment($link)->assertOk();
        $used = SocialReelComment::firstOrFail()->reel;

        $this->actingAs($this->user)->getJson(route('link-requests.reel-preview', [$link, 'platform' => 'facebook']))
            ->assertOk()->assertJson(['reel_id' => $used->id, 'reel_url' => $used->permalink]);
    }
}
