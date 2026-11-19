<?php

namespace App\Models\CreditCard;

/**
 * RcgvPage — một trang rcgv.vn đã quét (staging, KHÔNG phải dữ liệu chính sách).
 *
 * @property int $id
 * @property string $kind card|mcc
 * @property string $url
 * @property string|null $mcc
 * @property array<string, mixed>|null $parsed
 * @property string $status
 */
class RcgvPage extends CreditCardModel
{
    public const KIND_CARD = 'card';

    public const KIND_MCC = 'mcc';

    /** Trang https://rcgv.vn/check-mcc/ — mục hỏi đáp "thương hiệu thuộc MCC nào". */
    public const KIND_MCC_FAQ = 'mcc_faq';

    public const STATUS_PENDING = 'pending';

    public const STATUS_NEW = 'new';

    public const STATUS_CHANGED = 'changed';

    public const STATUS_UNCHANGED = 'unchanged';

    public const STATUS_APPLIED = 'applied';

    public const STATUS_IGNORED = 'ignored';

    public const STATUS_ERROR = 'error';

    protected $table = 'credit_card_rcgv_pages';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'parsed' => 'array',
            'source_modified_at' => 'datetime',
            'fetched_at' => 'datetime',
            'applied_at' => 'datetime',
        ];
    }
}
