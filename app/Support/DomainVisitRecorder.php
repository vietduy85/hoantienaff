<?php

namespace App\Support;

use App\Models\UsageEvent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Ghi "user đã mở web bằng tên miền cũ / mới" vào usage_events (trang Thống kê truy cập).
 * Chỉ user đã đăng nhập; tối đa 1 dòng/người/ngày cho mỗi tên miền (nhớ trong phiên, kiểm tra DB khi phiên mới).
 * Không bao giờ làm hỏng request: lỗi chỉ ghi log.
 */
final class DomainVisitRecorder
{
    public static function record(Request $request, string $event): void
    {
        try {
            $user = $request->user();

            if ($user === null || ! $request->hasSession()) {
                return;
            }

            $today = now()->toDateString();
            $key = 'usage.'.$event;

            if ($request->session()->get($key) === $today) {
                return;
            }

            $exists = UsageEvent::query()
                ->where('occurred_at', '>=', now()->startOfDay())
                ->where('occurred_at', '<', now()->addDay()->startOfDay())
                ->where('event', $event)
                ->where('user_id', $user->id)
                ->exists();

            if (! $exists) {
                UsageEvent::create([
                    'user_id' => $user->id,
                    'event' => $event,
                    'device' => UsageEvents::deviceFromUserAgent($request->userAgent()),
                    'occurred_at' => now(),
                ]);
            }

            $request->session()->put($key, $today);
        } catch (\Throwable $e) {
            Log::warning('[DomainVisit] record failed', ['event' => $event, 'error' => $e->getMessage()]);
        }
    }
}
