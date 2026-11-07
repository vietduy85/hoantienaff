<?php

namespace App\Services\CreditCard\Ai;

use App\Models\GeminiUsageLog;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Ghi chi phí một lượt gọi Gemini vào `gemini_usage_logs`.
 *
 * Lỗi ghi nhật ký KHÔNG được làm hỏng thao tác của người dùng (họ đã nhận kết
 * quả AI) — chỉ ghi log lỗi để admin biết thiếu dòng.
 */
class GeminiUsageRecorder
{
    public function __construct(private readonly GeminiPricing $pricing) {}

    /** @param array<string, mixed> $usage */
    public function record(int $userId, string $kind, array $usage, int $rowsCount): ?GeminiUsageLog
    {
        try {
            return GeminiUsageLog::create([
                'user_id' => $userId,
                'kind' => $kind,
                'rows_count' => min($rowsCount, 65535),
            ] + $this->pricing->compute($usage, $kind));
        } catch (Throwable $e) {
            Log::error('Không ghi được chi phí Gemini', ['user_id' => $userId, 'error' => $e->getMessage()]);

            return null;
        }
    }
}
