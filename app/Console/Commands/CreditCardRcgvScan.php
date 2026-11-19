<?php

namespace App\Console\Commands;

use App\Models\CreditCard\RcgvPage;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\CreditCard\Rcgv\RcgvRunControl;
use App\Services\CreditCard\Rcgv\RcgvSyncService;
use App\Services\Push\WebPushSender;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Quét nền rcgv.vn: lấy danh sách từ sitemap, quét MCC trước rồi tới bài thẻ, ghi vào bảng
 * staging (không đụng chính sách). Xong thì gửi Web Push cho admin. Chạy lại an toàn:
 * trang đã quét không bị quét lại, trang lỗi giữa chừng vẫn ở trạng thái chờ quét.
 *
 * Thường được khởi chạy từ "Quản trị → Đồng bộ dữ liệu RCGV"; cũng chạy tay được:
 *   php artisan credit-card:rcgv-scan
 */
class CreditCardRcgvScan extends Command
{
    protected $signature = 'credit-card:rcgv-scan';

    protected $description = 'Quét nền rcgv.vn (MCC trước, rồi bài thẻ) vào bảng staging và báo admin khi xong';

    private const BATCH = 4;

    public function handle(RcgvRunControl $control, RcgvSyncService $sync, WebPushSender $push): int
    {
        $lock = $control->acquire();
        if ($lock === null) {
            $this->components->warn('Đang có một lượt quét khác chạy.');

            return self::FAILURE;
        }

        set_time_limit(0);
        $processed = 0;
        $errors = 0;
        $stopped = false;

        try {
            $control->write([
                'status' => 'running', 'phase' => 'discover', 'message' => 'Đang lấy danh sách từ sitemap…',
                'started_at' => now()->toIso8601String(), 'finished_at' => null, 'summary' => null,
            ]);
            $sync->discover();
            try {
                $sync->fetchMerchantFaq();
            } catch (Throwable $e) {
                Log::warning('rcgv-scan: không đọc được hỏi đáp Check MCC', ['error' => $e->getMessage()]);
            }

            foreach ([RcgvPage::KIND_MCC => 'MCC', RcgvPage::KIND_CARD => 'bài thẻ'] as $kind => $label) {
                do {
                    if ($control->stopRequested()) {
                        $stopped = true;
                        break 2;
                    }

                    $r = $sync->scanBatch(self::BATCH, $kind);
                    $processed += $r['processed'];
                    $errors += $r['errors'];

                    $control->write([
                        'phase' => $kind,
                        'message' => "Đang quét {$label}: còn {$r['remaining']} trang chờ…",
                        'processed' => $processed, 'errors' => $errors,
                    ]);
                } while ($r['processed'] > 0 && $r['remaining'] > 0);
            }

            $summary = $this->summary($processed, $errors);
            $control->write([
                'status' => $stopped ? 'stopped' : 'done', 'phase' => null, 'summary' => $summary,
                'message' => $stopped ? 'Đã dừng theo yêu cầu. '.$summary : $summary,
                'finished_at' => now()->toIso8601String(),
            ]);
            $this->notify($push, $stopped ? '⏹ Đồng bộ RCGV đã dừng' : '✅ Đồng bộ RCGV xong', $summary);
        } catch (Throwable $e) {
            Log::error('rcgv-scan lỗi', ['error' => $e->getMessage()]);
            $control->write([
                'status' => 'failed', 'phase' => null, 'finished_at' => now()->toIso8601String(),
                'message' => 'Lỗi: '.mb_substr($e->getMessage(), 0, 200),
            ]);
            $this->notify($push, '⚠️ Đồng bộ RCGV bị lỗi', mb_substr($e->getMessage(), 0, 120));

            return self::FAILURE;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        $this->components->info($stopped ? 'Đã dừng.' : 'Hoàn tất.');

        return self::SUCCESS;
    }

    private function summary(int $processed, int $errors): string
    {
        $count = fn (string $kind, array $statuses) => RcgvPage::query()->where('kind', $kind)->whereIn('status', $statuses)->count();
        $fresh = [RcgvPage::STATUS_NEW, RcgvPage::STATUS_CHANGED];

        $pending = RcgvPage::query()->where('status', RcgvPage::STATUS_PENDING)->count();

        return sprintf(
            'Quét %d trang (%d lỗi). MCC mới/đổi: %d · Bài thẻ mới/đổi: %d%s',
            $processed, $errors, $count(RcgvPage::KIND_MCC, $fresh), $count(RcgvPage::KIND_CARD, $fresh),
            $pending > 0 ? " · Còn {$pending} trang chờ quét" : ''
        );
    }

    /** Báo các admin có quyền quản lý thẻ và đã bật thông báo; lỗi gửi chỉ ghi log. */
    private function notify(WebPushSender $push, string $title, string $body): void
    {
        try {
            $ids = User::permission('credit-cards.manage')->pluck('id');
            $push->send(
                PushSubscription::whereIn('user_id', $ids)->get(),
                $title, $body, route('admin.credit-card.rcgv-sync.index')
            );
        } catch (Throwable $e) {
            Log::warning('Không gửi được thông báo rcgv-scan', ['error' => $e->getMessage()]);
        }
    }
}
