<?php

namespace App\Models\CreditCard;

use Illuminate\Database\Eloquent\Builder;

/**
 * Bộ chi tiêu theo danh mục đã đặt tên (chốt số tại thời điểm lưu).
 *
 * Tạo từ báo cáo "Chi tiêu theo danh mục" hoặc từ tab "Tối ưu bộ thẻ"; tải lại ở
 * tab Tối ưu để khỏi nhập tay. Xem `SpendingProfileService`.
 *
 * @property int $id
 * @property int $user_id
 * @property string $name
 * @property array<int|string, int> $amounts
 * @property int|null $source_report_id
 * @property string|null $source_period_key
 */
class SpendingProfile extends CreditCardModel
{
    protected $table = 'credit_card_spending_profiles';

    protected $fillable = [
        'user_id',
        'name',
        'amounts',
        'source_report_id',
        'source_period_key',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'amounts' => 'array',
            'source_report_id' => 'integer',
        ];
    }

    public function scopeOwnedBy(Builder $query, int $userId): Builder
    {
        return $query->where('user_id', $userId);
    }

    /** Tổng chi tiêu của bộ (VND). */
    public function total(): int
    {
        return (int) array_sum(array_map('intval', (array) $this->amounts));
    }
}
