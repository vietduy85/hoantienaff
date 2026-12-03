<?php

namespace App\Services\CreditCard;

use App\Models\CreditCard\Policy;
use App\Models\CreditCard\PolicyTier;
use App\Models\CreditCard\SpendQualification;
use App\Models\CreditCard\StatementPeriod;
use App\Models\CreditCard\Transaction;
use App\Models\CreditCard\UserCard;
use App\Support\CreditCard\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * CreditCardOverviewService — số liệu cho trang Tổng quan.
 *
 * ---------------------------------------------------------------------------
 * CHỈ ĐỌC, KHÔNG CÓ BUSINESS LOGIC
 * ---------------------------------------------------------------------------
 * Service này chỉ TỔNG HỢP, không tính cashback và không quyết định nghiệp vụ:
 *
 *   - `total_spend`       = SUM(`credit_card_transactions.amount`) của KỲ SAO KẾ
 *                           HIỆN TẠI (lọc theo `transaction_date`). Không lấy từ
 *                           hạn mức, không lấy từ `desired_spend`, không lấy từ
 *                           cashback.
 *   - `expected_cashback` = tổng "Cashback dự kiến" của từng thẻ (bậc đích theo
 *                           `desired_spend`, nhân với chi tiêu thực tế) — xem
 *                           {@see expectedCashbackFor()}.
 *
 * Số liệu từng thẻ đọc `credit_card_transactions.cashback_amount_snapshot` — SỐ ĐÃ
 * DO ENGINE GHI, không phải công thức mới: `CashbackRecordService::calculatePeriod()`
 * ghi snapshot cho từng giao dịch. Ở đây tuyệt đối không viết lại `amount * rate`,
 * không chọn rule, không tính cap — như vậy Tổng quan KHÔNG BAO GIỜ lệch với lịch
 * sử giao dịch, và việc mở trang không recalculate gì.
 *
 * Số tiền qua {@see Decimal} (chuỗi + `bcmath`), không đi qua `float` — xem
 * docblock lớp đó về lý do.
 *
 * ---------------------------------------------------------------------------
 * PHẠM VI THỜI GIAN = KỲ SAO KẾ HIỆN TẠI (DERIVE THEO ANCHOR, LỌC THEO NGÀY)
 * ---------------------------------------------------------------------------
 * "Kỳ hiện tại" = ranh giới [period_start, period_end] SUY RA từ anchor của thẻ
 * qua {@see StatementPeriodService::currentBoundaries()} — cùng một nguồn với
 * `CreditCardController::periodBounds()` in trên ô ngày của từng thẻ, nên ngày
 * và số liệu không thể lệch nhau.
 *
 * Mọi aggregate lọc giao dịch theo `transaction_date` nằm trong khoảng đó, KHÔNG
 * theo `statement_period_id`: record lưu trong DB có thể là bản ghi thời kỳ cấu
 * hình cũ (vd. anchor mặc định sinh 02/10→01/11 trong khi anchor hiện tại của thẻ
 * là 6 ⇒ kỳ đúng là 06/10→05/11). Lọc theo ngày bảo đảm giao dịch đã nhập trong
 * kỳ đúng vẫn được tính, thay vì để tổng về 0 chỉ vì thiếu bản ghi khớp ranh giới.
 * Record lệch ranh giới tuy vẫn "chứa" hôm nay nhưng KHÔNG bao giờ được dùng để
 * cộng tiền. Việc mở trang KHÔNG tạo bản ghi kỳ nào (`has_period` chỉ phản ánh
 * việc có record khớp, dùng cho các phần khác của giao diện).
 *
 * Thẻ có `statement_day` khác nhau thì mỗi thẻ một kỳ — mỗi thẻ một bộ ranh
 * giới, và mọi thẻ gộp vào một query với nhánh `WHERE` riêng (không N+1).
 *
 * ---------------------------------------------------------------------------
 * TOÀN BỘ TRUY VẤN SCOPE THEO `user_id`
 * ---------------------------------------------------------------------------
 * `credit_card_transactions` không cột `user_id` (giao dịch thuộc thẻ, thẻ
 * thuộc user) nên mọi aggregate đi qua tập `user_card_id` của chính user đang
 * đăng nhập. Không có đường nào đọc được dữ liệu của user khác.
 *
 * ---------------------------------------------------------------------------
 * AGGREGATE Ở TẦNG DB, KHÔNG N+1
 * ---------------------------------------------------------------------------
 * Tổng quan 4 chỉ số: mỗi thẻ một kỳ hiện tại nhưng số kỳ là con số nhỏ, và chỉ
 * `id` được lấy xuống để dựng `WHERE ... IN (...)` cho hai query `SUM` còn lại.
 *
 * Số liệu từng thẻ ({@see perCard()}): mọi `SUM` gom theo `user_card_id` bằng
 * `GROUP BY` trong MỘT query cho tất cả thẻ — không lặp query theo từng thẻ và
 * không kéo danh sách giao dịch về PHP để cộng tay. Quota do
 * {@see CashbackQuotaService} lo và cũng gom theo lô.
 */
class CreditCardOverviewService
{
    public function __construct(
        private readonly CashbackQuotaService $quotas,
        private readonly TierResolverService $tiers,
        private readonly CashbackCalculator $calculator,
        private readonly SpendQualificationService $qualifications,
        private readonly StatementPeriodService $periods,
    ) {}

