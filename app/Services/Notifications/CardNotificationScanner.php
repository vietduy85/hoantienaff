<?php

namespace App\Services\Notifications;

use App\Models\CreditCard\CreditCardStatement;
use App\Models\CreditCard\UserCard;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\CreditCard\CreditCardCumulativeSpendService;
use App\Services\CreditCard\CreditCardOverviewService;
use App\Services\CreditCard\CreditCardUserSettingService;
use App\Services\CreditCard\StatementPeriodService;
use App\Support\CreditCard\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

/**
 * Thông báo thẻ tín dụng (chạy tối đa 1 lần/ngày/user khi user mở web — xem UserNotificationSync):
 *  B1 sắp đến hạn thanh toán (theo "số ngày nhắc" user cài, bỏ qua kỳ đã đánh dấu "đã thanh toán"),
 *  B2 sắp chốt sao kê (≤ 3 ngày) kèm số còn thiếu để đạt chi tiêu tối thiểu,
 *  B4 sắp tính phí thường niên (mốc 30 ngày và 7 ngày) kèm số còn thiếu để được miễn phí.
 * CHỈ ĐỌC: mọi ngày/kỳ tính bằng StatementPeriodService, số tiền lấy từ đúng các service mà
 * trang Tổng quan / Sao kê đang dùng nên không lệch với màn hình.
 */
class CardNotificationScanner
{
    public const CLOSE_SOON_DAYS = 3;

    /** Mốc nhắc phí thường niên (ngày còn lại), lớn → nhỏ. */
    public const FEE_STAGES = [30, 7];

    public function __construct(
        private readonly StatementPeriodService $periods,
        private readonly CreditCardOverviewService $overview,
        private readonly CreditCardCumulativeSpendService $cumulative,
        private readonly CreditCardUserSettingService $settings,
    ) {}

    public function sync(User $user, UserNotificationSync $sink, ?CarbonImmutable $today = null): void
    {
        $today ??= CarbonImmutable::today();

        $cards = UserCard::query()
            ->where('user_id', $user->id)
            ->where('status', UserCard::STATUS_ACTIVE)
            ->orderBy('sort_order')
            ->get();

        if ($cards->isEmpty()) {
            return;
        }

        $overviewCards = null; // chỉ tính Tổng quan khi có thẻ sắp chốt kỳ (tốn truy vấn)
        $reminderDays = null;
        $closing = []; // B2 gom theo ngày chốt

        foreach ($cards as $card) {
            $label = $this->label($card);
            $hasPeriod = $card->statement_period_start !== null || $card->statement_day !== null;

            // B1 — hạn thanh toán gần nhất chưa qua, nhắc trước theo cài đặt "số ngày nhắc" của user
            // (Cài đặt thẻ; tắt nhắc ⇒ 0 ⇒ chỉ báo đúng ngày đến hạn — cùng quy ước trang Sao kê).
            if ($hasPeriod && $card->payment_due_day !== null) {
                [$due, $start, $end] = $this->nextDue($card, $today);
                $days = $due !== null ? (int) $today->diffInDays($due) : null;
                $reminderDays ??= $this->settings->effectiveReminderDaysFor((int) $user->id);

                if ($days !== null && $days <= $reminderDays && ! $this->isPaid($card, $start, $end)) {
                    $sink->put($user, 'card-due:'.$card->id.':'.$due->toDateString(), [
                        'category' => UserNotification::CATEGORY_CARD,
                        'kind' => 'card_payment_due',
                        'icon' => '⏰',
                        'title' => 'Thẻ '.$label.' đến hạn thanh toán ngày '.$due->format('d/m'),
                        'body' => ($days === 0 ? 'Hôm nay là hạn thanh toán.' : 'Còn '.$days.' ngày.')
                            .' Thanh toán đúng hạn để tránh phí phạt và lãi.',
                        'url' => route('credit-cards.statements'),
                    ], Carbon::now());
                }
            }

            // B2 — sắp chốt sao kê kỳ hiện tại: gom theo NGÀY CHỐT, phát sau vòng lặp (1 dòng/ngày).
            if ($hasPeriod) {
                [, $end] = $this->periods->currentBoundaries($card, $today);
                $days = (int) $today->diffInDays($end->startOfDay());

                if ($end->greaterThanOrEqualTo($today) && $days <= self::CLOSE_SOON_DAYS) {
                    $overviewCards ??= $this->overview->forPage((int) $user->id)['cards'];
                    $info = $overviewCards[(int) $card->id] ?? null;
                    $missing = null;

                    if ($info !== null && ($info['has_minimum'] ?? false) && ! ($info['meets_minimum'] ?? true)) {
                        $missing = [
                            Decimal::clampZero(Decimal::subtract($info['minimum_spend'], $info['spent'])),
                            $info['minimum_spend'],
                        ];
                    }

                    $closing[$end->toDateString()] ??= ['end' => $end, 'days' => $days, 'cards' => []];
                    $closing[$end->toDateString()]['cards'][] = ['label' => $label, 'missing' => $missing];
                }
            }

            // B4 — sắp tính phí thường niên.
            if ($card->next_annual_fee_date !== null) {
                $feeDate = CarbonImmutable::parse($card->next_annual_fee_date)->startOfDay();
                $days = $feeDate->greaterThanOrEqualTo($today) ? (int) $today->diffInDays($feeDate) : null;
                $stage = null;

                foreach (self::FEE_STAGES as $s) {
                    if ($days !== null && $days <= $s) {
                        $stage = $s; // mốc nhỏ nhất đã chạm
                    }
                }

                if ($stage !== null) {
                    $row = $this->cumulative->row($card, $today);
                    $fee = $row['annual_fee'] ?? null;
                    $body = $fee !== null && Decimal::isPositive($fee) ? 'Phí thường niên '.UserNotificationSync::money($fee).'.' : '';

                    if (($row['reached'] ?? false) === true) {
                        $body .= ' Bạn đã đạt mức chi tiêu để miễn phí — nên xác nhận lại với ngân hàng.';
                    } elseif (($row['remaining'] ?? null) !== null) {
                        $body .= ' Còn thiếu '.UserNotificationSync::money($row['remaining']).' chi tiêu để được miễn phí.';
                    }

                    $sink->put($user, 'card-fee:'.$card->id.':'.$feeDate->toDateString().':'.$stage, [
                        'category' => UserNotification::CATEGORY_CARD,
                        'kind' => 'card_annual_fee',
                        'icon' => '📅',
                        'title' => 'Thẻ '.$label.' tính phí thường niên ngày '.$feeDate->format('d/m/Y')
                            .($days === 0 ? ' (hôm nay)' : ' (còn '.$days.' ngày)'),
                        'body' => trim($body) !== '' ? trim($body) : null,
                        'url' => route('credit-cards.statements'),
                    ], Carbon::now());
                }
            }
        }

        foreach ($closing as $date => $group) {
            $sink->put($user, 'card-close:'.$date, $this->closingNotice($group), Carbon::now(), refresh: true);
        }
    }

