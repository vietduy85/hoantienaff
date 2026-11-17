<?php

use App\Models\CreditCard\Category;
use App\Models\CreditCard\CategoryCombo;
use App\Models\CreditCard\CategoryComboItem;
use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\PolicyTier;
use App\Models\CreditCard\PolicyTierCategory;
use App\Services\CreditCard\CategoryComboService;
use App\Services\CreditCard\CategoryRuleService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tách "Chi tiêu nước ngoài" theo kênh (17/11/2026, idempotent, có guard).
 *
 *  1. Danh mục cũ `chi-tieu-nuoc-ngoai` (giữ id + slug, giao dịch cũ giữ nguyên) đổi
 *     tên "Chi tiêu nước ngoài Online"; tạo "Chi tiêu nước ngoài Offline" (POS).
 *  2. Combo hệ thống "Combo Chi tiêu nước ngoài" = Online + Offline.
 *  3. Membership: Combo Mua sắm trực tuyến (+ bản "từ thẻ") thêm Online; Du lịch VIB
 *     (POS) đổi Online ⇒ Offline; Shinhan Hi-Point Quốc tế (không rõ kênh) thêm Offline.
 *     Bỏ qua combo nào thêm vào sẽ làm hai combo rule cùng bậc chồng danh mục.
 *  4. Rule danh mục nước ngoài trên MỌI chính sách (blueprint + thẻ, mọi version):
 *     - Everyday, VIB Online Plus 2in1 (online): giữ Online.
 *     - Shinhan 365 Cashback (POS): ⇒ Offline.
 *     - Sacombank Platinum Amex: ⇒ Offline 10% + thêm Online 5% (theo thể lệ).
 *     - Còn lại (không rõ kênh, thường do người dùng tự sửa) ⇒ Combo Chi tiêu nước ngoài.
 *
 * Tiền hoàn của kỳ đang mở cần tính lại sau khi chạy (`recalculateOpenPeriods`).
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    private const ONLINE_SLUG = 'chi-tieu-nuoc-ngoai';

    private const OFFLINE_SLUG = 'chi-tieu-nuoc-ngoai-offline';

    private const COMBO_SLUG = 'combo-chi-tieu-nuoc-ngoai';

    private const ONLINE_ONLY_TEMPLATES = ['techcombank-everyday', 'vib-online-plus-2in1'];

    private const OFFLINE_ONLY_TEMPLATES = ['shinhan-365-cashback-platinum'];

    // template slug ⇒ % cho Online (Offline giữ % cũ)
    private const SPLIT_TEMPLATES = ['sacombank-platinum-amex' => '5.000'];

    public function up(): void
    {
        $online = Category::query()->where('scope', Category::SCOPE_SYSTEM)->where('slug', self::ONLINE_SLUG)->first();

        if ($online === null) {
            return;
        }

        DB::connection('creditcard')->transaction(function () use ($online): void {
            $online->forceFill([
                'name' => 'Chi tiêu nước ngoài Online',
                'description' => 'Mua hàng, dịch vụ trực tuyến bằng ngoại tệ hoặc với đơn vị nước ngoài.',
            ])->save();

            $offline = Category::query()->where('scope', Category::SCOPE_SYSTEM)->where('slug', self::OFFLINE_SLUG)->first()
                ?? Category::create([
                    'scope' => Category::SCOPE_SYSTEM,
                    'owner_user_id' => Category::SYSTEM_OWNER_ID,
                    'slug' => self::OFFLINE_SLUG,
                    'name' => 'Chi tiêu nước ngoài Offline',
                    'description' => 'Quẹt/chạm thẻ trực tiếp tại máy POS ở nước ngoài.',
                    'is_active' => true,
                    'is_default' => false,
                    'sort_order' => ((int) $online->sort_order) + 1,
                ]);

            $combo = $this->systemCombo(self::COMBO_SLUG) ?? CategoryCombo::create([
                'scope' => CategoryCombo::SCOPE_SYSTEM,
                'owner_user_id' => CategoryCombo::SYSTEM_OWNER_ID,
                'slug' => self::COMBO_SLUG,
                'name' => 'Combo Chi tiêu nước ngoài',
                'description' => 'Chi tiêu nước ngoài Online và Offline (quẹt thẻ tại POS nước ngoài).',
                'is_active' => true,
                'sort_order' => 0,
            ]);
            $this->addMember($combo, $online->id);
            $this->addMember($combo, $offline->id);

            $this->updateMemberships((int) $online->id, (int) $offline->id);
            $this->retargetRules((int) $online->id, (int) $offline->id, $combo);

            $this->renameInNotices();
        });
    }

    private function updateMemberships(int $onlineId, int $offlineId): void
    {
        $shopping = $this->systemCombo('combo-mua-sam-truc-tuyen');
        $shoppingCombos = CategoryCombo::query()
            ->where('slug', 'like', 'combo-mua-sam-truc-tuyen%')
            ->orWhere('name', 'like', ($shopping?->name ?? 'Combo Mua sắm trực tuyến').'%')
            ->get();

        foreach ($shoppingCombos as $combo) {
            $this->addMemberSafely($combo, $onlineId);
        }

        foreach ($this->withClones('vib-travel') as $combo) {
            if (! $this->hasMember($combo, $onlineId)) {
                continue;
            }

            if ($this->addMemberSafely($combo, $offlineId)) {
                CategoryComboItem::query()->where('combo_id', $combo->id)->where('category_id', $onlineId)->delete();
            }
        }

        foreach ($this->withClones('shinhan-hi-point-sieu-thi-am-thuc-quoc-te') as $combo) {
            $this->addMemberSafely($combo, $offlineId);
        }
    }

    private function retargetRules(int $onlineId, int $offlineId, CategoryCombo $combo): void
    {
        $touchedTiers = [];

        $rules = PolicyTierCategory::query()
            ->where('category_id', $onlineId)
            ->with('tier.policyVersion.template')
            ->get();

        foreach ($rules as $rule) {
            $slug = $rule->tier?->policyVersion?->template?->slug;

            if (in_array($slug, self::ONLINE_ONLY_TEMPLATES, true)) {
                continue;
            }

            if (in_array($slug, self::OFFLINE_ONLY_TEMPLATES, true)) {
                $rule->forceFill(['category_id' => $offlineId])->save();
                $touchedTiers[$rule->tier_id] = true;

                continue;
            }

            if (isset(self::SPLIT_TEMPLATES[$slug])) {
                // Chạy lại: bậc đã có rule Offline ⇒ rule Online này là bản đã tách.
                if (PolicyTierCategory::query()->where('tier_id', $rule->tier_id)->where('category_id', $offlineId)->exists()) {
                    continue;
                }

                $onlineRule = $rule->replicate();
                $rule->forceFill(['category_id' => $offlineId])->save();
                $onlineRule->forceFill(['cashback_percent' => self::SPLIT_TEMPLATES[$slug]])->save();
                $touchedTiers[$rule->tier_id] = true;

                continue;
            }

            // Không rõ kênh ⇒ combo chung. Bậc đã có combo khác chứa Online/Offline thì
            // không được trỏ combo (chồng danh mục) ⇒ giữ Online + thêm Offline cùng mức.
            $overlap = PolicyTierCategory::query()
                ->where('tier_id', $rule->tier_id)
                ->whereNotNull('combo_id')
                ->whereHas('combo.items', fn ($q) => $q->whereIn('category_id', [$onlineId, $offlineId]))
                ->exists();

            if (! $overlap) {
                $rule->forceFill(['category_id' => null, 'combo_id' => $combo->id])->save();
            } elseif (! PolicyTierCategory::query()->where('tier_id', $rule->tier_id)->where('category_id', $offlineId)->exists()) {
                $rule->replicate()->forceFill(['category_id' => $offlineId])->save();
            }

            $touchedTiers[$rule->tier_id] = true;
        }

        foreach (array_keys($touchedTiers) as $tierId) {
            app(CategoryRuleService::class)->normaliseRuleOrder(PolicyTier::query()->findOrFail($tierId));
        }
    }

    private function renameInNotices(): void
    {
        PolicyTemplate::query()
            ->where('user_notice', 'like', '%Chi tiêu nước ngoài / Ngoại tệ%')
            ->get()
            ->each(fn (PolicyTemplate $template) => $template->forceFill([
                'user_notice' => str_replace('Chi tiêu nước ngoài / Ngoại tệ', 'Chi tiêu nước ngoài Online', $template->user_notice),
            ])->save());

        PolicyTemplate::query()
            ->where('scope', PolicyTemplate::SCOPE_SYSTEM)
            ->where('slug', 'sacombank-platinum-amex')
            ->update(['description' => 'SACOMBANK Platinum American Express: Vé máy bay, khách sạn, đại lý du lịch 20%; giao dịch tại TBCNT nước ngoài (Chi tiêu nước ngoài Offline) 10%; giao dịch trực tuyến nước ngoài (Chi tiêu nước ngoài Online) 5%; giao dịch khác 0,5%; tối đa 1.000.000đ/kỳ sao kê.']);
    }

    /**
     * Combo hệ thống + các bản "(từ thẻ)" clone từ nó.
     *
     * @return list<CategoryCombo>
     */
    private function withClones(string $slug): array
    {
        $system = $this->systemCombo($slug);

        if ($system === null) {
            return [];
        }

        return CategoryCombo::query()
            ->whereKey($system->id)
            ->orWhere(fn ($q) => $q->where('scope', '!=', CategoryCombo::SCOPE_SYSTEM)->where('name', 'like', $system->name.' (từ thẻ)%'))
            ->get()
            ->all();
    }

    private function addMemberSafely(CategoryCombo $combo, int $categoryId): bool
    {
        if ($this->hasMember($combo, $categoryId)) {
            return true;
        }

        if (app(CategoryComboService::class)->conflictingMemberCategoryIds($combo, [$categoryId]) !== []) {
            return false;
        }

        $this->addMember($combo, $categoryId);

        return true;
    }

    private function addMember(CategoryCombo $combo, int $categoryId): void
    {
        if ($this->hasMember($combo, $categoryId)) {
            return;
        }

        CategoryComboItem::create([
            'combo_id' => $combo->id,
            'category_id' => $categoryId,
            'sort_order' => $combo->items()->count(),
        ]);
    }

    private function hasMember(CategoryCombo $combo, int $categoryId): bool
    {
        return $combo->items()->where('category_id', $categoryId)->exists();
    }

    private function systemCombo(string $slug): ?CategoryCombo
    {
        return CategoryCombo::query()->system()->where('slug', $slug)->first();
    }

    public function down(): void
    {
        // Không tự gỡ — khôi phục bằng bản sao lưu `credit-card:backup` nếu cần.
    }
};
