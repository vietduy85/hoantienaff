<?php

namespace App\Services\CreditCard;

use App\Models\CreditCard\UserCard;
use App\Support\CreditCard\CardColor;
use App\Support\CreditCard\CreditCardMoneyFormatter;
use App\Support\CreditCard\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Dữ liệu trang Tổng quan /thetindung — thay cho object `DATA` của bản thiết kế.
 *
 * ---------------------------------------------------------------------------
 * MỘT NGUỒN CHO CẢ HTML LẪN API
 * ---------------------------------------------------------------------------
 * `CreditCardController::index()` render Blade từ `forUser()['data']`, còn
 * `GET /thetindung/api/tong-quan` trả ĐÚNG mảng đó dưới dạng JSON (trang gọi lại
 * sau khi lưu giao dịch / đánh dấu đã trả). Hai đường cùng một hàm nên không thể
 * lệch nhau.
 *
 * ---------------------------------------------------------------------------
 * KHÔNG CÓ CÔNG THỨC NGHIỆP VỤ MỚI
 * ---------------------------------------------------------------------------
 * Chỉ GOM số đã tính ở các service sẵn có:
 *   - chi tiêu, mục tiêu, cashback dự kiến, quota, điều kiện đặc biệt
 *     ⇐ {@see CreditCardOverviewService::forPage()}
 *   - kỳ hiện tại, hạn chót chi tiêu ⇐ {@see StatementPeriodService}
 *   - sao kê kỳ vừa kết thúc: dư nợ, thanh toán tối thiểu, trạng thái + cảnh báo
 *     thanh toán ⇐ {@see CreditCardStatementService::latestCompletedBundleFor()}
 * Tỷ lệ phần trăm (thanh quota, % hạn mức đã dùng) cũng tính ở ĐÂY bằng `Decimal`
 * để Blade/JS chỉ đọc.
 *
 * Tiền luôn là CHUỖI VND gốc (`'1500000.00'`) để không mất chính xác qua JSON;
 * định dạng (đ / nghìn) là việc của tầng hiển thị theo Money Unit của user.
 *
 * Chỉ ĐỌC: không tạo kỳ sao kê, không ghi DB.
 */
class CreditCardOverviewPageService
{
    /** Hiện mục "cần chú ý" khi kỳ chi tiêu còn ≤ số ngày này mà chưa đạt mục tiêu. */
    public const SPEND_ATTENTION_DAYS = 7;

    /** Tab "Cần thanh toán": sao kê chưa trả đã quá hạn hoặc tới hạn trong vòng chừng này ngày. */
    public const PAYMENT_TAB_DAYS = 5;

    /**
     * Màu nhận diện thẻ (ô màu cạnh tên thẻ). Chọn theo NGÂN HÀNG để các thẻ cùng
     * ngân hàng cùng màu như bản thiết kế. Chỉ là màu trang trí, không phải màu
     * thương hiệu chính thức.
     */
    public function __construct(
        private readonly StatementPeriodService $periods,
        private readonly CreditCardOverviewService $overview,
        private readonly CreditCardCardSortService $sort,
        private readonly CreditCardStatementService $statements,
        private readonly CreditCardUserSettingService $settings,
    ) {}

    /**
     * Toàn bộ dữ liệu trang cho một user.
     *
     * @return array{
     *     cards: Collection<int, UserCard>,
     *     sort_mode: string,
     *     summary: array<string, mixed>,
     *     card_metrics: array<int, array<string, mixed>>,
     *     period_bounds: array<int, array{start: string, end: string}>,
     *     spending_time: array<int, array<string, mixed>>,
     *     latest_statements: array<int, array<string, mixed>>,
     *     data: array<string, mixed>
     * }
     */
    public function forUser(int $userId, ?string $sortMode = null, ?CarbonImmutable $today = null, ?CarbonImmutable $asOf = null): array
    {
        // `$asOf`: dựng số liệu cho kỳ chứa ngày này (kỳ đã qua) thay vì kỳ hiện tại — chỉ đọc.
        $today = $asOf ?? $today ?? CarbonImmutable::now();

        $cards = UserCard::query()
            ->ownedBy($userId)
            ->with(['bank', 'currentPolicy.template'])
            ->ordered()
            ->get();

        // Nạp sẵn kỳ + sao kê của mọi thẻ (2 query) thay vì 2 query/thẻ.
        return StatementReadCache::using($cards, function () use ($cards, $userId, $sortMode, $today, $asOf): array {
            $overview = $this->overview->forPage($userId, $asOf);
            $cardMetrics = $overview['cards'];

            $mode = $this->sort->normalizeMode($sortMode);
            $sorted = $this->sort->sort($mode, $cards, $today);

            // Số ngày nhắc là thiết lập CHUNG của user — đọc MỘT LẦN. Tắt nhắc
            // trước hạn ⇒ 0 (vẫn cảnh báo đến hạn/quá hạn), cùng quy tắc trang Sao kê.
            $reminderDays = $this->settings->effectiveReminderDaysFor($userId);

            $periodBounds = $this->periodBounds($sorted, $today);
            $spendingTime = $this->spendingTime($sorted, $cardMetrics, $today);
            $latestStatements = $this->latestStatements($sorted, $today, $reminderDays);

            return [
                'cards' => $sorted,
                'sort_mode' => $mode,
                'summary' => $overview['summary'],
                'card_metrics' => $cardMetrics,
                'period_bounds' => $periodBounds,
                'spending_time' => $spendingTime,
                'latest_statements' => $latestStatements,
                'data' => $this->payload($sorted, $overview['summary'], $cardMetrics, $spendingTime, $latestStatements, $today, $userId),
            ];
        });
    }

