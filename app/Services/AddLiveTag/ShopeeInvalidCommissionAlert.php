<?php

namespace App\Services\AddLiveTag;

use App\Models\AffiliateOrderItem;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\Push\WebPushSender;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Báo admin khi đồng bộ Shopee gặp đơn "Không hợp lệ": đơn vẫn giao nhưng Shopee hủy hoa hồng
 * (xem AffiliateOrderItem::commissionInvalid()). Gửi Web Push tới thiết bị admin (giống báo thiếu
 * đơn), mỗi dòng đơn chỉ báo một lần dù đồng bộ chạy nhiều lần / từ nhiều nơi.
 * Màn hình đồng bộ hiển thị danh sách qua recent().
 */
class ShopeeInvalidCommissionAlert
{
    /** Số ngày (theo ngày đặt) hiển thị trên màn hình đồng bộ. */
    public const SCREEN_DAYS = 30;

    private const CREDITED_CACHE_KEY = 'shopee-invalid-commission:credited';

    public function __construct(private WebPushSender $push) {}

    /**
     * @param  list<array{order_id:string,item_id:string,item_name:?string,username:?string,order_amount:float,cashback_amount:float,ordered_at:?string,credited:bool}>  $items
     * @return int số dòng mới được báo
     */
    public function notify(array $items): int
    {
        $fresh = array_values(array_filter(
            $items,
            fn (array $i): bool => Cache::add('shopee-invalid-commission:'.$i['order_id'].'|'.$i['item_id'], true, now()->addDays(90)),
        ));

        if ($fresh === []) {
            return 0;
        }

        // Dòng đã cộng ví bị khóa nên DB vẫn ghi "Hoàn thành" → recent() không thấy qua DB; giữ riêng.
        $creditedItems = array_values(array_filter($fresh, fn ($i) => $i['credited']));
        if ($creditedItems !== []) {
            $kept = array_merge(Cache::get(self::CREDITED_CACHE_KEY, []), $creditedItems);
            Cache::put(self::CREDITED_CACHE_KEY, $kept, now()->addDays(90));
        }

        $orders = array_values(array_unique(array_column($fresh, 'order_id')));
        $credited = array_values(array_unique(array_column(array_filter($fresh, fn ($i) => $i['credited']), 'order_id')));

        Log::warning('[AddLiveTag] Shopee đơn hoa hồng không hợp lệ', [
            'orders' => $orders,
            'credited_orders' => $credited,
        ]);

        $title = '⚠️ '.count($orders).' đơn Shopee không hợp lệ';
        $body = 'Shopee không tính hoa hồng (đơn vẫn giao): '.implode(', ', array_slice($orders, 0, 3))
            .(count($orders) > 3 ? '…' : '').'.';
        if ($credited !== []) {
            $body .= ' '.count($credited).' đơn ĐÃ cộng tiền hoàn vào ví — cần kiểm tra.';
        }

        try {
            $adminIds = User::permission('withdrawals.view')->pluck('id');

            $this->push->send(
                PushSubscription::whereIn('user_id', $adminIds)->get(),
                $title,
                $body,
                route('admin.tiktok-order-sync.index'),
            );
        } catch (Throwable $e) {
            Log::warning('Không gửi được cảnh báo đơn Shopee không hợp lệ', ['error' => $e->getMessage()]);
        }

        return count($fresh);
    }

    /**
     * Đơn Shopee không hợp lệ đặt trong SCREEN_DAYS ngày gần nhất, gộp theo đơn, mới nhất trước.
     *
     * @return Collection<int, object{order_id:string,username:?string,item_name:?string,order_amount:float,ordered_at:?Carbon,credited:bool}>
     */
    public function recent(?Carbon $now = null): Collection
    {
        $now ??= Carbon::now(config('app.timezone'));
        $since = $now->copy()->subDays(self::SCREEN_DAYS)->startOfDay();

        $creditedLocked = collect(Cache::get(self::CREDITED_CACHE_KEY, []))
            ->filter(fn (array $i) => $i['ordered_at'] !== null && Carbon::parse($i['ordered_at'])->gte($since))
            ->groupBy('order_id')
            ->map(fn (Collection $items, string $orderId) => (object) [
                'order_id' => $orderId,
                'username' => $items->first()['username'],
                'item_name' => $items->first()['item_name'],
                'order_amount' => (float) $items->unique('item_id')->sum('order_amount'),
                'ordered_at' => Carbon::parse($items->first()['ordered_at']),
                'credited' => true,
            ]);

        return $this->fromDatabase($since)
            ->keyBy('order_id')
            ->union($creditedLocked)
            ->sortByDesc(fn ($o) => $o->ordered_at?->timestamp ?? 0)
            ->values();
    }

    private function fromDatabase(Carbon $since): Collection
    {
        $rows = AffiliateOrderItem::query()
            ->where('platform', 'Shopee')
            ->where('affiliate_status', AffiliateOrderItem::STATUS_CANCELLED)
            ->whereNotNull('commission_status')
            ->where('ordered_at', '>=', $since)
            ->orderByDesc('ordered_at')
            ->get()
            ->filter(fn (AffiliateOrderItem $r) => $r->isCommissionInvalid());

        if ($rows->isEmpty()) {
            return collect();
        }

        $creditedIds = \App\Models\WalletTransaction::query()
            ->where('reference_type', 'affiliate_order_item')
            ->whereIn('reference_id', $rows->pluck('id'))
            ->where('type', \App\Models\WalletTransaction::TYPE_CASHBACK)
            ->where('status', \App\Models\WalletTransaction::STATUS_COMPLETED)
            ->pluck('reference_id')
            ->map(fn ($id) => (int) $id)
            ->flip();

        return $rows->groupBy('order_id')->map(fn (Collection $items, string $orderId) => (object) [
            'order_id' => $orderId,
            'username' => $items->first()->username,
            'item_name' => $items->first()->item_name,
            'order_amount' => (float) $items->sum('order_amount'),
            'ordered_at' => $items->first()->ordered_at,
            'credited' => $items->contains(fn ($i) => $creditedIds->has($i->id)),
        ])->values();
    }
}
