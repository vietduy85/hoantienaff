<?php

use App\Models\CreditCard\Category;
use App\Models\CreditCard\CategoryCombo;
use App\Models\CreditCard\CategoryComboItem;
use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\PolicyTier;
use App\Models\CreditCard\PolicyTierCategory;
use App\Services\CreditCard\CategoryRuleService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Combo TMĐT / Mua sắm trực tuyến (16/11/2026, idempotent, có guard).
 *
 * Người dùng gắn giao dịch vào danh mục chung ("Sàn thương mại điện tử", "Mua sắm
 * trực tuyến") HOẶC danh mục cụ thể (Shopee, Lazada...). Chính sách ưu đãi cả nhóm
 * trỏ vào COMBO để cả hai cách đều được tính; engine ưu tiên rule danh mục cụ thể
 * trước combo nên tỷ lệ riêng (vd. Shopee) không bị ảnh hưởng.
 *
 *  1. Combo hệ thống `san-thuong-mai-dien-tu`: thêm chính danh mục "Sàn thương mại
 *     điện tử" (trước chỉ có Shopee/Tiki/Lazada/TikTok), đổi tên "Combo sàn TMĐT".
 *  2. Tạo combo `combo-mua-sam-truc-tuyen` = Mua sắm trực tuyến + Sàn TMĐT + Shopee +
 *     Lazada + TikTok + Tiki + Chi tiêu nước ngoài + Ứng dụng số.
 *  3. Shinhan Supreme (blueprint mặc định): 5 rule 12% Shopee/Lazada/Tiki/TikTok/Sàn
 *     TMĐT ⇒ 1 rule combo sàn TMĐT 12% (cùng trần danh mục = trần bậc, tính vào trần
 *     bậc) — số tiền hoàn không đổi vì trần chung nằm ở bậc.
 *  4. Blueprint hệ thống đang hiệu lực có rule danh mục "Mua sắm trực tuyến" ⇒ đổi
 *     target sang combo Mua sắm trực tuyến, giữ nguyên tỷ lệ, khoảng chi tiêu, trần, cờ.
 *
 * KHÔNG đụng chính sách đã clone sang thẻ (bản sao độc lập).
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    private const TMDT_SLUG = 'san-thuong-mai-dien-tu';

    private const ONLINE_SLUG = 'combo-mua-sam-truc-tuyen';

    // "Chi tiêu nước ngoài" từng có ở đây; đã bỏ (xem migration 000005) vì quẹt
    // thẻ trực tiếp ở nước ngoài không phải mua online.
    private const ONLINE_MEMBERS = [
        'mua-sam-truc-tuyen', 'san-thuong-mai-dien-tu', 'shopee', 'lazada', 'tiktok', 'tiki',
        'ung-dung-so-dich-vu-giai-tri',
    ];

    private const SHINHAN_TMDT_CATEGORIES = ['shopee', 'lazada', 'tiki', 'tiktok', 'san-thuong-mai-dien-tu'];

    public function up(): void
    {
        $categories = Category::query()
            ->where('scope', Category::SCOPE_SYSTEM)
            ->where('owner_user_id', Category::SYSTEM_OWNER_ID)
            ->get()
            ->keyBy('slug');

        if (! $categories->has('mua-sam-truc-tuyen') || ! $categories->has(self::TMDT_SLUG)) {
            return;
        }

        DB::connection('creditcard')->transaction(function () use ($categories): void {
            $tmdt = $this->systemCombo(self::TMDT_SLUG);

            if ($tmdt !== null) {
                $tmdt->forceFill(['name' => 'Combo sàn TMĐT'])->save();
                $this->addMembers($tmdt, $categories, [self::TMDT_SLUG]);
            }

            $online = $this->systemCombo(self::ONLINE_SLUG) ?? CategoryCombo::create([
                'scope' => CategoryCombo::SCOPE_SYSTEM,
                'owner_user_id' => CategoryCombo::SYSTEM_OWNER_ID,
                'slug' => self::ONLINE_SLUG,
                'name' => 'Combo Mua sắm trực tuyến',
                'description' => 'Mua sắm trực tuyến, sàn TMĐT (Shopee, Lazada, TikTok, Tiki...), chi tiêu nước ngoài, ứng dụng số.',
                'is_active' => true,
                'sort_order' => 0,
            ]);
            $this->addMembers($online, $categories, self::ONLINE_MEMBERS);

            if ($tmdt !== null) {
                $this->collapseShinhanSupreme($tmdt, $categories);
            }

            $this->retargetOnlineShopping($online, (int) $categories['mua-sam-truc-tuyen']->id);
        });
    }

    private function systemCombo(string $slug): ?CategoryCombo
    {
        return CategoryCombo::query()
            ->where('scope', CategoryCombo::SCOPE_SYSTEM)
            ->where('slug', $slug)
            ->first();
    }

    private function addMembers(CategoryCombo $combo, $categories, array $slugs): void
    {
        $existing = array_map('intval', $combo->items()->pluck('category_id')->all());
        $sortOrder = count($existing);

        foreach ($slugs as $slug) {
            $category = $categories->get($slug);

            if ($category === null || in_array((int) $category->id, $existing, true)) {
                continue;
            }

            CategoryComboItem::create([
                'combo_id' => $combo->id,
                'category_id' => $category->id,
                'sort_order' => $sortOrder++,
            ]);
            $existing[] = (int) $category->id;
        }
    }

    private function collapseShinhanSupreme(CategoryCombo $tmdt, $categories): void
    {
        $template = PolicyTemplate::query()
            ->where('scope', PolicyTemplate::SCOPE_SYSTEM)
            ->where('slug', 'shinhan-supreme-visa')
            ->first();
        $blueprint = $template?->defaultBlueprint() ?? $template?->currentBlueprint();

        if ($blueprint === null) {
            return;
        }

        $categoryIds = collect(self::SHINHAN_TMDT_CATEGORIES)
            ->map(fn (string $slug) => $categories->get($slug)?->id)
            ->filter()
            ->all();
        $rules = app(CategoryRuleService::class);

        $tiers = PolicyTier::query()
            ->where('policy_id', $blueprint->id)
            ->where('min_total_spend', '>=', 3000000)
            ->get();

        foreach ($tiers as $tier) {
            if ($tier->tierCategoryRules()->where('combo_id', $tmdt->id)->exists()) {
                continue;
            }

            $tier->tierCategoryRules()->whereIn('category_id', $categoryIds)->delete();

            $rules->create($tier, [
                'combo_id' => $tmdt->id,
                'counts_toward_tier_cap' => true,
                'cashback_percent' => '12.000',
                'max_cashback_per_category_per_period' => $tier->max_cashback_per_period,
                'spend_from' => 0,
                'sort_order' => 90,
            ]);
            $rules->normaliseRuleOrder($tier);
        }

        $template->forceFill([
            'description' => 'Hoàn tiền 3 bậc theo tổng chi tiêu kỳ sao kê: Combo sàn TMĐT (Shopee, Lazada, Tiki, TikTok Shop, sàn TMĐT khác), Điện máy, Giáo dục, Nhà sách 12%; Y tế & Bảo hiểm 6%; còn lại 0,3%.',
        ])->save();
    }

    /**
     * Đổi target IN-PLACE (giữ id, tỷ lệ, khoảng chi tiêu, trần, cờ) cho rule danh mục
     * "Mua sắm trực tuyến" trên blueprint hệ thống đang hiệu lực. Bỏ qua bậc đã có
     * combo khác chung danh mục với combo mới (engine cấm hai combo chồng danh mục).
     */
    private function retargetOnlineShopping(CategoryCombo $online, int $onlineCategoryId): void
    {
        $memberIds = array_map('intval', $online->items()->pluck('category_id')->all());

        $ruleRows = PolicyTierCategory::query()
            ->where('category_id', $onlineCategoryId)
            ->whereHas('tier.policyVersion', fn ($q) => $q->whereNull('user_card_id')->whereNull('effective_to')
                ->whereHas('template', fn ($t) => $t->where('scope', PolicyTemplate::SCOPE_SYSTEM)))
            ->get();

        foreach ($ruleRows as $rule) {
            $overlap = PolicyTierCategory::query()
                ->where('tier_id', $rule->tier_id)
                ->whereNotNull('combo_id')
                ->where('combo_id', '!=', $online->id)
                ->whereHas('combo.items', fn ($q) => $q->whereIn('category_id', $memberIds))
                ->exists();

            if ($overlap) {
                continue;
            }

            $rule->forceFill(['category_id' => null, 'combo_id' => $online->id])->save();
        }

        foreach ($ruleRows->pluck('tier_id')->unique() as $tierId) {
            app(CategoryRuleService::class)->normaliseRuleOrder(PolicyTier::query()->findOrFail($tierId));
        }
    }

    public function down(): void
    {
        // Không tự gỡ — khôi phục bằng bản sao lưu `credit-card:backup` nếu cần.
    }
};
