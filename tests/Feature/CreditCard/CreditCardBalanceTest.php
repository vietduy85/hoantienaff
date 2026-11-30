<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\Category;
use App\Models\CreditCard\CreditCardStatement;
use App\Models\CreditCard\StatementPeriod;
use App\Models\CreditCard\Transaction;
use App\Models\CreditCard\UserCard;
use App\Models\User;
use App\Services\CreditCard\CreditCardBalanceService;
use App\Services\CreditCard\StatementPeriodService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Tab "Hạn mức và dư nợ" (user chốt 30/11/2026):
 *   dư nợ hiện tại = kỳ đang chạy + kỳ vừa chốt (chưa trả) + kỳ cũ có sao kê "Chưa trả";
 *   khả dụng = hạn mức − dư nợ; % khả dụng = khả dụng / hạn mức.
 *
 * Ngày sao kê 15, hôm nay 20/10/2026 ⇒ kỳ đang chạy 15/10–14/11, kỳ vừa chốt 15/09–14/10,
 * kỳ cũ 15/08–14/09.
 */
class CreditCardBalanceTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private User $owner;

    private int $food;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();
        $this->owner = User::factory()->create();
        $this->food = (int) $this->makeSystemCategory(['name' => 'Ăn uống'])->id;
        $this->travelTo(Carbon::parse('2026-10-20 12:00:00'));
    }

    #[Test]
    public function debt_is_current_period_plus_unpaid_previous_period(): void
    {
        $card = $this->makeUserCard($this->owner->id, ['credit_limit' => 50000000]);
        $this->txn($card, '3000000', '2026-10-18');
        $this->txn($card, '12000000', '2026-09-20');

        $row = $this->row($card);

        $this->assertSame('15000000.00', $row['debt']);
        $this->assertSame('35000000.00', $row['available']);
        $this->assertSame('70.00', $row['available_percent']);
        $this->assertFalse($row['over_limit']);
        $this->assertTrue($row['has_estimate']);
        $this->assertSame(['current', 'previous'], array_column($row['parts'], 'kind'));
    }

    #[Test]
    public function paid_previous_period_is_excluded_and_statement_wins_over_transactions(): void
    {
        $paid = $this->makeUserCard($this->owner->id);
        $this->txn($paid, '3000000', '2026-10-18');
        $this->txn($paid, '12000000', '2026-09-20');
        $this->statement($paid, '2026-09-20', '12000000', '0', 'paid');

        $this->assertSame('3000000.00', $this->row($paid)['debt']);

        $unpaid = $this->makeUserCard($this->owner->id);
        $this->txn($unpaid, '9000000', '2026-09-20');
        $this->statement($unpaid, '2026-09-20', '10000000', '200000', 'unpaid');

        $row = $this->row($unpaid);
        $this->assertSame('9800000.00', $row['debt'], 'Dư nợ sao kê = chi tiêu − hoàn tiền, không lấy giao dịch.');
        $this->assertSame('statement', $row['parts'][1]['source']);
    }

    #[Test]
    public function older_periods_count_only_when_a_statement_is_left_unpaid(): void
    {
        $card = $this->makeUserCard($this->owner->id);
        // Kỳ 15/08–14/09: chỉ có giao dịch, không có sao kê ⇒ coi như đã trả.
        $this->txn($card, '7000000', '2026-08-20');
        // Kỳ 15/07–14/08: sao kê còn "Chưa trả" ⇒ cộng.
        $this->statement($card, '2026-07-20', '4000000', '0', 'unpaid');
        // Kỳ 15/06–14/07: sao kê đã trả ⇒ không cộng.
        $this->statement($card, '2026-06-20', '5000000', '0', 'paid');

        $row = $this->row($card);

        $this->assertSame('4000000.00', $row['debt']);
        $this->assertSame(1, $row['older_count']);
        $this->assertSame('15/07/2026', $row['parts'][2]['start_label']);
    }

    #[Test]
    public function refund_and_cancellation_transactions_reduce_the_debt(): void
    {
        $card = $this->makeUserCard($this->owner->id);
        $refund = $this->systemCategory('hoan-tien');
        $this->txn($card, '5000000', '2026-10-18');
        $this->txn($card, '1000000', '2026-10-19', $refund);

        $this->assertSame('4000000.00', $this->row($card)['debt']);
    }

    #[Test]
    public function card_without_limit_has_no_available_and_over_limit_is_flagged(): void
    {
        $none = $this->makeUserCard($this->owner->id, ['credit_limit' => null]);
        $this->txn($none, '1000000', '2026-10-18');
        $row = $this->row($none);
        $this->assertNull($row['credit_limit']);
        $this->assertNull($row['available']);
        $this->assertNull($row['available_percent']);

        $over = $this->makeUserCard($this->owner->id, ['credit_limit' => 10000000]);
        $this->txn($over, '12000000', '2026-10-18');
        $row = $this->row($over);
        $this->assertSame('-2000000.00', $row['available']);
        $this->assertTrue($row['over_limit']);
    }

    #[Test]
    public function the_limits_tab_renders_without_creating_periods(): void
    {
        $card = $this->makeUserCard($this->owner->id, ['credit_limit' => 20000000, 'name' => 'Thẻ hạn mức']);
        $this->txn($card, '5000000', '2026-10-18');
        $before = StatementPeriod::query()->count();

        $response = $this->actingAs($this->owner)->get(route('credit-cards.statements', ['tab' => 'limits']))
            ->assertOk()
            ->assertSee('data-testid="statements-tab-limits"', false)
            ->assertSee('data-testid="limit-row"', false)
            ->assertSee('Thẻ hạn mức');

        $this->assertSame($before, StatementPeriod::query()->count(), 'Mở tab không được tạo kỳ.');
        $this->assertStringContainsString('Còn 75,00%', $response->getContent());
    }

    // ------------------------------------------------------------------ helpers

    /** @return array<string, mixed> */
    private function row(UserCard $card): array
    {
        return app(CreditCardBalanceService::class)->rows([$card->refresh()->load('bank')], CarbonImmutable::parse('2026-10-20'))[0];
    }

    private function txn(UserCard $card, string $amount, string $date, ?int $category = null): void
    {
        $period = app(StatementPeriodService::class)->resolvePeriodForDate($card, CarbonImmutable::parse($date));
        Transaction::create([
            'user_card_id' => $card->id, 'statement_period_id' => $period->id, 'category_id' => $category ?? $this->food,
            'transaction_date' => $date, 'amount' => $amount, 'source' => Transaction::SOURCE_MANUAL,
        ]);
    }

    private function statement(UserCard $card, string $dateInPeriod, string $spend, string $reward, string $status): void
    {
        $period = app(StatementPeriodService::class)->resolvePeriodForDate($card, CarbonImmutable::parse($dateInPeriod));
        $statement = new CreditCardStatement([
            'user_card_id' => $card->id, 'statement_period_id' => $period->id,
            'actual_spend' => $spend, 'actual_reward' => $reward, 'payment_status' => $status,
        ]);
        $statement->recalculateClosingBalance()->save();
    }

    private function systemCategory(string $slug): int
    {
        $existing = Category::query()->where('scope', Category::SCOPE_SYSTEM)->where('slug', $slug)->value('id');

        return (int) ($existing ?? $this->makeSystemCategory(['name' => $slug, 'slug' => $slug])->id);
    }
}
