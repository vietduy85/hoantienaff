<?php

namespace Tests\Feature\CreditCard;

use App\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Tra cứu (tra-cuu.html) và Lựa chọn thẻ (nen-quet.html) theo bản thiết kế:
 * dữ liệu thật của chính user, các nút chưa có backend ghi "Sắp có".
 */
class LookupCompareRedesignTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private User $user;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();

        $this->user = User::factory()->create();
    }

    #[Test]
    public function lookup_lists_the_users_own_card_policies(): void
    {
        $this->makeUserCard($this->user->id, ['name' => 'Thẻ tra cứu của tôi', 'card_number_last4' => '4321']);
        $this->makeUserCard(User::factory()->create()->id, ['name' => 'Thẻ người khác']);

        $html = $this->actingAs($this->user)->get(route('credit-cards.lookup'))->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="cc-lookup-my-policies"', $html);
        $this->assertStringContainsString('Thẻ tra cứu của tôi', $html);
        $this->assertStringContainsString('•••• 4321', $html);
        $this->assertStringNotContainsString('Thẻ người khác', $html);
        $this->assertStringContainsString('Theo dõi thay đổi chính sách', $html);
        $this->assertStringContainsString('Sắp có', $html);
        $this->assertStringContainsString('data-testid="cc-lookup-hints"', $html);
    }

    #[Test]
    public function lookup_without_cards_points_to_card_management(): void
    {
        $this->actingAs($this->user)->get(route('credit-cards.lookup'))
            ->assertOk()
            ->assertSee('Thêm thẻ ở Quản lý thẻ');
    }

    #[Test]
    public function compare_page_uses_the_design_layout_and_keeps_the_engine(): void
    {
        $category = $this->makeSystemCategory(['name' => 'Giáo dục']);

        $html = $this->actingAs($this->user)
            ->get(route('credit-cards.compare', ['cat' => $category->id]))
            ->assertOk()
            ->getContent();

        foreach (['compare-mode-need', 'compare-mode-optimize', 'compare-quick-categories', 'optimize-options', 'spending-load-panel'] as $testId) {
            $this->assertStringContainsString('data-testid="'.$testId.'"', $html);
        }

        $decoded = str_replace('\\/', '/', html_entity_decode($html, ENT_QUOTES | ENT_HTML5));

        $this->assertStringContainsString('Giáo dục', $html);
        $this->assertMatchesRegularExpression('/initialCategoryId(?:\\\\u0022|")?:'.$category->id.'\b/', $decoded);
        // Engine cũ vẫn là nguồn số liệu.
        $this->assertStringContainsString('so-sanh', $decoded);
        $this->assertStringContainsString('de-xuat', $decoded);
        $this->assertStringContainsString('#toi-uu', $html);
    }
}
