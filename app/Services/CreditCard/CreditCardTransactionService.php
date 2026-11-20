<?php

namespace App\Services\CreditCard;

use App\Models\CreditCard\Category;
use App\Models\CreditCard\StatementPeriod;
use App\Models\CreditCard\Transaction;
use App\Models\CreditCard\UserCard;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * CreditCardTransactionService — vòng đời giao dịch NHẬP TAY.
 *
 * ---------------------------------------------------------------------------
 * CASHBACK KHÔNG ĐƯỢC NHẬP TAY
 * ---------------------------------------------------------------------------
 * Không method nào nhận `cashback_*`. Cashback là hệ quả của pipeline:
 *
 *   Transaction::create(...)  →  CashbackRecordService::calculateTransaction()
 *
 * `calculateTransaction()` tự: (1) gắn `statement_period_id`, (2) chạy lại
 * TOÀN BỘ kỳ nếu kỳ còn `open`. Nhờ vậy RETROACTIVE tier luôn đúng khi tổng kỳ
 * đổi, mà không cần service này biết gì về tier/rule.
 *
 * ---------------------------------------------------------------------------
 * KỲ FINALIZED LÀ BẤT BIẾN
 * ---------------------------------------------------------------------------
 * Giao dịch nằm trong kỳ đã chốt không được sửa/xoá — kể cả khi người dùng là
 * chủ thẻ. Đây là bất biến lịch sử; muốn điều chỉnh phải mở lại kỳ (quy trình
 * riêng, có kiểm soát).
 *
 * Xoá giao dịch là SOFT-DELETE (`Transaction` dùng SoftDeletes), nên bản ghi
 * vẫn còn cho audit; nhưng nó rời khỏi phép tính vì query mặc định loại trashed.
 */
class CreditCardTransactionService
{
    /** Tiền tố `source_reference` của giao dịch nhập bằng ảnh có giờ phút ("anh@14:35"). */
    public const CAPTURED_TIME_PREFIX = 'anh@';

    public function __construct(
        private readonly StatementPeriodService $periods,
        private readonly CashbackRecordService $records,
        private readonly MccCategoryResolver $mccCategories,
    ) {}

