<?php

namespace App\Http\Controllers;

use App\Models\UsageEvent;
use App\Support\UsageEvents;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Nhận lô sự kiện thống kê truy cập từ trình duyệt (resources/js/usage-tracker.js).
 *
 * Một request = một câu INSERT nhiều dòng; tên sự kiện lạ bị bỏ qua (bản JS cũ trong tab
 * chưa tải lại vẫn gửi được phần hợp lệ). Thời điểm lấy theo giờ máy chủ.
 */
class UsageEventController extends Controller
{
    public function store(Request $request): Response
    {
        $validated = $request->validate([
            'events' => ['required', 'array', 'max:'.UsageEvents::MAX_BATCH],
            'events.*' => ['string', 'max:48'],
        ]);

        $userId = (int) $request->user()->id;
        $device = UsageEvents::deviceFromUserAgent($request->userAgent());
        $now = now()->toDateTimeString();

        $rows = collect($validated['events'])
            ->filter(fn ($event) => UsageEvents::isKnown($event))
            ->map(fn ($event) => ['user_id' => $userId, 'event' => $event, 'device' => $device, 'occurred_at' => $now])
            ->values()
            ->all();

        if ($rows !== []) {
            UsageEvent::insert($rows);
        }

        return response()->noContent();
    }
}
