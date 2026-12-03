<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\LinkRequest;
use App\Models\UsageEvent;
use App\Support\UsageEvents;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Trang "Thống kê truy cập" (Admin / Operator): số người truy cập, số lần bấm từng nút
 * trong một khoảng thời gian. Đọc thẳng bảng `usage_events` (tối đa 60 ngày dữ liệu,
 * có chỉ mục phủ) — không cần bảng tổng hợp.
 */
class UsageStatsController extends Controller
{
    private const PRESETS = [
        'today' => 'Hôm nay',
        '7' => '7 ngày',
        '30' => '30 ngày',
        '60' => '60 ngày',
    ];

    /** Số người tối đa hiện trong danh sách người dùng của một mục. */
    private const EVENT_USERS_LIMIT = 500;

    public function index(Request $request): View
    {
        $validated = $request->validate([
            'range' => ['nullable', 'in:today,7,30,60,custom'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'event' => ['nullable', 'string', 'max:48'],
        ]);

        [$range, $from, $to] = $this->period($validated);
        // Khoảng nửa mở [from 00:00, to+1 00:00).
        $start = $from->startOfDay();
        $end = $to->addDay()->startOfDay();

        $inRange = fn () => UsageEvent::query()
            ->where('occurred_at', '>=', $start)
            ->where('occurred_at', '<', $end);

        $visitors = $inRange()->distinct()->count('user_id');

        $perEvent = $inRange()
            ->selectRaw('event, COUNT(*) as total, COUNT(DISTINCT user_id) as users')
            ->groupBy('event')
            ->get()
            ->toBase()
            ->keyBy('event');

        $groups = [];
        foreach (UsageEvents::GROUPS as $group => $events) {
            foreach ($events as $key => $label) {
                $groups[$group][] = [
                    'key' => $key,
                    'label' => $label,
                    'total' => (int) ($perEvent[$key]->total ?? 0),
                    'users' => (int) ($perEvent[$key]->users ?? 0),
                ];
            }
        }

        $event = isset($validated['event']) && array_key_exists($validated['event'], UsageEvents::labels())
            ? $validated['event']
            : null;

        $daily = $this->daily($inRange(), $event, $from, $to);

        // Chọn một mục: danh sách người dùng của mục đó (vd. ai còn mở web cũ hoantien.xyz).
        $eventUsers = $event !== null
            ? $inRange()
                ->where('usage_events.event', $event)
                ->join('users', 'users.id', '=', 'usage_events.user_id')
                ->selectRaw('users.id, users.username, users.name, COUNT(*) as total, MAX(usage_events.occurred_at) as last_at')
                ->groupBy('users.id', 'users.username', 'users.name')
                ->orderByDesc('last_at')
                ->limit(self::EVENT_USERS_LIMIT)
                ->get()
            : collect();

        return view('admin.usage-stats.index', [
            'presets' => self::PRESETS,
            'range' => $range,
            'from' => $from,
            'to' => $to,
            'visitors' => $visitors,
            'clicks' => $perEvent->except([UsageEvents::VISIT, ...UsageEvents::SERVER_ONLY])->sum('total'),
            'installUsers' => (int) ($perEvent[UsageEvents::PWA_INSTALL_CLICK]->users ?? 0),
            'installClicks' => (int) ($perEvent[UsageEvents::PWA_INSTALL_CLICK]->total ?? 0),
            'groups' => $groups,
            'event' => $event,
            'eventLabel' => $event ? UsageEvents::labels()[$event] : null,
            'daily' => $daily,
            'dailyMax' => max([1, ...array_column($daily, 'total')]),
            'retentionDays' => UsageEvents::RETENTION_DAYS,
            'eventUsers' => $eventUsers,
            'eventUsersLimit' => self::EVENT_USERS_LIMIT,
            'hourly' => $this->hourly($start, $end),
        ]);
    }

    /** Độ rộng một khung giờ (tiếng). */
    private const SLOT_HOURS = 3;

    /**
     * Theo khung 3 tiếng trong ngày (00–03 … 21–24, giờ VN), cộng dồn cả khoảng ngày đang xem:
     * - links: số link đã tạo (bảng link_requests, gồm cả tạo qua bot/Facebook);
     * - buy: số lần bấm "Mua ngay" (usage_events buy_now_*, chỉ người đã đăng nhập);
     * - orders: số đơn hàng của khách theo giờ đặt (affiliate_order_items.ordered_at, đếm theo đơn, không theo dòng sản phẩm).
     *
     * @return array{slots: list<string>, metrics: array<string, array{label: string, hint: string, values: list<int>, peak: ?int, max: int}>}
     */
    private function hourly(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $hour = fn (string $col) => DB::connection()->getDriverName() === 'sqlite'
            ? "CAST(strftime('%H', {$col}) AS INTEGER)"
            : "HOUR({$col})";

        $links = LinkRequest::query()
            ->where('created_at', '>=', $start)->where('created_at', '<', $end)
            ->selectRaw($hour('created_at').' as h, COUNT(*) as c')
            ->groupBy('h')->pluck('c', 'h');

        $buy = UsageEvent::query()
            ->where('occurred_at', '>=', $start)->where('occurred_at', '<', $end)
            ->whereIn('event', ['buy_now_shopee', 'buy_now_other', 'buy_now_facebook', 'buy_now_instagram'])
            ->selectRaw($hour('occurred_at').' as h, COUNT(*) as c')
            ->groupBy('h')->pluck('c', 'h');

        // Một đơn nhiều sản phẩm = 1 đơn; mã đơn chỉ duy nhất trong từng sàn.
        $orders = DB::table('affiliate_order_items')
            ->whereNotNull('user_id')
            ->where('ordered_at', '>=', $start)->where('ordered_at', '<', $end)
            ->selectRaw($hour('ordered_at').' as h, platform, COUNT(DISTINCT order_id) as c')
            ->groupBy('h', 'platform')->get()
            ->groupBy('h')->map(fn ($rows) => $rows->sum('c'));

        $slotCount = intdiv(24, self::SLOT_HOURS);
        $slots = [];
        for ($i = 0; $i < $slotCount; $i++) {
            $slots[] = sprintf('%02dh–%02dh', $i * self::SLOT_HOURS, ($i + 1) * self::SLOT_HOURS);
        }

        $bucket = function ($byHour) use ($slotCount): array {
            $values = array_fill(0, $slotCount, 0);
            foreach ($byHour as $h => $c) {
                $values[intdiv((int) $h, self::SLOT_HOURS)] += (int) $c;
            }

            return $values;
        };

        $metrics = [];
        foreach ([
            'links' => ['Tạo link', 'link đã tạo', $links],
            'buy' => ['Bấm "Mua ngay"', 'lần bấm (người đã đăng nhập)', $buy],
            'orders' => ['Đơn mua hàng', 'đơn theo giờ đặt', $orders],
        ] as $key => [$label, $hint, $byHour]) {
            $values = $bucket($byHour);
            $max = max($values);
            $metrics[$key] = [
                'label' => $label,
                'hint' => $hint,
                'values' => $values,
                'peak' => $max > 0 ? array_search($max, $values, true) : null,
                'max' => max(1, $max),
            ];
        }

        return ['slots' => $slots, 'metrics' => $metrics];
    }

    /** @return array{0: string, 1: CarbonImmutable, 2: CarbonImmutable} */
    private function period(array $validated): array
    {
        $today = CarbonImmutable::today();
        $range = $validated['range'] ?? '7';

        if ($range === 'custom' && isset($validated['from'], $validated['to'])) {
            $from = CarbonImmutable::createFromFormat('Y-m-d', $validated['from'])->startOfDay();
            $to = CarbonImmutable::createFromFormat('Y-m-d', $validated['to'])->startOfDay();

            return $from->lte($to) ? ['custom', $from, $to] : ['custom', $to, $from];
        }

        if ($range === 'custom') {
            $range = '7';
        }

        $days = $range === 'today' ? 1 : (int) $range;

        return [$range, $today->subDays($days - 1), $today];
    }

    /**
     * Theo từng ngày trong khoảng (đủ mọi ngày, ngày không có dữ liệu = 0).
     * Không chọn sự kiện: số người truy cập + số lần bấm (trừ `visit`). Có chọn: số lần + số người của sự kiện đó.
     *
     * @return list<array{day: string, label: string, users: int, total: int}>
     */
    private function daily($query, ?string $event, CarbonImmutable $from, CarbonImmutable $to): array
    {
        if ($event !== null) {
            $query->where('event', $event)
                ->selectRaw('DATE(occurred_at) as day, COUNT(*) as total, COUNT(DISTINCT user_id) as users');
        } else {
            $notClicks = [UsageEvents::VISIT, ...UsageEvents::SERVER_ONLY];
            $query->selectRaw(
                'DATE(occurred_at) as day, SUM(CASE WHEN event NOT IN ('.implode(',', array_fill(0, count($notClicks), '?')).') THEN 1 ELSE 0 END) as total, COUNT(DISTINCT user_id) as users',
                $notClicks
            );
        }

        $rows = $query->groupBy('day')->get()->keyBy(fn ($row) => (string) $row->day);

        $days = [];
        for ($day = $from; $day->lte($to); $day = $day->addDay()) {
            $key = $day->toDateString();
            $days[] = [
                'day' => $key,
                'label' => $day->format('d/m'),
                'users' => (int) ($rows[$key]->users ?? 0),
                'total' => (int) ($rows[$key]->total ?? 0),
            ];
        }

        return $days;
    }
}
