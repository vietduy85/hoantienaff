<?php

namespace App\Console\Commands;

use App\Services\Affiliate\OrderSyncSources;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Gắn nhãn Affiliate ID cho đơn Shopee / ShopeeFood ĐÃ đồng bộ trước khi chia ID.
 *
 * Toàn bộ đơn cũ do thông tin đăng nhập hệ thống lấy về, nên thuộc ID khớp Affiliate ID cấu hình hệ thống
 * (`affiliate.direct.shopee_affiliate_id`). Lệnh chỉ điền cột `affiliate_account_id` cho dòng còn TRỐNG:
 *   - KHÔNG ghi đè nhãn đã có
 *   - KHÔNG đụng hoa hồng, cashback, trạng thái, ví hay `updated_at`
 *
 * Mặc định chỉ XEM TRƯỚC (không ghi). Thêm --apply để ghi thật. Chạy lại bao nhiêu lần cũng an toàn.
 */
class AffiliateBackfillOrderAccounts extends Command
{
    protected $signature = 'affiliate:backfill-order-accounts
                            {--apply : Ghi thật (mặc định chỉ xem trước)}
                            {--sample=10 : Số đơn mẫu hiển thị khi xem trước}';

    protected $description = 'Gắn nhãn Affiliate ID cho đơn Shopee/ShopeeFood cũ chưa có nhãn (mặc định xem trước, --apply để ghi)';

    private const PLATFORMS = ['Shopee', 'ShopeeFood'];

    public function handle(OrderSyncSources $sources): int
    {
        if (! Schema::hasColumn('affiliate_order_items', 'affiliate_account_id') || ! Schema::hasTable('affiliate_accounts')) {
            $this->error('Chưa có cột affiliate_account_id — hãy chạy migration trước.');

            return self::FAILURE;
        }

        $account = $sources->systemAccount();

        if ($account === null) {
            $this->error('Không có Affiliate ID nào khớp Affiliate ID cấu hình hệ thống nên không biết gắn đơn cũ vào ID nào.');
            $this->line('Thêm ID đó ở Quản lý Affiliate ID (đúng số trong Cấu hình tạo link) rồi chạy lại.');

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');

        $this->info(($apply ? 'GHI THẬT' : 'XEM TRƯỚC (không ghi)').' — gắn đơn cũ vào: "'.$account->name.'" ('.$account->maskedId().')');

        $total = 0;

        foreach (self::PLATFORMS as $platform) {
            $query = DB::table('affiliate_order_items')->where('platform', $platform)->whereNull('affiliate_account_id');
            $count = (clone $query)->count();
            $total += $count;

            $range = (clone $query)->selectRaw('MIN(ordered_at) as first_at, MAX(ordered_at) as last_at')->first();
            $this->line(sprintf('  %-11s %6d dòng chưa có nhãn%s', $platform, $count, $count > 0 ? '  ('.($range->first_at ?? '?').' → '.($range->last_at ?? '?').')' : ''));
        }

        $already = DB::table('affiliate_order_items')->whereIn('platform', self::PLATFORMS)->whereNotNull('affiliate_account_id')->count();
        $this->line('  Đã có nhãn từ trước (giữ nguyên): '.$already);

        if (! $apply) {
            $sample = DB::table('affiliate_order_items')
                ->whereIn('platform', self::PLATFORMS)->whereNull('affiliate_account_id')
                ->orderByDesc('id')->limit((int) $this->option('sample'))
                ->get(['id', 'platform', 'order_id', 'username', 'ordered_at']);

            if ($sample->isNotEmpty()) {
                $this->table(['id', 'Sàn', 'Mã đơn', 'User', 'Ngày đặt'], $sample->map(fn ($r) => [$r->id, $r->platform, $r->order_id, $r->username, $r->ordered_at])->all());
            }

            $this->warn("Chưa ghi gì. Thêm --apply để gắn {$total} dòng vào \"{$account->name}\".");

            return self::SUCCESS;
        }

        $updated = 0;

        foreach (self::PLATFORMS as $platform) {
            // Không đụng updated_at; whereNull ở câu UPDATE để không ghi đè nhãn xuất hiện giữa chừng.
            $updated += DB::table('affiliate_order_items')
                ->where('platform', $platform)
                ->whereNull('affiliate_account_id')
                ->update(['affiliate_account_id' => $account->id]);
        }

        $this->info("Đã gắn nhãn {$updated} dòng.");

        return self::SUCCESS;
    }
}
