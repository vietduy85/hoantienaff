<?php

namespace App\Http\Controllers\CreditCard;

use App\Http\Controllers\Controller;
use App\Models\CreditCard\Category;
use App\Models\CreditCard\StatementPeriod;
use App\Models\CreditCard\Transaction;
use App\Models\CreditCard\UserCard;
use App\Services\CreditCard\CategoryService;
use App\Services\CreditCard\CreditCardOverviewPageService;
use App\Services\CreditCard\CreditCardOverviewService;
use App\Services\CreditCard\CreditCardTransactionService;
use App\Services\CreditCard\StatementPeriodService;
use App\Services\CreditCard\UserCardService;
use App\Support\CreditCard\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * Trang lịch sử giao dịch của MỘT thẻ — /thetindung/the/{userCard}/giao-dich.
 *
 * Trang này chỉ ĐỌC và SỬA. Việc thêm giao dịch nằm ở Tổng quan (form nhập tay
 * ngay trên trang) nên người dùng không phải rời trang tổng quan để ghi một khoản
 * chi — đó là luồng dùng nhiều nhất trên điện thoại.
 *
 * Phạm vi dữ liệu: mọi truy vấn đều khoá theo `user_card_id` đã resolve từ
 * `auth()->id()`; không nhận `user_id` từ request. Thẻ của user khác trả 404
 * (`findOwned()`), không lộ ra việc id tồn tại.
 *
 * Sửa giao dịch dùng lại API `credit-cards.api.transactions.update` — tức là
 * `UpdateTransactionRequest` + `CreditCardTransactionService::update()`: chuyển
 * kỳ sao kê nếu ngày đổi kỳ, tính lại cashback và recalculate cả kỳ cũ lẫn kỳ
 * mới trong một transaction. Trang KHÔNG tự tính lại cashback (§8/§9).
 */
class TransactionHistoryController extends Controller
{
    use AuthorizesRequests;

    /** Số giao dịch mỗi trang. */
    private const PER_PAGE = 25;

    /** Kiểu sắp xếp danh sách (khoá ở query `sort`) ⇒ nhãn hiển thị. */
    private const SORTS = [
        'newest' => 'Mới nhất',
        'oldest' => 'Cũ nhất',
        'amount_desc' => 'Số tiền lớn nhất',
        'amount_asc' => 'Số tiền nhỏ nhất',
    ];

    public function __construct(
        private readonly UserCardService $cards,
        private readonly CreditCardTransactionService $transactions,
        private readonly CategoryService $categories,
        private readonly CreditCardOverviewService $overview,
        private readonly StatementPeriodService $periodService,
        private readonly CreditCardOverviewPageService $overviewPage,
    ) {}

