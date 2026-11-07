<?php

namespace App\Models\Agent;

use Illuminate\Database\Eloquent\Model;

class AgentOtpChallenge extends Model
{
    protected $fillable = ['user_id', 'channel', 'external_id', 'otp_hash', 'attempts', 'expires_at', 'consumed_at'];

    protected $hidden = ['otp_hash'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'consumed_at' => 'datetime'];
    }
}
