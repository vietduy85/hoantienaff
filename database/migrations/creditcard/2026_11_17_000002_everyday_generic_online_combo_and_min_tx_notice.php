<?php

use App\Models\CreditCard\Category;
use App\Models\CreditCard\CategoryCombo;
use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\PolicyTierCategory;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Techcombank Everyday + "Lưu ý" giao dịch tối thiểu (17/11/2026, idempotent, có guard).
 *
 *  1. Rule combo của mọi chính sách Everyday (blueprint + bản clone trên thẻ, mọi
 *     version) đang trỏ combo `tpb-evo-online` ("TPBank EVO — …", gây hiểu lầm) ⇒
 *     trỏ sang combo chung `combo-mua-sam-truc-tuyen`. Chỉ đổi khi combo mới CHỨA
 *     đủ danh mục của combo cũ. TPBank EVO và các thẻ khác giữ nguyên.
 *  2. Bản sao combo "TPBank EVO — …(từ thẻ)" chỉ dùng trong chính sách Everyday ⇒
 *     đổi tên thành "Combo Mua sắm trực tuyến (từ thẻ)" (cùng danh mục, giữ id).
 *  3. `user_notice` của template hệ thống có rule `min_transaction_amount` > 0 mà
 *     chưa nhắc ⇒ thêm dòng "Chỉ hoàn tiền cho giao dịch từ …" lên đầu.
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    private const EVERYDAY_SLUG = 'techcombank-everyday';

    private const OLD_COMBO_SLUG = 'tpb-evo-online';

    private const NEW_COMBO_SLUG = 'combo-mua-sam-truc-tuyen';

    private const OLD_CLONE_PREFIX = 'TPBank EVO — Giao dịch trực tuyến';

    private const MIN_TX_MARKER = 'Chỉ hoàn tiền cho giao dịch từ';

    public function up(): void
    {
        DB::connection('creditcard')->transaction(function (): void {
            $this->retargetEveryday();
            $this->addMinTransactionNotices();
        });
    }

    private function retargetEveryday(): void
    {
        $template = PolicyTemplate::query()->where('scope', PolicyTemplate::SCOPE_SYSTEM)->where('slug', self::EVERYDAY_SLUG)->first();
        $old = CategoryCombo::query()->system()->where('slug', self::OLD_COMBO_SLUG)->first();
        $new = CategoryCombo::query()->system()->where('slug', self::NEW_COMBO_SLUG)->first();

        // Combo mới phải CHỨA đủ danh mục của combo cũ (sau 000003 nó có thêm "Chi tiêu
        // nước ngoài Online" — Everyday đã có rule danh mục riêng nên rule đó thắng combo).
        if ($template === null || $old === null || $new === null || array_diff($this->members($old), $this->members($new)) !== []) {
            return;
        }

        $everydayRules = fn () => PolicyTierCategory::query()
            ->whereHas('tier.policyVersion', fn ($q) => $q->where('template_id', $template->id));

        $everydayRules()->where('combo_id', $old->id)->update(['combo_id' => $new->id]);

        $clones = CategoryCombo::query()
            ->where('scope', '!=', CategoryCombo::SCOPE_SYSTEM)
            ->where('name', 'like', self::OLD_CLONE_PREFIX.'%')
            ->get();

        foreach ($clones as $clone) {
            $usedOutsideEveryday = PolicyTierCategory::query()
                ->where('combo_id', $clone->id)
                ->whereDoesntHave('tier.policyVersion', fn ($q) => $q->where('template_id', $template->id))
                ->exists();

            if ($usedOutsideEveryday || array_diff($this->members($clone), $this->members($new)) !== []) {
                continue;
            }

            $clone->forceFill([
                'name' => $new->name.' (từ thẻ)',
                'description' => $new->description,
            ])->save();
        }
    }

    private function addMinTransactionNotices(): void
    {
        $templates = PolicyTemplate::query()
            ->where('scope', PolicyTemplate::SCOPE_SYSTEM)
            ->with('blueprints.tiers.tierCategoryRules')
            ->get();

        foreach ($templates as $template) {
            if (str_contains((string) $template->user_notice, self::MIN_TX_MARKER)) {
                continue;
            }

            $blueprint = $template->defaultBlueprint() ?? $template->currentBlueprint();

            // [số tiền tối thiểu => [tên danh mục/combo]]
            $groups = [];

            foreach ($blueprint?->tiers ?? [] as $tier) {
                foreach ($tier->tierCategoryRules as $rule) {
                    $min = (float) $rule->min_transaction_amount;

                    if ($min <= 0) {
                        continue;
                    }

                    $label = $rule->combo_id !== null
                        ? CategoryCombo::query()->find($rule->combo_id)?->name
                        : Category::query()->find($rule->category_id)?->name;

                    $groups[(string) $min][] = $label ?? 'Danh mục còn lại';
                }
            }

            if ($groups === []) {
                continue;
            }

            $lines = [];

            foreach ($groups as $min => $labels) {
                $lines[] = '• '.self::MIN_TX_MARKER.' '.number_format((float) $min, 0, ',', '.').'đ: '
                    .implode(', ', array_unique($labels)).'.';
            }

            $notice = trim((string) $template->user_notice);
            $template->forceFill([
                'user_notice' => implode("\n", $lines).($notice !== '' ? "\n".$notice : ''),
            ])->save();
        }
    }

    /**
     * @return list<int>
     */
    private function members(CategoryCombo $combo): array
    {
        $ids = array_map('intval', $combo->items()->pluck('category_id')->all());
        sort($ids);

        return $ids;
    }

    public function down(): void
    {
        // Không tự gỡ — khôi phục bằng bản sao lưu `credit-card:backup` nếu cần.
    }
};
