<?php

namespace App\Services\CreditCard;

use App\Models\CreditCard\Category;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Ba danh mục hệ thống đặc biệt (19/11/2026), nhận diện bằng slug:
 *
 *   Chi tiêu khác                 → không có rule riêng ⇒ engine tự rơi vào "Danh mục còn lại".
 *   Chi tiêu không hoàn tiền      → không hoàn, VẪN tính vào doanh số (tổng chi kỳ, mốc tối thiểu, bậc).
 *   Chi tiêu không tính doanh số  → không hoàn, KHÔNG tính vào doanh số.
 *
 * Đăng ký `scoped` trong container ⇒ mỗi request/job một bản, tra DB tối đa một lần.
 * CashbackCalculator vẫn không truy vấn DB: cờ được gắn sẵn vào TransactionLine.
 */
class SpendCategoryTreatment
{
    public const SLUG_OTHER = 'chi-tieu-khac';

    public const SLUG_NO_CASHBACK = 'chi-tieu-khong-hoan-tien';

    public const SLUG_NO_SPEND = 'chi-tieu-khong-tinh-doanh-so';

    public const SLUGS = [self::SLUG_OTHER, self::SLUG_NO_CASHBACK, self::SLUG_NO_SPEND];

    /** @var array<string, int>|null slug => id */
    private ?array $ids = null;

    /**
     * Bản dùng chung của request hiện tại; null khi chưa có container (unit test thuần).
     */
    public static function current(): ?self
    {
        try {
            return function_exists('app') && app()->bound(self::class) ? app(self::class) : null;
        } catch (Throwable) {
            return null;
        }
    }

    public function idFor(string $slug): ?int
    {
        return $this->ids()[$slug] ?? null;
    }

    public function otherId(): ?int
    {
        return $this->idFor(self::SLUG_OTHER);
    }

    public function isNoCashback(?int $categoryId): bool
    {
        return $categoryId !== null && $categoryId === $this->idFor(self::SLUG_NO_CASHBACK);
    }

    public function isNoSpend(?int $categoryId): bool
    {
        return $categoryId !== null && $categoryId === $this->idFor(self::SLUG_NO_SPEND);
    }

    public function isSpecial(?int $categoryId): bool
    {
        return $categoryId !== null && in_array($categoryId, $this->ids(), true);
    }

    /** @return array<string, int> */
    private function ids(): array
    {
        if ($this->ids !== null) {
            return $this->ids;
        }

        try {
            $this->ids = DB::connection('creditcard')->table('credit_card_categories')
                ->where('scope', Category::SCOPE_SYSTEM)
                ->where('owner_user_id', Category::SYSTEM_OWNER_ID)
                ->whereIn('slug', self::SLUGS)
                ->pluck('id', 'slug')
                ->map(fn ($id): int => (int) $id)
                ->all();
        } catch (Throwable) {
            // Bảng chưa có (môi trường chưa migrate) ⇒ coi như không có danh mục đặc biệt.
            $this->ids = [];
        }

        return $this->ids;
    }
}
