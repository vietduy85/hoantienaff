<?php

namespace Tests\Feature;

use App\Jobs\PostReelQueueViaApi;
use App\Models\LinkRequest;
use App\Models\SocialReel;
use App\Models\SocialReelComment;
use App\Models\User;
use App\Services\Social\MetaGraphClient;
use App\Services\Social\ReelBotService;
use App\Services\Social\ReelCommentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Chế độ đăng "API Facebook": máy chủ tự đăng hàng chờ qua Graph API theo nhịp / giới hạn ngày. */
class ReelApiModeTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.meta.reels_enabled' => true,
            'services.meta.reels_mode' => 'queue',
            'services.meta.graph_url' => 'https://graph.test',
            'services.meta.graph_version' => 'v23.0',
            'services.meta.page_id' => '111',
            'services.meta.page_token' => 'page-token',
            'app.link_enrich_via_queue' => true,
        ]);
        Queue::fake();

        SocialReel::create(['platform' => SocialReel::FACEBOOK, 'media_id' => '9001', 'permalink' => 'https://www.facebook.com/reel/9001', 'is_active' => true, 'verified_at' => now()]);
    }

    private function queue(int $n): void
    {
        $user = User::factory()->create();
        for ($k = 0; $k < $n; $k++) {
            $i = ++$this->seq;
            app(ReelCommentService::class)->commentForLink(LinkRequest::create([
                'user_id' => $user->id, 'original_url' => 'https://shopee.vn/product/1/'.$i, 'platform' => 'Shopee',
                'affiliate_url' => 'https://s.shopee.vn/aff'.$i, 'status' => 'completed', 'product_name' => 'Sản phẩm '.$i, 'item_id' => (string) (100 + $i),
            ]), 'facebook');
        }
    }

    private function postApi(): array
    {
        return app(ReelBotService::class)->postViaApi(app(MetaGraphClient::class));
    }

    public function test_api_mode_posts_batch_respects_interval_and_daily_cap(): void
    {
        Http::fake(['graph.test/*' => Http::response(['id' => '9001_1'])]);
        $bot = app(ReelBotService::class);

        $this->queue(1);
        $this->assertSame('idle', $this->postApi()['action'], 'chưa bật API thì không đăng');
        Queue::assertNothingPushed();

        $bot->configure(ReelBotService::API, 60, 2);
        Queue::assertPushedOn('link-enrich', PostReelQueueViaApi::class);

        $first = $this->postApi();
        $this->assertSame('post', $first['action']);
        $this->assertTrue($first['ok']);
        Http::assertSent(fn ($r) => $r->url() === 'https://graph.test/v23.0/9001/comments' && str_contains($r['message'], 'https://s.shopee.vn/aff1'));

        $row = SocialReelComment::firstOrFail();
        $this->assertSame(SocialReelComment::PUBLISHED, $row->status);
        $this->assertSame('9001_1', $row->platform_comment_id);

        $this->queue(1);
        $this->assertSame('wait', $this->postApi()['action'], 'chưa đủ nhịp cách nhau');

        $this->travel(61)->seconds();
        $this->assertSame('post', $this->postApi()['action']);

        $this->queue(1);
        $this->travel(61)->seconds();
        $this->assertSame('wait', $this->postApi()['action'], 'đủ 2 comment / ngày');
        Http::assertSentCount(2);

        // Bot trình duyệt không nhận việc khi đang ở chế độ API.
        $this->assertStringContainsString('API', $bot->next()['reason']);
    }

    public function test_token_error_requeues_batch_and_falls_back_to_manual(): void
    {
        Http::fake(['graph.test/*' => Http::response(['error' => ['message' => 'Any of the pages_read_engagement ... permission(s) must be granted', 'code' => 190]], 400)]);
        $bot = app(ReelBotService::class);
        $bot->configure(ReelBotService::API, 30, 10);
        $this->queue(1);

        $result = $this->postApi();

        $this->assertFalse($result['ok']);
        $this->assertSame(SocialReelComment::PENDING, SocialReelComment::firstOrFail()->status, 'chưa đăng thì trả về hàng chờ');
        $this->assertSame(ReelBotService::MANUAL, $bot->mode());
        $this->assertStringContainsString('code 190', (string) $bot->state()['paused_reason']);
    }

    public function test_network_error_retries_before_pausing(): void
    {
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('down'));
        $bot = app(ReelBotService::class);
        $bot->configure(ReelBotService::API, 30, 10);
        $this->queue(1);

        $this->postApi();
        $this->assertSame(ReelBotService::API, $bot->mode(), 'lỗi mạng 1 lần: vẫn giữ chế độ API');
        $this->postApi();
        $this->postApi();
        $this->assertSame(ReelBotService::MANUAL, $bot->mode(), 'lỗi '.ReelBotService::MAX_FAILURES.' lần liên tiếp thì dừng');
        $this->assertSame(SocialReelComment::PENDING, SocialReelComment::firstOrFail()->status);
    }

    public function test_job_reschedules_itself_while_queue_has_work(): void
    {
        Http::fake(['graph.test/*' => Http::response(['id' => '9001_1'])]);
        app(ReelBotService::class)->configure(ReelBotService::API, 45, 10);
        $this->queue(2);
        Queue::fake();

        app()->call([new PostReelQueueViaApi, 'handle']);
        Queue::assertPushed(PostReelQueueViaApi::class, fn ($job) => $job->queue === 'link-enrich' && $job->delay !== null);

        Queue::fake();
        SocialReelComment::query()->update(['status' => SocialReelComment::PUBLISHED]);
        $this->travel(46)->seconds();
        app()->call([new PostReelQueueViaApi, 'handle']);
        Queue::assertNothingPushed();
    }

    public function test_admin_switches_to_api_mode_only_when_connected(): void
    {
        Role::findOrCreate('Admin', 'web');
        $admin = User::factory()->create();
        $admin->assignRole('Admin');
        $form = ['mode' => 'api', 'interval' => 60, 'daily_cap' => 20];

        config(['services.meta.page_token' => null]);
        $this->actingAs($admin)->put(route('admin.social-reels.bot'), $form)->assertSessionHas('error');
        $this->assertSame(ReelBotService::MANUAL, app(ReelBotService::class)->mode());

        config(['services.meta.page_token' => 'page-token']);
        $this->actingAs($admin)->put(route('admin.social-reels.bot'), $form)->assertSessionHas('success');
        $this->assertSame(ReelBotService::API, app(ReelBotService::class)->mode());

        $this->actingAs($admin)->get(route('admin.social-reels.queue'))->assertOk()
            ->assertSee('<option value="api" selected', false)
            ->assertSee('data-testid="api-mode-note"', false);
        $this->actingAs($admin)->getJson(route('admin.social-reels.queue-status'))->assertJsonPath('bot.mode', 'api');
    }
}
