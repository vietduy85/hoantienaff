<?php

namespace App\Services\CreditCard;

use App\Models\CreditCard\PolicyTierCategory;
use App\Models\CreditCard\PolicyVersion;
use App\Models\CreditCard\StatementPeriod;
use App\Models\CreditCard\Transaction;
use App\Models\CreditCard\UserCard;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * CashbackRecordService — tầng DB của pipeline tính cashback.
 *
 * Trách nhiệm:
 *   1. Gom giao dịch của kỳ (thứ tự tất định).
 *   2. Xác định giao dịch nào "đủ điều kiện về mặt rule" — KHÔNG phụ thuộc bậc.
 *   3. Cộng tổng eligible spend của cả kỳ.
 *   4. Gọi PolicyEngineService để lấy version + bậc + rules.
 *   5. Gọi CashbackCalculator (hàm thuần) để ra con số.
 *   6. Ghi snapshot về từng giao dịch + tổng kỳ.
 *
 * ---------------------------------------------------------------------------
 * RETROACTIVE: VÌ SAO PHẢI TÍNH LẠI CẢ KỲ
 * ---------------------------------------------------------------------------
 * Bậc phụ thuộc TỔNG chi tiêu của cả kỳ. Thêm một giao dịch cuối kỳ có thể đẩy
 * tổng qua ngưỡng một bậc cao hơn ⇒ cashback của TẤT CẢ giao dịch trước đó cũng
 * đổi. Vì vậy mỗi lần có thay đổi chi tiêu trong kỳ, ta tính lại toàn bộ kỳ,
 * KHÔNG cộng dồn từng giao dịch.
 *
 * Chính vì vậy `calculatePeriod()` luôn TÍNH LẠI từ đầu (idempotent), không
 * cộng thêm vào giá trị cũ — chạy hai lần cho cùng dữ liệu cho ra cùng kết quả.
 *
 * ---------------------------------------------------------------------------
 * THỨ TỰ KIỂM TRA (thứ tự này quyết định `ineligible_reason`)
 * ---------------------------------------------------------------------------
 *   1. Chưa có policy version nào hiệu lực ⇒ no_policy_version
 *   2. Tổng eligible spend < `min_total_spend` của policy ⇒ below_minimum_spend
 *   3. Không bậc nào phủ tổng (lỗi cấu hình khoảng tier bị hở) ⇒ no_matching_tier
 *   4. Không đạt "Điều kiện hoàn tiền đặc biệt" của version ⇒ qualification_not_met
 *      (đo trên CHI TIÊU THỰC TẾ của CẢ KỲ — xem SpendQualificationService)
 *   5. Giao dịch không có rule / dưới `min_transaction_amount` ⇒ no_category_rule
 *      hoặc below_min_transaction_amount
 *
 * ---------------------------------------------------------------------------
 * KỲ ĐÃ FINALIZE
 * ---------------------------------------------------------------------------
 * Kỳ finalize là bản ghi lịch sử ⇒ KHÔNG tính lại, KHÔNG ghi đè snapshot.
 */
class CashbackRecordService
{
    public function __construct(
        private readonly PolicyEngineService $engine,
        private readonly TierResolverService $tiers,
        private readonly CashbackCalculator $calculator,
        private readonly SpendQualificationService $qualifications,
        private readonly MccEligibilityService $mcc,
    ) {}

