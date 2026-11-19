<?php

namespace App\Services\CreditCard;

use App\Models\CreditCard\CreditCardStatement;
use App\Models\CreditCard\CumulativeSpendUpdate;
use App\Models\CreditCard\PolicyMccProfile;
use App\Models\CreditCard\Transaction;
use App\Models\CreditCard\UserCard;
use App\Support\CreditCard\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * CreditCardCumulativeSpendService — MỐC CHI TIÊU LŨY KẾ + tiến độ tới ngưỡng miễn
 * phí thường niên của một thẻ.
 *
 * ---------------------------------------------------------------------------
 * BÀI TOÁN
 * ---------------------------------------------------------------------------
 * Điều kiện miễn phí thường niên của ngân hàng thường tính theo TỔNG chi tiêu
 * trong NĂM, không phải theo kỳ sao kê. Module chỉ biết chắc chi tiêu trong KỲ
 * HIỆN TẠI (SUM giao dịch gắn `statement_period_id` của kỳ đó). Vì vậy user tự
 * khai MỐC LŨY KẾ KỲ TRƯỚC (`cumulative_spend_baseline`), và hệ thống cộng thêm
 * chi tiêu kỳ hiện tại để ra tiến độ.
 *
 * ---------------------------------------------------------------------------
 * GIỚI HẠN — KHÔNG KHẲNG ĐỊNH "ĐỦ ĐIỀU KIỆN MIỄN PHÍ"
 * ---------------------------------------------------------------------------
 * Con số ở đây là TIẾN ĐỘ theo dữ liệu user tự khai, KHÔNG phải phán quyết của
 * ngân hàng: chi tiêu "đủ điều kiện" còn tuỳ loại trừ MCC/giao dịch, kỳ đối chiếu
 * và quy định từng sản phẩm. Service chỉ trả `reached`/`remaining` như một chỉ
 * báo trung tính; tầng hiển thị phải nói rõ điều này, không tự kết luận thay ngân
 * hàng.
 *
 * ---------------------------------------------------------------------------
 * CHỈ ĐỌC KỲ, KHÔNG TẠO
 * ---------------------------------------------------------------------------
 * Chi tiêu kỳ hiện tại lấy qua `StatementPeriodService::findForDate()` — mở trang
 * KHÔNG được sinh bản ghi kỳ. Kỳ chưa có bản ghi ⇒ chi tiêu kỳ này = 0.
 *
 * ---------------------------------------------------------------------------
 * NGÀY MỐC DO HỆ THỐNG XÁC ĐỊNH, KHÔNG DO NGƯỜI DÙNG CHỌN
 * ---------------------------------------------------------------------------
 * Mốc lũy kế gắn với "hết kỳ trước". Ngày của mốc KHÔNG nhận từ input: nó lấy
 * từ ngày chốt sao kê (kỳ trước) của CHÍNH thẻ, suy bằng
 * `StatementPeriodService::completedBoundaries()` — cùng công thức với kỳ hiện
 * tại nên luôn khớp. Nhờ vậy mốc và ngày luôn đi cặp; khi kỳ chuyển sang kỳ mới,
 * mốc cũ KHÔNG bị cộng trùng cũng không bị mất (ngày đã lưu giữ nguyên ý nghĩa).
 *
 * Mọi phép tính tiền đi qua `Decimal` (bcmath), không qua `float`.
 */
class CreditCardCumulativeSpendService
{
    /** @var array<int, string|null> template_id ⇒ "chi tiêu cần đạt" mặc định (đã nạp gộp) */
    private array $systemThresholdMemo = [];

    /** @var array<string, string> "cardId:periodId" ⇒ tổng chi tiêu kỳ (đã nạp gộp) */
    private array $periodSpendMemo = [];

    public function __construct(
        private readonly StatementPeriodService $periods,
    ) {}

