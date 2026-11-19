<?php

namespace App\Models\CreditCard;

use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * MccMerchant — một cặp (cửa hàng, MCC) kèm ghi chú "trường hợp nào ra mã này".
 *
 * Nguồn: `rcgv.vn` (trang MCC), `rcgv-faq` (hỏi đáp thương hiệu), `admin` (tự thêm).
 * `edited_by_admin` = true ⇒ đồng bộ RCGV không ghi đè; xoá mềm ⇒ đồng bộ không thêm lại.
 *
 * @property int $id
 * @property string $name
 * @property string $name_key
 * @property string $mcc
 * @property string|null $note
 * @property string $source
 * @property string|null $source_url
 * @property bool $edited_by_admin
 */
class MccMerchant extends CreditCardModel
{
    use SoftDeletes;

    public const SOURCE_RCGV_PAGE = 'rcgv.vn';

    public const SOURCE_RCGV_FAQ = 'rcgv-faq';

    public const SOURCE_ADMIN = 'admin';

    /** Cặp mới từ RCGV cho cửa hàng admin đang quản lý — ẩn với user tới khi duyệt. */
    public const REVIEW_PENDING_NEW = 'pending_new';

    protected $table = 'credit_card_mcc_merchants';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['edited_by_admin' => 'boolean', 'pending_at' => 'datetime'];
    }
}
