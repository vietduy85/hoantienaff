<?php

namespace App\Services\CreditCard;

use App\Models\CreditCard\Category;
use App\Models\CreditCard\MccCode;
use App\Models\CreditCard\PolicyMccCategoryMap;
use App\Models\CreditCard\PolicyTemplate;
use App\Support\CreditCard\CategoryIcon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Dữ liệu khối "Ánh xạ MCC → danh mục" hiện trong trang chính sách hoàn tiền (user chỉ xem,
 * Admin sửa). Gom theo DANH MỤC, sắp theo tên danh mục; mỗi danh mục kèm các MCC của nó.
 */
class PolicyMccCategoryMapPresenter
{
    public function __construct(private readonly PolicyMccCategoryMapBuilder $builder) {}

    /**
     * @return array<string, mixed>
     */
    public function present(PolicyTemplate $template, bool $canManage): array
    {
        $rows = PolicyMccCategoryMap::query()
            ->where('policy_template_id', $template->id)
            ->with('category:id,name,slug,scope')
            ->orderBy('mcc')->orderByDesc('is_primary')->orderBy('id')
            ->get();

        $descriptions = MccCode::query()->whereIn('mcc', $rows->pluck('mcc')->unique())->pluck('description_vi', 'mcc');
        $byMcc = $rows->groupBy('mcc');

        $groups = $rows->groupBy('category_id')->map(function (Collection $maps) use ($descriptions, $byMcc): array {
            $category = $maps->first()->category;

            return [
                'category_id' => (int) $category->id,
                'name' => (string) $category->name,
                'icon' => CategoryIcon::for($category),
                'kind' => $this->kind($category->slug),
                'texts' => [],
                'mccs' => $maps->map(fn (PolicyMccCategoryMap $m): array => [
                    'id' => (int) $m->id,
                    'mcc' => (string) $m->mcc,
                    'description' => $descriptions[$m->mcc] ?? null,
                    'is_primary' => (bool) $m->is_primary,
                    'source' => (string) $m->source,
                    'note' => $m->note,
                    // MCC thuộc nhiều danh mục (combo) ⇒ cho user biết các danh mục còn lại.
                    'also' => $byMcc[$m->mcc]->where('category_id', '!=', $m->category_id)
                        ->map(fn (PolicyMccCategoryMap $o): string => (string) $o->category?->name)->values()->all(),
                ])->values()->all(),
            ];
        })->keyBy('category_id');

        // Nguyên văn các dòng loại trừ của hồ sơ ngân hàng ⇒ hiện dưới "Chi tiêu không hoàn tiền"
        // / "Chi tiêu không tính doanh số" (kể cả dòng không ghi mã MCC) để user tham khảo.
        $texts = collect($this->builder->exclusionTexts($template))->groupBy('kind');
        $special = Category::query()->system()
            ->whereIn('slug', [SpendCategoryTreatment::SLUG_NO_CASHBACK, SpendCategoryTreatment::SLUG_NO_SPEND])
            ->get(['id', 'name', 'slug', 'scope']);

        foreach ($special as $category) {
            $kind = $this->kind($category->slug);
            $lines = $texts->get($kind, collect())
                ->map(fn (array $r): array => ['text' => $r['text'], 'detail' => $r['detail'], 'codes' => $r['codes']])
                ->values()->all();

            if ($lines === []) {
                continue;
            }

            $group = $groups->get($category->id) ?? [
                'category_id' => (int) $category->id,
                'name' => (string) $category->name,
                'icon' => CategoryIcon::for($category),
                'kind' => $kind,
                'mccs' => [],
            ];
            $group['texts'] = $lines;
            $groups->put($category->id, $group);
        }

        // Danh mục hoàn tiền sắp theo tên; "Chi tiêu không hoàn tiền" rồi "Chi tiêu không tính
        // doanh số" luôn nằm dưới cùng.
        $rank = ['no_cashback' => 1, 'no_spend' => 2];
        $groups = $groups->sortBy([
            fn (array $a, array $b): int => ($rank[$a['kind']] ?? 0) <=> ($rank[$b['kind']] ?? 0),
            fn (array $a, array $b): int => Str::lower(Str::ascii($a['name'])) <=> Str::lower(Str::ascii($b['name'])),
        ])->values();

        $data = [
            'template' => ['id' => (int) $template->id, 'name' => (string) $template->name],
            'mcc_count' => $byMcc->count(),
            'groups' => $groups->all(),
            'can_manage' => $canManage,
        ];

        if ($canManage) {
            $data['category_options'] = $this->categoryOptions($template)->values()->all();
            // Dòng hồ sơ MCC chưa ghép được ⇒ Admin cần thêm tay.
            $data['unresolved'] = collect($this->builder->build($template)['report'])
                ->whereIn('status', ['unmatched', 'partial_mcc_default', 'skipped_scoped'])
                ->map(fn (array $r): array => ['row' => $r['row'], 'codes' => $r['codes'], 'status' => $r['status']])
                ->values()->all();
        }

        return $data;
    }

    /**
     * Danh mục chọn được khi thêm ánh xạ: danh mục có rule trong chính sách mặc định của
     * mẫu (kể cả danh mục trong combo) + 3 danh mục đặc biệt. Sắp theo tên.
     *
     * @return Collection<int, array{id:int, name:string}>
     */
    public function categoryOptions(PolicyTemplate $template): Collection
    {
        $blueprint = $template->defaultBlueprint();
        $ids = collect();

        if ($blueprint !== null) {
            $db = DB::connection('creditcard');
            $tierIds = $db->table('credit_card_policy_tiers')->where('policy_id', $blueprint->id)->pluck('id');
            $rules = $db->table('credit_card_policy_tier_categories')->whereIn('tier_id', $tierIds)->get(['category_id', 'combo_id']);
            $ids = $rules->pluck('category_id')->filter()
                ->merge($db->table('credit_card_category_combo_items')->whereIn('combo_id', $rules->pluck('combo_id')->filter())->pluck('category_id'));
        }

        $special = Category::query()->system()->whereIn('slug', SpendCategoryTreatment::SLUGS)->pluck('id');

        return Category::query()->system()->whereIn('id', $ids->merge($special)->unique())
            ->get(['id', 'name'])
            ->map(fn (Category $c): array => ['id' => (int) $c->id, 'name' => (string) $c->name])
            ->sortBy(fn (array $c): string => Str::lower(Str::ascii($c['name'])));
    }

    private function kind(?string $slug): string
    {
        return match ($slug) {
            SpendCategoryTreatment::SLUG_NO_CASHBACK => 'no_cashback',
            SpendCategoryTreatment::SLUG_NO_SPEND => 'no_spend',
            SpendCategoryTreatment::SLUG_OTHER => 'other',
            default => 'cashback',
        };
    }
}