    /**
     * Mảng `DATA` của bản thiết kế, dữ liệu thật.
     *
     * @param  Collection<int, UserCard>  $cards
     * @param  array<string, mixed>  $summary
     * @param  array<int, array<string, mixed>>  $cardMetrics
     * @param  array<int, array<string, mixed>>  $spendingTime
     * @param  array<int, array<string, mixed>>  $latestStatements
     * @return array<string, mixed>
     */
    private function payload(
        Collection $cards,
        array $summary,
        array $cardMetrics,
        array $spendingTime,
        array $latestStatements,
        CarbonImmutable $today,
        int $userId,
    ): array {
        $rows = $cards->map(fn (UserCard $card): array => $this->cardPayload(
            $card,
            $cardMetrics[(int) $card->id] ?? [],
            $spendingTime[(int) $card->id] ?? null,
            $latestStatements[(int) $card->id] ?? null,
            $userId,
            $today,
        ))->values();

        $dueItems = $this->dueItems($cards, $latestStatements);

        $limit = Decimal::money($summary['total_credit_limit'] ?? '0');
        $spend = Decimal::money($summary['total_spend'] ?? '0');

        return [
            'updated_label' => $today->format('d/m/Y'),
            'summary' => [
                'total_cards' => (int) ($summary['total_cards'] ?? 0),
                'attention_count' => $rows->where('needs_attention', true)->count(),
                'total_credit_limit' => $limit,
                'total_spend' => $spend,
                'expected_cashback' => Decimal::money($summary['expected_cashback'] ?? '0'),
                // null khi chưa khai hạn mức — không chia cho 0, không in "0%" giả.
                'limit_used_percent' => Decimal::isPositive($limit) ? Decimal::percent($spend, $limit) : null,
                // Nhãn đã định dạng kiểu Việt ("0,13") để HTML và JS in cùng một chữ.
                'limit_used_label' => Decimal::isPositive($limit) ? $this->percentLabel(Decimal::percent($spend, $limit)) : null,
                // Dạng rút gọn cho ô nhỏ của hero mobile ("13,65 tr", "1,075 tỷ").
                'total_spend_short' => $this->shortMoney($spend),
                'total_credit_limit_short' => $this->shortMoney($limit),
            ],
            'due' => [
                'count' => count($dueItems),
                'total_balance' => array_reduce(
                    $dueItems,
                    fn (string $sum, array $item): string => Decimal::add($sum, $item['closing_balance']),
                    '0.00',
                ),
                'items' => $dueItems,
            ],
            'tab_counts' => [
                'all' => $rows->count(),
                'need' => $rows->where('tabs.need', true)->count(),
                'achieved' => $rows->where('tabs.achieved', true)->count(),
                'pay' => $rows->where('tabs.pay', true)->count(),
            ],
            'cards' => $rows->all(),
        ];
    }

