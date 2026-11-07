<?php

namespace App\Http\Controllers\Api\Agent;

use App\Http\Controllers\DashboardController;
use App\Models\LinkRequest;
use App\Models\User;
use App\Services\Agent\AgentAccountLinkService;
use App\Services\Agent\AgentAudit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Tạo link affiliate cho user đã liên kết, bằng ĐÚNG luồng của web:
 * gọi lại DashboardController::store() (Direct/Extension/ShopeeFood tự chọn theo cấu hình admin).
 * Không sao chép và không sửa logic tạo link. Bot chỉ gửi URL và nhận kết quả.
 *
 * Kết quả là một LinkRequest: POST trả ngay `link_id`; bot hỏi lại GET /links/{id} cho tới khi
 * status = completed|failed (chế độ extension chạy bất đồng bộ, vài giây tới vài chục giây).
 */
class LinkCreateController extends AgentController
{
    public function __construct(
        AgentAccountLinkService $links,
        private readonly AgentAudit $audit,
    ) {
        parent::__construct($links);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $this->linkedUser($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        $data = $request->validate([
            'original_url' => ['required', 'string', 'max:2048'],
            'idempotency_key' => ['nullable', 'string', 'min:8', 'max:64'],
        ]);

        $client = $request->attributes->get('agent_client');
        $channel = $request->input('channel');
        $externalId = $request->input('external_id');

        // Cùng idempotency_key => trả lại link đã tạo, không tạo thêm (bot gửi lại khi timeout).
        $idemKey = isset($data['idempotency_key']) ? "agent_link_idem:{$user->id}:{$data['idempotency_key']}" : null;
        if ($idemKey && ($existingId = Cache::get($idemKey)) && ($existing = LinkRequest::forUser($user)->find($existingId))) {
            return response()->json(['ok' => true, 'data' => $this->present($existing)]);
        }

        // Mỗi lượt tạo link gọi API ngoài và tốn tài nguyên: giới hạn theo user.
        $limitKey = "agent_link_create:{$user->id}";
        if (RateLimiter::tooManyAttempts($limitKey, (int) config('agent.links.create_per_minute'))) {
            $this->audit->record($client, 'links.create', 'throttled', $user->id, $channel, $externalId);

            return response()->json(['ok' => false, 'code' => 'rate_limited'], 429);
        }
        RateLimiter::hit($limitKey, 60);

        $sub = Request::create('/link-requests', 'POST', ['original_url' => $data['original_url']], [], [], ['HTTP_ACCEPT' => 'application/json']);
        $sub->setUserResolver(fn () => $user);

        $previous = Auth::user();
        Auth::setUser($user);

        try {
            $inner = app(DashboardController::class)->store($sub);
        } catch (ValidationException) {
            $this->audit->record($client, 'links.create', 'invalid_url', $user->id, $channel, $externalId);

            return response()->json(['ok' => false, 'code' => 'invalid_url'], 422);
        } finally {
            $previous ? Auth::setUser($previous) : Auth::forgetGuards();
        }

        $payload = $inner instanceof JsonResponse ? ($inner->getData(true) ?? []) : [];
        $linkId = $payload['request_id'] ?? null;
        $link = $linkId ? LinkRequest::forUser($user)->find($linkId) : null;

        if (! $link) {
            $this->audit->record($client, 'links.create', 'error', $user->id, $channel, $externalId);

            return response()->json(['ok' => false, 'code' => 'create_failed'], 502);
        }

        if ($idemKey) {
            Cache::put($idemKey, $link->id, now()->addMinutes(10));
        }

        $this->audit->record($client, 'links.create', $link->status, $user->id, $channel, $externalId, ['link_id' => $link->id, 'platform' => $link->platform]);

        return response()->json(['ok' => true, 'data' => $this->present($link)], $inner->getStatusCode() === 422 ? 422 : 200);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $user = $this->linkedUser($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        // Chỉ xem được link của chính user đã liên kết.
        $link = LinkRequest::forUser($user)->find($id);

        return $link
            ? response()->json(['ok' => true, 'data' => $this->present($link)])
            : response()->json(['ok' => false, 'code' => 'not_found'], 404);
    }

    /** Chỉ trả những gì web cũng hiển thị cho khách (không trả hoa hồng đối tác). */
    private function present(LinkRequest $link): array
    {
        $timeout = (int) config('agent.links.processing_timeout_seconds');
        $stuck = $link->status === 'processing' && $link->created_at && $link->created_at->diffInSeconds(now()) > $timeout;
        $cashbackKnown = $link->user_estimated_cashback !== null && (float) $link->user_estimated_cashback > 0;

        return [
            'link_id' => $link->id,
            'status' => $link->status,
            'timed_out' => $stuck,
            'platform' => $link->platform,
            'affiliate_url' => $link->affiliate_url,
            'product_name' => $link->product_name,
            'product_price' => $link->product_price,
            'shop_name' => $link->shop_name,
            'estimated_cashback' => $cashbackKnown ? (string) $link->user_estimated_cashback : null,
            // completed nhưng chưa tính xong tiền hoàn (web cũng hiện "Đang tính tiền hoàn...").
            'cashback_pending' => $link->status === 'completed' && ! $cashbackKnown && $link->platform !== 'ShopeeFood',
            'error' => $link->status === 'failed' ? ($link->notes ?: 'Không tạo được link.') : null,
        ];
    }
}
