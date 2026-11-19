<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\CreditCardStatement;
use App\Models\CreditCard\CreditCardUserSetting;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\Notifications\CardNotificationScanner;
use App\Services\Notifications\UserNotificationSync;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Thông báo thẻ ở chuông: B1 hạn thanh toán (theo số ngày nhắc user cài, bỏ kỳ đã trả),
 * B2 sắp chốt sao kê (kèm số còn thiếu chi tiêu tối thiểu), B4 phí thường niên (mốc 30 & 7 ngày).
 */
class CardNotificationTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private User $user;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();
        Carbon::setTestNow('2026-11-20 10:00:00');
        $this->user = User::factory()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function scan(): array
    {
        app(CardNotificationScanner::class)->sync($this->user, app(UserNotificationSync::class), CarbonImmutable::parse('2026-11-20'));

        return UserNotification::where('user_id', $this->user->id)->orderBy('id')->get()->all();
    }

    #[Test]
    public function payment_due_respects_user_reminder_days_and_paid_statements(): void
    {
        // Kỳ mở ngày 10 ⇒ kỳ trước 10/10–09/11 ⇒ hạn 22/11 (còn 2 ngày). Mặc định nhắc trước 1 ngày ⇒ chưa báo.
        $card = $this->makeUserCard($this->user->id, ['name' => 'VIB Online', 'card_number_last4' => '1234', 'statement_day' => 10, 'payment_due_day' => 22]);
        $this->assertSame([], array_filter($this->scan(), fn ($n) => $n->kind === 'card_payment_due'));

        CreditCardUserSetting::create(['user_id' => $this->user->id, 'payment_reminder_days' => 3]);
        $due = array_values(array_filter($this->scan(), fn ($n) => $n->kind === 'card_payment_due'));
        $this->assertCount(1, $due);
        $this->assertSame('Thẻ VIB Online ••1234 đến hạn thanh toán ngày 22/11', $due[0]->title);
        $this->assertStringContainsString('Còn 2 ngày', $due[0]->body);

        // Chạy lại không trùng.
        $this->assertCount(1, array_filter($this->scan(), fn ($n) => $n->kind === 'card_payment_due'));

        // Kỳ đó đã đánh dấu "đã thanh toán" ⇒ thẻ khác cùng cấu hình không bị nhắc.
        $paidCard = $this->makeUserCard($this->user->id, ['name' => 'Đã trả', 'statement_day' => 10, 'payment_due_day' => 22]);
        $period = $this->makeStatementPeriod($paidCard, ['period_start' => '2026-10-10', 'period_end' => '2026-11-09', 'statement_date' => '2026-11-09', 'payment_due_date' => '2026-11-22']);
        (new CreditCardStatement(['user_card_id' => $paidCard->id, 'statement_period_id' => $period->id, 'actual_spend' => 1000000, 'actual_reward' => 0, 'payment_status' => CreditCardStatement::PAYMENT_STATUS_PAID]))
            ->recalculateClosingBalance()->save();
        $titles = array_map(fn ($n) => $n->title, $this->scan());
        $this->assertNotContains('Thẻ Đã trả đến hạn thanh toán ngày 22/11', $titles);
    }

    #[Test]
    public function statement_closing_soon_shows_minimum_spend_shortfall(): void
    {
        // Kỳ mở ngày 23 ⇒ kỳ hiện tại kết thúc (chốt) 22/11, còn 2 ngày; hạn trả ngày 5 tháng sau (xa).
        $card = $this->makeUserCard($this->user->id, ['name' => 'MSB mDigi', 'statement_day' => 23, 'payment_due_day' => 5]);
        $this->makePolicyForCard($card, [['min' => 0, 'max' => null]], [], ['min_total_spend' => 3000000]);
        $far = $this->makeUserCard($this->user->id, ['name' => 'Xa', 'statement_day' => 5, 'payment_due_day' => 28]);

        $rows = array_values(array_filter($this->scan(), fn ($n) => $n->kind === 'card_statement_closing'));

        $this->assertCount(1, $rows);
        $this->assertSame('Thẻ MSB mDigi chốt sao kê ngày 22/11 (còn 2 ngày)', $rows[0]->title);
        $this->assertSame('Còn thiếu 3.000.000đ để đạt chi tiêu tối thiểu 3.000.000đ của kỳ này.', $rows[0]->body);
    }

    #[Test]
    public function cards_closing_on_the_same_day_are_one_notification(): void
    {
        $a = $this->makeUserCard($this->user->id, ['name' => 'VPCake A', 'statement_day' => 23, 'payment_due_day' => 5]);
        $this->makePolicyForCard($a, [['min' => 0, 'max' => null]], [], ['min_total_spend' => 5000000]);
        $this->makeUserCard($this->user->id, ['name' => 'MSB B', 'statement_day' => 23, 'payment_due_day' => 5]);
        $this->makeUserCard($this->user->id, ['name' => 'VIB C', 'statement_day' => 23, 'payment_due_day' => 5]);

        $this->scan();
        $rows = UserNotification::where('user_id', $this->user->id)->where('kind', 'card_statement_closing')->get();

        $this->assertCount(1, $rows);
        $this->assertSame('3 thẻ chốt sao kê ngày 22/11 (còn 2 ngày)', $rows[0]->title);
        $this->assertSame('Còn thiếu chi tiêu tối thiểu: VPCake A 5.000.000đ. Thẻ khác: MSB B, VIB C. Nhập đủ giao dịch trước ngày chốt.', $rows[0]->body);

        $this->scan(); // chạy lại không sinh thêm
        $this->assertSame(1, UserNotification::where('user_id', $this->user->id)->where('kind', 'card_statement_closing')->count());
    }

    #[Test]
    public function annual_fee_reminds_at_30_and_7_days(): void
    {
        $card = $this->makeUserCard($this->user->id, ['name' => 'Techcombank', 'statement_day' => 5, 'payment_due_day' => 28, 'annual_fee' => 499000, 'next_annual_fee_date' => '2026-12-10']);
        $this->makeUserCard($this->user->id, ['name' => 'Còn lâu', 'statement_day' => 5, 'payment_due_day' => 28, 'next_annual_fee_date' => '2027-03-01']);

        $fee = array_values(array_filter($this->scan(), fn ($n) => $n->kind === 'card_annual_fee'));
        $this->assertCount(1, $fee);
        $this->assertSame('Thẻ Techcombank tính phí thường niên ngày 10/12/2026 (còn 20 ngày)', $fee[0]->title);
        $this->assertStringContainsString('Phí thường niên 499.000đ', $fee[0]->body);

        // Đến mốc 7 ngày ⇒ thêm một thông báo mới (mốc khác), không trùng mốc 30.
        app(CardNotificationScanner::class)->sync($this->user, app(UserNotificationSync::class), CarbonImmutable::parse('2026-12-04'));
        $this->assertSame(2, UserNotification::where('user_id', $this->user->id)->where('kind', 'card_annual_fee')->count());
    }
}
