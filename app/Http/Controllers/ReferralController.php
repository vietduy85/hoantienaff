<?php

namespace App\Http\Controllers;

use App\Models\Referral;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\ReferralService;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ReferralController extends Controller
{
    public function index(): View
    {
        $user = auth()->user();

        $referrals = Referral::with('referredUser')
            ->where('referrer_id', $user->id)
            ->orderByDesc('id')
            ->get();

        $invitedCount = $referrals->count();

        // Tiền thưởng (đã trừ phần bị thu hồi) theo loại: người giới thiệu (luật cũ 20k + 25%/đơn)
        // và thưởng bạn mới của chính user này.
        $net = function (array $referenceTypes) use ($user): float {
            $q = WalletTransaction::where('user_id', $user->id)
                ->where('status', WalletTransaction::STATUS_COMPLETED)
                ->whereIn('reference_type', $referenceTypes);

            return max(0, (float) (clone $q)->where('type', WalletTransaction::TYPE_REFERRAL)->sum('amount')
                - (float) (clone $q)->where('type', WalletTransaction::TYPE_REFUND)->sum('amount'));
        };

        $receivedAmount = $net(['referral', Referral::REF_REFERRER_BONUS]);

        $service = app(ReferralService::class);
        $referralLink = $service->referralLink($user);

        // User này được người khác giới thiệu (luật mới) ⇒ hiện tiến độ thưởng bạn mới.
        $ownReferral = Referral::with('referrer')->where('referred_user_id', $user->id)->first();
        $ownBonus = null;
        if ($ownReferral !== null && $ownReferral->rewarded_at === null) {
            $ownBonus = [
                'referrer' => $ownReferral->referrer?->username,
                'orders' => count($service->activeBonusOrders($ownReferral)),
                'amount' => $net([Referral::REF_NEW_USER_BONUS]),
            ];
        }

        return view('referrals.index', [
            'user' => $user,
            'referrals' => $referrals,
            'invitedCount' => $invitedCount,
            'receivedAmount' => $receivedAmount,
            'referralLink' => $referralLink,
            'bonusOrders' => Referral::BONUS_ORDER_LIMIT,
            'newUserPercent' => Referral::NEW_USER_PERCENT,
            'referrerPercent' => Referral::REFERRER_PERCENT,
            'ownBonus' => $ownBonus,
        ]);
    }

    public function statistics(Request $request): View
    {
        $search = trim((string) $request->query('user', ''));

        $query = User::query()
            ->join('referrals', 'referrals.referrer_id', '=', 'users.id')
            ->selectRaw('
                users.id as user_id,
                users.username as username,
                users.name as name,
                COUNT(referrals.id) as total_referrals,
                SUM(CASE WHEN referrals.status = ? THEN 1 ELSE 0 END) as completed_referrals,
                SUM(CASE WHEN referrals.status = ? THEN 1 ELSE 0 END) as pending_referrals
            ', [Referral::STATUS_COMPLETED, Referral::STATUS_PENDING])
            ->groupBy('users.id', 'users.username', 'users.name')
            ->havingRaw('COUNT(referrals.id) > 0');

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('users.username', 'like', "%{$search}%")
                    ->orWhere('users.name', 'like', "%{$search}%");
            });
        }

        $rows = $query
            ->orderByDesc('total_referrals')
            ->orderByDesc('users.id')
            ->paginate(25)
            ->withQueryString();

        foreach ($rows as $row) {
            $row->total_referrals = (int) $row->total_referrals;
            $row->completed_referrals = (int) $row->completed_referrals;
            $row->pending_referrals = (int) $row->pending_referrals;
        }

        $summary = [
            'referrers' => (int) Referral::distinct()->count('referrer_id'),
            'total_referrals' => (int) Referral::count(),
            'completed_referrals' => (int) Referral::where('status', Referral::STATUS_COMPLETED)->count(),
        ];

        return view('referrals.statistics', [
            'rows' => $rows,
            'search' => $search,
            'summary' => $summary,
            'statusCompleted' => Referral::STATUS_COMPLETED,
            'statusPending' => Referral::STATUS_PENDING,
        ]);
    }
}
