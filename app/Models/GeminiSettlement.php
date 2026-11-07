<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Một lần trừ ví phí AI của một người dùng cho một tuần. Xem migration `create_gemini_settlements_table`. */
class GeminiSettlement extends Model
{
    protected $fillable = [
        'user_id', 'week_start', 'week_end', 'calls', 'charge_exact', 'amount', 'wallet_transaction_id',
    ];

    protected function casts(): array
    {
        return ['week_start' => 'date', 'week_end' => 'date'];
    }
}
