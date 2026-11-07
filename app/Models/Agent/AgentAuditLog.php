<?php

namespace App\Models\Agent;

use Illuminate\Database\Eloquent\Model;

class AgentAuditLog extends Model
{
    public $timestamps = false;

    protected $fillable = ['agent_client_id', 'user_id', 'action', 'channel', 'external_id', 'result', 'meta', 'created_at'];

    protected function casts(): array
    {
        return ['meta' => 'array', 'created_at' => 'datetime'];
    }
}
