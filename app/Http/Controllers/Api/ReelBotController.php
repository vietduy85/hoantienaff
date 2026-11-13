<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Social\ReelBotService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * API cho bot đăng comment Reels (tools/reel-bot). Xác thực bằng mã bot (Bearer), không dùng session.
 * `api/*` đã được miễn CSRF trong bootstrap/app.php.
 */
class ReelBotController extends Controller
{
    public function __construct(private readonly ReelBotService $bot) {}

    public function ping(Request $request): JsonResponse
    {
        $this->authorizeBot($request);
        $this->heartbeat($request);

        return response()->json(['ok' => true, 'mode' => $this->bot->mode()] + $this->directives());
    }

    public function next(Request $request): JsonResponse
    {
        $this->authorizeBot($request);
        $this->heartbeat($request);

        return response()->json($this->bot->next($request->boolean('dry_run')) + $this->directives());
    }

    /** Bot báo tiến độ lệnh của admin (mở trình duyệt đăng nhập, chạy lại...). */
    public function command(Request $request): JsonResponse
    {
        $this->authorizeBot($request);

        $validated = $request->validate([
            'id' => ['required', 'string', 'max:20'],
            'status' => ['required', 'in:running,done,failed'],
            // Dài quá thì service tự cắt, không từ chối (lỗi dài làm lệnh kẹt ở "đang chạy").
            'message' => ['nullable', 'string', 'max:2000'],
        ]);

        $this->bot->ackCommand($validated['id'], $validated['status'], $validated['message'] ?? null);

        return response()->json(['ok' => true]);
    }

    public function report(Request $request): JsonResponse
    {
        $this->authorizeBot($request);

        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:50'],
            'ids.*' => ['integer', 'min:1'],
            'result' => ['required', 'in:posted,failed,uncertain,blocked,dry_run'],
            'error' => ['nullable', 'string', 'max:1000'],
            'timings' => ['nullable', 'array'],
        ]);

        $this->bot->report(array_map('intval', $validated['ids']), $validated['result'], $validated['error'] ?? null, $validated['timings'] ?? null);

        return response()->json(['ok' => true, 'mode' => $this->bot->mode()]);
    }

    /** Page / hồ sơ do admin cấu hình, và lệnh đang chờ bot (nếu có). */
    private function directives(): array
    {
        return ['config' => $this->bot->botConfig(), 'command' => $this->bot->pendingCommand()];
    }

    private function heartbeat(Request $request): void
    {
        $this->bot->heartbeat(
            (string) $request->header('X-Bot-Version'),
            $request->filled('page') ? (string) $request->input('page') : null,
            $request->filled('profile') ? (string) $request->input('profile') : null,
        );
    }

    private function authorizeBot(Request $request): void
    {
        abort_unless($this->bot->checkToken($request->bearerToken()), 401, 'Mã bot không đúng.');
    }
}
