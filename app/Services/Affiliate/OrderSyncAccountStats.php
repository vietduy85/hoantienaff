<?php

namespace App\Services\Affiliate;

use App\Models\AffiliateAccount;
use App\Models\AffiliateAccountPlatform;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Thống kê đơn Shopee / ShopeeFood TÁCH THEO Affiliate ID (nhãn `affiliate_order_items.affiliate_account_id`).
 *
 * Cùng cách đếm với trang Đồng bộ đơn: đếm đơn theo `order_id` DUY NHẤT, tính theo ngày đặt; giá trị đơn
 * chỉ tính một lần cho mỗi order_id (dòng đầu); "tổng dòng đơn" đếm DÒNG. Đây chỉ là số liệu hiển thị,
 * không đổi bất kỳ công thức hoa hồng / cashback nào.
 *
 * Đơn chưa có nhãn (đồng bộ trước khi chia ID) KHÔNG hiện thành nhóm riêng; chúng vẫn nằm trong số liệu cả sàn.
 */
class OrderSyncAccountStats
{
    public const PLATFORMS = ['Shopee', 'ShopeeFood'];

    private const UNLABELED = 0;

    /**
     * @return array<string, list<array{
     *     id: ?int, name: string, unlabeled: bool,
     *     daily: array{today:int, yesterday:int, day_before:int, diff:?int, pct:?float},
     *     monthly: array{this_month:int, last_month:int, diff:?int, pct:?float},
     *     stats: array{total:int, settled:int, refunded:int},
     *     finance: ?object
     * }>>  khoá = tên sàn ('Shopee' | 'ShopeeFood'); rỗng khi chưa có cột nhãn
     */
    public function build(CarbonInterface $now, CarbonInterface $summaryStart, CarbonInterface $summaryEnd): array
    {
        if (! $this->hasOrderColumn('affiliate_account_id')) {
            return [];
        }

        $dateCol = $this->hasOrderColumn('ordered_at') ? 'ordered_at' : 'created_at';
        $todayStart = $now->copy()->startOfDay();
        $yesterdayStart = $todayStart->copy()->subDay();
        $dayBeforeStart = $yesterdayStart->copy()->subDay();
        $monthStart = $now->copy()->startOfMonth();
        $lastMonthStart = $monthStart->copy()->subMonth();

        $out = [];

        foreach (self::PLATFORMS as $platform) {
            $counts = $this->windowCounts($platform, $dateCol, [
                'today' => [$todayStart, $todayStart->copy()->addDay()],
                'yesterday' => [$yesterdayStart, $todayStart],
                'day_before' => [$dayBeforeStart, $yesterdayStart],
                'this_month' => [$monthStart, $monthStart->copy()->addMonth()],
                'last_month' => [$lastMonthStart, $monthStart],
            ]);
            $statuses = $this->statusCounts($platform);
            $finance = $this->finance($platform, $dateCol, $summaryStart, $summaryEnd);

            $out[$platform] = [];

            foreach ($this->groups($platform, $counts, $statuses, $finance) as $group) {
                $key = $group['key'];
                $c = $counts[$key] ?? [];
                $s = $statuses[$key] ?? [];

                $out[$platform][] = [
                    'id' => $group['id'],
                    'name' => $group['name'],
                    'unlabeled' => $group['id'] === null,
                    'daily' => $this->compare((int) ($c['today'] ?? 0), (int) ($c['yesterday'] ?? 0), (int) ($c['day_before'] ?? 0)),
                    'monthly' => $this->monthly((int) ($c['this_month'] ?? 0), (int) ($c['last_month'] ?? 0)),
                    'stats' => [
                        'total' => (int) ($s['total'] ?? 0),
                        'settled' => (int) ($s['settled'] ?? 0),
                        'refunded' => (int) ($s['refunded'] ?? 0),
                    ],
                    'finance' => $finance[$key] ?? null,
                ];
            }
        }

        return $out;
    }

    /** @var list<string>|null cột (chữ thường) của affiliate_order_items, đọc 1 lần cho mỗi lần dựng */
    private ?array $orderColumns = null;

    /** Như `Schema::hasColumn('affiliate_order_items', …)` nhưng chỉ hỏi information_schema một lần. */
    private function hasOrderColumn(string $column): bool
    {
        $this->orderColumns ??= array_map('strtolower', Schema::getColumnListing('affiliate_order_items'));

        return in_array(strtolower($column), $this->orderColumns, true);
    }

    /**
     * Các nhóm hiển thị: mọi Affiliate ID Shopee (kể cả chưa có đơn).
     *
     * @return list<array{key:int, id:?int, name:string}>
     */
    private function groups(string $platform, array $counts, array $statuses, array $finance): array
    {
        $groups = [];

        if (Schema::hasTable('affiliate_account_platforms')) {
            AffiliateAccount::query()
                ->whereIn('affiliate_accounts.id', AffiliateAccountPlatform::query()
                    ->select('affiliate_account_id')
                    ->whereIn('platform', AffiliateAccount::MANAGED))
                ->orderBy('affiliate_accounts.id')
                ->get(['id', 'name'])
                ->each(function (AffiliateAccount $a) use (&$groups): void {
                    $groups[] = ['key' => $a->id, 'id' => $a->id, 'name' => $a->name];
                });
        }

        $known = array_column($groups, 'key');

        // Đơn gắn nhãn một ID đã bị xoá: vẫn hiện, không để mất số liệu.
        foreach (array_unique(array_merge(array_keys($counts), array_keys($statuses), array_keys($finance))) as $key) {
            if ($key !== self::UNLABELED && ! in_array($key, $known, true)) {
                $groups[] = ['key' => $key, 'id' => $key, 'name' => 'ID đã xoá #'.$key];
            }
        }

        return $groups;
    }

