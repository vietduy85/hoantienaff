<?php

namespace App\Services;

use App\Exceptions\DuplicateCashbackException;
use App\Exceptions\DuplicateWithdrawException;
use App\Exceptions\InsufficientBalanceException;
use App\Exceptions\InvalidWithdrawException;
use App\Models\AffiliateOrderItem;
use App\Models\Referral;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\WithdrawRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class WalletService
{
    private const RUNNING_NO_PREFIX = 'WT';

    private const SEQ_PAD_LENGTH = 4;

    public function creditCashback(AffiliateOrderItem $item, bool $throwOnDuplicate = true): ?WalletTransaction
    {
        $user = $item->user;

        if ($user === null) {
            return null;
        }

        return DB::transaction(function () use ($item, $user, $throwOnDuplicate) {
            // Lock the user row FIRST so the duplicate check and the balance
            // read are serialized against any concurrent credit (same item or a
            // different item of the same user), preventing lost updates.
            $user = User::where('id', $user->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($this->isCashbackCredited($item)) {
                if ($throwOnDuplicate) {
                    throw new DuplicateCashbackException($item->id);
                }

                Log::warning('Duplicate cashback skipped', [
                    'affiliate_order_item_id' => $item->id,
                    'order_id' => $item->order_id,
                    'user_id' => $item->user_id,
                ]);

                return null;
            }

            $runningNo = $this->generateRunningNo();
            $balanceBefore = $this->getBalance($user);
            $amount = (float) $item->cashback_amount;
            $balanceAfter = $balanceBefore + $amount;

            $transaction = WalletTransaction::create([
                'running_no' => $runningNo,
                'user_id' => $user->id,
                'username' => $user->username,
                'platform' => $item->platform,
                'type' => WalletTransaction::TYPE_CASHBACK,
                'direction' => WalletTransaction::DIRECTION_CREDIT,
                'amount' => $amount,
                'balance_before' => $balanceBefore,
                'balance_after' => $balanceAfter,
                'reference_type' => 'affiliate_order_item',
                'reference_id' => $item->id,
                'description' => 'Cashback đơn hàng '.$item->order_id,
                'status' => WalletTransaction::STATUS_COMPLETED,
                'completed_at' => now(),
                'processed_by' => null,
                'metadata' => [
                    'order_id' => $item->order_id,
                ],
            ]);

            $user->wallet_balance = $balanceAfter;
            $user->total_earned = (float) $user->total_earned + $amount;
            $user->save();

            $this->processReferralForItem($item);

            return $transaction;
        });
    }

    public function debitWithdraw(WithdrawRequest $request, User $admin): WalletTransaction
    {
        if (! $request->isPending()) {
            throw new InvalidWithdrawException(
                sprintf(
                    'Yêu cầu rút tiền #%d không ở trạng thái pending (hiện tại: %s).',
                    $request->id,
                    $request->status,
                )
            );
        }

        if ($this->isWithdrawCredited($request)) {
            throw new DuplicateWithdrawException($request->id);
        }

        $user = $request->user;

        $balance = $this->getBalance($user);
        $amount = (float) $request->amount;

        if ($balance < $amount) {
            throw new InsufficientBalanceException($balance, $amount);
        }

        return DB::transaction(function () use ($request, $user, $admin, $balance, $amount) {
            $runningNo = $this->generateRunningNo();
            $balanceAfter = $balance - $amount;

            $transaction = WalletTransaction::create([
                'running_no' => $runningNo,
                'user_id' => $user->id,
                'username' => $user->username,
                'platform' => null,
                'type' => WalletTransaction::TYPE_WITHDRAW,
                'direction' => WalletTransaction::DIRECTION_DEBIT,
                'amount' => $amount,
                'balance_before' => $balance,
                'balance_after' => $balanceAfter,
                'reference_type' => 'withdraw_request',
                'reference_id' => $request->id,
                'description' => 'Rút tiền '.$request->bank_name,
                'status' => WalletTransaction::STATUS_COMPLETED,
                'completed_at' => now(),
                'processed_by' => $admin->id,
                'metadata' => [
                    'bank' => $request->bank_name,
                    'account_number' => $request->bank_account,
                    'account_name' => $request->account_name,
                ],
            ]);

            $user->wallet_balance = $balanceAfter;
            $user->save();

            $request->update([
                'status' => WithdrawRequest::STATUS_PAID,
                'processed_by_user_id' => $admin->id,
                'processed_at' => now(),
            ]);

            return $transaction;
        });
    }

    public function completeWithdraw(WithdrawRequest $request, User $admin): WalletTransaction
    {
        return DB::transaction(function () use ($request, $admin) {
            $request = WithdrawRequest::where('id', $request->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $request->isPending()) {
                throw new InvalidWithdrawException(
                    sprintf(
                        'Yêu cầu rút tiền #%d không ở trạng thái pending (hiện tại: %s).',
                        $request->id,
                        $request->status,
                    )
                );
            }

            $transaction = WalletTransaction::where('reference_type', 'withdraw_request')
                ->where('reference_id', $request->id)
                ->where('type', WalletTransaction::TYPE_WITHDRAW)
                ->where('status', WalletTransaction::STATUS_PENDING)
                ->lockForUpdate()
                ->firstOrFail();

            $user = User::where('id', $request->user_id)
                ->lockForUpdate()
                ->firstOrFail();

            $balance = (float) $user->wallet_balance;
            $amount = (float) $request->amount;

            if ($balance < $amount) {
                throw new InsufficientBalanceException($balance, $amount);
            }

            $balanceAfter = $balance - $amount;

            $transaction->update([
                'status' => WalletTransaction::STATUS_COMPLETED,
                'balance_before' => $balance,
                'balance_after' => $balanceAfter,
                'completed_at' => now(),
                'processed_by' => $admin->id,
            ]);

            $user->wallet_balance = $balanceAfter;
            $user->total_withdrawn = (float) $user->total_withdrawn + $amount;
            $user->save();

            $request->update([
                'status' => WithdrawRequest::STATUS_PAID,
                'processed_by_user_id' => $admin->id,
                'processed_at' => now(),
            ]);

            return $transaction->fresh();
        });
    }

    public function rejectWithdraw(WithdrawRequest $request, User $admin, ?string $note = null): WithdrawRequest
    {
        if (! $request->isPending()) {
            throw new InvalidWithdrawException(
                sprintf(
                    'Yêu cầu rút tiền #%d không ở trạng thái pending (hiện tại: %s).',
                    $request->id,
                    $request->status,
                )
            );
        }

        $transaction = WalletTransaction::where('reference_type', 'withdraw_request')
            ->where('reference_id', $request->id)
            ->where('type', WalletTransaction::TYPE_WITHDRAW)
            ->where('status', WalletTransaction::STATUS_PENDING)
            ->firstOrFail();

        $transaction->update([
            'status' => WalletTransaction::STATUS_CANCELLED,
            'completed_at' => now(),
            'processed_by' => $admin->id,
            'metadata' => array_merge($transaction->metadata ?? [], [
                'reject_reason' => $note,
            ]),
        ]);

        $request->update([
            'status' => WithdrawRequest::STATUS_REJECTED,
            'processed_by_user_id' => $admin->id,
            'processed_at' => now(),
            'note' => $note,
        ]);

        return $request->fresh();
    }

    public function adjust(
        User $user,
        float $amount,
        string $direction,
        string $reason,
        ?User $admin = null,
        ?array $metadata = null,
    ): WalletTransaction {
        return DB::transaction(function () use ($user, $amount, $direction, $reason, $admin, $metadata) {
            // Lock the user row so two concurrent adjustments cannot corrupt
            // wallet_balance. The debit-amount check runs against the locked,
            // fresh balance to prevent the balance going negative.
            $user = User::where('id', $user->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($direction === WalletTransaction::DIRECTION_DEBIT) {
                $balance = $this->getBalance($user);
                if ($balance < $amount) {
                    throw new InsufficientBalanceException($balance, $amount);
                }
            }

            $runningNo = $this->generateRunningNo();
            $balanceBefore = $this->getBalance($user);
            $balanceAfter = $direction === WalletTransaction::DIRECTION_CREDIT
                ? $balanceBefore + $amount
                : $balanceBefore - $amount;

            $transaction = WalletTransaction::create([
                'running_no' => $runningNo,
                'user_id' => $user->id,
                'username' => $user->username,
                'platform' => null,
                'type' => WalletTransaction::TYPE_ADJUSTMENT,
                'direction' => $direction,
                'amount' => $amount,
                'balance_before' => $balanceBefore,
                'balance_after' => $balanceAfter,
                'reference_type' => 'manual',
                'reference_id' => null,
                'description' => $reason,
                'status' => WalletTransaction::STATUS_COMPLETED,
                'completed_at' => now(),
                'processed_by' => $admin?->id,
                'metadata' => $metadata ?? ['reason' => $reason],
            ]);

            $user->wallet_balance = $balanceAfter;
            $user->save();

            return $transaction;
        });
    }

    /**
     * Trừ phí AI (Gemini) đã quyết toán theo tuần.
     *
     * PHẢI gọi trong transaction với `$user` đã `lockForUpdate()` (xem
     * `GeminiWeeklySettlement`). Ghi dạng `adjustment` + `reference_type =
     * 'gemini_settlement'` để dùng lại enum `type` sẵn có (không đổi schema bảng ví);
     * unique index (reference_type, reference_id, type) chặn trừ trùng một quyết toán.
     * Không đụng `total_earned` (đây không phải khoản kiếm được).
     *
     * @param  array<string, mixed>  $metadata
     */
    public function debitAiUsage(User $user, float $amount, int $settlementId, string $description, array $metadata = []): WalletTransaction
    {
        $balanceBefore = $this->getBalance($user);

        if ($amount <= 0 || $balanceBefore < $amount) {
            throw new InsufficientBalanceException($balanceBefore, $amount);
        }

        $balanceAfter = round($balanceBefore - $amount, 2);

        $transaction = WalletTransaction::create([
            'running_no' => $this->generateRunningNo(),
            'user_id' => $user->id,
            'username' => $user->username,
            'platform' => null,
            'type' => WalletTransaction::TYPE_ADJUSTMENT,
            'direction' => WalletTransaction::DIRECTION_DEBIT,
            'amount' => $amount,
            'balance_before' => $balanceBefore,
            'balance_after' => $balanceAfter,
            'reference_type' => 'gemini_settlement',
            'reference_id' => $settlementId,
            'description' => $description,
            'status' => WalletTransaction::STATUS_COMPLETED,
            'completed_at' => now(),
            'processed_by' => null,
            'metadata' => $metadata + ['source' => 'gemini_ai_weekly'],
        ]);

        $user->wallet_balance = $balanceAfter;
        $user->save();

        return $transaction;
    }

    /**
     * Trừ phí MỘT lượt gọi AI ngay sau lượt đó (thay cho quyết toán theo tuần).
     *
     * PHẢI gọi trong transaction với `$user` đã `lockForUpdate()` (xem
     * `GeminiUsageRecorder::charge`). `reference_type = 'gemini_usage_log'`, `reference_id`
     * = id lượt gọi; unique index (reference_type, reference_id, type) chặn trừ trùng một
     * lượt. Không làm ví âm và không chen vào tiền đang chờ rút (so với số dư KHẢ DỤNG).
     * Không đụng `total_earned`.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function debitAiCall(User $user, float $amount, int $usageLogId, string $description, array $metadata = []): WalletTransaction
    {
        $balanceBefore = $this->getBalance($user);

        if ($amount <= 0 || $this->getAvailableBalance($user) < $amount) {
            throw new InsufficientBalanceException($balanceBefore, $amount);
        }

        $balanceAfter = round($balanceBefore - $amount, 2);

        $transaction = WalletTransaction::create([
            'running_no' => $this->generateRunningNo(),
            'user_id' => $user->id,
            'username' => $user->username,
            'platform' => null,
            'type' => WalletTransaction::TYPE_ADJUSTMENT,
            'direction' => WalletTransaction::DIRECTION_DEBIT,
            'amount' => $amount,
            'balance_before' => $balanceBefore,
            'balance_after' => $balanceAfter,
            'reference_type' => 'gemini_usage_log',
            'reference_id' => $usageLogId,
            'description' => $description,
            'status' => WalletTransaction::STATUS_COMPLETED,
            'completed_at' => now(),
            'processed_by' => null,
            'metadata' => $metadata + ['source' => 'gemini_ai_call'],
        ]);

        $user->wallet_balance = $balanceAfter;
        $user->save();

        return $transaction;
    }

    /**
     * Cộng tiền chào mừng cho tài khoản MỚI đăng ký (`services.wallet.welcome_bonus`, mặc
     * định 1.000đ). Tiền thường: dùng trả phí AI và rút theo quy định rút tiền hiện có.
     *
     * Idempotent theo user: `reference_type = 'welcome_bonus'`, `reference_id = user id`
     * (+ unique index của ví) — gọi lại không cộng thêm. Cần `username` (cột ví NOT NULL):
     * tài khoản Google chỉ được cộng sau khi hoàn tất hồ sơ. Không đụng `total_earned`
     * (không phải tiền hoàn mua sắm).
     */
    public function creditWelcomeBonus(User $user): ?WalletTransaction
    {
        $amount = (float) config('services.wallet.welcome_bonus', 1000);

        if ($amount <= 0) {
            return null;
        }

        return DB::transaction(function () use ($user, $amount): ?WalletTransaction {
            $user = User::where('id', $user->id)->lockForUpdate()->firstOrFail();

            if ((string) $user->username === '') {
                return null;
            }

            $exists = WalletTransaction::where('reference_type', 'welcome_bonus')
                ->where('reference_id', $user->id)
                ->where('type', WalletTransaction::TYPE_BONUS)
                ->exists();

            if ($exists) {
                return null;
            }

            $balanceBefore = $this->getBalance($user);
            $balanceAfter = round($balanceBefore + $amount, 2);

            $transaction = WalletTransaction::create([
                'running_no' => $this->generateRunningNo(),
                'user_id' => $user->id,
                'username' => $user->username,
                'platform' => null,
                'type' => WalletTransaction::TYPE_BONUS,
                'direction' => WalletTransaction::DIRECTION_CREDIT,
                'amount' => $amount,
                'balance_before' => $balanceBefore,
                'balance_after' => $balanceAfter,
                'reference_type' => 'welcome_bonus',
                'reference_id' => $user->id,
                'description' => 'Chào mừng bạn đến HoanTienPro.VN',
                'status' => WalletTransaction::STATUS_COMPLETED,
                'completed_at' => now(),
                'processed_by' => null,
                'metadata' => ['source' => 'welcome_bonus'],
            ]);

            $user->wallet_balance = $balanceAfter;
            $user->save();

            return $transaction;
        });
    }

    public function getBalance(User $user): float
    {
        return (float) $user->wallet_balance;
    }

    public function getAvailableBalance(User $user): float
    {
        $balance = $this->getBalance($user);

        $pendingWithdrawTotal = (float) WithdrawRequest::where('user_id', $user->id)
            ->where('status', WithdrawRequest::STATUS_PENDING)
            ->sum('amount');

        return max(0, $balance - $pendingWithdrawTotal);
    }

    public function createWithdrawRequest(User $user, float $amount): WithdrawRequest
    {
        return DB::transaction(function () use ($user, $amount) {
            if (! $user->bank_name || ! $user->bank_account_number || ! $user->bank_account_name) {
                throw ValidationException::withMessages([
                    'bank_info' => __('Bạn chưa cập nhật thông tin ngân hàng.'),
                ]);
            }

            if ($this->getAvailableBalance($user) < $amount) {
                throw ValidationException::withMessages([
                    'amount' => __('Số dư khả dụng không đủ.'),
                ]);
            }

            $existsPending = WithdrawRequest::where('user_id', $user->id)
                ->where('status', WithdrawRequest::STATUS_PENDING)
                ->lockForUpdate()
                ->exists();

            if ($existsPending) {
                throw ValidationException::withMessages([
                    'amount' => __('Bạn đang có một yêu cầu rút tiền chờ xử lý. Vui lòng đợi hệ thống xử lý hoặc hủy yêu cầu hiện tại trước khi tạo yêu cầu mới.'),
                ]);
            }

            $runningNo = $this->generateWithdrawRunningNo();
            $balance = $this->getBalance($user);

            $request = WithdrawRequest::create([
                'running_no' => $runningNo,
                'user_id' => $user->id,
                'username' => $user->username,
                'amount' => $amount,
                'bank_name' => $user->bank_name,
                'bank_account' => $user->bank_account_number,
                'account_name' => $user->bank_account_name,
                'status' => WithdrawRequest::STATUS_PENDING,
                'processed_by_user_id' => null,
                'processed_at' => null,
                'note' => null,
            ]);

            WalletTransaction::create([
                'running_no' => $this->generateRunningNo(),
                'user_id' => $user->id,
                'username' => $user->username,
                'platform' => null,
                'type' => WalletTransaction::TYPE_WITHDRAW,
                'direction' => WalletTransaction::DIRECTION_DEBIT,
                'amount' => $amount,
                'balance_before' => $balance,
                'balance_after' => $balance,
                'reference_type' => 'withdraw_request',
                'reference_id' => $request->id,
                'description' => 'Rút tiền '.$user->bank_name,
                'status' => WalletTransaction::STATUS_PENDING,
                'completed_at' => null,
                'processed_by' => null,
                'metadata' => [
                    'withdraw_running_no' => $runningNo,
                    'bank' => $user->bank_name,
                    'account_number' => $user->bank_account_number,
                    'account_name' => $user->bank_account_name,
                ],
            ]);

            return $request;
        });
    }

    // TODO: Use RunningNumberService for centralized running number generation
    public function generateWithdrawRunningNo(): string
    {
        $today = now()->format('Ymd');
        $prefix = 'WR'.$today;

        $lastRunningNo = WithdrawRequest::where('running_no', 'like', $prefix.'%')
            ->lockForUpdate()
            ->max('running_no');

        if ($lastRunningNo) {
            $lastSeq = (int) substr($lastRunningNo, strlen($prefix));
            $newSeq = $lastSeq + 1;
        } else {
            $newSeq = 1;
        }

        return $prefix.str_pad((string) $newSeq, self::SEQ_PAD_LENGTH, '0', STR_PAD_LEFT);
    }

    public function isWithdrawCredited(WithdrawRequest $request): bool
    {
        return WalletTransaction::where('reference_type', 'withdraw_request')
            ->where('reference_id', $request->id)
            ->where('type', WalletTransaction::TYPE_WITHDRAW)
            ->where('status', WalletTransaction::STATUS_COMPLETED)
            ->exists();
    }

    public function syncBalance(User $user): float
    {
        $totals = WalletTransaction::where('user_id', $user->id)
            ->where('status', WalletTransaction::STATUS_COMPLETED)
            ->selectRaw(
                "COALESCE(SUM(CASE WHEN direction = 'credit' THEN amount ELSE 0 END), 0) as total_credits,
                 COALESCE(SUM(CASE WHEN direction = 'debit' THEN amount ELSE 0 END), 0) as total_debits"
            )
            ->first();

        $user->wallet_balance = (float) $totals->total_credits - (float) $totals->total_debits;
        $user->total_earned = (float) $totals->total_credits;
        $user->save();

        return $user->wallet_balance;
    }

    public function isCashbackCredited(AffiliateOrderItem $item): bool
    {
        return WalletTransaction::where('reference_type', 'affiliate_order_item')
            ->where('reference_id', $item->id)
            ->where('type', WalletTransaction::TYPE_CASHBACK)
            ->where('status', WalletTransaction::STATUS_COMPLETED)
            ->exists();
    }

    /**
     * Ghi tiền thưởng giới thiệu vào ví referrer.
     *
     * Idempotent: chỉ ghi MỘT LẦN cho một referral (reference_type='referral',
     * reference_id=referral.id). Hàng rào gồm (1) check trước, (2) re-check sau
     * khi lockForUpdate user, (3) unique index (reference_type, reference_id,
     * type) ở DB là backstop cuối.
     */
    public function creditReferral(Referral $referral): ?WalletTransaction
    {
        $existing = $this->findReferralCredit($referral);

        if ($existing !== null) {
            return $existing;
        }

        $referrer = $referral->referrer;

        if ($referrer === null) {
            return null;
        }

        $amount = (float) $referral->reward_amount;

        if ($amount <= 0) {
            return null;
        }

        return DB::transaction(function () use ($referral, $referrer, $amount) {
            $referrer = User::where('id', $referrer->id)
                ->lockForUpdate()
                ->firstOrFail();

            $existing = $this->findReferralCredit($referral);

            if ($existing !== null) {
                return $existing;
            }

            $runningNo = $this->generateRunningNo();
            $balanceBefore = $this->getBalance($referrer);
            $balanceAfter = $balanceBefore + $amount;

            $transaction = WalletTransaction::create([
                'running_no' => $runningNo,
                'user_id' => $referrer->id,
                'username' => $referrer->username,
                'platform' => null,
                'type' => WalletTransaction::TYPE_REFERRAL,
                'direction' => WalletTransaction::DIRECTION_CREDIT,
                'amount' => $amount,
                'balance_before' => $balanceBefore,
                'balance_after' => $balanceAfter,
                'reference_type' => 'referral',
                'reference_id' => $referral->id,
                'description' => 'Thưởng giới thiệu bạn bè: '.$referral->referred_user_id,
                'status' => WalletTransaction::STATUS_COMPLETED,
                'completed_at' => now(),
                'processed_by' => null,
                'metadata' => [
                    'referral_id' => $referral->id,
                    'referred_user_id' => $referral->referred_user_id,
                    'referred_username' => $referral->referredUser?->username,
                ],
            ]);

            $referrer->wallet_balance = $balanceAfter;
            $referrer->total_earned = (float) $referrer->total_earned + $amount;
            $referrer->save();

            return $transaction;
        });
    }

    public function findReferralCredit(Referral $referral): ?WalletTransaction
    {
        return WalletTransaction::where('reference_type', 'referral')
            ->where('reference_id', $referral->id)
            ->where('type', WalletTransaction::TYPE_REFERRAL)
            ->where('status', WalletTransaction::STATUS_COMPLETED)
            ->first();
    }

    /**
     * Ghi một dòng thưởng giới thiệu THEO ĐƠN (luật 75% / 25%) vào ví $beneficiary.
     *
     * Idempotent theo (reference_type, reference_id = affiliate_order_items.id, type=referral):
     * check trước, re-check sau khi khoá user, unique index ở DB là backstop cuối.
     */
    public function creditReferralBonus(
        AffiliateOrderItem $item,
        User $beneficiary,
        string $referenceType,
        float $amount,
        string $description,
        array $metadata = [],
    ): ?WalletTransaction {
        if ($amount <= 0) {
            return null;
        }

        return DB::transaction(function () use ($item, $beneficiary, $referenceType, $amount, $description, $metadata) {
            $user = User::where('id', $beneficiary->id)
                ->lockForUpdate()
                ->firstOrFail();

            $existing = $this->findReferralBonus($item, $referenceType, WalletTransaction::TYPE_REFERRAL);
            if ($existing !== null) {
                return $existing;
            }

            $balanceBefore = $this->getBalance($user);
            $balanceAfter = $balanceBefore + $amount;

            $transaction = WalletTransaction::create([
                'running_no' => $this->generateRunningNo(),
                'user_id' => $user->id,
                'username' => $user->username,
                'platform' => $item->platform,
                'type' => WalletTransaction::TYPE_REFERRAL,
                'direction' => WalletTransaction::DIRECTION_CREDIT,
                'amount' => $amount,
                'balance_before' => $balanceBefore,
                'balance_after' => $balanceAfter,
                'reference_type' => $referenceType,
                'reference_id' => $item->id,
                'description' => $description,
                'status' => WalletTransaction::STATUS_COMPLETED,
                'completed_at' => now(),
                'processed_by' => null,
                'metadata' => array_merge(['order_id' => $item->order_id], $metadata),
            ]);

            $user->wallet_balance = $balanceAfter;
            $user->total_earned = (float) $user->total_earned + $amount;
            $user->save();

            return $transaction;
        });
    }

    /**
     * Thu hồi một dòng thưởng giới thiệu theo đơn (đơn bị hoàn/huỷ sau khi đã thưởng).
     * Ghi TYPE_REFUND / debit cùng reference ⇒ unique index đảm bảo chỉ thu hồi một lần.
     * Số dư không đủ ⇒ ném InsufficientBalanceException, không ghi gì (giống reverseCashback).
     */
    public function reverseReferralBonus(AffiliateOrderItem $item, string $referenceType): ?WalletTransaction
    {
        $credit = $this->findReferralBonus($item, $referenceType, WalletTransaction::TYPE_REFERRAL);

        if ($credit === null || $this->findReferralBonus($item, $referenceType, WalletTransaction::TYPE_REFUND) !== null) {
            return null;
        }

        return DB::transaction(function () use ($item, $credit, $referenceType) {
            $user = User::where('id', $credit->user_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($this->findReferralBonus($item, $referenceType, WalletTransaction::TYPE_REFUND) !== null) {
                return null;
            }

            $amount = (float) $credit->amount;
            $balanceBefore = $this->getBalance($user);

            if ($balanceBefore < $amount) {
                throw new InsufficientBalanceException($balanceBefore, $amount);
            }

            $balanceAfter = $balanceBefore - $amount;

            $transaction = WalletTransaction::create([
                'running_no' => $this->generateRunningNo(),
                'user_id' => $user->id,
                'username' => $user->username,
                'platform' => $item->platform,
                'type' => WalletTransaction::TYPE_REFUND,
                'direction' => WalletTransaction::DIRECTION_DEBIT,
                'amount' => $amount,
                'balance_before' => $balanceBefore,
                'balance_after' => $balanceAfter,
                'reference_type' => $referenceType,
                'reference_id' => $item->id,
                'description' => 'Thu hồi thưởng giới thiệu (đơn bị hoàn/huỷ)',
                'status' => WalletTransaction::STATUS_COMPLETED,
                'completed_at' => now(),
                'processed_by' => null,
                'metadata' => [
                    'order_id' => $item->order_id,
                    'reverses_id' => $credit->id,
                ],
            ]);

            $user->wallet_balance = $balanceAfter;
            $user->save();

            return $transaction;
        });
    }

    public function findReferralBonus(AffiliateOrderItem $item, string $referenceType, string $type): ?WalletTransaction
    {
        return WalletTransaction::where('reference_type', $referenceType)
            ->where('reference_id', $item->id)
            ->where('type', $type)
            ->where('status', WalletTransaction::STATUS_COMPLETED)
            ->first();
    }

    /** Thưởng giới thiệu theo đơn: lỗi ở đây KHÔNG được làm hỏng việc cộng tiền hoàn gốc. */
    private function processReferralForItem(AffiliateOrderItem $item): void
    {
        try {
            app(ReferralService::class)->awardOrderBonus($item);
        } catch (\Throwable $e) {
            Log::warning('Referral bonus skipped after cashback credit', [
                'affiliate_order_item_id' => $item->id,
                'user_id' => $item->user_id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /** Thu hồi thưởng giới thiệu theo đơn: lỗi ở đây KHÔNG được chặn việc thu hồi tiền hoàn gốc. */
    private function revokeReferralForItem(AffiliateOrderItem $item): void
    {
        try {
            app(ReferralService::class)->revokeOrderBonus($item);
        } catch (\Throwable $e) {
            Log::warning('Referral bonus reversal skipped after cashback reversal', [
                'affiliate_order_item_id' => $item->id,
                'user_id' => $item->user_id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Reverse a previously credited cashback for a refunded/reversed order.
     *
     * Writes a TYPE_REFUND / DIRECTION_DEBIT ledger row keyed to the same
     * affiliate_order_item. The database unique constraint on
     * (reference_type, reference_id, type) guarantees a single reversal per
     * item even under concurrent requests. total_earned is intentionally NOT
     * decremented so it stays consistent with syncBalance() (which recomputes
     * it as the sum of credit rows only).
     *
     * @param  AffiliateOrderItem  $item  The order item that was refunded.
     * @param  bool  $throwOnDuplicate  When true throws DuplicateCashbackException
     *                                  if a reversal already exists for this item; otherwise returns null.
     * @return ?WalletTransaction The newly created reversal transaction, or
     *                            null if no credit exists to reverse or a reversal already exists
     *                            (throwOnDuplicate=false).
     */
    public function reverseCashback(AffiliateOrderItem $item, bool $throwOnDuplicate = true): ?WalletTransaction
    {
        if ($this->isCashbackReversed($item)) {
            if ($throwOnDuplicate) {
                throw new DuplicateCashbackException($item->id);
            }

            Log::warning('Duplicate cashback reversal skipped', [
                'affiliate_order_item_id' => $item->id,
                'order_id' => $item->order_id,
                'user_id' => $item->user_id,
            ]);

            return null;
        }

        $credit = WalletTransaction::where('reference_type', 'affiliate_order_item')
            ->where('reference_id', $item->id)
            ->where('type', WalletTransaction::TYPE_CASHBACK)
            ->where('status', WalletTransaction::STATUS_COMPLETED)
            ->first();

        if ($credit === null) {
            return null;
        }

        return DB::transaction(function () use ($item, $credit) {
            // Balance guard: lock the user row so the balance read is fresh and
            // atomic. An insufficient balance ABORTS the whole transaction —
            // no refund ledger row is created and the balance never goes
            // negative.
            $user = User::where('id', $item->user_id)
                ->lockForUpdate()
                ->firstOrFail();

            $balanceBefore = $this->getBalance($user);
            $amount = (float) $credit->amount;

            if ($balanceBefore < $amount) {
                throw new InsufficientBalanceException($balanceBefore, $amount);
            }

            $runningNo = $this->generateRunningNo();
            $balanceAfter = $balanceBefore - $amount;

            $transaction = WalletTransaction::create([
                'running_no' => $runningNo,
                'user_id' => $user->id,
                'username' => $user->username,
                'platform' => $item->platform,
                'type' => WalletTransaction::TYPE_REFUND,
                'direction' => WalletTransaction::DIRECTION_DEBIT,
                'amount' => $amount,
                'balance_before' => $balanceBefore,
                'balance_after' => $balanceAfter,
                'reference_type' => 'affiliate_order_item',
                'reference_id' => $item->id,
                'description' => 'Hoàn tiền đơn hàng '.$item->order_id,
                'status' => WalletTransaction::STATUS_COMPLETED,
                'completed_at' => now(),
                'processed_by' => null,
                'metadata' => [
                    'order_id' => $item->order_id,
                    'platform' => $item->platform,
                    'reverses' => 'affiliate_order_item',
                    'reverses_id' => $item->id,
                ],
            ]);

            $user->wallet_balance = $balanceAfter;
            $user->save();

            $this->revokeReferralForItem($item);

            return $transaction;
        });
    }

    public function isCashbackReversed(AffiliateOrderItem $item): bool
    {
        return WalletTransaction::where('reference_type', 'affiliate_order_item')
            ->where('reference_id', $item->id)
            ->where('type', WalletTransaction::TYPE_REFUND)
            ->where('status', WalletTransaction::STATUS_COMPLETED)
            ->exists();
    }

    /**
     * Return the amount that was credited for a given order item, or null if
     * the item has no completed cashback credit. Used to detect commission
     * drift and to size reversals.
     */
    public function creditedAmount(AffiliateOrderItem $item): ?float
    {
        $credit = WalletTransaction::where('reference_type', 'affiliate_order_item')
            ->where('reference_id', $item->id)
            ->where('type', WalletTransaction::TYPE_CASHBACK)
            ->where('status', WalletTransaction::STATUS_COMPLETED)
            ->first();

        return $credit !== null ? (float) $credit->amount : null;
    }

    public function generateRunningNo(): string
    {
        $today = now()->format('Ymd');
        $prefix = self::RUNNING_NO_PREFIX.$today;

        $lastRunningNo = WalletTransaction::where('running_no', 'like', $prefix.'%')
            ->lockForUpdate()
            ->max('running_no');

        if ($lastRunningNo) {
            $lastSeq = (int) substr($lastRunningNo, strlen($prefix));
            $newSeq = $lastSeq + 1;
        } else {
            $newSeq = 1;
        }

        return $prefix.str_pad((string) $newSeq, self::SEQ_PAD_LENGTH, '0', STR_PAD_LEFT);
    }
}
