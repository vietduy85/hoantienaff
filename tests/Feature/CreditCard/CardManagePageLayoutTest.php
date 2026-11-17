<?php

namespace Tests\Feature\CreditCard;

use App\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Giao diện "Quản lý thẻ tín dụng": đầu trang, 4 chỉ số, tab trạng thái, dòng thẻ.
 * Chỉ khoá phần hiển thị; số liệu lấy từ `CreditCardOverviewService` (không tính lại ở view).
 */
class CardManagePageLayoutTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private User $owner;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();

        $this->owner = User::factory()->create();
    }

    #[Test]
    public function empty_state_keeps_the_add_button_and_hides_the_summary(): void
    {
        $this->actingAs($this->owner)->get(route('credit-cards.manage'))
            ->assertOk()
            ->assertSee('data-testid="add-card-button"', false)
            ->assertSee('Chưa có thẻ nào')
            ->assertDontSee('data-testid="manage-summary"', false);
    }

    #[Test]
    public function page_shows_summary_status_tabs_and_card_rows_with_limit_usage(): void
    {
        $bank = $this->makeBank();
        $this->actingAs($this->owner)->postJson(route('credit-cards.api.cards.store'), [
            'bank_id' => $bank->id,
            'name' => 'Thẻ MB Visa chính',
            'credit_limit' => 50000000,
            'annual_fee' => 500000,
            'next_annual_fee_date' => '2027-03-15',
        ])->assertCreated();
        $this->actingAs($this->owner)->postJson(route('credit-cards.api.cards.store'), [
            'bank_id' => $bank->id,
            'name' => 'Thẻ chưa khai hạn mức',
        ])->assertCreated();

        $html = $this->actingAs($this->owner)->get(route('credit-cards.manage'))
            ->assertOk()
            ->assertSee('Quản lý thẻ tín dụng')
            ->assertSee('data-testid="manage-summary"', false)
            ->assertSee('data-testid="card-status-tabs"', false)
            ->assertSee('Đang sử dụng')
            ->getContent();

        $this->assertSame(2, substr_count($html, 'data-testid="card-row"'));
        $this->assertSame(2, substr_count($html, 'data-status="active"'));
        // Mỗi dòng có "Phí thường niên", không còn "Đã chi tiêu" / thanh % hạn mức; badge là "Chính sách hoàn tiền".
        $this->assertSame(2, substr_count($html, 'data-testid="card-annual-fee"'));
        $this->assertStringNotContainsString('data-testid="card-limit-usage"', $html);
        $this->assertStringContainsString('Phí thường niên', $html);
        $this->assertStringContainsString('Chính sách hoàn tiền', $html);
        // Thẻ có chữ "Visa" ⇒ vẽ biểu tượng Visa (thẻ không nhận ra mạng thì không vẽ).
        $this->assertStringContainsString('>VISA</text>', $html);
        // Ngày tính phí kế tiếp nằm dưới phí thường niên; thẻ chưa khai thì "Chưa khai".
        $this->assertSame(2, substr_count($html, 'data-testid="card-next-annual-fee-date"'));
        $this->assertStringContainsString('15/03/2027', $html);
        // Hình thẻ không còn logo; tên ngân hàng là chữ in hoa, không dấu.
        $this->assertStringNotContainsString('rounded-full bg-white object-contain', $html);
    }

    #[Test]
    public function another_users_cards_never_appear(): void
    {
        $other = User::factory()->create();
        $this->actingAs($other)->postJson(route('credit-cards.api.cards.store'), [
            'bank_id' => $this->makeBank()->id,
            'name' => 'Thẻ người khác',
        ])->assertCreated();

        $this->actingAs($this->owner)->get(route('credit-cards.manage'))
            ->assertOk()
            ->assertDontSee('Thẻ người khác');
    }
}
