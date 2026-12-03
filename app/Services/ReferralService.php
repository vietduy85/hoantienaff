<?php

namespace App\Services;

use App\Models\AffiliateOrderItem;
use App\Models\Referral;
use App\Models\User;
use App\Models\WalletTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Giới thiệu bạn bè.
 *
 * Luật hiện hành (từ 02/12/2026), xem hằng số trong Referral:
 *  - Với 5 ĐƠN hoàn thành đầu tiên của bạn được giới thiệu (đơn đã được cộng tiền hoàn vào ví,
 *    tính từ khi áp dụng luật mới; một đơn nhiều sản phẩm vẫn là 1 đơn):
 *      · bạn mới nhận tổng 75% hoa hồng sau thuế: tiền hoàn thường (50/60/70%) giữ nguyên,
 *        phần chênh lên 75% ghi thành dòng ví riêng "Thưởng bạn mới";
 *      · người giới thiệu nhận 25% hoa hồng sau thuế, dòng ví riêng "Thưởng giới thiệu".
 *  - Đơn bị thu hồi tiền hoàn ⇒ thu hồi luôn hai dòng thưởng của đơn đó, đơn không còn chiếm
 *    suất (đơn hoàn thành kế tiếp được bù vào).
 *  - Lượt đã thưởng 20.000đ theo luật cũ giữ nguyên, không nhận thêm thưởng theo đơn.
 *
 * "Hoa hồng sau thuế" khớp đúng cơ sở mà tiền hoàn đang dùng:
 *  - Shopee: floor(total_product_commission × 90%) (ShopeeCsvParser::calculateCashback);
 *  - TikTok / Lazada / ShopeeFood: net_commission (hoa hồng thực nhận, không trừ thêm 10%).
 */
class ReferralService
{
    public function __construct(private readonly WalletService $walletService) {}

    public function referralLink(User $user): string
    {
        return rtrim((string) config('app.url'), '/').'/?ref='.strtolower((string) $user->username);
    }

    public function attachReferrer(User $referredUser, ?string $refUsername): ?Referral
    {
        $refUsername = is_string($refUsername) ? strtolower(trim($refUsername)) : '';

        if ($refUsername === '' || ! preg_match('/^[a-z0-9_]{1,30}$/', $refUsername)) {
            return null;
        }

        $referrer = User::where('username', $refUsername)->first();

        if ($referrer === null) {
            return null;
        }

        return $this->createReferral($referrer, $referredUser);
    }

