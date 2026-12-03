<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Referral extends Model
{
    use HasFactory;

    public const STATUS_PENDING = 'pending';

    public const STATUS_COMPLETED = 'completed';

    /**
     * Luật CŨ (đến 02/12/2026): bạn được giới thiệu hoàn thành 3 đơn ⇒ người giới thiệu +20.000đ.
     * Chỉ còn để đọc các lượt đã thưởng theo luật cũ (có giao dịch reference_type='referral').
     */
    public const REQUIRED_COMPLETED_ORDERS = 3;

    public const REWARD_AMOUNT = 20000;

    /**
     * Luật MỚI: với BONUS_ORDER_LIMIT đơn hoàn thành đầu tiên của bạn được giới thiệu
     * (tính từ khi áp dụng luật mới), bạn mới nhận tổng NEW_USER_PERCENT% hoa hồng sau thuế
     * (phần chênh so với tiền hoàn thường được cộng thành dòng thưởng riêng), người giới thiệu
     * nhận REFERRER_PERCENT% hoa hồng sau thuế. Đơn bị thu hồi thì thu hồi thưởng và trả lại suất.
     */
    public const BONUS_ORDER_LIMIT = 5;

    public const NEW_USER_PERCENT = 75;

    public const REFERRER_PERCENT = 25;

    /** reference_type của dòng ví thưởng theo đơn (reference_id = affiliate_order_items.id). */
    public const REF_NEW_USER_BONUS = 'referral_new_user_bonus';

    public const REF_REFERRER_BONUS = 'referral_referrer_bonus';

    public const BONUS_REFERENCE_TYPES = [self::REF_NEW_USER_BONUS, self::REF_REFERRER_BONUS];

    protected $fillable = [
        'referrer_id',
        'referred_user_id',
        'completed_orders',
        'status',
        'reward_amount',
        'rewarded_at',
    ];

    protected function casts(): array
    {
        return [
            'completed_orders' => 'integer',
            'reward_amount' => 'integer',
            'rewarded_at' => 'datetime',
        ];
    }

    public function referrer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referrer_id');
    }

    public function referredUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referred_user_id');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isCompleted(): bool
    {
        return $this->status === self::STATUS_COMPLETED;
    }

    public function isRewarded(): bool
    {
        return $this->rewarded_at !== null;
    }
}
