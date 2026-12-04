<?php

namespace Tests\Feature\Admin;

use App\Models\SocialReel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SocialReelAdminTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();
        Role::create(['name' => 'Admin']);

        $this->admin = User::factory()->create();
        $this->admin->assignRole('Admin');

        config([
            'services.meta.graph_url' => 'https://graph.test',
            'services.meta.graph_version' => 'v23.0',
            'services.meta.page_id' => '111',
            'services.meta.page_token' => 'page-token',
            'services.meta.ig_user_id' => '222',
            // Các test dưới đây kiểm tra xác minh qua Meta API; chế độ hàng chờ có test riêng.
            'services.meta.reels_mode' => 'api',
        ]);
    }

    public function test_header_stats_show_free_quota_and_period_comparison(): void
    {
        \Illuminate\Support\Carbon::setTestNow('2026-12-03 15:00:00'); // thứ Năm
        app(\App\Services\Social\ReelCommentService::class)->configurePick('random', 3);

        $mk = fn (int $n, array $extra = []) => SocialReel::create($extra + ['platform' => 'facebook', 'permalink' => 'https://www.facebook.com/reel/'.$n, 'media_id' => (string) $n, 'verified_at' => now(), 'is_active' => true]);
        $a = $mk(1);
        $b = $mk(2);
        $full = $mk(3);
        $mk(4, ['is_active' => false]); // tắt: không tính
        $comment = function (SocialReel $reel, string $at, array $extra = []) {
            $c = \App\Models\SocialReelComment::create($extra + ['social_reel_id' => $reel->id, 'user_id' => $this->admin->id, 'platform' => 'facebook', 'message' => 'x', 'status' => 'published']);
            $c->forceFill(['created_at' => $at])->saveQuietly();
        };

        $comment($a, '2026-12-03 09:00:00');                         // hôm nay
        $comment($b, '2026-12-03 14:00:00');                         // hôm nay
        $comment($a, '2026-12-03 10:00:00', ['status' => 'failed']); // lỗi: không tính
        $comment($a, '2026-12-03 11:00:00', ['is_test' => true]);    // thử: không tính
        $comment($b, '2026-12-02 08:00:00');                         // hôm qua, trước 15h
        $comment($b, '2026-12-02 20:00:00');                         // hôm qua, sau 15h → chỉ vào "cả hôm qua"
        foreach (['2026-11-24 10:00:00', '2026-11-20 10:00:00', '2026-11-05 10:00:00'] as $at) {
            $comment($full, $at);                                    // tuần trước (thứ Ba), tháng trước... đủ quota 3
        }

        $res = $this->actingAs($this->admin)->get(route('admin.social-reels.index'))->assertOk();
        $s = $res->viewData('reelStats');

        // Quota 3: a dùng 1, b dùng 3 → hết; full dùng 3 → hết. Còn 1 Reels, trống 2 comment.
        $this->assertSame(1, $s['available']);
        $this->assertSame(3, $s['usable']);
        $this->assertSame(2, $s['free']);
        [$today, $week, $month] = $s['periods'];
        $this->assertSame([2, 2, 1, 2], [$today['count'], $today['reels'], $today['prev'], $today['prevFull']]);
        // Tuần này từ thứ Hai 30/11: 4 comment; tuần trước (23/11) tới cùng thứ Năm 15h: 1 (24/11).
        $this->assertSame([4, 1, 1], [$week['count'], $week['prev'], $week['prevFull']]);
        // Tháng này: 4; tháng 11 tới ngày 3 lúc 15h: 0; cả tháng 11: 3.
        $this->assertSame([4, 0, 3], [$month['count'], $month['prev'], $month['prevFull']]);
        $res->assertSee('data-testid="reel-stats"', false)->assertSee('so cùng kỳ hôm qua (1)');

        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_queue_mode_adds_reel_of_another_page_without_calling_meta_api(): void
    {
        config(['services.meta.reels_mode' => 'queue']);
        Http::fake();

        $this->actingAs($this->admin)->post(route('admin.social-reels.store'), [
            'platform' => 'facebook',
            'permalink' => 'https://www.facebook.com/reel/5550001',
        ])->assertRedirect(route('admin.social-reels.index'))->assertSessionHas('success');

        $reel = SocialReel::firstOrFail();
        $this->assertSame('5550001', $reel->media_id);
        $this->assertNotNull($reel->verified_at);
        $this->assertTrue(SocialReel::query()->usable()->whereKey($reel->id)->exists());

        // Link không có mã Reels: báo lỗi, chưa dùng được.
        $this->actingAs($this->admin)->post(route('admin.social-reels.store'), [
            'platform' => 'facebook',
            'permalink' => 'https://www.facebook.com/share/r/abc123/',
        ])->assertSessionHas('error');
        $this->assertSame(1, SocialReel::query()->usable()->count());

        Http::assertNothingSent();
    }

    public function test_facebook_reel_of_connected_page_is_verified(): void
    {
        Http::fake(['graph.test/v23.0/9001*' => Http::response(['id' => '9001', 'from' => ['id' => '111']])]);

        $this->actingAs($this->admin)->post(route('admin.social-reels.store'), [
            'platform' => 'facebook',
            'permalink' => 'https://www.facebook.com/reel/9001',
        ])->assertRedirect(route('admin.social-reels.index'))->assertSessionHas('success');

        $reel = SocialReel::firstOrFail();
        $this->assertNotNull($reel->verified_at);
        $this->assertSame('9001', $reel->media_id);
    }

    public function test_reel_of_another_page_is_not_verified(): void
    {
        Http::fake(['graph.test/*' => Http::response(['id' => '9001', 'from' => ['id' => '999']])]);

        $this->actingAs($this->admin)->post(route('admin.social-reels.store'), [
            'platform' => 'facebook',
            'permalink' => 'https://www.facebook.com/reel/9001',
        ])->assertSessionHas('error');

        $reel = SocialReel::firstOrFail();
        $this->assertNull($reel->verified_at);
        $this->assertStringContainsString('không thuộc Page', $reel->verify_error);
    }

    public function test_instagram_reel_is_found_in_connected_account_media(): void
    {
        Http::fake(['graph.test/v23.0/222/media*' => Http::response(['data' => [
            ['id' => '1700', 'shortcode' => 'Other1'],
            ['id' => '1789', 'shortcode' => 'AbC_x', 'permalink' => 'https://www.instagram.com/reel/AbC_x/'],
        ]])]);

        $this->actingAs($this->admin)->post(route('admin.social-reels.store'), [
            'platform' => 'instagram',
            'permalink' => 'https://www.instagram.com/reel/AbC_x/?igsh=xyz',
        ])->assertSessionHas('success');

        $this->assertSame('1789', SocialReel::firstOrFail()->media_id);
    }

    public function test_instagram_reel_not_in_account_is_rejected(): void
    {
        Http::fake(['graph.test/*' => Http::response(['data' => [['id' => '1700', 'shortcode' => 'Other1']]])]);

        $this->actingAs($this->admin)->post(route('admin.social-reels.store'), [
            'platform' => 'instagram',
            'permalink' => 'https://www.instagram.com/reel/Someone/',
        ])->assertSessionHas('error');

        $this->assertNull(SocialReel::firstOrFail()->verified_at);
    }

    public function test_unconfigured_meta_keeps_reel_unverified_without_http(): void
    {
        config(['services.meta.page_token' => null]);
        Http::fake();

        $this->actingAs($this->admin)->post(route('admin.social-reels.store'), [
            'platform' => 'facebook',
            'permalink' => 'https://www.facebook.com/reel/9001',
        ])->assertSessionHas('error');

        Http::assertNothingSent();
        $this->assertNull(SocialReel::firstOrFail()->verified_at);
    }

    public function test_bulk_import_detects_platform_keywords_and_skips_bad_lines(): void
    {
        Http::fake([
            'graph.test/v23.0/222/media*' => Http::response(['data' => [
                ['id' => '1789', 'shortcode' => 'AbC'],
                ['id' => '1790', 'shortcode' => 'DeF'],
            ]]),
            'graph.test/v23.0/9001*' => Http::response(['id' => '9001', 'from' => ['id' => '111']]),
            'graph.test/v23.0/9002*' => Http::response(['id' => '9002', 'from' => ['id' => '999']]),
        ]);
        SocialReel::create(['platform' => 'facebook', 'permalink' => 'https://www.facebook.com/reel/7', 'is_active' => true]);

        $links = implode("\n", [
            'https://www.facebook.com/reel/9001',
            '',
            'https://www.instagram.com/reel/AbC/ | nồi chiên, air fryer',
            'https://www.instagram.com/reel/DeF/',
            'https://www.facebook.com/reel/9002',
            'https://tiktok.com/@a/video/1',
            'https://www.facebook.com/reel/9001',
            'https://www.facebook.com/reel/7',
        ]);

        $this->actingAs($this->admin)->post(route('admin.social-reels.bulk'), [
            'links' => $links,
            'keywords' => 'gia dụng',
        ])->assertRedirect(route('admin.social-reels.index'))
            ->assertSessionHas('success', 'Nhập 7 link: 3 đã xác minh, 1 chưa xác minh, 3 bỏ qua.');

        $this->assertSame(5, SocialReel::count());
        $this->assertSame('nồi chiên, air fryer', SocialReel::where('media_id', '1789')->value('keywords'));
        $this->assertSame('gia dụng', SocialReel::where('media_id', '1790')->value('keywords'));
        $this->assertSame('instagram', SocialReel::where('media_id', '1790')->value('platform'));
        $this->assertNull(SocialReel::where('permalink', 'https://www.facebook.com/reel/9002')->value('verified_at'));

        // Danh sách media IG chỉ tải 1 lần cho cả 2 Reels Instagram.
        Http::assertSentCount(3);

        $this->actingAs($this->admin)->get(route('admin.social-reels.index'))->assertOk();
    }

    public function test_bulk_import_splits_iphone_encoded_newlines(): void
    {
        $this->assertSame(
            "https://facebook.com/reel/1/\nhttps://facebook.com/reel/2/\nhttps://facebook.com/reel/3/ | nồi\nhttps://facebook.com/reel/4/",
            \App\Http\Controllers\Admin\SocialReelController::normalizeLinkList(
                'https://facebook.com/reel/1/%0Ahttps://facebook.com/reel/2/%0D%0Ahttps://facebook.com/reel/3/ | nồi%0ahttps://facebook.com/reel/4/'
            ),
        );
        $this->assertSame("https://a.com/reel/1\nhttps://a.com/reel/2", \App\Http\Controllers\Admin\SocialReelController::normalizeLinkList('https://a.com/reel/1https://a.com/reel/2'));
        $this->assertSame("https://a.com/reel/1\nhttps://a.com/reel/2", \App\Http\Controllers\Admin\SocialReelController::normalizeLinkList("https://a.com/reel/1\nhttps://a.com/reel/2"));

        Http::fake();
        $this->actingAs($this->admin)->post(route('admin.social-reels.bulk'), [
            'links' => 'https://www.facebook.com/reel/2237100467221469/%0Ahttps://www.facebook.com/reel/1933853485135871/',
        ])->assertSessionHas('success');

        $this->assertSame(2, SocialReel::count());
    }

    public function test_bulk_import_rejects_too_many_lines(): void
    {
        Http::fake();
        $links = implode("\n", array_map(fn ($i) => 'https://www.facebook.com/reel/'.$i, range(1, 31)));

        $this->actingAs($this->admin)->post(route('admin.social-reels.bulk'), ['links' => $links])
            ->assertSessionHasErrors('links');

        $this->assertSame(0, SocialReel::count());
        Http::assertNothingSent();
    }

    public function test_index_toggle_and_delete(): void
    {
        $reel = SocialReel::create(['platform' => 'facebook', 'permalink' => 'https://www.facebook.com/reel/5', 'is_active' => true]);

        $this->actingAs($this->admin)->get(route('admin.social-reels.index'))->assertOk()->assertSee('reel/5')
            ->assertSee('Kho Reels đang dùng')->assertSee('1 Reels, 1 đang bật');

        $this->actingAs($this->admin)->post(route('admin.social-reels.toggle', $reel))->assertRedirect();
        $this->assertFalse($reel->fresh()->is_active);

        $this->actingAs($this->admin)->delete(route('admin.social-reels.destroy', $reel))->assertRedirect();
        $this->assertSame(0, SocialReel::count());
    }

    public function test_index_shows_user_wait_time_from_buy_click_to_comment_visible(): void
    {
        $reel = SocialReel::create(['platform' => 'facebook', 'permalink' => 'https://www.facebook.com/reel/5', 'is_active' => true]);
        $comment = function (int $wait, array $extra = []) use ($reel) {
            $c = \App\Models\SocialReelComment::create($extra + [
                'social_reel_id' => $reel->id, 'user_id' => $this->admin->id, 'platform' => 'facebook', 'message' => 'link',
                'status' => 'published', 'published_at' => now()->subMinutes(5)->addSeconds($wait),
            ]);
            $c->forceFill(['created_at' => now()->subMinutes(5)])->saveQuietly();
        };
        $comment(30);
        $comment(20);
        $comment(3, ['is_test' => true]);            // comment thử: không tính
        $comment(0, ['status' => 'pending', 'published_at' => null]); // chưa đăng: không tính

        $this->actingAs($this->admin)->get(route('admin.social-reels.index'))->assertOk()
            ->assertSee('100 comment gần nhất')
            ->assertSee('data-testid="comment-wait-stats"', false)
            // 2 comment đã đăng; gần nhất là comment tạo sau (20 giây), trung vị 30, chậm nhất 30.
            ->assertSeeInOrder(['2 comment đã đăng', 'gần nhất', '20 giây', 'trung vị', '30 giây', 'chậm nhất', '30 giây'], false)
            ->assertSee('⏱ 20 giây')
            ->assertDontSee('⏱ 3 giây');
    }

    public function test_admin_saves_api_settings_encrypted_and_blank_token_keeps_old(): void
    {
        config(['services.meta.page_token' => null, 'services.meta.page_id' => null, 'services.meta.ig_user_id' => null]);

        $this->actingAs($this->admin)->put(route('admin.social-reels.settings'), [
            'enabled' => '1', 'page_id' => '1146529672084040', 'page_token' => 'EAAsecretTOKEN1234',
            'ig_user_id' => '17841', 'ig_token' => '',
        ])->assertRedirect(route('admin.social-reels.index'))->assertSessionHas('success');

        $config = app(\App\Services\Social\MetaConfig::class);
        $this->assertTrue($config->enabled());
        $this->assertSame('1146529672084040', $config->pageId());
        $this->assertSame('EAAsecretTOKEN1234', $config->pageToken());
        $this->assertSame('EAAsecretTOKEN1234', $config->igToken(), 'IG token trống thì dùng token Page');
        $this->assertStringNotContainsString('EAAsecretTOKEN1234', (string) \App\Models\Setting::where('key', 'social.meta.page_token')->value('value'));

        $page = $this->actingAs($this->admin)->get(route('admin.social-reels.index'))->assertOk()
            ->assertSee('1146529672084040')->assertSee('••••••••1234')->assertDontSee('EAAsecretTOKEN1234');
        $this->assertNotNull($page);

        $this->actingAs($this->admin)->put(route('admin.social-reels.settings'), [
            'enabled' => '0', 'page_id' => '1146529672084040', 'page_token' => '', 'ig_user_id' => '', 'ig_token' => '',
        ])->assertSessionHas('success');
        $this->assertSame('EAAsecretTOKEN1234', $config->pageToken());
        $this->assertFalse($config->enabled());

        $this->actingAs($this->admin)->put(route('admin.social-reels.settings'), [
            'enabled' => '0', 'page_id' => '1146529672084040', 'clear_page_token' => '1',
        ]);
        $this->assertSame('', $config->pageToken());
    }

    public function test_quick_connect_exchanges_short_token_and_saves_non_expiring_page_token(): void
    {
        config(['services.meta.page_token' => null, 'services.meta.page_id' => null, 'services.meta.ig_user_id' => null]);
        Http::fake([
            'graph.test/v23.0/oauth/access_token' => Http::response(['access_token' => 'LONG-USER-TOKEN', 'expires_in' => 5184000]),
            'graph.test/v23.0/me/accounts*' => Http::response(['data' => [
                ['id' => '555', 'name' => 'Page Khac', 'access_token' => 'OTHER-PAGE-TOKEN'],
                ['id' => '111', 'name' => 'Trai Cay', 'access_token' => 'LONG-PAGE-TOKEN1234', 'instagram_business_account' => ['id' => '17841']],
            ]]),
            'graph.test/v23.0/debug_token*' => Http::response(['data' => ['expires_at' => 0, 'is_valid' => true]]),
        ]);

        $this->actingAs($this->admin)->post(route('admin.social-reels.connect'), [
            'app_id' => '999888', 'app_secret' => 'APP-SECRET-XYZ', 'short_token' => 'SHORT-TOKEN', 'page_id' => '111',
        ])->assertRedirect(route('admin.social-reels.index'))->assertSessionHas('success');

        $config = app(\App\Services\Social\MetaConfig::class);
        $this->assertSame('111', $config->pageId());
        $this->assertSame('LONG-PAGE-TOKEN1234', $config->pageToken(), 'Lưu token Page, không phải token người dùng');
        $this->assertSame('17841', $config->igUserId());
        $this->assertSame('APP-SECRET-XYZ', $config->appSecret());
        $this->assertSame(0, $config->tokenInfo()['expires_at']);
        foreach (['social.meta.page_token', 'social.meta.app_secret'] as $key) {
            $this->assertStringNotContainsString('XYZ', (string) \App\Models\Setting::where('key', $key)->value('value'));
        }

        // Token ngắn hạn gửi trong body POST (không nằm trong URL) cùng client_secret.
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/oauth/access_token')
            && $r['fb_exchange_token'] === 'SHORT-TOKEN' && $r['client_secret'] === 'APP-SECRET-XYZ' && $r['client_id'] === '999888'
            && ! str_contains($r->url(), 'SHORT-TOKEN'));
        Http::assertSent(fn ($r) => str_contains($r->url(), '/me/accounts') && $r->hasHeader('Authorization', 'Bearer LONG-USER-TOKEN'));

        $this->actingAs($this->admin)->get(route('admin.social-reels.index'))->assertOk()
            ->assertSee('không hết hạn', false)->assertSee('••••••••1234')
            ->assertDontSee('LONG-PAGE-TOKEN1234')->assertDontSee('APP-SECRET-XYZ')->assertDontSee('SHORT-TOKEN');
    }

    public function test_quick_connect_reports_errors_without_saving(): void
    {
        config(['services.meta.page_token' => null, 'services.meta.page_id' => null]);
        Http::fake(['graph.test/v23.0/oauth/access_token' => Http::response(['error' => ['message' => 'Invalid client secret', 'code' => 1]], 400)]);

        $this->actingAs($this->admin)->post(route('admin.social-reels.connect'), [
            'app_id' => '999', 'app_secret' => 'BAD', 'short_token' => 'S',
        ])->assertSessionHas('error');

        $this->assertSame('', app(\App\Services\Social\MetaConfig::class)->pageToken());
        $this->assertNull(app(\App\Services\Social\MetaConfig::class)->tokenInfo());

        // Thiếu App ID/Secret.
        \App\Models\Setting::set('social.meta.app_secret', '');
        \App\Models\Setting::set('social.meta.app_id', '');
        $this->actingAs($this->admin)->post(route('admin.social-reels.connect'), ['short_token' => 'S'])
            ->assertSessionHas('error', 'Chưa có App ID / App Secret của Meta App.');
    }

    public function test_quick_connect_asks_for_page_id_when_multiple_pages_or_wrong_page(): void
    {
        config(['services.meta.page_token' => null, 'services.meta.page_id' => null]);
        Http::fake([
            'graph.test/v23.0/oauth/access_token' => Http::response(['access_token' => 'LONG']),
            'graph.test/v23.0/me/accounts*' => Http::response(['data' => [
                ['id' => '1', 'name' => 'A', 'access_token' => 'TA'], ['id' => '2', 'name' => 'B', 'access_token' => 'TB'],
            ]]),
        ]);
        $base = ['app_id' => '9', 'app_secret' => 'S', 'short_token' => 'T'];

        $this->actingAs($this->admin)->post(route('admin.social-reels.connect'), $base)
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'nhập Page ID') && str_contains($m, 'A (1)') && str_contains($m, 'B (2)'));
        $this->actingAs($this->admin)->post(route('admin.social-reels.connect'), $base + ['page_id' => '77'])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'không quản lý Page ID 77'));
        $this->assertSame('', app(\App\Services\Social\MetaConfig::class)->pageToken());
    }

    public function test_operator_cannot_quick_connect(): void
    {
        Role::create(['name' => 'Operator']);
        $operator = User::factory()->create();
        $operator->assignRole('Operator');
        Http::fake();

        $this->actingAs($operator)->post(route('admin.social-reels.connect'), ['app_id' => '9', 'app_secret' => 'S', 'short_token' => 'T'])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_operator_cannot_edit_api_or_post_test_comment(): void
    {
        Role::create(['name' => 'Operator']);
        $operator = User::factory()->create();
        $operator->assignRole('Operator');
        $reel = SocialReel::create(['platform' => 'facebook', 'permalink' => 'https://www.facebook.com/reel/5', 'media_id' => '5', 'is_active' => true, 'verified_at' => now()]);
        Http::fake();

        $this->actingAs($operator)->get(route('admin.social-reels.index'))->assertOk()->assertDontSee('Lưu cấu hình API');
        $this->actingAs($operator)->put(route('admin.social-reels.settings'), ['enabled' => '1', 'page_token' => 'x'])->assertForbidden();
        $this->actingAs($operator)->post(route('admin.social-reels.test-comment', $reel), ['link' => 'https://s.shopee.vn/a'])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_scan_lists_only_new_reels_and_import_marks_them_verified(): void
    {
        SocialReel::create(['platform' => 'facebook', 'media_id' => '100', 'permalink' => 'https://www.facebook.com/reel/100', 'is_active' => true, 'verified_at' => now()]);
        Http::fake([
            'graph.test/v23.0/111/video_reels*' => Http::response(['data' => [
                ['id' => '100', 'permalink_url' => '/reel/100/', 'description' => 'cũ'],
                ['id' => '200', 'permalink_url' => '/reel/200/', 'description' => "Deal   hot\nthang 11", 'created_time' => '2026-11-07T10:00:00+0000'],
            ]]),
            'graph.test/v23.0/222/media*' => Http::response(['data' => [
                ['id' => '300', 'permalink' => 'https://www.instagram.com/reel/NEW/', 'media_product_type' => 'REELS', 'caption' => 'ig reel'],
                ['id' => '301', 'permalink' => 'https://www.instagram.com/p/IMG/', 'media_product_type' => 'FEED'],
            ]]),
        ]);

        $this->actingAs($this->admin)->post(route('admin.social-reels.scan'))->assertRedirect(route('admin.social-reels.index'));

        $page = $this->actingAs($this->admin)->get(route('admin.social-reels.index'))->assertOk()
            ->assertSee('2 mới', false)->assertSee('1 đã có trong kho', false)
            ->assertSee('Deal hot thang 11')->assertDontSee('instagram.com/p/IMG');

        $this->actingAs($this->admin)->post(route('admin.social-reels.scan-import'), ['ids' => ['facebook:200', 'facebook:100', 'bogus:1'], 'keywords' => 'trái cây'])
            ->assertSessionHas('success');

        $new = SocialReel::where('media_id', '200')->firstOrFail();
        $this->assertSame('https://www.facebook.com/reel/200/', $new->permalink);
        $this->assertNotNull($new->verified_at);
        $this->assertSame('trái cây', $new->keywords);
        $this->assertSame(2, SocialReel::count(), 'Reels cũ và id lạ không được nhập');

        // Quét lại: Reels vừa nhập thành "đã có", phiên quét cũ đã xoá.
        $this->actingAs($this->admin)->post(route('admin.social-reels.scan-import'), ['ids' => ['facebook:200']])->assertSessionHas('error');
        $this->assertNotNull($page);
    }

    public function test_scan_reports_api_error_and_unconfigured(): void
    {
        Http::fake(['graph.test/*' => Http::response(['error' => ['message' => 'Invalid OAuth access token.', 'code' => 190]], 400)]);

        $this->actingAs($this->admin)->post(route('admin.social-reels.scan'));
        $this->actingAs($this->admin)->get(route('admin.social-reels.index'))->assertSee('Invalid OAuth access token');

        config(['services.meta.page_token' => null, 'services.meta.page_id' => null, 'services.meta.ig_user_id' => null]);
        $this->actingAs($this->admin)->post(route('admin.social-reels.scan'))->assertSessionHas('error');
    }

    public function test_admin_test_comment_posts_to_verified_reel_only(): void
    {
        Http::fake(['graph.test/*' => Http::response(['id' => '9001_777'])]);
        $ok = SocialReel::create(['platform' => 'facebook', 'permalink' => 'https://www.facebook.com/reel/9001', 'media_id' => '9001', 'is_active' => true, 'verified_at' => now()]);
        $bad = SocialReel::create(['platform' => 'facebook', 'permalink' => 'https://www.facebook.com/reel/9002', 'media_id' => '9002', 'is_active' => true]);

        $this->actingAs($this->admin)->post(route('admin.social-reels.test-comment', $ok), [
            'link' => 'https://s.shopee.vn/1gJzNNFhtq', 'product_name' => 'Dầu tắm Bioderma',
        ])->assertSessionHas('success');

        Http::assertSent(fn ($r) => $r->url() === 'https://graph.test/v23.0/9001/comments'
            && str_starts_with($r['message'], 'Dầu tắm Bioderma')
            && str_contains($r['message'], 'https://s.shopee.vn/1gJzNNFhtq'));

        $this->actingAs($this->admin)->post(route('admin.social-reels.test-comment', $bad), ['link' => 'https://s.shopee.vn/a'])
            ->assertSessionHas('error');
        Http::assertSentCount(1);

        // Comment thử được ghi vào lịch sử, có nhãn "thử", không tính vào giới hạn ngày của user.
        $log = \App\Models\SocialReelComment::firstOrFail();
        $this->assertTrue($log->is_test);
        $this->assertNull($log->link_request_id);
        $this->assertSame('9001_777', $log->platform_comment_id);
        $this->assertSame(1, \App\Models\SocialReelComment::count(), 'Reels chưa xác minh không tạo bản ghi');
        $this->actingAs($this->admin)->get(route('admin.social-reels.index'))->assertSee('thử')->assertSee('published');
    }

    public function test_api_test_button_posts_short_text_and_reports_api_error(): void
    {
        $reel = SocialReel::create(['platform' => 'facebook', 'permalink' => 'https://www.facebook.com/reel/9001', 'media_id' => '9001', 'is_active' => true, 'verified_at' => now()]);
        $this->actingAs($this->admin)->get(route('admin.social-reels.index'))->assertSee('data-testid="api-test"', false);

        Http::fake(['graph.test/*' => Http::sequence()
            ->push(['id' => '9001_5'])
            ->push(['error' => ['message' => 'Invalid OAuth access token.', 'code' => 190]], 400)]);
        $this->actingAs($this->admin)->post(route('admin.social-reels.api-test'), ['reel_id' => $reel->id])
            ->assertSessionHas('success');
        Http::assertSent(fn ($r) => $r->url() === 'https://graph.test/v23.0/9001/comments' && $r['message'] === 'inbox em nhé');
        $this->assertTrue(\App\Models\SocialReelComment::firstOrFail()->is_test);

        $this->actingAs($this->admin)->post(route('admin.social-reels.api-test'), ['reel_id' => $reel->id, 'text' => 'thử'])
            ->assertSessionHas('error');

        $this->actingAs($this->admin)->post(route('admin.social-reels.api-test'), ['reel_id' => 999])->assertSessionHasErrors('reel_id');
    }

    public function test_regular_user_cannot_access(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('admin.social-reels.index'))->assertForbidden();
        $this->actingAs($user)->post(route('admin.social-reels.store'), [
            'platform' => 'facebook',
            'permalink' => 'https://www.facebook.com/reel/1',
        ])->assertForbidden();
        $this->assertSame(0, SocialReel::count());
    }
}
