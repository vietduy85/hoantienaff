<?php

namespace App\View\Composers;

use App\Models\UserNotification;
use App\Services\Notifications\UserNotificationSync;
use Illuminate\View\View;

/**
 * Cung cấp `$bellNotifications` (thông báo lưu trong DB: chào mừng, đơn hàng, ví, rút tiền, thẻ)
 * cho navigation. Trước khi đọc, quét sự kiện mới (tự giới hạn tần suất — xem UserNotificationSync).
 * Memoize theo request: navigation có thể render nhiều lần trong một request.
 */
class BellNotificationComposer
{
    private const REQUEST_KEY = '_bell_notifications';

    /** Số thông báo tối đa nạp vào chuông (phần dư sau 5 mục nằm sau "Xem thêm"). */
    public const MAX_ITEMS = 30;

    public function __construct(
        private readonly UserNotificationSync $sync,
    ) {}

    public function compose(View $view): void
    {
        $request = request();

        if (! $request->attributes->has(self::REQUEST_KEY)) {
            $user = $request->user();
            $items = collect();

            if ($user !== null) {
                $this->sync->syncIfDue($user);
                $items = UserNotification::query()
                    ->where('user_id', $user->id)
                    ->where('created_at', '>=', now()->subDays(UserNotification::KEEP_DAYS))
                    ->orderByDesc('created_at')->orderByDesc('id')
                    ->limit(self::MAX_ITEMS)
                    ->get();
            }

            $request->attributes->set(self::REQUEST_KEY, $items);
        }

        $view->with('bellNotifications', $request->attributes->get(self::REQUEST_KEY));
    }
}