    /**
     * Mọi thứ trang Tổng quan cần, quét DB MỘT lần.
     *
     * `summary` đúng 4 chỉ số và KHÔNG kèm model — dùng thẳng cho JSON response mà
     * không kéo `current_periods` (Eloquent Collection kèm mọi thuộc tính kỳ) vào
     * payload mà trình duyệt không dùng đến.
     *
     * @return array{
     *     summary: array{total_cards: int, total_credit_limit: string, total_spend: string, expected_cashback: string},
     *     current_periods: Collection<int, StatementPeriod>,
     *     cards: array<int, array<string, mixed>>
     * }
     */
    public function forPage(int $userId, ?CarbonImmutable $asOf = null): array
    {
        [$cards, $currentPeriods, $boundsByCard] = $this->scope($userId, null, $asOf);

        // Quota gom một lần rồi chia ra cho cả `summary` lẫn `cards`: "Cashback dự
        // kiến" ở CẢ HAI chỗ đều dùng BẬC ĐÍCH mà quota đã resolve, nên gọi
        // `forCards()` hai lần vừa tốn truy vấn vừa dễ lệch số giữa hai chỗ.
        $quotas = $this->quotas->forCards($cards, $currentPeriods, $boundsByCard);
        $perCard = $this->perCardFrom($cards, $currentPeriods, $boundsByCard, $quotas);

        return [
            'summary' => $this->metrics($cards, $perCard),
            'current_periods' => $currentPeriods,
            'cards' => $perCard,
        ];
    }

    /**
     * "Cashback dự kiến" của TỪNG giao dịch trong kỳ hiện tại của MỘT thẻ, khoá theo
     * id giao dịch. Cùng bậc đích, cùng rule/cap với số dự kiến ở Tổng quan nên hai
     * màn không lệch nhau; chỉ để hiển thị, không ghi vào snapshot.
     *
     * @return array<int, string>
     */
    public function expectedByTransaction(int $userId, int $cardId): array
    {
        [$cards, $currentPeriods, $boundsByCard] = $this->scope($userId, $cardId);

        if ($cards->isEmpty()) {
            return [];
        }

        $quota = $this->quotas->forCards($cards, $currentPeriods, $boundsByCard)[$cardId] ?? null;
        $lines = $this->transactionLinesByCard($boundsByCard)[$cardId] ?? [];

        $out = [];

        foreach ($this->expectedResultsFor($quota, $lines) as $result) {
            $out[(int) $result->transactionId] = Decimal::money($result->cashbackAmount);
        }

        return $out;
    }

    /**
     * Số liệu TỪNG THẺ cho danh sách thẻ trên trang Tổng quan, khoá theo
     * `user_card_id`. Nhận sẵn phạm vi đã lấy ở {@see scope()}.
     *
     * ---------------------------------------------------------------------------
     * BA NHÓM SỐ, BA NGUỒN KHÁC NHAU
     * ---------------------------------------------------------------------------
     *   - `spent`   = SUM giao dịch của kỳ hiện tại (đồng nguồn `total_spend`,
     *                chỉ gom theo thẻ thay vì gộp tất cả).
     *   - `cashback`= SUM(`cashback_amount_snapshot`) giao dịch của kỳ hiện tại —
     *                tiền THỰC TẾ engine đã ghi. KHÔNG tính lại ở đây.
     *   - `expected_cashback` = theo BẬC ĐÍCH (quyết định bởi `desired_spend`; thẻ
     *                chưa đặt mục tiêu lấy bậc phủ 0 — cùng bậc mà `quota` chọn)
     *                nhưng nhân với CHI TIÊU THỰC TẾ: `spent` → rate của bậc đích →
     *                tiền, kẹp theo trần của bậc đích. Đây là con số "dự kiến"
     *                mà Tổng quan hiển thị.
     *   - `quota`   = {@see CashbackQuotaService} (trần toàn kỳ của bậc theo
     *                `desired_spend`).
     *
     * `desired_spend` là MỤC TIÊU của user, không phải chi tiêu — nó chỉ làm mẫu
     * số của thanh tiến độ. Tiến độ vượt 100% vẫn trả về như số thật, giao diện tự
     * vẽ vạch mục tiêu ở cuối thanh.
     *
     *
     * @param  Collection<int, UserCard>  $cards
     * @param  Collection<int, StatementPeriod>  $currentPeriods
     * @param  array<int, array{0: CarbonImmutable, 1: CarbonImmutable}>  $boundsByCard
     * @return array<int, array{
     *     desired_spend: string,
     *     spent: string,
     *     cashback: string,
     *     progress_percent: string,
     *     has_goal: bool,
     *     has_period: bool,
     *     quota: array<string, mixed>|null,
     *     eligible_spend: string,
     *     minimum_spend: string|null,
     *     has_minimum: bool,
     *     meets_minimum: bool,
     *     minimum_percent: string|null,
     *     spend_qualification: array<string, mixed>|null
     * }>
     */
    /**
     * Bậc đích + rule + cap của các thẻ đang tính, nạp gộp 3 truy vấn cho cả trang thay
     * vì 3 truy vấn MỖI thẻ trong {@see expectedResultsFor()}. Chỉ sống trong một lần
     * {@see perCardFrom()}; dữ liệu và thứ tự y hệt cách đọc theo từng bậc.
     *
     * @var array{tiers: Collection<int, PolicyTier>, rules: array<int, array>, caps: array<int, array>}|null
     */
    private ?array $tierPreload = null;

    private function perCardFrom(Collection $cards, Collection $currentPeriods, array $boundsByCard, array $quotas): array
    {
        $tierIds = collect($quotas)->pluck('tier_id')->filter()->map(fn ($id): int => (int) $id)->unique()->values()->all();

        $this->tierPreload = $tierIds === [] ? null : [
            'tiers' => PolicyTier::query()->whereIn('id', $tierIds)->get()->keyBy('id'),
            'rules' => $this->tiers->rulesForTiers($tierIds),
            'caps' => $this->tiers->transactionCapsForTiers($tierIds),
        ];

        try {
            return $this->buildPerCard($cards, $currentPeriods, $boundsByCard, $quotas);
        } finally {
            $this->tierPreload = null;
        }
    }