    /**
     * Nạp gộp dữ liệu cho cả danh sách thẻ trước khi gọi {@see row()} từng thẻ: mặc định
     * "chi tiêu cần đạt" của các mẫu chính sách và chi tiêu kỳ hiện tại — 2 truy vấn thay
     * vì 2 truy vấn MỖI thẻ. Chỉ đọc; kết quả y hệt cách đọc từng thẻ.
     *
     * @param  iterable<UserCard>  $cards
     */
    public function prime(iterable $cards, CarbonImmutable $today): void
    {
        $cards = collect($cards);

        $templateIds = $cards->map(fn (UserCard $card) => $card->currentPolicy?->template_id)
            ->filter()->map(fn ($id): int => (int) $id)->unique()->values();

        if ($templateIds->isNotEmpty()) {
            $byTemplate = PolicyMccProfile::query()
                ->whereIn('policy_template_id', $templateIds)
                ->whereNotNull('annual_spend_for_annual_fee_waiver')
                ->get(['policy_template_id', 'annual_spend_for_annual_fee_waiver'])
                ->groupBy('policy_template_id');

            foreach ($templateIds as $templateId) {
                $this->systemThresholdMemo[$templateId] = $this->pickSystemThreshold(
                    ($byTemplate->get($templateId) ?? collect())->pluck('annual_spend_for_annual_fee_waiver')
                );
            }
        }

        $periodIds = [];
        foreach ($cards as $card) {
            $period = $this->periods->findForDate($card, $today);
            if ($period !== null) {
                $periodIds[(int) $card->id] = (int) $period->id;
                $this->periodSpendMemo[$card->id.':'.$period->id] = '0.00';
            }
        }

        if ($periodIds !== []) {
            $sums = Transaction::query()
                ->whereIn('user_card_id', array_keys($periodIds))
                ->whereIn('statement_period_id', array_values($periodIds))
                ->groupBy('user_card_id', 'statement_period_id')
                ->selectRaw('user_card_id, statement_period_id, SUM(amount) as total')
                ->get();

            foreach ($sums as $sum) {
                $key = $sum->user_card_id.':'.$sum->statement_period_id;
                if (array_key_exists($key, $this->periodSpendMemo)) {
                    $this->periodSpendMemo[$key] = Decimal::money($sum->total);
                }
            }
        }
    }

