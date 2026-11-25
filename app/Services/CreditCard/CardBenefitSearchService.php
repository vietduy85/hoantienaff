<?php

namespace App\Services\CreditCard;

use App\Models\CreditCard\Bank;
use App\Models\CreditCard\Category;
use App\Models\CreditCard\PolicyMccProfile;
use App\Models\CreditCard\PolicyMccProfileDocument;
use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\PolicyTierCategory;
use App\Models\CreditCard\UserCard;

/**
 * Dữ liệu cho tab "Tìm thẻ theo quyền lợi" (Lựa chọn thẻ): mỗi mẫu thẻ hệ thống đang
 * hoạt động kèm thông số sản phẩm ({@see CardProductSpecsService}) và MỨC HOÀN TIỀN
 * CAO NHẤT theo từng danh mục trên bản chính sách mặc định (mọi bậc, kèm điều kiện bậc).
 *
 * Lọc/sắp xếp làm ở trình duyệt (≈50 thẻ) — service chỉ dựng danh mục dữ liệu. CHỈ ĐỌC,
 * không đụng tính hoàn tiền của thẻ user.
 */
class CardBenefitSearchService
{
    public function __construct(
        private CardProductSpecsService $specs,
        private TierResolverService $tiers,
    ) {}

    /**
     * @return array{cards: list<array<string, mixed>>, categories: list<array{id:int, name:string}>}
     */
    public function catalog(int $userId): array
    {
        return TierReadCache::using(function () use ($userId): array {
            $templates = PolicyTemplate::query()
                ->system()
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get();

            $specs = $this->specs->forTemplates($templates->pluck('id')->all());
            $banks = Bank::query()->whereKey($templates->pluck('applicable_bank_id')->filter()->unique()->all())->pluck('name', 'id');
            $owned = $this->ownedTemplateIds($userId);
            $profiles = $this->profileInfo($specs);

            $cards = [];
            $usedCategoryIds = [];

            foreach ($templates as $template) {
                $version = $template->defaultBlueprint();

                if ($version === null) {
                    continue;
                }

                [$cashback, $other] = $this->cashbackMap($version);
                $usedCategoryIds += array_fill_keys(array_keys($cashback), true);

                $spec = $specs[(int) $template->id] ?? null;
                $profileIds = $spec['profile_ids'] ?? [];
                unset($spec['profile_ids']);

                $cards[] = [
                    'template_id' => (int) $template->id,
                    'name' => (string) $template->name,
                    'bank_name' => $template->applicable_bank_id ? ($banks[$template->applicable_bank_id] ?? null) : null,
                    'owned' => isset($owned[(int) $template->id]),
                    'specs' => $spec,
                    // Hồ sơ MCC: ghi chú chung + tài liệu ngân hàng (tải qua route có kiểm tra quyền).
                    'profile' => [
                        'notes' => array_values(array_filter(array_map(fn (int $id): ?string => $profiles[$id]['note'] ?? null, $profileIds))),
                        'documents' => array_merge(...array_map(fn (int $id): array => $profiles[$id]['documents'] ?? [], $profileIds ?: [0])),
                    ],
                    'cashback' => $cashback,
                    'other_cashback' => $other,
                ];
            }

            $categories = Category::query()
                ->whereKey(array_keys($usedCategoryIds))
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (Category $c): array => ['id' => (int) $c->id, 'name' => (string) $c->name])
                ->values()
                ->all();

            return ['cards' => $cards, 'categories' => $categories];
        });
    }

    /**
     * Mức hoàn cao nhất theo danh mục trên MỌI bậc của bản chính sách (rule đang bật,
     * tỷ lệ > 0). Rule combo trải ra từng danh mục thành viên; rule "các danh mục còn
     * lại" (scope other) trả riêng ở phần tử thứ hai.
     *
     * @return array{0: array<int, array<string, mixed>>, 1: array<string, mixed>|null}
     */
    private function cashbackMap($version): array
    {
        $map = [];
        $other = null;

        foreach ($this->tiers->tiersOfVersion($version) as $tier) {
            $tierInfo = [
                'tier_name' => $tier->name,
                'tier_min_spend' => (float) $tier->min_total_spend,
                'tier_cap' => $tier->max_cashback_per_period === null ? null : (float) $tier->max_cashback_per_period,
            ];

            $rules = $this->tiers->rulesForTier($tier);

            // Engine ưu tiên rule danh mục riêng hơn rule combo (CashbackCalculator::pickRule
            // trước pickCombo). Danh mục có rule riêng trong bậc — kể cả 0% — thì KHÔNG nhận
            // mức của combo, vd StepUp: Shopee 0.1% dù nằm trong combo Online 15%.
            $ownRule = [];

            foreach ($rules as $rule) {
                if (($rule['scope_type'] ?? PolicyTierCategory::SCOPE_CATEGORY) !== PolicyTierCategory::SCOPE_OTHER
                    && ($rule['combo_category_ids'] ?? []) === []
                    && (int) ($rule['category_id'] ?? 0) > 0) {
                    $ownRule[(int) $rule['category_id']] = true;
                }
            }

            foreach ($rules as $rule) {
                $percent = (float) $rule['cashback_percent'];

                if ($percent <= 0.0) {
                    continue;
                }

                $entry = $tierInfo + [
                    'percent' => $percent,
                    'category_cap' => $rule['max_cashback_per_category_per_period'] === null ? null : (float) $rule['max_cashback_per_category_per_period'],
                ];

                if (($rule['scope_type'] ?? PolicyTierCategory::SCOPE_CATEGORY) === PolicyTierCategory::SCOPE_OTHER) {
                    if ($other === null || $percent > $other['percent']) {
                        $other = $entry;
                    }

                    continue;
                }

                $members = $rule['combo_category_ids'] ?? [];
                $categoryIds = $members !== []
                    ? array_values(array_filter(array_map('intval', $members), fn (int $id): bool => ! isset($ownRule[$id])))
                    : [(int) ($rule['category_id'] ?? 0)];

                foreach ($categoryIds as $categoryId) {
                    if ($categoryId <= 0) {
                        continue;
                    }

                    if (! isset($map[$categoryId]) || $percent > $map[$categoryId]['percent']) {
                        $map[$categoryId] = $entry;
                    }
                }
            }
        }

        return [$map, $other];
    }

    /**
     * Ghi chú + tài liệu của các hồ sơ MCC áp dụng (một truy vấn). Chỉ trả tên file, dung
     * lượng và URL tải có kiểm tra quyền — KHÔNG lộ đường dẫn lưu trữ.
     *
     * @param  array<int, array<string, mixed>>  $specs
     * @return array<int, array{note: string|null, documents: list<array{name:string, size:string, url:string}>}>
     */
    private function profileInfo(array $specs): array
    {
        $ids = array_values(array_unique(array_merge(...array_map(fn (array $s): array => $s['profile_ids'] ?? [], array_values($specs) ?: [[]]))));

        if ($ids === []) {
            return [];
        }

        return PolicyMccProfile::query()
            ->with(['documents' => fn ($q) => $q->orderBy('id')])
            ->whereKey($ids)
            ->get(['id', 'note'])
            ->mapWithKeys(fn (PolicyMccProfile $p): array => [(int) $p->id => [
                'note' => trim((string) $p->note) === '' ? null : trim((string) $p->note),
                'documents' => $p->documents->map(fn (PolicyMccProfileDocument $d): array => [
                    'name' => (string) $d->original_name,
                    'size' => $d->humanSize(),
                    'url' => route('credit-cards.lookup.document', ['profile' => $p->id, 'document' => $d->id]),
                ])->values()->all(),
            ]])
            ->all();
    }

    /**
     * Mẫu hệ thống mà user đang có thẻ (thẻ đang dùng, chính sách hiện hành trỏ về mẫu).
     *
     * @return array<int, true>
     */
    private function ownedTemplateIds(int $userId): array
    {
        return UserCard::query()
            ->ownedBy($userId)
            ->where('status', UserCard::STATUS_ACTIVE)
            ->whereNull('closed_at')
            ->with('currentPolicy:id,template_id')
            ->get(['id', 'current_policy_id'])
            ->map(fn (UserCard $card): ?int => $card->currentPolicy?->template_id === null ? null : (int) $card->currentPolicy->template_id)
            ->filter()
            ->mapWithKeys(fn (int $id): array => [$id => true])
            ->all();
    }
}
