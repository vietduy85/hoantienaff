<?php

use App\Models\CreditCard\Policy;
use App\Models\CreditCard\PolicyTierCategory;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Bỏ giới hạn "tick quota chỉ ở một bậc" (18/11/2026): với MỌI chính sách nhiều bậc
 * (blueprint + bản clone trên thẻ, mọi version) đã tick ít nhất một rule, tick thêm
 * CÙNG các danh mục/combo đó ở các bậc còn lại (rule có % > 0, không phải fallback) ⇒
 * thẻ có mục tiêu chi tiêu ở bậc nào cũng thấy hạn mức còn lại ở Tổng quan.
 *
 * Không thêm danh mục mới ngoài những gì đã chọn ⇒ không đè lựa chọn của người dùng.
 * Chỉ ảnh hưởng hiển thị (engine không đọc cờ). Idempotent. Rollback: bản sao lưu.
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    public function up(): void
    {
        DB::connection('creditcard')->transaction(function (): void {
            Policy::query()
                ->whereHas('tiers.tierCategoryRules', fn ($q) => $q->where('is_quota_category', true))
                ->with('tiers.tierCategoryRules')
                ->get()
                ->each(fn (Policy $policy) => $this->spread($policy));
        });
    }

    private function spread(Policy $policy): void
    {
        $rules = $policy->tiers->flatMap->tierCategoryRules;
        $target = fn (PolicyTierCategory $rule): ?string => $rule->combo_id !== null
            ? 'k'.$rule->combo_id
            : ($rule->category_id !== null ? 'c'.$rule->category_id : null);

        $chosen = $rules->filter(fn (PolicyTierCategory $rule) => $rule->isQuotaCategory())
            ->map($target)
            ->filter()
            ->unique()
            ->all();

        $ids = $rules
            ->filter(fn (PolicyTierCategory $rule) => ! $rule->is_quota_category
                && (float) $rule->cashback_percent > 0
                && in_array($target($rule), $chosen, true))
            ->pluck('id');

        if ($ids->isNotEmpty()) {
            PolicyTierCategory::query()->whereIn('id', $ids)->update(['is_quota_category' => true]);
        }
    }

    public function down(): void
    {
        // Không tự gỡ — khôi phục bằng bản sao lưu `credit-card:backup` nếu cần.
    }
};
