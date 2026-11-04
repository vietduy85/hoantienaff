<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\Category;
use App\Models\CreditCard\UserCard;
use App\Models\User;
use App\Services\CreditCard\CreditCardTransactionService;
use App\Services\CreditCard\StatementPeriodService;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * "Nên làm: …" trên thẻ Tổng quan (thiết kế v3, logic của `cardHTML()`):
 *   1. Ưu tiên điều kiện của thẻ (theo chính sách hoàn tiền) CHƯA đạt.
 *   2. Hết điều kiện thiếu ⇒ danh mục còn nhiều cashback nhất, phần nhận thêm bị
 *      kẹp bởi trần cashback còn lại của thẻ.
 *   3. Thẻ hết kỳ chi tiêu / không còn gì để gợi ý ⇒ không có khối gợi ý.
 */
class OverviewActionTipTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private User $owner;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();

        $this->owner = User::factory()->create();
    }

    #[Test]
    public function an_unmet_policy_minimum_comes_first(): void
    {
        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '5000000']);
        $food = $this->makeSystemCategory(['name' => 'Ăn uống']);

        $this->makePolicyForCard(
            $card,
            [['name' => 'Bậc 1', 'min' => 0, 'max' => null, 'cap_period' => '500000.00']],
            [['category_id' => $food->id, 'percent' => '10.000', 'cap_cat' => '300000.00', 'quota' => true]],
            ['min_total_spend' => '3000000'],
        );
        $this->spend($card, $food, '1000000');

        $tip = $this->cardData()['tip'];

        $this->assertSame('condition', $tip['kind']);
        $text = $this->text($tip['html']);
        $this->assertStringContainsString('chi thêm 2.000.000 đ để đạt chi tiêu tối thiểu', $text);
        // Điều kiện để nhận tới min(trần còn lại, cashback danh mục còn nhận được).
        $this->assertStringContainsString('điều kiện để nhận tới', $text);
    }

    #[Test]
    public function with_conditions_met_the_richest_category_is_suggested_and_capped_by_the_card_ceiling(): void
    {
        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '5000000']);
        $food = $this->makeSystemCategory(['name' => 'Ăn uống']);
        $travel = $this->makeSystemCategory(['name' => 'Du lịch']);

        // Trần thẻ 150.000 < phần còn lại của Du lịch (400.000) ⇒ nhận thêm tối đa 150.000.
        $this->makePolicyForCard(
            $card,
            [['name' => 'Bậc 1', 'min' => 0, 'max' => null, 'cap_period' => '150000.00']],
            [
                ['category_id' => $food->id, 'percent' => '10.000', 'cap_cat' => '100000.00', 'quota' => true],
                ['category_id' => $travel->id, 'percent' => '10.000', 'cap_cat' => '400000.00', 'quota' => true],
            ],
        );

        $data = $this->cardData();
        $tip = $data['tip'];

        $this->assertSame('quota', $tip['kind']);
        $text = $this->text($tip['html']);
        $this->assertStringContainsString('cho Du lịch', $text);
        $this->assertStringContainsString('để nhận thêm 150.000 đ', $text);
        $this->assertSame('150000.00', $data['cashback']['cap_left']);
    }

    #[Test]
    public function an_expired_spending_period_gets_no_tip(): void
    {
        $today = CarbonImmutable::parse('2026-11-05');
        $this->travelTo($today);

        $card = $this->makeUserCard($this->owner->id, [
            'statement_day' => 15,
            'spending_deadline_day' => 1,
            'desired_spend' => '5000000',
        ]);
        $food = $this->makeSystemCategory(['name' => 'Ăn uống']);
        $this->makePolicyForCard(
            $card,
            [['name' => 'Bậc 1', 'min' => 0, 'max' => null, 'cap_period' => '500000.00']],
            [['category_id' => $food->id, 'percent' => '10.000', 'cap_cat' => '300000.00', 'quota' => true]],
        );

        $this->assertNull($this->cardData()['tip']);

        // Khối gợi ý vẫn render (để Alpine bật lại sau refresh) nhưng ẩn sẵn.
        $html = $this->actingAs($this->owner)->get('/thetindung')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/data-testid="card-tip"[^>]*style="display:none"/s', $html);
    }

    #[Test]
    public function the_tip_can_be_hidden_and_the_choice_is_a_display_option(): void
    {
        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '5000000']);
        $food = $this->makeSystemCategory(['name' => 'Ăn uống']);
        $this->makePolicyForCard(
            $card,
            [['name' => 'Bậc 1', 'min' => 0, 'max' => null, 'cap_period' => '500000.00']],
            [['category_id' => $food->id, 'percent' => '10.000', 'cap_cat' => '300000.00', 'quota' => true]],
        );

        $html = $this->actingAs($this->owner)->get('/thetindung')->assertOk()->getContent();

        $this->assertStringContainsString('Nên làm: ', $html);
        $this->assertStringContainsString('@click="hideTips()"', $html);
        $this->assertStringContainsString("showSection('tip')", $html);
        $this->assertMatchesRegularExpression('/data-testid="toggle-tip"[^>]*\schecked/', $html);
    }

    private function cardData(): array
    {
        return $this->actingAs($this->owner)
            ->getJson(route('credit-cards.api.overview'))
            ->assertOk()
            ->json('data.cards.0');
    }

    private function text(string $html): string
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', str_replace("\u{00A0}", ' ', $text)));
    }

    private function spend(UserCard $card, Category $category, string $amount): void
    {
        [$start] = app(StatementPeriodService::class)->currentBoundaries($card, CarbonImmutable::now());
        $date = CarbonImmutable::now()->subDay();

        app(CreditCardTransactionService::class)->create($card, [
            'transaction_date' => ($date->lessThan($start) ? $start : $date)->toDateString(),
            'amount' => $amount,
            'category_id' => $category->id,
        ]);
    }
}
