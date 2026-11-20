<?php

namespace App\Services\CreditCard;

use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\UserCard;
use Illuminate\Support\Facades\DB;

/**
 * Thẻ có đang dùng ĐÚNG chính sách mặc định của mẫu hệ thống không (chốt 19/11/2026)?
 *
 * Bảng ánh xạ MCC → danh mục thuộc về mẫu hệ thống, nên chỉ áp cho thẻ mà cấu hình chính
 * sách đang áp dụng (bậc, tỷ lệ, trần hoàn, danh mục/combo) TRÙNG với một phiên bản của mẫu.
 * Thẻ User đã chỉnh (lệch mẫu) ⇒ bỏ qua, giữ cách tính cũ.
 *
 * Không có cờ "đã chỉnh" trong DB ⇒ so "chữ ký" cấu hình. Tên/ghi chú/thứ tự hiển thị không
 * tính. Combo so theo TẬP danh mục thành viên (thẻ có thể dùng bản sao combo của user).
 */
class CardPolicyTemplateMatch
{
    public const DEFAULT = 'default';

    public const CUSTOMIZED = 'customized';

    public const NO_POLICY = 'no_policy';

    public const NO_TEMPLATE = 'no_template';

    public const USER_TEMPLATE = 'user_template';

    /** @var array<int, string> policy_id => chữ ký */
    private array $signatures = [];

    /** @var array<int, array<int, string>> template_id => chữ ký các phiên bản */
    private array $templateSignatures = [];

    /** @var array<int, string|null> template_id => scope */
    private array $scopes = [];

    /**
     * @return array{status: string, template_id: int|null}
     */
    public function classify(UserCard $card): array
    {
        $policyId = $card->current_policy_id ?? null;
        $card->loadMissing('currentPolicy');
        $policy = $card->currentPolicy;

        if ($policy === null) {
            return ['status' => self::NO_POLICY, 'template_id' => null];
        }

        $templateId = $policy->template_id === null ? null : (int) $policy->template_id;

        if ($templateId === null) {
            return ['status' => self::NO_TEMPLATE, 'template_id' => null];
        }

        $this->scopes[$templateId] ??= PolicyTemplate::query()->whereKey($templateId)->value('scope');

        if ($this->scopes[$templateId] !== PolicyTemplate::SCOPE_SYSTEM) {
            return ['status' => self::USER_TEMPLATE, 'template_id' => $templateId];
        }

        $mine = $this->signature((int) ($policyId ?? $policy->id));

        return [
            'status' => in_array($mine, $this->templateSignatures($templateId), true) ? self::DEFAULT : self::CUSTOMIZED,
            'template_id' => $templateId,
        ];
    }

    /**
     * Mẫu hệ thống mà bảng ánh xạ của nó được áp cho thẻ, hoặc null.
     *
     * Quyết định riêng của thẻ (`mcc_mapping_enabled`) được ưu tiên: true ⇒ áp cả khi User đã
     * chỉnh chính sách (miễn chính sách vẫn xuất phát từ mẫu hệ thống); false ⇒ không áp.
     * NULL ⇒ tự động: chỉ áp khi chính sách khớp mặc định của mẫu.
     */
    public function mappingTemplateIdFor(UserCard $card): ?int
    {
        $result = $this->classify($card);
        $decision = $card->mcc_mapping_enabled;

        if ($decision === false) {
            return null;
        }

        if ($decision === true) {
            return in_array($result['status'], [self::DEFAULT, self::CUSTOMIZED], true) ? $result['template_id'] : null;
        }

        return $result['status'] === self::DEFAULT ? $result['template_id'] : null;
    }

    /**
     * Chữ ký các phiên bản (blueprint) của mẫu.
     *
     * @return array<int, string>
     */
    private function templateSignatures(int $templateId): array
    {
        return $this->templateSignatures[$templateId] ??= DB::connection('creditcard')->table('credit_card_policies')
            ->where('template_id', $templateId)->whereNull('user_card_id')->pluck('id')
            ->map(fn ($id): string => $this->signature((int) $id))->unique()->values()->all();
    }

    public function signature(int $policyId): string
    {
        return $this->signatures[$policyId] ??= hash('sha256', json_encode($this->describe($policyId)));
    }

    /**
     * Cấu hình ảnh hưởng tới tiền hoàn của một bản chính sách, dạng so sánh được.
     *
     * @return array<string, mixed>
     */
    public function describe(int $policyId): array
    {
        $db = DB::connection('creditcard');
        $policy = $db->table('credit_card_policies')->where('id', $policyId)
            ->first(['min_total_spend', 'max_cashback_total_per_period', 'rounding_mode']);
        $tiers = $db->table('credit_card_policy_tiers')->where('policy_id', $policyId)
            ->orderBy('sort_order')->orderBy('id')
            ->get(['id', 'min_total_spend', 'max_total_spend', 'max_cashback_per_period']);
        $rules = $db->table('credit_card_policy_tier_categories')->whereIn('tier_id', $tiers->pluck('id'))->get()->groupBy('tier_id');
        $caps = $db->table('credit_card_policy_tier_category_transaction_caps')->whereIn('policy_tier_id', $tiers->pluck('id'))->get()->groupBy('policy_tier_id');
        $comboIds = $rules->flatten(1)->pluck('combo_id')->filter()->unique();
        $members = $db->table('credit_card_category_combo_items')->whereIn('combo_id', $comboIds)->get(['combo_id', 'category_id'])
            ->groupBy('combo_id')->map(fn ($items) => $items->pluck('category_id')->map(fn ($id): int => (int) $id)->sort()->values()->all());

        $money = fn ($v): ?string => $v === null ? null : number_format((float) $v, 2, '.', '');

        return [
            'min' => $money($policy?->min_total_spend),
            'max_total' => $money($policy?->max_cashback_total_per_period),
            'rounding' => $policy?->rounding_mode,
            'tiers' => $tiers->map(fn ($tier): array => [
                'min' => $money($tier->min_total_spend),
                'max' => $money($tier->max_total_spend),
                'cap' => $money($tier->max_cashback_per_period),
                'tx_caps' => collect($caps->get($tier->id, []))->map(fn ($c): array => [
                    $money($c->min_transaction_amount), $money($c->max_transaction_amount), $money($c->max_cashback_per_transaction),
                ])->sort()->values()->all(),
                'rules' => collect($rules->get($tier->id, []))->map(fn ($r): array => [
                    'scope' => $r->scope_type,
                    'category' => $r->category_id === null ? null : (int) $r->category_id,
                    'combo' => $r->combo_id === null ? null : ($members[$r->combo_id] ?? []),
                    'tier_cap' => (bool) $r->counts_toward_tier_cap,
                    'quota' => (bool) $r->is_quota_category,
                    'from' => $money($r->spend_from),
                    'to' => $money($r->spend_to),
                    'pct' => number_format((float) $r->cashback_percent, 3, '.', ''),
                    'max_tx' => $money($r->max_cashback_per_transaction),
                    'max_cat' => $money($r->max_cashback_per_category_per_period),
                    'min_tx' => $money($r->min_transaction_amount),
                    'on' => (bool) $r->is_enabled,
                ])->sortBy(fn (array $r): string => json_encode($r))->values()->all(),
            ])->values()->all(),
        ];
    }
}