    /**
     * Một thẻ trong lưới "Tiến độ chi tiêu theo thẻ".
     *
     * @param  array<string, mixed>  $metrics
     * @param  array<string, mixed>|null  $time
     * @param  array<string, mixed>|null  $statement
     * @return array<string, mixed>
     */
    private function cardPayload(UserCard $card, array $metrics, ?array $time, ?array $statement, int $userId, CarbonImmutable $today): array
    {
        $name = $card->name ?: 'Thẻ tín dụng';
        $payment = $statement['payment'] ?? null;

        $hasGoal = (bool) ($metrics['has_goal'] ?? false);
        $progress = (string) ($metrics['progress_percent'] ?? '0.00');
        $hasMinimum = (bool) ($metrics['has_minimum'] ?? false);

        $isOverdue = (bool) ($time['is_overdue'] ?? false);
        $amountState = $time['amount_state'] ?? 'no_goal';
        $dueSoon = ($payment['alert'] ?? null) !== null;
        $spendAttention = $time !== null
            && $amountState === 'need'
            && ! $isOverdue
            && (int) $time['days_left'] <= self::SPEND_ATTENTION_DAYS;

        $quota = $metrics['quota'] ?? null;

        $spent = Decimal::money($metrics['spent'] ?? '0');
        $expected = Decimal::money($metrics['expected_cashback'] ?? '0');
        $tierMax = ($quota['has_tier_cashback_max'] ?? false) ? Decimal::money($quota['tier_cashback_max']) : null;
        $quotas = array_map(fn (array $rule): array => $this->quotaPayload($rule), $quota['rules'] ?? []);
        $special = $this->specialPayload($metrics['spend_qualification'] ?? null);
        // Chu kỳ tính hoàn tiền do admin đặt trên chính sách — số "Đã chi" / "Cashback dự
        // kiến" / quota ở trên đã lấy theo đúng khoảng này (`cashbackBoundaries()`).
        $calendarMonth = $card->usesCalendarMonthCashback();
        [$cycleStart, $cycleEnd] = $this->periods->cashbackBoundaries($card, $today);
        $policyRows = $this->policyRows($spent, $hasMinimum ? Decimal::money($metrics['minimum_spend'] ?? '0') : null, $special, $calendarMonth);

        // ---- Bộ lọc của thanh tab (chỉ để HIỂN THỊ, không đổi số tiền nào) ----
        // Cần chi thêm: còn hạn chi tiêu, chưa chạm trần cashback, và còn điều kiện của thẻ
        // (tối thiểu / đặc biệt) hoặc mục tiêu cá nhân chưa đạt. Thẻ chưa đạt điều kiện
        // (chưa đạt thì hoàn 0đ) xếp trước, rồi tới thẻ gần hết hạn chi tiêu.
        $policyUnmet = collect($policyRows)->contains(fn (array $row): bool => ! $row['met']);
        $capReached = $tierMax !== null && ! Decimal::isPositive(Decimal::subtract($tierMax, $expected));
        // Điều kiện hoàn tiền chưa đạt ⇒ luôn "cần chi thêm" (chưa đạt thì hoàn 0đ), kể cả khi
        // số dự kiến đã chạm trần. Chỉ mục tiêu cá nhân mới được bỏ qua khi đã chạm trần.
        $needMore = ! $isOverdue && ($policyUnmet || (! $capReached && $amountState === 'need'));
        // Đã đạt (user chốt 30/11/2026): PHẢI đạt mọi điều kiện hoàn tiền VÀ mục tiêu chi tiêu
        // mong muốn — chạm trần cashback thôi không đủ. Thẻ không có điều kiện lẫn mục tiêu thì
        // không có gì để "đạt".
        $achieved = ! $policyUnmet && $amountState !== 'need' && $amountState !== 'short'
            && ($hasGoal || $policyRows !== []);
        // Cần thanh toán: sao kê kỳ trước chưa trả, quá hạn hoặc tới hạn trong PAYMENT_TAB_DAYS
        // ngày. Xếp theo số ngày tới hạn tăng dần ⇒ quá hạn (âm) đứng trước, rồi hạn gần nhất.
        $daysToDue = $payment['days_to_due'] ?? null;
        $needsPayment = $payment !== null && ! ($payment['is_paid'] ?? false)
            && $daysToDue !== null && (int) $daysToDue <= self::PAYMENT_TAB_DAYS;

        return [
            'id' => (int) $card->id,
            'name' => $name,
            'last4' => $card->card_number_last4,
            'color' => $this->colorFor($card),
            // Chuỗi tìm kiếm đã bỏ dấu (tên + ngân hàng) — khớp `ccNormalizeSearch()`.
            'search' => mb_strtolower(Str::ascii($name.' '.($card->bank?->name ?? ''))),
            'history_url' => route('credit-cards.transactions', ['userCard' => $card->id]),
            'can_add_transaction' => $card->isUsable(),

            // Bộ lọc của thanh tab: hết kỳ chi tiêu (đã qua hạn chót) hay còn trong kỳ.
            'status' => $isOverdue ? 'expired' : 'active',
            'due_soon' => $dueSoon,
            'short' => $isOverdue && $amountState === 'short',
            'needs_attention' => $dueSoon || $spendAttention,
            'tabs' => [
                'need' => $needMore,
                'achieved' => $achieved,
                'pay' => $needsPayment,
            ],
            // Thứ tự trong tab (nhỏ đứng trước). Tab khác giữ thứ tự sắp xếp của người dùng.
            'tab_rank' => [
                'need' => ($policyUnmet ? 0 : 1000) + (int) ($time['days_left'] ?? 999),
                'pay' => $needsPayment ? (int) $daysToDue : null,
            ],

            'time' => $time,
            // Dòng tiến độ dưới thanh, dựng SẴN ở server (tiền theo đơn vị của user)
            // để HTML lúc tải trang và dữ liệu API sau khi lưu giao dịch cùng một chữ.
            'spend_note' => $this->spendNote($time, (int) floor((float) $progress), $userId),
            'spend' => [
                'spent' => Decimal::money($metrics['spent'] ?? '0'),
                'desired_spend' => Decimal::money($metrics['desired_spend'] ?? '0'),
                'has_goal' => $hasGoal,
                'progress_percent' => $progress,
                // Phần trăm nguyên để in "đạt N%": làm TRÒN XUỐNG để 99,6% không thành "100%".
                'progress_label' => (int) floor((float) $progress),
                'is_over_goal' => $hasGoal && Decimal::compare($progress, '100') > 0,
                'has_minimum' => $hasMinimum,
                'minimum_spend' => Decimal::money($metrics['minimum_spend'] ?? '0'),
                'minimum_percent' => $hasMinimum ? (string) ($metrics['minimum_percent'] ?? '0.00') : null,
                'meets_minimum' => (bool) ($metrics['meets_minimum'] ?? true),
            ],
            // Mục tiêu chi tiêu CÁ NHÂN của người dùng (`desired_spend`); null = chưa đặt.
            'target' => $hasGoal ? Decimal::money($metrics['desired_spend'] ?? '0') : null,
            'cashback' => [
                'expected' => $expected,
                'tier_max' => $tierMax,
                // Trần cashback của thẻ còn bao nhiêu; null = thẻ không có trần.
                'cap_left' => $tierMax === null ? null : Decimal::clampZero(Decimal::subtract($tierMax, $expected)),
            ],
            // Hoàn tiền tính theo tháng dương lịch hay kỳ sao kê (chỉ admin đổi).
            'cashback_cycle' => [
                'calendar_month' => $calendarMonth,
                'label' => ($calendarMonth ? 'Theo tháng dương lịch' : 'Theo kỳ sao kê')
                    .' · '.$cycleStart->format('d/m').' – '.$cycleEnd->format('d/m'),
            ],
            'quotas' => $quotas,
            'special' => $special,
            // "Điều kiện của thẻ" — lấy từ Chính sách hoàn tiền: chi tiêu tối thiểu của
            // policy (so với tổng đã chi kỳ này) + điều kiện đặc biệt (`spend_qualification`).
            // + dòng "mốc chi theo danh mục" (kind = threshold): CHỈ hiển thị — không vào
            // `$policyUnmet`/tab/gợi ý, vì chưa đạt mốc chỉ làm danh mục đó không được hoàn.
            'policy_rows' => array_merge($policyRows, $this->thresholdRows($metrics['category_thresholds'] ?? [])),
            'tip' => $isOverdue ? null : $this->actionTip($time, $tierMax, $expected, $quotas, $policyRows, $userId),
            'statement' => $statement === null ? null : $this->statementPayload($statement),
        ];
    }

