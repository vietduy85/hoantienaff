<?php

namespace App\Services\CreditCard;

use App\Models\CreditCard\UserCard;

/**
 * "Lưu ý" (`user_notice`) của chính sách hoàn tiền đang chạy trên từng thẻ — lấy từ
 * TEMPLATE mà chính sách của thẻ clone ra (admin soạn ở trang quản trị). Dùng cho nút
 * "Lưu ý" màu cam + popup ở Tổng quan, form nhập giao dịch, Gợi ý thẻ.
 */
class PolicyNoticeService
{
    /**
     * @return array<int, array{title: string, notice: string}> khoá = id thẻ; chỉ thẻ có lưu ý
     */
    public function forUser(int $userId): array
    {
        $notices = [];

        $cards = UserCard::query()
            ->ownedBy($userId)
            ->with('currentPolicy.template')
            ->get();

        foreach ($cards as $card) {
            $template = $card->currentPolicy?->template;
            $notice = trim((string) $template?->user_notice);

            if ($notice === '') {
                continue;
            }

            $notices[(int) $card->id] = [
                'title' => ($card->name ?: 'Thẻ tín dụng').' — '.$template->name,
                'notice' => $notice,
            ];
        }

        return $notices;
    }
}
