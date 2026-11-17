<?php

namespace Tests\Feature;

use App\Models\LinkRequest;
use App\Models\SocialReel;
use App\Models\SocialReelComment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Chế độ hàng chờ: user bấm Reels → link vào hàng chờ, admin gộp và đăng tay, không gọi Meta API. */
class SocialReelQueueTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private SocialReel $reel;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.meta.reels_enabled' => true,
            'services.meta.reels_mode' => 'queue',
            'services.meta.page_id' => null,
            'services.meta.page_token' => null,
            'services.meta.daily_limit_per_user' => 20,
        ]);
        Http::fake();

        $this->user = User::factory()->create();
        $this->reel = SocialReel::create([
            'platform' => SocialReel::FACEBOOK,
            'media_id' => '9001',
            'permalink' => 'https://www.facebook.com/reel/9001',
            'title' => 'Reels deal',
            'is_active' => true,
            'verified_at' => now(),
        ]);
    }

    private function link(array $overrides = []): LinkRequest
    {
        static $n = 0;
        $n++;

        return LinkRequest::create(array_merge([
            'user_id' => $this->user->id,
            'original_url' => 'https://shopee.vn/product/1/'.$n,
            'platform' => 'Shopee',
            'affiliate_url' => 'https://s.shopee.vn/aff'.$n,
            'status' => 'completed',
            'product_name' => 'Sản phẩm '.$n,
            'item_id' => (string) (1000 + $n),
        ], $overrides));
    }

    private function click(LinkRequest $link, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->user)
            ->postJson(route('link-requests.reel-comment', $link), ['platform' => 'facebook']);
    }

    private function admin(): User
    {
        Role::findOrCreate('Admin', 'web');
        $admin = User::factory()->create();
        $admin->assignRole('Admin');

        return $admin;
    }

    public function test_click_queues_link_without_calling_meta_api(): void
    {
        $link = $this->link();

        $this->click($link)->assertOk()
            ->assertJson(['ok' => true, 'status' => 'queued', 'reel_url' => $this->reel->permalink, 'message' => '']);

        Http::assertNothingSent();
        $row = SocialReelComment::firstOrFail();
        $this->assertSame(SocialReelComment::PENDING, $row->status);
        $this->assertSame($link->id, $row->link_request_id);
        $this->assertSame(0, $this->reel->fresh()->usage_count);
    }

    public function test_dashboard_shows_buttons_without_api_token(): void
    {
        $this->actingAs($this->user)->get(route('dashboard'))->assertOk()
            ->assertSee('reelPlatforms: '.\Illuminate\Support\Js::from(['facebook']).',', false);
    }

    public function test_same_link_or_same_user_and_product_is_not_queued_twice(): void
    {
        $first = $this->link(['item_id' => '555']);
        $this->click($first)->assertOk();
        $this->click($first)->assertOk();

        // Cùng user đổi lại link cho cùng sản phẩm (link mới, cùng item_id).
        $again = $this->link(['item_id' => '555']);
        $this->click($again)->assertOk()->assertJson(['ok' => true, 'reel_url' => $this->reel->permalink]);

        // Không có item_id: so theo link gốc.
        $noId1 = $this->link(['item_id' => null, 'original_url' => 'https://shopee.vn/x']);
        $noId2 = $this->link(['item_id' => null, 'original_url' => 'https://shopee.vn/x']);
        $this->click($noId1)->assertOk();
        $this->click($noId2)->assertOk();

        $this->assertSame(2, SocialReelComment::count());
    }

    public function test_already_posted_product_is_not_queued_again_but_other_user_is(): void
    {
        $this->click($this->link(['item_id' => '777']))->assertOk();
        SocialReelComment::query()->update(['status' => SocialReelComment::PUBLISHED]);

        $this->click($this->link(['item_id' => '777']))->assertOk();
        $this->assertSame(1, SocialReelComment::count());

        // User khác cùng sản phẩm vẫn vào hàng chờ (mỗi user một link hoàn tiền riêng).
        $other = User::factory()->create();
        $this->click($this->link(['item_id' => '777', 'user_id' => $other->id]), $other)->assertOk();
        $this->assertSame(2, SocialReelComment::count());
    }

    public function test_queue_page_groups_items_into_one_message_and_mark_posted(): void
    {
        $a = $this->link(['product_name' => 'Nồi chiên không dầu']);
        $b = $this->link(['product_name' => 'Sữa tắm <b>Bioderma</b>']);
        $this->click($a);
        $this->click($b);

        $admin = $this->admin();
        $this->actingAs($admin)->get(route('admin.social-reels.queue'))->assertOk()
            ->assertSee('data-testid="queue-batch"', false)
            ->assertSee('1️⃣ Nồi chiên không dầu')
            ->assertSee($a->affiliate_url)
            ->assertSee($b->affiliate_url)
            ->assertSee('Sữa tắm &lt;b&gt;Bioderma&lt;/b&gt;', false);

        $this->actingAs($admin)->getJson(route('admin.social-reels.queue-status'))
            ->assertOk()->assertJson(['count' => 2]);

        $ids = SocialReelComment::pluck('id')->all();
        $this->actingAs($admin)->post(route('admin.social-reels.queue-posted'), ['ids' => $ids])
            ->assertRedirect(route('admin.social-reels.queue'));

        $this->assertSame(2, SocialReelComment::where('status', SocialReelComment::PUBLISHED)->whereNotNull('published_at')->count());
        $this->assertSame(2, $this->reel->fresh()->usage_count);

        // Bấm lại không cộng trùng lượt dùng.
        $this->actingAs($admin)->post(route('admin.social-reels.queue-posted'), ['ids' => $ids]);
        $this->assertSame(2, $this->reel->fresh()->usage_count);

        $this->actingAs($admin)->get(route('admin.social-reels.queue'))->assertSee('data-testid="queue-empty"', false);
        Http::assertNothingSent();
    }

    public function test_batches_are_split_by_max_size(): void
    {
        // Gọi service trực tiếp (route giới hạn 10 lần bấm/phút).
        $service = app(\App\Services\Social\ReelCommentService::class);
        $service->configurePick('balanced', 20); // quota đủ cho 12 link vào cùng 1 Reels
        for ($i = 0; $i < 12; $i++) {
            $service->commentForLink($this->link(), 'facebook');
        }

        $batches = $service->queueBatches();
        $this->assertSame([10, 2], $batches->map(fn ($b) => $b['items']->count())->all());
        $this->assertStringContainsString('🔟', $batches[0]['message']);
    }

    public function test_admin_sees_alert_and_regular_user_cannot_access_queue(): void
    {
        $this->actingAs($this->admin())->get(route('dashboard'))->assertOk()
            ->assertSee('data-testid="reel-queue-alert"', false);

        $this->actingAs($this->user)->get(route('dashboard'))->assertOk()
            ->assertDontSee('data-testid="reel-queue-alert"', false);
        $this->actingAs($this->user)->get(route('admin.social-reels.queue'))->assertForbidden();
        $this->actingAs($this->user)->getJson(route('admin.social-reels.queue-status'))->assertForbidden();
        $this->actingAs($this->user)->post(route('admin.social-reels.queue-posted'), ['ids' => [1]])->assertForbidden();
    }
}