    private function buildPerCard(Collection $cards, Collection $currentPeriods, array $boundsByCard, array $quotas): array
    {
        if ($cards->isEmpty()) {
            return [];
        }

        // Chi tiêu + cashback thực tế gom theo thẻ, PHẠM VI = [period_start, period_end]
        // suy ra từ anchor của CHÍNH thẻ (theo `transaction_date`), không phụ thuộc
        // việc có bản ghi `statement_periods` khớp ranh giới hay không.
        $totalsByCard = $this->totalsByCard($boundsByCard);

        // Giao dịch kỳ hiện tại của từng thẻ, gom theo thẻ. "Cashback dự kiến" cần
        // TỪNG giao dịch để áp rule/cap của đúng danh mục của nó — chỉ có tổng
        // `spent` thì không tính được.
        $linesByCard = $this->transactionLinesByCard($boundsByCard);

        $periodByCard = $currentPeriods->keyBy('user_card_id');

        // "Điều kiện hoàn tiền đặc biệt" của các policy version của CHÍNH các thẻ
        // này, gom MỘT đợt để không N+1.
        $qualificationByPolicy = $this->qualificationsByPolicy($cards);

        // "Mốc chi tiêu theo danh mục" (`spend_from` của quy tắc) — chỉ để hiển thị.
        $thresholdsByPolicy = $this->categoryThresholdsByPolicy($cards);

        $result = [];

        foreach ($cards as $card) {
            $cardId = (int) $card->id;
            $period = $periodByCard->get($cardId);

            $spent = $totalsByCard[$cardId]['spent'] ?? '0.00';
            $desiredSpend = Decimal::money($card->desired_spend);

            // -------------------------------------------------------------------------
            // MỨC CHI TIÊU TỐI THIỂU (chỉ để hiển thị — không quyết định nghiệp vụ)
            // -------------------------------------------------------------------------
            // "Vạch Min-Spend" đọc thẳng `PolicyVersion.min_total_spend` của policy
            // ĐANG GẮN VỚI CHÍNH THẺ NÀY (`currentPolicy`).
            //
            // KHÔNG đọc `System Policy`: mỗi thẻ có một bản policy riêng, sửa được
            // riêng (xem `CardPolicySaveService`), nên đọc bản System sẽ vẽ vạch
            // theo ngưỡng của thẻ khác. Cũng KHÔNG suy ra ngưỡng từ `desired_spend`
            // hay từ bậc — mốc bắt đầu bậc là ranh giới TIỀN TỶ LỆ, không phải
            // Vạch-Min-Spend, và trộn hai khái niệm sẽ vẽ vạch ở 100% của mọi thẻ
            // có mục tiêu trùng mốc bậc.
            //
            // Vế phải là `spent` — đúng số mà dòng "Chi tiêu" in ra và đúng số đang
            // đo bằng thanh tiến độ (`progress_percent = spent / desired_spend`).
            // So ngưỡng với một số khác (ví dụ `total_eligible_spend`) sẽ tạo ra
            // trạng thái mà mắt thường không đổi: thanh đã vượt vạch đỏ mà vẫn cam.
            $eligibleSpend = $period === null ? '0.00' : Decimal::money($period->total_eligible_spend);
            $minimumSpend = $this->minimumSpendOf($card);

            // Ngưỡng 0 (hoặc không có ngưỡng) = không có mốc để vẽ ⇒ màu xanh bình
            // thường, không vẽ vạch đỏ.
            $hasMinimum = $minimumSpend !== null && Decimal::isPositive($minimumSpend);
            $meetsMinimum = ! $hasMinimum || Decimal::compare($spent, $minimumSpend) >= 0;

            // -------------------------------------------------------------------------
            // "ĐIỀU KIỆN HOÀN TIỀN ĐẶC BIỆT" (chỉ để HIỂN THỊ — không đổi gate)
            // -------------------------------------------------------------------------
            // "Thực tế" ở đây = giao dịch của ĐÚNG kỳ sao kê hiện tại của thẻ này
            // (`$linesByCard[$cardId]` — cùng đợt giao dịch `transactionLinesByCard()`
            // đã dựng cho "Cashback dự kiến", không query thêm).
            //
            // CHỈ đọc qualification gắn với policy version ĐANG GẮN VỚI CHÍNH THẺ
            // này (`current_policy_id`) — không đọc System Policy, không đọc template
            // trong DB (§3). Điều kiện tắt / không có điều kiện nào bật / không có
            // qualification ⇒ `null` ⇒ view không hiện section (§12). Không gate theo
            // việc có kỳ hay không: thẻ cấu hình điều kiện mà chưa chi tiêu thì
            // `actual = 0` và vẫn hiện "Còn thiếu" — đúng edge case "không có
            // transaction". Tiền đã format về chuỗi `Decimal` cho đúng quy ước mọi
            // mốc tiền khác của Tổng quan.
            $spendQualification = null;
            $policyId = $card->current_policy_id === null ? null : (int) $card->current_policy_id;

            if ($policyId !== null) {
                $qualification = $qualificationByPolicy[$policyId] ?? null;

                if ($qualification !== null) {
                    $spendQualification = $this->qualifications->summaryForPeriod(
                        $qualification,
                        collect($linesByCard[$cardId] ?? []),
                    );

                    if ($spendQualification !== null) {
                        foreach ($spendQualification['conditions'] as $index => $condition) {
                            $spendQualification['conditions'][$index]['actual_spend'] = Decimal::money($condition['actual_spend']);
                            $spendQualification['conditions'][$index]['min_spend'] = Decimal::money($condition['min_spend']);
                            $spendQualification['conditions'][$index]['remaining'] = Decimal::money($condition['remaining']);
                        }
                    }
                }
            }

            $result[$cardId] = [
                'desired_spend' => $desiredSpend,
                'spent' => $spent,
                'cashback' => $totalsByCard[$cardId]['cashback'] ?? '0.00',
                // "Cashback DỰ KIẾN": bậc ĐÍCH (theo `desired_spend`) nhưng áp rate
                // và cap CỦA TỪNG RULE trên từng giao dịch thật của kỳ hiện tại.
                'expected_cashback' => $this->expectedCashbackFor(
                    $quotas[$cardId] ?? null,
                    $linesByCard[$cardId] ?? [],
                ),
                'progress_percent' => Decimal::percent($spent, $desiredSpend),
                // Mục tiêu bằng 0/NULL ⇒ thanh tiến độ không có ý nghĩa, hiển thị
                // trạng thái chưa đặt mục tiêu thay vì vẽ thanh 0%.
                'has_goal' => Decimal::isPositive($desiredSpend),
                'has_period' => $period !== null,
                'quota' => $quotas[$cardId] ?? null,
                'spend_qualification' => $spendQualification,
                'category_thresholds' => $policyId === null ? [] : $this->categoryThresholdProgress(
                    $thresholdsByPolicy[$policyId] ?? [],
                    $linesByCard[$cardId] ?? [],
                ),

                // --- Chỉ để dựng thanh tiến độ + vạch mốc tối thiểu ở Tổng quan ---
                'eligible_spend' => $eligibleSpend,
                'minimum_spend' => $minimumSpend,
                'has_minimum' => $hasMinimum,
                'meets_minimum' => $meetsMinimum,
                // Vị trí vạch đỏ = ngưỡng / mục tiêu. `Decimal::percent()` trả `0.00`
                // khi mục tiêu bằng 0; giao diện tự bỏ vạch khi `has_goal` = false.
                'minimum_percent' => $hasMinimum ? Decimal::percent($minimumSpend, $desiredSpend) : null,
            ];
        }

        return $result;
    }

