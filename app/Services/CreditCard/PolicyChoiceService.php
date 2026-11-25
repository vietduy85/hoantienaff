<?php

namespace App\Services\CreditCard;

use App\Models\CreditCard\Category;
use App\Models\CreditCard\CategoryCombo;
use App\Models\CreditCard\Policy;
use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\PolicyTier;
use App\Models\CreditCard\PolicyTierCategory;
use App\Models\CreditCard\UserCard;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * "Danh mục tự chọn" của thẻ (Cake Freedom chọn 2, VPBank Flex chọn 1, FlexCard chọn 1–3…).
 *
 * Blueprint của mẫu chứa rule cho MỌI lựa chọn (tỷ lệ/trần đúng thể lệ của từng lựa chọn); lựa
 * chọn không được chọn chỉ bị TẮT (`is_enabled = false`). Engine, quota, đối chiếu hồ sơ đều chỉ
 * đọc rule đang bật nên không cần thêm khái niệm mới.
 *
 * `choice_config` của mẫu:
 *   { "min": 1, "max": 1, "change_rule": "…", "options": [
 *       { "key": "an-uong", "label": "Ăn uống", "detail": "MCC 5812, 5814", "targets": ["cat:am-thuc-an-uong", "combo:<slug>"] } ] }
 *
 * Rule thuộc lựa chọn nhận diện bằng KHOÁ: danh mục ⇒ `c:<id>`, combo ⇒ `m:<id thành viên tăng dần>`.
 * Combo theo tập thành viên vì clone sang thẻ, combo hệ thống được sao thành combo riêng của user.
 */
class PolicyChoiceService
{
    public const FROM_CURRENT = 'current';

    public const FROM_NEXT = 'next';

    /** @var array<int, string> */
    private array $comboKeys = [];

    public function __construct(
        private readonly CategoryComboService $combos,
        private readonly CategoryRuleService $rules,
        private readonly CashbackRecordService $records,
        private readonly StatementPeriodService $periods,
    ) {}

    /**
     * Cấu hình đã chuẩn hoá (khoá đích đã resolve), hoặc null khi mẫu không có lựa chọn.
     *
     * @return array{min: int, max: int, change_rule: ?string, options: array<int, array<string, mixed>>}|null
     */
    public function config(?PolicyTemplate $template): ?array
    {
        $raw = $template?->choice_config;
        if (! is_array($raw) || ! is_array($raw['options'] ?? null) || $raw['options'] === []) {
            return null;
        }

        $catIds = Category::query()->system()->pluck('id', 'slug');
        $comboIds = CategoryCombo::query()->where('scope', 'system')->pluck('id', 'slug');
        $blueprintRates = $this->blueprintRates($template);

        $options = [];
        foreach ($raw['options'] as $option) {
            $keys = [];
            foreach ((array) ($option['targets'] ?? []) as $target) {
                [$kind, $slug] = array_pad(explode(':', (string) $target, 2), 2, '');
                if ($kind === 'cat' && isset($catIds[$slug])) {
                    $keys[] = 'c:'.(int) $catIds[$slug];
                } elseif ($kind === 'combo' && isset($comboIds[$slug])) {
                    $keys[] = $this->comboKey((int) $comboIds[$slug]);
                }
            }
            if ($keys === []) {
                continue;
            }
            $rates = array_values(array_unique(array_merge(...array_map(fn (string $k): array => $blueprintRates[$k] ?? [], $keys))));
            sort($rates);
            $options[] = [
                'key' => (string) $option['key'],
                'label' => (string) $option['label'],
                'detail' => $option['detail'] ?? null,
                'rate' => $rates === [] ? null : implode(' / ', array_map(fn (float $p): string => rtrim(rtrim(number_format($p, 2, ',', ''), '0'), ',').'%', $rates)),
                'keys' => array_values(array_unique($keys)),
            ];
        }

        if ($options === []) {
            return null;
        }

        $max = max(1, min((int) ($raw['max'] ?? 1), count($options)));

        return [
            'min' => max(1, min((int) ($raw['min'] ?? $max), $max)),
            'max' => $max,
            'change_rule' => $raw['change_rule'] ?? null,
            'options' => $options,
        ];
    }

