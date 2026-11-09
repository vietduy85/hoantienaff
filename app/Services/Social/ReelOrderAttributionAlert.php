<?php

namespace App\Services\Social;

use App\Models\AffiliateOrderItem;
use App\Models\Setting;
use App\Models\SocialReelComment;
use App\Models\WalletTransaction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Cảnh báo "nghi người khác mua bằng link của User" do link cá nhân bị đăng công khai lên Reels.
 *
 * Shopee không cho biết người mua thật, đơn chỉ mang sub_id của chủ link. Khi link Shopee của User U cho sản phẩm I
 * đã lên comment Reels lúc P, mà sau P có từ 2 đơn khác nhau (khác mã đơn, khác thời điểm click) của U cho I,
 * thì có thể một số đơn là người xem Reels bấm link của U. Chỉ CẢNH BÁO cho admin kiểm tra:
 * không đổi người, không chặn hay trừ tiền hoàn.
 *
 * Admin bấm "Đã kiểm tra" thì ẩn nhóm đó; có thêm đơn mới trong nhóm thì cảnh báo hiện lại.
 */
class ReelOrderAttributionAlert
{
    private const ACK_KEY = 'social.reels.attribution_ack';

    private const COUNT_CACHE_KEY = 'social.reels.attribution_suspects';

    /**
     * Các nhóm đáng ngờ chưa được kiểm tra, mới nhất trước.
     *
     * @return Collection<int, object{key: string, user_id: int, username: ?string, item_id: string, item_name: ?string, reel_url: ?string, published_at: Carbon, orders: Collection<int, object>}>
     */
    public function suspects(): Collection
    {
        $ack = $this->acknowledged();

        return $this->groups()->reject(fn ($g) => ($ack[$g->user_id.'|'.$g->item_id] ?? null) === $g->key)->values();
    }

    /** Số nhóm chưa kiểm tra, cho thông báo nổi trên mọi trang admin (cache 5 phút). */
    public function count(): int
    {
        return (int) Cache::remember(self::COUNT_CACHE_KEY, now()->addMinutes(5), fn () => $this->suspects()->count());
    }

    /** Admin đã kiểm tra nhóm (theo khoá hiện tại của nhóm). */
    public function acknowledge(int $userId, string $itemId, string $key): void
    {
        $ack = $this->acknowledged();
        $ack[$userId.'|'.$itemId] = $key;

        Setting::set(self::ACK_KEY, json_encode($ack));
        Cache::forget(self::COUNT_CACHE_KEY);
    }

    /** @return Collection<int, object> */
    private function groups(): Collection
    {
        // Lần đầu link Shopee của mỗi (user, sản phẩm) lên Reels.
        $published = SocialReelComment::query()
            ->with(['linkRequest:id,user_id,item_id,platform,product_name', 'reel:id,permalink'])
            ->where('status', SocialReelComment::PUBLISHED)
            ->where('is_test', false)
            ->whereNotNull('published_at')
            ->orderBy('published_at')
            ->get()
            ->filter(fn (SocialReelComment $c) => $c->linkRequest?->platform === 'Shopee' && filled($c->linkRequest->item_id))
            ->unique(fn (SocialReelComment $c) => $c->linkRequest->user_id.'|'.$c->linkRequest->item_id);

        if ($published->isEmpty()) {
            return collect();
        }

        $orders = AffiliateOrderItem::query()
            ->where('platform', 'Shopee')
            ->whereIn('user_id', $published->map(fn ($c) => $c->linkRequest->user_id)->unique()->values())
            ->whereIn('item_id', $published->map(fn ($c) => (string) $c->linkRequest->item_id)->unique()->values())
            ->where('affiliate_status', '!=', AffiliateOrderItem::STATUS_CANCELLED)
            ->get(['id', 'order_id', 'user_id', 'username', 'item_id', 'item_name', 'quantity', 'clicked_at', 'ordered_at', 'affiliate_status', 'cashback_amount'])
            ->groupBy(fn (AffiliateOrderItem $o) => $o->user_id.'|'.$o->item_id);

        $groups = $published->map(function (SocialReelComment $c) use ($orders) {
            $link = $c->linkRequest;
            $after = ($orders[$link->user_id.'|'.$link->item_id] ?? collect())
                ->filter(fn (AffiliateOrderItem $o) => ($o->clicked_at ?? $o->ordered_at)?->gte($c->published_at))
                ->sortBy(fn (AffiliateOrderItem $o) => ($o->clicked_at ?? $o->ordered_at)->timestamp)
                ->values();

            // Cùng một lần bấm link = cùng một người; cần >= 2 đơn và >= 2 lần bấm khác nhau.
            if ($after->pluck('order_id')->unique()->count() < 2
                || $after->map(fn ($o) => (string) ($o->clicked_at ?? $o->ordered_at))->unique()->count() < 2) {
                return null;
            }

            return (object) [
                'key' => substr(md5($after->pluck('order_id')->unique()->sort()->implode(',')), 0, 12),
                'user_id' => (int) $link->user_id,
                'username' => $after->first()->username,
                'item_id' => (string) $link->item_id,
                'item_name' => $after->first()->item_name ?: $link->product_name,
                'reel_url' => $c->reel?->permalink,
                'published_at' => $c->published_at,
                'orders' => $after,
            ];
        })->filter()->values();

        $credited = WalletTransaction::query()
            ->where('reference_type', 'affiliate_order_item')
            ->whereIn('reference_id', $groups->flatMap(fn ($g) => $g->orders->pluck('id')))
            ->where('type', WalletTransaction::TYPE_CASHBACK)
            ->where('status', WalletTransaction::STATUS_COMPLETED)
            ->pluck('reference_id')
            ->map(fn ($id) => (int) $id)
            ->flip();

        foreach ($groups as $group) {
            $group->orders->each(fn (AffiliateOrderItem $o) => $o->setAttribute('credited', $credited->has($o->id)));
        }

        return $groups->sortByDesc(fn ($g) => ($g->orders->last()->clicked_at ?? $g->orders->last()->ordered_at)->timestamp)->values();
    }

    /** @return array<string, string> */
    private function acknowledged(): array
    {
        return json_decode((string) Setting::get(self::ACK_KEY, '{}'), true) ?: [];
    }
}