    /**
     * Dòng điều kiện theo chính sách thẻ (thứ tự như `pol[]` của thiết kế v3).
     *
     * @param  array{conditions: list<array<string, mixed>>}|null  $special
     * @return list<array{label: string, spent: string, target: string, met: bool, short: string, sub: string}>
     */
    private function policyRows(string $spent, ?string $minSpend, ?array $special, bool $calendarMonth = false): array
    {
        $rows = [];

        if ($minSpend !== null && Decimal::isPositive($minSpend)) {
            $rows[] = ['label' => 'Chi tiêu tối thiểu', 'spent' => $spent, 'target' => $minSpend, 'sub' => $calendarMonth ? 'Tổng chi tháng này ' : 'Tổng chi kỳ này '];
        }

        foreach ($special['conditions'] ?? [] as $condition) {
            $rows[] = [
                'label' => 'Điều kiện đặc biệt · '.$condition['label'],
                'spent' => $condition['actual_spend'],
                'target' => $condition['min_spend'],
                'sub' => 'Đã chi ',
            ];
        }

        return array_map(fn (array $row): array => $this->withProgress($row + ['kind' => 'condition']), $rows);
    }

    /**
     * Dòng "mốc chi tiêu theo danh mục" (vd. Shopee 10% khi chi Shopee từ 2tr) — chỉ hiển thị.
     *
     * @param  list<array{label: string, percent: string, min_spend: string, actual_spend: string}>  $thresholds
     * @return list<array<string, mixed>>
     */
    private function thresholdRows(array $thresholds): array
    {
        return array_map(fn (array $t): array => $this->withProgress([
            'kind' => 'threshold',
            'label' => 'Mốc chi '.$t['label'].' (hoàn '.$t['percent'].'%)',
            'spent' => Decimal::money($t['actual_spend']),
            'target' => Decimal::money($t['min_spend']),
            'sub' => 'Chỉ áp cho '.$t['label'].' · Đã chi ',
        ]), $thresholds);
    }