    /**
     * Cấu hình + lựa chọn đang áp dụng trên một version của thẻ (cho form Sửa thẻ).
     *
     * @return array<string, mixed>|null
     */
    public function forVersion(Policy $version): ?array
    {
        $template = $version->template_id === null ? null : PolicyTemplate::query()->find($version->template_id);
        $config = $this->config($template);
        if ($config === null) {
            return null;
        }

        return $config + [
            'template_id' => (int) $template->id,
            'picks' => $this->picksOf($version, $config),
            'rule_options' => $this->ruleOptions($version, $config),
        ];
    }

    /**
     * Rule nào thuộc lựa chọn nào trên version (id rule ⇒ khoá lựa chọn) để form bật/tắt rule
     * ngay khi người dùng đổi lựa chọn, trước khi lưu.
     *
     * @param  array<string, mixed>  $config
     * @return array<int, string>
     */
    public function ruleOptions(Policy $version, array $config): array
    {
        $byKey = [];
        foreach ($config['options'] as $option) {
            foreach ($option['keys'] as $key) {
                $byKey[$key] ??= $option['key'];
            }
        }

        $out = [];
        foreach ($this->rulesOf($version) as $rule) {
            $key = $this->ruleKey($rule);
            if ($key !== null && isset($byKey[$key])) {
                $out[(int) $rule->id] = $byKey[$key];
            }
        }

        return $out;
    }

    /**
     * Lựa chọn đang bật trên version: lựa chọn có ít nhất một rule đích đang bật.
     *
     * @param  array<string, mixed>  $config
     * @return array<int, string>
     */
    public function picksOf(Policy $version, array $config): array
    {
        $enabled = $this->rulesOf($version)->where('is_enabled', true)->map(fn (PolicyTierCategory $r): ?string => $this->ruleKey($r))->filter()->unique()->all();

        return collect($config['options'])
            ->filter(fn (array $o): bool => array_intersect($o['keys'], $enabled) !== [])
            ->pluck('key')->values()->all();
    }

    /**
     * Id các rule ĐANG TẮT của từng lựa chọn trên version (để thử lựa chọn khác mặc định).
     *
     * @param  array<string, mixed>  $config
     * @return array<string, array<int, int>> khoá lựa chọn ⇒ id rule
     */
    public function disabledRuleIdsByOption(Policy $version, array $config): array
    {
        $disabled = $this->rulesOf($version)->where('is_enabled', false);
        $out = [];
        foreach ($config['options'] as $option) {
            $ids = $disabled->filter(fn (PolicyTierCategory $r): bool => in_array($this->ruleKey($r), $option['keys'], true))
                ->pluck('id')->map(fn ($id): int => (int) $id)->values()->all();
            if ($ids !== []) {
                $out[$option['key']] = $ids;
            }
        }

        return $out;
    }

    /**
     * Kiểm số lượng + khoá hợp lệ.
     *
     * @param  array<string, mixed>  $config
     * @param  array<int, mixed>  $picks
     * @return array<int, string>
     */
    public function validatePicks(array $config, array $picks): array
    {
        $picks = array_values(array_unique(array_map('strval', $picks)));
        $known = array_column($config['options'], 'key');

        if (array_diff($picks, $known) !== []) {
            throw new InvalidArgumentException('Danh mục tự chọn không thuộc chính sách này.');
        }
        if (count($picks) < $config['min'] || count($picks) > $config['max']) {
            throw new InvalidArgumentException($config['min'] === $config['max']
                ? "Cần chọn đúng {$config['max']} danh mục tự chọn."
                : "Chọn từ {$config['min']} đến {$config['max']} danh mục tự chọn.");
        }

        return $picks;
    }

