<?php

namespace App\Services\AddLiveTag;

use App\Models\AffiliateOrderItem;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\Push\WebPushSender;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Báo admin khi quá 12 giờ trưa mà chưa có đơn Shopee nào của ngày hôm qua.
 *
 * AddLiveTag kéo đơn từ Shopee mỗi ngày một lần (đơn hôm qua thường về 9–12h). Thỉnh thoảng lượt kéo
 * của họ không chạy, đơn chỉ về sau khi bấm đồng bộ tay trên addlivetag.com. Cảnh báo gửi Web Push
 * tới các thiết bị admin đã bật thông báo (giống báo rút tiền), mỗi ngày một lần.
 */
class ShopeeMissingOrdersAlert
{
    public const ALERT_HOUR = 12;

    public function __construct(private WebPushSender $push) {}

    /** Ngày (hôm qua) đang thiếu đơn Shopee, hoặc null nếu chưa tới giờ cảnh báo / đã có đơn. */
    public function missingDate(?Carbon $now = null): ?Carbon
    {
        $now ??= Carbon::now(config('app.timezone'));

        if ($now->hour < self::ALERT_HOUR) {
            return null;
        }

        $yesterday = $now->copy()->subDay()->startOfDay();

        $hasOrders = AffiliateOrderItem::query()
            ->where('platform', 'Shopee')
            ->where('ordered_at', '>=', $yesterday)
            ->where('ordered_at', '<', $yesterday->copy()->addDay())
            ->exists();

        return $hasOrders ? null : $yesterday;
    }

    /** Gửi cảnh báo nếu đang thiếu đơn; mỗi ngày thiếu chỉ gửi một lần. Trả về true khi đã gửi. */
    public function notifyIfMissing(): bool
    {
        $date = $this->missingDate();

        if ($date === null || ! Cache::add('shopee-missing-alert:'.$date->format('Y-m-d'), true, now()->addDays(2))) {
            return false;
        }

        $label = $date->format('d/m');
        Log::warning('[AddLiveTag] Shopee chưa có đơn của ngày hôm qua sau '.self::ALERT_HOUR.'h', ['date' => $date->format('Y-m-d')]);

        try {
            $adminIds = User::permission('withdrawals.view')->pluck('id');

            $this->push->send(
                PushSubscription::whereIn('user_id', $adminIds)->get(),
                "⚠️ Shopee chưa có đơn ngày {$label}",
                "AddLiveTag chưa trả đơn Shopee ngày {$label}. Vào addlivetag.com bấm đồng bộ tay, web sẽ tự lấy lại mỗi giờ.",
                route('admin.tiktok-order-sync.index'),
            );
        } catch (Throwable $e) {
            Log::warning('Không gửi được cảnh báo thiếu đơn Shopee', ['error' => $e->getMessage()]);
        }

        return true;
    }
}
