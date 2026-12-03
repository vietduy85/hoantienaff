<?php

namespace App\Http\Controllers\CreditCard;

use App\Http\Controllers\Controller;
use App\Models\CreditCard\Category;
use App\Models\CreditCard\CategoryCombo;
use App\Models\CreditCard\MccCode;
use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\Report;
use App\Models\CreditCard\SpendingProfile;
use App\Models\CreditCard\SpendQualificationTemplate;
use App\Models\CreditCard\UserCard;
use App\Services\CreditCard\Ai\GeminiDailyUsage;
use App\Services\CreditCard\BankService;
use App\Services\CreditCard\CardRecommendationService;
use App\Services\CreditCard\CategoryService;
use App\Services\CreditCard\CreditCardCardSortService;
use App\Services\CreditCard\CreditCardOverviewPageService;
use App\Services\CreditCard\CreditCardOverviewService;
use App\Services\CreditCard\CreditCardReportService;
use App\Services\CreditCard\CreditCardUserSettingService;
use App\Services\CreditCard\Optimizer\OptimizationCriterion;
use App\Services\CreditCard\Optimizer\OptimizerScope;
use App\Services\CreditCard\Optimizer\PortfolioOptimizerService;
use App\Services\CreditCard\SpendCategoryTreatment;
use App\Services\CreditCard\SpendingProfileService;
use App\Services\CreditCard\SpendQualificationService;
use App\Services\CreditCard\TransactionLine;
use App\Support\CreditCard\CategoryIcon;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Module Thẻ tín dụng — Phase 1A.
 *
 * Phạm vi: đọc dữ liệu thật từ database `hoantien_creditcard` (connection
 * `creditcard`) và hiển thị tối thiểu. KHÔNG có CRUD, KHÔNG có ô nhập cashback,
 * KHÔNG gọi API ngân hàng, KHÔNG nâng cấp module Cashback affiliate.
 *
 * Mọi truy vấn đều scope theo `auth()->id()`. Thẻ của user khác không bao giờ
 * lọt vào response (xem `UserCardPolicy` và test `CreditCardModuleTest`).
 */
class CreditCardController extends Controller
{
    /** Chip danh mục nhanh ở "Gợi ý thẻ" — bộ cố định cho mọi user, theo đúng thứ tự này (30/11/2026). */
    private const DEFAULT_QUICK_CATEGORY_SLUGS = [
        'shopee', 'goi-xe-di-chuyen', 'sieu-thi-tien-loi', 'bao-hiem', 'y-te-benh-vien', 'mua-sam-truc-tuyen',
    ];

    /** Tên ngắn trên chip (tên đầy đủ vẫn ở ô chọn danh mục bên dưới). */
    private const QUICK_CATEGORY_LABELS = [
        'shopee' => 'Shopee',
        'goi-xe-di-chuyen' => 'Di chuyển',
        'sieu-thi-tien-loi' => 'Siêu thị',
        'bao-hiem' => 'Bảo hiểm',
        'y-te-benh-vien' => 'Bệnh viện',
        'mua-sam-truc-tuyen' => 'Mua sắm online',
    ];

    /**
     * Danh mục KHÔNG phải chi tiêu cần tối ưu (lương, phí, ghi có, huỷ, chi không hoàn / không
     * tính doanh số) — ẩn khỏi bảng nhập "Tối ưu bộ thẻ" (user yêu cầu 24/11/2026).
     */
    private const OPTIMIZE_HIDDEN_CATEGORY_SLUGS = [
        'luong', 'phi', 'hoan-tien', 'huy-giao-dich', 'chi-tieu-khong-hoan-tien', 'chi-tieu-khong-tinh-doanh-so',
    ];

    public function __construct(
        private readonly BankService $banks,
        private readonly CategoryService $categories,
        private readonly CreditCardCardSortService $sort,
        private readonly CardRecommendationService $recommendations,
        private readonly PortfolioOptimizerService $optimizer,
        private readonly CreditCardOverviewPageService $overviewPage,
        private readonly CreditCardOverviewService $overview,
    ) {}