    /** @param  array<string, mixed>  $row */
    private function withProgress(array $row): array
    {
        $met = Decimal::compare($row['spent'], $row['target']) >= 0;
        $short = Decimal::clampZero(Decimal::subtract($row['target'], $row['spent']));

        // Nhãn dựng sẵn ở server để Alpine đổi được sau khi lưu giao dịch.
        return $row + [
            'met' => $met,
            'short' => $short,
            'pill_label' => $met ? 'Đã đạt' : 'Thiếu '.CreditCardMoneyFormatter::compact($short),
        ];
    }

    /**
     * "Nên làm: …" — bản PHP của khối gợi ý trong `cardHTML()` (thiết kế v3), dựng ở
     * server để lúc tải trang và dữ liệu API sau khi lưu giao dịch cùng một câu.
     *
     *   1. Ưu tiên điều kiện của thẻ CHƯA đạt (dòng đầu tiên): chi thêm phần thiếu,
     *      "điều kiện để nhận tới" = min(trần còn lại, tổng cashback còn nhận được
     *      của các danh mục).
     *   2. Không còn điều kiện thiếu ⇒ danh mục còn NHIỀU cashback nhất (bằng nhau thì
     *      danh mục cần chi ít hơn): chi thêm `room` để nhận thêm min(còn lại, trần còn lại).
     *
     * Chỉ tính danh mục có trần riêng (cần số "còn lại"). Thẻ không có trần chung thì
     * trần còn lại là vô hạn. Thẻ đã hết kỳ chi tiêu không có gợi ý (người gọi lọc).
     *
     * @param  list<array<string, mixed>>  $quotas
     * @param  list<array<string, mixed>>  $policyRows
     * @return array{kind: string, html: string}|null
     */
    private function actionTip(?array $time, ?string $tierMax, string $expected, array $quotas, array $policyRows, int $userId): ?array
    {
        $money = fn (string $v): string => e(CreditCardMoneyFormatter::money($v, $userId));
        $capLeft = $tierMax === null ? null : Decimal::clampZero(Decimal::subtract($tierMax, $expected));
        $minCap = fn (string $v): string => $capLeft === null ? $v : Decimal::min($v, $capLeft);

        $open = array_values(array_filter($quotas, fn (array $q): bool => $q['remaining'] !== null && Decimal::isPositive($q['remaining'])));
        usort($open, fn (array $a, array $b): int => Decimal::compare($b['remaining'], $a['remaining'])
            ?: (($a['room'] === null) <=> ($b['room'] === null))
            ?: Decimal::compare($a['room'] ?? '0', $b['room'] ?? '0'));
        $best = $open[0] ?? null;
        $gain = $best === null ? '0.00' : $minCap($best['remaining']);

        $unmet = null;
        foreach ($policyRows as $row) {
            if (! $row['met']) {
                $unmet = $row;
                break;
            }
        }

        $daysLeft = (int) ($time['days_left'] ?? 99);
        $when = $time !== null && $daysLeft <= 3 ? ' trong '.$daysLeft.' ngày còn lại' : ' trước khi hết kỳ';

        if ($unmet !== null) {
            $potential = $minCap(array_reduce($open, fn (string $sum, array $q): string => Decimal::add($sum, $q['remaining']), '0.00'));
            $reward = Decimal::isPositive($potential)
                ? ' — điều kiện để nhận tới <b class="gain">'.$money($potential).'</b>.'
                : ' — điều kiện để được hoàn tiền.';

            return [
                'kind' => 'condition',
                'html' => 'chi thêm <b>'.$money($unmet['short']).'</b> để đạt <b>'.e(mb_strtolower($unmet['label'])).'</b>'.$when.$reward,
            ];
        }

        if ($best !== null && $best['room'] !== null && Decimal::isPositive($gain)) {
            return [
                'kind' => 'quota',
                'html' => 'chi thêm <b>'.$money($best['room']).'</b> cho <b>'.e($best['label']).'</b>'.$when
                    .' để nhận thêm <b class="gain">'.$money($gain).'</b>.',
            ];
        }

        return null;
    }

