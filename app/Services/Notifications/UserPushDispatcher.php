<?php

namespace App\Services\Notifications;

use App\Models\PushSubscription;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\Push\WebPushSender;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Đẩy thông báo lên điện thoại NGAY khi sự kiện xảy ra (đơn mới / đơn hủy, tiền vào–ra ví, rút tiền).
 *
 * - Model event (AppServiceProvider) chỉ ghi lại user_id bị ảnh hưởng ⇒ không đụng luồng tiền.
 * - Cuối request / lệnh artisan / job: với user ĐÃ BẬT thông báo, dựng thông báo chuông ngay
 *   (UserNotificationSync::syncNow, chỉ đọc dữ liệu) rồi đẩy những dòng VỪA TẠO.
 * - Không đẩy thông báo cũ: chỉ dòng mới sinh trong lần này, sự kiện trong FRESH_HOURS giờ gần đây
 *   và xảy ra SAU lúc thiết bị bật thông báo. Thông báo nhắc lịch thẻ / chào mừng / trang chủ không đẩy.
 */
class UserPushDispatcher
{
    public const FRESH_HOURS = 3;

    /** Quá số này trong một lần ⇒ gộp thành một thông báo tóm tắt. */
    public const MAX_PER_USER = 3;

    /** Loại thông báo không đẩy (không phải sự kiện tức thời của user). */
    public const SKIP_KINDS = ['welcome', 'app_install', 'announcement', 'ai_balance_low'];

    /** @var array<int, true> */
    private array $pending = [];

    private bool $flushing = false;

    public function __construct(
        private readonly UserNotificationSync $sync,
        private readonly WebPushSender $push,
    ) {}

    public function touch(mixed $userId): void
    {
        if (! $this->flushing && is_numeric($userId) && (int) $userId > 0) {
            $this->pending[(int) $userId] = true;
        }
    }

    /** @return list<int> */
    public function pending(): array
    {
        return array_keys($this->pending);
    }

    public function flush(): void
    {
        if ($this->pending === [] || $this->flushing) {
            return;
        }

        $ids = array_keys($this->pending);
        $this->pending = [];
        $this->flushing = true;

        try {
            if (! $this->push->isConfigured()) {
                return;
            }

            // Chỉ user có thiết bị đã bật thông báo: mốc bật sớm nhất của từng user.
            $subscribedSince = PushSubscription::query()
                ->whereIn('user_id', $ids)
                ->selectRaw('user_id, MIN(created_at) as since')
                ->groupBy('user_id')
                ->pluck('since', 'user_id');

            foreach ($subscribedSince as $userId => $since) {
                $this->pushFor((int) $userId, Carbon::parse($since));
            }
        } catch (Throwable $e) {
            Log::warning('Không đẩy được thông báo sự kiện', ['error' => $e->getMessage()]);
        } finally {
            $this->flushing = false;
        }
    }

    private function pushFor(int $userId, Carbon $subscribedAt): void
    {
        try {
            $user = User::find($userId);
            if ($user === null || ! $this->sync->eventsVisibleFor($user)) {
                return;
            }

            $lastId = (int) UserNotification::query()->where('user_id', $userId)->max('id');
            $this->sync->syncNow($user);

            $floor = now()->subHours(self::FRESH_HOURS);
            $rows = UserNotification::query()
                ->where('user_id', $userId)
                ->where('id', '>', $lastId)
                ->whereNull('read_at')
                ->where('created_at', '>=', $floor->greaterThan($subscribedAt) ? $floor : $subscribedAt)
                ->whereNotIn('kind', self::SKIP_KINDS)
                ->orderBy('id')
                ->get(['id', 'title', 'body', 'url']);

            if ($rows->isEmpty()) {
                return;
            }

            $devices = PushSubscription::where('user_id', $userId)->get();

            if ($rows->count() > self::MAX_PER_USER) {
                $this->push->send($devices, '🔔 Bạn có '.$rows->count().' thông báo mới', $rows->last()->title, route('dashboard'));

                return;
            }

            foreach ($rows as $row) {
                $this->push->send($devices, $row->title, (string) $row->body, $row->url ?: route('dashboard'));
            }
        } catch (Throwable $e) {
            Log::warning('Không đẩy được thông báo sự kiện', ['user_id' => $userId, 'error' => $e->getMessage()]);
        }
    }
}
