<?php

namespace App\Services\CreditCard;

use App\Models\CreditCard\Category;
use App\Models\CreditCard\MccCode;
use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\PolicyTier;
use App\Models\CreditCard\PolicyVersion;
use App\Models\CreditCard\SpendQualification;
use App\Models\CreditCard\SpendQualificationCondition;
use App\Models\CreditCard\Transaction;
use App\Models\CreditCard\UserCard;
use App\Support\CreditCard\Decimal;
use Carbon\CarbonImmutable;

/**
 * CardRecommendationService — "Lựa chọn thẻ": gợi ý thẻ hoàn tiền tốt nhất cho
 * MỘT nhu cầu chi tiêu (số tiền + danh mục) mà người dùng nhập.
 *
 * ---------------------------------------------------------------------------
 * CHỈ ĐỌC — KHÔNG GHI DB, KHÔNG SINH KỲ SAO KÊ
 * ---------------------------------------------------------------------------
 * Mọi bước đều là mô phỏng (what-if): không tạo `statement_periods`, không ghi
 * snapshot giao dịch, không `attachPolicyToPeriod` (hàm đó GHI `policy_id` vào
 * kỳ). Policy version của thẻ được resolve qua `PolicyEngineService::resolveFor`
 * — đúng đường đọc read-only mà engine dùng.
 *
 * ---------------------------------------------------------------------------
 * HAI NHÓM KẾT QUẢ
 * ---------------------------------------------------------------------------
 *   - "Thẻ của tôi": các thẻ đang dùng của user. Gom giao dịch THỰC TẾ của KỲ
 *     SAO KÊ HIỆN TẠI (mỗi thẻ một kỳ theo anchor), thêm MỘT giao dịch GIẢ ĐỊNH
 *     (số tiền + danh mục vừa nhập) rồi chạy lại ĐÚNG hàm của engine. Vì engine
 *     là retroactive (bậc phụ thuộc TỔNG chi tiêu cả kỳ), giao dịch giả định
 *     được tính vào tổng — nên kết quả là "nếu thêm giao dịch này, kỳ này được
 *     bao nhiêu cho chính giao dịch đó".
 *   - "Thẻ trên thị trường": các template hệ thống đang bật, chỉ xét giao dịch
 *     giả định đơn lẻ trên blueprint MẶC ĐỊNH (cùng nguồn với luồng "thêm thẻ");
 *     trả về MỌI bậc có tỷ lệ dương cho danh mục (không gộp), loại bỏ thẻ không
 *     hoàn tiền cho nhu cầu này. Độc lập hoàn toàn với quota/quá khứ của user.
 *
 * ---------------------------------------------------------------------------
 * GIAO DỊCH GIẢ ĐỊNH XẾP CUỐI ĐỂ NGỮ NGHĨA "THÊM GIAO DỊCH" ĐÚNG
 * ---------------------------------------------------------------------------
 * Engine phân bổ cap theo thứ tự cố định `transaction_date ASC, id ASC`. Giao
 * dịch giả định đặt ở NGÀY CUỐI KỲ (`period_end`) và id rất lớn (base cố định +
 * card/template id) nên luôn xếp CUỐI — nó tiêu thụ phần cap CÒN LẠI, đúng câu
 * hỏi "thêm giao dịch này thì được thêm bao nhiêu". Nếu xếp giữa, cap sẽ bị
 * chia lại và kết quả không còn là "phần tăng thêm".
 *
 * ---------------------------------------------------------------------------
 * TÁI SỬ DỤNG ENGINE, KHÔNG VIẾT LẠI LUẬT
 * ---------------------------------------------------------------------------
 * Tổng eligible spend của kỳ (đầu vào để resolve bậc) lấy bằng cách chạy
 * `CashbackCalculator` với `allEnabledRulesFor()` + `minTotalSpend = 0` rồi đọc
 * `meta.total_eligible_spend` — cùng ngữ nghĩa với `sumEligibleSpend()` (private)
 * của `CashbackRecordService`, nhưng không sao chép luật. Không nơi nào trong
 * lớp này tự nhân rate hay tự chọn rule.
 *
 * "Điều kiện hoàn tiền đặc biệt" (gate cả kỳ) được đo qua
 * `SpendQualificationService::summaryForPeriod()` trên CHÍNH tập dòng đã gồm
 * giao dịch giả định, nhưng KHÔNG chặn gợi ý (user chốt 30/11/2026): gợi ý luôn giả
 * sử mọi điều kiện đã đạt, phần còn thiếu chỉ hiện ở lưu ý `qualification_notice`.
 * Thị trường cũng không áp gate (chỉ nêu lưu ý).
 */
class CardRecommendationService
{
    /**
     * Base id cho giao dịch giả định — lớn hơn mọi id tự tăng của
     * `credit_card_transactions`, nên luôn xếp cuối khi cùng ngày.
     */
    private const HYPOTHETICAL_ID_BASE = 900_000_000_000;

    private const MARKET_HYPOTHETICAL_ID_BASE = 800_000_000_000;

    /**
     * Ngưỡng tỷ lệ hoàn tiền tối thiểu để một BẬC được hiển thị trong gợi ý.
     *
     * Áp cho CẢ "Thẻ của tôi" lẫn "Thẻ trên thị trường": bậc có tỷ lệ thực tế
     * đúng danh mục đang chọn < ngưỡng này bị loại khỏi danh sách; thẻ không còn
     * bậc nào đạt ngưỡng thì không hiển thị. Đây thuần là quy tắc LỌC gợi ý trên
     * giao diện — KHÔNG sửa chính sách/cashback đã lưu. Bậc đúng bằng ngưỡng được
     * GIỮ LẠI.
     *
     * NGOẠI LỆ DUY NHẤT — "Thẻ của tôi" khi cả nhóm KHÔNG còn bậc nào > ngưỡng:
     * chuyển sang chế độ "tối ưu mốc chi tiêu" và KHÔNG lọc theo ngưỡng (vẫn bỏ
     * bậc 0%). Xem {@see self::myCards()}. "Thẻ trên thị trường" KHÔNG bao giờ áp
     * ngoại lệ này.
     */
    private const MIN_DISPLAY_PERCENT = 2.0;

    public function __construct(
        private readonly StatementPeriodService $periods,
        private readonly PolicyEngineService $engine,
        private readonly TierResolverService $tiers,
        private readonly CashbackCalculator $calculator,
        private readonly SpendQualificationService $qualifications,
        private readonly MccCategoryResolver $mcc,
        private readonly SpendCategoryTreatment $treatment,
        private readonly PolicyChoiceService $choices,
    ) {}

    /** MCC thuộc danh mục không hoàn tiền / không tính doanh số của thẻ. */
    public const MCC_EXCLUDED = 'excluded';

    /** MCC ngoài các danh mục hoàn tiền của thẻ ⇒ "Chi tiêu khác" (mức danh mục còn lại). */
    public const MCC_OUTSIDE = 'outside';

    /**
     * Đề xuất cho một nhu cầu chi tiêu.
     *
     * @param  string  $amount  số tiền VND (đã qua validate > 0 ở controller)
     * @return array{
     *     scenario: array{amount: string, category_id: int, category_name: string|null},
     *     my_cards: array<int, array<string, mixed>>,
     *     market_cards: array<int, array<string, mixed>>
     * }
     */
    public function recommend(int $userId, string $amount, int $categoryId, bool $splittable = false, ?string $mcc = null, bool $includeAnnualFee = false): array
    {
        $amount = Decimal::money($amount);

        $categoryName = $categoryId === TransactionLine::CATEGORY_OUTSIDE_MCC_GROUPS
            ? 'Chưa gán danh mục (tính mức cơ bản)'
            : Category::query()->whereKey($categoryId)->value('name');

        // Nạp sẵn bậc/rule/cap của mọi policy (4 query) thay vì vài trăm query theo từng policy.
        return TierReadCache::using(function () use ($userId, $amount, $categoryId, $categoryName, $splittable, $mcc, $includeAnnualFee): array {
            $splitPlan = null;
            $myCards = $this->myCards($userId, $amount, $categoryId, $splittable, $splitPlan, $mcc);
            $marketCards = $this->marketCards($amount, $categoryId, $mcc);

            if ($includeAnnualFee) {
                [$myCards, $marketCards] = $this->withAnnualFees($myCards, $marketCards, $amount);
            }

            return [
                'scenario' => [
                    'amount' => $amount,
                    'category_id' => $categoryId,
                    'category_name' => $categoryName,
                    'splittable' => $splittable,
                    'mcc' => $mcc,
                    'mcc_description' => $mcc === null ? null : MccCode::query()->forCode($mcc)->value('description_vi'),
                ],
                'my_cards' => $myCards,
                'split_plan' => $splitPlan,
                'market_cards' => $marketCards,
                'include_annual_fee' => $includeAnnualFee,
            ];
        });
    }

