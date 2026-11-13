<?php

namespace Tests\Feature;

use App\Models\LinkRequest;
use App\Models\SocialReel;
use App\Models\User;
use App\Services\Social\ReelBotService;
use App\Services\Social\ReelCommentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Mẫu câu comment Reels: admin sửa, bot / API / đăng tay dùng chung, chỉ thay link bằng link hoàn tiền thật. */
class ReelCommentTemplateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.meta.reels_enabled' => true, 'services.meta.reels_mode' => 'queue']);
        SocialReel::create(['platform' => SocialReel::FACEBOOK, 'media_id' => '9001', 'permalink' => 'https://www.facebook.com/reel/9001', 'is_active' => true, 'verified_at' => now()]);
    }

    private function admin(string $role = 'Admin'): User
    {
        Role::findOrCreate($role, 'web');
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function queueLinks(): void
    {
        $user = User::factory()->create();
        foreach (['Nồi chiên 5L', 'Áo thun'] as $i => $name) {
            app(ReelCommentService::class)->commentForLink(LinkRequest::create([
                'user_id' => $user->id, 'original_url' => 'https://shopee.vn/product/1/'.$i, 'platform' => 'Shopee',
                'affiliate_url' => 'https://s.shopee.vn/aff'.$i, 'status' => 'completed', 'product_name' => $name, 'item_id' => (string) (100 + $i),
            ]), 'facebook');
        }
    }

    public function test_default_template_keeps_current_format(): void
    {
        $this->queueLinks();

        $message = app(ReelCommentService::class)->queueBatches()->first()['message'];

        $this->assertSame(implode("\n", [
            ReelCommentService::QUEUE_HEADER, '',
            '1️⃣ Nồi chiên 5L', '👉 https://s.shopee.vn/aff0', '',
            '2️⃣ Áo thun', '👉 https://s.shopee.vn/aff1', '',
            ReelCommentService::QUEUE_FOOTER,
        ]), $message, 'chưa sửa mẫu thì comment giữ nguyên như trước');
    }

    public function test_admin_template_is_used_by_bot_with_real_cashback_links(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->put(route('admin.social-reels.template'), [
            'header' => "SĂN DEAL\r\nCÙNG EM",
            'item' => 'Mua {ten_san_pham} tại đây {link}',
            'footer' => '',
        ])->assertRedirect(route('admin.social-reels.queue'))->assertSessionHas('success');

        $this->queueLinks();
        $bot = app(ReelBotService::class);
        $bot->configure(ReelBotService::AUTO, 10, 30);
        $batch = $bot->next();

        $this->assertSame('post', $batch['action']);
        $this->assertSame(
            "SĂN DEAL\nCÙNG EM\n\nMua Nồi chiên 5L tại đây https://s.shopee.vn/aff0\n\nMua Áo thun tại đây https://s.shopee.vn/aff1",
            $batch['message'],
            'chân để trống thì bỏ; link là link hoàn tiền thật',
        );

        $this->actingAs($admin)->get(route('admin.social-reels.queue'))->assertOk()
            ->assertSee('data-testid="comment-template"', false)
            ->assertSee('Mua Nồi chiên không dầu 5L tại đây https://s.shopee.vn/vidu1');

        $this->actingAs($admin)->put(route('admin.social-reels.template'), ['reset' => 1])->assertSessionHas('success');
        $this->assertSame(ReelCommentService::QUEUE_ITEM, app(ReelCommentService::class)->template()['item']);
    }

    public function test_item_template_requires_link_and_operator_cannot_edit(): void
    {
        $this->actingAs($this->admin())->put(route('admin.social-reels.template'), ['header' => 'x', 'item' => 'Mua {ten_san_pham} nhé', 'footer' => 'y'])
            ->assertSessionHasErrors('item');
        $this->assertSame(ReelCommentService::QUEUE_ITEM, app(ReelCommentService::class)->template()['item']);

        $operator = $this->admin('Operator');
        $this->actingAs($operator)->put(route('admin.social-reels.template'), ['item' => '{link}'])->assertForbidden();
    }
}
