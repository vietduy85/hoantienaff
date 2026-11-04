<?php

namespace App\Http\Controllers;

use App\Models\AffiliateOrderItem;
use App\Models\WalletTransaction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class OrderController extends Controller
{
    public function index(Request $request): View
    {
        $user = auth()->user();
        $search = $request->input('search');
        $platform = $request->input('platform');
        $status = $request->input('status');
        $invalidSql = AffiliateOrderItem::commissionInvalidSql();

        $orders = AffiliateOrderItem::where('user_id', $user->id)
            ->when($search, function ($q, $search) {
                $q->where(function ($q) use ($search) {
                    $q->where('order_id', 'like', "%{$search}%")
                      ->orWhere('shop_name', 'like', "%{$search}%")
                      ->orWhereIn('order_id', function ($q) use ($search) {
                          $q->select('order_id')
                            ->from('affiliate_order_items')
                            ->where('item_name', 'like', "%{$search}%");
                      });
                });
            })
            ->when($platform, function ($q, $platform) {
                $q->where('platform', $platform);
            })
            ->when($status, function ($q, $status) use ($invalidSql) {
                // "Không hợp lệ" là nhãn hiển thị của một phần đơn "Đã hủy" (xem AffiliateOrderItem::commissionInvalid).
                if ($status === AffiliateOrderItem::STATUS_COMMISSION_INVALID) {
                    $q->whereRaw("({$invalidSql}) = 1");
                } elseif ($status === AffiliateOrderItem::STATUS_CANCELLED) {
                    $q->where('affiliate_status', $status)->whereRaw("({$invalidSql}) = 0");
                } else {
                    $q->where('affiliate_status', $status);
                }
            })
            ->select([
                'order_id',
                'shop_name',
                'ordered_at',
                'affiliate_status',
                'platform',
                DB::raw('MIN(item_name) as item_name'),
                DB::raw('SUM(cashback_amount) as total_cashback'),
                // order_amount lưu theo từng dòng sản phẩm → cộng lại (khớp trang chi tiết).
                DB::raw('SUM(order_amount) as order_amount'),
                DB::raw('COUNT(*) as item_count'),
                DB::raw("MAX({$invalidSql}) as commission_invalid"),
                DB::raw("MAX(CASE WHEN platform = 'TikTok' THEN last_tiktok_sync_at ELSE last_shopee_sync_at END) as last_sync_at"),
            ])
            ->groupBy('order_id', 'shop_name', 'ordered_at', 'affiliate_status', 'platform')
            ->orderBy('ordered_at', 'desc')
            ->paginate(15);

        $orders->getCollection()->each(function ($order) {
            $order->display_status = (int) $order->commission_invalid === 1
                ? AffiliateOrderItem::STATUS_COMMISSION_INVALID
                : $order->affiliate_status;
        });

        $platforms = AffiliateOrderItem::where('user_id', $user->id)
            ->distinct()
            ->pluck('platform');

        $statuses = AffiliateOrderItem::where('user_id', $user->id)
            ->selectRaw("DISTINCT CASE WHEN ({$invalidSql}) = 1 THEN ? ELSE affiliate_status END as s", [AffiliateOrderItem::STATUS_COMMISSION_INVALID])
            ->pluck('s');

        // Tổng kết tháng hiện tại (theo ngày đặt), không phụ thuộc bộ lọc.
        $month = AffiliateOrderItem::where('user_id', $user->id)
            ->whereBetween('ordered_at', [now()->startOfMonth(), now()->endOfMonth()])
            ->selectRaw('COUNT(DISTINCT order_id) as orders')
            ->selectRaw("SUM(CASE WHEN affiliate_status IN ('Đang chờ xử lý', 'Đang xử lý') THEN cashback_amount ELSE 0 END) as pending")
            ->selectRaw("SUM(CASE WHEN affiliate_status IN ('Hoàn thành', 'Đã thanh toán') THEN cashback_amount ELSE 0 END) as done")
            ->first();

        $monthSummary = (object) [
            'label' => 'Tháng '.now()->month,
            'orders' => (int) ($month->orders ?? 0),
            'pending' => (float) ($month->pending ?? 0),
            'done' => (float) ($month->done ?? 0),
        ];

        return view('orders.index', compact('orders', 'platforms', 'statuses', 'search', 'platform', 'status', 'monthSummary'));
    }

    public function show(Request $request, string $orderId): View
    {
        $user = auth()->user();

        $items = AffiliateOrderItem::where('user_id', $user->id)
            ->where('order_id', $orderId)
            ->orderBy('item_id')
            ->get();

        if ($items->isEmpty()) {
            abort(404);
        }

        $summary = (object) [
            'order_id' => $orderId,
            'shop_name' => $items->first()->shop_name,
            'affiliate_status' => $items->first()->affiliate_status,
            'display_status' => $items->first()->displayStatus(),
            'ordered_at' => $items->first()->ordered_at,
            'platform' => $items->first()->platform,
            'order_amount' => $items->sum('order_amount'),
            'total_cashback' => $items->sum('cashback_amount'),
            'item_count' => $items->count(),
            'last_sync_at' => $items->map(fn ($i) => match ($i->platform) {
                'TikTok' => $i->last_tiktok_sync_at,
                'ShopeeFood' => $i->last_shopeefood_sync_at,
                'Lazada' => $i->last_lazada_sync_at,
                default => $i->last_shopee_sync_at,
            } ?? $i->updated_at)->filter()->max(),
            'credited' => $this->creditedForItems($user->id, $items->pluck('id')->all()),
        ];

        return view('orders.show', compact('summary', 'items'));
    }

    /**
     * Tiền hoàn thực sự đã vào ví cho các dòng đơn: cashback + điều chỉnh bù gắn với dòng đơn
     * (metadata.affiliate_order_item_id) − thu hồi.
     */
    private function creditedForItems(int $userId, array $itemIds): float
    {
        $completed = WalletTransaction::where('user_id', $userId)
            ->where('status', WalletTransaction::STATUS_COMPLETED);

        $cashback = (float) (clone $completed)->where('reference_type', 'affiliate_order_item')
            ->whereIn('reference_id', $itemIds)
            ->where('type', WalletTransaction::TYPE_CASHBACK)
            ->sum('amount');

        $refund = (float) (clone $completed)->where('reference_type', 'affiliate_order_item')
            ->whereIn('reference_id', $itemIds)
            ->where('type', WalletTransaction::TYPE_REFUND)
            ->sum('amount');

        $adjust = (clone $completed)->where('type', WalletTransaction::TYPE_ADJUSTMENT)
            ->whereNotNull('metadata')
            ->get(['direction', 'amount', 'metadata'])
            ->filter(fn ($t) => in_array((int) ($t->metadata['affiliate_order_item_id'] ?? 0), $itemIds, true))
            ->sum(fn ($t) => $t->direction === WalletTransaction::DIRECTION_CREDIT ? (float) $t->amount : -(float) $t->amount);

        return max(0, $cashback + $adjust - $refund);
    }
}
