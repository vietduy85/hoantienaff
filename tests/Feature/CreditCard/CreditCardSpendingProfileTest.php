<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\Report;
use App\Models\CreditCard\SpendingProfile;
use App\Models\CreditCard\StatementPeriod;
use App\Models\CreditCard\Transaction;
use App\Models\CreditCard\UserCard;
use App\Models\User;
use App\Services\CreditCard\StatementPeriodService;
use App\Support\CreditCard\CreditCardMoneyFormatter;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Bộ chi tiêu theo danh mục: lưu từ báo cáo, tải/sửa/lưu ở tab Tối ưu bộ thẻ.
 */
class CreditCardSpendingProfileTest extends TestCase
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

    protected function tearDown(): void
    {
        CreditCardMoneyFormatter::flushAll();

        parent::tearDown();
    }

    private function currentPeriod(): StatementPeriod
    {
        [$start, $end] = app(StatementPeriodService::class)
            ->selectableBoundaries($this->card, CarbonImmutable::now())[0];

        return $this->makeStatementPeriod($this->card, [
            'period_start' => $start->toDateString(),
            'period_end' => $end->toDateString(),
            'statement_date' => $end->toDateString(),
            'payment_due_date' => $end->toDateString(),
        ]);
    }

    private function txn(StatementPeriod $period, string $amount, ?int $categoryId): void
    {
        Transaction::create([
            'user_card_id' => $this->card->id,
            'statement_period_id' => $period->id,
            'category_id' => $categoryId,
            'amount' => $amount,
            'transaction_date' => $period->period_start->toDateString(),
            'source' => Transaction::SOURCE_MANUAL,
            'cashback_amount_snapshot' => '0',
            'is_eligible' => true,
            'calc_basis' => $period->period_start->toDateString(),
        ]);
    }

    /** @return array{0: Report, 1: int, 2: int} */
    private function reportWithSpending(): array
    {
        $food = $this->makeSystemCategory(['name' => 'Ăn uống']);
        $online = $this->makeUserCategory($this->user->id, ['name' => 'Mua online']);

        $period = $this->currentPeriod();
        $this->txn($period, '1500000', $food->id);
        $this->txn($period, '500000', $food->id);
        $this->txn($period, '3000000', $online->id);
        $this->txn($period, '700000', null); // Chưa phân loại — không lưu.

        $report = Report::create([
            'user_id' => $this->user->id,
            'name' => 'Chi tiêu thẻ A',
            'type' => Report::TYPE_BY_CATEGORY,
        ]);
        $report->cards()->sync([$this->card->id]);

        return [$report, $food->id, $online->id];
    }

    #[Test]
    public function report_page_saves_named_spending_profile_without_uncategorized(): void
    {
        [$report, $foodId, $onlineId] = $this->reportWithSpending();

        $this->actingAs($this->user)
            ->get(route('credit-cards.reports.show', ['report' => $report->id]))
            ->assertOk()
            ->assertSee('data-testid="spending-profile-panel"', false)
            ->assertSee('Chi tiêu thẻ A – Kỳ hiện tại của từng thẻ', false);

        $this->actingAs($this->user)
            ->post(route('credit-cards.reports.spending-profile', ['report' => $report->id]), [
                'name' => 'Tháng 10',
                'period' => 'current',
            ])
            ->assertRedirect()
            ->assertSessionHas('spending_profile_saved');

        $profile = SpendingProfile::query()->sole();
        $this->assertSame('Tháng 10', $profile->name);
        $this->assertSame($this->user->id, $profile->user_id);
        $amounts = array_map('intval', $profile->amounts);
        ksort($amounts);
        $this->assertSame([$foodId => 2000000, $onlineId => 3000000], $amounts);
        $this->assertSame($report->id, $profile->source_report_id);
    }

    #[Test]
    public function other_users_cannot_save_or_load_from_report(): void
    {
        [$report] = $this->reportWithSpending();
        $other = User::factory()->create();

        $this->actingAs($other)
            ->post(route('credit-cards.reports.spending-profile', ['report' => $report->id]), ['name' => 'x'])
            ->assertForbidden();

        $this->actingAs($other)
            ->getJson(route('credit-cards.api.reports.spending', ['report' => $report->id]))
            ->assertForbidden();

        $this->assertSame(0, SpendingProfile::query()->count());
    }

    #[Test]
    public function optimize_tab_loads_amounts_from_report(): void
    {
        [$report, $foodId, $onlineId] = $this->reportWithSpending();

        $this->actingAs($this->user)
            ->getJson(route('credit-cards.api.reports.spending', ['report' => $report->id, 'period' => 'current']))
            ->assertOk()
            ->assertJsonPath('data.total', 5000000)
            ->assertJsonPath('data.amounts.'.$foodId, 2000000)
            ->assertJsonPath('data.amounts.'.$onlineId, 3000000);

        $this->actingAs($this->user)
            ->get(route('credit-cards.compare', ['tab' => 'optimize']))
            ->assertOk()
            ->assertSee('data-testid="spending-load-panel"', false)
            ->assertViewHas('categoryReports', fn (array $reports) => $reports[0]['name'] === 'Chi tiêu thẻ A'
                && $reports[0]['periods'][0]['key'] === 'current')
            ->assertViewHas('initialTab', 'optimize');
    }

    #[Test]
    public function api_creates_updates_and_deletes_own_profile_only(): void
    {
        $food = $this->makeSystemCategory();
        $foreign = $this->makeUserCategory(User::factory()->create()->id);

        $created = $this->actingAs($this->user)
            ->postJson(route('credit-cards.api.spending-profiles.store'), [
                'name' => 'Kế hoạch',
                'amounts' => [$food->id => 1000000, $foreign->id => 999],
            ])
            ->assertCreated()
            ->assertJsonPath('data.total', 1000000)
            ->json('data');

        // Danh mục của người khác bị lọc bỏ khi lưu.
        $this->assertSame([$food->id => 1000000], array_map('intval', SpendingProfile::find($created['id'])->amounts));

        $this->actingAs($this->user)
            ->patchJson(route('credit-cards.api.spending-profiles.update', ['profile' => $created['id']]), [
                'name' => 'Kế hoạch mới',
                'amounts' => [$food->id => 2500000],
            ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Kế hoạch mới')
            ->assertJsonPath('data.total', 2500000);

        $this->actingAs($this->user)
            ->postJson(route('credit-cards.api.spending-profiles.store'), ['name' => 'Rỗng', 'amounts' => [$food->id => 0]])
            ->assertStatus(422);

        $other = User::factory()->create();
        $this->actingAs($other)
            ->patchJson(route('credit-cards.api.spending-profiles.update', ['profile' => $created['id']]), ['amounts' => [$food->id => 1]])
            ->assertNotFound();
        $this->actingAs($other)
            ->deleteJson(route('credit-cards.api.spending-profiles.destroy', ['profile' => $created['id']]))
            ->assertNotFound();
        $this->actingAs($other)
            ->getJson(route('credit-cards.api.spending-profiles.index'))
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->actingAs($this->user)
            ->deleteJson(route('credit-cards.api.spending-profiles.destroy', ['profile' => $created['id']]))
            ->assertOk();
        $this->assertSame(0, SpendingProfile::query()->count());
    }
}