    /**
     * Trang tổng quan /thetindung.
     *
     * Bốn chỉ số (tổng số thẻ, tổng hạn mức, tổng chi tiêu, cashback dự kiến) đến
     * từ `CreditCardOverviewService` — aggregate SQL, KHÔNG tính lại cashback ở
     * đây (§8/§9). Danh sách thẻ vẫn render sẵn để mở form được tức thì trên
     * mạng yếu, đúng ưu tiên mobile.
     *
     * Việc THÊM thẻ vẫn chỉ nằm ở Quản lý thẻ: nút "Thêm thẻ" ở đầu trang chỉ là
     * link sang đó. Trang CÓ "+ Nhập giao dịch" — nên cần danh sách thẻ dùng được +
     * danh mục giao dịch được chọn. Cả hai đã lọc ở tầng truy vấn theo `auth()->id()`.
     *
     * Trang KHÔNG hiện "Nhắc chi tiêu": ngày nhắc là metadata phụ (`spending_deadline_day`)
     * chỉ để nhở, còn kỳ sao kê do `statement_day` quyết định — hiện nó gây hiểu nhầm
     * là một mốc hạn chức năng. Ô ngày + ranh giới kỳ đã thay thế vai trò nhắc ngày.
     */
    public function index(Request $request): View
    {
        $userId = (int) auth()->id();
        $today = CarbonImmutable::now();

        // MỘT lượt dựng dữ liệu cho cả trang: 4 chỉ số, "Sắp đến hạn thanh toán",
        // lưới thẻ. Cùng hàm với API `credit-cards.api.overview` nên HTML và JSON
        // không thể lệch nhau. Thứ tự thẻ do `CreditCardCardSortService` quyết định
        // (service DUY NHẤT, dùng chung cho cả ba màn); số liệu khoá theo id thẻ.
        $page = $this->overviewPage->forUser(
            $userId,
            $request->query('sort') ?? $request->cookie('credit-card-overview-sort'),
            $today,
        );

        $userCreditCards = $page['cards'];

        return view('credit-card.index', [
            'userCreditCards' => $userCreditCards,
            'sortMode' => $page['sort_mode'],
            'sortModes' => CreditCardCardSortService::modes(),
            'sortAction' => route('credit-cards.index'),
            'sortStorageKey' => 'credit-card-overview-sort',
            'summary' => $page['summary'],
            // Số liệu từng thẻ: chi tiêu kỳ hiện tại, tiến độ theo `desired_spend`,
            // cashback engine đã ghi và quota hoàn tiền còn lại. Khoá theo id thẻ.
            'cardMetrics' => $page['card_metrics'],
            // Dữ liệu trình bày của trang (bản thật của object `DATA` trong thiết kế).
            'overviewData' => $page['data'],
            'overviewApiUrl' => route('credit-cards.api.overview'),
            // Chỉ thẻ CÒN NHẬN GIAO DỊCH mới hiện trong ô chọn thẻ của form
            // nhập giao dịch. Thẻ đã đóng vẫn hiện ở danh sách để xem lịch sử.
            'transactionCards' => $userCreditCards->filter(fn (UserCard $card): bool => $card->isUsable())->values(),
            'transactionCategories' => $this->categories->selectableFor($userId)
                ->map(fn (Category $category): array => [
                    'id' => (int) $category->id,
                    'name' => $category->name,
                    // Đánh dấu danh mục hệ thống / riêng để UI hiển thị cho rõ,
                    // không phải để quyết định quyền (quyền đã lọc ở truy vấn).
                    'scope' => $category->scope,
                    // Biểu tượng chỉ để trình bày (ô chọn danh mục của form nhập giao dịch).
                    'icon' => \App\Support\CreditCard\CategoryIcon::for($category),
                ])
                ->values()
                ->all(),
            // Ranh giới kỳ hiện tại cho Ô NGÀY (chỉ hiển thị, không chặn ngày).
            'periodBounds' => $page['period_bounds'],
            // Thời gian chi tiêu của KỲ HIỆN TẠI từng thẻ — tính SẴN ở server bằng
            // đúng `StatementPeriodService`, KHÔNG viết công thức kỳ trong Blade/JS.
            'spendingTime' => $page['spending_time'],
            // Sao kê KỲ ĐÃ KẾT THÚC GẦN NHẤT của từng thẻ. CHỈ ĐỌC: không cộng vào
            // `summary`/`cardMetrics`.
            'latestStatements' => $page['latest_statements'],
            'today' => $today->toDateString(),
            // Phí AI đã tiêu hôm nay + ngưỡng cảnh báo (form nhập bằng giọng nói / ảnh).
            'aiDaily' => app(GeminiDailyUsage::class)->state($userId),
        ]);
    }

