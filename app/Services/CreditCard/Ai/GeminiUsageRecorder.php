<?php

namespace App\Services\CreditCard\Ai;

use App\Models\GeminiUsageLog;
use App\Models\User;
use App\Services\WalletService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Ghi chi phí một lượt gọi Gemini vào `gemini_usage_logs` rồi TRỪ VÍ NGAY lượt đó.
 *
 * Phí mỗi lượt = `charge_vnd` làm tròn half-up về VNĐ nguyên, tối thiểu 1đ. Trước khi gọi
 * AI, controller đã chặn khi số dư khả dụng dưới {@see canAfford()}, nên lúc trừ gần như
 * luôn đủ tiền; nếu vẫn thiếu (phí thực vượt ngưỡng dự phòng) thì KHÔNG trừ, không làm ví
 * âm — chỉ ghi log cảnh báo, lượt đó để chưa trừ (`wallet_transaction_id` NULL).
 *
 * Lỗi ghi nhật ký / trừ ví KHÔNG được làm hỏng thao tác của người dùng (họ đã nhận kết
 * quả AI) — chỉ ghi log lỗi để admin biết.
 */
class GeminiUsageRecorder
{
    public const FEATURE_CARD = 'card';

    public const FEATURE_CASH_BOOK = 'cash_book';

    public function __construct(
        private readonly GeminiPricing $pricing,
        private readonly WalletService $wallet,
    ) {}

    /**
     * Số dư KHẢ DỤNG (đã trừ tiền đang chờ rút) có đủ ngưỡng cho `$files` tệp không.
     */
    public function canAfford(int $userId, int $files): bool
    {
        $user = User::query()->find($userId);

        return $user !== null && $this->wallet->getAvailableBalance($user) >= $this->requiredBalance($files);
    }

    public function requiredBalance(int $files): int
    {
        return max(1, $files) * max(1, (int) config('services.gemini.min_balance_per_file', 30));
    }

    /** @param array<string, mixed> $usage */
    public function record(int $userId, string $kind, array $usage, int $rowsCount, string $feature = self::FEATURE_CARD): ?GeminiUsageLog
    {
        try {
            $log = GeminiUsageLog::create([
                'user_id' => $userId,
                'kind' => $kind,
                'feature' => $feature,
                'rows_count' => min($rowsCount, 65535),
            ] + $this->pricing->compute($usage, $kind));
        } catch (Throwable $e) {
            Log::error('Không ghi được chi phí Gemini', ['user_id' => $userId, 'error' => $e->getMessage()]);

            return null;
        }

        try {
            $this->charge($log, $feature);
        } catch (Throwable $e) {
            Log::error('Không trừ được phí AI vào ví', ['user_id' => $userId, 'usage_log_id' => $log->id, 'error' => $e->getMessage()]);
        }

        return $log->refresh();
    }

    /** Phí trừ ví của một lượt: làm tròn half-up về VNĐ nguyên, tối thiểu 1đ. */
    public static function walletAmount(string $chargeVnd): string
    {
        $exact = number_format((float) $chargeVnd, 4, '.', '');
        $rounded = bcadd(bcadd($exact, '0.5', 4), '0', 0);

        return bccomp($rounded, '1', 0) < 0 ? '1' : $rounded;
    }

    private function charge(GeminiUsageLog $log, string $feature): void
    {
        DB::transaction(function () use ($log, $feature): void {
            $user = User::query()->whereKey($log->user_id)->lockForUpdate()->first();
            $log = GeminiUsageLog::query()->whereKey($log->id)->lockForUpdate()->first();

            if ($user === null || $log === null || $log->wallet_transaction_id !== null || $log->waived_at !== null) {
                return;
            }

            $amount = self::walletAmount((string) $log->charge_vnd);

            if ($this->wallet->getAvailableBalance($user) < (float) $amount) {
                Log::warning('Phí AI chưa trừ được: số dư khả dụng không đủ', ['user_id' => $user->id, 'usage_log_id' => $log->id, 'amount' => $amount]);

                return;
            }

            $transaction = $this->wallet->debitAiCall(
                $user,
                (float) $amount,
                (int) $log->id,
                sprintf(
                    'Phí AI %s · %s · %d dòng',
                    $feature === self::FEATURE_CASH_BOOK ? 'nhập Sổ thu chi' : 'nhập giao dịch thẻ',
                    $log->kind === GeminiTransactionExtractor::KIND_AUDIO ? 'giọng nói' : 'ảnh',
                    (int) $log->rows_count,
                ),
                ['usage_log_id' => (int) $log->id, 'kind' => $log->kind, 'feature' => $feature, 'charge_exact' => (string) $log->charge_vnd],
            );

            $log->update(['wallet_transaction_id' => $transaction->id, 'charged_vnd' => $amount]);
        });
    }
}