    /**
     * Tuỳ chọn "Tính phí thường niên" (mọi user): gắn `annual_fee` (phí quy về
     * tháng, coi khoản chi đang hỏi là chi tiêu tháng của thẻ) + `net_cashback`
     * (= hoàn − phí tháng) cho từng dòng, rồi xếp lại theo hoàn RÒNG. Thẻ của tôi
     * vẫn ưu tiên thẻ hợp lệ trước. Không đổi số hoàn tiền.
     *
     * @param  array<int, array<string, mixed>>  $myCards
     * @param  array<int, array<string, mixed>>  $marketCards
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>}
     */
    private function withAnnualFees(array $myCards, array $marketCards, string $amount): array
    {
        $fees = app(MonthlyAnnualFeeService::class);

        $templateByCard = [];

        if ($myCards !== []) {
            $cards = UserCard::query()
                ->whereKey(array_column($myCards, 'card_id'))
                ->with('currentPolicy:id,template_id')
                ->get(['id', 'current_policy_id']);

            foreach ($cards as $card) {
                $templateId = $card->currentPolicy?->template_id;
                $templateByCard[(int) $card->id] = $templateId === null ? null : (int) $templateId;
            }
        }

        $cardFees = $fees->forCards($templateByCard);
        $templateFees = $fees->forTemplates(array_column($marketCards, 'template_id'));

        $attach = function (array $row, ?array $info) use ($amount): array {
            $row['annual_fee'] = MonthlyAnnualFeeService::monthly($info, $amount);
            $row['net_cashback'] = Decimal::subtract((string) $row['cashback'], $row['annual_fee']['monthly_fee']);

            return $row;
        };

        foreach ($myCards as $i => $row) {
            $myCards[$i] = $attach($row, $cardFees[(int) $row['card_id']] ?? null);
        }

        foreach ($marketCards as $i => $row) {
            $marketCards[$i] = $attach($row, $templateFees[(int) $row['template_id']] ?? null);
        }

        usort($myCards, fn (array $a, array $b): int => [(int) $b['eligible'], (float) $b['net_cashback'], $a['card_name']]
            <=> [(int) $a['eligible'], (float) $a['net_cashback'], $b['card_name']]);

        usort($marketCards, fn (array $a, array $b): int => [(float) $b['net_cashback'], $b['max_rate'], $a['name']]
            <=> [(float) $a['net_cashback'], $a['max_rate'], $b['name']]);

        return [$myCards, $marketCards];
    }

    /**
     * "Thẻ của tôi" — chọn chế độ hiển thị theo TỶ LỆ HỢP LỆ CAO NHẤT của cả nhóm
     * cho danh mục đang chọn, quyết định TRƯỚC khi lọc theo ngưỡng:
     *
     *  - CHẾ ĐỘ THƯỜNG (có ít nhất một bậc hợp lệ > {@see self::MIN_DISPLAY_PERCENT}):
     *    chỉ hiển thị bậc đạt ngưỡng; thẻ không còn bậc nào đạt ngưỡng bị ẩn. Tiền
     *    hoàn top-level vẫn là THỰC tế theo quota + bậc đang áp dụng.
     *
     *  - CHẾ ĐỘ TỐI ƯU MỐC CHI TIÊU (mọi bậc hợp lệ ≤ ngưỡng): KHÔNG lọc theo
     *    ngưỡng — hiển thị mọi thẻ có chính sách phù hợp danh mục (kể cả tỷ lệ
     *    thấp). Xếp hạng ưu tiên thẻ mà khoản chi giả định được TÍNH vào mốc và giúp
     *    tiến gần bậc kế tiếp (`needs_spend`), nhưng CHỈ khi khoản chi thực sự hợp lệ
     *    và thẻ chưa hết hạn mức; nếu không, sắp theo tiền hoàn → tỷ lệ → tên.
     *
     * Giao dịch giả định chỉ là what-if: KHÔNG được cộng vào chi tiêu thực đã tích
     * luỹ (xem {@see self::spendGoal()}).
     *
     * Khi `$splittable` bật, `$splitPlan` (out) nhận phương án CHIA NHỎ khoản chi cho
     * nhiều thẻ đang có — xem {@see self::buildSplitPlan()}. Ngược lại giữ `null`.
     *
     * @param  array<string, mixed>|null  $splitPlan  (out)
     * @return array<int, array<string, mixed>>
     */
    private function myCards(int $userId, string $amount, int $categoryId, bool $splittable = false, ?array &$splitPlan = null, ?string $mcc = null): array
    {
        $today = CarbonImmutable::now();

        $cards = UserCard::query()
            ->ownedBy($userId)
            ->where('status', UserCard::STATUS_ACTIVE)
            ->whereNull('closed_at')
            ->with(['bank', 'currentPolicy.template'])
            ->ordered()
            ->get();

        if ($cards->isEmpty()) {
            return [];
        }

        // Mỗi thẻ một bộ ranh giới kỳ hiện tại (derive theo anchor của thẻ).
        $boundsByCard = [];

        foreach ($cards as $card) {
            // Theo chu kỳ hoàn tiền của chính sách (tháng dương lịch nếu admin đặt).
            $boundsByCard[(int) $card->id] = $this->periods->cashbackBoundaries($card, $today);
        }

        $linesByCard = $this->transactionLinesByCard($boundsByCard);

        $rows = [];
        // Ngữ cảnh từng thẻ (đối tượng thẻ + giao dịch thật + ngày cuối kỳ) để dùng
        // lại khi đánh giá từng PHẦN của khoản chi chia nhỏ.
        $contexts = [];

        foreach ($cards as $card) {
            $cardId = (int) $card->id;
            [$start, $end] = $boundsByCard[$cardId];

            $realLines = $linesByCard[$cardId] ?? [];
            $contexts[$cardId] = [$card, $realLines, $end];

            // KHÔNG lọc ngưỡng ở bước này: cần toàn bộ bậc hợp lệ (tỷ lệ > 0) để
            // quyết định chế độ hiển thị chung cho cả nhóm (xem bên dưới).
            $row = [
                'card_id' => $cardId,
                'card_name' => (string) $card->name,
                'bank_name' => $card->bank?->name,
                'period_start' => $start->toDateString(),
                'period_end' => $end->toDateString(),
            ] + $this->evaluateCardForAmount($card, $realLines, $end, $amount, $categoryId, $mcc);

            $row['needs_spend'] = $this->needsSpend($row);

            $rows[] = $row;
        }

        // Tỷ lệ hợp lệ cao nhất của cả nhóm — dùng `max_rate` (bậc cao nhất, KHÔNG
        // lọc ngưỡng) để quyết định chế độ. Chỉ khi KHÔNG còn bậc nào VƯỢT ngưỡng
        // mới bật "chế độ tối ưu mốc chi tiêu".
        $maxRate = 0.0;

        foreach ($rows as $row) {
            $maxRate = max($maxRate, (float) ($row['max_rate'] ?? 0.0));
        }

        $lowRateRegime = $maxRate <= self::MIN_DISPLAY_PERCENT;

        // Áp ngưỡng hiển thị theo chế độ; thẻ không còn bậc nào phù hợp bị ẩn.
        $visible = [];

        foreach ($rows as $row) {
            $tiers = $row['tiers'];

            if (! $lowRateRegime) {
                $tiers = array_values(array_filter(
                    $tiers,
                    fn (array $tier): bool => $tier['cashback_percent'] !== null
                        && (float) $tier['cashback_percent'] >= self::MIN_DISPLAY_PERCENT,
                ));
            }

            // Thẻ loại trừ MCC đang chọn vẫn hiện (kèm lý do) để người dùng biết vì sao không nên quẹt.
            if ($tiers === [] && ($row['mcc_verdict'] ?? null) !== self::MCC_EXCLUDED) {
                continue;
            }

            $row['tiers'] = $tiers;
            $row['visible'] = true;
            $row['low_rate_regime'] = $lowRateRegime;
            $row['max_rate'] = $this->maxRateOf($tiers);
            $row['max_cashback'] = $this->maxCashbackOf($tiers);

            $visible[] = $row;
        }

        $rows = $visible;

        usort($rows, function (array $a, array $b) use ($lowRateRegime): int {
            if (! $lowRateRegime) {
                return [(float) $b['cashback'], (float) $b['rate'], $a['card_name']]
                    <=> [(float) $a['cashback'], (float) $a['rate'], $b['card_name']];
            }

            return [
                (int) $b['eligible'],
                (int) $b['needs_spend'],
                (float) $b['cashback'],
                (float) $b['rate'],
                $a['card_name'],
            ] <=> [
                (int) $a['eligible'],
                (int) $a['needs_spend'],
                (float) $a['cashback'],
                (float) $a['rate'],
                $b['card_name'],
            ];
        });

        if ($splittable) {
            $splitPlan = $this->buildSplitPlan($rows, $contexts, $amount, $categoryId, $mcc);
        }

        return $rows;
    }

