<?php

use App\Models\CreditCard\Category;
use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\PolicyTier;
use App\Services\CreditCard\CategoryRuleService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Shinhan Supreme Visa — bổ sung danh mục còn thiếu vào blueprint MẶC ĐỊNH của
 * template hệ thống (additive, idempotent).
 *
 * Nguồn: "Điều khoản và điều kiện chương trình ưu đãi dành cho thẻ Shinhan Supreme"
 * (Phụ lục 1, đã lưu ở hồ sơ MCC của template): Bậc 2 [3tr, 15tr) và Bậc 3 [≥ 15tr)
 * hoàn 12% cho Thương mại điện tử (MCC 5262), Điện máy (5722, 5732), Giáo dục,
 * Nhà sách (5192, 5942); 6% cho Bệnh viện, Bảo hiểm. Blueprint đang chỉ có Shopee
 * cho nhóm TMĐT và thiếu Điện máy, Nhà sách.
 *
 *   - Chỉ THÊM rule cho danh mục chưa có trong bậc; không sửa/xoá rule hiện có.
 *   - Cùng mẫu với rule cũ của bậc: tính vào trần bậc, trần danh mục = trần bậc.
 *   - Danh mục không tồn tại/đã ẩn trên DB đích ⇒ bỏ qua.
 *   - KHÔNG đụng chính sách đã clone sang thẻ người dùng (bản sao độc lập).
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    private const TEMPLATE_SLUG = 'shinhan-supreme-visa';

    /** Danh mục 12% còn thiếu (TMĐT = các sàn + "Sàn thương mại điện tử"). */
    private const MISSING_CATEGORIES = ['lazada', 'tiki', 'tiktok', 'san-thuong-mai-dien-tu', 'dien-may', 'nha-sach'];

    private const PERCENT = '12.000';

    public function up(): void
    {
        $template = PolicyTemplate::query()
            ->where('scope', PolicyTemplate::SCOPE_SYSTEM)
            ->where('slug', self::TEMPLATE_SLUG)
            ->first();
        $blueprint = $template?->defaultBlueprint() ?? $template?->currentBlueprint();

        if ($blueprint === null) {
            return;
        }

        $categories = Category::query()
            ->system()
            ->active()
            ->whereIn('slug', self::MISSING_CATEGORIES)
            ->get()
            ->keyBy('slug');

        $rules = app(CategoryRuleService::class);

        DB::connection('creditcard')->transaction(function () use ($template, $blueprint, $categories, $rules): void {
            $tiers = PolicyTier::query()
                ->where('policy_id', $blueprint->id)
                ->where('min_total_spend', '>=', 3000000)
                ->orderBy('min_total_spend')
                ->get();

            foreach ($tiers as $tier) {
                // Danh mục đã có rule riêng HOẶC đã nằm trong combo của bậc (sau 000003).
                $existing = array_map('intval', array_merge(
                    $tier->tierCategoryRules()->whereNotNull('category_id')->pluck('category_id')->all(),
                    DB::connection('creditcard')->table('credit_card_category_combo_items')
                        ->whereIn('combo_id', $tier->tierCategoryRules()->whereNotNull('combo_id')->pluck('combo_id'))
                        ->pluck('category_id')->all(),
                ));

                foreach (self::MISSING_CATEGORIES as $slug) {
                    $category = $categories->get($slug);

                    if ($category === null || in_array((int) $category->id, $existing, true)) {
                        continue;
                    }

                    $rules->create($tier, [
                        'category_id' => $category->id,
                        'counts_toward_tier_cap' => true,
                        'cashback_percent' => self::PERCENT,
                        'max_cashback_per_category_per_period' => $tier->max_cashback_per_period,
                        'spend_from' => 0,
                        'sort_order' => 90,
                    ]);
                }

                $rules->normaliseRuleOrder($tier);
            }

            $template->forceFill([
                'description' => 'Hoàn tiền 3 bậc theo tổng chi tiêu kỳ sao kê: TMĐT (Shopee, Lazada, Tiki, TikTok Shop, sàn TMĐT), Điện máy, Giáo dục, Nhà sách 12%; Y tế & Bảo hiểm 6%; còn lại 0,3%.',
            ])->save();
        });
    }

    public function down(): void
    {
        // Không tự gỡ: rule có thể đã được admin chỉnh sau khi thêm. Khôi phục bằng
        // bản sao lưu `credit-card:backup` nếu cần.
    }
};
