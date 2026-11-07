<?php

namespace App\Services\Agent;

use App\Models\AffiliateOrderItem;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\WalletService;
use Illuminate\Support\Facades\DB;

/**
 * Đọc dữ liệu cashback cho Agent. CHỈ ĐỌC, scope theo user; không tính lại công thức nào.
 * Số liệu lấy đúng nguồn như WalletController / OrderController (không sửa các controller đó).
 */
class AgentCashbackReadService
{
    public function __construct(private readonly WalletService $wallet) {}

    public function wallet(User $user): array
    {
        $pending = (float) AffiliateOrderItem::query()
            ->where('user_id', $user->id)
            ->whereIn('affiliate_status', ['Đang chờ xử lý', 'Đang xử lý'])
            ->sum('cashback_amount');

        return [
            'available' => $this->money($this->wallet->getAvailableBalance($user)),
            'balance' => $this->money($this->wallet->getBalance($user)),
            'pending_cashback' => $this->money($pending),
            'total_withdrawn' => $this->money((float) $user->total_withdrawn),
            'recent_transactions' => WalletTransaction::where('user_id', $user->id)
                ->orderByRaw('COALESCE(completed_at, created_at) DESC')
                ->orderByDesc('id')
                ->limit(5)
                ->get()
                ->map(fn (WalletTransaction $t) => [
                    'type' => $t->type,
                    'direction' => $t->direction,
                    'status' => $t->status,
                    'amount' => $this->money((float) $t->amount),
                    'at' => ($t->completed_at ?? $t->created_at)?->toIso8601String(),
                ])->all(),
        ];
    }

    public function orders(User $user, int $perPage, ?string $status = null): array
    {
        $invalidSql = AffiliateOrderItem::commissionInvalidSql();

        $page = AffiliateOrderItem::where('user_id', $user->id)
            ->when($status, function ($q, $status) use ($invalidSql) {
                if ($status === AffiliateOrderItem::STATUS_COMMISSION_INVALID) {
                    $q->whereRaw("({$invalidSql}) = 1");
                } elseif ($status === AffiliateOrderItem::STATUS_CANCELLED) {
                    $q->where('affiliate_status', $status)->whereRaw("({$invalidSql}) = 0");
                } else {
                    $q->where('affiliate_status', $status);
                }
            })
            ->select([
                'order_id', 'shop_name', 'ordered_at', 'affiliate_status', 'platform',
                DB::raw('SUM(cashback_amount) as total_cashback'),
                // Tên sản phẩm đại diện của đơn (như trang đơn hàng trên web).
                DB::raw('MIN(item_name) as item_name'),
                DB::raw('SUM(order_amount) as order_amount'),
                DB::raw('COUNT(*) as item_count'),
                DB::raw("MAX({$invalidSql}) as commission_invalid"),
            ])
            ->groupBy('order_id', 'shop_name', 'ordered_at', 'affiliate_status', 'platform')
            ->orderByDesc('ordered_at')
            ->paginate($perPage);

        return [
            'orders' => $page->getCollection()->map(fn ($o) => [
                'order_id' => $o->order_id,
                'platform' => $o->platform,
                'shop_name' => $o->shop_name,
                'product_name' => $o->item_name,
                'ordered_at' => $o->ordered_at ? \Carbon\Carbon::parse($o->ordered_at)->toIso8601String() : null,
                'status' => (int) $o->commission_invalid === 1 ? AffiliateOrderItem::STATUS_COMMISSION_INVALID : $o->affiliate_status,
                'order_amount' => $this->money((float) $o->order_amount),
                'cashback' => $this->money((float) $o->total_cashback),
                'item_count' => (int) $o->item_count,
            ])->all(),
            'page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'total' => $page->total(),
        ];
    }

    public function order(User $user, string $orderId): ?array
    {
        $items = AffiliateOrderItem::where('user_id', $user->id)
            ->where('order_id', $orderId)
            ->orderBy('item_id')
            ->get();

        if ($items->isEmpty()) {
            return null;
        }

        $first = $items->first();

        return [
            'order_id' => $orderId,
            'platform' => $first->platform,
            'shop_name' => $first->shop_name,
            'ordered_at' => $first->ordered_at?->toIso8601String(),
            'status' => $first->displayStatus(),
            'order_amount' => $this->money((float) $items->sum('order_amount')),
            'cashback' => $this->money((float) $items->sum('cashback_amount')),
            'items' => $items->map(fn (AffiliateOrderItem $i) => [
                'name' => $i->item_name,
                'quantity' => (int) $i->quantity,
                'amount' => $this->money((float) $i->order_amount),
                'cashback' => $this->money((float) $i->cashback_amount),
            ])->all(),
        ];
    }

    /** Thông tin ngân hàng đã che: Agent không bao giờ nhận số tài khoản hay tên chủ tài khoản đầy đủ. */
    public function bank(User $user): array
    {
        $has = $user->bank_name && $user->bank_account_name && $user->bank_account_number;

        return [
            'has_bank_info' => (bool) $has,
            'bank_name' => $has ? $user->bank_name : null,
            'account_number_masked' => $has ? $this->maskNumber((string) $user->bank_account_number) : null,
            'account_name_masked' => $has ? $this->maskName((string) $user->bank_account_name) : null,
        ];
    }

    private function money(float $v): string
    {
        return number_format($v, 2, '.', '');
    }

    private function maskNumber(string $n): string
    {
        $n = preg_replace('/\s+/', '', $n);

        return strlen($n) <= 4 ? str_repeat('*', strlen($n)) : str_repeat('*', strlen($n) - 4).substr($n, -4);
    }

    private function maskName(string $name): string
    {
        $words = preg_split('/\s+/u', trim($name)) ?: [];

        return implode(' ', array_map(
            fn ($w) => mb_substr($w, 0, 1).str_repeat('*', max(0, mb_strlen($w) - 1)),
            $words
        ));
    }
}