    public function index(Request $request, string $userCard): View
    {
        $userId = (int) $request->user()->id;

        // `findOwned()` ném `InvalidArgumentException` để chặn ở tầng service. Ở
        // đây — một TRANG HTML — biến nó thành 404: không lộ ra việc id tồn tại và
        // không trả trang lỗi 500 cho người dùng gõ nhầm đường dẫn.
        try {
            $card = $this->cards->findOwned((int) $userCard, $userId);
        } catch (InvalidArgumentException) {
            abort(404);
        }

        $this->authorize('view', $card);

        // Kỳ và danh mục dùng cho bộ lọc + form sửa. Nạp trước để validate bằng
        // `Rule::in()` CHÍNH THẺ NÀY.
        //
        // Cố tình KHÔNG dùng `Rule::exists('credit_card_statement_periods')`:
        // module nằm trên connection `creditcard`, còn rule của Laravel chạy trên
        // connection mặc định — sẽ tra nhầm bảng (hoặc không có bảng) và mọi
        // filter hợp lệ sẽ bị từ chối.
        $periods = StatementPeriod::query()
            ->where('user_card_id', $card->id)
            ->orderByDesc('period_start')
            ->get();

        $categories = $this->categories->selectableFor($userId)
            ->map(fn (Category $category): array => [
                'id' => (int) $category->id,
                'name' => $category->name,
                'scope' => $category->scope,
            ])
            ->values()
            ->all();

        // Validate ngay tại cửa sổ: mọi giá trị lọc đi thẳng vào truy vấn. `keyword`
        // bind an toàn nên chỉ cần giới hạn độ dài.
        $validated = $request->validate([
            'period_id' => ['nullable', 'integer', Rule::in($periods->pluck('id')->all())],
            'category_id' => ['nullable', Rule::in(array_column($categories, 'id'))],
            'keyword' => ['nullable', 'string', 'max:100'],
            'sort' => ['nullable', Rule::in(array_keys(self::SORTS))],
        ]);

        $sort = $validated['sort'] ?? 'newest';
        unset($validated['sort']);

        // Mặc định xem KỲ HIỆN TẠI. Chỉ khi URL không có `period_id`: chọn "Tất cả kỳ" gửi
        // `period_id=` (rỗng) ⇒ vẫn xem toàn bộ. Kỳ hiện tại chưa có bản ghi (chưa giao dịch
        // nào) ⇒ không có gì để lọc, giữ "Tất cả kỳ".
        if (! $request->has('period_id')) {
            $currentStart = $this->periodService->currentBoundaries($card)[0]->toDateString();
            $current = $periods->first(fn (StatementPeriod $period): bool => $period->period_start?->toDateString() === $currentStart);

            if ($current !== null) {
                $validated['period_id'] = (int) $current->id;
            }
        }

        // `validate()` trả về cả khoá rỗng; bỏ đi để `listFor()` không áp bộ
        // lọc rỗng (`isset()` trên `null` vẫn là true).
        $filters = array_filter($validated, fn ($value): bool => $value !== null && $value !== '');

        $all = $this->sorted($this->transactions->listFor($card, $filters), $sort);

        // `listFor()` trả Collection (dùng chung với API JSON nên không đổi kiểu
        // trả về), nên phân trang bằng `forPage()` thay vì `paginate()`. Phạm vi
        // chỉ một thẻ nên kích thước bộ nhớ ở đây chấp nhận được.
        $page = max(1, $request->integer('page', 1));
        $total = $all->count();
        $pageTransactions = $all->forPage($page, self::PER_PAGE)->values();

        // Hoàn tiền DỰ KIẾN của kỳ hiện tại — cùng số với Tổng quan: theo bậc của mức mong
        // muốn chi tiêu và coi như đã đạt mọi điều kiện (chi tối thiểu, điều kiện đặc biệt).
        // Chỉ để HIỂN THỊ, không ghi vào snapshot.
        $estimates = $this->overview->expectedByTransaction($userId, (int) $card->id);

        return view('credit-card.transactions', [
            'card' => $card,
            // Dữ liệu đã present sẵn cho Alpine: form sửa mở tức thì không cần
            // gọi mạng (ưu tiên mạng yếu) — vẫn render server-side bên dưới.
            'rows' => $pageTransactions->map(fn (Transaction $t): array => $this->present($t, $estimates[(int) $t->id] ?? null))->values()->all(),
            'goals' => $this->goals($userId, (int) $card->id, $this->pastPeriodStart($card, $periods, $filters)),
            'total' => $total,
            'page' => $page,
            'lastPage' => max(1, (int) ceil($total / self::PER_PAGE)),
            'periods' => $periods,
            'categories' => $categories,
            'filters' => $filters,
            'sort' => $sort,
            'sorts' => self::SORTS,
            'summary' => $this->summary($all, $estimates),
        ]);
    }

    /**
     * Khối tổng kết đầu trang, tính trên TOÀN BỘ giao dịch khớp bộ lọc (không chỉ trang
     * đang xem). Hoàn tiền = số DỰ KIẾN của từng giao dịch ({@see displayedCashback()}):
     * kỳ hiện tại theo mục tiêu, kỳ khác là snapshot engine đã ghi. Không ghi gì vào DB.
     *
     * @param  Collection<int, Transaction>  $transactions
     * @param  array<int, string>  $estimates
     * @return array{spend: string, cashback: string}
     */
    private function summary(Collection $transactions, array $estimates): array
    {
        $spend = '0.00';
        $cashback = '0.00';

        foreach ($transactions as $transaction) {
            $spend = Decimal::add($spend, (string) $transaction->amount);
            $cashback = Decimal::add($cashback, $this->displayedCashback($transaction, $estimates[(int) $transaction->id] ?? null) ?? '0');
        }

        return ['spend' => $spend, 'cashback' => $cashback];
    }

    /**
     * Số dự kiến chỉ thay snapshot khi LỚN HƠN nó — tức là còn mục tiêu chưa đạt nên engine
     * chưa ghi đủ (chưa đạt chi tối thiểu / điều kiện đặc biệt / bậc của mức mong muốn).
     * Ngược lại giữ snapshot. `null` ⇒ không có số nào để hiện.
     */
    private function pendingEstimate(Transaction $transaction, ?string $estimate): ?string
    {
        if ($estimate === null) {
            return null;
        }

        $recorded = Decimal::money($transaction->cashback_amount_snapshot ?? '0');

        return Decimal::compare($estimate, $recorded) > 0 ? $estimate : null;
    }

    private function displayedCashback(Transaction $transaction, ?string $estimate): ?string
    {
        return $this->pendingEstimate($transaction, $estimate)
            ?? ($transaction->cashback_amount_snapshot === null ? null : (string) $transaction->cashback_amount_snapshot);
    }

