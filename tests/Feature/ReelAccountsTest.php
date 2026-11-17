<?php

namespace Tests\Feature;

use App\Models\AffiliateAccount;
use App\Models\LinkRequest;
use App\Models\Setting;
use App\Models\SocialReel;
use App\Models\SocialReelComment;
use App\Models\User;
use App\Services\Social\MetaConfig;
use App\Services\Social\ReelAccounts;
use App\Services\Social\ReelBotService;
use App\Services\Social\ReelCommentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Kho Reels / Page bot / hệ số / token API lưu riêng theo Affiliate ID, chuyển qua lại bằng một nút. */
class ReelAccountsTest extends TestCase
{
    use RefreshDatabase;

    private AffiliateAccount $old;

    private AffiliateAccount $new;

    private User $admin;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.meta.reels_enabled' => true, 'services.meta.reels_mode' => 'queue', 'services.meta.page_token' => 'env-token']);
        Http::fake();

        $this->old = $this->account('duyvinaaff', '17346140738', true);
        $this->new = $this->account('nguyenthimyaff', '17342330566', false);

        // Cấu hình cũ (trước khi chia theo ID) thuộc ID đang chạy.
        Setting::set(ReelBotService::PAGE_KEY, 'Page Cu');
        Setting::set(Setting::REEL_MULTIPLIER_FACEBOOK, '3');

