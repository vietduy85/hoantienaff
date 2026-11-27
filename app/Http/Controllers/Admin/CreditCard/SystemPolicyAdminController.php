<?php

namespace App\Http\Controllers\Admin\CreditCard;

use App\Http\Controllers\Controller;
use App\Models\CreditCard\Bank;
use App\Models\CreditCard\Category;
use App\Models\CreditCard\CategoryCombo;
use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\PolicyVersion;
use App\Support\CreditCard\SystemPolicyPresenter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Trang vận hành (Blade) quản trị "Chính sách hoàn tiền hệ thống".
 *
 * Chỉ chịu trách nhiệm đổ dữ liệu cho view. Mọi ghi (tạo mới / đổi version / sửa
 * metadata) do trang gửi fetch tới `SystemPolicyApiController` — cùng một payload
 * được dùng để test HTTP, giống kiến trúc "trang Blade + JSON API" của module user.
 */
class SystemPolicyAdminController extends Controller
{
    public function __construct(
        private readonly SystemPolicyPresenter $presenter,
    ) {}

    /**
     * Tên thương hiệu hiển thị cho ngân hàng (bảng `credit_card_banks` chỉ có tên
     * pháp lý / mã ngắn như "Kỹ Thương" / "TCB"). Ngân hàng không có ở đây hiện
     * `short_name`.
     */
    private const BANK_LABELS = [
        'vpb' => 'VPBank', 'cakevpb' => 'Cake by VPBank', 'stb' => 'Sacombank', 'mb' => 'MB',
        'msb' => 'MSB', 'lpb' => 'LPBank', 'bidv' => 'BIDV', 'seab' => 'SeABank', 'shbvn' => 'Shinhan',
        'vib' => 'VIB', 'uob' => 'UOB', 'hsbc' => 'HSBC', 'tpb' => 'TPBank', 'ocb' => 'OCB',
        'acb' => 'ACB', 'tcb' => 'Techcombank', 'vietinbank' => 'VietinBank', 'vccb' => 'BVBank',
        'vcb' => 'Vietcombank', 'hdb' => 'HDBank', 'eib' => 'Eximbank', 'shb' => 'SHB', 'woori' => 'Woori',
    ];

    /**
     * Template cũ chưa gắn `applicable_bank_id` (áp dụng mọi ngân hàng) — chỉ để
     * THỐNG KÊ, suy ngân hàng từ tên template. Không đổi phạm vi áp dụng. Thứ tự
     * quan trọng: "cake" đứng trước "vpbank" ("VPBank Cake Freedom Visa").
     */
    private const BANK_NAME_KEYWORDS = [
        'cake' => 'cakevpb', 'vpbank' => 'vpb', 'sacombank' => 'stb', 'msb' => 'msb', 'lpbank' => 'lpb',
        'bidv' => 'bidv', 'seabank' => 'seab', 'shinhan' => 'shbvn', 'mb ' => 'mb',
    ];

    private const NO_BANK = '_chung';

    public function index(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $bankFilter = trim((string) $request->query('bank'));
        // Chu kỳ tính hoàn tiền: '' = tất cả; giá trị lạ bị bỏ qua.
        $cycleFilter = in_array($request->query('cycle'), PolicyTemplate::CYCLES, true) ? (string) $request->query('cycle') : '';
        $cycleOf = fn (PolicyTemplate $template): string => $template->cashback_cycle ?? PolicyTemplate::CYCLE_STATEMENT;

        // Eager-load đủ thứ presenter cần (version mặc định + bậc + quy tắc, số version)
        // để danh sách không chạy ~4 query cho MỖI template (trước: ~230 query/trang).
        $all = PolicyTemplate::query()
            ->system()
            ->with(['applicableBank', 'blueprints.tiers.tierCategoryRules'])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $banksBySlug = Bank::query()->get()->keyBy('slug');
        $bankOf = fn (PolicyTemplate $template): string => $template->applicableBank?->slug
            ?? $this->bankSlugFromName($template->name)
            ?? self::NO_BANK;

        $bankStats = $all->groupBy($bankOf)
            ->map(fn ($group, string $slug) => [
                'slug' => $slug,
                'label' => $this->bankLabel($slug, $banksBySlug->get($slug)),
                'count' => $group->count(),
            ])
            ->sortBy([['count', 'desc'], ['label', 'asc']])
            ->values();

        $matchedIds = PolicyTemplate::query()
            ->system()
            ->when($search !== '', function (Builder $query) use ($search): void {
                $needle = '%'.$search.'%';

                $query->where(function (Builder $inner) use ($needle): void {
                    $inner->where('name', 'like', $needle)
                        ->orWhere('applicable_product_match', 'like', $needle)
                        ->orWhere('description', 'like', $needle)
                        ->orWhereHas('applicableBank', function (Builder $bank) use ($needle): void {
                            $bank->where('name', 'like', $needle)
                                ->orWhere('short_name', 'like', $needle)
                                ->orWhere('aliases', 'like', $needle);
                        });
                });
            })
            ->pluck('id')
            ->flip();

        $templates = $all
            ->filter(fn (PolicyTemplate $template) => $matchedIds->has($template->id)
                && ($bankFilter === '' || $bankOf($template) === $bankFilter)
                && ($cycleFilter === '' || $cycleOf($template) === $cycleFilter))
            ->map(fn (PolicyTemplate $template) => $this->presenter->template($template) + [
                'bank_label' => $this->bankLabel($bankOf($template), $banksBySlug->get($bankOf($template))),
            ])
            ->values();

        return view('admin.credit-card-policies.index', [
            'templates' => $templates,
            'search' => $search,
            'bankFilter' => $bankFilter,
            'bankStats' => $bankStats,
            'cycleFilter' => $cycleFilter,
            'cycleCounts' => $all->countBy($cycleOf)->all(),
            'totalCount' => $all->count(),
            'bankCount' => $bankStats->where('slug', '!=', self::NO_BANK)->count(),
            'canManage' => $request->user()->hasPermissionTo('credit-cards.manage'),
        ]);
    }