    /**
     * Tính lại cashback cho toàn bộ giao dịch của một kỳ sao kê.
     *
     * @return array{period: StatementPeriod, results: array<int, CashbackResult>, skipped: bool}
     */
    public function calculatePeriod(UserCard $userCard, StatementPeriod $period): array
    {
        if ($period->isFinalized()) {
            return ['period' => $period, 'results' => [], 'skipped' => true];
        }

        if ((int) $period->user_card_id !== (int) $userCard->id) {
            throw new LogicException('Kỳ sao kê không thuộc thẻ này.');
        }

        return DB::connection('creditcard')->transaction(function () use ($userCard, $period): array {
            $version = $this->engine->attachPolicyToPeriod($userCard, $period);

            /** @var Collection<int, Transaction> $transactions */
            $transactions = $this->transactionsOf($period);

            // ---- 1. Chưa có policy version ----
            if ($version === null) {
                $results = $this->writeAllIneligible(
                    $userCard,
                    $transactions,
                    Transaction::REASON_NO_POLICY,
                    version: null,
                    tierId: null,
                );

                $this->writePeriodTotals($period, 0.0, 0.0, [
                    'reason' => Transaction::REASON_NO_POLICY,
                    'application_mode' => 'retroactive',
                    'transaction_count' => $transactions->count(),
                    'eligible_transaction_count' => 0,
                    'statement_date_basis' => $userCard->statement_date_basis,
                ]);

                return ['period' => $period->refresh(), 'results' => $results, 'skipped' => false];
            }

            $lines = $this->toLines($transactions, $version);

            // ---- 2. Eligible spend của CẢ KỲ, KHÔNG phụ thuộc bậc ----
            $totalEligibleSpend = $this->sumEligibleSpend($lines, $version);

            // ---- 3. Bậc theo tổng kỳ ----
            $tier = $this->tiers->resolveTier($version, $totalEligibleSpend);

            // ---- Khoảng tier bị hở: có chi tiêu nhưng không bậc nào phủ ⇒ lỗi cấu hình ----
            if ($tier === null && $totalEligibleSpend > 0) {
                $results = $this->writeAllIneligible(
                    $userCard,
                    $transactions,
                    Transaction::REASON_NO_TIER,
                    version: $version,
                    tierId: null,
                );

                $this->writePeriodTotals($period, $totalEligibleSpend, 0.0, [
                    'policy_version_id' => $version->id,
                    'policy_version_no' => (int) $version->version_no,
                    'reason' => Transaction::REASON_NO_TIER,
                    'application_mode' => 'retroactive',
                    'transaction_count' => $transactions->count(),
                    'eligible_transaction_count' => 0,
                    'total_eligible_spend' => round($totalEligibleSpend, 2),
                    'statement_date_basis' => $userCard->statement_date_basis,
                ]);

                return ['period' => $period->refresh(), 'results' => $results, 'skipped' => false];
            }

            $rules = $this->tiers->rulesForTier($tier);
            $transactionCaps = $this->tiers->transactionCapsForTier($tier);

            // ---- 4. "Điều kiện hoàn tiền đặc biệt" của version (gate cả kỳ) ----
            // Đo trên CHI TIÊU THỰC TẾ của toàn bộ giao dịch kỳ (xe `$transactions`,
            // không phải `$lines` đã lọc theo rule). Không đạt ⇒ MỌI giao dịch kỳ
            // ineligible với `qualification_not_met` — reason đứng TRƯỚC
            // below_minimum_spend/no_category_rule theo §thứ tự đã chốt. Bậc đã
            // resolve nên tier_id/tier_name vẫn được lưu để giải thích sau này.
            if (! $this->qualifications->evaluateForPeriod($version, $transactions)) {
                $results = $this->writeAllIneligible(
                    $userCard,
                    $transactions,
                    Transaction::REASON_QUALIFICATION_NOT_MET,
                    version: $version,
                    tierId: $tier?->id,
                );

                $this->writePeriodTotals($period, $totalEligibleSpend, 0.0, [
                    'policy_version_id' => $version->id,
                    'policy_version_no' => (int) $version->version_no,
                    'tier_id' => $tier?->id,
                    'tier_name' => $tier?->name,
                    'min_total_spend' => (float) $version->min_total_spend,
                    'reason' => Transaction::REASON_QUALIFICATION_NOT_MET,
                    'application_mode' => 'retroactive',
                    'transaction_count' => $transactions->count(),
                    'eligible_transaction_count' => 0,
                    'total_eligible_spend' => round($totalEligibleSpend, 2),
                    'statement_date_basis' => $userCard->statement_date_basis,
                ]);

                return ['period' => $period->refresh(), 'results' => $results, 'skipped' => false];
            }

            // ---- 5-7. Hàm thuần + ghi snapshot ----
            $results = $this->calculator->calculate(
                rules: $rules,
                transactions: $lines,
                minTotalSpend: (float) $version->min_total_spend,
                maxCashbackPerPeriod: $tier?->max_cashback_per_period === null
                    ? null
                    : (float) $tier->max_cashback_per_period,
                roundingMode: (string) $version->rounding_mode,
                transactionCaps: $transactionCaps,
            );

            $this->persistResults($userCard, $transactions, $results, $version, $tier?->id, $rules);

            $totalCashback = array_sum(array_map(
                fn (CashbackResult $r): float => $r->cashbackAmountAsFloat(),
                $results
            ));

            $this->writePeriodTotals($period, $totalEligibleSpend, $totalCashback, [
                'policy_version_id' => $version->id,
                'policy_version_no' => (int) $version->version_no,
                'tier_id' => $tier?->id,
                'tier_name' => $tier?->name,
                'min_total_spend' => (float) $version->min_total_spend,
                'max_cashback_per_period' => $tier?->max_cashback_per_period === null
                    ? null
                    : (float) $tier->max_cashback_per_period,
                'rounding_mode' => (string) $version->rounding_mode,
                'application_mode' => 'retroactive',
                'transaction_count' => count($lines),
                'eligible_transaction_count' => count(array_filter(
                    $results,
                    fn (CashbackResult $r): bool => $r->isEligible
                )),
                'statement_date_basis' => $userCard->statement_date_basis,
            ]);

            return ['period' => $period->refresh(), 'results' => $results, 'skipped' => false];
        });
    }

