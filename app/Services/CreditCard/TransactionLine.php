<?php

namespace App\Services\CreditCard;

/**
 * TransactionLine — một dòng giao dịch ĐẦU VÀO cho CashbackCalculator.
 *
 * Là value object thuần: chỉ chứa dữ liệu đã quyết định, không có hành vi.
 * CashbackCalculator không bao giờ truy vấn DB, nên mọi thứ nó cần đều phải
 * được đưa vào đây từ service bên ngoài.
 *
 * Hai cờ loại trừ (để `null` ⇒ suy ra từ danh mục, xem SpendCategoryTreatment):
 *   - `mccExcluded` : không hoàn, KHÔNG tính vào doanh số ("Chi tiêu không tính doanh số",
 *                     hoặc MCC loại trừ của giao dịch cũ chưa xử lý lại).
 *   - `noCashback`  : không hoàn, VẪN tính vào doanh số ("Chi tiêu không hoàn tiền").
 */
final class TransactionLine
{
    /**
     * Danh mục "ngoài nhóm ưu đãi theo MCC": không khớp rule danh mục/combo nào,
     * chỉ rơi vào fallback "Các danh mục còn lại". Chỉ còn dùng cho giao dịch cũ
     * (có MCC nhưng chưa đối chiếu theo bảng ánh xạ — xem CashbackRecordService::toLines).
     */
    public const CATEGORY_OUTSIDE_MCC_GROUPS = 0;

    public readonly bool $mccExcluded;

    public readonly bool $noCashback;

    public function __construct(
        public readonly int $id,
        public readonly string $transactionDate,
        public readonly ?int $categoryId,
        public readonly string $amount,
        ?bool $mccExcluded = null,
        ?bool $noCashback = null,
    ) {
        $treatment = ($mccExcluded === null || $noCashback === null) ? SpendCategoryTreatment::current() : null;

        $this->mccExcluded = $mccExcluded ?? ($treatment?->isNoSpend($categoryId) ?? false);
        $this->noCashback = $noCashback ?? ($treatment?->isNoCashback($categoryId) ?? false);
    }

    public function amountAsFloat(): float
    {
        return (float) $this->amount;
    }
}
