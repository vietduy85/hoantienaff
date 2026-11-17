<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\StatementPeriod;
use App\Models\CreditCard\Transaction;
use App\Models\CreditCard\UserCard;
use App\Models\User;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Đổi "Kỳ sao kê → Ngày bắt đầu" sau khi đã nhập giao dịch.
 *
 * Lỗi thật (17/11/2026): giao dịch nằm lại kỳ cũ 01–30/11 nên danh sách kỳ mới
 * 10/11–09/12 không thấy, nhưng chi tiêu tối thiểu (đọc theo ngày) vẫn cộng.
 */
class StatementCycleChangeRebucketTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private User $owner;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();

        CarbonImmutable::setTestNow('2026-11-17 10:00:00');
        $this->owner = User::factory()->create();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    #[Test]
    public function changing_the_cycle_moves_open_transactions_into_the_new_period(): void
    {
        [$card, $oldPeriod] = $this->cardWithOldCycle();
        $category = $this->makeSystemCategory();
        $this->makePolicyForCard($card, [['min' => 0, 'max' => null]], [
            ['category_id' => $category->id, 'percent' => '1.00'],
        ]);
        $transaction = $this->makeTransaction($card, $oldPeriod, $category->id, '2026-11-16', 2293195);

        $this->actingAs($this->owner)
            ->patchJson(route('credit-cards.api.cards.update', $card->id), [
                'statement_period_start' => '2026-11-10',
            ])
            ->assertOk();

        $newPeriod = StatementPeriod::query()->findOrFail($transaction->refresh()->statement_period_id);

        $this->assertSame('2026-11-10', $newPeriod->period_start->toDateString());
        $this->assertSame('2026-12-09', $newPeriod->period_end->toDateString());
        $this->assertEquals(2293195, (float) $newPeriod->total_eligible_spend);
        // Kỳ cũ được tính lại ⇒ không còn giữ tổng của giao dịch đã chuyển đi.
        $this->assertEquals(0, (float) $oldPeriod->refresh()->total_eligible_spend);
    }

    #[Test]
    public function finalized_periods_keep_their_transactions(): void
    {
        [$card, $oldPeriod] = $this->cardWithOldCycle();
        $oldPeriod->forceFill(['status' => StatementPeriod::STATUS_FINALIZED])->save();
        $transaction = $this->makeTransaction($card, $oldPeriod, $this->makeSystemCategory()->id, '2026-11-16', 500000);

        $this->actingAs($this->owner)
            ->patchJson(route('credit-cards.api.cards.update', $card->id), [
                'statement_period_start' => '2026-11-10',
            ])
            ->assertOk();

        $this->assertSame((int) $oldPeriod->id, (int) $transaction->refresh()->statement_period_id);
    }

    #[Test]
    public function editing_other_fields_does_not_touch_periods(): void
    {
        [$card, $oldPeriod] = $this->cardWithOldCycle();
        $transaction = $this->makeTransaction($card, $oldPeriod, $this->makeSystemCategory()->id, '2026-11-16', 500000);

        $this->actingAs($this->owner)
            ->patchJson(route('credit-cards.api.cards.update', $card->id), ['name' => 'Chỉ đổi tên'])
            ->assertOk();

        $this->assertSame((int) $oldPeriod->id, (int) $transaction->refresh()->statement_period_id);
        $this->assertSame(1, StatementPeriod::query()->where('user_card_id', $card->id)->count());
    }

    /**
     * @return array{0: UserCard, 1: StatementPeriod}
     */
    private function cardWithOldCycle(): array
    {
        $card = $this->makeUserCard($this->owner->id, [
            'statement_day' => 1,
            'statement_period_start' => '2026-11-01',
            'statement_period_end' => '2026-11-30',
        ]);

        $period = $this->makeStatementPeriod($card, [
            'period_start' => '2026-11-01',
            'period_end' => '2026-11-30',
            'statement_date' => '2026-11-30',
            'payment_due_date' => '2026-12-25',
        ]);

        return [$card, $period];
    }

    private function makeTransaction(UserCard $card, StatementPeriod $period, int $categoryId, string $date, float $amount): Transaction
    {
        return Transaction::query()->forceCreate([
            'user_card_id' => $card->id,
            'statement_period_id' => $period->id,
            'category_id' => $categoryId,
            'amount' => $amount,
            'transaction_date' => $date,
            'source' => 'manual',
        ]);
    }
}
