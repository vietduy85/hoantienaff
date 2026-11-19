<?php

namespace App\Http\Controllers;

use App\Models\UserNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Đánh dấu đã đọc thông báo ở chuông — chỉ trên thông báo của CHÍNH user đang đăng nhập. */
class UserNotificationController extends Controller
{
    public function read(Request $request, int $notification): JsonResponse
    {
        UserNotification::query()
            ->where('id', $notification)
            ->where('user_id', $request->user()->id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json(['ok' => true]);
    }

    public function readAll(Request $request): JsonResponse
    {
        UserNotification::query()
            ->where('user_id', $request->user()->id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json(['ok' => true]);
    }
}
