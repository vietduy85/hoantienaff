<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Kênh mà một Affiliate ID được dùng + ID đó có là mặc định của kênh không.
 */
class AffiliateAccountPlatform extends Model
{
    protected $fillable = [
        'affiliate_account_id',
        'platform',
        'is_default',
    ];

    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(AffiliateAccount::class, 'affiliate_account_id');
    }
}
