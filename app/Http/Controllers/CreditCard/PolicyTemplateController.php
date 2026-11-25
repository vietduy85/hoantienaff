<?php

namespace App\Http\Controllers\CreditCard;

use App\Http\Controllers\Controller;
use App\Models\CreditCard\Policy;
use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\PolicyTier;
use App\Models\CreditCard\PolicyVersion;
use App\Services\CreditCard\PolicyChoiceService;
use App\Support\CreditCard\SystemPolicyPresenter;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * API xem mẫu chính sách (Phase 1C).
 *
 * ---------------------------------------------------------------------------
 * CHỈ ĐỌC
 * ---------------------------------------------------------------------------
 * Không có `store` / `update` / `destroy` ở đây cố ý. Mẫu được tạo bằng
 * `POST /the/{card}/chinh-sach/mau` (`PolicyService::saveAsUserTemplate()`) chứ
 * không phải nhập tay: nhập tay nghĩa là phải chọn danh mục và viết tỷ lệ, dễ
 * tạo ra cấu hình không khớp với thẻ nào. Mẫu hệ thống do admin quản lý, không
 * sửa được từ màn hình user.
 *
 * ---------------------------------------------------------------------------
 * DANH SÁCH ĐÃ LỌC SẴN
 * ---------------------------------------------------------------------------
 * `PolicyTemplate::scopeSelectableBy()` trả về template HỆ THỐNG + template RIÊNG
 * của chính user. Lọc ở tầng truy vấn thay vì lọc tay trong PHP để không bao giờ
 * lọt một bản ghi ngoài ý muốn ra response.
 */
class PolicyTemplateController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly SystemPolicyPresenter $presenter,
        private readonly PolicyChoiceService $choices,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', PolicyTemplate::class);

        $templates = PolicyTemplate::query()
            ->selectableBy((int) $request->user()->id)
            ->with('defaultVersion')
            ->orderBy('name')
            ->get();

        // Nạp sẵn blueprint + số bậc/số rule danh mục của MỌI mẫu trong vài truy vấn
        // (trước đây truy vấn theo từng mẫu và từng bậc ⇒ ~190 truy vấn mỗi lần mở danh sách).
        $preloaded = $this->preloadSummaries($templates);

        return response()->json([
            'data' => $templates->map(fn (PolicyTemplate $template) => $this->present($template, preloaded: $preloaded[$template->id])),
        ]);
    }

    /**
     * Blueprint "mặc định cho user mới" + số bậc/số rule danh mục của từng mẫu, tính gộp.
     * Cùng quy tắc với {@see PolicyTemplate::defaultBlueprint()}: dùng version mặc định nếu
     * còn hợp lệ (thuộc mẫu này, là blueprint rời), không thì version ACTIVE cao nhất.
     *
     * @param  Collection<int, PolicyTemplate>  $templates
     * @return array<int, array{blueprint: PolicyVersion|null, tiers_count: int, categories_count: int}>
     */
    private function preloadSummaries($templates): array
    {
        $needCurrent = $templates->filter(function (PolicyTemplate $template): bool {
            $default = $template->defaultVersion;

            return ! ($default !== null && (int) $default->template_id === (int) $template->id && $default->user_card_id === null);
        })->pluck('id');

        $current = $needCurrent->isEmpty() ? collect() : PolicyVersion::query()
            ->whereNull('user_card_id')
            ->whereIn('template_id', $needCurrent)
            ->where('status', Policy::STATUS_ACTIVE)
            ->orderByDesc('version_no')
            ->get()
            ->unique('template_id')
            ->keyBy('template_id');

        $blueprints = [];
        foreach ($templates as $template) {
            $blueprints[$template->id] = $needCurrent->contains($template->id)
                ? $current->get($template->id)
                : $template->defaultVersion;
        }

        $blueprintIds = collect($blueprints)->filter()->map(fn ($b): int => (int) $b->id)->values();
        $tiers = $blueprintIds->isEmpty() ? collect() : PolicyTier::query()
            ->whereIn('policy_id', $blueprintIds)
            ->withCount(['tierCategoryRules as category_specific_count' => fn ($q) => $q->categorySpecific()])
            ->get(['id', 'policy_id'])
            ->groupBy('policy_id');

        $result = [];
        foreach ($blueprints as $templateId => $blueprint) {
            $own = $blueprint === null ? collect() : ($tiers->get($blueprint->id) ?? collect());
            $result[$templateId] = [
                'blueprint' => $blueprint,
                'tiers_count' => $own->count(),
                'categories_count' => (int) $own->sum('category_specific_count'),
            ];
        }

        return $result;
    }

    /**
     * Blueprint của một mẫu: bậc + rule, để user xem trước khi chọn.
     */
    public function show(Request $request, string $template): JsonResponse
    {
        $model = PolicyTemplate::query()->whereKey((int) $template)->firstOrFail();

        $this->authorize('view', $model);

        return response()->json(['data' => $this->present($model, withDetails: true)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(PolicyTemplate $template, bool $withDetails = false, ?array $preloaded = null): array
    {
        // Bản "đang phát hành cho user mới" = version mặc định (nguồn clone).
        $blueprint = $preloaded !== null ? $preloaded['blueprint'] : $template->defaultBlueprint();

        $data = [
            'id' => $template->id,
            'name' => $template->name,
            'description' => $template->description,
            'scope' => $template->scope,
            'is_system' => $template->isSystemScope(),
            'is_active' => (bool) $template->is_active,
            'version_no' => $blueprint?->version_no,
            'effective_from' => $blueprint?->effective_from?->toDateString(),
            'min_total_spend' => $blueprint?->min_total_spend === null ? null : (float) $blueprint->min_total_spend,
            'max_cashback_total_per_period' => $blueprint?->max_cashback_total_per_period === null
                ? null
                : (float) $blueprint->max_cashback_total_per_period,
            'rounding_mode' => $blueprint?->rounding_mode,
            'tiers_count' => 0,
            'categories_count' => 0,
        ];

        if ($preloaded !== null) {
            $data['tiers_count'] = $preloaded['tiers_count'];
            $data['categories_count'] = $preloaded['categories_count'];
        } elseif ($blueprint !== null) {
            $tiers = $blueprint->tiers()->get();
            $data['tiers_count'] = $tiers->count();
            $data['categories_count'] = $tiers->sum(fn ($tier) => $tier->tierCategoryRules()->categorySpecific()->count());
        }

        if (! $withDetails) {
            return $data;
        }

        if ($blueprint === null) {
            return $data + ['tiers' => [], 'spend_qualification' => null];
        }

        return $data + [
            // Cùng presenter với trang admin và với policy của thẻ: blueprint mà
            // form Thẻ sẽ hydrate vào Policy Editor phải có `transaction_caps`,
            // `target_type`, `spend_from`/`spend_to`/`is_enabled` y hệt, kèm
            // `spend_qualification` để editor hiển thị điều kiện hoàn tiền của
            // mẫu (null = mẫu không có điều kiện).
            'tiers' => $this->presenter->tiers($blueprint),
            'spend_qualification' => $this->presenter->spendQualification((int) $blueprint->id),
            // Danh mục tự chọn (null = mẫu không cho chọn); `picks` = lựa chọn mặc định của mẫu.
            'choice' => ($choice = $this->choices->config($template)) === null
                ? null
                : $choice + [
                    'picks' => $this->choices->picksOf($blueprint, $choice),
                    'rule_options' => $this->choices->ruleOptions($blueprint, $choice),
                ],
        ];
    }
}
