<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GuideCenterTest extends TestCase
{
    use RefreshDatabase;

    private const CARD_SLUGS = [
        'quan-ly-the', 'nhap-giao-dich', 'sao-ke-the', 'bao-cao-chi-tieu',
        'so-thu-chi', 'lua-chon-the', 'tra-cuu-the-mcc', 'hoan-kep-the-va-aff', 'cai-dat-the',
        'bi-kip-the-tin-dung',
    ];

    private const EXISTING_SLUGS = [
        'cam-nang-san-sale', 'cach-tao-link-hoan-tien', 'truong-hop-khong-hoan-tien',
        'tra-cuu-don-hang', 'huong-dan-rut-tien', 'cau-hoi-thuong-gap',
        'thuat-ngu-affiliate', 'meo-san-flash-sale',
    ];

    public function test_guest_is_redirected(): void
    {
        $this->get(route('guide.index'))->assertRedirect();
    }

    public function test_index_shows_two_modules_filters_and_every_guide(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('guide.index'))->assertOk();
        $response->assertSee('data-testid="guide-module-aff"', false)
            ->assertSee('data-testid="guide-module-card"', false)
            ->assertSee('data-testid="guide-filters"', false)
            ->assertSee('data-testid="guide-bridge"', false)
            ->assertSee('Mẹo &amp; Kiến thức', false);

        // Giữ lại mọi bài hiện có và có đủ bài của module thẻ tín dụng.
        foreach (array_merge(self::EXISTING_SLUGS, self::CARD_SLUGS) as $slug) {
            $response->assertSee('href="'.route('guide.show', $slug).'"', false);
        }
    }

    public function test_every_guide_page_renders(): void
    {
        $user = User::factory()->create();

        // Bí kíp đọc dữ liệu thẻ (DB creditcard) ⇒ có test riêng: CardTipsGuideTest.
        foreach (array_diff(array_merge(self::EXISTING_SLUGS, self::CARD_SLUGS), ['bi-kip-the-tin-dung']) as $slug) {
            $this->actingAs($user)->get(route('guide.show', $slug))->assertOk();
        }
    }

    public function test_card_guides_have_illustrations_with_red_highlight(): void
    {
        $user = User::factory()->create();

        foreach (array_diff(self::CARD_SLUGS, ['bi-kip-the-tin-dung']) as $slug) {
            $html = $this->actingAs($user)->get(route('guide.show', $slug))->assertOk()
                ->assertSee('data-testid="guide-illustrated"', false)
                ->getContent();
            $this->assertStringContainsString('border-red-500', $html, $slug);
            $this->assertStringContainsString('Thẻ tín dụng', $html, $slug);
        }
    }

    public function test_install_app_guide_sits_above_double_cashback_and_covers_every_device(): void
    {
        $user = User::factory()->create();

        // Thẻ lớn "Cài đặt App" nằm TRÊN thẻ "Hoàn tiền kép".
        $index = $this->actingAs($user)->get(route('guide.index'))->assertOk()->getContent();
        $app = strpos($index, 'data-testid="guide-install-app"');
        $bridge = strpos($index, 'data-testid="guide-bridge"');
        $this->assertNotFalse($app);
        $this->assertNotFalse($bridge);
        $this->assertLessThan($bridge, $app);
        $this->assertStringContainsString('href="'.route('guide.show', 'cai-dat-app').'"', $index);

        // Bài có đủ iPhone / Android / máy tính, mỗi phần có ảnh minh họa khoanh đỏ.
        $html = $this->actingAs($user)->get(route('guide.show', 'cai-dat-app'))->assertOk()
            ->assertSee('data-testid="guide-illustrated"', false)
            ->assertSee('data-testid="install-guide-ios"', false)
            ->assertSee('data-testid="install-guide-android"', false)
            ->assertSee('data-testid="install-guide-desktop"', false)
            ->assertSee('Thêm vào MH chính')
            ->assertSee('Cài đặt ứng dụng')
            ->getContent();
        $this->assertGreaterThanOrEqual(11, substr_count($html, 'border-red-500'));
    }

    public function test_back_links_and_index_keep_the_module_filter(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('guide.show', 'quan-ly-the'))
            ->assertSee('href="'.route('guide.index', ['module' => 'card']).'"', false);
        $this->actingAs($user)->get(route('guide.show', 'cam-nang-san-sale'))
            ->assertSee('href="'.route('guide.index', ['module' => 'aff']).'"', false);

        $this->actingAs($user)->get(route('guide.index', ['module' => 'card']))->assertSee("filter: 'card'", false);
        $this->actingAs($user)->get(route('guide.index', ['module' => 'bậy']))->assertSee("filter: 'all'", false);
        $this->actingAs($user)->get(route('guide.index'))->assertSee("filter: 'all'", false);
    }

    public function test_unknown_guide_is_404_and_facebook_guide_still_works(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/guide/khong-ton-tai')->assertNotFound();
        $this->actingAs($user)->get(route('guide.facebook-link'))->assertOk();
    }
}
