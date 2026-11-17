<?php

use App\Models\CreditCard\Category;
use App\Models\CreditCard\CategoryCombo;
use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\PolicyTier;
use App\Services\CreditCard\CategoryRuleService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * (16/11/2026, idempotent, có guard)
 *
 *  1. Bỏ "Chi tiêu nước ngoài" khỏi combo hệ thống `combo-mua-sam-truc-tuyen`: quẹt
 *     thẻ trực tiếp ở nước ngoài không phải mua online.
 *  2. Sàn bị NGÂN HÀNG loại trừ khỏi nhóm ưu đãi (theo hồ sơ MCC chính thức): thêm
 *     rule danh mục riêng cho sàn đó với tỷ lệ = tỷ lệ "Các danh mục còn lại" của
 *     bậc. Engine xét rule danh mục trước combo nên sàn đó không còn nhận tỷ lệ
 *     combo, chỉ nhận mức cơ bản như mọi giao dịch khác.
 *       - VPBank StepUp: "Chi tiêu online … trừ giao dịch tại Shopee và ShopeeFood".
 *
 * KHÔNG đụng chính sách đã clone sang thẻ (bản sao độc lập).
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    /** template slug => danh mục bị loại khỏi nhóm ưu đãi */
    private const PLATFORM_EXCLUSIONS = [
        'vpbank-stepup-mastercars' => ['shopee'],
    ];

    public function up(): void
    {
        DB::connection('creditcard')->transaction(function (): void {
            $this->dropForeignSpendFromOnlineCombo();

            foreach (self::PLATFORM_EXCLUSIONS as $templateSlug => $categorySlugs) {
                $this->excludePlatforms($templateSlug, $categorySlugs);
            }
        });
    }

    private function dropForeignSpendFromOnlineCombo(): void
    {
        $combo = CategoryCombo::query()
            ->where('scope', CategoryCombo::SCOPE_SYSTEM)
            ->where('slug', 'combo-mua-sam-truc-tuyen')
            ->first();
        $foreign = $this->systemCategory('chi-tieu-nuoc-ngoai');

        if ($combo === null || $foreign === null) {
            return;
        }

        $combo->items()->where('category_id', $foreign->id)->delete();
        $combo->forceFill([
            'description' => 'Mua sắm trực tuyến, sàn TMĐT (Shopee, Lazada, TikTok, Tiki...), ứng dụng số.',
        ])->save();
    }

    private function excludePlatforms(string $templateSlug, array $categorySlugs): void
    {
        $template = PolicyTemplate::query()
            ->where('scope', PolicyTemplate::SCOPE_SYSTEM)
            ->where('slug', $templateSlug)
            ->first();
        $blueprint = $template?->defaultBlueprint() ?? $template?->currentBlueprint();

        if ($blueprint === null) {
            return;
        }

        $rules = app(CategoryRuleService::class);

        foreach (PolicyTier::query()->where('policy_id', $blueprint->id)->get() as $tier) {
            $fallback = $tier->tierCategoryRules()->get()->first(fn ($rule) => $rule->isFallback());

            foreach ($categorySlugs as $slug) {
                $category = $this->systemCategory($slug);

                if ($category === null || $tier->tierCategoryRules()->where('category_id', $category->id)->exists()) {
                    continue;
                }

                $rules->create($tier, [
                    'category_id' => $category->id,
                    'counts_toward_tier_cap' => (bool) ($fallback?->counts_toward_tier_cap ?? false),
                    'cashback_percent' => $fallback?->cashback_percent ?? '0.000',
                    'spend_from' => 0,
                    'sort_order' => 90,
                    'note' => 'Ngân hàng loại trừ khỏi nhóm ưu đãi — chỉ hưởng mức cơ bản.',
                ]);
            }

            $rules->normaliseRuleOrder($tier);
        }
    }

    private function systemCategory(string $slug): ?Category
    {
        return Category::query()
            ->where('scope', Category::SCOPE_SYSTEM)
            ->where('owner_user_id', Category::SYSTEM_OWNER_ID)
            ->where('slug', $slug)
            ->first();
    }

    public function down(): void
    {
        // Không tự gỡ — khôi phục bằng bản sao lưu `credit-card:backup` nếu cần.
    }
};