    /**
     * Số đơn duy nhất theo từng cửa sổ thời gian, nhóm theo ID (khoá 0 = chưa nhãn).
     *
     * @param  array<string, array{0: CarbonInterface, 1: CarbonInterface}>  $windows
     * @return array<int, array<string, int>>
     */
    private function windowCounts(string $platform, string $dateCol, array $windows): array
    {
        $query = DB::table('affiliate_order_items')
            ->where('platform', $platform)
            ->whereNotNull($dateCol)
            ->selectRaw('COALESCE(affiliate_account_id, 0) as acc');

        foreach ($windows as $name => [$start, $end]) {
            $query->selectRaw(
                "COUNT(DISTINCT CASE WHEN {$dateCol} >= ? AND {$dateCol} < ? THEN order_id END) as {$name}",
                [$start->toDateTimeString(), $end->toDateTimeString()],
            );
        }

        $result = [];

        foreach ($query->groupBy(DB::raw('COALESCE(affiliate_account_id, 0)'))->get() as $row) {
            $result[(int) $row->acc] = array_map(static fn ($v) => (int) $v, array_diff_key((array) $row, ['acc' => true]));
        }

        return $result;
    }

    /**
     * Tổng DÒNG đơn / hoàn thành / đã hủy theo ID.
     *
     * @return array<int, array{total:int, settled:int, refunded:int}>
     */
    private function statusCounts(string $platform): array
    {
        $rows = DB::table('affiliate_order_items')
            ->where('platform', $platform)
            ->selectRaw('COALESCE(affiliate_account_id, 0) as acc')
            ->selectRaw('COUNT(*) as total')
            ->selectRaw("SUM(CASE WHEN affiliate_status = 'Hoàn thành' THEN 1 ELSE 0 END) as settled")
            ->selectRaw("SUM(CASE WHEN affiliate_status = 'Đã hủy' THEN 1 ELSE 0 END) as refunded")
            ->groupBy(DB::raw('COALESCE(affiliate_account_id, 0)'))
            ->get();

        $result = [];

        foreach ($rows as $row) {
            $result[(int) $row->acc] = ['total' => (int) $row->total, 'settled' => (int) $row->settled, 'refunded' => (int) $row->refunded];
        }

        return $result;
    }

    /**
     * Hoa hồng / cashback của tháng đang xem theo ID, cùng công thức với bảng "Hoa hồng theo tháng".
     *
     * @return array<int, object>
     */
    private function finance(string $platform, string $dateCol, CarbonInterface $start, CarbonInterface $end): array
    {
        $hasIsDeleted = $this->hasOrderColumn('is_deleted');

        $inner = DB::table('affiliate_order_items')
            ->where('platform', $platform)
            ->whereNotNull($dateCol)
            ->where($dateCol, '>=', $start)
            ->where($dateCol, '<', $end)
            ->when($hasIsDeleted, fn ($q) => $q->where(fn ($qq) => $qq->whereNull('is_deleted')->orWhere('is_deleted', 0)))
            ->select('id', 'platform', 'order_id', 'order_amount', 'total_order_commission', 'cashback_amount')
            ->selectRaw('COALESCE(affiliate_account_id, 0) as acc')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY order_id ORDER BY id ASC) as rn');

        $rows = DB::query()->fromSub($inner, 't')
            ->selectRaw('acc')
            ->selectRaw('COUNT(DISTINCT order_id) as total_orders')
            ->selectRaw('SUM(CASE WHEN rn=1 THEN COALESCE(order_amount,0) ELSE 0 END) as total_order_amount')
            ->selectRaw('SUM(COALESCE(total_order_commission,0)) as total_commission')
            ->selectRaw('SUM(COALESCE(cashback_amount,0)) as total_cashback')
            ->groupBy('acc')
            ->get();

        $result = [];

        foreach ($rows as $row) {
            $result[(int) $row->acc] = $row;
        }

        return $result;
    }

    /** @return array{today:int, yesterday:int, day_before:int, diff:?int, pct:?float} */
    private function compare(int $today, int $yesterday, int $dayBefore): array
    {
        return [
            'today' => $today,
            'yesterday' => $yesterday,
            'day_before' => $dayBefore,
            'diff' => $dayBefore === 0 ? null : $yesterday - $dayBefore,
            'pct' => $dayBefore === 0 ? null : round((($yesterday - $dayBefore) / $dayBefore) * 100, 1),
        ];
    }

    /** @return array{this_month:int, last_month:int, diff:?int, pct:?float} */
    private function monthly(int $thisMonth, int $lastMonth): array
    {
        return [
            'this_month' => $thisMonth,
            'last_month' => $lastMonth,
            'diff' => $lastMonth === 0 ? null : $thisMonth - $lastMonth,
            'pct' => $lastMonth === 0 ? null : round((($thisMonth - $lastMonth) / $lastMonth) * 100, 1),
        ];
    }
}
