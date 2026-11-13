<?php

namespace App\Services\CreditCard\Ai;

use App\Models\GeminiSettlement;
use App\Models\GeminiUsageLog;
use App\Models\User;
use App\Services\WalletService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Quyết toán phí AI vào ví, MỘT LẦN MỖI TUẦN (Thứ Hai → Chủ Nhật).
 *
 * Quy tắc (xin đối chiếu với `AGENTS.md` mục 3.1 — đây là đường ghi tiền):
 *   - Chỉ thu các lượt tạo TRƯỚC 00:00 Thứ Hai của tuần hiện tại (tuần đã khép).
 *   - Số thu = tổng `charge_vnd` của các lượt chưa thu, LÀM TRÒN số nguyên VNĐ
 *     (half-up). Làm tròn ra 0 ⇒ chưa thu, dồn sang tuần sau.
 *   - KHÔNG BAO GIỜ làm ví âm và không chen vào tiền đang chờ rút: chỉ thu khi
 *     số dư KHẢ DỤNG (đã trừ yêu cầu rút `pending`) đủ cả khoản. Không đủ ⇒ không
 *     thu, các lượt vẫn chưa gắn `settlement_id` và được gộp vào lần chạy sau.
 *   - Idempotent: `unique(user_id, week_start)` + unique index của ví
 *     (reference_type, reference_id, type); chạy lại cùng tuần không trừ thêm.
 *   - Mỗi người dùng một transaction riêng, khoá dòng user (cùng cách `WalletService`).
 */
class GeminiWeeklySettlement
{
    public function __construct(private readonly WalletService $wallet) {}

    /**
     * @return array{settled: int, total: string, insufficient: int, too_small: int, already: int, week_start: string, week_end: string}
     */
    public function run(?CarbonImmutable $now = null, bool $dryRun = false, ?int $onlyUserId = null): array
    {
        $tz = config('app.timezone');
        $now ??= CarbonImmutable::now($tz);
        $cutoff = $now->setTimezone($tz)->startOfWeek(CarbonImmutable::MONDAY)->startOfDay();
        $weekStart = $cutoff->subWeek();
        $weekEnd = $cutoff->subDay();

        $result = [
            'settled' => 0, 'total' => '0', 'insufficient' => 0, 'too_small' => 0, 'already' => 0,
            'week_start' => $weekStart->toDateString(), 'week_end' => $weekEnd->toDateString(),
        ];

        $userIds = GeminiUsageLog::query()
            ->whereNull('settlement_id')
            // Lượt đã trừ ví ngay sau khi gọi, hoặc đã được miễn phí ⇒ không thu lại.
            ->whereNull('wallet_transaction_id')
            ->whereNull('waived_at')
            ->where('created_at', '<', $cutoff)
            ->when($onlyUserId !== null, fn ($q) => $q->where('user_id', $onlyUserId))
            ->distinct()
            ->orderBy('user_id')
            ->pluck('user_id');

        foreach ($userIds as $userId) {
            $outcome = $this->settleUser((int) $userId, $cutoff, $weekStart, $weekEnd, $dryRun);

            match ($outcome['status']) {
                'settled' => [$result['settled']++, $result['total'] = bcadd($result['total'], $outcome['amount'], 0)],
                'insufficient' => $result['insufficient']++,
                'too_small' => $result['too_small']++,
                default => $result['already']++,
            };
        }

        return $result;
    }

    /** @return array{status: string, amount: string} */
    private function settleUser(int $userId, CarbonImmutable $cutoff, CarbonImmutable $weekStart, CarbonImmutable $weekEnd, bool $dryRun): array
    {
        return DB::transaction(function () use ($userId, $cutoff, $weekStart, $weekEnd, $dryRun): array {
            $user = User::query()->whereKey($userId)->lockForUpdate()->first();

            if ($user === null) {
                return ['status' => 'already', 'amount' => '0'];
            }

            if (GeminiSettlement::query()->where('user_id', $userId)->whereDate('week_start', $weekStart->toDateString())->exists()) {
                return ['status' => 'already', 'amount' => '0'];
            }

            $logs = GeminiUsageLog::query()
                ->where('user_id', $userId)
                ->whereNull('settlement_id')
                ->whereNull('wallet_transaction_id')
                ->whereNull('waived_at')
                ->where('created_at', '<', $cutoff)
                ->lockForUpdate()
                ->get(['id', 'charge_vnd', 'created_at']);

            if ($logs->isEmpty()) {
                return ['status' => 'already', 'amount' => '0'];
            }

            $exact = '0';
            foreach ($logs as $log) {
                $exact = bcadd($exact, number_format((float) $log->charge_vnd, 4, '.', ''), 4);
            }

            // Làm tròn half-up về VNĐ nguyên (bcadd cắt phần lẻ sau khi cộng 0,5).
            $amount = bcadd(bcadd($exact, '0.5', 4), '0', 0);

            if (bccomp($amount, '0', 0) <= 0) {
                return ['status' => 'too_small', 'amount' => '0'];
            }

            if ($this->wallet->getAvailableBalance($user) < (float) $amount) {
                return ['status' => 'insufficient', 'amount' => $amount];
            }

            if ($dryRun) {
                return ['status' => 'settled', 'amount' => $amount];
            }

            $settlement = GeminiSettlement::create([
                'user_id' => $userId,
                'week_start' => $weekStart->toDateString(),
                'week_end' => $weekEnd->toDateString(),
                'calls' => $logs->count(),
                'charge_exact' => $exact,
                'amount' => $amount,
            ]);

            $carried = $logs->contains(fn ($log): bool => $log->created_at < $weekStart);

            $transaction = $this->wallet->debitAiUsage(
                $user,
                (float) $amount,
                (int) $settlement->id,
                sprintf(
                    'Phí AI nhập giao dịch thẻ · tuần %s–%s (%d lượt)%s',
                    $weekStart->format('d/m'),
                    $weekEnd->format('d/m'),
                    $logs->count(),
                    $carried ? ' · gồm các lượt tuần trước chưa thu' : '',
                ),
                ['settlement_id' => (int) $settlement->id, 'calls' => $logs->count(), 'week_start' => $weekStart->toDateString()],
            );

            $settlement->update(['wallet_transaction_id' => $transaction->id]);
            GeminiUsageLog::query()->whereIn('id', $logs->pluck('id'))->update(['settlement_id' => $settlement->id]);

            return ['status' => 'settled', 'amount' => $amount];
        });
    }
}
