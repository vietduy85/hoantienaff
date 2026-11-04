<?php

namespace App\Services\Affiliate;

use App\Models\AffiliateAccount;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Chọn tài khoản Affiliate dùng để tạo link cho một người dùng trên một sàn.
 *
 * Thứ tự ưu tiên:
 *   1. tài khoản gán riêng cho người dùng (affiliate_account_user), nếu đang bật
 *   2. tài khoản mặc định đang bật của sàn
 *   3. null → nơi gọi dùng cấu hình hệ thống cũ (Setting / .env), hành vi như trước
 */
class AffiliateAccountResolver
{
    /** @var array<string, AffiliateAccount|null> */
    private array $memo = [];

    private ?bool $tableReady = null;

    public function forUser(?User $user, string $platform): ?AffiliateAccount
    {
        if (! $this->tableReady()) {
            return null;
        }

        $key = ($user?->id ?? 0).'|'.$platform;

        if (array_key_exists($key, $this->memo)) {
            return $this->memo[$key];
        }

        $account = null;

        if ($user !== null) {
            $account = AffiliateAccount::query()
                ->active()
                ->forPlatform($platform)
                ->whereIn('id', DB::table('affiliate_account_user')
                    ->select('affiliate_account_id')
                    ->where('user_id', $user->id)
                    ->where('platform', $platform))
                ->first();
        }

        $account ??= $this->defaultFor($platform);

        return $this->memo[$key] = $account;
    }

    public function defaultFor(string $platform): ?AffiliateAccount
    {
        if (! $this->tableReady()) {
            return null;
        }

        return AffiliateAccount::query()
            ->active()
            ->forPlatform($platform)
            ->where('is_default', true)
            ->orderBy('id')
            ->first();
    }

    /** ID (đã giải mã) của tài khoản được chọn, hoặc null khi phải dùng cấu hình hệ thống. */
    public function externalIdFor(?User $user, string $platform): ?string
    {
        $id = trim((string) $this->forUser($user, $platform)?->external_id);

        return $id !== '' ? $id : null;
    }

    /** Chưa chạy migration (deploy dở dang) thì không được làm hỏng luồng tạo link. */
    private function tableReady(): bool
    {
        return $this->tableReady ??= Schema::hasTable('affiliate_accounts');
    }
}