    public function createReferral(User $referrer, User $referredUser): ?Referral
    {
        if ($referrer->id === $referredUser->id) {
            return null;
        }

        if (Referral::where('referred_user_id', $referredUser->id)->exists()) {
            return null;
        }

        return DB::transaction(function () use ($referrer, $referredUser) {
            $existing = Referral::where('referred_user_id', $referredUser->id)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                return null;
            }

            $referral = Referral::create([
                'referrer_id' => $referrer->id,
                'referred_user_id' => $referredUser->id,
                // Luật mới: tiến độ = số đơn đã nhận thưởng (x/5), tiền = tổng thưởng người giới thiệu.
                'completed_orders' => 0,
                'status' => Referral::STATUS_PENDING,
                'reward_amount' => 0,
            ]);

            if ($referredUser->referred_by === null) {
                $referredUser->update(['referred_by' => $referrer->id]);
            }

            return $referral;
        });
    }

    /**
     * Gọi ngay sau khi tiền hoàn của $item được cộng vào ví (WalletService::creditCashback).
     * Idempotent: chạy lại cho cùng item không cộng thêm.
     */
    public function awardOrderBonus(AffiliateOrderItem $item): void
    {
        if ($item->user_id === null || (float) $item->cashback_amount <= 0) {
            return;
        }

        DB::transaction(function () use ($item) {
            $referral = Referral::where('referred_user_id', $item->user_id)
                ->lockForUpdate()
                ->first();

            if ($referral === null || $this->isLegacyRewarded($referral)) {
                return;
            }

            $referrer = $referral->referrer;
            $newUser = User::find($item->user_id);
            if ($newUser === null) {
                return;
            }

            $orders = $this->activeBonusOrders($referral);
            $key = self::orderKey($item);

            if (! in_array($key, $orders, true)) {
                if (count($orders) >= Referral::BONUS_ORDER_LIMIT) {
                    return;
                }
                $orders[] = $key;
            }
            $slot = array_search($key, $orders, true) + 1;
            $limit = Referral::BONUS_ORDER_LIMIT;

            $base = $this->afterTaxCommission($item);
            $newUserExtra = max(0, self::percentOf($base, Referral::NEW_USER_PERCENT) - (int) floor((float) $item->cashback_amount));
            $referrerAmount = $referrer !== null ? self::percentOf($base, Referral::REFERRER_PERCENT) : 0;

            $meta = [
                'referral_id' => $referral->id,
                'slot' => $slot,
                'after_tax_commission' => $base,
            ];

            if ($newUserExtra > 0) {
                $this->walletService->creditReferralBonus(
                    $item,
                    $newUser,
                    Referral::REF_NEW_USER_BONUS,
                    (float) $newUserExtra,
                    'Thưởng bạn mới: tăng lên '.Referral::NEW_USER_PERCENT."% hoa hồng (đơn {$slot}/{$limit})",
                    $meta,
                );
            }

            if ($referrerAmount > 0) {
                $this->walletService->creditReferralBonus(
                    $item,
                    $referrer,
                    Referral::REF_REFERRER_BONUS,
                    (float) $referrerAmount,
                    'Thưởng giới thiệu bạn '.$newUser->username.': '.Referral::REFERRER_PERCENT."% hoa hồng (đơn {$slot}/{$limit})",
                    $meta + ['referred_username' => $newUser->username],
                );
            }

            $this->syncProgress($referral);
        });
    }

    /**
     * Gọi sau khi tiền hoàn của $item bị thu hồi (WalletService::reverseCashback).
     * Thu hồi từng dòng thưởng độc lập: một bên không đủ số dư không chặn bên kia.
     */
    public function revokeOrderBonus(AffiliateOrderItem $item): void
    {
        $revoked = false;

        foreach (Referral::BONUS_REFERENCE_TYPES as $type) {
            try {
                $revoked = $this->walletService->reverseReferralBonus($item, $type) !== null || $revoked;
            } catch (\Throwable $e) {
                Log::warning('Referral bonus reversal failed', [
                    'affiliate_order_item_id' => $item->id,
                    'reference_type' => $type,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($revoked && $item->user_id !== null) {
            $referral = Referral::where('referred_user_id', $item->user_id)->first();
            if ($referral !== null) {
                $this->syncProgress($referral);
            }
        }
    }

    /** Hoa hồng sau thuế của một dòng đơn (đ, đã làm tròn xuống như công thức tiền hoàn). */
    public function afterTaxCommission(AffiliateOrderItem $item): int
    {
        if (strcasecmp((string) $item->platform, 'Shopee') === 0) {
            // Tương đương floor(commission × 0.90) nhưng tính bằng số nguyên (tránh sai số float).
            return intdiv(max(0, (int) round((float) $item->total_product_commission * 100)) * 90, 10000);
        }

        return max(0, (int) floor((float) $item->net_commission));
    }

    /**
     * Các đơn (platform|order_id) đang giữ suất thưởng của lượt giới thiệu, theo thứ tự được thưởng.
     * Một đơn giữ suất khi còn ít nhất một dòng thưởng (bạn mới hoặc người giới thiệu) chưa bị thu hồi.
     *
     * @return list<string>
     */
    public function activeBonusOrders(Referral $referral): array
    {
        $rows = DB::table('wallet_transactions as w')
            ->join('affiliate_order_items as i', 'i.id', '=', 'w.reference_id')
            ->whereIn('w.reference_type', Referral::BONUS_REFERENCE_TYPES)
            ->where('w.type', WalletTransaction::TYPE_REFERRAL)
            ->where('w.status', WalletTransaction::STATUS_COMPLETED)
            ->where('i.user_id', $referral->referred_user_id)
            ->whereNotExists(function ($q) {
                $q->selectRaw('1')
                    ->from('wallet_transactions as r')
                    ->whereColumn('r.reference_type', 'w.reference_type')
                    ->whereColumn('r.reference_id', 'w.reference_id')
                    ->where('r.type', WalletTransaction::TYPE_REFUND)
                    ->where('r.status', WalletTransaction::STATUS_COMPLETED);
            })
            ->orderBy('w.id')
            ->get(['i.platform', 'i.order_id']);

        $orders = [];
        foreach ($rows as $row) {
            $key = $row->platform.'|'.$row->order_id;
            if (! in_array($key, $orders, true)) {
                $orders[] = $key;
            }
        }

        return $orders;
    }

    /** Tổng thưởng (còn hiệu lực) người giới thiệu đã nhận từ một lượt giới thiệu. */
    public function referrerBonusTotal(Referral $referral): float
    {
        $base = WalletTransaction::query()
            ->join('affiliate_order_items as i', 'i.id', '=', 'wallet_transactions.reference_id')
            ->where('wallet_transactions.user_id', $referral->referrer_id)
            ->where('wallet_transactions.reference_type', Referral::REF_REFERRER_BONUS)
            ->where('wallet_transactions.status', WalletTransaction::STATUS_COMPLETED)
            ->where('i.user_id', $referral->referred_user_id);

        $credit = (float) (clone $base)->where('wallet_transactions.type', WalletTransaction::TYPE_REFERRAL)->sum('wallet_transactions.amount');
        $debit = (float) (clone $base)->where('wallet_transactions.type', WalletTransaction::TYPE_REFUND)->sum('wallet_transactions.amount');

        return max(0, $credit - $debit);
    }

    /** Lượt đã được thưởng 20.000đ theo luật cũ (có giao dịch reference_type='referral'). */
    public function isLegacyRewarded(Referral $referral): bool
    {
        return $this->walletService->findReferralCredit($referral) !== null;
    }

    /** Cập nhật tiến độ x/5, trạng thái và tổng thưởng người giới thiệu cho trang Quản lý giới thiệu. */
    private function syncProgress(Referral $referral): void
    {
        $count = count($this->activeBonusOrders($referral));

        $referral->update([
            'completed_orders' => $count,
            'status' => $count >= Referral::BONUS_ORDER_LIMIT ? Referral::STATUS_COMPLETED : Referral::STATUS_PENDING,
            'reward_amount' => (int) floor($this->referrerBonusTotal($referral)),
        ]);
    }

    private static function orderKey(AffiliateOrderItem $item): string
    {
        return $item->platform.'|'.$item->order_id;
    }

    /** floor(amount × percent / 100) bằng số nguyên. */
    private static function percentOf(int $amount, int $percent): int
    {
        return intdiv($amount * $percent, 100);
    }
}
