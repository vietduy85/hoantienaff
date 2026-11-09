<?php

namespace App\Models\CreditCard;

use Illuminate\Database\Eloquent\Model;

/**
 * Danh mục của Sổ thu chi (tách khỏi danh mục chi tiêu của thẻ). Xem `CashBookService`.
 *
 * @property int $id
 * @property string $kind income | expense
 * @property string $slug
 * @property string $name
 */
class CashCategory extends Model
{
    public const KIND_INCOME = 'income';

    public const KIND_EXPENSE = 'expense';

    protected $connection = 'creditcard';

    protected $table = 'credit_card_cash_categories';

    protected $fillable = ['kind', 'slug', 'name', 'sort_order', 'is_active'];

    protected function casts(): array
    {
        return ['sort_order' => 'integer', 'is_active' => 'boolean'];
    }
}
