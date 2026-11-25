<?php

namespace App\Http\Controllers\Admin\CreditCard;

use App\Http\Controllers\Controller;
use App\Models\AffiliateOrderItem;
use App\Models\CreditCard\UserCard;
use App\Models\GeminiUsageLog;
use App\Models\LinkRequest;
use App\Models\UsageEvent;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\CreditCard\Ai\GeminiTransactionExtractor;
use App\Services\CreditCard\Ai\GeminiUsageRecorder;
use App\Support\CreditCard\Decimal;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Quản trị "Người dùng thẻ tín dụng" (chỉ Admin): mỗi người dùng đã thêm thẻ — số thẻ,
 * tổng số giao dịch đã nhập (không tính giao dịch đã xoá), lần nhập gần nhất, kèm số liệu
 * tiền/link ở DB chính (chi tiêu AI, ví, tiền chờ về, tổng tiền hoàn, link đã tạo).
 *
 * Dữ liệu thẻ nằm ở connection `creditcard`, người dùng/ví/link ở DB chính ⇒ không JOIN chéo DB.
 * Để sắp xếp được theo cột của CẢ HAI phía: gom số liệu cho MỌI người dùng có thẻ (mỗi người một
 * dòng, mỗi chỉ số một query GROUP BY), sắp xếp + phân trang trong PHP. Số người dùng thẻ nhỏ
 * (vài trăm) nên chi phí thấp. Tìm kiếm: lọc id người dùng ở DB chính trước rồi đưa vào whereIn.
 */
class CreditCardUserAdminController extends Controller
{
    private const PER_PAGE = 25;

    /** sort => [nhãn, thuộc tính của dòng, là tiền?]. Thứ tự = thứ tự cột trên bảng. */
    private const SORTS = [
        'transactions' => ['Số giao dịch', 'tx_count', false],
        'cards' => ['Số thẻ', 'cards', false],
        'ai_spend' => ['Chi tiêu AI', 'ai_spend', true],
        'wallet' => ['Ví tiền', 'wallet', true],
        'pending' => ['Tiền chờ về', 'pending', true],
        'cashback' => ['Tổng tiền hoàn', 'cashback', true],
        'links' => ['Link đã tạo', 'links', false],
        'last' => ['Nhập gần nhất', 'last_tx_at', false],
    ];

