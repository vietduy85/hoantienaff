<?php

namespace Tests\Feature\CreditCard;

use App\Models\User;
use App\Services\CreditCard\CreditCardOverviewPageService;
use App\Services\CreditCard\CreditCardTransactionService;
use App\Services\CreditCard\StatementPeriodService;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Thanh tab ở Tổng quan: Tất cả · Cần chi thêm · Đã đạt · Cần thanh toán.
 * Cờ và thứ tự do server tính; trang chỉ lọc/sắp theo đó.
 */
class OverviewCardTabsTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private User $user;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();

        $this->user = User::factory()->create();
    }

    private function cardWithSpend(string $name, string $minSpend, string $desired, string $spend, ?string $cap = null): int
    {
        $category = $this->makeSystemCategory();
        $card = $this->makeUserCard($this->user->id, ['name' => $name, 'desired_spend' => $desired]);

        $this->makePolicyForCard(
            $card,
            [['name' => 'Bậc 1', 'min' => 0, 'max' => null, 'cap_period' => $cap]],
            [['category_id' => $category->id, 'percent' => '10.000']],
            ['min_total_spend' => $minSpend],
        );

        [$start, $end] = app(StatementPeriodService::class)->currentBoundaries($card, CarbonImmutable::now());
        $date = CarbonImmutable::now();
        $date = $date->lessThan($start) ? $start : ($date->greaterThan($end) ? $end : $date);

        app(CreditCardTransactionService::class)->create($card, [
            'transaction_date' => $date->toDateString(),
            'amount' => $spend,
            'category_id' => $category->id,
        ]);

        return (int) $card->id;
    }

    #[Test]
    public function cards_are_flagged_for_need_more_and_achieved_and_counted(): void
    {
        $belowMin = $this->cardWithSpend('Chưa đạt tối thiểu', '5000000', '5000000', '1000000');
        $belowGoal = $this->cardWithSpend('Đạt tối thiểu, thiếu mục tiêu', '500000', '5000000', '1000000');
        $done = $this->cardWithSpend('Đã đạt hết', '500000', '1000000', '2000000');
        $capped = $this->cardWithSpend('Chạm trần', '0', '10000000', '2000000', '100000');

        $data = app(CreditCardOverviewPageService::class)->forUser($this->user->id)['data'];
        $cards = collect($data['cards'])->keyBy('id');

        $this->assertTrue($cards[$belowMin]['tabs']['need']);
        $this->assertTrue($cards[$belowGoal]['tabs']['need']);
        $this->assertFalse($cards[$done]['tabs']['need']);
        $this->assertTrue($cards[$done]['tabs']['achieved']);

        // Chạm trần cashback ⇒ "Đã đạt" (chi thêm không được hoàn), không còn "Cần chi thêm".
        $this->assertTrue($cards[$capped]['tabs']['achieved']);
        $this->assertFalse($cards[$capped]['tabs']['need']);

        // Chưa đạt điều kiện của thẻ (hoàn 0đ) xếp trước thẻ chỉ thiếu mục tiêu.
        $this->assertLessThan($cards[$belowGoal]['tab_rank']['need'], $cards[$belowMin]['tab_rank']['need']);

        $this->assertSame(4, $data['tab_counts']['all']);
        $this->assertSame(2, $data['tab_counts']['need']);
        $this->assertSame(2, $data['tab_counts']['achieved']);
    }

    #[Test]
    public function the_page_renders_the_new_tabs_and_highlights_an_unmet_condition(): void
    {
        $this->cardWithSpend('Chưa đạt tối thiểu', '5000000', '5000000', '1000000');

        $html = $this->actingAs($this->user)->get(route('credit-cards.index'))->assertOk()->getContent();

        foreach (['data-tab="all"', 'data-tab="need"', 'data-tab="achieved"', 'data-tab="pay"'] as $tab) {
            $this->assertStringContainsString($tab, $html);
        }
        $this->assertStringContainsString('Cần chi thêm', $html);
        $this->assertStringContainsString('Cần thanh toán', $html);
        $this->assertStringNotContainsString('Hết kỳ chưa đạt', $html);

        // Dòng "Chi tiêu tối thiểu" chưa đạt được tô cảnh báo.
        $this->assertMatchesRegularExpression('/class="prow unmet"[^>]*data-testid="card-qualification-row"/', $html);
    }
}
