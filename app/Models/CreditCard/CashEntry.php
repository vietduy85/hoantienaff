<?php

namespace App\Models\CreditCard;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Một khoản thu hoặc chi KHÔNG qua thẻ trong Sổ thu chi. Xem migration
 * `create_credit_card_cash_book_tables` và `CashBookService`.
 *
 * @property int $id
 * @property int $user_id
 * @property string $type income | expense
 * @property string $amount luôn dương
 * @property int|null $category_id
 * @property \Illuminate\Support\Carbon $entry_date
 */
class CashEntry extends Model
{
    use SoftDeletes;

    protected $connection = 'creditcard';

    protected $table = 'credit_card_cash_entries';

    protected $fillable = ['user_id', 'type', 'amount', 'category_id', 'entry_date', 'merchant', 'note'];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'category_id' => 'integer',
            'amount' => 'decimal:2',
            'entry_date' => 'date:Y-m-d',
        ];
    }
}
