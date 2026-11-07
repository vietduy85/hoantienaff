<?php

namespace App\Models\Agent;

use Illuminate\Database\Eloquent\Model;

class AgentLinkCode extends Model
{
    protected $fillable = ['user_id', 'code_hash', 'expires_at', 'consumed_at'];

    protected $hidden = ['code_hash'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'consumed_at' => 'datetime'];
    }
}