    /**
     * Giao dịch của một thẻ, mới nhất trước.
     *
     * @param  array{period_id?:int|null, category_id?:int|null, from?:string|null, to?:string|null, keyword?:string|null}  $filters
     * @return Collection<int, Transaction>
     */
    public function listFor(UserCard $userCard, array $filters = []): Collection
    {
        return Transaction::query()
            ->where('user_card_id', $userCard->id)
            ->when(isset($filters['period_id']), fn ($query) => $query->inPeriod((int) $filters['period_id']))
            ->when(isset($filters['category_id']), fn ($query) => $query->where('category_id', (int) $filters['category_id']))
            ->when(! empty($filters['from']), fn ($query) => $query->whereDate('transaction_date', '>=', $filters['from']))
            ->when(! empty($filters['to']), fn ($query) => $query->whereDate('transaction_date', '<=', $filters['to']))
            ->when(! empty($filters['keyword']), function ($query) use ($filters): void {
                $needle = trim((string) $filters['keyword']);
                $query->where(function ($inner) use ($needle): void {
                    $inner->where('merchant', 'like', '%'.$needle.'%')
                        ->orWhere('note', 'like', '%'.$needle.'%');
                });
            })
            ->with(['category', 'statementPeriod'])
            ->orderByDesc('transaction_date')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * Lấy giao dịch và xác nhận nó thuộc user (qua thẻ).
     *
     * Giao dịch không lưu `user_id` trực tiếp, nên phải đi qua `userCard`. Đây
     * là lớp phòng thủ cuối — không tin bất kỳ id nào do caller truyền.
     */
    public function findOwned(int $transactionId, int $userId): Transaction
    {
        $transaction = Transaction::query()
            ->with(['userCard', 'statementPeriod', 'category'])
            ->whereKey($transactionId)
            ->first();

        // `userCard` null khi thẻ đã bị ẩn (soft delete) ⇒ coi như không tồn tại.
        if ($transaction === null || (int) $transaction->userCard?->user_id !== $userId) {
            throw new InvalidArgumentException('Giao dịch không tồn tại hoặc không thuộc về bạn.');
        }

        return $transaction;
    }

    /**
     * Thêm giao dịch nhập tay.
     *
     * @param  array{transaction_date:string, amount:mixed, category_id?:int|null, merchant?:string|null, posted_date?:string|null, note?:string|null}  $attributes
     */
    public function create(UserCard $userCard, array $attributes): Transaction
    {
        $this->assertCardUsable($userCard);

        $categoryId = $this->resolveCategoryId($userCard, $attributes['category_id'] ?? null);
        $mcc = MccEligibilityService::normalize($attributes['mcc'] ?? null);
        $byMcc = $this->categoryByMcc($userCard, $mcc, $categoryId, (bool) ($attributes['mcc_keep'] ?? false));

        return DB::connection('creditcard')->transaction(function () use ($userCard, $attributes, $mcc, $byMcc): Transaction {
            $transaction = Transaction::create([
                'user_card_id' => $userCard->id,
                'statement_period_id' => null,
                'transaction_date' => $this->parseDate($attributes['transaction_date'], 'transaction_date')->toDateString(),
                'posted_date' => $this->parseOptionalDate($attributes['posted_date'] ?? null, 'posted_date'),
                'amount' => $this->normalizeAmount($attributes['amount']),
                'merchant' => $this->nullableTrim($attributes['merchant'] ?? null),
                'mcc' => $mcc,
                'note' => $this->nullableTrim($attributes['note'] ?? null),
                ...$byMcc,
                'source' => Transaction::SOURCE_MANUAL,
                // Nhập bằng ảnh có giờ phút ⇒ ghi lại để lần sau phân biệt trùng theo giờ.
                'source_reference' => self::capturedTimeReference($attributes['captured_time'] ?? null),
            ]);

            // Gắn kỳ + tính cashback qua pipeline chuẩn.
            return $this->records->calculateTransaction($userCard, $transaction);
        });
    }

    /**
     * Sửa giao dịch nhập tay.
     *
     * Nếu ngày giao dịch đổi làm giao dịch rơi sang kỳ khác thì:
     *   - gỡ khỏi kỳ cũ (để tổng kỳ cũ hết tính nó),
     *   - gắn vào kỳ mới qua pipeline,
     *   - tính lại CẢ HAI kỳ.
     *
     * @param  array{transaction_date?:string, amount?:mixed, category_id?:int|null, merchant?:string|null, posted_date?:string|null, note?:string|null}  $attributes
     */
    public function update(int $userId, int $transactionId, array $attributes): Transaction
    {
        $transaction = $this->findOwned($transactionId, $userId);
        $this->assertMutable($transaction);

        $userCard = $transaction->userCard;
        $oldPeriodId = $transaction->statement_period_id;
        $dateChanged = array_key_exists('transaction_date', $attributes);

        return DB::connection('creditcard')->transaction(function () use ($transaction, $userCard, $attributes, $oldPeriodId, $dateChanged): Transaction {
            if ($dateChanged) {
                $transaction->transaction_date = $this->parseDate($attributes['transaction_date'], 'transaction_date')->toDateString();
            }

            if (array_key_exists('posted_date', $attributes)) {
                $transaction->posted_date = $this->parseOptionalDate($attributes['posted_date'], 'posted_date');
            }

            if (array_key_exists('amount', $attributes)) {
                $transaction->amount = $this->normalizeAmount($attributes['amount']);
            }

            $categoryChanged = array_key_exists('category_id', $attributes);
            $mccChanged = array_key_exists('mcc', $attributes);

            if ($categoryChanged || $mccChanged) {
                // Danh mục user muốn dùng: vừa chọn lại, hoặc danh mục họ chọn ban đầu
                // (trước khi hệ thống đổi theo MCC cũ), hoặc danh mục đang có.
                $chosen = $categoryChanged
                    ? $this->resolveCategoryId($userCard, $attributes['category_id'])
                    : ($transaction->user_category_id ?? $transaction->category_id);
                $mcc = $mccChanged ? MccEligibilityService::normalize($attributes['mcc']) : $transaction->mcc;

                $transaction->mcc = $mcc;
                $transaction->forceFill($this->categoryByMcc($userCard, $mcc, $chosen === null ? null : (int) $chosen));
            }

            if (array_key_exists('merchant', $attributes)) {
                $transaction->merchant = $this->nullableTrim($attributes['merchant']);
            }

            if (array_key_exists('note', $attributes)) {
                $transaction->note = $this->nullableTrim($attributes['note']);
            }

            // Đổi ngày ⇒ phải resolve lại kỳ. Ép về NULL để `calculateTransaction`
            // gắn lại theo basis mới thay vì giữ kỳ cũ.
            if ($dateChanged) {
                $transaction->statement_period_id = null;
            }

            $transaction->save();

            $transaction = $this->records->calculateTransaction($userCard, $transaction);

            // Kỳ cũ mất giao dịch này ⇒ phải tính lại để tổng/ cap đúng.
            $this->recalculateDetachedPeriod($userCard, $oldPeriodId, $transaction);

            return $transaction;
        });
    }

    /**
     * Xoá mềm giao dịch và tính lại kỳ chứa nó.
     */
    public function delete(int $userId, int $transactionId): void
    {
        $transaction = $this->findOwned($transactionId, $userId);
        $this->assertMutable($transaction);

        $userCard = $transaction->userCard;
        $period = $transaction->statementPeriod;

        DB::connection('creditcard')->transaction(function () use ($transaction, $userCard, $period): void {
            $transaction->delete();

            if ($period !== null && ! $period->isFinalized()) {
                $this->records->calculatePeriod($userCard, $period);
            }
        });
    }

    /**
     * Giao dịch đã tạo trước đó cho CÙNG một thao tác lưu (`submission_id`).
     *
     * Client sinh `submission_id` một lần khi mở form và giữ nguyên nó; nếu
     * người dùng double-click, hoặc mạng chậm khiến trình duyệt gửi lại, lần gọi
     * thứ hai sẽ trả chính giao dịch của lần đầu thay vì tạo thêm một giao dịch
     * (tiền thật — không được phép nhân đôi).
     *
     * @param  array<string, mixed>  $attributes
     */
    public function findSubmission(UserCard $userCard, array $attributes, ?string $submissionId): ?Transaction
    {
        if ($submissionId === null) {
            return null;
        }

        $cachedId = Cache::get($this->submissionCacheKey($userCard, $attributes, $submissionId));

        if ($cachedId === null) {
            return null;
        }

        return Transaction::query()
            ->with(['category', 'statementPeriod'])
            ->whereKey((int) $cachedId)
            ->first();
    }

    /**
     * Ghi nhớ giao dịch đã tạo cho một `submission_id` (TTL đủ ngắn để không phình
     * cache, đủ dài để bắt mọi lần gửi lại của cùng một thao tác).
     *
     * @param  array<string, mixed>  $attributes
     */
    public function rememberSubmission(UserCard $userCard, array $attributes, ?string $submissionId, Transaction $transaction): void
    {
        if ($submissionId === null) {
            return;
        }

        Cache::put(
            $this->submissionCacheKey($userCard, $attributes, $submissionId),
            $transaction->id,
            now()->addMinutes(15),
        );
    }

    /**
     * Giao dịch CÓ KHẢ NĂNG TRÙNG với dữ liệu đang chuẩn bị lưu.
     *
     * Tiêu chí: CÙNG thẻ + CÙNG ngày + CÙNG số tiền (theo VND THÔ, không làm tròn
     * theo đơn vị hiển thị) + CÙNG danh mục (null khớp null). Giao dịch đã xoá mềm
     * KHÔNG tính. KHÔNG so ghi chú: người dùng có thể ghi chú khác nhau cho hai
     * khoản chi giống nhau và vẫn là trùng tiền.
     *
     * @param  array<string, mixed>  $attributes
     * @return Collection<int, Transaction>
     */
    public function findDuplicates(UserCard $userCard, array $attributes): Collection
    {
        $date = $this->parseDate($attributes['transaction_date'], 'transaction_date')->toDateString();
        $amount = $this->normalizeAmount($attributes['amount']);
        $categoryId = $this->comparableCategoryId($attributes['category_id'] ?? null);
        $timeReference = self::capturedTimeReference($attributes['captured_time'] ?? null);

        $candidates = Transaction::query()
            ->where('user_card_id', $userCard->id)
            ->whereDate('transaction_date', $date)
            ->where('amount', $amount)
            ->when(
                $categoryId === null,
                fn ($query) => $query->whereNull('category_id'),
                fn ($query) => $query->where('category_id', $categoryId),
            )
            ->with('category')
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        // Nhập bằng ảnh có giờ phút: giao dịch đã có mang giờ phút KHÁC là hai giao dịch khác
        // nhau ⇒ không coi là trùng. Giao dịch không có giờ (nhập tay) vẫn cảnh báo như cũ.
        if ($timeReference === null) {
            return $candidates;
        }

        return $candidates
            ->filter(fn (Transaction $t): bool => ! self::isCapturedTimeReference($t->source_reference)
                || $t->source_reference === $timeReference)
            ->values();
    }

    /**
     * Trong tập nghi trùng, giao dịch ghi ĐÚNG giờ phút của dòng đang nhập bằng ảnh — tức chính
     * giao dịch đó đã được nhập từ ảnh trước. Luồng ảnh bỏ qua dòng này thay vì lưu lần hai.
     *
     * @param  Collection<int, Transaction>  $duplicates
     * @param  array<string, mixed>  $attributes
     */
    public function sameMinuteDuplicate(Collection $duplicates, array $attributes): ?Transaction
    {
        $timeReference = self::capturedTimeReference($attributes['captured_time'] ?? null);

        return $timeReference === null
            ? null
            : $duplicates->first(fn (Transaction $t): bool => $t->source_reference === $timeReference);
    }

    /** Giờ phút từ ảnh lưu ở `source_reference` dạng "anh@HH:MM"; null khi không có giờ. */
    public static function capturedTimeReference(?string $time): ?string
    {
        return $time !== null && preg_match('/^\d{2}:\d{2}$/', $time) === 1
            ? self::CAPTURED_TIME_PREFIX.$time
            : null;
    }

    private static function isCapturedTimeReference(?string $reference): bool
    {
        return $reference !== null && str_starts_with($reference, self::CAPTURED_TIME_PREFIX);
    }

    /**
     * Token HMAC gắn với ĐÚNG tập trùng hiện tại. Client phải gửi lại token này
     * để xác nhận "vẫn lưu"; nếu dữ liệu đổi giữa chừng (một giao dịch bị xoá,
     * thêm giao dịch mới…) token đổi và server yêu cầu xác nhận lại.
     *
     * @param  array<string, mixed>  $attributes
     * @param  Collection<int, Transaction>  $duplicates
     */
    public function duplicateToken(UserCard $userCard, array $attributes, Collection $duplicates): string
    {
        $fingerprint = [
            'card' => (int) $userCard->id,
            'date' => $this->parseDate($attributes['transaction_date'], 'transaction_date')->toDateString(),
            'amount' => $this->normalizeAmount($attributes['amount']),
            'category_id' => $this->comparableCategoryId($attributes['category_id'] ?? null),
            'duplicates' => $duplicates->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->sort()
                ->values()
                ->all(),
        ];

        return hash_hmac('sha256', json_encode($fingerprint), (string) config('app.key'));
    }

    /**
     * Khoá cache chống double-submit: tách theo user + `submission_id` + vân tay
     * payload, nên đổi bất kỳ field nào là một thao tác MỚI (không bị chặn nhầm).
     *
     * @param  array<string, mixed>  $attributes
     */
    private function submissionCacheKey(UserCard $userCard, array $attributes, string $submissionId): string
    {
        $fingerprint = json_encode([
            'card' => (int) $userCard->id,
            'date' => (string) ($attributes['transaction_date'] ?? ''),
            'amount' => (string) ($attributes['amount'] ?? ''),
            'category_id' => $this->comparableCategoryId($attributes['category_id'] ?? null),
            'merchant' => $this->nullableTrim($attributes['merchant'] ?? null),
            'note' => $this->nullableTrim($attributes['note'] ?? null),
        ]);

        return 'cc.tx.submit:'.$userCard->user_id.':'.$submissionId.':'.hash('sha256', (string) $fingerprint);
    }

    /** Danh mục so sánh: chuỗi rỗng/rỗng ⇒ `null` (khớp với giao dịch không danh mục). */
    private function comparableCategoryId(mixed $categoryId): ?int
    {
        if ($categoryId === null || $categoryId === '') {
            return null;
        }

        return (int) $categoryId;
    }

    /**
     * Danh mục của giao dịch phải nằm trong tập user được chọn (hệ thống + riêng
     * của họ). Không cho gán vào danh mục của user khác.
     */
    private function resolveCategoryId(UserCard $userCard, mixed $categoryId): ?int
    {
        if ($categoryId === null || $categoryId === '') {
            return null;
        }

        $exists = Category::query()
            ->selectableBy((int) $userCard->user_id)
            ->whereKey((int) $categoryId)
            ->exists();

        if (! $exists) {
            throw new InvalidArgumentException('Danh mục không tồn tại hoặc không thuộc quyền sử dụng của bạn.');
        }

        return (int) $categoryId;
    }

    /**
     * Có cần hỏi user trước khi lưu không: MCC lệch với danh mục đã chọn (hệ thống sẽ đổi
     * danh mục), hoặc MCC không có trong bảng ánh xạ của thẻ. CHỈ đọc, không ghi gì.
     * Null ⇒ không có MCC / MCC khớp / thẻ chưa có bảng ánh xạ.
     *
     * @return array{status: string, mcc: string, chosen_category: array{id:int, name:string}|null, target_category: array{id:int, name:string}|null, message: string}|null
     */
    public function mccConfirmation(UserCard $userCard, array $attributes): ?array
    {
        $mcc = MccEligibilityService::normalize($attributes['mcc'] ?? null);

        if ($mcc === null) {
            return null;
        }

        $chosenId = $this->resolveCategoryId($userCard, $attributes['category_id'] ?? null);
        $resolved = $this->mccCategories->resolve($this->mccCategories->templateIdFor($userCard), $mcc, $chosenId);

        if (! in_array($resolved['status'], [MccCategoryResolver::CHANGED, MccCategoryResolver::OTHER, MccCategoryResolver::UNMAPPED], true)) {
            return null;
        }

        $names = Category::query()
            ->whereIn('id', array_filter([$chosenId, $resolved['category_id']]))
            ->pluck('name', 'id');
        $pack = fn (?int $id): ?array => $id === null || ! isset($names[$id]) ? null : ['id' => $id, 'name' => (string) $names[$id]];
        $chosen = $pack($chosenId);
        $target = $pack($resolved['category_id']);

        $message = match ($resolved['status']) {
            MccCategoryResolver::CHANGED => 'Theo chính sách ngân hàng của thẻ này, MCC '.$mcc.' thuộc danh mục "'.($target['name'] ?? '').'"'
                .($chosen === null ? '' : ', không phải "'.$chosen['name'].'"').'. Hệ thống sẽ chuyển giao dịch sang "'.($target['name'] ?? '').'".',
            MccCategoryResolver::OTHER => 'MCC '.$mcc.' không thuộc danh mục hoàn tiền nào của thẻ. Hệ thống sẽ xếp giao dịch vào "'.($target['name'] ?? '').'".',
            default => 'MCC '.$mcc.' không có trong danh mục hoàn tiền của thẻ. Nếu vẫn lưu với danh mục "'.($chosen['name'] ?? '').'", ngân hàng có thể chỉ hoàn theo mức danh mục còn lại.',
        };

        return [
            'status' => $resolved['status'],
            'mcc' => $mcc,
            'chosen_category' => $chosen,
            'target_category' => $target,
            'message' => $message,
        ];
    }

    /**
     * Danh mục cuối cùng của giao dịch sau khi đối chiếu MCC với bảng ánh xạ của chính
     * sách thẻ (MccCategoryResolver). `user_category_id` chỉ ghi khi hệ thống đổi danh mục.
     *
     * `$keepChosen` = user bấm "Giữ danh mục bạn chọn" ở popup: MCC lệch (sẽ bị đổi danh
     * mục) nhưng vẫn lưu theo danh mục đã chọn, đánh dấu `user_kept` để hiện lưu ý.
     *
     * @return array{category_id: int|null, user_category_id: int|null, mcc_resolution: string|null}
     */
    private function categoryByMcc(UserCard $userCard, ?string $mcc, ?int $chosenCategoryId, bool $keepChosen = false): array
    {
        $resolved = $this->mccCategories->resolve(
            $mcc === null ? null : $this->mccCategories->templateIdFor($userCard),
            $mcc,
            $chosenCategoryId,
        );

        if ($keepChosen && $chosenCategoryId !== null
            && in_array($resolved['status'], [MccCategoryResolver::CHANGED, MccCategoryResolver::OTHER], true)) {
            return [
                'category_id' => $chosenCategoryId,
                'user_category_id' => null,
                'mcc_resolution' => MccCategoryResolver::USER_KEPT,
            ];
        }

        $changed = $resolved['category_id'] !== $chosenCategoryId;

        return [
            'category_id' => $resolved['category_id'],
            'user_category_id' => $changed ? $chosenCategoryId : null,
            // Thẻ chưa có bảng ánh xạ ⇒ để NULL: engine giữ cách tính cũ theo hồ sơ MCC, và
            // `credit-card:mcc-recategorize` xử lý lại khi bảng ánh xạ đã được tạo.
            'mcc_resolution' => $resolved['status'] === MccCategoryResolver::NONE ? null : $resolved['status'],
        ];
    }

    private function recalculateDetachedPeriod(UserCard $userCard, ?int $oldPeriodId, Transaction $transaction): void
    {
        if ($oldPeriodId === null || (int) $transaction->statement_period_id === (int) $oldPeriodId) {
            return;
        }

        $oldPeriod = StatementPeriod::query()->whereKey($oldPeriodId)->first();

        if ($oldPeriod !== null && ! $oldPeriod->isFinalized()) {
            $this->records->calculatePeriod($userCard, $oldPeriod);
        }
    }

    private function assertCardUsable(UserCard $userCard): void
    {
        if ($userCard->isClosed()) {
            throw new LogicException('Thẻ đã đóng nên không thêm được giao dịch.');
        }
    }

    private function assertMutable(Transaction $transaction): void
    {
        $period = $transaction->statementPeriod;

        if ($period !== null && $period->isFinalized()) {
            throw new LogicException('Kỳ sao kê đã chốt nên giao dịch không được sửa hoặc xoá.');
        }
    }

    private function normalizeAmount(mixed $value): string
    {
        if ($value === null || $value === '') {
            throw new InvalidArgumentException('Số tiền giao dịch không được để trống.');
        }

        $amount = (float) $value;

        if ($amount === 0.0) {
            throw new InvalidArgumentException('Số tiền giao dịch phải khác 0.');
        }

        return number_format($amount, 2, '.', '');
    }

    private function parseDate(mixed $value, string $field): CarbonImmutable
    {
        $date = $this->parseOptionalDate($value, $field);

        if ($date === null) {
            throw new InvalidArgumentException("{$field} không hợp lệ (cần định dạng Y-m-d).");
        }

        return $date;
    }

    private function parseOptionalDate(mixed $value, string $field): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return CarbonImmutable::instance($value)->startOfDay();
        }

        // App bật Carbon strict mode nên phải kiểm tra format trước, không dựa
        // vào việc `parse()` trả false.
        $value = trim((string) $value);

        if (! CarbonImmutable::hasFormat($value, 'Y-m-d')) {
            throw new InvalidArgumentException("{$field} không hợp lệ (cần định dạng Y-m-d).");
        }

        return CarbonImmutable::createFromFormat('Y-m-d', $value)->startOfDay();
    }

    private function nullableTrim(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
