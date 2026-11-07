<?php

namespace App\Models\CreditCard;

use Illuminate\Database\Eloquent\Model;

/**
 * Ghi đè từ khóa → danh mục của MỘT người dùng. Xem migration
 * `create_credit_card_category_keywords_table` và `CategoryKeywordService`.
 */
class CategoryKeyword extends Model
{
    protected $connection = 'creditcard';

    protected $table = 'credit_card_category_keywords';

    protected $fillable = ['owner_user_id', 'keyword', 'keyword_key', 'category_id'];

    protected function casts(): array
    {
        return ['owner_user_id' => 'integer', 'category_id' => 'integer'];
    }
}