    /**
     * Một hàng dữ liệu của tab "Phí thường niên và chi tiêu tích lũy".
     *
     * Trả số thô (chuỗi `decimal` 2 chữ số) + ngày ISO; tầng view/JS lo định dạng
     * tiền. KHÔNG trả tổng "đủ điều kiện miễn phí" — chỉ là tiến độ theo dữ liệu
     * user khai.
     *
     * @return array<string, mixed>
     */
    public function row(UserCard $card, CarbonImmutable $today): array
    {
        [$start, $end] = $this->periods->currentBoundaries($card, $today);
        [$previousStart, $previousEnd] = $this->periods->completedBoundaries($card, $today);

        $spend = $this->currentPeriodSpend($card, $today);

        // Cửa sổ phí thường niên KẾ TIẾP: ngày (ISO) + số ngày còn lại theo NGÀY
        // LỊCH ở múi giờ Việt Nam (`config('app.timezone')`). Chỉ tính theo ngày,
        // bỏ giờ/phút; ngày đã qua ⇒ số ngày là null (không bao giờ âm).
        $nextFeeDate = $card->next_annual_fee_date;
        $nextFeeIso = $nextFeeDate?->toDateString();
        $vnToday = $today->setTimezone(config('app.timezone'))->startOfDay();

        if ($nextFeeDate === null) {
            $feeStatus = 'unknown';
            $feeDays = null;
        } else {
            $feeDay = CarbonImmutable::parse($nextFeeIso, config('app.timezone'))->startOfDay();

            if ($feeDay->equalTo($vnToday)) {
                $feeStatus = 'today';
                $feeDays = 0;
            } elseif ($feeDay->lessThan($vnToday)) {
                $feeStatus = 'past';
                $feeDays = null;
            } else {
                $feeStatus = 'upcoming';
                $feeDays = (int) $vnToday->diffInDays($feeDay);
            }
        }

        $baseline = $card->cumulative_spend_baseline === null
            ? null
            : Decimal::money($card->cumulative_spend_baseline);

        // "Chi tiêu cần đạt": số user tự đặt trên thẻ; chưa đặt thì dùng mặc định theo
        // thông tin hệ thống của ngân hàng (hồ sơ MCC của chính sách thẻ đang dùng).
        $ownThreshold = $card->annual_fee_waiver_spend === null
            ? null
            : Decimal::money($card->annual_fee_waiver_spend);
        $systemThreshold = $this->systemThresholdFor($card);
        $threshold = $ownThreshold ?? $systemThreshold;
        $thresholdSource = $ownThreshold !== null ? 'user' : ($systemThreshold !== null ? 'system' : null);

        // Ngày đã lưu của mốc (nếu có). Đây là "sự thật" của mốc: khi kỳ chuyển
        // sang kỳ mới, ngày này KHÔNG đổi, nên mốc và ngày luôn khớp nhau.
        $storedDate = $card->cumulative_spend_baseline_date;

        // Các kỳ ĐÃ CHỐT nằm giữa ngày mốc và kỳ hiện tại. Trước đây lũy kế chỉ là
        // mốc + kỳ hiện tại, nên qua kỳ mới thì kỳ vừa chốt rơi mất khỏi con số.
        $gap = $baseline === null
            ? ['amount' => '0.00', 'periods' => []]
            : $this->closedSpendSince($card, $today, $storedDate === null ? null : CarbonImmutable::instance($storedDate));

        // Lũy kế tính đến HẾT KỲ VỪA CHỐT = mốc đã khai + các kỳ đã chốt sau ngày mốc. Đây là
        // con số user nhìn thấy ở "Chi tiêu lũy kế tính đến hết kỳ trước" (ngày = ngày chốt kỳ
        // trước hiện tại), để mốc khai từ kỳ cũ không bị hiểu là "chỉ tính tới ngày cũ".
        $throughPrevious = $baseline === null ? null : Decimal::add($baseline, $gap['amount']);
        $cumulative = $throughPrevious === null ? null : Decimal::add($throughPrevious, $spend);

        // Nhãn hiển thị: ưu tiên ngày đã lưu; mốc chưa có ngày (dữ liệu cũ) thì
        // lấy ngày chốt kỳ trước hiện tại làm gợi ý. Thẻ chưa đủ cấu hình kỳ ⇒
        // không có ngày (không tự đặt ngày giả).
        $referenceDate = $storedDate
            ?? ($this->hasPeriodConfiguration($card) ? $previousEnd : null);

        $hasProgress = $baseline !== null && $threshold !== null && Decimal::isPositive($threshold);

        $reached = $hasProgress && Decimal::compare($cumulative, $threshold) >= 0;

        return [
            'id' => (int) $card->id,
            'name' => $card->name,
            'bank' => $card->bank?->name,
            'card_number_last4' => $card->card_number_last4,
            'annual_fee' => $card->annual_fee === null ? null : Decimal::money($card->annual_fee),
            'threshold' => $threshold,
            // Nguồn của ngưỡng: user (tự đặt) | system (mặc định theo ngân hàng) | null (chưa có).
            // Ô nhập chỉ nạp sẵn số user đã đặt; số hệ thống hiện làm gợi ý để không bị "đóng băng".
            'threshold_source' => $thresholdSource,
            'threshold_own' => $ownThreshold,
            'threshold_system' => $systemThreshold,
            'next_annual_fee_date' => $nextFeeIso,
            // Số ngày còn lại tới ngày tính phí (theo ngày lịch VN): null khi đã
            // qua ngày hoặc chưa khai. `next_annual_fee_status`:
            //   unknown | today | past | upcoming.
            'next_annual_fee_days' => $feeDays,
            'next_annual_fee_status' => $feeStatus,
            'baseline' => $baseline,
            // Ngày mốc đã lưu (ISO) — chỉ để tra cứu/lịch sử. Nhãn hiển thị dùng
            // `baseline_date_label` bên dưới.
            'baseline_date' => $storedDate?->toDateString(),
            'baseline_date_label' => $referenceDate?->format('d/m/Y'),
            'baseline_date_source' => $storedDate !== null
                ? 'saved'
                : ($referenceDate !== null ? 'previous_period' : 'unknown'),
            'note' => $card->cumulative_spend_note,
            'period' => [
                'start' => $start->toDateString(),
                'end' => $end->toDateString(),
                'start_label' => $start->format('d/m/Y'),
                'end_label' => $end->format('d/m/Y'),
            ],
            // Ngày chốt sao kê của KỲ TRƯỚC — nguồn của ngày mốc. Kèm bản định
            // dạng `d/m/Y` để view in thẳng.
            'previous_period' => [
                'start' => $previousStart->toDateString(),
                'end' => $previousEnd->toDateString(),
                'start_label' => $previousStart->format('d/m/Y'),
                'end_label' => $previousEnd->format('d/m/Y'),
            ],
            // Chi tiêu KỲ HIỆN TẠI — chỉ đọc, khoá `period_spend` để không trùng
            // tên với khái niệm "chi tiêu đủ điều kiện" của engine cashback.
            'period_spend' => $spend,
            // Chi tiêu các kỳ đã chốt SAU ngày mốc (chưa nằm trong mốc), cũ → mới.
            'closed_spend' => $gap['amount'],
            'closed_periods' => $gap['periods'],
            'through_previous' => $throughPrevious,
            'through_previous_label' => $this->hasPeriodConfiguration($card) ? $previousEnd->format('d/m/Y') : null,
            'cumulative' => $cumulative,
            'progress_percent' => $hasProgress ? (float) Decimal::percent($cumulative, $threshold) : null,
            // Số tiền còn thiếu = ngưỡng − tổng lũy kế, TỐI THIỂU bằng 0 (vượt
            // ngưỡng ⇒ 0). Chỉ có khi đã hội đủ mốc + ngưỡng dương; thiếu dữ liệu
            // ⇒ null để tầng hiển thị nói "chưa đủ dữ liệu", KHÔNG giả định 0.
            'remaining' => $hasProgress ? Decimal::clampZero(Decimal::subtract($threshold, $cumulative)) : null,
            'reached' => $reached,
        ];
    }

