<?php

use App\Models\CreditCard\Policy;
use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\PolicyTierCategory;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Bật "Tính hạn mức chi tiêu còn lại" (`is_quota_category`) cho các mẫu nhập sau
 * (17/11/2026) có ÍT HƠN 3 danh mục ưu đãi — mẫu từ 3 danh mục trở lên để admin tự
 * chọn. Cờ chỉ dùng cho phần hiển thị hạn mức ở Tổng quan; engine không đọc.
 *
 * Mỗi chính sách (blueprint + bản clone trên thẻ, mọi version) thuộc các mẫu dưới:
 * nếu CHƯA tick rule nào ⇒ tick mọi rule danh mục/combo có % > 0 của bậc CAO NHẤT có
 * ưu đãi (bất biến "các rule tick cùng một bậc"). Đã tick ⇒ giữ nguyên lựa chọn.
 * Rollback: khôi phục bản sao lưu `credit-card:backup`.
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    private const SLUGS = [
        'acb-visa-signature', 'bvbank-jcb-ms', 'bvbank-visa-ms', 'hsbc-live-plus',
        'mb-jcb-classic-gold', 'mb-jcb-platinum', 'ocb-igen-mastercard-platinum', 'ocb-jcb-platinum',
        'ocb-mastercard-lifestyle', 'sacombank-tiki-platinum', 'sacombank-visa-platinum-cashback',
        'shinhan-365-cashback-platinum', 'shinhan-visa-hi-point-bach-kim', 'shinhan-visa-hi-point-chuan',
        'shinhan-visa-hi-point-vang', 'techcombank-everyday', 'techcombank-spark-am-thuc',
        'techcombank-spark-du-lich', 'techcombank-spark-thoi-trang', 'techcombank-spark-online',
        'cake-2in1-premium', 'tpb-evo', 'vib-one-card-visa-gold', 'vib-one-card-visa-platinum',
        'vib-online-plus-2in1', 'vietinbank-visa-platinum-cashback', 'vpbank-flex',
        'vpbank-s-rewards-mastercard',
    ];

    public function up(): void
    {
        $templateIds = PolicyTemplate::query()
            ->where('scope', PolicyTemplate::SCOPE_SYSTEM)
            ->whereIn('slug', self::SLUGS)
            ->pluck('id');

        DB::connection('creditcard')->transaction(function () use ($templateIds): void {
            Policy::query()
                ->whereIn('template_id', $templateIds)
                ->with('tiers.tierCategoryRules')
                ->get()
                ->each(fn (Policy $policy) => $this->tickTopTier($policy));
        });
    }

    private function tickTopTier(Policy $policy): void
    {
        $tiers = $policy->tiers->sortBy([['min_total_spend', 'asc'], ['id', 'asc']]);
        $isReward = fn (PolicyTierCategory $rule): bool => ($rule->category_id !== null || $rule->combo_id !== null)
            && (float) $rule->cashback_percent > 0;

        if ($tiers->flatMap->tierCategoryRules->contains('is_quota_category', true)) {
            return;
        }

        $top = $tiers->reverse()->first(fn ($tier) => $tier->tierCategoryRules->contains($isReward));

        if ($top === null) {
            return;
        }

        PolicyTierCategory::query()
            ->whereIn('id', $top->tierCategoryRules->filter($isReward)->pluck('id'))
            ->update(['is_quota_category' => true]);
    }

    public function down(): void
    {
        // Không tự gỡ — khôi phục bằng bản sao lưu `credit-card:backup` nếu cần.
    }
};
