<?php

namespace Tests\Feature;

use App\Models\LinkRequest;
use App\Models\SocialReel;
use App\Models\SocialReelComment;
use App\Models\User;
use App\Services\Social\ReelBotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Bot tự đăng hàng chờ comment Reels (tools/reel-bot) và cơ chế tự chuyển về đăng tay. */
class ReelBotTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private SocialReel $reel;

    private string $token;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.meta.reels_enabled' => true,
            'services.meta.reels_mode' => 'queue',
        ]);
        Http::fake();

        $this->user = User::factory()->create();
        $this->reel = SocialReel::create([
            'platform' => SocialReel::FACEBOOK,
            'media_id' => '9001',
            'permalink' => 'https://www.facebook.com/reel/9001',
            'is_active' => true,
            'verified_at' => now(),
        ]);
        $this->token = app(ReelBotService::class)->generateToken();
    }

    private function queue(int $n = 2): void
    {
        for ($k = 1; $k <= $n; $k++) {
            $i = ++$this->seq;
            $link = LinkRequest::create([
                'user_id' => $this->user->id,
                'original_url' => 'https://shopee.vn/product/1/'.$i,
                'platform' => 'Shopee',
                'affiliate_url' => 'https://s.shopee.vn/aff'.$i,
                'status' => 'completed',
                'product_name' => 'Sản phẩm '.$i,
                'item_id' => (string) (100 + $i),
            ]);
            app(\App\Services\Social\ReelCommentService::class)->commentForLink($link, 'facebook');
        }
    }

    private function bot(string $path, array $body = [], ?string $token = null)
    {
        return $this->withToken($token ?? $this->token)->postJson('/api/reel-bot/'.$path, $body);
    }

    private function auto(int $interval = 5, int $cap = 30): void
    {
        app(ReelBotService::class)->configure(ReelBotService::AUTO, $interval, $cap);
    }

    private function admin(string $role = 'Admin'): User
    {
        Role::findOrCreate($role, 'web');
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    public function test_requires_valid_bot_token(): void
    {
        $this->postJson('/api/reel-bot/next')->assertUnauthorized();
        $this->bot('next', [], 'sai-ma')->assertUnauthorized();
        $this->bot('ping')->assertOk()->assertJson(['ok' => true, 'mode' => 'manual']);
    }

    public function test_manual_mode_gives_no_work_but_dry_run_does_and_returns_items(): void
    {
        $this->queue();

        $this->bot('next')->assertOk()->assertJson(['action' => 'idle']);

        $job = $this->bot('next', ['dry_run' => true])->assertOk()->assertJson(['action' => 'post'])->json();
        $this->assertSame(2, SocialReelComment::where('status', SocialReelComment::PUBLISHING)->count());

        $this->bot('report', ['ids' => $job['ids'], 'result' => 'dry_run'])->assertOk();
        $this->assertSame(2, SocialReelComment::where('status', SocialReelComment::PENDING)->count());
        $this->assertSame(0, $this->reel->fresh()->usage_count);
    }

    public function test_auto_mode_posts_one_batch_then_waits_for_interval(): void
    {
        $this->queue();
        $this->auto();

        $job = $this->bot('next')->assertOk()->json();
        $this->assertSame('post', $job['action']);
        $this->assertSame($this->reel->permalink, $job['reel_url']);
        $this->assertStringContainsString('1️⃣ Sản phẩm 1', $job['message']);
        $this->assertStringContainsString('https://s.shopee.vn/aff2', $job['message']);
        $this->assertSame('https://s.shopee.vn/aff1', $job['verify_text']);
        $this->assertSame('Sản phẩm 1', $job['verify_name']);

        $this->bot('report', ['ids' => $job['ids'], 'result' => 'posted'])->assertOk()->assertJson(['mode' => 'auto']);
        $this->assertSame(2, SocialReelComment::where('status', SocialReelComment::PUBLISHED)->count());
        $this->assertSame(2, $this->reel->fresh()->usage_count);

        $this->queue(1);
        $this->bot('next')->assertJson(['action' => 'wait']);

        $this->travel(6)->minutes();
        $this->bot('next')->assertJson(['action' => 'post']);
    }

    public function test_interval_is_in_seconds_and_connection_status_follows_bot_contact(): void
    {
        $this->auto(20);
        $this->queue(1);
        $job = $this->bot('next')->json();
        $this->bot('report', ['ids' => $job['ids'], 'result' => 'posted']);

        $this->queue(1);
        $this->travel(10)->seconds();
        $this->bot('next')->assertJson(['action' => 'wait']);
        $this->travel(11)->seconds();
        $this->bot('next')->assertJson(['action' => 'post']);

        $bot = app(ReelBotService::class);
        $this->assertTrue($bot->online());
        $this->travel(ReelBotService::OFFLINE_AFTER + 1)->seconds();
        $this->assertFalse($bot->online());
    }

    public function test_poll_seconds_is_configurable_and_drives_bot_idle_wait(): void
    {
        $bot = app(ReelBotService::class);
        $this->assertSame(15, $bot->pollSeconds());
        $this->assertSame(90, $bot->offlineAfter());

        $admin = $this->admin();
        $put = fn (array $data) => $this->actingAs($admin)->put(route('admin.social-reels.bot'), $data + ['mode' => 'auto', 'interval' => 20, 'daily_cap' => 30]);

        $put(['poll' => 1])->assertSessionHasErrors('poll');
        $put(['poll' => 61])->assertSessionHasErrors('poll');
        $put(['poll' => 2])->assertRedirect(route('admin.social-reels.queue'));
        $this->assertSame(2, $bot->pollSeconds());
        $this->assertSame(90, $bot->offlineAfter()); // nhịp 2 giây vẫn giữ ngưỡng mất kết nối tối thiểu
        $put(['poll' => 8])->assertRedirect(route('admin.social-reels.queue'));

        $this->assertSame(8, $bot->pollSeconds());
        $this->bot('ping')->assertJson(['config' => ['poll_seconds' => 8]]);
        // Hàng chờ trống: bot được dặn hỏi lại sau đúng nhịp quét.
        $this->bot('next')->assertJson(['action' => 'idle', 'retry_after' => 8]);

        // Không gửi poll thì giữ nguyên.
        $put([])->assertRedirect();
        $this->assertSame(8, $bot->pollSeconds());

        // Nhịp quét thưa hơn thì ngưỡng báo mất kết nối cũng rộng hơn.
        $put(['poll' => 60]);
        $this->assertSame(165, $bot->offlineAfter());

        $this->actingAs($admin)->get(route('admin.social-reels.queue'))->assertOk()
            ->assertSee('data-testid="bot-poll"', false)
            ->assertSee('Quét hàng chờ mỗi (giây)');
    }

    public function test_legacy_minute_setting_is_read_as_seconds(): void
    {
        \App\Models\Setting::set('social.reels.bot_interval_minutes', '2');
        $this->assertSame(120, app(ReelBotService::class)->interval());
    }

    public function test_daily_cap_stops_posting(): void
    {
        $this->auto(1, 1);
        $this->queue(1);
        $job = $this->bot('next')->json();
        $this->bot('report', ['ids' => $job['ids'], 'result' => 'posted']);

        $this->travel(2)->minutes();
        $this->bot('next')->assertJson(['action' => 'wait', 'reason' => 'Đã đủ số comment hôm nay.']);
    }

    public function test_blocked_switches_to_manual_and_returns_items_to_queue(): void
    {
        $this->queue();
        $this->auto();
        $job = $this->bot('next')->json();

        $this->bot('report', ['ids' => $job['ids'], 'result' => 'blocked', 'error' => 'checkpoint'])
            ->assertOk()->assertJson(['mode' => 'manual']);

        $this->assertSame(2, SocialReelComment::where('status', SocialReelComment::PENDING)->count());
        $this->assertStringContainsString('checkpoint', app(ReelBotService::class)->state()['paused_reason']);
        $this->bot('next')->assertJson(['action' => 'idle']);
    }

    public function test_uncertain_keeps_items_for_admin_check_and_admin_can_requeue_or_mark_posted(): void
    {
        $this->queue();
        $this->auto();
        $job = $this->bot('next')->json();
        $this->bot('report', ['ids' => $job['ids'], 'result' => 'uncertain', 'error' => 'không thấy comment'])
            ->assertJson(['mode' => 'manual']);

        $this->assertSame(2, SocialReelComment::where('status', SocialReelComment::PUBLISHING)->count());

        $admin = $this->admin();
        $this->actingAs($admin)->get(route('admin.social-reels.queue'))->assertOk()
            ->assertSee('data-testid="queue-in-progress"', false)
            ->assertSee('data-testid="bot-paused"', false);

        $this->actingAs($admin)->post(route('admin.social-reels.queue-requeue'), ['ids' => [$job['ids'][0]]]);
        $this->actingAs($admin)->post(route('admin.social-reels.queue-posted'), ['ids' => [$job['ids'][1]]]);

        $this->assertSame(SocialReelComment::PENDING, SocialReelComment::find($job['ids'][0])->status);
        $this->assertSame(SocialReelComment::PUBLISHED, SocialReelComment::find($job['ids'][1])->status);
    }

    public function test_repeated_failures_pause_the_bot(): void
    {
        $this->queue(1);
        $this->auto();

        for ($i = 0; $i < ReelBotService::MAX_FAILURES; $i++) {
            $job = $this->bot('next')->assertJson(['action' => 'post'])->json();
            $this->bot('report', ['ids' => $job['ids'], 'result' => 'failed', 'error' => 'không thấy ô bình luận']);
        }

        $this->assertSame(ReelBotService::MANUAL, app(ReelBotService::class)->mode());
        $this->assertSame(SocialReelComment::PENDING, SocialReelComment::firstOrFail()->status);
    }

    public function test_admin_sets_page_and_profile_and_bot_receives_them(): void
    {
        $admin = $this->admin();
        $route = route('admin.social-reels.bot-target');

        foreach (['../evil', 'Bad Name', 'a/b', str_repeat('a', 31)] as $bad) {
            $this->actingAs($admin)->put($route, ['page_name' => 'Page Hai', 'profile' => $bad])->assertSessionHasErrors('profile');
        }
        $this->actingAs($admin)->put($route, ['page_name' => "Dòng 1\nDòng 2", 'profile' => 'page2'])->assertSessionHasErrors('page_name');
        $this->assertSame('default', app(ReelBotService::class)->profile());

        $this->actingAs($admin)->put($route, ['page_name' => '  Page Hai  ', 'profile' => 'page2'])
            ->assertRedirect(route('admin.social-reels.queue'))->assertSessionHas('success');

        $this->bot('ping', ['page' => 'Page Hai', 'profile' => 'page2'])->assertOk()
            ->assertJson(['config' => ['page_name' => 'Page Hai', 'profile' => 'page2']]);
        $this->bot('next')->assertJson(['config' => ['page_name' => 'Page Hai', 'profile' => 'page2']]);

        $status = app(ReelBotService::class)->status();
        $this->assertSame('Page Hai', $status['active_page']);
        $this->assertSame('page2', $status['active_profile']);

        $operator = $this->admin('Operator');
        $this->actingAs($operator)->put($route, ['page_name' => 'X', 'profile' => 'x'])->assertForbidden();
        $this->actingAs($operator)->post(route('admin.social-reels.bot-command'), ['type' => 'restart'])->assertForbidden();
        $this->assertSame('Page Hai', app(ReelBotService::class)->pageName());
    }

    public function test_admin_commands_reach_bot_once_and_progress_is_reported(): void
    {
        $admin = $this->admin();
        $route = route('admin.social-reels.bot-command');

        $this->actingAs($admin)->post($route, ['type' => 'format-disk'])->assertSessionHasErrors('type');

        $this->actingAs($admin)->post($route, ['type' => 'login'])->assertSessionHas('success');
        // Lệnh trước chưa xong thì không gửi thêm.
        $this->actingAs($admin)->post($route, ['type' => 'restart'])->assertSessionHas('error');

        $command = $this->bot('next')->assertJson(['command' => ['type' => 'login', 'status' => 'pending']])->json('command');

        $this->bot('command', ['id' => 'khac-id', 'status' => 'done'])->assertOk();
        $this->assertSame('pending', app(ReelBotService::class)->command()['status'], 'sai id thì bỏ qua');

        $this->bot('command', ['id' => $command['id'], 'status' => 'running', 'message' => 'Đã mở trình duyệt'])->assertOk();
        $this->bot('next')->assertJson(['command' => null]);
        $this->actingAs($admin)->getJson(route('admin.social-reels.queue-status'))
            ->assertJson(['bot' => ['command' => ['type' => 'login', 'status' => 'running', 'message' => 'Đã mở trình duyệt']]]);

        $this->bot('command', ['id' => $command['id'], 'status' => 'done'])->assertOk();
        $this->bot('command', ['id' => $command['id'], 'status' => 'hack'])->assertStatus(422);

        // Xong thì gửi được lệnh mới.
        $this->actingAs($admin)->post($route, ['type' => 'restart'])->assertSessionHas('success');
        $this->bot('next')->assertJson(['command' => ['type' => 'restart']]);

        $this->bot('command', ['id' => $command['id'], 'status' => 'done'], 'sai-ma')->assertUnauthorized();
    }

    public function test_restart_message_turns_into_finished_once_the_new_bot_connects(): void
    {
        $this->actingAs($this->admin())->post(route('admin.social-reels.bot-command'), ['type' => 'restart']);
        $command = $this->bot('next')->json('command');

        // Bot cũ báo rồi thoát: vẫn là "đang khởi động lại".
        $this->bot('command', ['id' => $command['id'], 'status' => 'done', 'message' => 'Bot đang khởi động lại…'])->assertOk();
        $this->assertSame('Bot đang khởi động lại…', app(ReelBotService::class)->command()['message']);

        // Bot mới kết nối (ping khi khởi động) ⇒ báo đã chạy lại xong.
        $this->bot('ping')->assertOk();
        $message = app(ReelBotService::class)->command()['message'];
        $this->assertStringStartsWith('Đã chạy lại xong lúc ', $message);

        // Các lần hỏi việc sau không ghi đè thời điểm.
        $this->travel(1)->minutes();
        $this->bot('next')->assertOk();
        $this->assertSame($message, app(ReelBotService::class)->command()['message']);
    }

    public function test_test_comment_command_only_targets_vault_reels_and_reaches_bot_with_payload(): void
    {
        $admin = $this->admin();
        $route = route('admin.social-reels.bot-command');
        $other = SocialReel::create(['platform' => 'facebook', 'permalink' => 'https://www.facebook.com/reel/1', 'media_id' => '1', 'is_active' => false, 'verified_at' => now()]);

        // Reels không có / đang tạm dừng / nhiều dòng: từ chối, không tạo lệnh.
        $this->actingAs($admin)->post($route, ['type' => 'test_comment', 'reel_id' => 99999, 'text' => 'inbox em nhé'])->assertSessionHas('error');
        $this->actingAs($admin)->post($route, ['type' => 'test_comment', 'reel_id' => $other->id, 'text' => 'inbox em nhé'])->assertSessionHas('error');
        $this->actingAs($admin)->post($route, ['type' => 'test_comment', 'reel_id' => $this->reel->id, 'text' => "a\nb"])->assertSessionHasErrors('text');
        $this->assertNull(app(ReelBotService::class)->command());

        $this->actingAs($admin)->post($route, ['type' => 'test_comment', 'reel_id' => $this->reel->id, 'text' => ' inbox em nhé '])->assertSessionHas('success');
        $this->bot('next')->assertJson(['command' => [
            'type' => 'test_comment',
            'payload' => ['reel_url' => $this->reel->permalink, 'text' => 'inbox em nhé'],
        ]]);

        $operator = $this->admin('Operator');
        $this->actingAs($operator)->post($route, ['type' => 'test_comment', 'reel_id' => $this->reel->id, 'text' => 'x'])->assertForbidden();
    }

    public function test_posted_comments_keep_the_page_they_were_posted_with(): void
    {
        $bot = app(ReelBotService::class);
        $bot->setTarget('Page Mot', 'default');
        $this->auto(10);
        $this->queue(1);
        $first = $this->bot('next')->json();
        $this->bot('report', ['ids' => $first['ids'], 'result' => 'posted']);

        $bot->setTarget('Page Hai', 'page2');
        $this->queue(1);
        $this->travel(11)->seconds();
        $second = $this->bot('next')->json();
        $this->bot('report', ['ids' => $second['ids'], 'result' => 'posted']);
        $this->queue(1);

        $this->assertSame('Page Mot', SocialReelComment::find($first['ids'][0])->page_name);
        $this->assertSame('Page Hai', SocialReelComment::find($second['ids'][0])->page_name);

        $this->actingAs($this->admin())->get(route('admin.social-reels.index'))->assertOk()
            ->assertSee('Page Mot')->assertSee('Page Hai')->assertSee('Page Hai (dự kiến)');
    }

    public function test_queue_page_is_renamed_and_shows_bot_config_for_admin_only_editing(): void
    {
        $this->actingAs($this->admin())->get(route('admin.social-reels.queue'))->assertOk()
            ->assertSee('Hàng chờ Reels / Cấu hình Bot')
            ->assertSee('data-testid="bot-config"', false)
            ->assertSee('data-testid="bot-login"', false)
            ->assertSee('data-testid="bot-test-comment"', false)
            ->assertSee('value="inbox em nhé"', false);

        $this->actingAs($this->admin('Operator'))->get(route('admin.social-reels.queue'))->assertOk()
            ->assertSee('data-testid="bot-config"', false)
            ->assertDontSee('data-testid="bot-login"', false);
    }

    public function test_reels_vault_recent_comments_show_product_and_affiliate_link(): void
    {
        $this->queue(1);

        $this->actingAs($this->admin())->get(route('admin.social-reels.index'))->assertOk()
            ->assertSee('Link hoàn tiền sẽ comment')
            ->assertSee('Sản phẩm 1')
            ->assertSee('https://s.shopee.vn/aff1');
    }

    public function test_today_log_lists_bot_batches_with_reel_and_links_and_resets_next_day(): void
    {
        $this->queue(2);
        $this->auto(10);
        $job = $this->bot('next')->json();
        $this->bot('report', ['ids' => $job['ids'], 'result' => 'posted']);

        $this->queue(1);
        $this->travel(11)->seconds();
        $failed = $this->bot('next')->json();
        $this->bot('report', ['ids' => $failed['ids'], 'result' => 'failed', 'error' => 'không thấy ô bình luận']);

        // Chạy thử và báo lại lô không còn giữ chỗ thì không ghi nhật ký.
        $dry = $this->bot('next', ['dry_run' => true])->json();
        $this->bot('report', ['ids' => $dry['ids'], 'result' => 'dry_run']);
        $this->bot('report', ['ids' => $job['ids'], 'result' => 'posted']);

        $log = app(ReelBotService::class)->todayLog();
        $this->assertCount(2, $log);
        $this->assertSame('failed', $log[0]['result']);
        $this->assertSame('posted', $log[1]['result']);
        $this->assertSame($this->reel->id, $log[1]['reel']->id);
        $this->assertSame(['https://s.shopee.vn/aff1', 'https://s.shopee.vn/aff2'], $log[1]['items']->map(fn ($c) => $c->linkRequest->affiliate_url)->all());

        $this->actingAs($this->admin())->get(route('admin.social-reels.queue'))->assertOk()
            ->assertSee('data-testid="bot-log"', false)
            ->assertSee('https://s.shopee.vn/aff2')
            ->assertSee('không thấy ô bình luận')
            ->assertSee($this->reel->permalink);

        $this->travel(1)->days();
        $this->assertSame([], app(ReelBotService::class)->todayLog());
    }

    public function test_bot_step_timings_are_logged_and_shown_on_queue_page(): void
    {
        $this->queue(1);
        $this->auto(0);
        $job = $this->bot('next')->json();
        $this->bot('report', ['ids' => $job['ids'], 'result' => 'posted', 'timings' => [
            'browser' => 2500, 'open' => 3100, 'composer' => 450, 'type' => 1200, 'confirm' => 2300, 'reused' => false, 'bogus' => 9,
        ]])->assertOk();

        $timings = app(ReelBotService::class)->todayLog()[0]['timings'];
        $this->assertSame(['browser' => 2500, 'open' => 3100, 'composer' => 450, 'type' => 1200, 'confirm' => 2300, 'reused' => false], $timings);

        $this->actingAs($this->admin())->get(route('admin.social-reels.queue'))->assertOk()
            ->assertSee('data-testid="bot-log-timings"', false)
            ->assertSee('mở trình duyệt 2,5s')
            ->assertSee('mở Reels 3,1s (tải trang mới)')
            ->assertSee('Facebook xác nhận 2,3s');
    }

    public function test_bot_confirm_split_shows_when_comment_appeared(): void
    {
        $this->queue(1);
        $this->auto(0);
        $job = $this->bot('next')->json();
        $this->bot('report', ['ids' => $job['ids'], 'result' => 'posted', 'timings' => [
            'open' => 500, 'composer' => 40, 'type' => 2000, 'confirm' => 5500, 'appear' => 800, 'reused' => true,
        ]])->assertOk();

        $this->assertSame(800, app(ReelBotService::class)->todayLog()[0]['timings']['appear']);

        $this->actingAs($this->admin())->get(route('admin.social-reels.queue'))->assertOk()
            ->assertSee('Facebook xác nhận 5,5s')
            ->assertSee('comment hiện sau 0,8s')
            ->assertSee('chờ hết "Posting…" 4,7s', false);
    }

    public function test_bot_gets_facebook_reels_to_pre_open_only_in_auto_mode(): void
    {
        SocialReel::create(['platform' => SocialReel::INSTAGRAM, 'media_id' => '9002', 'permalink' => 'https://www.instagram.com/reel/9002', 'is_active' => true, 'verified_at' => now()]);
        SocialReel::create(['platform' => SocialReel::FACEBOOK, 'media_id' => '9003', 'permalink' => 'https://www.facebook.com/reel/9003', 'is_active' => false, 'verified_at' => now()]);

        $this->bot('ping')->assertJsonPath('config.reel_urls', []);

        $this->auto();
        $this->bot('ping')->assertJsonPath('config.reel_urls', [$this->reel->permalink]);
        $this->bot('next')->assertJsonPath('config.reel_urls', [$this->reel->permalink]);
    }

    public function test_admin_switches_mode_operator_cannot_and_alert_hidden_in_auto(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->put(route('admin.social-reels.bot'), ['mode' => 'auto', 'interval' => -1, 'daily_cap' => 40])
            ->assertSessionHasErrors('interval');
        // Không còn mức tối thiểu: 0 giây = đăng liền nhau.
        $this->actingAs($admin)->put(route('admin.social-reels.bot'), ['mode' => 'auto', 'interval' => 0, 'daily_cap' => 40])
            ->assertRedirect(route('admin.social-reels.queue'));
        $this->assertSame(0, app(ReelBotService::class)->interval());

        $this->actingAs($admin)->put(route('admin.social-reels.bot'), ['mode' => 'auto', 'interval' => 20, 'daily_cap' => 40])
            ->assertRedirect(route('admin.social-reels.queue'));
        $bot = app(ReelBotService::class);
        $this->assertTrue($bot->auto());
        $this->assertSame(20, $bot->interval());
        $this->assertSame(40, $bot->dailyCap());

        // Chưa có bot nào kết nối: báo mất kết nối.
        $this->actingAs($admin)->getJson(route('admin.social-reels.queue-status'))
            ->assertJson(['auto' => true, 'bot' => ['online' => false, 'last_seen_ago' => null, 'interval' => 20]]);

        $operator = $this->admin('Operator');
        $this->actingAs($operator)->put(route('admin.social-reels.bot'), ['mode' => 'manual', 'interval' => 5, 'daily_cap' => 30])->assertForbidden();
        $this->actingAs($operator)->post(route('admin.social-reels.bot-token'))->assertForbidden();
        $this->actingAs($operator)->get(route('admin.social-reels.queue'))->assertOk()->assertSee('data-testid="bot-panel"', false);

        // Tạo mã mới: mã cũ hết hiệu lực, mã mới hiện 1 lần.
        $this->actingAs($admin)->post(route('admin.social-reels.bot-token'))->assertSessionHas('bot_token');
        $this->bot('ping')->assertUnauthorized();
    }
}