    /**
     * Cập nhật mốc lũy kế kỳ trước của thẻ và GHI LẠI một dòng nhật ký.
     *
     * Trong MỘT transaction: chụp giá trị cũ → ghi giá trị mới → ghi nhật ký. Nếu
     * bước nào lỗi, mốc và nhật ký không thể lệch nhau.
     *
     * `user_id` do controller truyền từ `auth()->id()`, KHÔNG lấy từ request. Ngày
     * mốc cũng do server suy từ kỳ sao kê của thẻ, KHÔNG nhận từ input.
     *
     * @param  array<string, mixed>  $attributes  `cumulative_spend_baseline` (bắt
     *                                            buộc), `cumulative_spend_note` (tuỳ chọn), `annual_fee_waiver_spend` (tuỳ
     *                                            chọn: "Chi tiêu cần đạt"; khoá có mặt mà rỗng ⇒ bỏ số đã đặt, quay về mặc định hệ thống)
     *
     * @throws InvalidArgumentException khi mốc thiếu/không phải số/âm
     */
    public function update(UserCard $card, int $userId, array $attributes, ?CarbonImmutable $today = null): UserCard
    {
        $baseline = $this->normalizeBaseline($attributes['cumulative_spend_baseline'] ?? null);
        $note = $this->normalizeNote($attributes['cumulative_spend_note'] ?? null);
        $hasThreshold = array_key_exists('annual_fee_waiver_spend', $attributes);
        $threshold = $hasThreshold ? $this->normalizeThreshold($attributes['annual_fee_waiver_spend']) : null;

        $old = $card->cumulative_spend_baseline;
        $oldIso = $old === null ? null : Decimal::money($old);

        // Mốc KHÔNG đổi (chỉ sửa ghi chú / chi tiêu cần đạt) ⇒ giữ nguyên ngày mốc đã lưu.
        // Nếu đóng dấu lại bằng ngày chốt kỳ trước mới nhất thì các kỳ đã chốt kể từ lần khai
        // trước sẽ bị coi là "đã nằm trong mốc" và rơi mất khỏi lũy kế. Mốc đổi ⇒ user đang
        // khai số mới tính đến hết kỳ trước nên ngày do server suy lại như bình thường.
        $baselineUnchanged = $oldIso !== null
            && $card->cumulative_spend_baseline_date !== null
            && Decimal::compare($oldIso, $baseline) === 0;

        $date = $baselineUnchanged
            ? $card->cumulative_spend_baseline_date->toDateString()
            : $this->baselineDateFor($card, $today ?? CarbonImmutable::now());

        return DB::connection('creditcard')->transaction(function () use ($card, $userId, $baseline, $date, $note, $oldIso, $baselineUnchanged, $hasThreshold, $threshold): UserCard {
            $card->forceFill([
                'cumulative_spend_baseline' => $baseline,
                'cumulative_spend_baseline_date' => $date,
                'cumulative_spend_note' => $note,
            ]);

            if ($hasThreshold) {
                $card->annual_fee_waiver_spend = $threshold;
            }

            $card->save();

            // Nhật ký chỉ ghi khi MỐC thay đổi (đổi riêng chi tiêu cần đạt/ghi chú không tạo dòng).
            if (! $baselineUnchanged) {
                CumulativeSpendUpdate::create([
                    'user_card_id' => $card->id,
                    'user_id' => $userId,
                    'old_baseline' => $oldIso,
                    'new_baseline' => $baseline,
                    'baseline_date' => $date,
                    'note' => $note,
                ]);
            }

            return $card->refresh()->loadMissing('bank');
        });
    }

