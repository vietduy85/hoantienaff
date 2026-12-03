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
        $cappedBelowMin = $this->cardWithSpend('Chạm trần, chưa đạt tối thiểu', '5000000', '1000000', '2000000', '100000');

        $data = app(CreditCardOverviewPageService::class)->forUser($this->user->id)['data'];
        $cards = collect($data['cards'])->keyBy('id');

        $this->assertTrue($cards[$belowMin]['tabs']['need']);
        $this->assertTrue($cards[$belowGoal]['tabs']['need']);
        $this->assertFalse($cards[$done]['tabs']['need']);
        $this->assertTrue($cards[$done]['tabs']['achieved']);

        // 30/11/2026: "Đã đạt" phải đạt mọi điều kiện + mục tiêu; chạm trần thôi không đủ.
        // Chạm trần nhưng thiếu mục tiêu: không "Đã đạt", cũng không "Cần chi thêm" (chi thêm không được hoàn).
        $this->assertFalse($cards[$capped]['tabs']['achieved']);
        $this->assertFalse($cards[$capped]['tabs']['need']);
        // Chạm trần nhưng chưa đạt điều kiện hoàn tiền: vẫn "Cần chi thêm".
        $this->assertFalse($cards[$cappedBelowMin]['tabs']['achieved']);
        $this->assertTrue($cards[$cappedBelowMin]['tabs']['need']);

        // Chưa đạt điều kiện của thẻ (hoàn 0đ) xếp trước thẻ chỉ thiếu mục tiêu.
        $this->assertLessThan($cards[$belowGoal]['tab_rank']['need'], $cards[$belowMin]['tab_rank']['need']);

        $this->assertSame(5, $data['tab_counts']['all']);
        $this->assertSame(3, $data['tab_counts']['need']);
        $this->assertSame(1, $data['tab_counts']['achieved']);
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

    #[Test]
    public function expected_cashback_assumes_category_thresholds_are_met(): void
    {
        // Thẻ "MB Test": Shopee 1tr (mốc 2tr chưa đạt), TikTok 2tr. Dự kiến giả định đạt hết
        // điều kiện ⇒ Shopee 100k + TikTok 200k = 300k; Shopee hiện 100K / 500K.
        $shopee = $this->makeSystemCategory(['name' => 'Shopee']);
        $tiktok = $this->makeSystemCategory(['name' => 'Tiktok']);
        $card = $this->makeUserCard($this->user->id, ['name' => 'MB Test']);
        $this->makePolicyForCard($card, [['name' => 'Bậc 1', 'min' => 0, 'max' => null, 'cap_period' => '500000']], [
            ['category_id' => $shopee->id, 'percent' => '10.000', 'spend_from' => 2000000, 'cap_cat' => 500000, 'quota' => true],
            ['category_id' => $tiktok->id, 'percent' => '10.000', 'spend_from' => 2000000, 'cap_cat' => 500000, 'quota' => true],
        ]);
        [$start, $end] = app(StatementPeriodService::class)->currentBoundaries($card, CarbonImmutable::now());
        $date = CarbonImmutable::now();
        $date = $date->lessThan($start) ? $start : ($date->greaterThan($end) ? $end : $date);
        foreach ([[$shopee, '1000000'], [$tiktok, '2000000']] as [$category, $amount]) {
            app(CreditCardTransactionService::class)->create($card, ['transaction_date' => $date->toDateString(), 'amount' => $amount, 'category_id' => $category->id]);
        }

        $row = collect(app(CreditCardOverviewPageService::class)->forUser($this->user->id)['data']['cards'])->firstWhere('id', $card->id);
        $quotas = collect($row['quotas'])->keyBy('label');

        $this->assertSame('300000.00', $row['cashback']['expected']);
        $this->assertSame('100000.00', $quotas['Shopee']['used']);
        $this->assertSame('200000.00', $quotas['Tiktok']['used']);
        // Trần chung còn 200k ⇒ mỗi sàn cần chi thêm 200k / 10% = 2tr (như các thẻ khác).
        $this->assertSame('2000000.00', $quotas['Shopee']['estimate']);
        $this->assertSame('2000000.00', $quotas['Tiktok']['estimate']);
        // Mốc Shopee vẫn báo thiếu ở "Điều kiện của thẻ".
        $this->assertFalse(collect($row['policy_rows'])->firstWhere('label', 'Mốc chi Shopee (hoàn 10%)')['met']);
    }

    #[Test]
    public function category_spend_thresholds_are_listed_but_do_not_flag_the_card(): void
    {
        // MB JCB Platinum: Shopee 10% khi chi Shopee từ 2tr, TikTok 10% khi chi TikTok từ 2tr.
        $shopee = $this->makeSystemCategory(['name' => 'Shopee']);
        $tiktok = $this->makeSystemCategory(['name' => 'Tiktok']);
        $card = $this->makeUserCard($this->user->id, ['name' => 'MB JCB Platinum', 'desired_spend' => '2000000']);
        $this->makePolicyForCard($card, [['name' => 'Bậc 1', 'min' => 0, 'max' => null, 'cap_period' => '500000']], [
            ['category_id' => $shopee->id, 'percent' => '10.000', 'spend_from' => 2000000],
            ['category_id' => $tiktok->id, 'percent' => '10.000', 'spend_from' => 2000000],
        ]);
        [$start, $end] = app(StatementPeriodService::class)->currentBoundaries($card, CarbonImmutable::now());
        $date = CarbonImmutable::now();
        $date = $date->lessThan($start) ? $start : ($date->greaterThan($end) ? $end : $date);
        app(CreditCardTransactionService::class)->create($card, ['transaction_date' => $date->toDateString(), 'amount' => '2500000', 'category_id' => $shopee->id]);

        $row = collect(app(CreditCardOverviewPageService::class)->forUser($this->user->id)['data']['cards'])->firstWhere('id', $card->id);
        $thresholds = collect($row['policy_rows'])->where('kind', 'threshold')->values();

        $this->assertCount(2, $thresholds);
        $this->assertSame('Mốc chi Shopee (hoàn 10%)', $thresholds[0]['label']);
        $this->assertSame('2500000.00', $thresholds[0]['spent']);
        $this->assertTrue($thresholds[0]['met']);
        $this->assertSame('Mốc chi Tiktok (hoàn 10%)', $thresholds[1]['label']);
        $this->assertFalse($thresholds[1]['met']);
        $this->assertSame('2000000.00', $thresholds[1]['short']);
        // Chưa đạt mốc TikTok không biến thẻ thành "Cần chi thêm" (chỉ TikTok không được hoàn).
        $this->assertFalse($row['tabs']['need']);
        $this->assertTrue($row['tabs']['achieved']);

        $html = $this->actingAs($this->user)->get(route('credit-cards.index'))->assertOk()->getContent();
        $this->assertSame(2, substr_count($html, 'data-testid="card-threshold-row"'));
        $this->assertStringContainsString('Chỉ áp cho Tiktok', $html);
        $this->assertDoesNotMatchRegularExpression('/class="prow unmet"[^>]*data-testid="card-threshold-row"/', $html);
    }
}