    /**
     * Một dòng quota hoàn tiền — đọc số `CashbackQuotaService` đã tính, thêm % cho thanh.
     *
     * @param  array<string, mixed>  $rule
     * @return array<string, mixed>
     */
    private function quotaPayload(array $rule): array
    {
        $label = ($rule['target_scope'] ?? null) === 'combo'
            ? (($rule['combo_name'] ?? null) ?: (($rule['name'] ?? null) ?: 'Combo'))
            : (($rule['category_name'] ?? null) ?: (($rule['name'] ?? null) ?: 'Danh mục'));

        $hasMax = (bool) ($rule['has_cashback_max'] ?? false);
        $used = Decimal::money($rule['cashback_used_display'] ?? '0');
        $max = $hasMax ? Decimal::money($rule['cashback_max'] ?? '0') : null;
        $exhausted = (bool) ($rule['is_exhausted'] ?? false);

        return [
            'label' => $label,
            // Tỉ lệ hoàn của dải hiện tại, dạng hiển thị: "10%", "0,5%".
            'rate' => isset($rule['cashback_percent'])
                ? rtrim(rtrim(number_format((float) $rule['cashback_percent'], 2, ',', ''), '0'), ',').'%'
                : null,
            'used' => $used,
            'max' => $max,
            'has_max' => $hasMax,
            'is_exhausted' => $exhausted,
            // Thanh quota: đã dùng / trần riêng, kẹp [0, 100]. Không trần riêng ⇒ chỉ
            // tô đầy khi hết quota (không bịa mẫu số).
            'percent' => $max !== null
                ? Decimal::min(Decimal::percent($used, $max), '100.00')
                : ($exhausted ? '100.00' : '0.00'),
            'estimate' => isset($rule['spend_remaining_estimate']) ? Decimal::money($rule['spend_remaining_estimate']) : null,
            'estimate_reachable' => (bool) ($rule['spend_estimate_is_reachable'] ?? false),
            // Cashback danh mục còn nhận được (null = không có trần riêng).
            'remaining' => $max === null ? null : ($exhausted ? '0.00' : Decimal::clampZero(Decimal::subtract($max, $used))),
            // Cần chi thêm để nhận đủ — chỉ khi ước tính đạt được.
            'room' => isset($rule['spend_remaining_estimate']) && ($rule['spend_estimate_is_reachable'] ?? false)
                ? Decimal::money($rule['spend_remaining_estimate'])
                : null,
        ];
    }

    /**
     * Điều kiện hoàn tiền đặc biệt — payload `spend_qualification` đã tính sẵn.
     *
     * @param  array<string, mixed>|null  $qualification
     * @return array{conditions: list<array<string, mixed>>}|null
     */
    private function specialPayload(?array $qualification): ?array
    {
        $conditions = $qualification['conditions'] ?? [];

        if ($qualification === null || $conditions === []) {
            return null;
        }

        return [
            'conditions' => array_values(array_map(fn (array $condition): array => [
                'label' => (string) ($condition['label'] ?? ''),
                'actual_spend' => Decimal::money($condition['actual_spend'] ?? '0'),
                'min_spend' => Decimal::money($condition['min_spend'] ?? '0'),
                'met' => (bool) ($condition['met'] ?? false),
                'remaining' => Decimal::money($condition['remaining'] ?? '0'),
            ], $conditions)),
        ];
    }

    /**
     * Sao kê kỳ vừa kết thúc của thẻ.
     *
     * @param  array<string, mixed>  $statement
     * @return array<string, mixed>
     */
    private function statementPayload(array $statement): array
    {
        $payment = $statement['payment'];

        return [
            'start_label' => $statement['start_label'],
            'end_label' => $statement['end_label'],
            'cycle_label' => substr($statement['start_label'], 0, 5).' – '.substr($statement['end_label'], 0, 5),
            'period_start' => $statement['period_start'],
            'actual_spend' => $payment['actual_spend'],
            'actual_reward' => $payment['actual_reward'],
            'closing_balance' => $payment['closing_balance'],
            'minimum_payment' => $payment['minimum_payment'] ?? null,
            'data_entered' => (bool) $payment['statement_data_entered'],
            'due_line' => $payment['due_line'],
            'due_tone' => $payment['due_tone'],
            'due_label' => $payment['due_label'] ?? null,
            'due_short' => ($payment['due_label'] ?? null) === null ? null : substr($payment['due_label'], 0, 5),
            'is_paid' => (bool) $payment['is_paid'],
            'status_label' => $payment['status_label'],
            'alert' => $payment['alert'],
        ];
    }

