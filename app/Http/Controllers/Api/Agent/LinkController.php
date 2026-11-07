<?php

namespace App\Http\Controllers\Api\Agent;

use App\Services\Agent\AgentAccountLinkService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LinkController extends AgentController
{
    public function __construct(AgentAccountLinkService $links)
    {
        parent::__construct($links);
    }

    /** POST /link/claim — bot gửi mã khách nhắn (`#lienket MÃ`). Sai/hết hạn/đã dùng đều trả cùng một lỗi. */
    public function claim(Request $request): JsonResponse
    {
        [$channel, $externalId] = $this->identity($request);
        $data = $request->validate(['code' => ['required', 'string', 'max:32']]);

        $ok = $this->links->claim($request->attributes->get('agent_client'), $channel, $externalId, $data['code']);

        return $ok
            ? response()->json(['ok' => true])
            : response()->json(['ok' => false, 'code' => 'invalid_or_expired'], 422);
    }

    /** GET /link/status */
    public function status(Request $request): JsonResponse
    {
        [$channel, $externalId] = $this->identity($request);

        return response()->json(['ok' => true, 'linked' => $this->links->userFor($channel, $externalId) !== null]);
    }

    /** POST /link/revoke — huỷ liên kết của chính Zalo ID đó. */
    public function revoke(Request $request): JsonResponse
    {
        [$channel, $externalId] = $this->identity($request);

        $this->links->revoke($request->attributes->get('agent_client'), $channel, $externalId);

        return response()->json(['ok' => true]);
    }
}