    /**
     * Đánh giá MỘT thẻ cho một khoản chi giả định `$amount` (đặt cuối kỳ, xếp sau
     * giao dịch thật). Dùng chung cho gợi ý nguyên khoản và từng phần chia nhỏ.
     *
     * @param  array<int, TransactionLine>  $realLines
     * @return array<string, mixed>
     */
    private function evaluateCardForAmount(
        UserCard $card,
        array $realLines,
        CarbonImmutable $end,
        string $amount,
        int $categoryId,
        ?string $mcc = null,
    ): array {
        // Cùng cách lưu giao dịch thật: thẻ đã chỉnh chính sách ⇒ không áp bảng ánh xạ.
        $templateId = $this->mcc->templateIdFor($card);
        [$hypoLine, $verdict] = $this->hypotheticalLine(
            self::HYPOTHETICAL_ID_BASE + (int) $card->id,
            $end->toDateString(),
            $categoryId,
            $amount,
            $templateId === null ? null : (int) $templateId,
            $mcc,
        );
        $lines = $realLines;
        $lines[] = $hypoLine;

        return ['mcc_verdict' => $verdict] + $this->evaluateCard($card, $realLines, $lines, $hypoLine, $end, $amount);
    }

    /**
     * Giao dịch giả định của nhu cầu. Có MCC ⇒ quy về danh mục theo bảng ánh xạ của
     * chính sách thẻ, GIỐNG lúc lưu giao dịch thật (`MccCategoryResolver`); danh mục
     * loại trừ tự gắn cờ trong TransactionLine.
     *
     * Khi chọn theo MCC, danh mục `$categoryId` là danh mục MẶC ĐỊNH của MCC (hệ thống
     * suy ra, không phải user chọn) ⇒ đối chiếu như giao dịch CHƯA chọn danh mục: MCC
     * ngoài bảng ánh xạ của thẻ ⇒ "Chi tiêu khác" (đúng cách ngân hàng tính). Thẻ
     * chưa có bảng ánh xạ ⇒ giữ danh mục mặc định.
     *
     * Verdict trả cho giao diện: `excluded` (MCC thuộc danh mục không hoàn / không tính
     * doanh số), `outside` (MCC ngoài các danh mục hoàn tiền của thẻ), null.
     *
     * @return array{0: TransactionLine, 1: string|null} [dòng, verdict MCC]
     */
    private function hypotheticalLine(int $id, string $date, int $categoryId, string $amount, ?int $templateId, ?string $mcc): array
    {
        $verdict = null;

        if ($mcc !== null) {
            $resolved = $this->mcc->resolve($templateId, $mcc, null);
            $categoryId = (int) ($resolved['category_id'] ?? $categoryId);

            if ($this->treatment->isNoSpend($categoryId) || $this->treatment->isNoCashback($categoryId)) {
                $verdict = self::MCC_EXCLUDED;
            } elseif ($resolved['status'] === MccCategoryResolver::OTHER) {
                $verdict = self::MCC_OUTSIDE;
            }
        }

        return [
            new TransactionLine(
                id: $id,
                transactionDate: $date,
                categoryId: $categoryId,
                amount: $amount,
            ),
            $verdict,
        ];
    }

    /**
     * Phương án CHIA NHỎ một khoản chi (cùng một danh mục) cho nhiều thẻ đang có.
     *
     * Thuật toán (bài toán "cái túi phân số", đúng khi mỗi thẻ có trần hoàn tiền):
     *  1. Mỗi thẻ đủ điều kiện, hoàn > 0 và chưa hết hạn mức có "mức chi tối đa để
     *     hưởng đủ tỷ lệ" (`max_spend.amount`; null = không giới hạn).
     *  2. Xếp thẻ theo tỷ lệ hoàn khi chi đúng mức đó (cao trước) rồi rót lần lượt:
     *     thẻ tốt nhất nhận tới mức tối đa của nó, phần còn lại sang thẻ kế tiếp.
     *  3. MỖI PHẦN được đánh giá lại bằng chính engine (bậc, cap, mốc chi tiêu) — số
     *     hoàn của phương án là tổng các kết quả engine, KHÔNG tự nhân tỷ lệ.
     *  4. Chỉ khuyên chia khi tổng hoàn CAO HƠN thẻ đơn tốt nhất cho cả khoản.
     *
     * Chỉ mô phỏng (what-if), không ghi gì.
     *
     * @param  array<int, array<string, mixed>>  $rows  thẻ của tôi (đã lọc, đã sắp)
     * @param  array<int, array{0: UserCard, 1: array<int, TransactionLine>, 2: CarbonImmutable}>  $contexts
     * @return array<string, mixed>
     */
    private function buildSplitPlan(array $rows, array $contexts, string $amount, int $categoryId, ?string $mcc = null): array
    {
        $total = (int) $amount;
        $bestSingle = null;
        $candidates = [];

        foreach ($rows as $row) {
            if (($row['eligible'] ?? false) !== true
                || $row['cashback_percent'] === null
                || (float) $row['cashback_percent'] <= 0.0
                || ($row['max_spend']['reason'] ?? null) === 'quota_exhausted') {
                continue;
            }

            if ($bestSingle === null || Decimal::compare((string) $row['cashback'], (string) $bestSingle['cashback']) > 0) {
                $bestSingle = $row;
            }

            $ceiling = $row['max_spend']['amount'] ?? null;
            // Làm tròn XUỐNG nghìn đồng để các phần chia dễ nhớ, dễ quẹt.
            $cap = $ceiling === null ? $total : min($total, intdiv((int) $ceiling, 1000) * 1000);

            if ($cap <= 0) {
                continue;
            }

            [$card, $realLines, $end] = $contexts[(int) $row['card_id']];
            $probe = $this->evaluateCardForAmount($card, $realLines, $end, Decimal::money((string) $cap), $categoryId, $mcc);

            $candidates[] = [
                'row' => $row,
                'cap' => $cap,
                'rate' => (float) ($probe['rate'] ?? 0.0),
            ];
        }

        $base = [
            'worthwhile' => false,
            'parts' => [],
            'total_cashback' => '0.00',
            'best_single_card_name' => $bestSingle['card_name'] ?? null,
            'best_single_cashback' => $bestSingle['cashback'] ?? '0.00',
            'gain' => '0.00',
            'leftover' => '0.00',
            'message' => 'Không có thẻ nào của bạn hoàn tiền cho khoản này nên chưa thể chia.',
        ];

        if ($candidates === []) {
            return $base;
        }

        usort($candidates, fn (array $a, array $b): int => [$b['rate'], $a['row']['card_name']]
            <=> [$a['rate'], $b['row']['card_name']]);

        $remaining = $total;
        $parts = [];
        $totalCashback = '0.00';

        foreach ($candidates as $candidate) {
            if ($remaining <= 0) {
                break;
            }

            $portion = min($remaining, $candidate['cap']);
            $cardId = (int) $candidate['row']['card_id'];
            [$card, $realLines, $end] = $contexts[$cardId];

            $result = $this->evaluateCardForAmount($card, $realLines, $end, Decimal::money((string) $portion), $categoryId, $mcc);

            // Phần không sinh hoàn (ví dụ chưa đạt mức chi tối thiểu) thì không nhận.
            if (! Decimal::isPositive((string) $result['cashback'])) {
                continue;
            }

            $parts[] = [
                'card_id' => $cardId,
                'card_name' => $candidate['row']['card_name'],
                'bank_name' => $candidate['row']['bank_name'],
                'tier_label' => $result['tier_label'],
                'amount' => Decimal::money((string) $portion),
                'cashback' => $result['cashback'],
                'rate' => $result['rate'],
                'qualification_notice' => $result['qualification_notice'] ?? null,
            ];
            $totalCashback = Decimal::add($totalCashback, (string) $result['cashback']);
            $remaining -= $portion;
        }

        $gain = Decimal::subtract($totalCashback, (string) $base['best_single_cashback']);
        $base['leftover'] = Decimal::money((string) $remaining);

        // Chỉ khuyên chia khi dùng từ 2 thẻ trở lên VÀ tổng hoàn thật sự cao hơn.
        if (count($parts) < 2 || ! Decimal::isPositive($gain)) {
            $base['message'] = 'Không cần chia nhỏ: dùng nguyên khoản cho '.($base['best_single_card_name'] ?? 'thẻ tốt nhất')
                .' đã cho hoàn tiền cao nhất.';

            return $base;
        }

        return array_merge($base, [
            'worthwhile' => true,
            'parts' => $parts,
            'total_cashback' => $totalCashback,
            'gain' => $gain,
            'message' => 'Chia khoản chi cho '.count($parts).' thẻ để hoàn nhiều hơn '.$this->vnd($gain).' so với dùng một thẻ.',
        ]);
    }