    /**
     * Tính lại toàn bộ kỳ `open` của thẻ.
     *
     * Dùng sau khi: thêm/xoá giao dịch, sửa category, đổi policy, đổi ngày ghi
     * nhận. Kỳ đã finalize bị bỏ qua.
     *
     * @return array<int, StatementPeriod>
     */
    public function recalculateOpenPeriods(UserCard $userCard): array
    {
        $periods = [];

        foreach ($userCard->statementPeriods()->open()->orderBy('period_end')->get() as $period) {
            $this->calculatePeriod($userCard, $period);
            $periods[] = $period->refresh();
        }

        return $periods;
    }

    /**
     * Tính lại một giao dịch vừa nhập, kèm việc đảm bảo nó đã gắn vào một kỳ.
     *
     * Chặn giao dịch của thẻ khác: nếu không, một giao dịch thuộc thẻ B có thể bị
     * ghi cashback vào kỳ của thẻ A và làm sai tổng của thẻ A.
     */
    public function calculateTransaction(UserCard $userCard, Transaction $transaction): Transaction
    {
        if ((int) $transaction->user_card_id !== (int) $userCard->id) {
            throw new \InvalidArgumentException('Giao dịch không thuộc thẻ tín dụng này.');
        }

        if ($transaction->statement_period_id === null) {
            $period = app(StatementPeriodService::class)->resolveForTransaction($userCard, $transaction);
            $transaction->forceFill(['statement_period_id' => $period->id])->save();
        } else {
            $period = $transaction->statementPeriod;
        }

        if ($period !== null) {
            $this->calculatePeriod($userCard, $period);
        }

        return $transaction->refresh();
    }

    /**
     * @param  Collection<int, Transaction>  $transactions
     * @param  array<int, array<string, mixed>>  $rules
     * @param  array<int, CashbackResult>  $results
     */
    private function persistResults(
        UserCard $userCard,
        Collection $transactions,
        array $results,
        PolicyVersion $version,
        ?int $tierId,
        array $rules,
    ): void {
        $byId = $transactions->keyBy('id');
        $ruleById = collect($rules)->keyBy('id');
        $templateId = $version->template_id === null ? null : (int) $version->template_id;

        foreach ($results as $result) {
            /** @var Transaction|null $transaction */
            $transaction = $byId->get($result->transactionId);

            if ($transaction === null) {
                continue;
            }

            $rule = $result->ruleId !== null ? $ruleById->get($result->ruleId) : null;

            // Ghi lại MCC đã làm giao dịch bị hạ về mức cơ bản — để màn hình lịch sử
            // giải thích "vì sao cashback thấp hơn dự kiến" (`Transaction::mccWarning()`).
            $meta = $result->meta;
            if (self::usesLegacyMccRule($transaction)
                && $this->mcc->verdict($templateId, $transaction->mcc) === MccEligibilityService::OUTSIDE) {
                $meta['mcc'] = ['code' => $transaction->mcc, 'verdict' => MccEligibilityService::OUTSIDE];
            }

            $transaction->forceFill([
                'policy_version_id' => $version->id,
                // Bậc dùng để ĐÁNH GIÁ kỳ này (kể cả giao dịch không cashback) —
                // giữ lại để sau này giải thích "vì sao rate là X".
                'policy_tier_id' => $tierId,
                'policy_tier_category_id' => $rule !== null ? (int) $rule['id'] : null,
                'cashback_percent_snapshot' => $result->cashbackPercent,
                'cashback_amount_snapshot' => $result->cashbackAmount,
                'is_eligible' => $result->isEligible,
                'ineligible_reason' => $result->ineligibleReason,
                'calc_basis' => $transaction->basisDate($userCard->statement_date_basis)->toDateString(),
                'calc_meta' => $meta === [] ? null : $meta,
                'calculated_at' => $result->isEligible ? now() : null,
            ])->save();
        }
    }