        app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();
        Role::findOrCreate('Admin', 'web');
        $this->admin = User::factory()->create();
        $this->admin->assignRole('Admin');
    }

    private function account(string $name, string $id, bool $default): AffiliateAccount
    {
        $account = AffiliateAccount::create(['platform' => 'shopee', 'name' => $name, 'external_id' => $id, 'is_active' => true]);
        $account->syncPlatforms(AffiliateAccount::MANAGED, $default ? ['facebook', 'instagram'] : []);

        return $account;
    }

    private function reel(?AffiliateAccount $account, string $mediaId): SocialReel
    {
        return SocialReel::create([
            'platform' => 'facebook', 'affiliate_account_id' => $account?->id, 'media_id' => $mediaId,
            'permalink' => 'https://www.facebook.com/reel/'.$mediaId, 'is_active' => true, 'verified_at' => now(),
        ]);
    }

    private function link(AffiliateAccount $account): LinkRequest
    {
        $i = ++$this->seq;

        return LinkRequest::create([
            'user_id' => User::factory()->create()->id,
            'original_url' => 'https://shopee.vn/product/1/'.$i,
            'platform' => 'Shopee',
            'affiliate_url' => 'https://s.shopee.vn/main'.$i,
            'channel_links' => ['facebook' => ['url' => 'https://s.shopee.vn/fb'.$i, 'account_id' => $account->id]],
            'status' => 'completed',
            'product_name' => 'Sản phẩm '.$i,
            'item_id' => (string) (100 + $i),
            'product_price' => 100000,
            'shopee_commission' => 2500,
            'seller_commission' => 5000,
        ]);
    }

    private function accounts(): ReelAccounts
    {
        return app(ReelAccounts::class);
    }

    public function test_old_settings_and_unassigned_reels_stay_with_the_id_that_was_running(): void
    {
        $legacyReel = $this->reel(null, '1001');
        $bot = app(ReelBotService::class);

        $this->assertSame('Page Cu', $bot->pageName());
        $this->assertSame(['facebook' => 3.0, 'instagram' => null], app(\App\Services\UiVersionService::class)->reelMultipliers());
        $this->assertSame('env-token', app(MetaConfig::class)->pageToken());
        $this->assertSame([$legacyReel->id], $this->accounts()->reels()->pluck('id')->all());

        $this->accounts()->switchTo($this->new);

        // ID mới bắt đầu trống: không mượn Page / hệ số / token / Reels của ID cũ.
        $this->assertSame($this->new->id, $this->accounts()->activeId());
        $this->assertSame('', $bot->pageName());
        $this->assertSame(['facebook' => null, 'instagram' => null], app(\App\Services\UiVersionService::class)->reelMultipliers());
        $this->assertSame('', app(MetaConfig::class)->pageToken());
        $this->assertSame([], $this->accounts()->reels()->pluck('id')->all());

        $bot->setTarget('Page Moi', 'moi');
        $this->assertSame('moi', $bot->profile());

        // Chuyển về: cấu hình cũ còn nguyên; chuyển lại: cấu hình mới còn nguyên.
        $this->accounts()->switchTo($this->old);
        $this->assertSame('Page Cu', $bot->pageName());
        $this->assertSame('default', $bot->profile());
        $this->accounts()->switchTo($this->new);
        $this->assertSame('Page Moi', $bot->pageName());
    }

    public function test_switch_makes_new_facebook_and_instagram_links_use_that_id(): void
    {
        $this->actingAs($this->admin)->put(route('admin.social-reels.account'), ['account_id' => $this->new->id])
            ->assertSessionHas('success');

        $resolver = app(\App\Services\Affiliate\AffiliateAccountResolver::class);
        $this->assertSame($this->new->id, $resolver->defaultFor('facebook')?->id);
        $this->assertSame($this->new->id, $resolver->defaultFor('instagram')?->id);
        $this->assertSame($this->old->id, $this->accounts()->legacyIds()[0]);
    }

    public function test_only_admin_can_switch_and_inactive_ids_are_refused(): void
    {
        Role::findOrCreate('Operator', 'web');
        $operator = User::factory()->create();
        $operator->assignRole('Operator');
        $this->actingAs($operator)->put(route('admin.social-reels.account'), ['account_id' => $this->new->id])->assertForbidden();

        $this->new->update(['is_active' => false]);
        $this->actingAs($this->admin)->put(route('admin.social-reels.account'), ['account_id' => $this->new->id])->assertSessionHas('error');
        $this->assertSame($this->old->id, $this->accounts()->activeId());
    }

    public function test_reel_is_picked_from_the_id_the_link_was_created_with(): void
    {
        $oldReel = $this->reel(null, '1001');
        $newReel = $this->reel($this->new, '2002');
        $service = app(ReelCommentService::class);

        $service->commentForLink($this->link($this->old), 'facebook');
        $this->accounts()->switchTo($this->new);
        $service->commentForLink($this->link($this->new), 'facebook');
        // Link tạo trước khi chuyển vẫn vào Reels của ID cũ.
        $service->commentForLink($this->link($this->old), 'facebook');

        $this->assertSame([$oldReel->id, $newReel->id, $oldReel->id], SocialReelComment::orderBy('id')->pluck('social_reel_id')->all());
    }

    public function test_facebook_estimate_uses_the_multiplier_of_the_links_id(): void
    {
        $this->reel(null, '1001');
        $this->accounts()->switchTo($this->new);
        $this->accounts()->set(Setting::REEL_MULTIPLIER_FACEBOOK, '1');

        $old = $this->link($this->old);
        $new = $this->link($this->new);

        $estimate = fn (LinkRequest $l) => $this->actingAs($l->user)
            ->getJson(route('link-requests.reel-preview', $l).'?platform=facebook')->assertOk()->json('estimate');

        $this->assertGreaterThan($estimate($new), $estimate($old));
    }

    public function test_admin_pages_show_switcher_and_new_reels_belong_to_running_id(): void
    {
        $this->reel(null, '1001');
        $this->accounts()->switchTo($this->new);

        $this->actingAs($this->admin)->post(route('admin.social-reels.store'), [
            'platform' => 'facebook', 'permalink' => 'https://www.facebook.com/reel/3003',
        ])->assertSessionHas('success');
        $this->assertSame($this->new->id, SocialReel::where('media_id', '3003')->value('affiliate_account_id'));

        $this->actingAs($this->admin)->get(route('admin.social-reels.index'))->assertOk()
            ->assertSee('data-testid="reel-account"', false)
            ->assertSee('nguyenthimyaff')
            ->assertSee('https://www.facebook.com/reel/3003')
            ->assertDontSee('https://www.facebook.com/reel/1001')
            ->assertSee('Page cho bot');
        $this->actingAs($this->admin)->get(route('admin.social-reels.queue'))->assertOk()
            ->assertSee('data-testid="reel-account"', false);
    }

    public function test_posted_comment_records_the_page_of_the_running_id(): void
    {
        $this->reel(null, '1001');
        $bot = app(ReelBotService::class);
        $bot->configure(ReelBotService::AUTO, 0, 30);
        $this->accounts()->switchTo($this->new);
        $bot->setTarget('Page Moi', 'moi');
        $this->reel($this->new, '2002');

        app(ReelCommentService::class)->commentForLink($this->link($this->new), 'facebook');
        $job = $bot->next();
        $bot->report($job['ids'], 'posted', null);

        // Không lấy Page dùng chung cũ ("Page Cu" của ID kia).
        $this->assertSame('Page Moi', SocialReelComment::find($job['ids'][0])->page_name);
    }

    public function test_bot_does_not_post_for_an_id_without_page_and_warms_only_its_reels(): void
    {
        $bot = app(ReelBotService::class);
        $this->reel(null, '1001');
        $bot->configure(ReelBotService::AUTO, 0, 30);
        $comment = app(ReelCommentService::class)->commentForLink($this->link($this->old), 'facebook');
        $this->assertTrue($comment['ok']);

        $this->accounts()->switchTo($this->new);
        $this->assertSame('idle', $bot->next()['action']);
        $this->assertSame([], $bot->botConfig()['reel_urls']);

        $bot->setTarget('Page Moi', 'moi');
        $this->reel($this->new, '2002');
        $this->assertSame(['https://www.facebook.com/reel/2002'], $bot->botConfig()['reel_urls']);
        // Comment đang chờ của ID cũ vẫn được đăng (lên Reels đã chọn lúc user bấm).
        $job = $bot->next();
        $this->assertSame('post', $job['action']);
        $this->assertSame('https://www.facebook.com/reel/1001', $job['reel_url']);
    }
}