    /**
     * "Thẻ trên thị trường" — template hệ thống đang bật, CHỈ hiện nơi có ít nhất
     * một bậc đạt ngưỡng hiển thị ({@see self::MIN_DISPLAY_PERCENT}) cho nhu cầu này.
     *
     * ---------------------------------------------------------------------------
     * ĐỘC LẬP VỚI QUOTA CỦA NGƯỜI DÙNG
     * ---------------------------------------------------------------------------
     * Mỗi thẻ thị trường là một TÌNH HUỐNG GIẢ ĐỊNH: chỉ có MỘT giao dịch giả
     * định, không kèm giao dịch thật nào, nên cap danh mục/kỳ luôn ở trạng thái
     * đầy — đó là giới hạn THEO CHÍNH SÁCH, KHÁC hoàn toàn quota thực còn lại của
     * thẻ người dùng. Vì vậy đây là nơi DUY NHẤT không đọc `max_spend`/quota user.
     *
     * ---------------------------------------------------------------------------
     * LIỆT KÊ ĐỦ CÁC BẬC, KHÔNG GỘP
     * ---------------------------------------------------------------------------
     * Mỗi thẻ trả kèm mảng `tiers` — MỌI bậc đạt ngưỡng hiển thị cho danh mục này,
     * gồm tên bậc, điều kiện chi tiêu, tỷ lệ, tiền hoàn TIỀM NĂNG, hạn mức chính
     * sách, trạng thái (`applied`/`not_met`/`passed`/`unknown`) và số tiền còn thiếu.
     * Bậc đang ÁP DỤNG với số tiền đang xét được đánh dấu `applies = true`; bậc chưa
     * đạt vẫn hiển thị kèm điều kiện còn thiếu, KHÔNG bị nâng thành "đang áp dụng".
     * Các trường top-level (`cashback`, `rate`, `tier_*`) phản ánh BẬC TIỀM NĂNG cao
     * nhất (`max_rate`/`max_cashback`) để xếp hạng; `applies`/`status` cho biết bậc
     * đó đang áp dụng hay chỉ là tiềm năng.
     *
     * @return array<int, array<string, mixed>>
     */
    private function marketCards(string $amount, int $categoryId, ?string $mcc = null): array
    {
        $templates = PolicyTemplate::query()
            ->system()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        if ($templates->isEmpty()) {
            return [];
        }

        $rows = [];

        foreach ($templates as $template) {
            // Nguồn thị trường = blueprint MẶC ĐỊNH (bản phát hành cho user mới),
            // CÙNG nguồn mà luồng "thêm thẻ" dùng để clone
            // (`PolicyCloneService::attachTemplateToCard`). KHÔNG dùng
            // `currentBlueprint()` — template có thể đã đánh dấu bản mặc định là
            // version đã bị thay thế (superseded) mà vẫn hợp lệ để cấp cho user
            // mới; lọc theo `status = active` sẽ âm thầm loại thẻ khỏi thị trường.
            $version = $template->defaultBlueprint();

            if ($version === null) {
                continue;
            }

            $row = $this->marketRow($template, $version, $amount, $categoryId, $mcc);

            if ($row !== null) {
                $rows[] = $row;
            }
        }

        // Sắp xếp thị trường theo TIỀM NĂNG CHÍNH SÁCH (không phải bậc đang áp dụng):
        //   1) tỷ lệ cao nhất trong MỌI bậc đạt ngưỡng giảm dần;
        //   2) tiền hoàn tiềm năng cao nhất giảm dần;
        //   3) tên tăng dần.
        usort($rows, function (array $a, array $b): int {
            return [$b['max_rate'], (float) $b['max_cashback'], $a['name']]
                <=> [$a['max_rate'], (float) $a['max_cashback'], $b['name']];
        });

        return $rows;
    }

    /**
     * Một thẻ thị trường: liệt kê MỌI bậc ĐẠT NGƯỠNG hiển thị cho danh mục, đánh
     * dấu bậc đang áp dụng vs bậc tiềm năng, rồi trả về bậc TIỀM NĂNG TỐT NHẤT
     * (tỷ lệ cao nhất) ở các trường top-level để xếp hạng/đại diện.
     *
     * @return array<string, mixed>|null null khi thẻ không còn bậc đạt ngưỡng
     */
    private function marketRow(PolicyTemplate $template, PolicyVersion $version, string $amount, int $categoryId, ?string $mcc = null): ?array
    {
        [$line, $verdict] = $this->hypotheticalLine(
            self::MARKET_HYPOTHETICAL_ID_BASE + (int) $template->id,
            CarbonImmutable::now()->toDateString(),
            $categoryId,
            $amount,
            (int) $template->id,
            $mcc,
        );

        // Tổng chi của tình huống = chính khoản chi này (không có giao dịch thật).
        $scenarioTotal = $this->totalEligibleSpend($version, [$line]);
        $applicableTier = $this->tiers->resolveTier($version, $scenarioTotal);
        $applicableTierId = $applicableTier === null ? null : (int) $applicableTier->id;

        $tiers = $this->tierList($version, $line, $amount, $scenarioTotal, $applicableTierId);

        // Thẻ có danh mục tự chọn: thử từng lựa chọn khác mặc định, lấy lựa chọn hoàn cao nhất
        // cho khoản chi này và ghi rõ phải chọn nhóm nào (nhóm mặc định của mẫu có thể không hoàn).
        $choiceHint = null;
        $config = $this->choices->config($template);
        if ($config !== null) {
            $labels = array_column($config['options'], 'label', 'key');
            foreach ($this->choices->disabledRuleIdsByOption($version, $config) as $key => $ruleIds) {
                $alt = $this->tierList($version, $line, $amount, $scenarioTotal, $applicableTierId, includeRuleIds: $ruleIds);
                if ($alt !== [] && ($tiers === [] || [$this->maxRateOf($alt), (float) $this->maxCashbackOf($alt)] > [$this->maxRateOf($tiers), (float) $this->maxCashbackOf($tiers)])) {
                    $tiers = $alt;
                    $choiceHint = 'Cần chọn nhóm “'.$labels[$key].'” trong danh mục tự chọn của thẻ.';
                }
            }
        }

        if ($tiers === []) {
            return null;
        }

        $best = $this->bestTier($tiers);
        $minTotalSpend = (float) $version->min_total_spend;

        return [
            'template_id' => (int) $template->id,
            'name' => (string) $template->name,
            'mcc_verdict' => $verdict,
            'tier_name' => $best['name'],
            'tier_label' => $best['label'],
            'cashback' => $best['cashback'],
            'rate' => $best['rate'],
            'cashback_percent' => $best['cashback_percent'],
            'caps_applied' => $best['caps_applied'],
            'applies' => $best['applies'],
            'status' => $best['status'],
            'max_rate' => $this->maxRateOf($tiers),
            'max_cashback' => $this->maxCashbackOf($tiers),
            'scenario_total' => Decimal::money(number_format($scenarioTotal, 2, '.', '')),
            'min_total_spend' => Decimal::money(number_format($minTotalSpend, 2, '.', '')),
            'min_total_spend_met' => $scenarioTotal >= $minTotalSpend,
            'assumption' => $this->marketAssumption($amount),
            'quota_note' => 'Hạn mức hiển thị là giới hạn THEO CHÍNH SÁCH cho một giao dịch giả định — chưa trừ phần bạn đã chi.',
            'qualification_notice' => $this->qualificationNotice($version),
            'choice_hint' => $choiceHint,
            'tiers' => $tiers,
        ];
    }

