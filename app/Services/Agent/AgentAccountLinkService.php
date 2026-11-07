<?php

namespace App\Services\Agent;

use App\Models\Agent\AgentClient;
use App\Models\Agent\AgentLinkCode;
use App\Models\Agent\UserChannelAccount;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Liên kết (channel, external_id) -> user bằng mã do chính user tạo khi đã đăng nhập web:
 * web `issueCode()` -> user nhắn bot `#lienket MÃ` -> bot gọi `claim()`.
 * Không cần email/OTP: người giữ mã chắc chắn đã đăng nhập tài khoản.
 */
class AgentAccountLinkService
{
    /** Bảng chữ cái bỏ ký tự dễ nhầm (I, L, O, 0, 1). */
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public function __construct(private readonly AgentAudit $audit) {}

    public function userFor(string $channel, string $externalId): ?User
    {
        $account = UserChannelAccount::with('user')
            ->where('channel', $channel)->where('external_id', $externalId)->first();

        $user = $account?->user;

        return $user && $user->status === 'active' ? $user : null;
    }

    /** User có được thấy/dùng nút "Liên kết Zalo" trên web không (danh sách thử nghiệm). */
    public function webButtonAllowedFor(User $user): bool
    {
        $allowed = config('agent.web_button_users', []);

        return in_array('*', $allowed, true) || in_array(strtolower((string) $user->username), $allowed, true);
    }

    public function isLinked(User $user, string $channel = 'zalo'): bool
    {
        return UserChannelAccount::where('user_id', $user->id)->where('channel', $channel)->exists();
    }

    /** Tạo mã mới cho user (mã cũ chưa dùng bị vô hiệu). Trả về mã thô để hiển thị MỘT lần. */
    public function issueCode(User $user): array
    {
        $length = (int) config('agent.link_code.length');
        $minutes = (int) config('agent.link_code.ttl_minutes');

        $code = '';
        for ($i = 0; $i < $length; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        DB::transaction(function () use ($user, $code, $minutes) {
            AgentLinkCode::where('user_id', $user->id)->whereNull('consumed_at')->update(['consumed_at' => now()]);
            AgentLinkCode::create([
                'user_id' => $user->id,
                'code_hash' => $this->hashCode($code),
                'expires_at' => now()->addMinutes($minutes),
            ]);
        });

        return ['code' => $code, 'expires_in_minutes' => $minutes];
    }

    public function claim(AgentClient $client, string $channel, string $externalId, string $code): bool
    {
        $cfg = config('agent.link_code');
        $rateKey = "agent_claim:{$channel}:{$externalId}";

        if (RateLimiter::tooManyAttempts($rateKey, (int) $cfg['claim_limit_per_external'])) {
            $this->audit->record($client, 'link.claim', 'throttled', null, $channel, $externalId);

            return false;
        }
        RateLimiter::hit($rateKey, (int) $cfg['claim_window_minutes'] * 60);

        $code = strtoupper(preg_replace('/[\s-]+/', '', $code));

        $userId = DB::transaction(function () use ($code, $channel, $externalId) {
            $row = AgentLinkCode::where('code_hash', $this->hashCode($code))
                ->whereNull('consumed_at')->where('expires_at', '>', now())
                ->lockForUpdate()->first();

            if (! $row) {
                return null;
            }

            $user = User::find($row->user_id);
            if (! $user || $user->status !== 'active') {
                return null;
            }

            // Một Zalo ID chỉ gắn một user; không tự ghi đè liên kết đang có.
            if (UserChannelAccount::where('channel', $channel)->where('external_id', $externalId)->exists()) {
                return null;
            }

            $row->update(['consumed_at' => now()]);
            UserChannelAccount::create([
                'user_id' => $user->id,
                'channel' => $channel,
                'external_id' => $externalId,
                'verified_at' => now(),
            ]);

            return $user->id;
        });

        $this->audit->record($client, 'link.claim', $userId ? 'linked' : 'failed', $userId, $channel, $externalId);

        return $userId !== null;
    }

    public function revoke(AgentClient $client, string $channel, string $externalId): bool
    {
        $account = UserChannelAccount::where('channel', $channel)->where('external_id', $externalId)->first();

        if (! $account) {
            return false;
        }

        $userId = $account->user_id;
        $account->delete();
        $this->audit->record($client, 'link.revoke', 'revoked', $userId, $channel, $externalId);

        return true;
    }

    private function hashCode(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }
}