    /**
     * GET /thetindung/api/tong-quan — dữ liệu trang Tổng quan dạng JSON.
     *
     * Đúng mảng `overviewData` mà trang HTML render (xem
     * {@see CreditCardOverviewPageService}). Trang gọi lại endpoint này sau khi
     * lưu giao dịch hoặc đánh dấu đã trả để cập nhật số mà không tải lại trang.
     * CHỈ ĐỌC, scope theo `auth()->id()`.
     */
    public function overviewData(Request $request): JsonResponse
    {
        $page = $this->overviewPage->forUser(
            (int) auth()->id(),
            $request->query('sort') ?? $request->cookie('credit-card-overview-sort'),
        );

        return response()->json([
            'data' => $page['data'],
            // Cùng `summary` + `card_metrics` mà `credit-cards.api.cards.index` trả trong `meta`
            // (cùng một lần `forPage()`): trang Tổng quan làm mới sau khi lưu giao dịch chỉ cần
            // gọi MỘT endpoint này thay vì hai endpoint tuần tự (mỗi cái tính lại toàn bộ Tổng quan).
            'meta' => [
                'summary' => $page['summary'],
                'card_metrics' => $page['card_metrics'],
            ],
        ]);
    }

    /**
     * /thetindung/quan-ly-the — thêm / sửa thẻ (UX mobile-first).
     *
     * Trang render SẴN danh sách thẻ + danh sách ngân hàng + mẫu chính sách
     * (hệ thống + riêng của user). Render sẵn thay vì gọi JSON API giúp mở form
     * nhanh trên mạng yếu — đúng ưu tiên mobile — và không lặp lại quy tắc scope.
     *
     * `PolicyTemplate::scopeSelectableBy()` đã lọc ở tầng truy vấn: chỉ trả
     * template HỆ THỐNG + template RIÊNG của chính user, nên không thể lọt mẫu
     * của người khác vào danh sách chọn.
     *
     * `ruleCategories` / `ruleCombos` là danh sách target cho Policy Editor (ô
     * "Phạm vi danh mục"). Truyền kèm để editor mở được ngay, đồng thời để danh sách
     * đi qua `scopeSelectableBy()` — lọc ở tầng truy vấn, không bao giờ lộ danh mục
     * hay combo riêng của user khác. Editor này KHÔNG gọi API danh mục.
     */
    public function manage(Request $request): View
    {
        $userId = (int) auth()->id();

        // Trang này là nơi DUY NHẤT cho kéo-thả đổi thứ tự, nên `manual` ở đây
        // còn là hành động ghi; ba chế độ còn lại chỉ xem trước.
        $sortMode = $this->sort->normalizeMode(
            $request->query('sort') ?? $request->cookie('credit-card-management-sort')
        );

        $cards = $this->sort->sort(
            $sortMode,
            UserCard::query()
                ->ownedBy($userId)
                ->with(['bank', 'currentPolicy'])
                ->ordered()
                ->get(),
        );

        // 4 chỉ số tổng ở đầu trang: chỉ để HIỂN THỊ, cùng nguồn với Tổng quan
        // (không tính lại cashback ở đây).
        $overview = $this->overview->forPage($userId);

        return view('credit-card.manage', [
            'overviewSummary' => $overview['summary'],
            'userCreditCards' => $cards,
            'sortMode' => $sortMode,
            'sortModes' => CreditCardCardSortService::modes(),
            'sortAction' => route('credit-cards.manage'),
            'sortStorageKey' => 'credit-card-management-sort',
            'reorderUrl' => route('credit-cards.api.cards.reorder'),
            'ruleCategories' => Category::query()
                ->selectableBy($userId)
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get()
                ->map(fn (Category $category): array => [
                    'id' => $category->id,
                    'name' => $category->name,
                ])
                ->values()
                ->all(),
            'ruleCombos' => CategoryCombo::query()
                ->selectableBy($userId)
                ->with('items')
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get()
                ->map(fn (CategoryCombo $combo): array => [
                    'id' => $combo->id,
                    'name' => $combo->name,
                    'category_count' => $combo->items->count(),
                ])
                ->values()
                ->all(),
            'banks' => $this->banks->selectable(),
            'policyTemplates' => PolicyTemplate::query()
                ->selectableBy($userId)
                ->orderBy('name')
                ->get(),
            'spendQualificationTemplates' => SpendQualificationTemplate::query()
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get()
                ->map(fn (SpendQualificationTemplate $template): array => [
                    'id' => (int) $template->id,
                    'name' => $template->name,
                    // Payload điều kiện kèm sẵn: chọn mẫu là sao chép sang thẻ rồi
                    // chỉnh, KHÔNG gọi thêm API khi mở form (đúng ưu tiên mobile).
                    'spend_qualification' => app(SpendQualificationService::class)
                        ->payloadForTemplate((int) $template->id),
                ])
                ->values()
                ->all(),
        ]);
    }