    /**
     * Phạm vi đọc của user: tập thẻ + các kỳ hiện tại của từng thẻ.
     *
     * Kỳ hiện tại DERIVE theo anchor từng thẻ (chỉ tính toán, không tạo record)
     * rồi khớp record theo ĐÚNG `(user_card_id, period_start, period_end)` —
     * xem ghi chú "PHẠM VI THỜI GIAN" ở đầu lớp về lý do không đọc theo
     * "hôm nay nằm trong kỳ". Một query duy nhất cho mọi thẻ (không N+1),
     * vẫn giữ bộ lọc `open()`: kỳ đã finalize không phải kỳ hiện tại để đọc.
     *
     * Chỉ lấy đúng cột cần dùng: `id` cho mọi `WHERE ... IN (...)`,
     * `desired_spend` cho tiến độ, và `statement_day`/`statement_period_start`
     * — hai cột mà `currentBoundaries()` đọc để derive anchor (thiếu chúng,
     * `anchorDay()` fallback về `null` ⇒ cả tập kỳ khớp nhầm bounds). Không
     * eager-load quan hệ nào ở đây — controller lo phần hiển thị thẻ.
     *
     * @return array{0: Collection<int, UserCard>, 1: Collection<int, StatementPeriod>, 2: array<int, array{0: CarbonImmutable, 1: CarbonImmutable}>}
     */
    private function scope(int $userId, ?int $cardId = null, ?CarbonImmutable $asOf = null): array
    {
        // `$asOf` (chỉ ĐỌC): dựng số liệu cho kỳ chứa ngày này thay vì kỳ hiện tại — trang
        // Sao kê giao dịch xem mục tiêu/điều kiện của KỲ ĐANG CHỌN (user chốt 02/12/2026).
        $today = $asOf ?? CarbonImmutable::now();

        // Tập thẻ của user: mọi truy vấn bên dưới kẹp trong tập này.
        // `with('currentPolicy')` chỉ để đọc `min_total_spend` của policy RIÊNG của
        // từng thẻ (xem `minimumSpendOf()`) — eager sẵn để không N+1.
        $cards = UserCard::query()
            ->ownedBy($userId)
            ->when($cardId !== null, fn ($query) => $query->whereKey($cardId))
            ->orderBy('id')
            ->with('currentPolicy.template')
            ->get(['id', 'desired_spend', 'current_policy_id', 'statement_day', 'statement_period_start']);

        if ($cards->isEmpty()) {
            return [new Collection, new Collection, []];
        }

        // Mỗi thẻ một bộ ranh giới derive theo anchor của CHÍNH thẻ đó — cùng
        // nguồn với `CreditCardController::periodBounds()` (ô ngày hiển thị).
        // `$branches` (khớp bản ghi kỳ) luôn theo KỲ SAO KÊ; `$boundsByCard` — phạm vi
        // của chi tiêu/cashback dự kiến/quota — theo chu kỳ hoàn tiền của chính sách
        // (tháng dương lịch nếu admin đặt, xem `cashbackBoundaries()`).
        $branches = [];
        $boundsByCard = [];

        foreach ($cards as $card) {
            [$start, $end] = $this->periods->currentBoundaries($card, $today);

            $branches[] = [
                'card_id' => (int) $card->id,
                'start' => $start->toDateString(),
                'end' => $end->toDateString(),
            ];

            $boundsByCard[(int) $card->id] = $this->periods->cashbackBoundaries($card, $today);
        }

        // Một query duy nhất: WHERE (card A ∧ start A ∧ end A) ∨ (card B ∧ …).
        // Mỗi nhánh là MỘT nhóm ngoặc nên AND/OR không bị trộn sai thứ tự.
        $currentPeriods = StatementPeriod::query()
            // Kỳ đã qua có thể đã chốt — khi xem theo `$asOf` vẫn phải đọc được.
            ->when($asOf === null, fn ($query) => $query->open())
            ->whereIn('user_card_id', $cards->pluck('id')->all())
            ->where(function ($query) use ($branches): void {
                foreach ($branches as $branch) {
                    $query->orWhere(function ($query) use ($branch): void {
                        $query->where('user_card_id', $branch['card_id'])
                            ->whereDate('period_start', $branch['start'])
                            ->whereDate('period_end', $branch['end']);
                    });
                }
            })
            ->orderBy('user_card_id')
            ->get();

        if ($asOf !== null) {
            $this->usePolicyOfPeriod($cards, $currentPeriods, $asOf);
        }

        return [$cards, $currentPeriods, $boundsByCard];
    }