    /**
     * "Đạt mục tiêu x/y" của KỲ HIỆN TẠI: mức mong muốn chi tiêu (người dùng đặt) + chi tiêu
     * tối thiểu và điều kiện đặc biệt (chính sách thẻ). Lấy nguyên từ payload thẻ của Tổng
     * quan để hai màn cùng một kết quả.
     *
     * @return array{items: list<array{label: string, spent: string, target: string, met: bool, short: string}>, met: int, total: int}
     */
    private function goals(int $userId, int $cardId, ?CarbonImmutable $asOf = null): array
    {
        $payload = collect($this->overviewPage->forUser($userId, null, null, $asOf)['data']['cards'] ?? [])
            ->firstWhere('id', $cardId);

        $items = [];

        if ($payload !== null && $payload['target'] !== null) {
            $spent = $payload['spend']['spent'];
            $target = $payload['target'];
            $items[] = [
                'label' => 'Mong muốn chi tiêu',
                'spent' => $spent,
                'target' => $target,
                'met' => Decimal::compare($spent, $target) >= 0,
                'short' => Decimal::clampZero(Decimal::subtract($target, $spent)),
            ];
        }

        foreach ($payload['policy_rows'] ?? [] as $row) {
            $items[] = [
                'label' => $row['label'],
                'spent' => $row['spent'],
                'target' => $row['target'],
                'met' => (bool) $row['met'],
                'short' => $row['short'],
            ];
        }

        return [
            'items' => $items,
            'met' => count(array_filter($items, fn (array $item): bool => $item['met'])),
            'total' => count($items),
            // null = kỳ hiện tại; còn lại là ngày đầu của kỳ đã qua đang xem.
            'as_of' => $asOf,
        ];
    }

    /**
     * Người dùng chọn một kỳ ĐÃ QUA ⇒ mục tiêu/điều kiện tính theo kỳ đó (user chốt
     * 02/12/2026), không hiện kỳ hiện tại. Kỳ hiện tại hoặc "Tất cả kỳ" ⇒ null.
     *
     * @param  Collection<int, StatementPeriod>  $periods
     * @param  array<string, mixed>  $filters
     */
    private function pastPeriodStart(UserCard $card, Collection $periods, array $filters): ?CarbonImmutable
    {
        if (! isset($filters['period_id'])) {
            return null;
        }

        $period = $periods->firstWhere('id', (int) $filters['period_id']);
        $start = $period?->period_start;

        if ($start === null) {
            return null;
        }

        $start = CarbonImmutable::parse($start->toDateString());
        $currentStart = $this->periodService->currentBoundaries($card)[0]->toDateString();

        return $start->toDateString() === $currentStart ? null : $start;
    }

    /**
     * `listFor()` đã xếp mới nhất trước (ngày, rồi id); các kiểu khác xếp lại trên
     * Collection trước khi phân trang. Tiền so bằng bcmath, không ép float.
     *
     * @param  Collection<int, Transaction>  $transactions
     * @return Collection<int, Transaction>
     */
    private function sorted(Collection $transactions, string $sort): Collection
    {
        return match ($sort) {
            'oldest' => $transactions->reverse()->values(),
            'amount_desc' => $transactions->sort(fn (Transaction $a, Transaction $b): int => bccomp((string) $b->amount, (string) $a->amount, 2))->values(),
            'amount_asc' => $transactions->sort(fn (Transaction $a, Transaction $b): int => bccomp((string) $a->amount, (string) $b->amount, 2))->values(),
            default => $transactions,
        };
    }

    /**
     * Một dòng lịch sử cho Alpine.
     *
     * Tiền gửi dạng CHUỖI (không ép float) để không mất chính xác khi đi qua JSON;
     * client chỉ định dạng, KHÔNG cộng trừ gì.
     *
     * `editable` chỉ để hiện lý do trên UI — quyền thật do `TransactionPolicy`
     * chặn lại ở server (kỳ đã chốt thì sửa cũng không đi qua được).
     *
     * @return array<string, mixed>
     */
    private function present(Transaction $transaction, ?string $estimate = null): array
    {
        // Eager-load sẵn ở `listFor()`; `loadMissing()` chỉ là chốt an toàn để
        // không N+1 nếu đường gọi khác quên eager (không query lại khi đã nạp).
        $transaction->loadMissing('category');

        $period = $transaction->statementPeriod;

        return [
            'id' => (int) $transaction->id,
            'transaction_date' => $transaction->transaction_date?->toDateString(),
            'amount' => (string) $transaction->amount,
            'category_id' => $transaction->category_id === null ? null : (int) $transaction->category_id,
            // Tên danh mục để HIỂN THỊ ngay trên dòng — trước đây row chỉ có
            // `category_id` nên view không in ra được tên.
            'category_name' => $transaction->category?->name,
            'note' => $transaction->note,
            'cashback_amount' => $transaction->cashback_amount_snapshot === null
                ? null
                : (string) $transaction->cashback_amount_snapshot,
            // Có khi số DỰ KIẾN (theo mục tiêu, coi như đạt mọi điều kiện) lớn hơn tiền engine
            // đã ghi — còn mục tiêu chưa đạt. Chỉ để hiển thị, không phải tiền đã ghi.
            'estimated_cashback' => $this->pendingEstimate($transaction, $estimate),
            'ineligible_reason' => $transaction->ineligible_reason,
            'ineligible_notice' => $transaction->ineligibleNotice(),
            // ⚠ MCC làm mất/giảm cashback — hiện kèm lý do trên dòng giao dịch.
            'mcc_warning' => $transaction->mccWarning(),
            // Kỳ đã chốt ⇒ đã vào bảng kê đã trả, để nguyên.
            'editable' => ! ($period !== null && $period->isFinalized()),
        ];
    }
}
