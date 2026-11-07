<?php

namespace App\Support\CreditCard;

use App\Models\CreditCard\UserCard;

/**
 * Màu ô thẻ (chip) dùng chung cho mọi trang của module: cùng ngân hàng ⇒ cùng
 * màu, nên một thẻ trông giống nhau ở Tổng quan, Sao kê, Báo cáo, Lựa chọn thẻ.
 */
final class CardColor
{
    public const PALETTE = ['#1D4ED8', '#0F7B4A', '#B4236C', '#C2410C', '#7C3AED', '#0E7490', '#B45309', '#4338CA', '#BE123C', '#15803D'];

    public const NO_BANK = '#667085';

    public static function forBankId(?int $bankId): string
    {
        return $bankId === null ? self::NO_BANK : self::PALETTE[$bankId % count(self::PALETTE)];
    }

    public static function for(UserCard $card): string
    {
        return self::forBankId($card->bank_id === null ? null : (int) $card->bank_id);
    }
}
