<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\Report;
use App\Models\CreditCard\SpendingProfile;
use App\Models\CreditCard\StatementPeriod;
use App\Models\CreditCard\Transaction;
use App\Models\CreditCard\UserCard;
use App\Models\User;
use App\Services\CreditCard\CreditCardReportService;
use App\Services\CreditCard\StatementPeriodService;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Báo cáo theo bản thiết kế bao-cao.html: khung "Báo cáo đã lưu", khoảng 3 / 6 kỳ,
 * xu hướng 6 kỳ, bộ chi tiêu lưu theo tài khoản (quy về trung bình một kỳ).
 */
class ReportRedesignTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private User $user;

    private UserCard $card;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();

        $this->travelTo(CarbonImmutable::parse('2026-10-05 09:00:00'));

        $this->user = User::factory()->create();
        $this->card = $this->makeUserCard($this->user->id, ['name' => 'Thẻ A']);
    }

    private function period(int $offset): StatementPeriod
    {
        [$start, $end] = app(StatementPeriodService::class)->selectableBoundaries($this->card, CarbonImmutable::now())[$offset];

        return $this->makeStatementPeriod($this->card, [
            'period_start' => $start->toDateString(),
            'period_end' => $end->toDateString(),
            'statement_date' => $end->toDateString(),
            'payment_due_date' => $end->toDateString(),
        ]);
    }

    private function txn(StatementPeriod $period, string $amount, string $cashback, ?int $categoryId = null): void
    {
        Transaction::create([
            'user_card_id' => $this->card->id,
            'statement_period_id' => $period->id,
            'category_id' => $categoryId,
            'amount' => $amount,
            'transaction_date' => $period->period_start->toDateString(),
            'source' => Transaction::SOURCE_MANUAL,
            'cashback_amount_snapshot' => $cashback,
            'is_eligible' => true,
            'calc_basis' => $period->period_start->toDateString(),
        ]);
    }

    private function report(string $type, string $name = 'Báo cáo thử'): Report
    {
        $report = Report::create(['user_id' => $this->user->id, 'name' => $name, 'type' => $type]);
        $report->cards()->sync([$this->card->id]);

        return $report->refresh();
    }

    #[Test]
    public function index_opens_the_newest_report_in_the_split_layout(): void
    {
        $this->report(Report::TYPE_BY_CARD, 'Báo cáo cũ');
        $newest = $this->report(Report::TYPE_BY_CARD, 'Báo cáo mới');

        $html = $this->actingAs($this->user)->get(route('credit-cards.reports'))->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="reports-list"', $html);
        $this->assertStringContainsString('data-testid="report-title">Báo cáo mới<', $html);
        $this->assertMatchesRegularExpression('/data-testid="report-open-'.$newest->id.'"\s+aria-current="true"/', $html);
        $this->assertStringContainsString('Báo cáo cũ', $html);
        $this->assertStringContainsString('data-testid="spending-profile-count">0<', $html);
    }

    #[Test]
    public function index_without_reports_shows_the_empty_state(): void
    {
        $this->actingAs($this->user)->get(route('credit-cards.reports'))
            ->assertOk()
            ->assertSee('data-testid="reports-empty"', false)
            ->assertSee('Chưa có báo cáo nào');
    }

    #[Test]
    public function last_three_periods_sum_three_statement_periods(): void
    {
        $this->txn($this->period(0), '1000000', '10000');
        $this->txn($this->period(1), '2000000', '20000');
        $this->txn($this->period(2), '3000000', '30000');
        $this->txn($this->period(3), '9000000', '90000');

        $service = app(CreditCardReportService::class);
        $cards = collect([$this->card]);

        $this->assertSame(CreditCardReportService::PERIOD_LAST_3, $service->normalizePeriodKey('last3', $cards));

        $data = $service->byCard($cards, CreditCardReportService::PERIOD_LAST_3);
        $this->assertSame('6000000.00', $data['total_spend']);
        $this->assertSame('60000.00', $data['total_cashback']);
        $this->assertTrue($data['rows'][0]['has_record']);

        $this->assertSame('15000000.00', $service->byCard($cards, CreditCardReportService::PERIOD_LAST_6)['total_spend']);
    }

    #[Test]
    public function show_page_has_kpis_share_bars_and_trend(): void
    {
        $this->txn($this->period(1), '2000000', '20000');
        $this->txn($this->period(0), '1000000', '10000');
        $report = $this->report(Report::TYPE_BY_CARD);

        $html = $this->actingAs($this->user)
            ->get(route('credit-cards.reports.show', ['report' => $report->id, 'period' => 'last3']))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('3 kỳ gần nhất', $html);
        $this->assertStringContainsString('3.000.000', $html);
        $this->assertStringContainsString('Tỷ trọng', $html);
        $this->assertStringContainsString('data-testid="report-trend"', $html);
        $this->assertStringContainsString('data-testid="report-delete"', $html);
    }

    #[Test]
    public function saving_a_spending_set_from_a_range_averages_per_period(): void
    {
        $category = $this->makeSystemCategory(['name' => 'Y tế']);
        $this->txn($this->period(0), '3000000', '0', $category->id);
        $this->txn($this->period(1), '1500000', '0', $category->id);
        $this->txn($this->period(2), '1500000', '0', $category->id);
        $report = $this->report(Report::TYPE_BY_CATEGORY);

        $this->actingAs($this->user)
            ->post(route('credit-cards.reports.spending-profile', ['report' => $report->id]), [
                'name' => 'Y tế 3 kỳ',
                'period' => 'last3',
            ])
            ->assertRedirect();

        $profile = SpendingProfile::query()->ownedBy($this->user->id)->firstOrFail();

        $this->assertSame('Y tế 3 kỳ', $profile->name);
        $this->assertSame(2000000, (int) $profile->amounts[$category->id]);
    }
}