    /** /thetindung/danh-muc — placeholder giai đoạn sau. */
    public function categories(): View
    {
        return view('credit-card.categories');
    }

    /** /thetindung/so-sanh — "Lựa chọn thẻ": gợi ý thẻ theo nhu cầu chi tiêu. */
    public function compare(
        Request $request,
        SpendingProfileService $profiles,
        CreditCardReportService $reports,
    ): View {
        $userId = (int) auth()->id();
        $selectable = $this->categories->selectableFor($userId);
        $toOption = fn (Category $category): array => [
            'id' => (int) $category->id,
            'label' => CategoryIcon::for($category).' '.$category->name,
            'sublabel' => $category->isSystem() ? 'Hệ thống' : 'Của tôi',
        ];

        return view('credit-card.compare', [
            // Danh mục người dùng được phép chọn — CHỈ hệ thống + riêng của
            // user đang đăng nhập (`Category::scopeSelectableBy`), để form không
            // hiện danh mục của người khác (quyền cũng được kiểm lại ở endpoint).
            // Shape khớp `x-credit-card.searchable-select` (id / label / sublabel).
            'categories' => $selectable->map($toOption)->values()->all(),
            // Bảng nhập "Tối ưu bộ thẻ": bỏ các danh mục không phải chi tiêu cần tối ưu.
            'optimizeCategories' => $selectable
                ->reject(fn (Category $category): bool => in_array((string) $category->slug, self::OPTIMIZE_HIDDEN_CATEGORY_SLUGS, true))
                ->map($toOption)->values()->all(),
            // "Chọn theo mã MCC" (thay cho danh mục): ~300 mã, nhúng thẳng để tìm tức thì.
            // `default_category_id` để tự chọn danh mục; người dùng vẫn đổi được.
            'mccOptions' => MccCode::query()
                ->with('defaultCategory:id,name')
                ->orderBy('mcc')
                ->get(['id', 'mcc', 'description_vi', 'description_en', 'keywords', 'default_category_id'])
                ->map(fn (MccCode $code): array => [
                    'id' => (string) $code->mcc,
                    'label' => $code->mcc.' · '.($code->description_vi ?: $code->description_en),
                    'sublabel' => $code->defaultCategory?->name ?? 'Chưa gán danh mục — chọn danh mục bên trên',
                    'keywords' => (string) $code->keywords,
                    'default_category_id' => $code->default_category_id,
                ])
                ->values()
                ->all(),
            // Tab Tối ưu: bộ chi tiêu đã lưu + báo cáo theo danh mục để tải số khỏi nhập tay.
            'spendingProfiles' => $profiles->forUser($userId)
                ->map(fn (SpendingProfile $p): array => $profiles->toArray($p))
                ->values()
                ->all(),
            'categoryReports' => Report::query()
                ->ownedBy($userId)
                ->where('type', Report::TYPE_BY_CATEGORY)
                ->with('cards')
                ->orderByDesc('updated_at')
                ->get()
                ->map(fn (Report $r): array => [
                    'id' => (int) $r->id,
                    'name' => (string) $r->name,
                    'periods' => $reports->periodOptions($r->cards),
                ])
                ->values()
                ->all(),
            'initialTab' => $request->query('tab') === 'optimize' ? 'optimize' : 'need',
            'initialProfileId' => (int) $request->query('profile', 0),
            // Bản thiết kế "Lựa chọn thẻ": chip danh mục nhanh (bộ cố định) + màu ô thẻ
            // cho danh sách kết quả.
            'quickCategories' => $this->quickCategories($userId),
            'initialCategoryId' => (int) $request->query('cat', 0),
            'cardColors' => UserCard::query()->ownedBy($userId)->get(['id', 'bank_id'])
                ->mapWithKeys(fn (UserCard $card): array => [(int) $card->id => \App\Support\CreditCard\CardColor::for($card)])
                ->all(),
            'palette' => \App\Support\CreditCard\CardColor::PALETTE,
            // Nút "Mở thẻ online" + "Liên hệ Sale" ở thẻ đề xuất — null ⇒ người xem không được thấy.
            'openCard' => app(\App\Services\CreditCard\CardOpeningInfoService::class)->forViewer($request->user()),
        ]);
    }

