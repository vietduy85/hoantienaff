<?php

namespace App\Services\CreditCard\Ai;

use App\Models\GeminiUsageLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Phí AI người dùng đã tiêu HÔM NAY + cảnh báo khi vượt ngưỡng.
 *
 * "Tiêu" = tổng `charge_vnd` (số sẽ tính khách) của các lượt trong ngày theo giờ
 * ứng dụng. Cảnh báo CHỈ để người dùng cân nhắc, không chặn. Khi họ chọn tiếp tục,
 * việc đó được nhớ phía server theo (người dùng, ngày) nên không hỏi lại trong ngày
 * dù mở trang mới hay đổi thiết bị; sang ngày khác thì hỏi lại nếu vẫn vượt ngưỡng.
 */
class GeminiDailyUsage
{
    public function __construct(private readonly GeminiPricing $pricing) {}

    /**
     * Trừ một lượt dùng AI trong ngày (chung cho nhập giao dịch thẻ và Sổ thu chi);
     * false khi đã hết `services.gemini.daily_limit`. Giới hạn ≤ 0 = không giới hạn.
     */
    public function takeQuota(int $userId, CarbonImmutable $today): bool
    {
        $limit = (int) config('services.gemini.daily_limit');

        if ($limit <= 0) {
            return true;
        }

        $key = 'cc-ai-extract:'.$userId.':'.$today->toDateString();
        Cache::add($key, 0, $today->addDays(2));

        return Cache::increment($key) <= $limit;
    }

    /** Ngưỡng cảnh báo (VNĐ/ngày). 0 = tắt cảnh báo. */
    public function threshold(): int
    {
        return (int) $this->pricing->settings()['daily_warn'];
    }

    public function todayCharge(int $userId, ?CarbonImmutable $now = null): string
    {
        $start = ($now ?? CarbonImmutable::now(config('app.timezone')))->startOfDay();

        $sum = GeminiUsageLog::query()
            ->where('user_id', $userId)
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $start->addDay())
            ->sum('charge_vnd');

        return number_format((float) $sum, 2, '.', '');
    }

    public function acknowledged(int $userId, ?CarbonImmutable $now = null): bool
    {
        return Cache::has($this->ackKey($userId, $now));
    }

    public function acknowledge(int $userId, ?CarbonImmutable $now = null): void
    {
        $now ??= CarbonImmutable::now(config('app.timezone'));

        Cache::put($this->ackKey($userId, $now), true, $now->startOfDay()->addDays(2));
    }

    /**
     * Trạng thái cho trang: `warn` = đã vượt ngưỡng và chưa chọn "tiếp tục" hôm nay.
     *
     * @return array{charge: float, threshold: int, acked: bool}
     */
    public function state(int $userId, ?CarbonImmutable $now = null): array
    {
        return [
            'charge' => (float) $this->todayCharge($userId, $now),
            'threshold' => $this->threshold(),
            'acked' => $this->acknowledged($userId, $now),
        ];
    }

    private function ackKey(int $userId, ?CarbonImmutable $now): string
    {
        $day = ($now ?? CarbonImmutable::now(config('app.timezone')))->toDateString();

        return 'cc-ai-cost-ack:'.$userId.':'.$day;
    }
}
