<?php

namespace App\Http\Controllers\Api\Agent;

use App\Models\User;
use App\Services\Agent\AgentAccountLinkService;
use App\Services\Agent\AgentAudit;
use App\Services\Agent\AgentCashbackReadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CashbackController extends AgentController
{
    public function __construct(
        AgentAccountLinkService $links,
        private readonly AgentCashbackReadService $reader,
        private readonly AgentAudit $audit,
    ) {
        parent::__construct($links);
    }

    public function wallet(Request $request): JsonResponse
    {
        return $this->respond($request, 'cashback.wallet', fn (User $u) => $this->reader->wallet($u));
    }

    public function orders(Request $request): JsonResponse
    {
        $request->validate(['status' => ['nullable', 'string', 'max:50']]);

        return $this->respond($request, 'cashback.orders', fn (User $u) => $this->reader->orders(
            $u,
            (int) config('agent.orders_per_page'),
            $request->query('status')
        ));
    }

    public function order(Request $request, string $orderId): JsonResponse
    {
        return $this->respond($request, 'cashback.order', function (User $u) use ($orderId) {
            return $this->reader->order($u, $orderId);
        });
    }

    public function bank(Request $request): JsonResponse
    {
        return $this->respond($request, 'cashback.bank', fn (User $u) => $this->reader->bank($u));
    }

    private function respond(Request $request, string $action, callable $read): JsonResponse
    {
        $user = $this->linkedUser($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        $data = $read($user);
        $this->audit->record($request->attributes->get('agent_client'), $action, $data === null ? 'not_found' : 'ok', $user->id,
            $request->input('channel'), $request->input('external_id'));

        return $data === null
            ? response()->json(['ok' => false, 'code' => 'not_found'], 404)
            : response()->json(['ok' => true, 'data' => $data]);
    }
}
