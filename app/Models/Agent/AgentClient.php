<?php

namespace App\Models\Agent;

use Illuminate\Database\Eloquent\Model;

class AgentClient extends Model
{
    protected $fillable = ['name', 'key_id', 'secret_hash', 'scopes', 'enabled', 'last_used_at', 'revoked_at'];

    protected $hidden = ['secret_hash'];

    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'enabled' => 'boolean',
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function isActive(): bool
    {
        return $this->enabled && $this->revoked_at === null;
    }

    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->scopes ?? [], true);
    }
}
