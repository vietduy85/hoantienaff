<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\CreditCardStatement;
use App\Models\User;
use App\Services\CreditCard\StatementPeriodService;
use App\Services\CreditCard\UserCardService;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Đổi "ngày đến hạn" của thẻ phải cập nhật hạn đã lưu trên các kỳ CHƯA trả,
 * nhưng không đụng kỳ đã thanh toán (lịch sử).
 */
class PaymentDueDayChangeTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();
    }

    private function periodFor($card, string $date)
    {
        return app(StatementPeriodService::class)->resolvePeriodForDate($card, CarbonImmutable::parse($date));
    }

    #[Test]
    public function changing_the_due_day_updates_unpaid_periods_and_keeps_paid_ones(): void
    {
        $user = User::factory()->create();
        $card = $this->makeUserCard($user->id, ['statement_day' => 6, 'payment_due_day' => 25]);

        $unpaid = $this->periodFor($card, '2026-10-10');
        $paid = $this->periodFor($card, '2026-09-10');
        $statement = new CreditCardStatement([
            'user_card_id' => $card->id,
            'statement_period_id' => $paid->id,
            'actual_spend' => 0,
            'actual_reward' => 0,
            'payment_status' => CreditCardStatement::PAYMENT_STATUS_PAID,
        ]);
        $statement->forceFill(['closing_balance' => 0])->save();

        $paidBefore = $paid->fresh()->payment_due_date->toDateString();
        $this->assertSame(25, $unpaid->fresh()->payment_due_date->day);

        app(UserCardService::class)->update($user->id, $card->id, ['payment_due_day' => 20]);

        $this->assertSame(20, $unpaid->fresh()->payment_due_date->day);
        $this->assertSame($paidBefore, $paid->fresh()->payment_due_date->toDateString());
    }

    #[Test]
    public function updating_other_fields_leaves_due_dates_untouched(): void
    {
        $user = User::factory()->create();
        $card = $this->makeUserCard($user->id, ['statement_day' => 6, 'payment_due_day' => 25]);
        $period = $this->periodFor($card, '2026-10-10');
        $before = $period->fresh()->payment_due_date->toDateString();

        app(UserCardService::class)->update($user->id, $card->id, ['name' => 'Tên mới']);

        $this->assertSame($before, $period->fresh()->payment_due_date->toDateString());
    }
}
