<?php

namespace App\Services\CreditCard;

use App\Models\CreditCard\Category;
use App\Models\CreditCard\CreditCardStatement;
use App\Models\CreditCard\StatementPeriod;
use App\Models\CreditCard\Transaction;
use App\Models\CreditCard\UserCard;
use App\Support\CreditCard\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Tab "Hạn mức & dư nợ" của trang Sao kê. Hệ thống không đọc được số dư thật ở ngân hàng,
 * nên dư nợ ở đây là số ƯỚC TÍNH từ sao kê và giao dịch user đã nhập (user chốt 30/11/2026).
 *
 * Dư nợ hiện tại = kỳ đang chạy + kỳ vừa chốt (nếu chưa trả) + các kỳ cũ hơn còn "Chưa trả".
 *
 * Kỳ đang chạy và kỳ vừa chốt được tính như nhau:
 *   - đã đánh dấu "Đã thanh toán" thì tính 0;
 *   - có sao kê với chi tiêu > 0 thì lấy dư nợ sao kê (chi tiêu − hoàn tiền);
 *   - không có thì lấy tổng giao dịch đã nhập của kỳ. Giao dịch "Hoàn tiền" và
 *     "Huỷ giao dịch" là tiền vào thẻ nên bị trừ.
 *
 * Kỳ cũ hơn kỳ vừa chốt chỉ được cộng khi có sao kê nhập tay đang để "Chưa thanh toán".
 * Kỳ cũ không có sao kê thì coi như đã trả. Nếu không làm vậy, user không dùng trang
 * Sao kê sẽ bị cộng toàn bộ lịch sử chi tiêu.
 *
 * Khả dụng = hạn mức − dư nợ; % khả dụng = khả dụng / hạn mức. Thẻ chưa khai hạn mức
 * thì hai số này là null (không chia cho 0, không in "0%" giả).
 *
 * Service chỉ đọc: không tạo kỳ, không ghi sao kê. Mọi phép tính tiền đi qua `Decimal`.
 */
class CreditCardBalanceService
{
    /** Danh mục là tiền VÀO thẻ ⇒ trừ khỏi dư nợ. */
    public const CREDIT_CATEGORY_SLUGS = ['hoan-tien', 'huy-giao-dich'];

    public function __construct(
        private readonly StatementPeriodService $periods,
    ) {}

    /**
     * @param  iterable<UserCard>  $cards
     * @return list<array<string, mixed>>
     */
    public function rows(iterable $cards, CarbonImmutable $today): array
    {
        $cards = collect($cards)->values();

        // Bước 1: xác định kỳ đang chạy + kỳ vừa chốt của từng thẻ (chỉ tìm, không tạo).
        $windows = [];
        $periodIds = [];
        foreach ($cards as $card) {
            $window = $this->windowFor($card, $today);
            $windows[(int) $card->id] = $window;
            foreach (['current', 'previous'] as $key) {
                if ($window !== null && $window[$key]['period'] !== null) {
                    $periodIds[] = (int) $window[$key]['period']->id;
                }
            }
        }

        // Bước 2: tổng giao dịch của các kỳ đó trong MỘT truy vấn.
        $sums = $this->transactionSums($cards->map(fn (UserCard $c): int => (int) $c->id)->all(), $periodIds);

        return $cards->map(fn (UserCard $card): array => $this->row(
            $card,
            $windows[(int) $card->id],
            $this->statementsOf($card),
            $sums,
        ))->all();
    }

    /**
     * @param  array{current: array<string, mixed>, previous: array<string, mixed>}|null  $window
     * @param  Collection<int|string, CreditCardStatement>  $statements  keyed by statement_period_id
     * @param  array<int, string>  $sums  period id ⇒ tổng giao dịch (đã trừ tiền vào)
     * @return array<string, mixed>
     */
    private function row(UserCard $card, ?array $window, Collection $statements, array $sums): array
    {
        $parts = [];

        if ($window !== null) {
            $parts[] = $this->periodPart('current', $window['current'], $statements, $sums);
            $parts[] = $this->periodPart('previous', $window['previous'], $statements, $sums);
            $olderThan = $window['previous']['start'];
        } else {
            $olderThan = null;
        }

        // Kỳ cũ hơn: chỉ sao kê nhập tay còn "Chưa thanh toán" và có dư nợ dương.
        $skip = collect($parts)->pluck('period_id')->filter()->all();
        $older = $statements
            ->filter(function (CreditCardStatement $s) use ($olderThan, $skip): bool {
                $period = $s->statementPeriod;
                if ($s->isPaid() || $period === null || in_array((int) $period->id, $skip, true)) {
                    return false;
                }
                if ($olderThan !== null && ! $period->period_end->lt($olderThan)) {
                    return false;
                }

                return Decimal::isPositive($s->closingBalance());
            })
            ->sortBy(fn (CreditCardStatement $s) => $s->statementPeriod->period_start->toDateString())
            ->values();

        foreach ($older as $statement) {
            $period = $statement->statementPeriod;
            $parts[] = [
                'kind' => 'older',
                'period_id' => (int) $period->id,
                'start_label' => $period->period_start->format('d/m/Y'),
                'end_label' => $period->period_end->format('d/m/Y'),
                'due_label' => $period->payment_due_date?->format('d/m/Y'),
                'amount' => $statement->closingBalance(),
                'source' => 'statement',
            ];
        }

        $debt = array_reduce($parts, fn (string $sum, array $p): string => Decimal::add($sum, $p['amount']), '0.00');

        $limit = $card->credit_limit === null ? null : Decimal::money($card->credit_limit);
        if ($limit !== null && ! Decimal::isPositive($limit)) {
            $limit = null;
        }

        $available = $limit === null ? null : Decimal::subtract($limit, $debt);
        $percent = $limit === null ? null : Decimal::percent($available, $limit);

        return [
            'id' => (int) $card->id,
            'name' => $card->name,
            'bank' => $card->bank?->name,
            'card_number_last4' => $card->card_number_last4,
            'credit_limit' => $limit,
            'debt' => $debt,
            'available' => $available,
            'available_percent' => $percent,
            'over_limit' => $available !== null && Decimal::compare($available, '0') < 0,
            'has_estimate' => collect($parts)->contains(fn (array $p): bool => $p['source'] === 'transactions' && Decimal::isPositive($p['amount'])),
            'older_count' => $older->count(),
            'parts' => $parts,
        ];
    }