    /**
     * Ghi toàn bộ giao dịch của kỳ ở trạng thái "không cashback" với một lý do.
     *
     * @param  Collection<int, Transaction>  $transactions
     * @return array<int, CashbackResult>
     */
    private function writeAllIneligible(
        UserCard $userCard,
        Collection $transactions,
        string $reason,
        ?PolicyVersion $version,
        ?int $tierId,
    ): array {
        $results = [];

        foreach ($transactions as $transaction) {
            $transaction->forceFill([
                'policy_version_id' => $version?->id,
                'policy_tier_id' => $tierId,
                'policy_tier_category_id' => null,
                'cashback_percent_snapshot' => null,
                'cashback_amount_snapshot' => '0.00',
                'is_eligible' => false,
                'ineligible_reason' => $reason,
                'calc_basis' => $transaction->basisDate($userCard->statement_date_basis)->toDateString(),
                'calc_meta' => null,
                'calculated_at' => null,
            ])->save();

            $results[] = new CashbackResult(
                transactionId: (int) $transaction->id,
                isEligible: false,
                cashbackAmount: '0.00',
                ineligibleReason: $reason,
            );
        }

        return $results;
    }

    /**
     * Giao dịch của kỳ, CHƯA xoá mềm, thứ tự tất định.
     *
     * @return Collection<int, Transaction>
     */
    private function transactionsOf(StatementPeriod $period): Collection
    {
        return Transaction::query()
            ->where('statement_period_id', $period->id)
            ->chronological()
            ->get();
    }

    /**
     * Engine tính theo DANH MỤC của giao dịch. MCC đã được quy về danh mục lúc lưu
     * (`MccCategoryResolver`), còn ba danh mục đặc biệt tự gắn cờ trong TransactionLine.
     *
     * Ngoại lệ chuyển tiếp: giao dịch CŨ có MCC nhưng chưa đối chiếu theo bảng ánh xạ
     * (`mcc_resolution` NULL) vẫn theo cách cũ — hồ sơ MCC (`MccEligibilityService`):
     * MCC loại trừ ⇒ `mccExcluded`; MCC ngoài mọi nhóm ưu đãi ⇒ chỉ hưởng fallback —
     * để kết quả không đổi cho tới khi admin duyệt việc xử lý lại.
     *
     * @param  Collection<int, Transaction>  $transactions
     * @return array<int, TransactionLine>
     */
    private function toLines(Collection $transactions, ?PolicyVersion $version = null): array
    {
        $templateId = $version?->template_id === null ? null : (int) $version->template_id;

        return $transactions
            ->map(function (Transaction $t) use ($templateId): TransactionLine {
                $categoryId = $t->category_id === null ? null : (int) $t->category_id;
                $verdict = self::usesLegacyMccRule($t) ? $this->mcc->verdict($templateId, $t->mcc) : null;

                if ($verdict === MccEligibilityService::OUTSIDE && $categoryId !== null) {
                    $categoryId = TransactionLine::CATEGORY_OUTSIDE_MCC_GROUPS;
                }

                return new TransactionLine(
                    id: (int) $t->id,
                    transactionDate: $t->transaction_date->toDateString(),
                    categoryId: $categoryId,
                    amount: (string) $t->amount,
                    mccExcluded: $verdict === MccEligibilityService::EXCLUDED ? true : null,
                );
            })
            ->all();
    }

    /** Giao dịch cũ: có MCC nhưng chưa từng đối chiếu theo bảng ánh xạ MCC → danh mục. */
    public static function usesLegacyMccRule(Transaction $transaction): bool
    {
        return $transaction->mcc !== null && $transaction->mcc !== '' && $transaction->mcc_resolution === null;
    }

