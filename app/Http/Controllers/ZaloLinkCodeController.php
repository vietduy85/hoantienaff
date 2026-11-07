<?php

namespace App\Http\Controllers;

use App\Services\Agent\AgentAccountLinkService;
use Illuminate\Http\JsonResponse;

/** Nút "Liên kết Zalo" trên trang chủ: user đã đăng nhập tạo mã để nhắn cho bot. */
class ZaloLinkCodeController extends Controller
{
    public function store(AgentAccountLinkService $links): JsonResponse
    {
        $user = auth()->user();

        abort_unless($links->webButtonAllowedFor($user), 404);

        if ($links->isLinked($user)) {
            return response()->json(['success' => false, 'error' => 'Tài khoản đã liên kết Zalo.'], 409);
        }

        return response()->json(['success' => true] + $links->issueCode($user));
    }
}
