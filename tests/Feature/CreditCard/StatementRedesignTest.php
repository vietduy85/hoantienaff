<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\CreditCardUserSetting;
use App\Models\User;
use App\Services\CreditCard\CreditCardStatementService;
use App\Services\CreditCard\StatementPeriodService;
use Carbon\CarbonImmutable;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Trang Sao kê theo bản thiết kế sao-ke.html: công tắc nhắc trước hạn, KPI,
 * xuất Excel (.xlsx) cho cả tab Sao kê lẫn tab Phí thường niên.
 */
class StatementRedesignTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private User $owner;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();

        $this->owner = User::factory()->create();
    }

    private function makeCard(int $dueDay = 22)
    {
        return $this->makeUserCard($this->owner->id, [
            'name' => 'Thẻ của tôi',
            'statement_period_start' => '2026-01-01',
            'statement_day' => 1,
            'payment_due_day' => $dueDay,
        ]);
    }

    private function writeStatement($card, string $spend = '1000000', string $reward = '50000'): void
    {
        [$start] = app(StatementPeriodService::class)->completedBoundaries($card, CarbonImmutable::now());

        app(CreditCardStatementService::class)->upsertForPeriodStart(
            $card,
            $start->toDateString(),
            ['actual_spend' => $spend, 'actual_reward' => $reward],
        );
    }

    private function page(): string
    {
        return $this->actingAs($this->owner)->get('/thetindung/sao-ke')->assertOk()->getContent();
    }

    private function stateOf(string $html, int $cardId): array
    {
        $position = strpos($html, 'data-payment-state=', strpos($html, 'data-card-id="'.$cardId.'"'));
        $quote = strpos($html, '"', $position);
        $close = strpos($html, '"', $quote + 1);

        return json_decode(html_entity_decode(substr($html, $quote + 1, $close - $quote - 1), ENT_QUOTES | ENT_HTML5), true);
    }

    #[Test]
    public function reminder_switch_saves_and_keeps_the_day_count(): void
    {
        $this->actingAs($this->owner)->patchJson(route('credit-cards.api.settings.payment-reminder.update'), [
            'payment_reminder_days' => 5,
            'payment_reminder_enabled' => false,
        ])->assertOk()
            ->assertJsonPath('data.payment_reminder_days', 5)
            ->assertJsonPath('data.payment_reminder_enabled', false);

        $setting = CreditCardUserSetting::query()->where('user_id', $this->owner->id)->firstOrFail();
        $this->assertFalse($setting->payment_reminder_enabled);
        $this->assertSame(5, $setting->payment_reminder_days);

        // Không gửi công tắc ⇒ giữ nguyên trạng thái đang tắt.
        $this->actingAs($this->owner)->patchJson(route('credit-cards.api.settings.payment-reminder.update'), [
            'payment_reminder_days' => 3,
        ])->assertOk()->assertJsonPath('data.payment_reminder_enabled', false);
    }

    #[Test]
    public function turning_the_reminder_off_drops_the_advance_warning_only(): void
    {
        $card = $this->makeCard(22);
        // Kỳ 01/09–30/09 hạn 22/10. Hôm nay 20/10 ⇒ trong cửa sổ nhắc 3 ngày.
        $this->travelTo(CarbonImmutable::parse('2026-10-20 09:00:00'));
        $this->writeStatement($card);

        $this->actingAs($this->owner)->patchJson(route('credit-cards.api.settings.payment-reminder.update'), [
            'payment_reminder_days' => 3,
        ])->assertOk();

        $this->assertSame('reminding', $this->stateOf($this->page(), $card->id)['state']);

        $this->actingAs($this->owner)->patchJson(route('credit-cards.api.settings.payment-reminder.update'), [
            'payment_reminder_days' => 3,
            'payment_reminder_enabled' => false,
        ])->assertOk();

        $html = $this->page();
        $this->assertSame('upcoming', $this->stateOf($html, $card->id)['state']);
        $this->assertStringContainsString('aria-checked="false"', $html);

        // Quá hạn vẫn cảnh báo dù đã tắt nhắc trước hạn.
        $this->travelTo(CarbonImmutable::parse('2026-10-25 09:00:00'));
        $state = $this->stateOf($this->page(), $card->id);
        $this->assertSame('overdue', $state['state']);
        $this->assertNotNull($state['alert']);
    }

    #[Test]
    public function page_follows_the_design_layout(): void
    {
        $card = $this->makeCard();
        $this->travelTo(CarbonImmutable::parse('2026-10-10 09:00:00'));
        $this->writeStatement($card, '2000000', '100000');

        $html = $this->page();

        foreach (['statements-kpis', 'payment-reminder-switch', 'statements-filter-due', 'statements-export', 'statements-upload-pdf', 'cc-appbar'] as $testId) {
            $this->assertStringContainsString('data-testid="'.$testId.'"', $html);
        }

        $this->assertStringContainsString('Cần thanh toán', $html);
        $this->assertStringContainsString('Tổng số tiền hoàn', $html);
        $this->assertStringContainsString('Sắp có', $html);
        // KPI server render: dư nợ 1.900.000 chưa trả.
        $this->assertStringContainsString('1.900.000', $html);
    }

    #[Test]
    public function export_downloads_an_xlsx_of_the_statements_table(): void
    {
        $card = $this->makeCard();
        $this->travelTo(CarbonImmutable::parse('2026-10-10 09:00:00'));
        $this->writeStatement($card, '2000000', '100000');

        $response = $this->actingAs($this->owner)->get(route('credit-cards.statements.export'));
        $response->assertOk();
        $this->assertStringContainsString('sao-ke-2026-10-10.xlsx', (string) $response->headers->get('content-disposition'));

        $sheet = IOFactory::load($response->getFile()->getPathname())->getActiveSheet();

        $this->assertSame('Sao kê thẻ tín dụng', $sheet->getCell('A1')->getValue());
        $this->assertSame('Thẻ', $sheet->getCell('A4')->getValue());
        $this->assertSame('Thẻ của tôi', $sheet->getCell('A5')->getValue());
        $this->assertEquals(2000000, $sheet->getCell('E5')->getValue());
        $this->assertEquals(100000, $sheet->getCell('F5')->getValue());
        $this->assertEquals(1900000, $sheet->getCell('G5')->getValue());
        $this->assertSame('Tổng cộng', $sheet->getCell('A6')->getValue());
    }

    #[Test]
    public function export_of_the_fee_tab_and_only_own_cards(): void
    {
        $this->makeUserCard($this->owner->id, [
            'name' => 'Thẻ phí',
            'annual_fee' => 500000,
            'annual_fee_waiver_spend' => 60000000,
        ]);
        $this->makeUserCard(User::factory()->create()->id, ['name' => 'Thẻ người khác']);

        $response = $this->actingAs($this->owner)->get(route('credit-cards.statements.export', ['tab' => 'fees']));
        $response->assertOk();

        $sheet = IOFactory::load($response->getFile()->getPathname())->getActiveSheet();

        $this->assertSame('Phí thường niên và chi tiêu tích lũy', $sheet->getCell('A1')->getValue());
        $this->assertSame('Thẻ phí', $sheet->getCell('A5')->getValue());
        $this->assertEquals(500000, $sheet->getCell('C5')->getValue());
        $this->assertNull($sheet->getCell('A6')->getValue() ?: null, 'Không được xuất thẻ của người khác.');
    }

    #[Test]
    public function export_requires_login(): void
    {
        $this->get(route('credit-cards.statements.export'))->assertRedirect();
    }
}