    /**
     * Điều kiện (chi tối thiểu, điều kiện đặc biệt, mốc danh mục) của kỳ đã qua phải theo
     * chính sách ÁP CHO KỲ ĐÓ: ưu tiên version engine đã gắn vào kỳ, không có thì resolve
     * theo ngày như engine. Chỉ gán TRONG BỘ NHỚ cho lượt đọc này — không lưu gì.
     *
     * @param  Collection<int, UserCard>  $cards
     * @param  Collection<int, StatementPeriod>  $periods
     */
    private function usePolicyOfPeriod(Collection $cards, Collection $periods, CarbonImmutable $asOf): void
    {
        $periodByCard = $periods->keyBy('user_card_id');

        foreach ($cards as $card) {
            $policyId = $periodByCard->get((int) $card->id)?->policy_id;
            $version = $policyId !== null
                ? Policy::query()->with('template')->find($policyId)
                : $this->tiers->resolvePolicyVersion($card, $asOf);

            if ($version === null || (int) $version->id === (int) $card->current_policy_id) {
                continue;
            }

            $version->loadMissing('template');
            $card->setAttribute('current_policy_id', (int) $version->id);
            $card->setRelation('currentPolicy', $version);
        }
    }

    /**
     * Bộ điều kiện "Điều kiện hoàn tiền đặc biệt" của các policy version đang gắn
     * với CHÍNH các thẻ này, khoá theo `policy_version_id`.
     *
     * MỘT query chính + eager-load conditions/categories/danh mục loại trừ — không
     * N+1 dù Tổng quan có bao nhiêu thẻ. Phạm vi an toàn: chỉ chạm các
     * `current_policy_id` của chính user (đã lọc ở {@see scope()}), nên không thể
     * đọc được điều kiện của thẻ người khác — giống hệt cách đọc "Vạch Min-Spend"
     * từ `currentPolicy` (§14).
     *
     * @param  Collection<int, UserCard>  $cards
     * @return array<int, SpendQualification>
     */
    private function qualificationsByPolicy(Collection $cards): array
    {
        $policyIds = $cards
            ->filter(fn (UserCard $card): bool => $card->current_policy_id !== null)
            ->pluck('current_policy_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($policyIds === []) {
            return [];
        }

        return SpendQualification::query()
            ->whereIn('policy_version_id', $policyIds)
            ->with(['conditions.category', 'conditions.excludedCategories'])
            ->get()
            ->keyBy(fn (SpendQualification $qualification): int => (int) $qualification->policy_version_id)
            ->all();
    }

    /**
     * Quy tắc có "mốc chi tiêu theo danh mục" (`spend_from` > 0) của policy version đang gắn
     * với các thẻ — vd. MB JCB Platinum: Shopee 10% khi chi Shopee từ 2tr. Gom một đợt.
     * Mốc KHÔNG phải điều kiện AND của cả kỳ: engine chỉ dùng nó để chọn mức hoàn của chính
     * danh mục/combo đó ({@see CashbackCalculator}), nên ở đây cũng chỉ để hiển thị.
     *
     * @param  Collection<int, UserCard>  $cards
     * @return array<int, list<array{label: string, percent: string, min_spend: string, category_ids: list<int>}>>
     */
    private function categoryThresholdsByPolicy(Collection $cards): array
    {
        $policyIds = $cards->pluck('current_policy_id')->filter()->map(fn ($id): int => (int) $id)->unique()->values()->all();
        if ($policyIds === []) {
            return [];
        }

        $db = DB::connection('creditcard');
        $rules = $db->table('credit_card_policy_tier_categories as r')
            ->join('credit_card_policy_tiers as t', 't.id', '=', 'r.tier_id')
            ->whereIn('t.policy_id', $policyIds)
            ->where('r.scope_type', 'category')->where('r.is_enabled', true)->where('r.spend_from', '>', 0)
            ->orderBy('t.sort_order')->orderBy('r.sort_order')->orderBy('r.id')
            ->get(['t.policy_id', 'r.category_id', 'r.combo_id', 'r.cashback_percent', 'r.spend_from']);
        if ($rules->isEmpty()) {
            return [];
        }

        $categoryNames = $db->table('credit_card_categories')->whereIn('id', $rules->pluck('category_id')->filter()->unique())->pluck('name', 'id');
        $comboIds = $rules->pluck('combo_id')->filter()->unique();
        $comboNames = $db->table('credit_card_category_combos')->whereIn('id', $comboIds)->pluck('name', 'id');
        $comboMembers = $db->table('credit_card_category_combo_items')->whereIn('combo_id', $comboIds)->get(['combo_id', 'category_id'])
            ->groupBy('combo_id')->map(fn ($items) => $items->pluck('category_id')->map(fn ($id): int => (int) $id)->all());

        $out = [];
        foreach ($rules as $rule) {
            $isCombo = $rule->combo_id !== null;
            $percent = rtrim(rtrim(number_format((float) $rule->cashback_percent, 3, ',', ''), '0'), ',');
            $min = Decimal::money($rule->spend_from);
            $key = ($isCombo ? 'c'.$rule->combo_id : 'k'.$rule->category_id).'|'.$min.'|'.$percent;
            if (isset($out[(int) $rule->policy_id][$key])) {
                continue; // cùng mốc lặp lại ở nhiều bậc
            }
            $out[(int) $rule->policy_id][$key] = [
                'label' => $isCombo ? (string) ($comboNames[$rule->combo_id] ?? 'Combo') : (string) ($categoryNames[$rule->category_id] ?? 'Danh mục'),
                'percent' => $percent,
                'min_spend' => $min,
                'category_ids' => $isCombo ? ($comboMembers[$rule->combo_id] ?? []) : [(int) $rule->category_id],
            ];
        }

        return array_map('array_values', $out);
    }

    /**
     * Đã chi của từng mốc trong kỳ hiện tại (tổng giao dịch thuộc danh mục/combo của mốc).
     *
     * @param  list<array{label: string, percent: string, min_spend: string, category_ids: list<int>}>  $thresholds
     * @param  list<TransactionLine>  $lines
     * @return list<array{label: string, percent: string, min_spend: string, actual_spend: string}>
     */
    private function categoryThresholdProgress(array $thresholds, array $lines): array
    {
        return array_map(function (array $threshold) use ($lines): array {
            $actual = '0.00';
            foreach ($lines as $line) {
                if ($line->categoryId !== null && in_array($line->categoryId, $threshold['category_ids'], true)) {
                    $actual = Decimal::add($actual, Decimal::money($line->amount));
                }
            }

            return [
                'label' => $threshold['label'],
                'percent' => $threshold['percent'],
                'min_spend' => $threshold['min_spend'],
                'actual_spend' => $actual,
            ];
        }, $thresholds);
    }