    /**
     * Danh sách bậc hợp lệ cho danh mục đang chọn (có rule dương), đã loại bậc
     * dưới `$minPercent`. Dùng chung cho "Thẻ của tôi" và "Thẻ trên thị trường".
     *
     * `$minPercent` mặc định là ngưỡng hiển thị chung; "Thẻ của tôi" truyền 0.0 để
     * lấy TOÀN BỘ bậc dương nhằm quyết định chế độ hiển thị trước khi lọc. Bậc 0%
     * (không hoàn tiền cho danh mục) luôn bị loại dù `$minPercent = 0`.
     *
     * `$scenarioTotal` là tổng chi dùng để xác định bậc ĐANG ÁP DỤNG (đối với thẻ
     * cá nhân là tổng thực + giao dịch đang hỏi; với thị trường chỉ là giao dịch
     * giả định). Tiền hoàn của mỗi bậc luôn là TIỀM NĂNG theo số tiền giao dịch
     * đang nhập và cap của chính sách — KHÔNG trừ quota cá nhân.
     *
     * @return array<int, array<string, mixed>>
     */
    private function tierList(
        PolicyVersion $version,
        TransactionLine $line,
        string $amount,
        float $scenarioTotal,
        ?int $applicableTierId,
        float $minPercent = self::MIN_DISPLAY_PERCENT,
        array $includeRuleIds = [],
    ): array {
        $rows = [];

        $tiers = $this->tiers->tiersOfVersion($version)
            ->sortBy(fn (PolicyTier $tier): array => [(float) $tier->min_total_spend, (int) $tier->id]);

        foreach ($tiers as $tier) {
            $row = $this->tierRow(
                $version,
                $tier,
                $line,
                $amount,
                $scenarioTotal,
                (int) $tier->id === $applicableTierId,
                $includeRuleIds,
            );

            // Bậc không có rule DƯƠNG cho danh mục này, hoặc dưới ngưỡng hiển thị ⇒ bỏ.
            if ($row['cashback_percent'] === null
                || (float) $row['cashback_percent'] <= 0.0
                || (float) $row['cashback_percent'] < $minPercent) {
                continue;
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Dữ liệu của MỘT bậc: tỷ lệ + tiền hoàn tiềm năng (theo giao dịch đang nhập,
     * cap theo chính sách), trạng thái đủ điều kiện và số tiền còn thiếu.
     *
     * `minTotalSpend = 0` để không ẩn bậc do gate cả kỳ — gate được báo riêng ở
     * `min_total_spend`/`assumption`.
     *
     * @return array<string, mixed>
     */
    private function tierRow(
        PolicyVersion $version,
        PolicyTier $tier,
        TransactionLine $line,
        string $amount,
        float $scenarioTotal,
        bool $applies,
        array $includeRuleIds = [],
    ): array {
        $results = $this->calculator->calculate(
            rules: $this->tiers->rulesForTierIncluding($tier, $includeRuleIds),
            transactions: [$line],
            minTotalSpend: 0.0,
            maxCashbackPerPeriod: $tier->max_cashback_per_period === null
                ? null
                : (float) $tier->max_cashback_per_period,
            roundingMode: (string) $version->rounding_mode,
            transactionCaps: $this->tiers->transactionCapsForTier($tier),
        );

        $result = $this->resultFor($results, $line->id);

        $min = (float) $tier->min_total_spend;
        $max = $tier->max_total_spend === null ? null : (float) $tier->max_total_spend;
        $reached = $scenarioTotal >= $min && ($max === null || $scenarioTotal < $max);

        if ($applies) {
            $status = 'applied';
        } elseif ($scenarioTotal < $min) {
            $status = 'not_met';
        } elseif ($max !== null && $scenarioTotal >= $max) {
            $status = 'passed';
        } else {
            $status = 'unknown';
        }

        return [
            'id' => (int) $tier->id,
            'name' => $tier->name,
            'label' => $this->tierLabel($tier),
            'condition' => $this->tierCondition($tier),
            'min_total_spend' => Decimal::money((string) $tier->min_total_spend),
            'max_total_spend' => $tier->max_total_spend === null
                ? null
                : Decimal::money((string) $tier->max_total_spend),
            'applies' => $applies,
            'reached' => $applies || ($scenarioTotal >= (float) $tier->min_total_spend
                && ($tier->max_total_spend === null || $scenarioTotal < (float) $tier->max_total_spend)),
            'status' => $status,
            'shortfall' => $status === 'not_met'
                ? Decimal::money(number_format(max((float) $tier->min_total_spend - $scenarioTotal, 0.0), 2, '.', ''))
                : null,
            'cashback_percent' => $result?->cashbackPercent,
            'cashback' => Decimal::money($result?->cashbackAmount ?? '0.00'),
            'rate' => $this->rate($result?->cashbackAmount ?? '0.00', $amount),
            'caps' => $this->capDetails($result),
            'caps_applied' => $this->appliedCaps($result),
        ];
    }

    /**
     * Bậc có tỷ lệ cao nhất (tie-break: tiền hoàn tiềm năng cao hơn, rồi id nhỏ
     * hơn). Đại diện "tiềm năng chính sách" của thẻ khi xếp hạng/đại diện.
     *
     * @param  array<int, array<string, mixed>>  $tiers
     * @return array<string, mixed>
     */
    private function bestTier(array $tiers): array
    {
        $best = $tiers[0];

        foreach ($tiers as $tier) {
            $rate = (float) $tier['cashback_percent'];
            $bestRate = (float) $best['cashback_percent'];

            if ($rate > $bestRate
                || ($rate === $bestRate && (float) $tier['cashback'] > (float) $best['cashback'])) {
                $best = $tier;
            }
        }

        return $best;
    }

    /**
     * @param  array<int, array<string, mixed>>  $tiers
     */
    private function maxRateOf(array $tiers): float
    {
        $max = 0.0;

        foreach ($tiers as $tier) {
            $max = max($max, (float) ($tier['cashback_percent'] ?? 0.0));
        }

        return $max;
    }

    /**
     * Tiền hoàn TIỀM NĂNG lớn nhất trong các bậc (đơn vị đồng, dạng chuỗi).
     *
     * @param  array<int, array<string, mixed>>  $tiers
     */
    private function maxCashbackOf(array $tiers): string
    {
        $max = 0.0;

        foreach ($tiers as $tier) {
            $max = max($max, (float) $tier['cashback']);
        }

        return Decimal::money(number_format($max, 2, '.', ''));
    }

    /**
     * Hạn mức chính sách đã tính cho giao dịch (limit + đã chạm hay chưa).
     *
     * @return array<int, array<string, mixed>>
     */
    private function capDetails(?CashbackResult $result): array
    {
        if ($result === null) {
            return [];
        }

        $caps = [];

        foreach ($result->meta['caps'] ?? [] as $cap) {
            $caps[] = [
                'type' => (string) $cap['type'],
                'limit' => Decimal::money(number_format((float) $cap['limit'], 2, '.', '')),
                'applied' => ($cap['applied'] ?? false) === true,
            ];
        }

        return $caps;
    }

    /**
     * Câu điều kiện chi tiêu của bậc để hiển thị (KHÔNG khẳng định người dùng đã
     * đạt — chỉ nêu ngưỡng).
     */
    private function tierCondition(PolicyTier $tier): string
    {
        $min = (float) $tier->min_total_spend;

        if ($min > 0.0) {
            return 'Áp dụng khi tổng chi trong kỳ đạt '.$this->vnd(Decimal::money((string) $tier->min_total_spend)).'.';
        }

        return 'Áp dụng ngay từ đầu kỳ.';
    }

    /**
     * Giả định của tính toán thị trường — nêu rõ để không khẳng định chắc chắn.
     */
    private function marketAssumption(string $amount): string
    {
        return 'Giả định trong kỳ chỉ có khoản chi này ('.$this->vnd($amount).'); bậc áp dụng có thể khác nếu bạn đã chi ở danh mục khác trong kỳ.';
    }

    /**
     * Thông báo nếu policy có điều kiện hoàn tiền đặc biệt (gate cả kỳ) — thị
     * trường KHÔNG áp gate nên chỉ nêu để người dùng biết mà tự cân nhắc.
     */
    private function qualificationNotice(PolicyVersion $version): ?string
    {
        $qualification = SpendQualification::query()
            ->where('policy_version_id', $version->id)
            ->where('enabled', true)
            ->with('conditions.category')
            ->first();

        $parts = ($qualification?->conditions ?? collect())
            ->filter(fn (SpendQualificationCondition $c): bool => (bool) $c->is_enabled)
            ->map(fn (SpendQualificationCondition $c): string => $this->vnd(Decimal::money($c->min_spend)).' '
                .($c->isCategory() ? 'danh mục '.($c->category?->name ?? '#'.$c->category_id) : 'chi tiêu khác'))
            ->values()
            ->all();

        return $parts === []
            ? null
            : 'Kết quả giả sử đã đạt điều kiện hoàn tiền: mỗi kỳ cần chi tối thiểu '.implode(' và ', $parts).'.';
    }

    /**
     * Chạy engine cho một thẻ với tập dòng đã gồm giao dịch giả định.
     *
     * Thứ tự kiểm tra mô phỏng đúng `CashbackRecordService::calculatePeriod()`:
     *   no_policy_version → no_matching_tier → qualification_not_met → (calculator)
     *   below_minimum_spend / no_category_rule / …
     *
     * `$realLines` là các giao dịch THỰC của kỳ (KHÔNG có giao dịch giả định) —
     * dùng để tính "đang tích luỹ bao nhiêu cho mốc bậc kế tiếp" mà không nhiễm
     * chính khoản chi đang hỏi.
     *
     * @param  array<int, TransactionLine>  $realLines
     * @param  array<int, TransactionLine>  $lines
     * @return array<string, mixed>
     */
    private function evaluateCard(
        UserCard $card,
        array $realLines,
        array $lines,
        TransactionLine $hypoLine,
        CarbonImmutable $date,
        string $amount,
    ): array {
        $hypotheticalId = $hypoLine->id;
        $resolved = $this->engine->resolveFor($card, $date);

        if ($resolved === null) {
            return $this->ineligibleResult(
                Transaction::REASON_NO_POLICY,
                null,
                $this->spendGoal(null, $realLines, (float) $amount),
            ) + $this->tierContext([]);
        }

        $version = $resolved->policyVersion;
        $totalEligible = $this->totalEligibleSpend($version, $lines);

        // Bậc/tỷ lệ/tiền hoàn tính theo MỤC TIÊU chi tiêu mong muốn của thẻ nếu nó
        // cao hơn chi tiêu thực + khoản đang hỏi (what-if hiển thị, không ghi nhận).
        $desiredSpend = (float) $card->desired_spend;
        $scenarioTotal = max($totalEligible, $desiredSpend);
        $tier = $this->tiers->resolveTier($version, $scenarioTotal);

        // Liệt kê TOÀN BỘ bậc hợp lệ (tỷ lệ > 0) cho danh mục đang chọn — KHÔNG lọc
        // ngưỡng ở đây; `myCards()` sẽ quyết định chế độ hiển thị rồi mới lọc. Áp cho
        // cả thẻ chưa đủ điều kiện/chưa đạt min (vẫn có thể hiển thị dạng tiềm năng).
        $tiers = $this->tierList(
            $version,
            $hypoLine,
            $amount,
            $scenarioTotal,
            $tier === null ? null : (int) $tier->id,
            0.0,
        );
        $context = $this->tierContext($tiers);

        if ($tier === null && $scenarioTotal > 0) {
            return $this->ineligibleResult(
                Transaction::REASON_NO_TIER,
                $tier,
                $this->spendGoal($version, $realLines, (float) $amount),
            ) + $context;
        }

        // Gợi ý GIẢ SỬ điều kiện hoàn tiền đặc biệt đã đạt (user chốt 30/11/2026): thẻ
        // chưa đạt vẫn được tính tiền hoàn và xếp hạng bình thường, phần còn thiếu chỉ
        // nêu ở lưu ý. Engine ghi nhận cashback thật vẫn áp gate như cũ.
        $qualificationNotice = $this->unmetQualificationNotice($version, $lines, $date);

        // Mức chi tiêu tối thiểu để được hoàn tiền ở bậc này = max(bậc, chính sách).
        // Chưa đạt (theo chi tiêu thực) ⇒ vẫn tính tiền hoàn theo bậc mục tiêu như
        // thể đã đạt, kèm nhắc mức tối thiểu. Chỉ là what-if hiển thị — KHÔNG ảnh
        // hưởng ghi nhận cashback thực (engine kỳ giữ nguyên).
        $requiredSpend = max((float) $version->min_total_spend, (float) ($tier?->min_total_spend ?? 0));
        $belowRequired = $requiredSpend > 0.0 && $totalEligible < $requiredSpend;

        $results = $this->calculator->calculate(
            rules: $this->tiers->rulesForTier($tier),
            transactions: $lines,
            minTotalSpend: $belowRequired ? 0.0 : (float) $version->min_total_spend,
            maxCashbackPerPeriod: $tier?->max_cashback_per_period === null
                ? null
                : (float) $tier->max_cashback_per_period,
            roundingMode: (string) $version->rounding_mode,
            transactionCaps: $this->tiers->transactionCapsForTier($tier),
        );

        $result = $this->resultFor($results, $hypotheticalId);

        $minSpendNotice = $belowRequired && $result?->isEligible === true
            ? 'Phải đạt mức chi tiêu tối thiểu '.$this->vnd(Decimal::money($requiredSpend))
                .'/kỳ của thẻ mới được hoàn tiền.'
            : null;

        return [
            'min_spend_notice' => $minSpendNotice,
            'qualification_notice' => $result?->isEligible === true ? $qualificationNotice : null,
            'tier_name' => $tier?->name,
            'tier_label' => $this->tierLabel($tier),
            'cashback' => Decimal::money($result?->cashbackAmount ?? '0.00'),
            'rate' => $this->rate($result?->cashbackAmount ?? '0.00', $amount),
            'eligible' => $result?->isEligible ?? false,
            'reason' => $result?->ineligibleReason,
            'cashback_percent' => $result?->cashbackPercent,
            'caps_applied' => $this->appliedCaps($result),
            'max_spend' => $this->maxSpendAdvice($result, $amount),
            'spend_goal' => $this->spendGoal($version, $realLines, (float) $amount, $result?->isEligible ?? false),
        ] + $context;
    }

    /**
     * Bối cảnh bậc dùng chung để gắn vào kết quả thẻ: danh sách bậc, cờ hiển thị
     * và tỷ lệ/tiền hoàn tiềm năng cao nhất (dùng để xếp hạng).
     *
     * @param  array<int, array<string, mixed>>  $tiers
     * @return array<string, mixed>
     */
    private function tierContext(array $tiers): array
    {
        return [
            'tiers' => $tiers,
            'visible' => $tiers !== [],
            'max_rate' => $this->maxRateOf($tiers),
            'max_cashback' => $this->maxCashbackOf($tiers),
        ];
    }

    /**
     * Tổng eligible spend của kỳ (đầu vào resolve bậc).
     *
     * Chạy `CashbackCalculator` với `allEnabledRulesFor()` + `minTotalSpend = 0`
     * rồi đọc `meta.total_eligible_spend` — cùng ngữ nghĩa với `sumEligibleSpend()`
     * (private) của `CashbackRecordService` mà KHÔNG sao chép luật. `minTotalSpend
     * = 0` để không short-circuit ở `below_minimum_spend` (khi đó mọi kết quả
     * eligible đều mang `total_eligible_spend`).
     *
     * @param  array<int, TransactionLine>  $lines
     */
    private function totalEligibleSpend(PolicyVersion $version, array $lines): float
    {
        if ($lines === []) {
            return 0.0;
        }

        $results = $this->calculator->calculate(
            rules: $this->tiers->allEnabledRulesFor($version),
            transactions: $lines,
            minTotalSpend: 0.0,
            maxCashbackPerPeriod: null,
        );

        foreach ($results as $result) {
            if (array_key_exists('total_eligible_spend', $result->meta)) {
                return (float) $result->meta['total_eligible_spend'];
            }
        }

        return 0.0;
    }

    /**
     * Lưu ý cho "Điều kiện hoàn tiền đặc biệt" CHƯA ĐẠT trên tập dòng đã gồm giao dịch
     * giả định: điều kiện nào, còn thiếu bao nhiêu, hạn cuối kỳ. Đạt hết / không có
     * điều kiện / bị tắt ⇒ null. Gợi ý không loại thẻ vì lý do này — chỉ nhắc.
     *
     * @param  array<int, TransactionLine>  $lines
     */
    private function unmetQualificationNotice(PolicyVersion $version, array $lines, CarbonImmutable $periodEnd): ?string
    {
        $qualification = SpendQualification::query()
            ->where('policy_version_id', $version->id)
            ->with(['conditions.category', 'conditions.excludedCategories'])
            ->first();

        if ($qualification === null) {
            return null;
        }

        $summary = $this->qualifications->summaryForPeriod($qualification, collect($lines));

        if ($summary === null) {
            return null;
        }

        $missing = [];

        foreach ($summary['conditions'] as $condition) {
            if (($condition['met'] ?? false) === true) {
                continue;
            }

            $label = $condition['type'] === SpendQualificationCondition::TYPE_CATEGORY
                ? 'danh mục '.$condition['label']
                : 'chi tiêu khác';
            $missing[] = $this->vnd(Decimal::money($condition['remaining'])).' '.$label;
        }

        if ($missing === []) {
            return null;
        }

        return 'Kết quả giả sử đã đạt điều kiện hoàn tiền. Kỳ này bạn cần chi thêm '
            .implode(' và ', $missing).' (đến '.$periodEnd->format('d/m').') để được hoàn tiền.';
    }

    /**
     * Giao dịch THỰC TẾ của kỳ hiện tại từng thẻ, dựng sẵn `TransactionLine` —
     * MỘT query cho mọi thẻ (không N+1), giữ đúng thứ tự `chronological()` mà
     * engine dùng khi phân bổ cap.
     *
     * @param  array<int, array{0: CarbonImmutable, 1: CarbonImmutable}>  $boundsByCard
     * @return array<int, array<int, TransactionLine>> khoá = `user_card_id`
     */
    private function transactionLinesByCard(array $boundsByCard): array
    {
        if ($boundsByCard === []) {
            return [];
        }

        $table = (new Transaction)->getTable();

        $rows = Transaction::query()
            ->where(function ($query) use ($boundsByCard, $table): void {
                foreach ($boundsByCard as $cardId => [$start, $end]) {
                    $query->orWhere(function ($query) use ($table, $cardId, $start, $end): void {
                        $query->where($table.'.user_card_id', $cardId)
                            ->whereDate($table.'.transaction_date', '>=', $start->toDateString())
                            ->whereDate($table.'.transaction_date', '<=', $end->toDateString());
                    });
                }
            })
            ->chronological()
            ->get(['id', 'user_card_id', 'category_id', 'amount', 'transaction_date']);

        $lines = [];

        foreach ($rows as $row) {
            $cardId = (int) $row->user_card_id;

            $lines[$cardId][] = new TransactionLine(
                id: (int) $row->id,
                transactionDate: $row->transaction_date->toDateString(),
                categoryId: $row->category_id === null ? null : (int) $row->category_id,
                amount: (string) $row->amount,
            );
        }

        return $lines;
    }

    /**
     * @param  array<int, CashbackResult>  $results
     */
    private function resultFor(array $results, int $transactionId): ?CashbackResult
    {
        foreach ($results as $result) {
            if ($result->transactionId === $transactionId) {
                return $result;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function ineligibleResult(string $reason, ?PolicyTier $tier = null, ?array $spendGoal = null): array
    {
        return [
            'tier_name' => $tier?->name,
            'tier_label' => $this->tierLabel($tier),
            'cashback' => '0.00',
            'rate' => 0.0,
            'eligible' => false,
            'reason' => $reason,
            'cashback_percent' => null,
            'caps_applied' => [],
            'max_spend' => $this->unavailableMaxSpend(
                'not_applicable',
                'Thẻ chưa áp dụng hoàn tiền cho nhu cầu này.',
            ),
            'spend_goal' => $spendGoal ?? $this->neutralSpendGoal(),
        ];
    }

    /**
     * Nhãn bậc hiển thị cho UI — KHÔNG lặp tiền tố.
     *
     * Tên bậc trong dữ liệu có thể đã là "Bậc 1"/"Bậc 2" (như fixture chuẩn) hoặc
     * chỉ là "Đồng"/"Vàng". Trước đây view luôn ghép thêm "Bậc " nên ra
     * "Bậc Bậc 1"; hàm này chuẩn hoá: nếu tên đã bắt đầu bằng "Bậc"/"Tier" thì giữ
     * nguyên, ngược lại mới thêm tiền tố.
     */
    private function tierLabel(?PolicyTier $tier): ?string
    {
        if ($tier === null) {
            return null;
        }

        $name = trim((string) $tier->name);

        if ($name === '') {
            return null;
        }

        if (preg_match('/^(bậc|tier)\b/iu', $name) === 1) {
            return $name;
        }

        return 'Bậc '.$name;
    }

    /**
     * Tiêu chí "khoản chi này giúp tiến gần mốc bậc kế tiếp" — chỉ dùng cho chế
     * độ xếp hạng tỷ lệ thấp.
     *
     * Yêu cầu: thẻ đủ điều kiện hoàn tiền cho nhu cầu này, có tỷ lệ dương, còn
     * mốc bậc chưa đạt mà khoản chi được tính vào mốc, và KHÔNG bị chặn bởi hết
     * hạn mức (hết quota thì có đạt mốc cũng không sinh thêm hoàn tiền).
     *
     * @param  array<string, mixed>  $row
     */
    private function needsSpend(array $row): bool
    {
        return ($row['eligible'] ?? false)
            && $row['cashback_percent'] !== null
            && (float) $row['cashback_percent'] > 0.0
            && ($row['spend_goal']['status'] ?? null) === 'short'
            && ($row['max_spend']['reason'] ?? null) !== 'quota_exhausted';
    }

    /**
     * Bậc kế tiếp chưa đạt — bậc có `min_total_spend` lớn hơn chi tiêu đã tích
     * luỹ, nhỏ nhất. `null` khi đã ở bậc cao nhất.
     */
    private function nextTier(PolicyVersion $version, float $accumulated): ?PolicyTier
    {
        return $this->tiers->tiersOfVersion($version)
            ->sortBy(fn (PolicyTier $tier): array => [(float) $tier->min_total_spend, (int) $tier->id])
            ->first(fn (PolicyTier $tier): bool => (float) $tier->min_total_spend > $accumulated);
    }

    /**
     * "Mốc chi tiêu": khoản chi đang hỏi có giúp (hoặc bao xa nữa mới) đạt bậc kế
     * tiếp không.
     *
     * `$counted` = khoản chi giả định có được tính vào tổng eligible spend không
     * (tức kết quả của nó `eligible`). Nếu không được tính, dù có đạt mốc cũng vô
     * nghĩa — trả trạng thái `not_counted` để UI nói rõ.
     *
     * @param  array<int, TransactionLine>  $realLines
     * @return array{status: string, next_tier_label: ?string, remaining: ?string, message: string}
     */
    private function spendGoal(
        ?PolicyVersion $version,
        array $realLines,
        float $amount,
        bool $counted = false,
    ): array {
        if ($version === null) {
            return $this->neutralSpendGoal();
        }

        $accumulated = $this->totalEligibleSpend($version, $realLines);
        $nextTier = $this->nextTier($version, $accumulated);

        if ($nextTier === null) {
            return [
                'status' => 'met',
                'next_tier_label' => null,
                'remaining' => null,
                'message' => 'Đã đạt mốc chi tiêu cao nhất.',
            ];
        }

        $label = $this->tierLabel($nextTier);
        $threshold = (float) $nextTier->min_total_spend;

        if (! $counted) {
            return [
                'status' => 'not_counted',
                'next_tier_label' => $label,
                'remaining' => Decimal::money(max($nextTier->min_total_spend - $accumulated, 0.0)),
                'message' => 'Khoản chi này không được tính vào mốc chi tiêu.',
            ];
        }

        $scenarioTotal = $accumulated + $amount;
        $reached = $scenarioTotal >= $threshold;
        $remaining = $reached ? 0.0 : $threshold - $scenarioTotal;

        return [
            'status' => 'short',
            'next_tier_label' => $label,
            'remaining' => Decimal::money($remaining),
            'message' => $reached
                ? 'Giao dịch này có thể giúp đạt '.$label.'.'
                : 'Còn thiếu '.$this->vnd(Decimal::money($remaining)).' để đạt '.$label.'.',
        ];
    }

    /**
     * @return array{status: string, next_tier_label: ?string, remaining: ?string, message: string}
     */
    private function neutralSpendGoal(): array
    {
        return [
            'status' => 'met',
            'next_tier_label' => null,
            'remaining' => null,
            'message' => 'Không có mốc chi tiêu để xét.',
        ];
    }

    /**
     * "Nên chi tối đa" cho giao dịch giả định.
     *
     * Vì engine phân bổ cap theo thứ tự và giao dịch giả định xếp CUỐI, phần cap
     * còn lại mà nó nhận chính là `remaining` của cap danh mục/kỳ và `limit` của
     * cap mỗi giao dịch (đã có trong `meta['caps']`). Trần hoàn tiền khả dụng =
     * min các cap đó; số chi để "vừa chạm trần mà chưa mất hoàn tiền" chính là
     * {@see Decimal::spendForCashback()} (làm tròn LÊN) trên tỷ lệ đang áp dụng.
     *
     * KHÔNG bịa số: khi không có tỷ lệ (rule 0%), không đủ điều kiện, hoặc không
     * có cap nào ⇒ trả `amount = null` kèm `reason` để UI giải thích, không chia 0.
     *
     * @return array<string, mixed>
     */
    private function maxSpendAdvice(?CashbackResult $result, string $amount): array
    {
        if ($result === null || ! $result->isEligible) {
            return $this->unavailableMaxSpend(
                'not_applicable',
                'Thẻ chưa áp dụng hoàn tiền cho nhu cầu này.',
            );
        }

        $percent = $result->cashbackPercent;

        if ($percent === null || (float) $percent <= 0.0) {
            return $this->unavailableMaxSpend(
                'no_rate',
                'Danh mục này hoàn tiền 0% nên không có mức chi tối đa.',
            );
        }

        $perTransaction = null;
        $categoryRemaining = null;
        $periodRemaining = null;

        foreach ($result->meta['caps'] ?? [] as $cap) {
            $type = (string) ($cap['type'] ?? '');

            if ($type === 'per_transaction') {
                $perTransaction = (float) $cap['limit'];
            } elseif ($type === 'per_category') {
                $categoryRemaining = (float) $cap['remaining'];
            } elseif ($type === 'per_period_total') {
                $periodRemaining = (float) $cap['remaining'];
            }
        }

        // Cap còn lại theo đúng thứ tự engine áp dụng ⇒ min đầu tiên là yếu tố
        // giới hạn (tie-break theo thứ tự mảng).
        $ceilings = array_filter([
            'per_transaction' => $perTransaction,
            'per_category' => $categoryRemaining,
            'per_period_total' => $periodRemaining,
        ], fn (?float $value): bool => $value !== null);

        $base = [
            'amount' => null,
            'limiting_factor' => null,
            'reason' => null,
            'category_quota_remaining' => $categoryRemaining === null ? null : Decimal::money($categoryRemaining),
            'period_quota_remaining' => $periodRemaining === null ? null : Decimal::money($periodRemaining),
            'per_transaction_limit' => $perTransaction === null ? null : Decimal::money($perTransaction),
            'over_limit' => '0.00',
        ];

        if ($ceilings === []) {
            return array_merge($base, [
                'limiting_factor' => 'no_cap',
                'message' => 'Không có giới hạn hoàn tiền cho giao dịch này.',
            ]);
        }

        $ceiling = min($ceilings);
        $base['limiting_factor'] = (string) array_search($ceiling, $ceilings, true);

        if ($ceiling <= 0.0) {
            return array_merge($base, [
                'reason' => 'quota_exhausted',
                'message' => 'Đã hết hạn mức hoàn tiền cho giao dịch này.',
            ]);
        }

        $max = Decimal::spendForCashback(number_format($ceiling, 2, '.', ''), (string) $percent);
        $over = Decimal::clampZero(Decimal::subtract($amount, $max));

        return array_merge($base, [
            'amount' => $max,
            'over_limit' => $over,
            'message' => 'Nên chi tối đa '.$this->vnd($max)
                .' để nhận đủ '.$this->percentLabel((string) $percent).'% hoàn tiền.',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function unavailableMaxSpend(string $reason, string $message, ?string $factor = null): array
    {
        return [
            'amount' => null,
            'limiting_factor' => $factor,
            'reason' => $reason,
            'category_quota_remaining' => null,
            'period_quota_remaining' => null,
            'per_transaction_limit' => null,
            'over_limit' => '0.00',
            'message' => $message,
        ];
    }

    /**
     * Định dạng VNĐ cho câu chữ tiếng Việt (không thập phân).
     */
    private function vnd(string $money): string
    {
        return number_format((float) $money, 0, ',', '.').'đ';
    }

    /**
     * Rút gọn tỷ lệ "2.000" → "2"; "1.500" → "1.5".
     */
    private function percentLabel(string $percent): string
    {
        $trimmed = rtrim(rtrim((string) $percent, '0'), '.');

        return $trimmed === '' ? '0' : $trimmed;
    }

    /**
     * Tỷ lệ hoàn tiền THỰC TẾ = tiền hoàn / số tiền nhu cầu (đã trừ cap), không
     * phải rate danh nghĩa của rule.
     */
    private function rate(string $cashback, string $amount): float
    {
        $amountFloat = (float) $amount;

        if ($amountFloat <= 0.0) {
            return 0.0;
        }

        return round((float) $cashback / $amountFloat * 100, 3);
    }

    /**
     * Các loại cap ĐÃ chạm trên giao dịch giả định (để UI giải thích vì sao tiền
     * hoàn thấp hơn công thức danh nghĩa).
     *
     * @return array<int, string>
     */
    private function appliedCaps(?CashbackResult $result): array
    {
        if ($result === null) {
            return [];
        }

        $applied = [];

        foreach ($result->meta['caps'] ?? [] as $cap) {
            if (($cap['applied'] ?? false) === true) {
                $applied[] = (string) $cap['type'];
            }
        }

        return $applied;
    }
}
