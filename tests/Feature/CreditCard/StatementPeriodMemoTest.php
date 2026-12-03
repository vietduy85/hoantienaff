<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\UserCard;
use App\Services\CreditCard\StatementPeriodService;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/**
 * `StatementPeriodService::periodStartingAt()` nhớ kết quả theo (ngày mở kỳ, năm, tháng) để trang
 * nhiều thẻ không dựng lại cùng ngày hàng trăm lần. Test này bảo đảm việc nhớ KHÔNG làm sai kết quả.
 */
class StatementPeriodMemoTest extends TestCase
{
    private function card(?string $periodStart, ?int $statementDay = null): UserCard
    {
        // Không lưu DB: hàm chỉ đọc `statement_period_start` / `statement_day`.
        return (new UserCard)->forceFill([
            'statement_period_start' => $periodStart,
            'statement_day' => $statementDay,
        ]);
    }

    /** Cách tính độc lập (không qua bộ nhớ), theo đúng công thức anchor. */
    private function expected(int $anchor, int $year, int $month): array
    {
        $clamp = fn (int $y, int $m): int => min(max(1, min($anchor, 31)), CarbonImmutable::create($y, $m, 1)->daysInMonth);
        $start = CarbonImmutable::create($year, $month, $clamp($year, $month))->startOfDay();
        [$ny, $nm] = $month === 12 ? [$year + 1, 1] : [$year, $month + 1];
        $end = CarbonImmutable::create($ny, $nm, $clamp($ny, $nm))->startOfDay()->subDay();

        return [$start->toDateString(), $end->toDateString()];
    }

    public function test_memoized_boundaries_match_fresh_formula_for_every_anchor_and_month(): void
    {
        $service = new StatementPeriodService;

        // Hai lượt: lượt 2 đọc từ bộ nhớ, phải y hệt lượt 1 và y hệt công thức.
        for ($pass = 1; $pass <= 2; $pass++) {
            for ($anchor = 1; $anchor <= 31; $anchor++) {
                $card = $this->card(sprintf('2024-01-%02d', min($anchor, 31)));
                foreach ([[2023, 12], [2024, 1], [2024, 2], [2024, 3], [2025, 1], [2025, 2], [2026, 11], [2026, 12]] as [$y, $m]) {
                    [$start, $end] = $service->periodStartingAt($card, $y, $m);
                    $this->assertInstanceOf(CarbonImmutable::class, $start);
                    $this->assertSame($this->expected($anchor, $y, $m), [$start->toDateString(), $end->toDateString()], "anchor {$anchor} {$y}-{$m} pass {$pass}");
                    $this->assertSame('00:00:00', $start->format('H:i:s'));
                }
            }
        }
    }

    public function test_cards_with_different_anchors_do_not_share_cached_results(): void
    {
        $service = new StatementPeriodService;

        [$a] = $service->periodStartingAt($this->card('2026-01-05'), 2026, 3);
        [$b] = $service->periodStartingAt($this->card('2026-01-20'), 2026, 3);
        [$c] = $service->periodStartingAt($this->card(null, 25), 2026, 3); // fallback statement_day

        $this->assertSame('2026-03-05', $a->toDateString());
        $this->assertSame('2026-03-20', $b->toDateString());
        $this->assertSame('2026-03-25', $c->toDateString());
    }

    public function test_changing_card_anchor_changes_result_in_same_process(): void
    {
        $service = new StatementPeriodService;
        $card = $this->card('2026-01-10');

        [$before] = $service->periodStartingAt($card, 2026, 6);
        $card->forceFill(['statement_period_start' => '2026-01-28']);
        [$after] = $service->periodStartingAt($card, 2026, 6);

        $this->assertSame('2026-06-10', $before->toDateString());
        $this->assertSame('2026-06-28', $after->toDateString());
    }

    public function test_cached_values_cannot_be_mutated_by_callers(): void
    {
        $service = new StatementPeriodService;
        $card = $this->card('2026-01-15');

        [$start, $end] = $service->periodStartingAt($card, 2026, 4);
        $start->addDays(10); // immutable: không đổi bản đã nhớ
        $end = $end->addMonth();

        [$again, $againEnd] = $service->periodStartingAt($card, 2026, 4);
        $this->assertSame('2026-04-15', $again->toDateString());
        $this->assertSame('2026-05-14', $againEnd->toDateString());
    }

    public function test_current_and_completed_boundaries_follow_today_not_cache(): void
    {
        $service = new StatementPeriodService;
        $card = $this->card('2026-01-07');

        [$s1] = $service->currentBoundaries($card, CarbonImmutable::parse('2026-12-03'));
        [$s2] = $service->currentBoundaries($card, CarbonImmutable::parse('2026-12-10'));
        [$c1] = $service->completedBoundaries($card, CarbonImmutable::parse('2026-12-03'));

        $this->assertSame('2026-11-07', $s1->toDateString());
        $this->assertSame('2026-12-07', $s2->toDateString());
        $this->assertSame('2026-10-07', $c1->toDateString());
    }
}
