<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\User;
use App\Models\WalletTransaction;
use Illuminate\Support\Carbon;

/**
 * Thông báo chào mừng ở chuông (cạnh avatar) cho user MỚI đăng ký từ 15/11/2026 (giờ VN):
 *  1. Lời chào kèm tên user.
 *  2. Đã được cộng tiền chào mừng vào ví — CHỈ hiện khi ví thật sự có giao dịch
 *     `welcome_bonus` (số tiền lấy từ giao dịch, không tự suy ra).
 *
 * Triển khai từng bước: khi Setting `notices.welcome.enabled` ≠ 'true' thì chỉ Admin thấy
 * (bản xem trước, dùng tên của chính Admin) để kiểm tra nội dung trước khi bật hàng loạt.
 * Chỉ đọc dữ liệu — không ghi ví, không ghi DB.
 */
class WelcomeNoticeService
{
    /** User đăng ký từ thời điểm này (giờ VN, bao gồm) mới nhận thông báo. */
    public const NEW_USER_SINCE = '2026-11-15 00:00:00';

    /** Thông báo hiện trong N ngày kể từ khi đăng ký. */
    public const SHOW_DAYS = 30;

    /**
     * @return list<array{id: string, icon: string, title: string, body: string, url: string, preview: bool}>
     */
    public function notices(User $user): array
    {
        $public = Setting::get(Setting::WELCOME_NOTICES_ENABLED, 'false') === 'true';
        $preview = ! $public && $user->isAdmin();

        if (! $public && ! $preview) {
            return [];
        }

        if (! $preview && ! $this->isEligible($user)) {
            return [];
        }

        $name = trim((string) $user->name) !== '' ? trim((string) $user->name) : (string) $user->username;

        $notices = [[
            'id' => 'welcome-'.$user->id,
            'icon' => '🎉',
            'title' => 'Chào mừng bạn '.$name.' đến với HoanTienPro.VN',
            'body' => 'Hãy cùng mua sắm thông minh, kết hợp hoàn tiền Affiliate và tối ưu thẻ hoàn tiền nhé.',
            'url' => route('guide.index'),
            'preview' => $preview,
        ]];

        $bonus = WalletTransaction::query()
            ->where('user_id', $user->id)
            ->where('reference_type', 'welcome_bonus')
            ->where('type', WalletTransaction::TYPE_BONUS)
            ->where('status', WalletTransaction::STATUS_COMPLETED)
            ->value('amount');

        // Bản xem trước của Admin (thường không có giao dịch thưởng) dùng mức cấu hình hiện tại.
        $amount = $bonus !== null ? $bonus : ($preview ? config('services.wallet.welcome_bonus', 1000) : null);

        if ($amount !== null && (float) $amount > 0) {
            $notices[] = [
                'id' => 'welcome-bonus-'.$user->id,
                'icon' => '🎁',
                'title' => 'Bạn đã được cộng '.number_format((float) $amount, 0, ',', '.').'đ vào ví',
                'body' => 'Để sử dụng thử các chức năng nhập giao dịch thẻ bằng giọng nói và hình ảnh.',
                'url' => route('wallet.index'),
                'preview' => $preview,
            ];
        }

        return $notices;
    }

    private function isEligible(User $user): bool
    {
        if ($user->created_at === null) {
            return false;
        }

        $created = Carbon::parse($user->created_at);

        return $created->gte(Carbon::parse(self::NEW_USER_SINCE))
            && $created->gte(now()->subDays(self::SHOW_DAYS));
    }
}