    /**
     * Tổng eligible spend của kỳ.
     *
     * Một giao dịch được tính vào tổng khi CÓ ÍT NHẤT một rule `is_enabled` trong
     * BẤT KỲ bậc nào của version, VÀ số tiền đạt `min_transaction_amount` của
     * rule đó.
     *
     * Cố tình xét rule của MỌI bậc chứ không chỉ bậc "đúng": bậc là kết quả của
     * tổng này. Nếu lấy rule theo bậc trước rồi mới cộng tổng thì thành vòng
     * lặp tổng → bậc → tổng, và kết quả sẽ phụ thuộc thứ tự xử lý.
     *
     * @param  array<int, TransactionLine>  $lines
     */
    private function sumEligibleSpend(array $lines, PolicyVersion $version): float
    {
        $allRules = $this->tiers->allEnabledRulesFor($version);

        // Rule danh mục cụ thể, theo category_id.
        $rulesByCategory = collect($allRules)
            ->filter(fn (array $rule): bool => $rule['category_id'] !== null)
            ->groupBy('category_id');

        // Rule COMBO, gom theo combo_id. Danh mục khớp combo khi nằm trong
        // `combo_category_ids` (membership đã hydrate sẵn ở `TierResolverService`).
        $rulesByCombo = collect($allRules)
            ->filter(fn (array $rule): bool => ($rule['combo_id'] ?? null) !== null)
            ->groupBy('combo_id');

        // Fallback "Các danh mục còn lại": danh mục không có rule cụ thể vẫn được
        // tính vào tổng nếu có fallback đang bật và giao dịch đạt mức sàn của nó.
        $fallbackRules = collect($allRules)
            ->filter(fn (array $rule): bool => ($rule['scope_type'] ?? PolicyTierCategory::SCOPE_CATEGORY) === PolicyTierCategory::SCOPE_OTHER)
            ->values();

        $total = 0.0;

        foreach ($lines as $line) {
            if ($line->categoryId === null || $line->mccExcluded) {
                continue;
            }

            // "Chi tiêu không hoàn tiền": không có rule nhưng vẫn là doanh số ⇒ luôn cộng.
            if ($line->noCashback) {
                $total += $line->amountAsFloat();

                continue;
            }

            // Đủ điều kiện nếu THẤT NHẤT MỘT rule khớp danh mục này đạt
            // `min_transaction_amount`. Đây là cùng ngữ nghĩa với
            // `CashbackCalculator::evaluate()`: danh mục chỉ cần thoả sàn nhỏ
            // nhất, chưa chọn mức % theo khoảng.
            //
            // Nhóm xét theo thứ tự CATEGORY > COMBO > FALLBACK, giống lúc
            // engine chọn rule thật, để một rule danh mục đạt sàn không bị một
            // rule combo/combo chặn bởi sàn cao hơn.
            $matched = $this->anyRuleMeetsFloor(
                $rulesByCategory->get($line->categoryId),
                $line->amountAsFloat()
            );

            if (! $matched) {
                $matched = $this->anyRuleMeetsFloor(
                    $this->comboRulesFor($rulesByCombo, (int) $line->categoryId),
                    $line->amountAsFloat()
                );
            }

            if (! $matched) {
                $matched = $this->anyRuleMeetsFloor($fallbackRules, $line->amountAsFloat());
            }

            if ($matched) {
                $total += $line->amountAsFloat();
            }
        }

        return $total;
    }

    /**
     * Rule combo mà danh mục này là thành viên.
     *
     * `sumEligibleSpend` chỉ cần biết "có rule nào đạt min_transaction_amount
     * không", KHÔNG cần chọn đúng mức % theo khoảng — việc đó thuộc
     * `CashbackCalculator`. Nên ở đây chỉ gom mọi rule combo chứa danh mục.
     *
     * @param  Collection<int|string, Collection<int, array<string, mixed>>>  $rulesByCombo
     * @return Collection<int, array<string, mixed>>
     */
    private function comboRulesFor($rulesByCombo, int $categoryId)
    {
        return $rulesByCombo
            ->filter(function ($comboRules) use ($categoryId): bool {
                return $comboRules->contains(
                    fn (array $rule): bool => in_array(
                        $categoryId,
                        array_map('intval', (array) ($rule['combo_category_ids'] ?? [])),
                        true
                    )
                );
            })
            ->flatMap(fn ($comboRules) => $comboRules)
            ->values();
    }

    /**
     * Có rule nào trong nhóm đạt `min_transaction_amount` không?
     *
     * Rule không đặt `min_transaction_amount` ⇒ sàn 0 ⇒ luôn đạt, giống hành vi
     * của `CashbackCalculator::minFloor()`.
     *
     * @param  Collection<int, array<string, mixed>>|null  $rules
     */
    private function anyRuleMeetsFloor($rules, float $amount): bool
    {
        foreach ($rules ?? collect() as $rule) {
            $min = $rule['min_transaction_amount'] ?? null;

            if ($min === null || $amount >= (float) $min) {
                return true;
            }
        }

        return false;
    }

    private function writePeriodTotals(
        StatementPeriod $period,
        float $totalEligibleSpend,
        float $totalCashback,
        array $meta,
    ): void {
        $effectiveRate = $totalEligibleSpend > 0
            ? round($totalCashback / $totalEligibleSpend * 100, 3)
            : 0.0;

        $period->forceFill([
            'total_eligible_spend' => number_format($totalEligibleSpend, 2, '.', ''),
            'total_cashback' => number_format($totalCashback, 2, '.', ''),
            'effective_cashback_rate' => number_format($effectiveRate, 3, '.', ''),
            'calculation_meta' => $meta,
        ])->save();
    }
}