    /**
     * Chip danh mục nhanh: bộ CỐ ĐỊNH `DEFAULT_QUICK_CATEGORY_SLUGS`, cùng cho mọi user
     * (admin chốt 30/11/2026 — trước đây lấy theo danh mục nhập giao dịch nhiều nhất,
     * không phản ánh danh mục hay hỏi gợi ý). Chỉ giữ danh mục user được phép chọn.
     *
     * Nhãn chip là tên NGẮN (`QUICK_CATEGORY_LABELS`) để 6 ô vừa lưới 3 cột trên điện thoại.
     *
     * @return list<array{id: int, icon: string, label: string}>
     */
    private function quickCategories(int $userId): array
    {
        $selectable = $this->categories->selectableFor($userId)->pluck('id')->map(fn ($id) => (int) $id)->all();

        if ($selectable === []) {
            return [];
        }

        $defaults = Category::query()
            ->where('scope', Category::SCOPE_SYSTEM)
            ->whereIn('slug', self::DEFAULT_QUICK_CATEGORY_SLUGS)
            ->whereIn('id', $selectable)
            ->get()
            ->keyBy('slug');

        return collect(self::DEFAULT_QUICK_CATEGORY_SLUGS)
            ->map(fn (string $slug): ?Category => $defaults->get($slug))
            ->filter()
            ->map(fn (Category $category): array => [
                'id' => (int) $category->id,
                'icon' => CategoryIcon::for($category),
                'label' => self::QUICK_CATEGORY_LABELS[$category->slug] ?? $category->name,
            ])
            ->values()
            ->all();
    }

