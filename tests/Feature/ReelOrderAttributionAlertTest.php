<?php

namespace Tests\Feature;

use App\Models\AffiliateOrderItem;
use App\Models\LinkRequest;
use App\Models\SocialReel;
use App\Models\SocialReelComment;
use App\Models\User;
use App\Services\Social\ReelOrderAttributionAlert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Cảnh báo đơn nghi người khác mua bằng link cá nhân đã đăng công khai lên Reels. */
class ReelOrderAttributionAlertTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Carbon $postedAt;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['username' => 'usera']);
        $this->postedAt = Carbon::parse('2026-11-07 09:01:00');

        $reel = SocialReel::create([
            'platform' => SocialReel::FACEBOOK,
            'media_id' => '9001',
            'permalink' => 'https://www.facebook.com/reel/9001',
            'is_active' => true,
            'verified_at' => now(),
        ]);
        $link = LinkRequest::create([
            'user_id' => $this->user->id,
            'original_url' => 'https://shopee.vn/product/1/555',
            'platform' => 'Shopee',
            'affiliate_url' => 'https://s.shopee.vn/aff1',
            'status' => 'completed',
            'product_name' => 'Nồi chiên X',
            'item_id' => '555',
        ]);
        SocialReelComment::create([
            'social_reel_id' => $reel->id,
            'link_request_id' => $link->id,
            'user_id' => $this->user->id,
            'platform' => 'facebook',
            'message' => 'Nồi chiên X',
            'status' => SocialReelComment::PUBLISHED,
            'published_at' => $this->postedAt,
        ]);
    }

    private function order(string $orderId, ?string $clickedAt, array $extra = []): AffiliateOrderItem
    {
        return AffiliateOrderItem::factory()->create(array_merge([
            'order_id' => $orderId,
            'user_id' => $this->user->id,
            'username' => 'usera',
            'item_id' => '555',
            'item_name' => 'Nồi chiên X',
            'quantity' => 1,
            'clicked_at' => $clickedAt,
            'ordered_at' => $clickedAt ?? '2026-11-07 10:00:00',
            'affiliate_status' => 'Đang chờ xử lý',
        ], $extra));
    }

    private function alert(): ReelOrderAttributionAlert
    {
        return app(ReelOrderAttributionAlert::class);
    }

    public function test_single_order_or_quantity_two_is_not_flagged(): void
    {
        $this->order('ORD1', '2026-11-07 09:03:00', ['quantity' => 2]);

        $this->assertCount(0, $this->alert()->suspects());
    }

    public function test_second_order_with_different_click_after_reel_post_is_flagged(): void
    {
        $this->order('ORD1', '2026-11-07 09:03:00');
        $this->order('ORD2', '2026-11-07 20:00:00');

        $suspects = $this->alert()->suspects();
        $this->assertCount(1, $suspects);
        $this->assertSame(['ORD1', 'ORD2'], $suspects[0]->orders->pluck('order_id')->all());
        $this->assertSame('https://www.facebook.com/reel/9001', $suspects[0]->reel_url);
    }

    public function test_not_flagged_when_same_click_before_post_cancelled_or_other_item(): void
    {
        // Cùng một lần bấm link (2 shop trong 1 lần mua) = cùng một người.
        $this->order('ORD1', '2026-11-07 09:03:00');
        $this->order('ORD2', '2026-11-07 09:03:00');
        // Trước khi link lên Reels, đơn bị hủy, sản phẩm khác: không tính.
        $this->order('ORD3', '2026-11-06 20:00:00');
        $this->order('ORD4', '2026-11-07 21:00:00', ['affiliate_status' => AffiliateOrderItem::STATUS_CANCELLED]);
        $this->order('ORD5', '2026-11-07 22:00:00', ['item_id' => '777']);

        $this->assertCount(0, $this->alert()->suspects());
    }

    public function test_acknowledge_hides_group_until_a_new_order_arrives(): void
    {
        $this->order('ORD1', '2026-11-07 09:03:00');
        $this->order('ORD2', '2026-11-07 20:00:00');
        $group = $this->alert()->suspects()->first();

        $this->alert()->acknowledge($group->user_id, $group->item_id, $group->key);
        $this->assertCount(0, $this->alert()->suspects());
        $this->assertSame(0, $this->alert()->count());

        $this->order('ORD3', '2026-11-08 08:00:00');
        $this->assertCount(1, $this->alert()->suspects());
    }

    public function test_admin_sees_alert_and_can_acknowledge_member_cannot(): void
    {
        $this->order('ORD1', '2026-11-07 09:03:00');
        $this->order('ORD2', '2026-11-07 20:00:00');

        Role::findOrCreate('Admin', 'web');
        $admin = User::factory()->create();
        $admin->assignRole('Admin');

        $this->actingAs($admin)->get(route('dashboard'))->assertOk()->assertSee('data-testid="reel-suspect-toast"', false);
        $this->actingAs($admin)->get(route('admin.tiktok-order-sync.index'))->assertOk()
            ->assertSee('data-testid="reel-suspect-alert"', false)
            ->assertSee('ORD2')
            ->assertDontSee('data-testid="reel-suspect-toast"', false);

        $group = $this->alert()->suspects()->first();
        $payload = ['user_id' => $group->user_id, 'item_id' => $group->item_id, 'key' => $group->key];

        $member = User::factory()->create();
        $this->actingAs($member)->post(route('admin.tiktok-order-sync.reel-suspect-ack'), $payload)->assertForbidden();
        $this->assertCount(1, $this->alert()->suspects());

        $this->actingAs($admin)->post(route('admin.tiktok-order-sync.reel-suspect-ack'), $payload)->assertRedirect();
        $this->assertCount(0, $this->alert()->suspects());
        $this->actingAs($admin)->get(route('dashboard'))->assertOk()->assertDontSee('data-testid="reel-suspect-toast"', false);
    }
}
