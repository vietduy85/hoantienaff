<?php

namespace App\Services\CreditCard;

use App\Models\CreditCard\CashCategory;
use App\Models\CreditCard\CashEntry;
use App\Support\CreditCard\Decimal;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Sổ thu chi: khoản thu/chi KHÔNG qua thẻ. Độc lập với giao dịch thẻ và engine hoàn tiền.
 *
 * Mọi thao tác scope theo `$userId`; id của người khác coi như không tồn tại. Tổng tính
 * bằng SUM trong DB (không nạp hết dòng) rồi chuẩn hóa bằng `Decimal`; tháng là khoảng
 * nửa mở `[đầu tháng, đầu tháng sau)`. Danh sách chỉ lấy tối đa `LIST_LIMIT` dòng mới nhất.
 */
class CashBookService
{
    public const LIST_LIMIT = 300;

    /** Trần một khoản: đủ cho mọi khoản thu chi cá nhân, chặn nhập nhầm thừa số 0. */
    public const MAX_AMOUNT = '999999999999.99';

    /**
     * Tổng hợp một tháng ("YYYY-MM"; sai định dạng ⇒ tháng hiện tại).
     *
     * @return array{
     *   month: string, income: string, expense: string, balance: string,
     *   by_category: array{income: list<array{category_id: ?int, name: string, total: string}>, expense: list<array{category_id: ?int, name: string, total: string}>},
     *   entries: list<array<string, mixed>>, truncated: bool
     * }
     */
    public function month(int $userId, ?string $month = null): array
    {
        $start = $this->monthStart($month);
        $end = $start->addMonth();

        $base = fn () => CashEntry::query()->where('user_id', $userId)
            ->where('entry_date', '>=', $start->toDateString())
            ->where('entry_date', '<', $end->toDateString());

        $names = CashCategory::query()->pluck('name', 'id');
        $totals = ['income' => '0.00', 'expense' => '0.00'];
        $by = ['income' => [], 'expense' => []];

        $rows = $base()->selectRaw('type, category_id, SUM(amount) as total')->groupBy('type', 'category_id')->get();

        foreach ($rows as $row) {
            if (! isset($totals[$row->type])) {
                continue;
            }

            $sum = Decimal::money($row->total);
            $totals[$row->type] = Decimal::add($totals[$row->type], $sum);
            $by[$row->type][] = [
                'category_id' => $row->category_id === null ? null : (int) $row->category_id,
                'name' => $row->category_id === null ? 'Chưa phân loại' : (string) ($names[$row->category_id] ?? 'Danh mục đã xóa'),
                'total' => $sum,
            ];
        }

        foreach ($by as $type => $list) {
            usort($list, fn (array $a, array $b): int => Decimal::compare($b['total'], $a['total']));
            $by[$type] = $list;
        }

        $entries = $base()->orderByDesc('entry_date')->orderByDesc('id')->limit(self::LIST_LIMIT + 1)->get();
        $truncated = $entries->count() > self::LIST_LIMIT;

        return [
            'month' => $start->format('Y-m'),
            'income' => $totals['income'],
            'expense' => $totals['expense'],
            'balance' => Decimal::subtract($totals['income'], $totals['expense']),
            'by_category' => $by,
            'entries' => $entries->take(self::LIST_LIMIT)->map(fn (CashEntry $e): array => $this->present($e, $names))->values()->all(),
            'truncated' => $truncated,
        ];
    }

    /** @return array{income: list<array{id: int, name: string}>, expense: list<array{id: int, name: string}>} */
    public function categories(): array
    {
        $out = ['income' => [], 'expense' => []];

        foreach (CashCategory::query()->where('is_active', true)->orderBy('sort_order')->get() as $c) {
            if (isset($out[$c->kind])) {
                $out[$c->kind][] = ['id' => (int) $c->id, 'name' => (string) $c->name];
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $data type, amount, entry_date, category_id?, merchant?, note? */
    public function create(int $userId, array $data): CashEntry
    {
        return CashEntry::query()->create(['user_id' => $userId] + $this->clean($data));
    }

    /** @param array<string, mixed> $data */
    public function update(int $userId, int $entryId, array $data): CashEntry
    {
        $entry = $this->owned($userId, $entryId);
        $entry->update($this->clean($data));

        return $entry->refresh();
    }

    public function delete(int $userId, int $entryId): void
    {
        $this->owned($userId, $entryId)->delete();
    }

    private function owned(int $userId, int $entryId): CashEntry
    {
        $entry = CashEntry::query()->where('user_id', $userId)->whereKey($entryId)->first();

        if ($entry === null) {
            throw new InvalidArgumentException('Không tìm thấy khoản thu chi.');
        }

        return $entry;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function clean(array $data): array
    {
        $type = (string) ($data['type'] ?? '');

        if (! in_array($type, [CashCategory::KIND_INCOME, CashCategory::KIND_EXPENSE], true)) {
            throw new InvalidArgumentException('Loại phải là thu hoặc chi.');
        }

        $raw = trim((string) ($data['amount'] ?? ''));

        if (! preg_match('/^\d{1,12}(\.\d{1,2})?$/', $raw)) {
            throw new InvalidArgumentException('Số tiền không hợp lệ.');
        }

        $amount = Decimal::money($raw);

        if (! Decimal::isPositive($amount) || Decimal::compare($amount, self::MAX_AMOUNT) > 0) {
            throw new InvalidArgumentException('Số tiền phải lớn hơn 0 và không quá '.number_format((float) self::MAX_AMOUNT, 0, ',', '.').'.');
        }

        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', (string) ($data['entry_date'] ?? ''));
        } catch (\Throwable) {
            $date = false;
        }

        if (! $date || $date->format('Y-m-d') !== (string) $data['entry_date']) {
            throw new InvalidArgumentException('Ngày không hợp lệ.');
        }

        $categoryId = ($data['category_id'] ?? null) === null || $data['category_id'] === '' ? null : (int) $data['category_id'];

        if ($categoryId !== null) {
            $ok = CashCategory::query()->whereKey($categoryId)->where('kind', $type)->where('is_active', true)->exists();

            if (! $ok) {
                throw new InvalidArgumentException('Danh mục không hợp lệ cho loại '.($type === 'income' ? 'thu' : 'chi').'.');
            }
        }

        return [
            'type' => $type,
            'amount' => $amount,
            'entry_date' => $date->toDateString(),
            'category_id' => $categoryId,
            'merchant' => $this->text($data['merchant'] ?? null, 150),
            'note' => $this->text($data['note'] ?? null, 500),
        ];
    }

    private function text(mixed $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    private function monthStart(?string $month): CarbonImmutable
    {
        if ($month !== null && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            return CarbonImmutable::createFromFormat('!Y-m', $month);
        }

        return CarbonImmutable::now()->startOfMonth();
    }

    /** @param \Illuminate\Support\Collection<int|string, string> $names */
    private function present(CashEntry $e, $names): array
    {
        return [
            'id' => (int) $e->id,
            'type' => $e->type,
            'amount' => Decimal::money($e->amount),
            'entry_date' => $e->entry_date->format('Y-m-d'),
            'category_id' => $e->category_id,
            'category_name' => $e->category_id === null ? null : (string) ($names[$e->category_id] ?? null),
            'merchant' => $e->merchant,
            'note' => $e->note,
        ];
    }
}