    /**
     * Một dòng cho mọi thẻ chốt cùng ngày. Một thẻ ⇒ giữ câu cũ; nhiều thẻ ⇒ "N thẻ chốt sao kê…",
     * liệt kê thẻ còn thiếu chi tiêu tối thiểu trước, các thẻ còn lại sau.
     *
     * @param  array{end: CarbonImmutable, days: int, cards: list<array{label: string, missing: ?array{0: string, 1: string}}>}  $group
     * @return array<string, mixed>
     */
    private function closingNotice(array $group): array
    {
        $when = ' chốt sao kê ngày '.$group['end']->format('d/m').($group['days'] === 0 ? ' (hôm nay)' : ' (còn '.$group['days'].' ngày)');
        $cards = $group['cards'];
        $short = array_values(array_filter($cards, fn ($c) => $c['missing'] !== null));
        $rest = array_values(array_filter($cards, fn ($c) => $c['missing'] === null));

        if (count($cards) === 1) {
            $c = $cards[0];
            $title = 'Thẻ '.$c['label'].$when;
            $body = $c['missing'] !== null
                ? 'Còn thiếu '.UserNotificationSync::money($c['missing'][0]).' để đạt chi tiêu tối thiểu '
                    .UserNotificationSync::money($c['missing'][1]).' của kỳ này.'
                : 'Nhập đủ giao dịch trước ngày chốt để theo dõi hoàn tiền chính xác.';
        } else {
            $title = count($cards).' thẻ'.$when;
            $parts = [];
            if ($short !== []) {
                $parts[] = 'Còn thiếu chi tiêu tối thiểu: '.implode('; ', array_map(
                    fn ($c) => $c['label'].' '.UserNotificationSync::money($c['missing'][0]), $short)).'.';
            }
            if ($rest !== []) {
                $names = array_map(fn ($c) => $c['label'], $rest);
                $shown = array_slice($names, 0, 5);
                $parts[] = ($short !== [] ? 'Thẻ khác: ' : 'Gồm: ').implode(', ', $shown)
                    .(count($names) > 5 ? ' và '.(count($names) - 5).' thẻ khác' : '').'.';
            }
            $parts[] = 'Nhập đủ giao dịch trước ngày chốt.';
            $body = implode(' ', $parts);
        }

        return [
            'category' => UserNotification::CATEGORY_CARD,
            'kind' => 'card_statement_closing',
            'icon' => '🧾',
            'title' => $title,
            'body' => $body,
            'url' => route('credit-cards.index'),
        ];
    }

    private function label(UserCard $card): string
    {
        return trim($card->name.($card->card_number_last4 ? ' ••'.$card->card_number_last4 : ''));
    }

    /**
     * Hạn thanh toán gần nhất CHƯA QUA trong {kỳ trước, kỳ này, kỳ sau} — cùng cách
     * CreditCardCardSortService::nextPaymentDueDate() suy ra, kèm ranh giới kỳ của hạn đó.
     *
     * @return array{0: ?CarbonImmutable, 1: ?CarbonImmutable, 2: ?CarbonImmutable}
     */
    private function nextDue(UserCard $card, CarbonImmutable $today): array
    {
        [$curStart, $curEnd] = $this->periods->currentBoundaries($card, $today);
        [$prevStart, $prevEnd] = $this->periods->completedBoundaries($card, $today);
        [$nextStart, $nextEnd] = $this->periods->boundariesForDate($card, $curEnd->addDay());

        $best = [null, null, null];
        foreach ([[$prevStart, $prevEnd], [$curStart, $curEnd], [$nextStart, $nextEnd]] as [$start, $end]) {
            $due = $this->periods->paymentDueDateFor($card, $end);
            if ($due !== null && $due->greaterThanOrEqualTo($today) && ($best[0] === null || $due->lessThan($best[0]))) {
                $best = [$due, $start, $end];
            }
        }

        return $best;
    }

    /** Kỳ của hạn này đã được user đánh dấu "đã thanh toán" ở trang Sao kê. */
    private function isPaid(UserCard $card, ?CarbonImmutable $start, ?CarbonImmutable $end): bool
    {
        if ($start === null || $end === null) {
            return false;
        }

        $period = $this->periods->findByBoundaries($card, $start, $end);

        return $period !== null && CreditCardStatement::query()
            ->where('statement_period_id', $period->id)
            ->where('payment_status', CreditCardStatement::PAYMENT_STATUS_PAID)
            ->exists();
    }
}
