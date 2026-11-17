<?php

namespace App\Models;

use App\Support\UsageEvents;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * Một lần bấm / xem mục được theo dõi (thống kê truy cập). Xem App\Support\UsageEvents.
 */
class UsageEvent extends Model
{
    use MassPrunable;

    public $timestamps = false;

    protected $fillable = ['user_id', 'event', 'device', 'occurred_at'];

    protected $casts = [
        'occurred_at' => 'datetime',
    ];

    /** `php artisan model:prune` (lịch hằng đêm): xoá dữ liệu quá hạn giữ. */
    public function prunable(): Builder
    {
        return static::where('occurred_at', '<', now()->subDays(UsageEvents::RETENTION_DAYS)->startOfDay());
    }
}
