<?php

namespace App\Services\CreditCard;

/**
 * TransactionLine — một dòng giao dịch ĐẦU VÀO cho CashbackCalculator.
 *
 * Là value object thuần: chỉ chứa dữ liệu đã quyết định, không có hành vi.
 * CashbackCalculator không bao giờ truy vấn DB, nên mọi thứ nó cần đều phải
 * được đưa vào đây từ service bên ngoài.
 */
final class TransactionLine
{
    /**
     * Danh mục "ngoài nhóm ưu đãi theo MCC": không khớp rule danh mục/combo nào,
     * chỉ rơi vào fallback "Các danh mục còn lại" (xem `MccEligibilityService`).
     */
    public const CATEGORY_OUTSIDE_MCC_GROUPS = 0;

    public function __construct(
        public readonly int $id,
        public readonly string $transactionDate,
        public readonly ?int $categoryId,
        public readonly string $amount,
        // MCC thuộc danh sách loại trừ của chính sách ⇒ không hoàn, không tính vào tổng kỳ.
        public readonly bool $mccExcluded = false,
    ) {}

    public function amountAsFloat(): float
    {
        return (float) $this->amount;
    }
}
