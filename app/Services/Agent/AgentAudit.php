<?php

namespace App\Services\Agent;

use App\Models\Agent\AgentAuditLog;
use App\Models\Agent\AgentClient;

/** Ghi nhật ký thao tác của Agent. KHÔNG ghi OTP, số tài khoản hay nội dung nhạy cảm vào meta. */
class AgentAudit
{
    public function record(?AgentClient $client, string $action, ?string $result = null, ?int $userId = null, ?string $channel = null, ?string $externalId = null, ?array $meta = null): void
    {
        AgentAuditLog::create([
            'agent_client_id' => $client?->id,
            'user_id' => $userId,
            'action' => $action,
            'channel' => $channel,
            'external_id' => $externalId,
            'result' => $result,
            'meta' => $meta,
            'created_at' => now(),
        ]);
    }
}