    /**
     * "Sắp đến hạn thanh toán": kỳ vừa kết thúc CHƯA trả và đã vào cửa sổ nhắc
     * (cảnh báo `paymentState()` khác null: sắp đến hạn, hôm nay, quá hạn).
     * Sắp theo hạn gần nhất trước.
     *
     * @param  Collection<int, UserCard>  $cards
     * @param  array<int, array<string, mixed>>  $latestStatements
     * @return list<array<string, mixed>>
     */
    private function dueItems(Collection $cards, array $latestStatements): array
    {
        $items = [];

        foreach ($cards as $card) {
            $statement = $latestStatements[(int) $card->id] ?? null;
            $payment = $statement['payment'] ?? null;

            if ($payment === null || $payment['alert'] === null || $payment['is_paid']) {
                continue;
            }

            $days = (int) ($payment['days_to_due'] ?? 0);

            [$pill, $tone] = match (true) {
                $days < 0 => ['Quá hạn '.abs($days).' ngày', 'danger'],
                $days === 0 => ['Hạn hôm nay', 'danger'],
                $days <= 3 => ['Còn '.$days.' ngày', 'danger'],
                default => ['Còn '.$days.' ngày', 'warn'],
            };

            $items[] = [
                'card_id' => (int) $card->id,
                'name' => $card->name ?: 'Thẻ tín dụng',
                'last4' => $card->card_number_last4,
                'color' => $this->colorFor($card),
                'due_date' => $payment['due_date'],
                'due_label' => $payment['due_label'],
                'due_short' => $payment['due_label'] === null ? null : substr($payment['due_label'], 0, 5),
                'days_to_due' => $days,
                'pill_label' => $pill,
                'pill_tone' => $tone,
                'cycle_label' => substr($statement['start_label'], 0, 5).' – '.substr($statement['end_label'], 0, 5),
                // Dư nợ sao kê = chi tiêu thực tế − hoàn/thưởng của kỳ (số trên bảng kê).
                'closing_balance' => $payment['closing_balance'],
                'minimum_payment' => $payment['minimum_payment'] ?? null,
                'data_entered' => (bool) $payment['statement_data_entered'],
                'period_start' => $statement['period_start'],
                'mark_paid_url' => route('credit-cards.api.statements.payment.update-period', ['userCard' => $card->id]),
            ];
        }

        usort($items, fn (array $a, array $b): int => $a['days_to_due'] <=> $b['days_to_due']);

        return $items;
    }

    /**
     * "Còn cần chi X · đạt N%" / "Còn thiếu X · kỳ chi tiêu đã kết thúc" /
     * "Đã đạt mục tiêu" / "Chưa đặt mục tiêu" — theo `amount_state` của `spendingTime()`.
     *
     * @param  array<string, mixed>|null  $time
     */
    private function spendNote(?array $time, int $progressLabel, int $userId): string
    {
        $remaining = CreditCardMoneyFormatter::money($time['remaining_to_target'] ?? '0', $userId);

        return match ($time['amount_state'] ?? 'no_goal') {
            'met' => 'Đã đạt mục tiêu',
            'short' => 'Còn thiếu '.$remaining.' · kỳ chi tiêu đã kết thúc',
            'need' => 'Còn cần chi '.$remaining.' · đạt '.$progressLabel.'%',
            default => 'Chưa đặt mục tiêu',
        };
    }

    /** '12.50' → '12,5'; '3.00' → '3' (dấu phẩy thập phân, bỏ số 0 thừa). */
    private function percentLabel(string $percent, int $decimals = 2): string
    {
        $label = number_format((float) $percent, $decimals, ',', '.');

        return str_contains($label, ',') ? rtrim(rtrim($label, '0'), ',') : $label;
    }

    /** Số tiền rút gọn: ≥ 1 tỷ ⇒ "x tỷ" (3 số lẻ), còn lại "x tr" (2 số lẻ). */
    private function shortMoney(string $amount): string
    {
        $value = (float) $amount;

        [$scaled, $decimals, $unit] = abs($value) >= 1e9
            ? [$value / 1e9, 3, ' tỷ']
            : [$value / 1e6, 2, ' tr'];

        return $this->percentLabel(number_format($scaled, $decimals, '.', ''), $decimals).$unit;
    }

    private function colorFor(UserCard $card): string
    {
        return CardColor::for($card);
    }

    /**
     * Sao kê kỳ đã kết thúc gần nhất của từng thẻ, đã định dạng sẵn cho view.
     *
     * Dùng `latestCompletedBundleFor()` — chỉ đọc, KHÔNG tạo bản ghi kỳ, nên
     * thẻ chưa có kỳ nào vẫn ra khối "chưa nhập" thay vì làm sinh thêm dữ liệu
     * chỉ vì người dùng mở trang Tổng quan.
     *
     * @param  Collection<int, UserCard>  $cards
     * @return array<int, array<string, mixed>>
     */
    private function latestStatements(Collection $cards, CarbonImmutable $today, int $reminderDays): array
    {
        $out = [];

        foreach ($cards as $card) {
            $bundle = $this->statements->latestCompletedBundleFor($card, $today, $reminderDays);

            $out[(int) $card->id] = [
                'start_label' => $bundle['start']->format('d/m/Y'),
                'end_label' => $bundle['end']->format('d/m/Y'),
                // Định danh kỳ cho "Đánh dấu đã trả" (endpoint theo KỲ, tạo dòng nếu chưa có).
                'period_start' => $bundle['start']->toDateString(),
                'due_date' => $bundle['due_date']?->toDateString(),
                'due_label' => $bundle['due_date']?->format('d/m/Y'),
                'has_statement' => $bundle['statement'] !== null,
                // Trạng thái thanh toán + nhắc, resolve bằng ĐÚNG bộ của màn Sao kê
                // (`CreditCardStatementService::paymentState()`), lấy hạn của kỳ ĐÃ
                // KẾT THÚC GẦN NHẤT — Tổng quan không tự so sánh ngày.
                'payment' => $bundle['payment'],
            ];
        }

        return $out;
    }

