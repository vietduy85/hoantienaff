<?php

namespace Tests\Feature;

use App\Models\LinkRequest;
use App\Models\SocialReel;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\Social\ReelCommentService;
use App\Services\Social\ReelQuotaRescue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Kho Reels hết quota mà chưa có Reels mới: tự nâng quota +2, chọn ngẫu nhiên các Reels hoạt động lại, báo Admin.
 * Có Reels mới ⇒ bỏ phần nâng, Reels phục hồi về lại kho tạm ngưng.
 */
class ReelQuotaRescueTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.meta.reels_enabled' => true, 'services.meta.reels_mode' => 'queue']);
        Role::findOrCreate('Admin', 'web');
        $this->admin = User::factory()->create();
        $this->admin->assignRole('Admin');
    }

    private function reel(?string $keywords = null): SocialReel
    {
        $n = ++$this->seq + 500;

        return SocialReel::create([
            'platform' => SocialReel::FACEBOOK,
            'media_id' => (string) (7000 + $n),
            'permalink' => 'https://www.facebook.com/reel/'.(7000 + $n),
            'keywords' => $keywords,
            'is_active' => true,
            'verified_at' => now(),
        ]);
    }

    /** @return list<?int> id Reels được xếp cho mỗi link */
    private function enqueue(int $n, string $name = 'Sản phẩm'): array
    {
        $service = app(ReelCommentService::class);
        $picked = [];

        for ($k = 0; $k < $n; $k++) {
            $i = ++$this->seq;
            $link = LinkRequest::create([
                'user_id' => User::factory()->create()->id,
                'original_url' => 'https://shopee.vn/product/1/'.$i,
                'platform' => 'Shopee',
                'affiliate_url' => 'https://s.shopee.vn/aff'.$i,
                'status' => 'completed',
                'product_name' => $name.' '.$i,
                'item_id' => (string) (100 + $i),
            ]);
            $result = $service->commentForLink($link, 'facebook');
            $picked[] = SocialReel::where('permalink', $result['reel_url'])->value('id');
        }

        return $picked;
    }

    private function notices(): int
    {
        return UserNotification::where('kind', ReelQuotaRescue::NOTICE_KIND)->count();
    }

    public function test_all_reels_full_raises_quota_by_two_alerts_admin_and_keeps_serving(): void
    {
        [$a, $b] = [$this->reel(), $this->reel()];
        $customer = User::factory()->create();
        $service = app(ReelCommentService::class);
        $service->configurePick('sequential', 1);

        $this->assertSame([$a->id, $b->id], $this->enqueue(2));
        $this->assertSame(0, $this->notices(), 'còn Reels có quota thì không báo');

        // Hết sạch: link kế tiếp vẫn được xếp Reels, quota tạm nâng 1 → 3.
        $picked = $this->enqueue(4);
        $this->assertNotContains(null, $picked);
        $this->assertSame(3, $service->quotaMax());
        $this->assertSame(1, $service->pickMax(), 'không sửa quota admin đặt');
        $this->assertSame([$a->id => 3, $b->id => 3], $service->quotaUsed(), 'không vượt quota đã nâng');

        $notice = UserNotification::where('kind', ReelQuotaRescue::NOTICE_KIND)->sole();
        $this->assertSame($this->admin->id, $notice->user_id, 'chỉ Admin nhận cảnh báo');
        $this->assertStringContainsString('nâng quota lên 3', $notice->body);
        $this->assertSame(0, UserNotification::where('user_id', $customer->id)->count());

        // Hết lần nữa ⇒ nâng tiếp +2 và báo thêm một lần.
        $this->assertNotContains(null, $this->enqueue(1));
        $this->assertSame(5, $service->quotaMax());
        $this->assertSame(2, $this->notices());
    }

    public function test_new_reel_ends_rescue_and_rescued_reels_go_back_to_full_store(): void
    {
        [$a, $b] = [$this->reel(), $this->reel()];
        $service = app(ReelCommentService::class);
        $service->configurePick('sequential', 1);
        $this->enqueue(3);
        $this->assertSame(3, $service->quotaMax());

        $this->actingAs($this->admin)->get(route('admin.social-reels.index'))->assertOk()
            ->assertSee('data-testid="quota-rescue"', false)
            ->assertSee('data-testid="reel-quota-rescued"', false);

        $this->travel(1)->minutes();
        $new = $this->reel();

        $this->assertSame(1, $service->quotaMax(), 'có Reels mới ⇒ về quota admin đặt');
        $this->assertSame([$new->id], $this->enqueue(1), 'dùng Reels mới, Reels phục hồi không được chọn nữa');

        $this->actingAs($this->admin)->get(route('admin.social-reels.index'))->assertOk()
            ->assertDontSee('data-testid="quota-rescue"', false)
            ->assertDontSee('data-testid="reel-quota-rescued"', false)
            ->assertSee('Kho Reels tạm ngưng do đủ quota');

        // Reels mới cũng hết ⇒ cứu hộ lại từ đầu (+2 so với quota admin đặt).
        $this->assertNotContains(null, $this->enqueue(1));
        $this->assertSame(3, $service->quotaMax());
    }

    public function test_unverified_or_paused_new_reel_does_not_end_rescue(): void
    {
        $this->reel();
        $service = app(ReelCommentService::class);
        $service->configurePick('sequential', 1);
        $this->enqueue(2);
        $this->assertSame(3, $service->quotaMax());

        $this->travel(1)->minutes();
        $this->reel()->update(['verified_at' => null]);
        $this->reel()->update(['is_active' => false]);

        $this->assertSame(3, $service->quotaMax());
    }

    public function test_no_rescue_while_general_reels_still_have_quota_or_when_store_is_empty(): void
    {
        $service = app(ReelCommentService::class);
        $service->configurePick('sequential', 1);
        $this->assertSame([null], $this->enqueue(1), 'kho trống: không có gì để phục hồi');
        $this->assertSame(1, $service->quotaMax());

        $special = $this->reel('nồi chiên');
        $general = $this->reel();
        $this->assertSame([$special->id, $general->id], $this->enqueue(2, 'Nồi chiên'), 'Reels từ khoá hết thì dùng Reels chung');
        $this->assertSame(1, $service->quotaMax());
        $this->assertSame(0, $this->notices());
    }

    public function test_concurrent_requests_do_not_raise_twice(): void
    {
        $rescue = app(ReelQuotaRescue::class);

        $this->assertSame(2, $rescue->raise(0, 5, 3, SocialReel::FACEBOOK));
        $this->assertSame(2, $rescue->raise(0, 5, 3, SocialReel::FACEBOOK), 'request thấy số cũ (0) không nâng chồng');
        $this->assertSame(1, $this->notices());
        $this->assertSame(4, $rescue->raise(2, 5, 3, SocialReel::FACEBOOK));
    }

    public function test_admin_saving_pick_settings_clears_rescue(): void
    {
        $this->reel();
        $service = app(ReelCommentService::class);
        $service->configurePick('sequential', 1);
        $this->enqueue(2);
        $this->assertSame(3, $service->quotaMax());

        $this->actingAs($this->admin)->put(route('admin.social-reels.pick'), ['mode' => 'random', 'max' => 10])->assertSessionHas('success');

        $this->assertSame(10, $service->quotaMax());
        $this->assertNull(app(ReelQuotaRescue::class)->since());
    }
}
