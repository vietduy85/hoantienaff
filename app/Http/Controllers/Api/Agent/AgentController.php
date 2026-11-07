<?php

namespace App\Http\Controllers\Api\Agent;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Agent\AgentAccountLinkService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Nền chung cho Agent API. User luôn được suy ra từ liên kết đã xác minh
 * (channel + external_id); KHÔNG bao giờ nhận `user_id` từ Agent.
 */
abstract class AgentController extends Controller
{
    public function __construct(protected readonly AgentAccountLinkService $links) {}

    /** @return array{0: string, 1: string} */
    protected function identity(Request $request): array
    {
        $data = $request->validate([
            'channel' => ['required', 'string', 'in:'.implode(',', config('agent.channels'))],
            'external_id' => ['required', 'string', 'max:100'],
        ]);

        return [$data['channel'], $data['external_id']];
    }

    /** @return User|JsonResponse  User đã liên kết, hoặc 404 `not_linked`. */
    protected function linkedUser(Request $request): User|JsonResponse
    {
        [$channel, $externalId] = $this->identity($request);

        return $this->links->userFor($channel, $externalId)
            ?? response()->json(['ok' => false, 'code' => 'not_linked'], 404);
    }
}