    /**
     * Áp lựa chọn vào version của thẻ: bật rule của lựa chọn được chọn, tắt rule của lựa chọn còn
     * lại, bổ sung rule còn thiếu (thẻ clone trước khi mẫu có đủ lựa chọn) từ blueprint của mẫu.
     * Tính lại các kỳ đang mở. Chạy lại cùng lựa chọn ⇒ không đổi gì.
     *
     * @param  array<int, mixed>  $picks
     */
    public function apply(UserCard $card, Policy $version, PolicyTemplate $template, array $picks): void
    {
        $config = $this->config($template) ?? throw new InvalidArgumentException('Chính sách này không có danh mục tự chọn.');
        $picks = $this->validatePicks($config, $picks);

        if ((int) $version->user_card_id !== (int) $card->id) {
            throw new InvalidArgumentException('Chính sách không thuộc thẻ này.');
        }
        if ($version->is_locked) {
            throw new LogicException('Chính sách đang bị khoá (kỳ đã chốt), không đổi được danh mục tự chọn.');
        }

        $wanted = [];
        $all = [];
        foreach ($config['options'] as $option) {
            foreach ($option['keys'] as $key) {
                $all[$key] = true;
                if (in_array($option['key'], $picks, true)) {
                    $wanted[$key] = true;
                }
            }
        }

        DB::connection('creditcard')->transaction(function () use ($card, $version, $template, $wanted, $all): void {
            Policy::query()->whereKey($version->id)->lockForUpdate()->first();

            $blueprintTiers = $this->blueprintTiers($template);
            $comboCache = [];
            $changed = false;

            foreach (PolicyTier::query()->where('policy_id', $version->id)->orderBy('sort_order')->orderBy('id')->get()->values() as $index => $tier) {
                $present = [];
                foreach (PolicyTierCategory::query()->where('tier_id', $tier->id)->get() as $rule) {
                    $key = $this->ruleKey($rule);
                    if ($key === null || ! isset($all[$key])) {
                        continue;
                    }
                    $present[$key] = true;
                    $on = isset($wanted[$key]);
                    if ((bool) $rule->is_enabled !== $on) {
                        $rule->forceFill(['is_enabled' => $on])->save();
                        $changed = true;
                    }
                }

                // Rule còn thiếu: lấy từ bậc tương ứng của blueprint (cùng sort_order, không thì cùng vị trí).
                $source = $blueprintTiers->firstWhere('sort_order', (int) $tier->sort_order) ?? $blueprintTiers->values()->get($index);
                if ($source === null) {
                    continue;
                }
                $added = false;
                foreach ($source['rules'] as $rule) {
                    $key = $this->ruleKey($rule);
                    if ($key === null || ! isset($wanted[$key]) || isset($present[$key])) {
                        continue;
                    }
                    PolicyTierCategory::create([
                        'tier_id' => $tier->id,
                        'category_id' => $rule->category_id,
                        'combo_id' => $rule->combo_id === null ? null : $this->comboForCard($rule->combo_id, (int) $card->user_id, $comboCache),
                        'scope_type' => PolicyTierCategory::SCOPE_CATEGORY,
                        'counts_toward_tier_cap' => (bool) $rule->counts_toward_tier_cap,
                        'is_quota_category' => (bool) $rule->is_quota_category,
                        'name' => $rule->name,
                        'sort_order' => $rule->sort_order,
                        'spend_from' => $rule->spend_from,
                        'spend_to' => $rule->spend_to,
                        'cashback_percent' => $rule->cashback_percent,
                        'max_cashback_per_transaction' => $rule->max_cashback_per_transaction,
                        'max_cashback_per_category_per_period' => $rule->max_cashback_per_category_per_period,
                        'min_transaction_amount' => $rule->min_transaction_amount,
                        'is_enabled' => true,
                        'note' => $rule->note,
                    ]);
                    $present[$key] = true;
                    $added = $changed = true;
                }
                if ($added) {
                    $this->rules->normaliseRuleOrder($tier);
                }
            }

            if ($changed) {
                $card->unsetRelation('currentPolicy');
                $this->records->recalculateOpenPeriods($card);
            }
        });
    }