    /**
     * Bốn chỉ số, tất cả aggregate ở tầng DB.
     *
     * @param  Collection<int, UserCard>  $cards
     * @param  array<int, array<string, mixed>>  $perCard
     * @return array{total_cards: int, total_credit_limit: string, total_spend: string, expected_cashback: string}
     */
    private function metrics(Collection $cards, array $perCard): array
    {
        $cardIds = $cards->pluck('id')->map(fn ($id): int => (int) $id)->all();

        return [
            // Tuân thủ `status` sẵn có của UserCard: đếm MỌI thẻ thuộc user
            // (kể cả thẻ đã đóng) — khớp với danh sách thẻ hiển thị ngay dưới
            // trang, không tự ý đổi semantics active/closed.
            'total_cards' => $cards->count(),

            // `SUM` của cột NULL trả NULL ⇒ `COALESCE` về 0 để không bao giờ
            // dính NaN/null khi mọi thẻ đều chưa khai hạn mức.
            'total_credit_limit' => Decimal::money(
                UserCard::query()->whereIn('id', $cardIds)->sum('credit_limit')
            ),

            // Tổng chi tiêu kỳ hiện tại = cộng chi tiêu của TỪNG thẻ (mỗi thẻ đã
            // gom theo [period_start, period_end] suy ra từ anchor). Cộng bằng
            // `Decimal::add()` chứ không `array_sum` trên float.
            'total_spend' => $this->sumSpend($perCard),

            // "Cashback dự kiến" = TỔNG số dự kiến của từng thẻ, mỗi thẻ đã tính
            // theo bậc đích (do `desired_spend` quyết định) nhưng nhân với chi
            // tiêu thực tế (xem `expectedCashbackFor()`). KHÔNG
            // đọc `SUM(total_cashback)` của kỳ nữa: đó là tiền thực tế và bậc của
            // nó là bậc theo chi tiêu thực tế — sai nguồn cho một con số "dự kiến".
            // Cộng bằng `Decimal::add()` chứ không `array_sum` trên float: cột tiền
            // ở đây là chuỗi bcmath, float làm mất chữ số ở số lớn.
            'expected_cashback' => $this->sumExpectedCashback($perCard),
        ];
    }

    /**
     * Cộng "Chi tiêu" của các thẻ — cộng DẤU chứ không phải `array_sum`.
     *
     * @param  array<int, array<string, mixed>>  $perCard
     */
    private function sumSpend(array $perCard): string
    {
        $total = '0.00';

        foreach ($perCard as $row) {
            $total = Decimal::add($total, Decimal::money($row['spent'] ?? '0'));
        }

        return $total;
    }

    /**
     * Cộng "Cashback dự kiến" của các thẻ — cộng DẤU chứ không phải `array_sum`.
     *
     * @param  array<int, array<string, mixed>>  $perCard
     */
    private function sumExpectedCashback(array $perCard): string
    {
        $total = '0.00';

        foreach ($perCard as $row) {
            $total = Decimal::add($total, Decimal::money($row['expected_cashback'] ?? '0'));
        }

        return $total;
    }

    /**
     * "Cashback dự kiến" của một thẻ — theo MỤC TIÊU, KHÔNG theo chi tiêu thực tế.
     *
     * ---------------------------------------------------------------------------
     * CÔNG THỨC
     * ---------------------------------------------------------------------------
     *   desired_spend → bậc đích (quota đã resolve)
     *   → từng giao dịch trong kỳ hiện tại → rule của danh mục/combo của nó
     *   → rate của rule đó trong BẬC ĐÍCH → tiền
     *   → cap mỗi giao dịch → cap mỗi danh mục mỗi kỳ → cap tổng của bậc
     *   → cộng lại
     *
     * Nhân với CHI TIÊU THỰC TẾ của kỳ (từng giao dịch), không nhân
     * `desired_spend`: nhân mục tiêu biến con số thành "trả được bao nhiêu nếu
     * chi đủ mục tiêu", đúng nhưng không phải "dự kiến" — và nó không giảm khi
     * người dùng chi nhiều hơn. Rate vẫn của bậc đích nên mục tiêu vẫn quyết định
     * BẬC, chỉ không còn quyết định MẪU SỐ.
     *
     * KHÔNG được rút gọn thành `tổng chi tiêu × một rate` rồi kẹp cap chung: mỗi
     * rule có rate RIÊNG và trần RIÊNG, xem ví dụ MB trong {@see expectedCashbackFor()}.
     *
     * ---------------------------------------------------------------------------
     * VÌ SAO KHÔNG DÙNG `StatementPeriod.total_cashback`
     * ---------------------------------------------------------------------------
     * Snapshot engine là tiền THỰC TẾ, và bậc engine chọn theo TỔNG CHI TIÊU THỰC
     * TẾ của kỳ (`CashbackRecordService` gọi `resolveTier($version, $totalEligibleSpend)`).
     * Người mới đặt mục tiêu 10.000.000đ mới chi 2.000.000đ sẽ bị engine chọn bậc
     * thấp và nhận 0đ — trong khi bậc ĐÍCH của họ là bậc cao. Đó đúng là loại nhầm
     * lẫn mà số "dự kiến" phải tránh: nó đang trả lời "hết kỳ này tôi được bao
     * nhiêu" thay vì "chạm mục tiêu thì tôi được bao nhiêu".
     *
     * ---------------------------------------------------------------------------
     * RATE LẤY THẾ NÀO
     * ---------------------------------------------------------------------------
     * `cashback_percent` nằm ở TỪNG rule (`PolicyTierCategory`), mỗi rule gắn với
     * một danh mục/combo — không có một cột rate duy nhất trên bậc. Rate dùng ở
     * đây là của BẬC ĐÍCH (bậc theo `desired_spend`), không phải bậc engine đang
     * chạy; và mỗi giao dịch lấy rate của rule KHỚP CHÍNH MÌNH nó — xem
     * {@see expectedCashbackFor()}.
     *
     * Thẻ CHƯA đặt mục tiêu ⇒ bậc phủ 0 (đúng bậc mà
     * {@see CashbackQuotaService::tiersByCard()} chọn cho dòng quota), KHÔNG trả
     * `0.00` chỉ vì `desired_spend` trống: nếu trả 0, tử số "Cashback dự kiến" sẽ
     * lệch khỏi mẫu số `tier_cashback_max` — vốn lấy từ CHÍNH bậc đó. Chỉ `0.00`
     * khi thẻ không có policy/bậc (`quota.tier_id` NULL) hoặc kỳ hiện tại không
     * có giao dịch.
     */
    private function expectedCashbackFor(?array $quota, array $lines): string
    {
        $total = 0.0;

        foreach ($this->expectedResultsFor($quota, $lines) as $result) {
            $total += $result->cashbackAmountAsFloat();
        }

        return Decimal::money($total);
    }