    public function create(): View
    {
        return view('admin.credit-card-policies.create', [
            'categories' => $this->systemCategories(),
            'combos' => $this->systemCombos(),
        ]);
    }

    public function show(Request $request, PolicyTemplate $template): View
    {
        $presented = $this->presenter->template($template, withDetails: true);

        return view('admin.credit-card-policies.show', [
            'template' => $presented,
            'versions' => $template->blueprints()->get()
                ->map(fn ($blueprint) => $this->presenter->blueprint($blueprint))
                ->all(),
            'categories' => $this->systemCategories(),
            // Trang Xem: nạp cả combo đã ẩn để rule cũ vẫn hiện đúng tên.
            'combos' => $this->systemCombos(withInactive: true),
            'initial' => $this->editorInitial($presented),
            'canManage' => $request->user()->hasPermissionTo('credit-cards.manage'),
        ]);
    }

    public function edit(Request $request, PolicyTemplate $template): View
    {
        $templateView = $this->presenter->template($template);

        // Luồng "Chỉnh sửa version N": `?version=` trỏ đúng blueprint được sửa.
        // Editor khởi tạo bằng cấu hình CHÍNH version đó; khi lưu, `source_version_id`
        // = version đó để version mới được copy từ nó (không bị lệch so với màn hình).
        $blueprint = $this->resolveVersionForEdit($template, $request->integer('version') ?: null);

        $presented = $templateView;
        $presented['version_no'] = $blueprint?->version_no;
        $presented['effective_from'] = $blueprint?->effective_from?->toDateString();
        $presented['effective_to'] = $blueprint?->effective_to?->toDateString();
        $presented['min_total_spend'] = $blueprint === null ? null : (float) $blueprint->min_total_spend;
        $presented['tiers'] = $blueprint === null ? [] : $this->presenter->blueprint($blueprint)['tiers'];
        $presented['spend_qualification'] = $blueprint === null ? null : $this->presenter->spendQualification((int) $blueprint->id);

        return view('admin.credit-card-policies.edit', [
            'template' => $presented,
            'templateId' => $template->id,
            'sourceVersionId' => $blueprint?->id,
            'editingVersionNo' => $blueprint?->version_no,
            'initial' => $this->editorInitial($presented),
            'categories' => $this->systemCategories(),
            // Sửa: nạp cả combo đã ẩn — rule đang trỏ vào combo bị ẩn không được
            // mất nhãn khi mở lại editor.
            'combos' => $this->systemCombos(withInactive: true),
        ]);
    }