    /** Ngày đầu kỳ sao kê kế tiếp (lựa chọn "áp dụng từ kỳ sau"). */
    public function nextPeriodStart(UserCard $card): CarbonImmutable
    {
        $period = $this->periods->currentPeriod($card);

        return CarbonImmutable::parse($period->period_end)->addDay()->startOfDay();
    }

    /** @return Collection<int, PolicyTierCategory> */
    private function rulesOf(Policy $version): Collection
    {
        return PolicyTierCategory::query()->whereIn('tier_id', PolicyTier::query()->where('policy_id', $version->id)->select('id'))->get();
    }

    /**
     * Bậc của blueprint mặc định, kèm rule (kể cả rule đang tắt).
     *
     * @return Collection<int, array{sort_order: int, rules: Collection<int, PolicyTierCategory>}>
     */
    private function blueprintTiers(PolicyTemplate $template): Collection
    {
        $blueprint = $template->defaultBlueprint();
        if ($blueprint === null) {
            return collect();
        }

        return PolicyTier::query()->where('policy_id', $blueprint->id)->orderBy('sort_order')->orderBy('id')->get()
            ->map(fn (PolicyTier $t): array => [
                'sort_order' => (int) $t->sort_order,
                'rules' => PolicyTierCategory::query()->where('tier_id', $t->id)->where('scope_type', PolicyTierCategory::SCOPE_CATEGORY)->orderBy('sort_order')->get(),
            ])->values();
    }

    /**
     * Tỷ lệ của từng khoá đích trên blueprint (mọi bậc, cả rule tắt) ⇒ nhãn "20%" / "5% / 8% / 10%".
     *
     * @return array<string, array<int, float>>
     */
    private function blueprintRates(PolicyTemplate $template): array
    {
        $out = [];
        foreach ($this->blueprintTiers($template) as $tier) {
            foreach ($tier['rules'] as $rule) {
                $key = $this->ruleKey($rule);
                if ($key !== null && (float) $rule->cashback_percent > 0) {
                    $out[$key][] = (float) $rule->cashback_percent;
                }
            }
        }

        return $out;
    }

    private function ruleKey(PolicyTierCategory $rule): ?string
    {
        if ($rule->scope_type === PolicyTierCategory::SCOPE_OTHER) {
            return null;
        }
        if ($rule->category_id !== null) {
            return 'c:'.(int) $rule->category_id;
        }

        return $rule->combo_id === null ? null : $this->comboKey((int) $rule->combo_id);
    }

    private function comboKey(int $comboId): string
    {
        return $this->comboKeys[$comboId] ??= 'm:'.DB::connection('creditcard')->table('credit_card_category_combo_items')
            ->where('combo_id', $comboId)->orderBy('category_id')->pluck('category_id')->map(fn ($id): int => (int) $id)->implode(',');
    }

    /**
     * Combo hệ thống của blueprint ⇒ bản sao riêng của user (giống clone mẫu sang thẻ); tái dùng
     * combo riêng cùng thành viên nếu thẻ đã có.
     *
     * @param  array<string, CategoryCombo>  $cache
     */
    private function comboForCard(int $comboId, int $userId, array &$cache): int
    {
        $source = CategoryCombo::query()->findOrFail($comboId);
        if (! $source->isSystem()) {
            return (int) $source->id;
        }

        $key = $this->comboKey($comboId);
        $own = CategoryCombo::query()->where('scope', 'user')->where('owner_user_id', $userId)->pluck('id')
            ->first(fn ($id): bool => $this->comboKey((int) $id) === $key);
        if ($own !== null) {
            return (int) $own;
        }

        return (int) $this->combos->cloneForUser($source, $userId, $source->name.' (từ thẻ)', $cache)->id;
    }
}