    /**
     * @param  array{start: CarbonImmutable, end: CarbonImmutable, period: StatementPeriod|null}  $slot
     * @param  Collection<int|string, CreditCardStatement>  $statements
     * @param  array<int, string>  $sums
     * @return array<string, mixed>
     */
    private function periodPart(string $kind, array $slot, Collection $statements, array $sums): array
    {
        $period = $slot['period'];
        $statement = $period === null ? null : $statements->get((int) $period->id);

        if ($statement !== null && $statement->isPaid()) {
            [$amount, $source] = ['0.00', 'paid'];
        } elseif ($statement !== null && Decimal::isPositive(Decimal::money($statement->actual_spend))) {
            [$amount, $source] = [$statement->closingBalance(), 'statement'];
        } else {
            [$amount, $source] = [$period === null ? '0.00' : ($sums[(int) $period->id] ?? '0.00'), 'transactions'];
        }

        return [
            'kind' => $kind,
            'period_id' => $period === null ? null : (int) $period->id,
            'start_label' => $slot['start']->format('d/m/Y'),
            'end_label' => $slot['end']->format('d/m/Y'),
            'due_label' => $period?->payment_due_date?->format('d/m/Y'),
            'amount' => $amount,
            'source' => $source,
        ];
    }

    /**
     * Kỳ đang chạy + kỳ vừa chốt. Thẻ chưa cấu hình ngày sao kê ⇒ null.
     *
     * @return array{current: array<string, mixed>, previous: array<string, mixed>}|null
     */
    private function windowFor(UserCard $card, CarbonImmutable $today): ?array
    {
        if ($card->statement_period_start === null && $card->statement_day === null) {
            return null;
        }

        [$cs, $ce] = $this->periods->currentBoundaries($card, $today);
        [$ps, $pe] = $this->periods->completedBoundaries($card, $today);

        return [
            'current' => ['start' => CarbonImmutable::instance($cs), 'end' => CarbonImmutable::instance($ce), 'period' => $this->periods->findByBoundaries($card, $cs, $ce)],
            'previous' => ['start' => CarbonImmutable::instance($ps), 'end' => CarbonImmutable::instance($pe), 'period' => $this->periods->findByBoundaries($card, $ps, $pe)],
        ];
    }

    /**
     * @return Collection<int|string, CreditCardStatement>
     */
    private function statementsOf(UserCard $card): Collection
    {
        $cached = StatementReadCache::statementsFor((int) $card->id);
        if ($cached !== null) {
            return $cached;
        }

        return CreditCardStatement::query()
            ->with('statementPeriod')
            ->where('user_card_id', $card->id)
            ->orderByDesc('id')
            ->get()
            ->keyBy('statement_period_id');
    }

    /**
     * @param  list<int>  $cardIds
     * @param  list<int>  $periodIds
     * @return array<int, string>
     */
    private function transactionSums(array $cardIds, array $periodIds): array
    {
        if ($cardIds === [] || $periodIds === []) {
            return [];
        }

        $credit = $this->creditCategoryIds();
        $signed = $credit === []
            ? 'amount'
            : 'CASE WHEN category_id IN ('.implode(',', $credit).') THEN -amount ELSE amount END';

        return Transaction::query()
            ->whereIn('user_card_id', $cardIds)
            ->whereIn('statement_period_id', array_values(array_unique($periodIds)))
            ->groupBy('statement_period_id')
            ->selectRaw("statement_period_id, SUM({$signed}) as total")
            ->get()
            ->mapWithKeys(fn ($r): array => [(int) $r->statement_period_id => Decimal::money($r->total)])
            ->all();
    }

    /** @return list<int> */
    private function creditCategoryIds(): array
    {
        try {
            return DB::connection('creditcard')->table('credit_card_categories')
                ->where('scope', Category::SCOPE_SYSTEM)
                ->where('owner_user_id', Category::SYSTEM_OWNER_ID)
                ->whereIn('slug', self::CREDIT_CATEGORY_SLUGS)
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();
        } catch (Throwable) {
            return [];
        }
    }
}