    /**
     * Kết quả "dự kiến" TỪNG giao dịch của kỳ hiện tại (cùng phép tính với
     * {@see expectedCashbackFor()}). Rỗng khi không có giao dịch hoặc thẻ không có bậc.
     *
     * @param  array<int, TransactionLine>  $lines
     * @return array<int, CashbackResult>
     */
    private function expectedResultsFor(?array $quota, array $lines): array
    {
        $tierId = $quota['tier_id'] ?? null;

        if ($lines === [] || $tierId === null) {
            return [];
        }

        $preload = $this->tierPreload;
        $tier = $preload !== null && $preload['tiers']->has((int) $tierId)
            ? $preload['tiers']->get((int) $tierId)
            : PolicyTier::query()->find((int) $tierId);

        if ($tier === null) {
            return [];
        }

        $usePreload = $preload !== null && array_key_exists((int) $tier->id, $preload['rules']);

        // -------------------------------------------------------------------------
        // TÍNH LẠI TỪNG GIAO DỊCH, theo ĐÚNG rule của danh mục/combo của nó.
        // -------------------------------------------------------------------------
        // Công thức cũ là `spent × rate_CAO_NHẤT_của_bậc`, rồi kẹp trần CHUNG của
        // bậc. Công thức đó SAI ở hai chỗ, cả hai đều ra số lớn hơn thực:
        //
        //   1. Một thẻ có nhiều danh mục với rate VÀ TRẦN riêng. Nhân cả tổng chi
        //      tiêu với một rate duy nhất là gán tiền chi của danh mục rate thấp
        //      sang rate cao.
        //   2. Nó bỏ qua `max_cashback_per_category_per_period` của từng rule — chỉ
        //      kẹp trần chung của bậc.
        //
        // Ví dụ thật (thẻ MB Ultimate JCB, kỳ hiện tại): một giao dịch 9.000.000đ
        // ở danh mục Bảo hiểm, rule 10% nhưng trần danh mục 400.000đ.
        //   Công thức cũ: 9.000.000 × 10% = 900.000 → kẹp trần bậc 800.000 ⇒ 800.000đ.
        //   Đúng: 900.000 → kẹp TRẦN DANH MỤC 400.000 ⇒ 400.000đ; trần bậc 800.000
        //   không đụng tới nên giữ 400.000đ.
        //
        // Nên gọi lại đúng hàm của engine (`CashbackCalculator::calculate`) thay vì
        // tự nhân: hàm đó đã có sẵn thứ tự ưu tiên Category > Combo > Fallback và
        // đúng thang cap 1/2/3 (mỗi giao dịch → mỗi danh mục mỗi kỳ → tổng kỳ), và
        // đây chính là nơi duy nhất định nghĩa "một rule" — viết lại ở Tổng quan sẽ
        // tạo ra một bản tính lệch với engine.
        //
        // Khác engine ở ĐÚNG MỘT CHỖ: dùng BẬC ĐÍCH (quota đã resolve từ
        // `desired_spend`) thay vì bậc engine chọn theo chi tiêu thực tế. Xem
        // {@see forPage()} và ghi chú "VÌ SAO KHÔNG DÙNG total_cashback" ở trên.
        //
        // `minTotalSpend: 0.0` — cố ý KHÔNG chặn ở Vạch-Min-Spend. "Dự kiến" trả
        // lời câu hỏi "với bậc mà tôi đã chọn, khoản chi đã làm thì được bao nhiêu";
        // việc có đủ điều kiện nhận cashback hay không là quyết định của engine lúc
        // chốt kỳ, và nó đã hiện riêng ở vạch Min-Spend trên thanh tiến độ.
        return $this->calculator->calculate(
            rules: $this->assumeCategoryThresholdsMet($usePreload ? $preload['rules'][(int) $tier->id] : $this->tiers->rulesForTier($tier)),
            transactions: $lines,
            minTotalSpend: 0.0,
            maxCashbackPerPeriod: $tier->max_cashback_per_period === null
                ? null
                : (float) $tier->max_cashback_per_period,
            transactionCaps: $usePreload ? $preload['caps'][(int) $tier->id] : $this->tiers->transactionCapsForTier($tier),
        );
    }

