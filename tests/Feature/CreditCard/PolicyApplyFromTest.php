<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\Policy;
use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\PolicyTier;
use App\Models\CreditCard\PolicyTierCategory;
use App\Models\CreditCard\PolicyVersion;
use App\Models\CreditCard\StatementPeriod;
use App\Models\CreditCard\Transaction;
use App\Models\CreditCard\UserCard;
use App\Models\User;
use App\Services\CreditCard\CashbackRecordService;
use App\Services\CreditCard\PolicyCloneService;
use App\Services\CreditCard\StatementPeriodService;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Chính sách hoàn tiền KHÔNG phụ thuộc ngày tạo thẻ / kỳ sao kê (user chốt 26/11/2026):
 *   - chính sách đầu tiên áp cho mọi kỳ trước nó;
 *   - đổi chính sách (chọn mẫu khác hoặc sửa con số) ⇒ chọn áp từ kỳ hiện tại / kỳ sau / tất cả.
 *
 * Bối cảnh lỗi: thẻ MSB của user tạo hôm 26/11 có chính sách hiệu lực từ 22/11 ⇒ giao dịch
 * kỳ 21/10–20/11 bị `no_policy_version` (0đ).
 */
class PolicyApplyFromTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private User $owner;

    private int $food;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();
        $this->owner = User::factory()->create();
        $this->food = (int) $this->makeSystemCategory(['name' => 'Ăn uống'])->id;
        CarbonImmutable::setTestNow('2026-11-26 10:00:00');
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    #[Test]
    public function first_policy_applies_to_every_earlier_period(): void
    {
        // Đúng ca MSB: chính sách ghi hiệu lực 22/11, giao dịch 21/10 (kỳ trước).
        $card = $this->cardWith($this->template('A 5%', '5.000'), '2026-11-22');

        $previous = $this->addTxn($card, '1000000', '2026-10-21');
        $current = $this->addTxn($card, '1000000', '2026-11-24');

        $this->assertSame('50000.00', $this->total($previous));
        $this->assertSame('50000.00', $this->total($current));
        $this->assertNull(Transaction::query()->where('user_card_id', $card->id)->where('ineligible_reason', Transaction::REASON_NO_POLICY)->first());
    }

    #[Test]
    public function changing_template_from_current_period_keeps_earlier_periods(): void
    {
        $card = $this->cardWith($this->template('A 5%', '5.000'), '2026-11-21');
        $previous = $this->addTxn($card, '1000000', '2026-10-25');
        $current = $this->addTxn($card, '1000000', '2026-11-24');

        $this->changeTemplate($card, $this->template('B 10%', '10.000'), 'current');

        $this->assertSame('50000.00', $this->total($previous));
        $this->assertSame('100000.00', $this->total($current));
    }

    #[Test]
    public function changing_template_from_next_period_keeps_the_current_period(): void
    {
        $card = $this->cardWith($this->template('A 5%', '5.000'), '2026-11-21');
        $previous = $this->addTxn($card, '1000000', '2026-10-25');
        $current = $this->addTxn($card, '1000000', '2026-11-24');

        $this->changeTemplate($card, $this->template('B 10%', '10.000'), 'next');

        $this->assertSame('50000.00', $this->total($previous));
        $this->assertSame('50000.00', $this->total($current));

        $next = app(StatementPeriodService::class)->currentPeriod($card)->period_end;
        $later = $this->addTxn($card->refresh(), '1000000', CarbonImmutable::parse($next)->addDays(3)->toDateString());
        $this->assertSame('100000.00', $this->total($later));
    }

    #[Test]
    public function changing_template_for_all_periods_recalculates_earlier_periods_too(): void
    {
        $card = $this->cardWith($this->template('A 5%', '5.000'), '2026-11-21');
        $old = (int) $card->current_policy_id;
        $previous = $this->addTxn($card, '1000000', '2026-10-25');
        $current = $this->addTxn($card, '1000000', '2026-11-24');

        $this->changeTemplate($card, $this->template('B 10%', '10.000'), 'all');

        $this->assertSame('100000.00', $this->total($previous));
        $this->assertSame('100000.00', $this->total($current));

        // Bản cũ bị thay thế toàn bộ ⇒ lịch sử báo "không áp dụng cho kỳ nào".
        $oldRow = Policy::query()->findOrFail($old);
        $this->assertTrue($oldRow->effective_to->lt($oldRow->effective_from));
        $history = collect($this->actingAs($this->owner)->getJson("/thetindung/api/the/{$card->id}/lich-su-chinh-sach")->assertOk()->json('data'));
        $this->assertTrue((bool) $history->firstWhere('policy_id', (int) $card->refresh()->current_policy_id)['is_first']);
        $this->assertFalse((bool) $history->firstWhere('policy_id', $old)['is_first']);
    }

    #[Test]
    public function editing_numbers_asks_where_to_apply(): void
    {
        foreach (['current' => '50000.00', 'all' => '200000.00'] as $mode => $expectedPrevious) {
            $card = $this->cardWith($this->template('A 5% '.$mode, '5.000'), '2026-11-21');
            $previous = $this->addTxn($card, '1000000', '2026-10-25');
            $current = $this->addTxn($card, '1000000', '2026-11-24');

            $this->editPercent($card, '20.000', $mode);

            $this->assertSame($expectedPrevious, $this->total($previous), $mode);
            $this->assertSame('200000.00', $this->total($current), $mode);
        }
    }

    #[Test]
    public function editing_numbers_from_next_period_keeps_current_and_earlier_periods(): void
    {
        $card = $this->cardWith($this->template('A 5%', '5.000'), '2026-11-21');
        $previous = $this->addTxn($card, '1000000', '2026-10-25');
        $current = $this->addTxn($card, '1000000', '2026-11-24');

        $this->editPercent($card, '20.000', 'next');

        $this->assertSame('50000.00', $this->total($previous));
        $this->assertSame('50000.00', $this->total($current));
    }

    #[Test]
    public function changing_twice_in_the_same_period_keeps_the_original_for_earlier_periods(): void
    {
        $card = $this->cardWith($this->template('A 5%', '5.000'), '2026-11-21');
        $previous = $this->addTxn($card, '1000000', '2026-10-25');
        $current = $this->addTxn($card, '1000000', '2026-11-24');

        $this->changeTemplate($card, $this->template('B 10%', '10.000'), 'current');
        $this->changeTemplate($card->refresh(), $this->template('C 8%', '8.000'), 'current');

        $this->assertSame('50000.00', $this->total($previous));
        $this->assertSame('80000.00', $this->total($current));
    }

    #[Test]
    public function editing_without_apply_from_keeps_the_in_place_behaviour(): void
    {
        $card = $this->cardWith($this->template('A 5%', '5.000'), '2026-11-21');
        $version = (int) $card->current_policy_id;

        $this->editPercent($card, '20.000', null);

        $this->assertSame($version, (int) $card->refresh()->current_policy_id, 'Không chọn ⇒ sửa tại chỗ như trước.');
    }

    #[Test]
    public function card_without_policy_explains_the_zero_cashback(): void
    {
        $card = $this->makeUserCard($this->owner->id, ['statement_day' => 21]);
        $period = $this->addTxn($card, '1000000', '2026-11-24');

        $txn = Transaction::query()->where('statement_period_id', $period->id)->firstOrFail();
        $this->assertSame(Transaction::REASON_NO_POLICY, $txn->ineligible_reason);
        $this->assertNotNull($txn->ineligibleNotice());
    }

    // ------------------------------------------------------------------ helpers

    private function template(string $name, string $percent): PolicyTemplate
    {
        $template = $this->makeSystemTemplate(['name' => $name]);
        $version = PolicyVersion::create([
            'user_card_id' => null, 'template_id' => $template->id, 'version_no' => 1,
            'status' => Policy::STATUS_ACTIVE, 'name' => $name, 'effective_from' => '2000-01-01',
            'effective_to' => null, 'min_total_spend' => 0, 'rounding_mode' => 'round',
        ]);
        $version->forceFill(['root_policy_id' => $version->id])->save();
        $tier = PolicyTier::create(['policy_id' => $version->id, 'name' => 'Bậc 1', 'sort_order' => 0, 'min_total_spend' => 0]);
        PolicyTierCategory::create([
            'tier_id' => $tier->id, 'category_id' => $this->food, 'sort_order' => 1, 'spend_from' => 0,
            'cashback_percent' => $percent, 'is_enabled' => true, 'counts_toward_tier_cap' => true,
        ]);
        $template->forceFill(['default_version_id' => $version->id])->save();

        return $template;
    }

    private function cardWith(PolicyTemplate $template, string $effectiveFrom): UserCard
    {
        $card = $this->makeUserCard($this->owner->id, ['statement_day' => 21]);
        app(PolicyCloneService::class)->attachTemplateToCard($card, $template, CarbonImmutable::parse($effectiveFrom));

        return $card->refresh();
    }

    private function addTxn(UserCard $card, string $amount, string $date): StatementPeriod
    {
        $period = app(StatementPeriodService::class)->resolvePeriodForDate($card, CarbonImmutable::parse($date));
        Transaction::create([
            'user_card_id' => $card->id, 'statement_period_id' => $period->id, 'category_id' => $this->food,
            'transaction_date' => $date, 'amount' => $amount, 'source' => Transaction::SOURCE_MANUAL,
        ]);
        app(CashbackRecordService::class)->calculatePeriod($card, $period);

        return $period;
    }

    private function total(StatementPeriod $period): string
    {
        return (string) $period->refresh()->total_cashback;
    }

    private function changeTemplate(UserCard $card, PolicyTemplate $template, string $mode): void
    {
        $this->actingAs($this->owner)->patchJson(route('credit-cards.api.cards.update', $card->id), [
            'policy' => ['template_id' => $template->id, 'apply_from' => $mode],
        ])->assertOk();
    }

    private function editPercent(UserCard $card, string $percent, ?string $mode): void
    {
        $detail = $this->actingAs($this->owner)
            ->getJson("/thetindung/api/the/{$card->id}/chinh-sach/{$card->current_policy_id}")
            ->assertOk()->json('data');

        $tiers = collect($detail['tiers'])->map(function (array $tier) use ($percent): array {
            $tier['rules'] = collect($tier['rules'] ?? [])->map(fn (array $rule): array => ['cashback_percent' => $percent] + $rule)->all();

            return $tier;
        })->all();

        $policy = ['tiers' => $tiers] + ($mode === null ? [] : ['apply_from' => $mode]);

        $this->actingAs($this->owner)->patchJson(route('credit-cards.api.cards.update', $card->id), ['policy' => $policy])
            ->assertOk();
    }
}