    public function index(Request $request): View
    {
        $validated = $request->validate([
            'sort' => ['nullable', 'in:'.implode(',', array_keys(self::SORTS))],
            'dir' => ['nullable', 'in:asc,desc'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        $sort = $validated['sort'] ?? 'transactions';
        $dir = $validated['dir'] ?? 'desc';
        $search = trim((string) ($validated['q'] ?? ''));

        $cc = DB::connection('creditcard');

        $transactions = $cc->table('credit_card_transactions as t')
            ->join('credit_card_user_cards as c', 'c.id', '=', 't.user_card_id')
            ->whereNull('t.deleted_at')
            ->groupBy('c.user_id')
            ->selectRaw('c.user_id, COUNT(*) as tx_count, MAX(t.created_at) as last_tx_at');

        $query = $cc->table('credit_card_user_cards as uc')
            ->leftJoinSub($transactions, 'tx', 'tx.user_id', '=', 'uc.user_id')
            ->groupBy('uc.user_id', 'tx.tx_count', 'tx.last_tx_at')
            ->selectRaw(
                'uc.user_id, COUNT(*) as cards, SUM(CASE WHEN uc.status = ? THEN 1 ELSE 0 END) as active_cards, COALESCE(tx.tx_count, 0) as tx_count, tx.last_tx_at',
                [UserCard::STATUS_ACTIVE]
            );

        if ($search !== '') {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $query->whereIn('uc.user_id', User::query()
                ->where(fn ($q) => $q->where('username', 'like', $like)
                    ->orWhere('name', 'like', $like)
                    ->orWhere('email', 'like', $like))
                ->limit(1000)
                ->pluck('id')
                ->all());
        }

        $summary = [
            'users' => $cc->table('credit_card_user_cards')->distinct()->count('user_id'),
            'cards' => $cc->table('credit_card_user_cards')->count(),
            'transactions' => $cc->table('credit_card_transactions')->whereNull('deleted_at')->count(),
            // Người đã nhập ít nhất 1 giao dịch thẻ (không tính giao dịch đã xoá).
            'tx_users' => $cc->table('credit_card_transactions as t')
                ->join('credit_card_user_cards as c', 'c.id', '=', 't.user_card_id')
                ->whereNull('t.deleted_at')
                ->distinct()
                ->count('c.user_id'),
            // Người đã dùng AI (giọng nói / ảnh) để nhập giao dịch THẺ — không tính Sổ thu chi, lượt cũ không rõ tính năng.
            'ai_users' => GeminiUsageLog::query()->where('feature', GeminiUsageRecorder::FEATURE_CARD)->distinct()->count('user_id'),
            'active_users' => $this->activeCardUsers($cc),
            'active_days' => \App\Http\Controllers\Admin\UserController::ACTIVE_DAYS,
        ];

        $all = $query->get();
        $this->attachMoneyAndLinks($all);

        $page = LengthAwarePaginator::resolveCurrentPage();
        $sorted = $this->sorted($all, self::SORTS[$sort][1], self::SORTS[$sort][2], $dir);
        $rows = (new LengthAwarePaginator(
            $sorted->forPage($page, self::PER_PAGE)->values(),
            $sorted->count(),
            self::PER_PAGE,
            $page,
            ['path' => $request->url(), 'pageName' => 'page'],
        ))->withQueryString();

        $userIds = collect($rows->items())->pluck('user_id')->all();

        $users = User::query()
            ->whereIn('id', $userIds)
            ->get(['id', 'name', 'username', 'email'])
            ->keyBy('id');

        // Thiết bị đã dùng (theo thống kê truy cập, giữ 60 ngày): user_id => ['mobile', 'pc'].
        $devices = UsageEvent::query()
            ->whereIn('user_id', $userIds)
            ->whereNotNull('device')
            ->distinct()
            ->get(['user_id', 'device'])
            ->groupBy('user_id')
            ->map(fn ($rows) => $rows->pluck('device')->sort()->values()->all());

        // Số lần nhập giao dịch THẺ bằng AI (mỗi lần ghi âm / mỗi lô ảnh = 1 lượt), không tính Sổ thu chi
        // và các lượt cũ không rõ tính năng (feature NULL). user_id => {voice, image}.
        $aiEntries = GeminiUsageLog::query()
            ->whereIn('user_id', $userIds)
            ->where('feature', GeminiUsageRecorder::FEATURE_CARD)
            ->groupBy('user_id')
            ->selectRaw(
                'user_id, SUM(CASE WHEN kind = ? THEN 1 ELSE 0 END) as voice, SUM(CASE WHEN kind = ? THEN 1 ELSE 0 END) as image',
                [GeminiTransactionExtractor::KIND_AUDIO, GeminiTransactionExtractor::KIND_IMAGE]
            )
            ->get()
            ->keyBy('user_id');

        // Danh sách thẻ (bấm "số thẻ" để mở): tên, ngân hàng, chính sách hoàn tiền đang gắn,
        // trạng thái, số giao dịch — KHÔNG đưa 4 số cuối / hạn mức / ghi chú ra trang quản trị.
        $cards = UserCard::query()
            ->whereIn('user_id', $userIds)
            ->with([
                'bank:id,name,short_name',
                'currentPolicy:id,name,version_no,template_id',
                'currentPolicy.template:id,name',
            ])
            ->withCount('transactions')
            ->withMax('transactions', 'created_at')
            ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END', [UserCard::STATUS_ACTIVE])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['id', 'user_id', 'bank_id', 'current_policy_id', 'name', 'status', 'sort_order'])
            ->groupBy('user_id');

        return view('admin.credit-card-users.index', [
            'activity' => $this->activityStats($cc),
            'rows' => $rows,
            'users' => $users,
            'cards' => $cards,
            'devices' => $devices,
            'aiEntries' => $aiEntries,
            'summary' => $summary,
            'sorts' => array_map(fn ($s) => $s[0], self::SORTS),
            'sort' => $sort,
            'dir' => $dir,
            'search' => $search,
        ]);
    }

    /**
     * Hoạt động hôm nay / tuần này / tháng này so với kỳ trước, tính CÙNG KHOẢNG ĐÃ TRÔI QUA
     * (hôm nay đến giờ này so với hôm qua đến cùng giờ; tuần từ thứ Hai; tháng từ ngày 1) để
     * so sánh công bằng khi kỳ hiện tại chưa hết. Nửa mở [start, end).
     *   - Người dùng mới: người thêm thẻ ĐẦU TIÊN trong khoảng.
     *   - Thẻ: thẻ được thêm (kể cả đã xoá sau đó — như ô tổng "Thẻ").
     *   - Giao dịch: giao dịch được nhập (không tính đã xoá — như ô tổng "Giao dịch").
     *   - Lượt dùng AI: mỗi lần ghi âm / gửi ảnh (thẻ + Sổ thu chi).
     *   - Link đã tạo: mọi link hoàn tiền được tạo trên toàn hệ thống (như cột "Link đã tạo").
     *
     * @return array<string, array{label: string, metrics: array<string, array{now: int, prev: int}>}>
     */
    private function activityStats(\Illuminate\Database\Connection $cc): array
    {
        $now = now()->toImmutable();
        $windows = [
            'day' => ['Hôm nay', 'hôm qua', $now->startOfDay(), $now->subDay()->startOfDay(), $now->subDay()],
            'week' => ['Tuần này', 'tuần trước', $now->startOfWeek(), $now->subWeek()->startOfWeek(), $now->subWeek()],
            'month' => ['Tháng này', 'tháng trước', $now->startOfMonth(), $now->startOfMonth()->subMonth(), $now->subMonthNoOverflow()],
        ];
        $from = min(array_map(fn ($w) => $w[3], $windows))->toDateTimeString();

        // Một query mỗi chỉ số: SUM(CASE...) cho 6 khoảng (now + prev của 3 kỳ). $value = '1' ⇒ đếm; tên cột ⇒ cộng tiền.
        $sums = function ($query, string $column, string $value = '1') use ($windows, $now): array {
            $select = [];
            $bindings = [];
            foreach ($windows as $key => [, , $start, $prevStart, $prevEnd]) {
                $select[] = "COALESCE(SUM(CASE WHEN {$column} >= ? AND {$column} < ? THEN COALESCE({$value}, 0) ELSE 0 END), 0) as {$key}_now";
                $select[] = "COALESCE(SUM(CASE WHEN {$column} >= ? AND {$column} < ? THEN COALESCE({$value}, 0) ELSE 0 END), 0) as {$key}_prev";
                array_push($bindings, $start->toDateTimeString(), $now->toDateTimeString(), $prevStart->toDateTimeString(), $prevEnd->toDateTimeString());
            }

            return (array) $query->selectRaw(implode(', ', $select), $bindings)->first();
        };

        $firstCards = $cc->table('credit_card_user_cards')->groupBy('user_id')->selectRaw('MIN(created_at) as first_at');

        $data = [
            'users' => ['Người dùng mới', $sums($cc->query()->fromSub($firstCards, 'f')->where('first_at', '>=', $from), 'first_at')],
            'cards' => ['Thẻ', $sums($cc->table('credit_card_user_cards')->where('created_at', '>=', $from), 'created_at')],
            'transactions' => ['Giao dịch', $sums($cc->table('credit_card_transactions')->whereNull('deleted_at')->where('created_at', '>=', $from), 'created_at')],
            'ai' => ['Lượt dùng AI', $sums(GeminiUsageLog::query()->toBase()->where('created_at', '>=', $from), 'created_at')],
            'links' => ['Link đã tạo', $sums(LinkRequest::query()->toBase()->where('created_at', '>=', $from), 'created_at')],
            // Tiền AI (mọi tính năng: thẻ + Sổ thu chi), làm tròn đồng khi hiển thị:
            //   chi phí = tiền Gemini thực tốn (cost_vnd); thu từ ví = tiền đã trừ ví người dùng (charged_vnd, lượt miễn phí = 0).
            'ai_cost' => ['Chi phí AI', $sums(GeminiUsageLog::query()->toBase()->where('created_at', '>=', $from), 'created_at', 'cost_vnd'), true],
            'ai_charged' => ['Thu phí AI từ ví', $sums(GeminiUsageLog::query()->toBase()->where('created_at', '>=', $from), 'created_at', 'charged_vnd'), true],
        ];

        $result = [];
        foreach ($windows as $key => [$label, $prevLabel]) {
            $result[$key] = ['label' => $label, 'prev_label' => $prevLabel, 'metrics' => []];
            foreach ($data as $metric => $def) {
                [$metricLabel, $row] = $def;
                $result[$key]['metrics'][$metric] = [
                    'label' => $metricLabel,
                    'now' => (int) round((float) ($row[$key.'_now'] ?? 0)),
                    'prev' => (int) round((float) ($row[$key.'_prev'] ?? 0)),
                    'money' => $def[2] ?? false,
                ];
            }
        }

        return $result;
    }

    /**
     * Người dùng module thẻ THƯỜNG XUYÊN: có thao tác với thẻ tín dụng trong ACTIVE_DAYS ngày gần nhất —
     * mở trang thẻ / form nhập giao dịch (usage_events nhóm "Thẻ tín dụng"), nhập / xoá giao dịch thẻ,
     * thêm thẻ, hoặc dùng AI nhập giao dịch thẻ. Hai DB khác nhau ⇒ gom id rồi đếm trong PHP.
     *
     * KHÔNG dùng updated_at: hệ thống tự tính lại hàng loạt thẻ/giao dịch (vd 22/11/2026 15:13 & 15:42 cập nhật
     * 26 thẻ, 133 giao dịch cũ) làm đội số. Sửa giao dịch luôn qua trang thẻ ⇒ đã tính bằng lượt mở trang.
     */
    private function activeCardUsers(\Illuminate\Database\Connection $cc): int
    {
        $from = now()->subDays(\App\Http\Controllers\Admin\UserController::ACTIVE_DAYS)->toDateTimeString();

        return collect()
            ->merge(UsageEvent::query()->toBase()
                ->where('occurred_at', '>=', $from)
                ->whereIn('event', array_keys(\App\Support\UsageEvents::GROUPS['Thẻ tín dụng']))
                ->distinct()->pluck('user_id'))
            ->merge(GeminiUsageLog::query()->toBase()
                ->where('created_at', '>=', $from)
                ->where('feature', GeminiUsageRecorder::FEATURE_CARD)
                ->distinct()->pluck('user_id'))
            ->merge($cc->table('credit_card_transactions as t')
                ->join('credit_card_user_cards as c', 'c.id', '=', 't.user_card_id')
                ->where(fn ($q) => $q->where('t.created_at', '>=', $from)->orWhere('t.deleted_at', '>=', $from))
                ->distinct()->pluck('c.user_id'))
            ->merge($cc->table('credit_card_user_cards')
                ->where('created_at', '>=', $from)
                ->distinct()->pluck('user_id'))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->count();
    }

    /**
     * Gắn số liệu ở DB chính vào từng dòng (mỗi chỉ số MỘT query GROUP BY cho cả tập người dùng).
     * Ví / Tiền chờ về / Tổng tiền hoàn dùng ĐÚNG định nghĩa của trang Quản lý người dùng
     * (Admin\UserController@index) để hai trang không lệch số.
     *
     * @param  Collection<int, object>  $rows
     */
    private function attachMoneyAndLinks(Collection $rows): void
    {
        $ids = $rows->pluck('user_id')->map(fn ($id) => (int) $id)->all();

        if ($ids === []) {
            return;
        }

        $wallet = User::query()->whereIn('id', $ids)->pluck('wallet_balance', 'id');

        // Tiền chờ về: hoa hồng của các dòng đơn chưa được cộng vào ví.
        $pending = AffiliateOrderItem::query()
            ->whereIn('user_id', $ids)
            ->whereNotIn('id', fn ($q) => $q->select('reference_id')
                ->from('wallet_transactions')
                ->where('reference_type', 'affiliate_order_item')
                ->where('type', WalletTransaction::TYPE_CASHBACK)
                ->where('status', WalletTransaction::STATUS_COMPLETED)
                ->whereNotNull('reference_id'))
            ->groupBy('user_id')
            ->selectRaw('user_id, COALESCE(SUM(cashback_amount), 0) as total')
            ->pluck('total', 'user_id');

        $cashback = WalletTransaction::query()
            ->whereIn('user_id', $ids)
            ->where('type', WalletTransaction::TYPE_CASHBACK)
            ->where('direction', WalletTransaction::DIRECTION_CREDIT)
            ->where('status', WalletTransaction::STATUS_COMPLETED)
            ->groupBy('user_id')
            ->selectRaw('user_id, SUM(amount) as total')
            ->pluck('total', 'user_id');

        // Chi tiêu AI: tiền phí AI ĐÃ TRỪ VÍ (nhập giao dịch thẻ + Sổ thu chi bằng giọng nói/ảnh) —
        // trừ ngay từng lượt (`gemini_usage_log`) và quyết toán theo tuần trước đây (`gemini_settlement`).
        // Lượt được miễn phí không trừ ví nên không tính.
        $aiSpend = WalletTransaction::query()
            ->whereIn('user_id', $ids)
            ->whereIn('reference_type', ['gemini_usage_log', 'gemini_settlement'])
            ->where('direction', WalletTransaction::DIRECTION_DEBIT)
            ->where('status', WalletTransaction::STATUS_COMPLETED)
            ->groupBy('user_id')
            ->selectRaw('user_id, SUM(amount) as total')
            ->pluck('total', 'user_id');

        // Link đã tạo: mọi link hoàn tiền người dùng đã tạo (mỗi lần dán link + tạo = 1 link).
        $links = LinkRequest::query()
            ->whereIn('user_id', $ids)
            ->groupBy('user_id')
            ->selectRaw('user_id, COUNT(*) as total')
            ->pluck('total', 'user_id');

        foreach ($rows as $row) {
            $id = (int) $row->user_id;
            $row->wallet = Decimal::money($wallet[$id] ?? '0');
            $row->pending = Decimal::money($pending[$id] ?? '0');
            $row->cashback = Decimal::money($cashback[$id] ?? '0');
            $row->ai_spend = Decimal::money($aiSpend[$id] ?? '0');
            $row->links = (int) ($links[$id] ?? 0);
        }
    }

    /**
     * Sắp xếp theo một cột, hoà thì theo user_id tăng dần (ổn định giữa các trang).
     * "Nhập gần nhất": người chưa nhập giao dịch luôn ở cuối, cả hai chiều.
     *
     * @param  Collection<int, object>  $rows
     */
    private function sorted(Collection $rows, string $column, bool $money, string $dir): Collection
    {
        $sign = $dir === 'desc' ? -1 : 1;

        return $rows->sort(function ($a, $b) use ($column, $money, $sign): int {
            $x = $a->{$column};
            $y = $b->{$column};

            if ($column === 'last_tx_at' && ($x === null || $y === null)) {
                $cmp = ($x === null) <=> ($y === null);

                return $cmp !== 0 ? $cmp : (int) $a->user_id <=> (int) $b->user_id;
            }

            $cmp = $money
                ? Decimal::compare((string) $x, (string) $y)
                : ($column === 'last_tx_at' ? strcmp((string) $x, (string) $y) : (int) $x <=> (int) $y);

            return $cmp !== 0 ? $sign * $cmp : (int) $a->user_id <=> (int) $b->user_id;
        })->values();
    }
}
