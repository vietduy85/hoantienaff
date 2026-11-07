<?php

namespace App\Console\Commands;

use App\Services\CreditCard\Ai\GeminiWeeklySettlement;
use Illuminate\Console\Command;

/**
 * Trừ phí AI (Gemini) của tuần vừa khép vào ví người dùng.
 * Luôn chạy `--dry-run` trước để xem sẽ trừ bao nhiêu.
 */
class GeminiSettleWeekly extends Command
{
    protected $signature = 'gemini:settle-weekly {--dry-run : Chỉ tính, không trừ ví} {--user= : Chỉ một user id}';

    protected $description = 'Quyết toán phí AI nhập giao dịch thẻ của tuần vừa rồi vào ví người dùng';

    public function handle(GeminiWeeklySettlement $settlement): int
    {
        $dry = (bool) $this->option('dry-run');
        $user = $this->option('user') !== null ? (int) $this->option('user') : null;

        $r = $settlement->run(null, $dry, $user);

        $this->info(($dry ? '[DRY-RUN] ' : '')."Tuần {$r['week_start']} → {$r['week_end']}");
        $this->line("Đã thu: {$r['settled']} người, tổng {$r['total']}đ");
        $this->line("Ví không đủ (dồn sang tuần sau): {$r['insufficient']} · Quá nhỏ (làm tròn 0đ): {$r['too_small']} · Đã quyết toán/bỏ qua: {$r['already']}");

        return self::SUCCESS;
    }
}
