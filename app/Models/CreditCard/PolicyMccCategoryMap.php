<?php

namespace App\Models\CreditCard;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Một dòng ánh xạ MCC → danh mục trong MẪU chính sách hoàn tiền.
 *
 * Dùng khi user nhập MCC cho giao dịch (MccCategoryResolver): danh mục của giao dịch
 * được đổi theo bảng này lúc lưu. Engine cashback KHÔNG đọc bảng này — chỉ đọc danh
 * mục của giao dịch.
 *
 * @property int $id
 * @property int $policy_template_id
 * @property string $mcc
 * @property int $category_id
 * @property bool $is_primary
 * @property string $source
 * @property int|null $policy_mcc_row_id
 * @property string|null $note
 */
class PolicyMccCategoryMap extends CreditCardModel
{
    public const SOURCE_PROFILE = 'profile';

    public const SOURCE_ADMIN = 'admin';

    protected $table = 'credit_card_policy_mcc_category_maps';

    protected $fillable = [
        'policy_template_id',
        'mcc',
        'category_id',
        'is_primary',
        'source',
        'policy_mcc_row_id',
        'note',
    ];

    protected function casts(): array
    {
        return [
            'policy_template_id' => 'integer',
            'mcc' => 'string',
            'category_id' => 'integer',
            'is_primary' => 'boolean',
            'policy_mcc_row_id' => 'integer',
        ];
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(PolicyTemplate::class, 'policy_template_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'category_id');
    }
}
