<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Một lượt gọi Gemini đã chốt chi phí. Xem migration `create_gemini_usage_logs_table`. */
class GeminiUsageLog extends Model
{
    protected $fillable = [
        'user_id', 'kind', 'feature', 'text_tokens', 'image_tokens', 'audio_tokens', 'output_tokens', 'rows_count',
        'cost_usd', 'usd_vnd', 'markup', 'cost_vnd', 'charge_vnd', 'settlement_id',
        'wallet_transaction_id', 'charged_vnd', 'waived_at',
    ];

    protected $casts = [
        'waived_at' => 'datetime',
    ];
}