    /**
     * Mở EDITOR clone cho chính sách hệ thống (GET — KHÔNG ghi DB).
     *
     * Đúng luồng admin bấm [📋 Clone]: mở trang "Chỉnh sửa" đã hydrate từ CHÍNH
     * blueprint mặc định của nguồn (name đổi thành "X - Copy"), mode=clone. Khi
     * admin bấm [Lưu thành chính sách mới], editor POST JSON tới API clone
     * (`SystemPolicyApiController::clone`) → tạo template hệ thống MỚI trong một
     * transaction; chính sách gốc không hề bị thay đổi.
     */
    public function cloneForm(Request $request, PolicyTemplate $template): View|RedirectResponse
    {
        if (! $template->blueprints()->exists()) {
            return redirect()->route('admin.credit-card-policies.index')
                ->with('error', 'Chính sách hệ thống chưa có version nào để clone.');
        }

        $blueprint = $template->defaultBlueprint() ?? $template->currentBlueprint();

        $presented = $this->presenter->template($template);
        $presented['name'] = $template->name.' - Copy';
        $presented['version_no'] = $blueprint?->version_no;
        $presented['effective_from'] = $blueprint?->effective_from?->toDateString();
        $presented['effective_to'] = $blueprint?->effective_to?->toDateString();
        $presented['min_total_spend'] = $blueprint === null ? null : (float) $blueprint->min_total_spend;
        $presented['tiers'] = $blueprint === null ? [] : $this->presenter->blueprint($blueprint)['tiers'];
        $presented['spend_qualification'] = $blueprint === null ? null : $this->presenter->spendQualification((int) $blueprint->id);

        return view('admin.credit-card-policies.edit', [
            'template' => $presented,
            'templateId' => $template->id,
            'sourceVersionId' => $blueprint?->id,
            'editingVersionNo' => null,
            'initial' => $this->editorInitial($presented),
            'categories' => $this->systemCategories(),
            'combos' => $this->systemCombos(withInactive: true),
            'cloneMode' => true,
            'sourceName' => $template->name,
        ]);
    }

    private function bankSlugFromName(string $name): ?string
    {
        $haystack = mb_strtolower($name.' ');

        foreach (self::BANK_NAME_KEYWORDS as $keyword => $slug) {
            if (str_contains($haystack, $keyword)) {
                return $slug;
            }
        }

        return null;
    }

    private function bankLabel(string $slug, ?Bank $bank): string
    {
        if ($slug === self::NO_BANK) {
            return 'Chung (không theo ngân hàng)';
        }

        return self::BANK_LABELS[$slug] ?? $bank?->short_name ?? strtoupper($slug);
    }

    /**
     * Chọn blueprint nguồn cho trang sửa: version cụ thể nếu có, ngược lại default.
     */
    private function resolveVersionForEdit(PolicyTemplate $template, ?int $versionId): ?PolicyVersion
    {
        if ($versionId !== null) {
            $version = PolicyVersion::query()
                ->where('id', $versionId)
                ->where('template_id', $template->id)
                ->whereNull('user_card_id')
                ->first();

            if ($version !== null) {
                return $version;
            }
        }

        return $template->defaultBlueprint();
    }

    /**
     * Dữ liệu khởi tạo cho editor Alpine trên trang "Chỉnh sửa".
     *
     * @param  array<string, mixed>  $presented
     * @return array<string, mixed>
     */
    private function editorInitial(array $presented): array
    {
        return [
            'name' => $presented['name'],
            'description' => $presented['description'],
            'effective_from' => $presented['effective_from'] ?? now()->toDateString(),
            'status' => $presented['is_active'] ? 'published' : 'draft',
            'min_total_spend' => $presented['min_total_spend'] ?? 0,
            'tiers' => $presented['tiers'] ?? [],
            // Điều kiện hoàn tiền đặc biệt của version đang xem/sửa (26/11/2026). Thiếu
            // khoá này thì trang hiện "Không sử dụng", và vì editor quản trị LUÔN gửi
            // `spend_qualification` khi lưu ⇒ lưu là XOÁ điều kiện đang có.
            'spend_qualification' => $presented['spend_qualification'] ?? null,
        ];
    }

    /**
     * @return array<int, array{id:int, name:string}>
     */
    private function systemCategories(): array
    {
        return Category::query()
            ->system()
            ->active()
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->map(fn (Category $category) => ['id' => $category->id, 'name' => $category->name])
            ->values()
            ->all();
    }

    /**
     * Combo HỆ THỐNG đang bật — mục tiêu thứ hai cho rule (danh mục | combo | fallback).
     *
     * Chỉ combo active mới chọn được: combo đã ẩn làm rule cũ mất hiệu lực, và rule
     * đang trỏ vào combo bị ẩn vẫn phải đọc lại được tên để hiển thị ở chế độ Xem.
     *
     * @return array<int, array{id:int, name:string, category_count:int}>
     */
    private function systemCombos(bool $withInactive = false): array
    {
        return CategoryCombo::query()
            ->system()
            ->when(! $withInactive, fn (Builder $query) => $query->active())
            ->with('items')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->map(fn (CategoryCombo $combo) => [
                'id' => $combo->id,
                'name' => $combo->name,
                'category_count' => $combo->items->count(),
            ])
            ->values()
            ->all();
    }
}