    /**
     * GET /thetindung/so-sanh/de-xuat — JSON đề xuất thẻ cho một nhu cầu.
     *
     * CHỈ ĐỌC: `CardRecommendationService` mô phỏng trên dữ liệu hiện có, không
     * tạo kỳ sao kê và không ghi snapshot. Mọi truy vấn scope theo `auth()->id()`.
     */
    public function recommendations(Request $request): JsonResponse
    {
        $userId = (int) auth()->id();

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0', 'max:1000000000000'],
            'category_id' => ['required_without:mcc', 'nullable', 'integer'],
            'mcc' => ['nullable', 'regex:/^\d{4}$/'],
            'splittable' => ['sometimes', 'boolean'],
        ], [
            'category_id.required_without' => 'Vui lòng chọn danh mục chi tiêu hoặc mã MCC.',
            'mcc.regex' => 'Mã MCC gồm đúng 4 chữ số.',
        ]);

        $mcc = $validated['mcc'] ?? null;

        // Chọn theo MCC ⇒ danh mục do MCC quyết định (người dùng không chọn lại, kể cả
        // gửi kèm category_id): danh mục mặc định admin gán, hoặc "Chi tiêu khác". Mỗi thẻ
        // sau đó quy MCC về danh mục theo bảng ánh xạ của chính sách thẻ đó.
        if ($mcc !== null) {
            $categoryId = (int) (MccCode::query()->forCode($mcc)->value('default_category_id')
                ?? app(SpendCategoryTreatment::class)->otherId()
                ?? TransactionLine::CATEGORY_OUTSIDE_MCC_GROUPS);

            return response()->json([
                'data' => $this->recommendations->recommend($userId, (string) $validated['amount'], $categoryId, $request->boolean('splittable'), $mcc, $this->includeAnnualFee($request)),
            ]);
        }

        $categoryId = (int) $validated['category_id'];

        // Danh mục phải thuộc phạm vi sử dụng của user: hệ thống đang hoạt động
        // hoặc danh mục riêng của chính họ. Không dùng danh mục của người khác.
        $usable = Category::query()
            ->selectableBy($userId)
            ->whereKey($categoryId)
            ->exists();

        if (! $usable) {
            throw ValidationException::withMessages([
                'category_id' => 'Danh mục không hợp lệ hoặc không thuộc quyền sử dụng của bạn.',
            ]);
        }

        return response()->json([
            'data' => $this->recommendations->recommend($userId, (string) $validated['amount'], $categoryId, $request->boolean('splittable'), null, $this->includeAnnualFee($request)),
        ]);
    }

    /**
     * GET /thetindung/so-sanh/quyen-loi — JSON cho tab "Tìm thẻ theo quyền lợi":
     * danh sách mẫu thẻ hệ thống + thông số sản phẩm + mức hoàn cao nhất theo danh mục.
     * CHỈ ĐỌC; lọc/sắp xếp làm ở trình duyệt.
     */
    public function benefits(\App\Services\CreditCard\CardBenefitSearchService $search): JsonResponse
    {
        return response()->json([
            'data' => $search->catalog((int) auth()->id()),
        ]);
    }

    /**
     * Tuỳ chọn "Tính phí thường niên (quy về tháng)" — mở cho mọi user từ 21/11/2026
     * (trước đó chỉ Admin thử nghiệm). Không tick ⇒ hành vi cũ.
     */
    private function includeAnnualFee(Request $request): bool
    {
        return $request->boolean('include_annual_fee');
    }

    /**
     * GET /thetindung/so-sanh/toi-uu — JSON "Tối ưu bộ thẻ hoàn tiền".
     *
     * Người dùng nhập chi tiêu theo danh mục (key = category id), chọn phạm vi
     * thẻ và tiêu chí; hệ thống trả tối đa 3 phương án phân bổ thực khác nhau,
     * đều tính bằng đúng engine hoàn tiền hiện hành (CHỈ ĐỌC, không ghi DB).
     *
     * Danh mục phải thuộc quyền sử dụng của user (hệ thống hoặc riêng của họ);
     * tiền mỗi danh mục là số nguyên VND ≥ 0 và tổng phải > 0.
     */
    public function optimize(Request $request): JsonResponse
    {
        // Nâng trần thời gian chạy cho RIÊNG request tối ưu (không đổi toàn hệ
        // thống). Thuật toán tự dừng an toàn sớm hơn (xem COMPUTATION_BUDGET_SECONDS)
        // nên không bao giờ chạm trần này; đây chỉ là lớp bảo hiểm.
        if (function_exists('set_time_limit')) {
            @set_time_limit(PortfolioOptimizerService::MAX_COMPUTATION_SECONDS);
        }

        $userId = (int) auth()->id();

        $validated = $request->validate([
            'scope' => ['sometimes', 'string', Rule::in(OptimizerScope::keys())],
            'criterion' => ['sometimes', 'string', Rule::in(OptimizationCriterion::keys())],
            'max_copies_per_card' => ['sometimes', 'integer', 'min:1', 'max:'.PortfolioOptimizerService::MAX_COPIES_LIMIT],
            'max_desired_cards' => ['sometimes', 'integer', 'min:1', 'max:'.PortfolioOptimizerService::MAX_DESIRED_CARDS_LIMIT],
            'amounts' => ['required', 'array'],
            'amounts.*' => ['integer', 'min:0', 'max:1000000000000'],
        ]);

        $amounts = $validated['amounts'] ?? [];

        $usableIds = Category::query()
            ->selectableBy($userId)
            ->pluck('id')
            ->all();

        foreach ($amounts as $categoryId => $amount) {
            if ((int) $amount > 0 && ! in_array((int) $categoryId, $usableIds, true)) {
                throw ValidationException::withMessages([
                    'amounts.'.$categoryId => 'Danh mục không hợp lệ hoặc không thuộc quyền sử dụng của bạn.',
                ]);
            }
        }

        if (array_sum($amounts) <= 0) {
            throw ValidationException::withMessages([
                'amounts' => 'Tổng chi tiêu dự kiến phải lớn hơn 0.',
            ]);
        }

        $scope = $validated['scope'] ?? OptimizerScope::COMPARE;
        $criterion = $validated['criterion'] ?? OptimizationCriterion::BALANCE;
        $maxCopies = PortfolioOptimizerService::clampCopies(
            (int) ($validated['max_copies_per_card'] ?? PortfolioOptimizerService::DEFAULT_MAX_COPIES),
        );
        $maxDesiredCards = PortfolioOptimizerService::clampMaxDesiredCards(
            (int) ($validated['max_desired_cards'] ?? PortfolioOptimizerService::DEFAULT_MAX_DESIRED_CARDS),
        );

        return response()->json([
            'data' => $this->optimizer
                ->withAnnualFee($this->includeAnnualFee($request))
                ->optimize($userId, $scope, $criterion, $amounts, $maxCopies, $maxDesiredCards),
        ]);
    }

    /** /thetindung/cai-dat — tuỳ chọn hiển thị của module. */
    public function settings(): View
    {
        $userId = (int) auth()->id();
        $settings = app(CreditCardUserSettingService::class);

        $moneyUnit = $settings->moneyUnitFor($userId);

        return view('credit-card.settings', [
            'moneyUnit' => $moneyUnit,
            // Ký tự ĐÃ RESOLVE (NULL ⇒ default theo đơn vị) để ô nhập luôn có
            // chữ, kể cả khi người dùng chưa từng cấu hình — đọc không ghi DB.
            'moneyUnitSymbol' => CreditCardUserSettingService::resolveMoneyUnitSymbol(
                $moneyUnit,
                $settings->moneyUnitSymbolFor($userId),
            ),
        ]);
    }

    /**
     * /thetindung/chinh-sach — màn hình cấu hình policy (Phase 1C).
     *
     * Blade KHÔNG nhận dữ liệu policy từ server: nó gọi JSON API cùng origin để
     * tận dụng đúng một đường đọc duy nhất (API), nên không có nguy cơ hai nơi
     * hiển thị khác nhau.
     *
     * Ở đây chỉ truyền danh sách thẻ để chọn; mọi thao tác cấu hình đều qua
     * `PolicyController` / `TierController` / `CategoryRuleController`.
     */
    public function policies(): View
    {
        return view('credit-card.policies', [
            'userCreditCards' => UserCard::query()
                ->ownedBy((int) auth()->id())
                ->with(['bank', 'currentPolicy'])
                ->ordered()
                ->get(),
        ]);
    }
}
