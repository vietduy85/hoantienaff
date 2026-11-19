<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\PolicyMccProfile;
use App\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Hướng dẫn "Bí kíp sử dụng thẻ tín dụng": mỗi thẻ hệ thống đang bật có "Lưu ý" ⇒ một khối bí kíp,
 * nội dung lấy đúng từ dữ liệu chính sách (không tự viết quy định).
 */
class CardTipsGuideTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();
    }

    #[Test]
    public function it_lists_tips_from_active_system_templates_only(): void
    {
        $bank = $this->makeBank(['slug' => 'msb', 'short_name' => 'MSB']);
        $template = $this->makeSystemTemplate([
            'name' => 'MSB mDigi Mastercard',
            'applicable_bank_id' => $bank->id,
            'user_notice' => "• Hoàn 5% cho mua sắm online\n• Không hoàn: nạp ví điện tử",
        ]);
        PolicyMccProfile::create([
            'policy_template_id' => $template->id,
            'name' => 'Hồ sơ',
            'annual_fee_primary' => '599000',
            'annual_spend_for_annual_fee_waiver' => '60000000',
        ]);
        $this->makeSystemTemplate(['name' => 'Thẻ đã tắt', 'is_active' => false, 'user_notice' => 'Không được hiện']);
        $this->makeSystemTemplate(['name' => 'Thẻ không có lưu ý', 'user_notice' => null]);

        $html = $this->actingAs(User::factory()->create())
            ->get(route('guide.show', 'bi-kip-the-tin-dung'))
            ->assertOk()
            ->assertSee('data-testid="card-tips-list"', false)
            ->getContent();

        $this->assertSame(1, substr_count($html, 'data-testid="card-tip"'));
        $this->assertStringContainsString('MSB mDigi Mastercard', $html);
        $this->assertStringContainsString('Hoàn 5% cho mua sắm online', $html);
        $this->assertStringContainsString('Không hoàn: nạp ví điện tử', $html);
        $this->assertStringContainsString('Chi tiêu năm để miễn/hoàn phí', $html);
        $this->assertStringNotContainsString('Thẻ đã tắt', $html);
        $this->assertStringNotContainsString('Thẻ không có lưu ý', $html);
    }

    #[Test]
    public function the_guide_center_lists_the_tips_guide_in_the_card_module(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('guide.index', ['module' => 'card']))
            ->assertOk()
            ->assertSee('Bí kíp sử dụng thẻ tín dụng')
            ->assertSee('href="'.route('guide.show', 'bi-kip-the-tin-dung').'"', false);
    }
}