    /**
     * Tổng chi tiêu của KỲ HIỆN TẠI, chỉ đọc.
     *
     * Kỳ lấy bằng `findForDate()` (KHÔNG tạo): kỳ chưa có bản ghi ⇒ 0.
     */
    private function currentPeriodSpend(UserCard $card, CarbonImmutable $today): string
    {
        $period = $this->periods->findForDate($card, $today);

        if ($period === null) {
            return '0.00';
        }

        $memoKey = $card->id.':'.$period->id;
        if (array_key_exists($memoKey, $this->periodSpendMemo)) {
            return $this->periodSpendMemo[$memoKey];
        }

        $total = Transaction::query()
            ->where('user_card_id', $card->id)
            ->where('statement_period_id', $period->id)
            ->sum('amount');

        return Decimal::money($total);
    }

    /**
     * Chi tiêu các kỳ đã chốt có ngày kết thúc SAU `$baselineDate`, tức phần mốc chưa
     * bao gồm. Mỗi kỳ ưu tiên số trên SAO KÊ ngân hàng (đã nhập), chưa nhập thì cộng
     * giao dịch của kỳ. Kỳ đi theo RANH GIỚI chu kỳ hiện tại của thẻ (`findByBoundaries`)
     * nên kỳ mồ côi sau khi đổi ngày sao kê không bị cộng trùng. Chỉ đọc, không tạo kỳ.
     *
     * @return array{amount: string, periods: list<array{start_label: string, end_label: string, amount: string, source: string}>}
     */
    private function closedSpendSince(UserCard $card, CarbonImmutable $today, ?CarbonImmutable $baselineDate): array
    {
        if ($baselineDate === null) {
            return ['amount' => '0.00', 'periods' => []];
        }

        $total = '0.00';
        $periods = [];
        [$start, $end] = $this->periods->completedBoundaries($card, $today);

        // Chặn vòng lặp: mốc quá cũ thì chỉ lùi tối đa 24 kỳ.
        for ($i = 0; $i < 24 && $end->greaterThan($baselineDate->endOfDay()); $i++) {
            $period = $this->periods->findByBoundaries($card, $start, $end);
            $statement = $period === null ? null : CreditCardStatement::query()
                ->where('user_card_id', $card->id)
                ->where('statement_period_id', $period->id)
                ->first();

            $statementSpend = $statement === null ? null : Decimal::money($statement->actual_spend);

            if ($statementSpend !== null && Decimal::isPositive($statementSpend)) {
                [$amount, $source] = [$statementSpend, 'statement'];
            } else {
                $amount = $period === null ? '0.00' : Decimal::money(Transaction::query()
                    ->where('user_card_id', $card->id)
                    ->where('statement_period_id', $period->id)
                    ->sum('amount'));
                $source = 'transactions';
            }

            $total = Decimal::add($total, $amount);
            array_unshift($periods, [
                'start_label' => $start->format('d/m/Y'),
                'end_label' => $end->format('d/m/Y'),
                'amount' => $amount,
                'source' => $source,
            ]);

            [$start, $end] = $this->periods->boundariesForDate($card, $start->subDay());
        }

        return ['amount' => $total, 'periods' => $periods];
    }