    /**
     * Ranh giới kỳ sao kê hiện tại của từng thẻ, khoá theo `user_card_id`.
     *
     * `currentBoundaries()` CHỈ TÍNH TOÁN theo `statement_day`, không truy vấn và
     * không tạo bản ghi.
     *
     * @param  Collection<int, UserCard>  $cards
     * @return array<int, array{start: string, end: string}>
     */
    private function periodBounds(Collection $cards, CarbonImmutable $today): array
    {
        $bounds = [];

        foreach ($cards as $card) {
            [$start, $end] = $this->periods->currentBoundaries($card, $today);

            $bounds[(int) $card->id] = [
                'start' => $start->toDateString(),
                'end' => $end->toDateString(),
            ];
        }

        return $bounds;
    }

    /**
     * THỜI GIAN CHI TIÊU của kỳ sao kê hiện tại, khoá theo `user_card_id`.
     *
     *   - Ngày BẮT ĐẦU  = đầu kỳ sao kê hiện tại ({@see StatementPeriodService::currentBoundaries()}).
     *   - Ngày KẾT THÚC = hạn chót chi tiêu của thẻ nếu có
     *     ({@see UserCard::spendingDeadlineFor()}, tự kẹp ngày cuối tháng), ngược
     *     lại là ngày cuối kỳ sao kê.
     *
     * Số ngày đếm theo ngày lịch, không âm: quá hạn ⇒ 0; đúng ngày hạn ⇒ 0 kèm
     * "Hạn chót hôm nay". Số tiền còn cần chi = max(0, desired_spend − spent) trên
     * chuỗi VND gốc (`Decimal`), không dùng số đã floor theo đơn vị hiển thị.
     *
     * @param  Collection<int, UserCard>  $cards
     * @param  array<int, array<string, mixed>>  $cardMetrics
     * @return array<int, array{
     *     range_label: string,
     *     days_label: string,
     *     is_overdue: bool,
     *     days_left: int,
     *     has_goal: bool,
     *     amount_state: string,
     *     remaining_to_target: string
     * }>
     */
    private function spendingTime(Collection $cards, array $cardMetrics, CarbonImmutable $today): array
    {
        $out = [];
        $todayDay = $today->startOfDay();

        foreach ($cards as $card) {
            [$start, $end] = $this->periods->currentBoundaries($card, $today);

            $deadline = CarbonImmutable::instance($card->spendingDeadlineFor($end) ?? $end)->startOfDay();

            $isOverdue = $todayDay->greaterThan($deadline);
            $isDueToday = $todayDay->equalTo($deadline);
            $daysLeft = ($isOverdue || $isDueToday) ? 0 : (int) $todayDay->diffInDays($deadline);

            if ($isOverdue) {
                $daysLabel = 'Đã hết hạn chi tiêu';
            } elseif ($isDueToday) {
                $daysLabel = 'Hạn chót hôm nay';
            } else {
                $daysLabel = 'Còn '.$daysLeft.' ngày';
            }

            $metrics = $cardMetrics[(int) $card->id] ?? null;
            $hasGoal = (bool) ($metrics['has_goal'] ?? false);

            $remaining = '0.00';

            if ($hasGoal) {
                $remaining = Decimal::clampZero(Decimal::subtract(
                    Decimal::money($metrics['desired_spend'] ?? '0'),
                    Decimal::money($metrics['spent'] ?? '0'),
                ));
            }

            if (! $hasGoal) {
                $amountState = 'no_goal';
            } elseif (! Decimal::isPositive($remaining)) {
                $amountState = 'met';
            } elseif ($isOverdue) {
                // Đã quá hạn mà chưa đạt: nói "còn thiếu" — KHÔNG mời chi tiếp
                // trong kỳ đã khép lại.
                $amountState = 'short';
            } else {
                $amountState = 'need';
            }

            $out[(int) $card->id] = [
                'range_label' => $start->format('d/m').' – '.$deadline->format('d/m'),
                'days_label' => $daysLabel,
                'is_overdue' => $isOverdue,
                'days_left' => $daysLeft,
                'has_goal' => $hasGoal,
                'amount_state' => $amountState,
                'remaining_to_target' => $remaining,
            ];
        }

        return $out;
    }
}
