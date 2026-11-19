<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\CreditCardStatement;
use App\Models\CreditCard\CumulativeSpendUpdate;
use App\Models\CreditCard\PolicyMccProfile;
use App\Models\User;
use App\Services\CreditCard\CreditCardCumulativeSpendService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * "Chi tiêu cần đạt" (ngưỡng miễn phí thường niên) ở tab "Phí thường niên và chi tiêu tích lũy":
 *   - mặc định lấy theo thông tin hệ thống từ ngân hàng (hồ sơ MCC của mẫu chính sách thẻ);
 *   - user sửa được, để trống thì quay về mặc định;
 *   - chỉ sửa ngưỡng/ghi chú (giữ nguyên số lũy kế) KHÔNG được đóng dấu lại ngày mốc, vì làm vậy
 *     các kỳ đã chốt sau lần khai trước sẽ rơi mất khỏi lũy kế;
 *   - khai số lũy kế mới ⇒ số đó đã gồm kỳ vừa chốt, chỉ cộng các kỳ sao kê SAU đó.
 *
 * Giờ cố định: anchor 15, hôm nay 20/10/2026 ⇒ kỳ trước kết thúc 14/10/2026.
 */
class CumulativeSpendThresholdTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private User $owner;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();

        $this->owner = User::factory()->create();
        $this->travelTo(Carbon::parse('2026-10-20 12:00:00'));
    }

    private function save(int $cardId, array $body)
    {
        return $this->actingAs($this->owner)
            ->patchJson(route('credit-cards.api.cumulative-spend.update', $cardId), $body);
    }

    private function row($card, string $today): array
    {
        return app(CreditCardCumulativeSpendService::class)->row($card->fresh(), CarbonImmutable::parse($today));
    }

    private function cardWithSystemDefault(string ...$waiverValues)
    {
        $template = $this->makeSystemTemplate(['name' => 'Thẻ có mặc định']);
        foreach ($waiverValues as $i => $value) {
            PolicyMccProfile::create([
                'policy_template_id' => $template->id,
                'name' => 'Hồ sơ '.$i,
                'annual_spend_for_annual_fee_waiver' => $value,
            ]);
        }

        $card = $this->makeUserCard($this->owner->id, ['statement_day' => 15]);
        $policy = $this->makePolicyForCard($card, [['min' => 0, 'max' => null]], [], ['template_id' => $template->id]);
        $card->forceFill(['current_policy_id' => $policy->id])->save();

        return $card->fresh();
    }

    #[Test]
    public function the_system_default_is_used_until_the_user_sets_their_own_target(): void
    {
        $card = $this->cardWithSystemDefault('100000000');

        $row = $this->row($card, '2026-10-20');
        $this->assertSame('100000000.00', $row['threshold']);
        $this->assertSame('system', $row['threshold_source']);
        $this->assertNull($row['threshold_own']);

        $this->save($card->id, ['cumulative_spend_baseline' => 1000000, 'annual_fee_waiver_spend' => 80000000])->assertOk();
        $row = $this->row($card, '2026-10-20');
        $this->assertSame('80000000.00', $row['threshold']);
        $this->assertSame('user', $row['threshold_source']);
        $this->assertSame('100000000.00', $row['threshold_system']);

        // Để trống ⇒ bỏ số đã đặt, quay về mặc định hệ thống.
        $this->save($card->id, ['cumulative_spend_baseline' => 1000000, 'annual_fee_waiver_spend' => ''])->assertOk();
        $row = $this->row($card, '2026-10-20');
        $this->assertNull($row['threshold_own']);
        $this->assertSame('system', $row['threshold_source']);
    }

    #[Test]
    public function conflicting_system_values_are_not_guessed(): void
    {
        $card = $this->cardWithSystemDefault('100000000', '120000000');

        $row = $this->row($card, '2026-10-20');
        $this->assertNull($row['threshold']);
        $this->assertNull($row['threshold_source']);
    }

    #[Test]
    public function omitting_the_target_key_leaves_the_saved_target_untouched(): void
    {
        $card = $this->makeUserCard($this->owner->id, ['statement_day' => 15, 'annual_fee_waiver_spend' => 50000000]);

        $this->save($card->id, ['cumulative_spend_baseline' => 2000000])->assertOk();

        $this->assertSame('50000000.00', $card->fresh()->annual_fee_waiver_spend);
    }

    #[Test]
    public function an_invalid_target_is_rejected(): void
    {
        $card = $this->makeUserCard($this->owner->id, ['statement_day' => 15]);

        $this->save($card->id, ['cumulative_spend_baseline' => 1000, 'annual_fee_waiver_spend' => -5])->assertUnprocessable();
        $this->save($card->id, ['cumulative_spend_baseline' => 1000, 'annual_fee_waiver_spend' => 'abc'])->assertUnprocessable();
        $this->assertNull($card->fresh()->cumulative_spend_baseline);
    }

    #[Test]
    public function changing_only_the_target_keeps_the_baseline_date_so_closed_periods_still_count(): void
    {
        $card = $this->makeUserCard($this->owner->id, ['statement_day' => 15]);
        $this->save($card->id, ['cumulative_spend_baseline' => 5000000])->assertOk();
        $this->assertSame('2026-10-14', $card->fresh()->cumulative_spend_baseline_date->toDateString());

        // Kỳ 15/10 → 14/11 chốt với 3.000.000 trên sao kê.
        $closed = $this->makeStatementPeriod($card, [
            'period_start' => '2026-10-15', 'period_end' => '2026-11-14', 'statement_date' => '2026-11-14',
        ]);
        (new CreditCardStatement([
            'user_card_id' => $card->id, 'statement_period_id' => $closed->id,
            'actual_spend' => '3000000.00', 'actual_reward' => '0.00',
        ]))->recalculateClosingBalance()->save();

        // Sang 20/11: user chỉ chỉnh "chi tiêu cần đạt", giữ nguyên số lũy kế.
        $this->travelTo(Carbon::parse('2026-11-20 12:00:00'));
        $this->save($card->id, ['cumulative_spend_baseline' => 5000000, 'annual_fee_waiver_spend' => 60000000])->assertOk();

        $card = $card->fresh();
        $this->assertSame('2026-10-14', $card->cumulative_spend_baseline_date->toDateString(), 'Ngày mốc không bị đóng dấu lại.');
        $this->assertSame(1, CumulativeSpendUpdate::query()->where('user_card_id', $card->id)->count(), 'Không ghi nhật ký khi mốc không đổi.');

        $row = $this->row($card, '2026-11-20');
        $this->assertSame('3000000.00', $row['closed_spend']);
        $this->assertSame('8000000.00', $row['cumulative']);
        $this->assertSame('60000000.00', $row['threshold']);
    }

    #[Test]
    public function declaring_a_new_cumulative_includes_the_just_closed_period_and_adds_only_later_ones(): void
    {
        $card = $this->makeUserCard($this->owner->id, ['statement_day' => 15]);
        $this->save($card->id, ['cumulative_spend_baseline' => 5000000])->assertOk();

        $closed = $this->makeStatementPeriod($card, [
            'period_start' => '2026-10-15', 'period_end' => '2026-11-14', 'statement_date' => '2026-11-14',
        ]);
        (new CreditCardStatement([
            'user_card_id' => $card->id, 'statement_period_id' => $closed->id,
            'actual_spend' => '3000000.00', 'actual_reward' => '0.00',
        ]))->recalculateClosingBalance()->save();

        // 20/11: user khai số lũy kế mới (đã gồm kỳ vừa chốt 15/10–14/11) = 9.000.000.
        $this->travelTo(Carbon::parse('2026-11-20 12:00:00'));
        $this->save($card->id, ['cumulative_spend_baseline' => 9000000])->assertOk();

        $card = $card->fresh();
        $this->assertSame('2026-11-14', $card->cumulative_spend_baseline_date->toDateString());

        // Cùng ngày: kỳ vừa chốt KHÔNG cộng lại (đã nằm trong mốc).
        $row = $this->row($card, '2026-11-20');
        $this->assertSame('0.00', $row['closed_spend']);
        $this->assertSame('9000000.00', $row['cumulative']);

        // Sang kỳ sau (20/12): kỳ 15/11 → 14/12 đã chốt mới được cộng thêm, kỳ cũ vẫn không.
        $next = $this->makeStatementPeriod($card, [
            'period_start' => '2026-11-15', 'period_end' => '2026-12-14', 'statement_date' => '2026-12-14',
        ]);
        (new CreditCardStatement([
            'user_card_id' => $card->id, 'statement_period_id' => $next->id,
            'actual_spend' => '1500000.00', 'actual_reward' => '0.00',
        ]))->recalculateClosingBalance()->save();

        $row = $this->row($card, '2026-12-20');
        $this->assertSame('1500000.00', $row['closed_spend']);
        $this->assertSame('10500000.00', $row['cumulative']);
    }

    #[Test]
    public function an_old_baseline_is_shown_through_the_latest_closed_period(): void
    {
        // Mốc khai từ kỳ cũ (đến 14/10). Sang 20/11, kỳ 15/10 → 14/11 đã chốt: số "đến hết kỳ
        // trước" phải là mốc + kỳ đó, nhãn ngày 14/11 (không phải 14/10).
        $card = $this->makeUserCard($this->owner->id, [
            'statement_day' => 15,
            'cumulative_spend_baseline' => 5000000,
            'cumulative_spend_baseline_date' => '2026-10-14',
        ]);
        $closed = $this->makeStatementPeriod($card, [
            'period_start' => '2026-10-15', 'period_end' => '2026-11-14', 'statement_date' => '2026-11-14',
        ]);
        (new CreditCardStatement([
            'user_card_id' => $card->id, 'statement_period_id' => $closed->id,
            'actual_spend' => '3000000.00', 'actual_reward' => '0.00',
        ]))->recalculateClosingBalance()->save();

        $this->travelTo(Carbon::parse('2026-11-20 12:00:00'));
        $row = $this->row($card, '2026-11-20');

        $this->assertSame('8000000.00', $row['through_previous']);
        $this->assertSame('14/11/2026', $row['through_previous_label']);

        $html = $this->actingAs($this->owner)->get(route('credit-cards.statements', ['tab' => 'fees']))->assertOk()->getContent();
        $this->assertStringContainsString('Chi tiêu lũy kế tính đến hết kỳ trước (đến ngày 14/11/2026)', $html);
        $this->assertStringContainsString('data-testid="fee-through-previous-'.$card->id.'"', $html);
    }

    #[Test]
    public function the_fee_tab_shows_the_target_field_with_the_system_default_hint(): void
    {
        $card = $this->cardWithSystemDefault('100000000');

        $html = $this->actingAs($this->owner)->get(route('credit-cards.statements', ['tab' => 'fees']))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('data-testid="fee-threshold-'.$card->id.'"', $html);
        $this->assertStringContainsString('name="annual_fee_waiver_spend"', $html);
        $this->assertStringContainsString('Mặc định theo thông tin hệ thống từ ngân hàng', $html);
        // Ô nhập không "đóng băng" số mặc định: chỉ nạp sẵn số user tự đặt.
        $this->assertStringNotContainsString('name="annual_fee_waiver_spend" type="text" inputmode="decimal" autocomplete="off" class="f-money" value="100', $html);
    }
}
