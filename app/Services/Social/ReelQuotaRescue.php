<?php

namespace App\Services\Social;

use App\Models\PushSubscription;
use App\Models\Setting;
use App\Models\SocialReel;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\Push\WebPushSender;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Cứu hộ khi kho Reels hết quota: mọi Reels phù hợp đều đã đủ số comment tối đa mà chưa có Reels mới.
 *
 * - Nâng tạm quota thêm STEP comment mỗi Reels (phần cộng thêm lưu riêng, KHÔNG sửa quota admin đặt),
 *   các Reels hết quota hoạt động lại và được chọn ngẫu nhiên. Hết lần nữa thì nâng tiếp.
 * - Báo Admin qua chuông thông báo (+ push nếu thiết bị đã bật) mỗi lần nâng.
 * - Có Reels mới (tạo sau lần nâng gần nhất, đã xác minh, đang bật) hoặc admin tự lưu quota ⇒ bỏ phần
 *   cộng thêm, các Reels phục hồi về lại kho "tạm ngưng do đủ quota".
 * - Chạy lười ngay lúc chọn Reels, không cần lịch chạy. Không đụng ví, đơn hay tiền hoàn.
 */
class ReelQuotaRescue
{
    public const STEP = 2;

    private const BONUS_KEY = 'social.reels.quota_bonus';

    private const SINCE_KEY = 'social.reels.quota_rescue_at';

    private const LOCK_KEY = 'reel-quota-rescue';

    public const NOTICE_KIND = 'reel_quota_rescue';

    /** Số comment đang cộng thêm mỗi Reels (0 = không cứu hộ). Tự bỏ khi đã có Reels mới. */
    public function bonus(): int
    {
        $bonus = (int) Setting::get(self::BONUS_KEY, 0);

        if ($bonus <= 0) {
            return 0;
        }

        $since = $this->since();

        if ($since !== null && SocialReel::query()->usable()->where('created_at', '>', $since)->exists()) {
            $this->reset('có Reels mới');

            return 0;
        }

        return $bonus;
    }

    /** Lúc nâng quota gần nhất. */
    public function since(): ?Carbon
    {
        $at = Setting::get(self::SINCE_KEY);

        return filled($at) ? Carbon::parse((string) $at) : null;
    }

    /**
     * Mọi Reels phù hợp đã đủ quota: nâng thêm STEP. $seenBonus là phần cộng thêm lúc kiểm tra; request khác
     * đã nâng trước (cùng lúc) thì không nâng chồng. Trả phần cộng thêm hiện tại.
     */
    public function raise(int $seenBonus, int $base, int $reelCount, string $platform): int
    {
        try {
            return (int) Cache::lock(self::LOCK_KEY, 10)->block(5, fn () => $this->raiseLocked($seenBonus, $base, $reelCount, $platform));
        } catch (LockTimeoutException) {
            return (int) Setting::get(self::BONUS_KEY, 0);
        }
    }

    private function raiseLocked(int $seenBonus, int $base, int $reelCount, string $platform): int
    {
        $current = (int) Setting::get(self::BONUS_KEY, 0);

        if ($current !== $seenBonus) {
            return $current;
        }

        $next = min($current + self::STEP, ReelCommentService::MAX_PICK_MAX - $base);

        if ($next <= $current) {
            Log::warning('[ReelQuotaRescue] Đã chạm quota tối đa, không nâng thêm được', ['base' => $base, 'bonus' => $current]);

            return $current;
        }

        Setting::set(self::BONUS_KEY, (string) $next);
        Setting::set(self::SINCE_KEY, now()->toDateTimeString());
        Log::info('[ReelQuotaRescue] Kho Reels hết quota, tự nâng quota', ['platform' => $platform, 'reels' => $reelCount, 'base' => $base, 'bonus' => $next]);

        $this->notifyAdmins($base, $next, $reelCount, $platform);

        return $next;
    }

    /** Bỏ phần cộng thêm: Reels phục hồi về lại kho hết quota. */
    public function reset(string $reason): void
    {
        if ((int) Setting::get(self::BONUS_KEY, 0) <= 0) {
            return;
        }

        Setting::set(self::BONUS_KEY, '0');
        Setting::set(self::SINCE_KEY, null);
        Log::info('[ReelQuotaRescue] Bỏ quota cứu hộ', ['reason' => $reason]);
    }

    private function notifyAdmins(int $base, int $bonus, int $reelCount, string $platform): void
    {
        try {
            $adminIds = User::query()
                ->whereNull('closed_at')
                ->whereHas('roles', fn ($q) => $q->where('name', 'Admin'))
                ->pluck('id');

            if ($adminIds->isEmpty()) {
                return;
            }

            $now = now();
            $title = '⚠️ Kho Reels '.(SocialReel::PLATFORMS[$platform] ?? $platform).' đã hết quota';
            $body = "Cả $reelCount Reels đã đủ $base comment. Hệ thống tự nâng quota lên ".($base + $bonus)
                .' comment/Reels và chọn ngẫu nhiên các Reels này để khách vẫn dùng được. Hãy thêm Reels mới.';
            $url = route('admin.social-reels.index');

            UserNotification::query()->insertOrIgnore($adminIds->map(fn ($id) => [
                'user_id' => (int) $id,
                'category' => UserNotification::CATEGORY_AFF,
                'kind' => self::NOTICE_KIND,
                'dedupe_key' => 'reel-quota:'.$now->format('YmdHis').':'.$bonus,
                'icon' => '⚠️',
                'title' => mb_substr($title, 0, 255),
                'body' => $body,
                'url' => $url,
                'external' => false,
                'read_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ])->values()->all());

            // Push sau khi trả trang cho khách, không làm chậm lượt bấm "Mua ngay".
            app()->terminating(function () use ($adminIds, $title, $body, $url) {
                try {
                    $push = app(WebPushSender::class);
                    if ($push->isConfigured()) {
                        $push->send(PushSubscription::query()->whereIn('user_id', $adminIds->all())->get(), $title, $body, $url);
                    }
                } catch (Throwable $e) {
                    Log::warning('[ReelQuotaRescue] Không đẩy được cảnh báo', ['error' => $e->getMessage()]);
                }
            });
        } catch (Throwable $e) {
            Log::warning('[ReelQuotaRescue] Không ghi được cảnh báo Admin', ['error' => $e->getMessage()]);
        }
    }
}