    private function normalizeBaseline(mixed $value): string
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            throw new InvalidArgumentException('Vui lòng nhập chi tiêu lũy kế tính đến hết kỳ trước.');
        }

        $amount = (float) $value;

        if ($amount < 0) {
            throw new InvalidArgumentException('Chi tiêu lũy kế tính đến hết kỳ trước không được âm.');
        }

        return number_format($amount, 2, '.', '');
    }

    /**
     * Ngày chốt sao kê của KỲ TRƯỚC, dùng làm ngày mốc — KHÔNG lấy từ input.
     *
     * Suy từ chu kỳ sao kê của thẻ (`completedBoundaries`) nên luôn khớp với
     * `period_spend` và không phụ thuộc ngày hiện tại. Thẻ chưa đủ cấu hình kỳ ⇒
     * null (không tự đặt ngày giả).
     */
    private function baselineDateFor(UserCard $card, CarbonImmutable $today): ?string
    {
        if (! $this->hasPeriodConfiguration($card)) {
            return null;
        }

        [, $previousEnd] = $this->periods->completedBoundaries($card, $today);

        return $previousEnd->toDateString();
    }

    /**
     * Thẻ có đủ cấu hình để suy ra kỳ sao kê không — cùng quy ước với
     * `CreditCardCardSortService::hasPeriodConfiguration()`: có
     * `statement_period_start` (nguồn chuẩn) HOẶC `statement_day` (fallback) là đủ.
     */
    private function hasPeriodConfiguration(UserCard $card): bool
    {
        return $card->statement_period_start !== null
            || $card->statement_day !== null;
    }

    /**
     * "Chi tiêu cần đạt" do user đặt: rỗng ⇒ null (dùng lại mặc định hệ thống); số âm/không phải số là lỗi.
     */
    private function normalizeThreshold(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_numeric($value) || (float) $value < 0) {
            throw new InvalidArgumentException('Chi tiêu cần đạt không hợp lệ.');
        }

        return Decimal::money($value);
    }

    /**
     * Mặc định "chi tiêu cần đạt" theo thông tin hệ thống từ ngân hàng: mức chi tiêu miễn phí
     * thường niên trong hồ sơ MCC của mẫu chính sách thẻ đang dùng. Chỉ trả số khi các hồ sơ
     * của mẫu đó có ĐÚNG MỘT giá trị (nhiều giá trị khác nhau ⇒ không đoán, trả null). Chỉ đọc.
     */
    private function systemThresholdFor(UserCard $card): ?string
    {
        $templateId = $card->currentPolicy?->template_id;

        if ($templateId === null) {
            return null;
        }

        if (array_key_exists((int) $templateId, $this->systemThresholdMemo)) {
            return $this->systemThresholdMemo[(int) $templateId];
        }

        return $this->pickSystemThreshold(PolicyMccProfile::query()
            ->where('policy_template_id', $templateId)
            ->whereNotNull('annual_spend_for_annual_fee_waiver')
            ->pluck('annual_spend_for_annual_fee_waiver'));
    }

    /** Đúng MỘT giá trị dương khác nhau ⇒ dùng; không có hoặc nhiều giá trị khác nhau ⇒ null. */
    private function pickSystemThreshold(\Illuminate\Support\Collection $raw): ?string
    {
        $values = $raw->map(fn ($v): string => Decimal::money($v))->unique()->values();

        return $values->count() === 1 && Decimal::isPositive($values[0]) ? $values[0] : null;
    }

    private function normalizeNote(mixed $value): ?string
    {
        $note = trim((string) ($value ?? ''));

        return $note === '' ? null : $note;
    }
}
