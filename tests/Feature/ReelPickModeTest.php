<?php

namespace Tests\Feature;

use App\Models\LinkRequest;
use App\Models\SocialReel;
use App\Models\SocialReelComment;
use App\Models\User;
use App\Services\Social\ReelCommentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Cách chọn Reels cho mỗi link: cân bằng (cũ), ngẫu nhiên, lần lượt, và hạn mức link mỗi Reels. */
class ReelPickModeTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    /** @var list<SocialReel> */
    private array $reels = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.meta.reels_enabled' => true, 'services.meta.reels_mode' => 'queue']);
    }

    private function reel(?string $keywords = null): SocialReel
    {
        $n = count($this->reels) + 1;

        return $this->reels[] = SocialReel::create([
            'platform' => SocialReel::FACEBOOK,
            'media_id' => (string) (9000 + $n),
            'permalink' => 'https://www.facebook.com/reel/'.(9000 + $n),
            'keywords' => $keywords,
            'is_active' => true,
            'verified_at' => now(),
        ]);
    }

    private function link(string $name = 'Sản phẩm', ?User $user = null): LinkRequest
    {
        $i = ++$this->seq;

        return LinkRequest::create([
            'user_id' => ($user ?? User::factory()->create())->id,
            'original_url' => 'https://shopee.vn/product/1/'.$i,
            'platform' => 'Shopee',
            'affiliate_url' => 'https://s.shopee.vn/aff'.$i,
            'status' => 'completed',
            'product_name' => $name.' '.$i,
            'item_id' => (string) (100 + $i),
        ]);
    }

    /** Xếp n link vào hàng chờ, trả danh sách id Reels theo thứ tự. */
    private function enqueue(int $n, string $name = 'Sản phẩm'): array
    {
        $service = app(ReelCommentService::class);
        $picked = [];

        for ($k = 0; $k < $n; $k++) {
            $result = $service->commentForLink($this->link($name), 'facebook');
            $picked[] = SocialReel::where('permalink', $result['reel_url'])->value('id');
        }

        return $picked;
    }

    private function pick(string $mode, int $max): void
    {
        app(ReelCommentService::class)->configurePick($mode, $max);
    }

    public function test_default_is_balanced_and_picks_least_used_reel(): void
    {
        [$a, $b] = [$this->reel(), $this->reel()];
        $a->update(['usage_count' => 5]);

        $this->assertSame('balanced', app(ReelCommentService::class)->pickMode());
        $this->assertSame([$b->id, $b->id], $this->enqueue(2), 'cân bằng dựa vào số lần đã đăng, không dùng hạn mức');
    }

    public function test_sequential_fills_each_reel_up_to_quota_then_stops(): void
    {
        [$a, $b, $c] = [$this->reel(), $this->reel(), $this->reel()];
        $this->pick('sequential', 2);

        $this->assertSame([$a->id, $a->id, $b->id, $b->id, $c->id, $c->id], $this->enqueue(6), 'dồn từng Reels đến đủ quota');
        $this->assertSame([$a->id => 2, $b->id => 2, $c->id => 2], app(ReelCommentService::class)->quotaUsed());
        $this->assertSame(2, app(ReelCommentService::class)->quotaMax(), 'chưa hết sạch thì chưa nâng quota');
    }

    public function test_random_never_exceeds_quota(): void
    {
        [$a, $b, $c] = [$this->reel(), $this->reel(), $this->reel()];
        $this->pick('random', 3);

        $picked = $this->enqueue(9);

        $this->assertSame(
            [$a->id => 3, $b->id => 3, $c->id => 3],
            collect($picked)->filter()->countBy()->sortKeys()->all(),
            'mỗi Reels đúng quota, dù thứ tự ngẫu nhiên',
        );
    }

    public function test_balanced_mode_also_respects_quota(): void
    {
        [$a, $b] = [$this->reel(), $this->reel()];
        $this->pick('balanced', 1);

        $this->assertEqualsCanonicalizing([$a->id, $b->id], $this->enqueue(2));
        $this->assertSame([$a->id => 1, $b->id => 1], app(ReelCommentService::class)->quotaUsed());
    }

    public function test_keyword_reel_wins_and_general_reels_are_used_otherwise(): void
    {
        $general = $this->reel();
        $special = $this->reel('nồi chiên');
        $this->pick('sequential', 2);

        $this->assertSame([$special->id, $special->id], $this->enqueue(2, 'Nồi chiên không dầu'), 'khớp từ khoá thì dùng Reels từ khoá');
        $this->assertSame([$general->id], $this->enqueue(1, 'Nồi chiên 5L'), 'Reels từ khoá hết quota thì dùng Reels chung');
        $this->assertSame([$general->id], $this->enqueue(1, 'Áo thun'), 'không khớp thì dùng Reels chung');
    }

    public function test_test_and_failed_comments_do_not_count_and_changing_quota_reclassifies(): void
    {
        [$a, $b] = [$this->reel(), $this->reel()];
        $this->pick('sequential', 2);
        $this->enqueue(2);
        $this->assertSame([$a->id => 2], app(ReelCommentService::class)->quotaUsed());

        SocialReelComment::create(['social_reel_id' => $b->id, 'user_id' => User::factory()->create()->id, 'platform' => 'facebook', 'message' => 'x', 'status' => SocialReelComment::PUBLISHED, 'is_test' => true]);
        SocialReelComment::where('social_reel_id', $a->id)->first()->update(['status' => SocialReelComment::FAILED]);
        $this->assertSame([$a->id => 1], app(ReelCommentService::class)->quotaUsed(), 'comment thử / lỗi không tính');

        $this->assertSame([$a->id, $b->id], $this->enqueue(2));

        // A=2, B=1. Giảm quota xuống 1: cả hai hết quota; tăng lên 3: dùng lại A trước.
        $this->pick('sequential', 1);
        $this->assertSame(1, app(ReelCommentService::class)->quotaMax());
        $this->pick('sequential', 3);
        $this->assertSame([$a->id], $this->enqueue(1));
    }

    public function test_admin_page_splits_in_use_and_quota_full_reels(): void
    {
        [$a, $b] = [$this->reel(), $this->reel()];
        $this->pick('sequential', 1);
        $this->enqueue(1);
        Role::findOrCreate('Admin', 'web');
        $admin = User::factory()->create();
        $admin->assignRole('Admin');

        $html = $this->actingAs($admin)->get(route('admin.social-reels.index'))->assertOk()
            ->assertSee('data-testid="reel-quota-full-title"', false)
            ->assertSee('Kho Reels tạm ngưng do đủ quota')
            ->assertSee('1/1')
            ->getContent();

        $inUse = Str::between($html, 'data-testid="reel-list-title"', 'data-testid="reel-quota-full-title"');
        $quotaFull = Str::between($html, 'data-testid="reel-quota-full-title"', '100 comment gần nhất');
        $this->assertStringContainsString($b->permalink, $inUse, 'B còn quota nằm ở kho đang dùng');
        $this->assertStringNotContainsString($a->permalink, $inUse);
        $this->assertStringContainsString($a->permalink, $quotaFull, 'A hết quota nằm ở kho tạm ngưng');
        $this->assertStringNotContainsString($b->permalink, $quotaFull);

        $this->pick('sequential', 5);
        $this->actingAs($admin)->get(route('admin.social-reels.index'))->assertOk()
            ->assertDontSee('data-testid="reel-quota-full-title"', false);
    }

    public function test_keywords_match_without_case_or_accents_and_admin_can_edit_them(): void
    {
        $general = $this->reel();
        $special = $this->reel();
        Role::findOrCreate('Admin', 'web');
        $admin = User::factory()->create();
        $admin->assignRole('Admin');

        $this->actingAs($admin)->put(route('admin.social-reels.keywords', $special), ['keywords' => ' Nồi chiên ,  air  fryer, nồi CHIÊN ,, '])
            ->assertSessionHas('success');
        $this->assertSame('Nồi chiên, air fryer', $special->fresh()->keywords, 'bỏ trùng, khoảng trắng thừa');

        $this->assertSame([$special->id], $this->enqueue(1, 'NOI CHIEN khong dau 5L'), 'tên không dấu vẫn khớp từ khoá có dấu');
        $this->assertSame([$special->id], $this->enqueue(1, 'Nồi Chiên Air Fryer'));
        $this->assertSame([$general->id], $this->enqueue(1, 'Áo thun'));

        $this->actingAs($admin)->put(route('admin.social-reels.keywords', $special), ['keywords' => ''])->assertSessionHas('success');
        $this->assertNull($special->fresh()->keywords);
    }

    public function test_preview_and_duplicates_do_not_use_up_the_limit(): void
    {
        [$a, $b] = [$this->reel(), $this->reel()];
        $this->pick('sequential', 2);
        $service = app(ReelCommentService::class);

        $link = $this->link();
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame($a->id, $service->previewForLink($link, 'facebook')['reel_id']);
        }
        $this->assertSame([], $service->quotaUsed(), 'xem trước không tính');

        $service->commentForLink($link, 'facebook');
        $service->commentForLink($link, 'facebook');
        $this->assertSame([$a->id => 1], $service->quotaUsed(), 'cùng link bấm lại không tính thêm');
        $this->assertSame(1, SocialReelComment::count());
    }

    public function test_paused_reel_is_skipped(): void
    {
        [$a, $b] = [$this->reel(), $this->reel()];
        $a->update(['is_active' => false]);
        $this->pick('sequential', 3);

        $this->assertSame([$b->id, $b->id, $b->id], $this->enqueue(3));
    }

    public function test_admin_saves_pick_settings_with_validation_operator_cannot(): void
    {
        $this->reel();
        Role::findOrCreate('Admin', 'web');
        Role::findOrCreate('Operator', 'web');
        $admin = User::factory()->create();
        $admin->assignRole('Admin');
        $operator = User::factory()->create();
        $operator->assignRole('Operator');
        $route = route('admin.social-reels.pick');

        $this->actingAs($admin)->put($route, ['mode' => 'chaos', 'max' => 3])->assertSessionHasErrors('mode');
        $this->actingAs($admin)->put($route, ['mode' => 'random', 'max' => 0])->assertSessionHasErrors('max');
        $this->actingAs($admin)->put($route, ['mode' => 'random', 'max' => 501])->assertSessionHasErrors('max');

        $this->actingAs($admin)->put($route, ['mode' => 'sequential', 'max' => 4])
            ->assertRedirect(route('admin.social-reels.index'))->assertSessionHas('success');

        $service = app(ReelCommentService::class);
        $this->assertSame('sequential', $service->pickMode());
        $this->assertSame(4, $service->pickMax());

        $this->actingAs($admin)->get(route('admin.social-reels.index'))->assertOk()
            ->assertSee('Cách chọn Reels cho mỗi link')
            ->assertSee('Lần lượt (theo thứ tự thêm vào Kho)')
            ->assertSee('tối đa', false);

        $this->actingAs($operator)->put($route, ['mode' => 'random', 'max' => 2])->assertForbidden();
        $this->actingAs($operator)->get(route('admin.social-reels.index'))->assertOk()
            ->assertSee('data-testid="pick-settings"', false)
            ->assertDontSee(route('admin.social-reels.pick'), false);
        $this->assertSame('sequential', $service->pickMode());
    }
}
