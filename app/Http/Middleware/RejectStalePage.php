<?php

namespace App\Http\Middleware;

use App\Services\UiVersionService;
use App\Support\StalePages;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tạo link từ trang đã cũ (giao diện / bản build JS khác bản hiện tại) ⇒ không tạo, bắt trang tải lại.
 *
 * iOS giữ tab nhiều ngày rồi hiện lại HTML cũ (kể cả no-store); trang cũ không có resources/js/stale-tab.js
 * nên không tự tải lại được. Chỉ áp dụng cho request từ trang web (luôn gửi X-Forensic-Page-Id = "PAGE-…");
 * API agent / extension / test không gửi header này nên không bị ảnh hưởng.
 *
 * Trả 401: JS cũ hiểu là hết phiên ⇒ chuyển sang /login ⇒ đang đăng nhập nên về ngay /dashboard bản mới
 * (không phải đăng nhập lại). JS mới thấy header X-Stale-Page thì tải lại trang luôn.
 */
class RejectStalePage
{
    public function __construct(private readonly UiVersionService $ui, private readonly StalePages $pages) {}

    public function handle(Request $request, Closure $next): Response
    {
        $pageId = (string) $request->header('X-Forensic-Page-Id', '');
        if ($pageId === '') {
            return $next($request);
        }

        if (! $this->pages->observe($request, StalePages::SOURCE_LINK)) {
            return $next($request);
        }

        $sent = (string) $request->header('X-UI-Build', '');
        Log::info('[StalePage] Rejected link request from outdated page', [
            'user_id' => $request->user()?->id,
            'page_instance_id' => $pageId,
            'page_build' => $sent === '' ? null : $sent,
            'current_build' => $this->ui->buildFor($request->user()),
        ]);

        return response()->json([
            'success' => false,
            'stale_page' => true,
            'message' => 'Trang đã có phiên bản mới, đang tải lại…',
        ], 401)->header('X-Stale-Page', '1')->header('Cache-Control', 'no-store, private');
    }
}