    /**
     * "Dự kiến" GIẢ ĐỊNH mọi điều kiện đã đạt (user chốt 26/11/2026) — kể cả "mốc chi theo
     * danh mục": dải THẤP NHẤT của mỗi danh mục/combo nếu bắt đầu từ mốc > 0 (vd. MB JCB
     * Platinum: Shopee 10% từ 2tr) được coi như áp từ 0, nên Shopee 1tr dự kiến 100k. Phần
     * còn thiếu hiện riêng ở "Điều kiện của thẻ". Dải liền nhau từ 0 (BIDV 360: 2% dưới
     * 10tr, 10% từ 10tr) là MỨC TỶ LỆ chứ không phải điều kiện ⇒ giữ nguyên. Chỉ ảnh hưởng
     * số hiển thị; engine chốt kỳ vẫn áp mốc thật.
     *
     * @param  array<int, array<string, mixed>>  $rules
     * @return array<int, array<string, mixed>>
     */
    private function assumeCategoryThresholdsMet(array $rules): array
    {
        $lowest = [];
        foreach ($rules as $index => $rule) {
            $scope = ! empty($rule['combo_id']) ? 'c'.$rule['combo_id'] : (empty($rule['category_id']) ? null : 'k'.$rule['category_id']);
            if ($scope === null) {
                continue; // fallback "danh mục còn lại"
            }
            if (! isset($lowest[$scope]) || (float) $rule['spend_from'] < (float) $rules[$lowest[$scope]]['spend_from']) {
                $lowest[$scope] = $index;
            }
        }

        foreach ($lowest as $index) {
            if ((float) $rules[$index]['spend_from'] > 0) {
                $rules[$index]['spend_from'] = 0.0;
            }
        }

        return $rules;
    }

    /**
     * Vạch Min-Spend đang lưu trong policy của CHÍNH thẻ này.
     *
     * Nguồn duy nhất: `UserCard.currentPolicy.min_total_spend` — bản policy riêng
     * của thẻ (mỗi thẻ clone một bản từ System Policy rồi sửa được riêng, xem
     * `CardPolicySaveService`). Thẻ chưa gắn policy, hoặc policy lưu NULL ⇒ không
     * có Vạch-Min-Spend nào để vẽ ⇒ `null` (KHÔNG fallback sang System Policy:
     * làm vậy là vẽ vạch của thẻ khác lên thẻ này).
     *
     * Cố tình KHÔNG đọc `StatementPeriod.calculation_meta.min_total_spend` nữa:
     * đó là ảnh chụp ngưỡng tại thời điểm engine tính kỳ, nên nó đọng theo kỳ và
     * không phản ánh ngưỡng đang lưu trên thẻ — người dùng sửa Vạch-Min-Spend xong
     * thì vạch phải dịch ngay, không chờ kỳ được tính lại.
     */
    private function minimumSpendOf(UserCard $card): ?string
    {
        $policy = $card->currentPolicy;

        if ($policy === null) {
            return null;
        }

        $value = $policy->min_total_spend;

        return $value === null ? null : Decimal::money($value);
    }

    /**
     * Chi tiêu + cashback thực tế kỳ hiện tại, gom theo thẻ trong MỘT query
     * `GROUP BY`.
     *
     * PHẠM VI = [period_start, period_end] suy ra từ anchor của TỪNG thẻ, lọc
     * theo `transaction_date`, KHÔNG theo `statement_period_id`: một kỳ lưu trong
     * DB có thể là bản ghi thời kỳ cấu hình cũ (ranh giới lệch) nhưng giao dịch
     * đã nhập vẫn phải được tính, không được để tổng về 0.
     *
     * @param  array<int, array{0: CarbonImmutable, 1: CarbonImmutable}>  $boundsByCard
     * @return array<int, array{spent: string, cashback: string}>
     */
    private function totalsByCard(array $boundsByCard): array
    {
        if ($boundsByCard === []) {
            return [];
        }

        $transactions = (new Transaction)->getTable();

        $rows = Transaction::query()
            ->where(function ($query) use ($boundsByCard, $transactions): void {
                foreach ($boundsByCard as $cardId => [$start, $end]) {
                    $query->orWhere(function ($query) use ($transactions, $cardId, $start, $end): void {
                        $query->where($transactions.'.user_card_id', (int) $cardId)
                            ->whereDate($transactions.'.transaction_date', '>=', $start->toDateString())
                            ->whereDate($transactions.'.transaction_date', '<=', $end->toDateString());
                    });
                }
            })
            ->groupBy($transactions.'.user_card_id')
            ->select($transactions.'.user_card_id')
            ->selectRaw('SUM('.$transactions.'.amount) as spent')
            ->selectRaw('SUM(COALESCE('.$transactions.'.cashback_amount_snapshot, 0)) as cashback')
            ->get();

        $out = [];

        foreach ($rows as $row) {
            $out[(int) $row->user_card_id] = [
                'spent' => Decimal::money($row->spent),
                'cashback' => Decimal::money($row->cashback),
            ];
        }

        return $out;
    }

    /**
     * Giao dịch của các kỳ hiện tại, dựng sẵn thành `TransactionLine` và gom theo
     * thẻ, để `expectedCashbackFor()` chạy lại đúng hàm của engine.
     *
     * Dùng CHUNG phạm vi ranh giới với `totalsByCard()` — cùng một tập kỳ hiện
     * tại, nên "Chi tiêu" và "Cashback dự kiến" không thể lệch nhau vì một trong
     * hai lọc theo tiêu chí khác.
     *
     * @param  array<int, array{0: CarbonImmutable, 1: CarbonImmutable}>  $boundsByCard
     * @return array<int, array<int, TransactionLine>> khóa = `user_card_id`
     */
    private function transactionLinesByCard(array $boundsByCard): array
    {
        if ($boundsByCard === []) {
            return [];
        }

        $transactions = (new Transaction)->getTable();

        // `chronological()` giữ đúng thứ tự mà engine dùng, nên khi cap mỗi
        // danh mục có nhiều giao dịch thì khoản nào bị "hết chỗ" là nhất quán
        // với những gì engine sẽ ghi vào snapshot.
        $rows = Transaction::query()
            ->where(function ($query) use ($boundsByCard, $transactions): void {
                foreach ($boundsByCard as $cardId => [$start, $end]) {
                    $query->orWhere(function ($query) use ($transactions, $cardId, $start, $end): void {
                        $query->where($transactions.'.user_card_id', (int) $cardId)
                            ->whereDate($transactions.'.transaction_date', '>=', $start->toDateString())
                            ->whereDate($transactions.'.transaction_date', '<=', $end->toDateString());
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
}
