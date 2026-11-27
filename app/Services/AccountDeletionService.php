<?php

namespace App\Services;

use App\Models\PushSubscription;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Xoá tài khoản theo yêu cầu người dùng.
 *
 * - Người dùng gửi yêu cầu (gõ email/username để xác nhận — tài khoản Google không có mật khẩu
 *   người dùng biết). Chưa xoá gì cả.
 * - Admin duyệt ⇒ ẩn danh + khoá: xoá thông tin cá nhân, thiết bị push, kết nối bot; khoá đăng nhập.
 *   KHÔNG xoá dòng users ⇒ sổ ví, đơn hàng, lệnh rút vẫn còn để đối soát. Email giữ lại (đã khoá)
 *   để không đăng ký lại bằng email cũ và nhận lại tiền chào mừng.
 * - Không đụng số dư ví / giao dịch ví.
 */
class AccountDeletionService
{
    public const CLOSED_NAME = 'Tài khoản đã xoá';

    /** Chuỗi người dùng phải gõ để xác nhận: email, không có email thì username. */
    public static function confirmationValue(User $user): string
    {
        return (string) ($user->email ?: $user->username ?: $user->id);
    }

    public static function matchesConfirmation(User $user, ?string $input): bool
    {
        return mb_strtolower(trim((string) $input)) === mb_strtolower(self::confirmationValue($user));
    }

    public function request(User $user): void
    {
        if ($user->deletion_requested_at === null) {
            $user->forceFill(['deletion_requested_at' => now()])->save();
            Log::info('[AccountDeletion] Người dùng gửi yêu cầu xoá', ['user_id' => $user->id]);
        }
    }

    public function cancel(User $user): void
    {
        if ($user->deletion_requested_at !== null && ! $user->isClosed()) {
            $user->forceFill(['deletion_requested_at' => null])->save();
            Log::info('[AccountDeletion] Người dùng huỷ yêu cầu xoá', ['user_id' => $user->id]);
        }
    }

    public function reject(User $user, User $admin): void
    {
        if ($user->isClosed()) {
            throw new DomainException('Tài khoản đã bị đóng.');
        }

        $user->forceFill(['deletion_requested_at' => null])->save();
        Log::info('[AccountDeletion] Admin từ chối yêu cầu xoá', ['user_id' => $user->id, 'admin_id' => $admin->id]);
    }

    /** Ẩn danh + khoá. Chỉ chạy với tài khoản đã gửi yêu cầu, chưa đóng, không phải Admin. */
    public function close(User $user, User $admin): void
    {
        DB::transaction(function () use ($user) {
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            if ($locked->isClosed()) {
                throw new DomainException('Tài khoản đã bị đóng trước đó.');
            }
            if ($locked->deletion_requested_at === null) {
                throw new DomainException('Người dùng chưa gửi yêu cầu xoá tài khoản.');
            }
            if ($locked->hasRole('Admin')) {
                throw new DomainException('Không đóng tài khoản Admin.');
            }

            $locked->forceFill([
                'name' => self::CLOSED_NAME,
                'phone' => null,
                'zalo' => null,
                'bank_account_name' => null,
                'bank_account_number' => null,
                'bank_name' => null,
                'bank_branch' => null,
                'avatar' => null,
                'google_id' => null,
                'password' => Hash::make(Str::random(64)),
                'remember_token' => null,
                'closed_at' => now(),
            ])->save();

            PushSubscription::query()->where('user_id', $locked->id)->delete();
            foreach (['user_channel_accounts', 'agent_link_codes'] as $table) {
                if (Schema::hasTable($table)) {
                    DB::table($table)->where('user_id', $locked->id)->delete();
                }
            }

            $user->setRawAttributes($locked->getAttributes(), true);
        });

        Log::info('[AccountDeletion] Admin đóng tài khoản (ẩn danh)', ['user_id' => $user->id, 'admin_id' => $admin->id]);
    }
}
