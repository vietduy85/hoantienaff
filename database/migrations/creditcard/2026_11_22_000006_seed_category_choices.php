<?php

use App\Models\CreditCard\PolicyMccCategoryMap;
use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\PolicyTier;
use App\Models\CreditCard\PolicyVersion;
use App\Services\CreditCard\PolicyMccCategoryMapBuilder;
use App\Services\CreditCard\PolicyService;
use App\Services\CreditCard\TierService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Danh mục tự chọn (quản trị duyệt 22/11/2026). Nguồn lựa chọn = thể lệ đang lưu trong hồ sơ:
 *
 *   - VPBank Cake Freedom: chọn 2 trong 9 (bỏ "Dịch vụ chuyên nghiệp, Ví điện tử" — chưa có danh mục);
 *     "Hàng không" (4511) tách thành danh mục mới để không trùng nhóm cố định "Đại lý du lịch" (4722).
 *   - Cake 2in1 Premium, VIB Cash Back (bỏ Marketing), VIB Family Link, MSB mDigi, VPBank Flex
 *     (Phụ lục 03 thể lệ VPBank Loyalty; bỏ Thể thao): chọn 1.
 *   - VIB One Card Gold/Platinum/Signature: chọn tối đa 1/2/3 DMCT.
 *   - SeABank FlexCard: chọn 1–3 trong 6 (Ăn uống chỉ MCC 5814 ⇒ 5811/5812/5813 về "Chi tiêu khác").
 *
 * Mỗi mẫu: blueprint VERSION MỚI = version mặc định + rule (đang TẮT) cho các lựa chọn chưa có rule,
 * cùng tỷ lệ/trần của nhóm theo thể lệ; ghi `choice_config`. Thẻ đang dùng không đổi gì — lựa chọn
 * khác mặc định được bổ sung khi người dùng chọn (PolicyChoiceService). Chạy lại an toàn.
 * down(): chỉ xoá `choice_config` (version cũ vẫn trong lịch sử, rule tắt không ảnh hưởng tính tiền).
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    private const EFFECTIVE = '2026-11-22';

    private const NOTE = 'Version (22/11/2026): thêm rule cho các danh mục tự chọn (đang tắt, bật theo lựa chọn của chủ thẻ).';

    private const HINT = 'Chọn danh mục tự chọn ngay dưới ô "Chọn chính sách" ở form thẻ — đúng danh mục bạn đã đăng ký với ngân hàng.';

    /** @var array<string, int> */
    private array $cat = [];

    public function up(): void
    {
        $db = DB::connection($this->connection);
        if (! $db->table('credit_card_categories')->where('scope', 'system')->where('slug', 'am-thuc-an-uong')->exists()) {
            return; // DB mới chưa seed.
        }

        $this->ensureCategory();
        $this->cat = $db->table('credit_card_categories')->where('scope', 'system')->pluck('id', 'slug')->map(fn ($i): int => (int) $i)->all();
        $healthCombo = $this->ensureHealthCombo();

        foreach ($this->definitions($healthCombo) as $slug => $def) {
            $template = PolicyTemplate::query()->system()->where('slug', $slug)->first();
            if ($template === null) {
                continue;
            }
            $this->addDisabledRules($template, $def['add']);
            $db->table('credit_card_policy_templates')->where('id', $template->id)->update([
                'choice_config' => json_encode($def['config'], JSON_UNESCAPED_UNICODE),
                'option_hint' => self::HINT,
                'updated_at' => now(),
            ]);
            $this->adminMaps($template, $def['maps'] ?? []);
            app(PolicyMccCategoryMapBuilder::class)->build($template->refresh(), true);
        }
    }

    public function down(): void
    {
        DB::connection($this->connection)->table('credit_card_policy_templates')->whereNotNull('choice_config')->update(['choice_config' => null]);
    }

    /** @return array<string, array<string, mixed>> */
    private function definitions(?string $healthCombo): array
    {
        $opt = fn (string $key, string $label, ?string $detail, array $targets): array => compact('key', 'label', 'detail', 'targets');
        $travel = ['cat:ve-may-bay-du-lich', 'cat:khach-san-luu-tru'];
        $vibOne = [
            $opt('mua-sam', 'Mua sắm', 'Thời trang, điện máy, sách, làm đẹp, bách hoá', ['combo:vib-one-card-mua-sam']),
            $opt('du-lich', 'Du lịch', 'Hàng không, đại lý du lịch, khách sạn (MCC 4511, 4722, 7011)', $travel),
            $opt('giao-duc', 'Giáo dục', 'MCC 8211, 8220, 8241, 8244, 8249, 8299', ['cat:giao-duc-hoc-phi']),
            $opt('bao-hiem', 'Bảo hiểm', 'MCC 6300', ['cat:bao-hiem']),
        ];
        $vibOneRule = 'Đăng ký DMCT trên MyVIB, đổi tối đa 1 lần/kỳ sao kê.';

        return [
            'vpbank-cake-freedom-visa' => [
                // Lựa chọn mới cùng cấu hình với "Siêu thị" (20%, 200.000đ/danh mục, trần/giao dịch).
                'add' => ['like' => 'sieu-thi-tien-loi', 'slugs' => ['am-thuc-an-uong', 'cua-hang-tien-loi', 'bao-hiem', 'khach-san-luu-tru', 'hang-khong', 'rap-chieu-phim']],
                'maps' => [
                    ['4511', 'hang-khong', 'Cake Freedom: "Hàng không" là danh mục tự chọn, tách khỏi nhóm cố định Đại lý du lịch (4722).'],
                    ['7832', 'rap-chieu-phim', 'Cake Freedom: "Rạp chiếu phim" (MCC 7832) là danh mục tự chọn.'],
                ],
                'config' => ['min' => 2, 'max' => 2, 'change_rule' => 'Thể lệ Cake: đổi danh mục trong kỳ T thì áp dụng từ kỳ T+1.', 'options' => [
                    $opt('sieu-thi', 'Siêu thị', 'MCC 5411', ['cat:sieu-thi-tien-loi']),
                    $opt('an-uong', 'Ăn uống', 'MCC 5812, 5814', ['cat:am-thuc-an-uong']),
                    $opt('di-chuyen', 'Di chuyển', 'MCC 4121', ['cat:goi-xe-di-chuyen']),
                    $opt('tien-loi', 'Cửa hàng tiện lợi', 'MCC 5499', ['cat:cua-hang-tien-loi']),
                    $opt('bao-hiem', 'Bảo hiểm', 'MCC 6300', ['cat:bao-hiem']),
                    $opt('khach-san', 'Khách sạn & lưu trú', 'MCC 7011', ['cat:khach-san-luu-tru']),
                    $opt('hang-khong', 'Hàng không', 'MCC 4511', ['cat:hang-khong']),
                    $opt('rap-phim', 'Rạp chiếu phim', 'MCC 7832', ['cat:rap-chieu-phim']),
                ]],
            ],
            'cake-2in1-premium' => [
                'add' => ['like' => 'giao-duc-hoc-phi', 'slugs' => ['dien-may', 've-may-bay-du-lich', 'khach-san-luu-tru']],
                'config' => ['min' => 1, 'max' => 1, 'change_rule' => null, 'options' => [
                    $opt('giao-duc', 'Giáo dục', 'MCC 8211, 8220', ['cat:giao-duc-hoc-phi']),
                    $opt('dien-may', 'Đồ điện tử, điện máy', 'MCC 5722, 5732', ['cat:dien-may']),
                    $opt('du-lich', 'Du lịch, khách sạn, hàng không', 'MCC 4511, 4722, 7011', $travel),
                ]],
            ],
            'vpbank-flex' => [
                'add' => ['like' => 'am-thuc-an-uong', 'slugs' => ['ve-may-bay-du-lich', 'khach-san-luu-tru', 'thoi-trang', 'cham-soc-sac-dep']],
                'config' => ['min' => 1, 'max' => 1, 'change_rule' => 'Tích điểm theo gói gần nhất bạn chọn trước thời điểm xét tích điểm (thể lệ VPBank Loyalty).', 'options' => [
                    $opt('an-uong', 'Ăn uống', 'Ăn uống, đặt đồ ăn', ['cat:am-thuc-an-uong']),
                    $opt('du-lich', 'Du lịch', 'Vé máy bay, dịch vụ lưu trú', $travel),
                    $opt('mua-sam', 'Mua sắm', 'Thời trang, mỹ phẩm & nước hoa', ['cat:thoi-trang', 'cat:cham-soc-sac-dep']),
                ]],
            ],
            'vib-cash-back' => [
                'add' => ['like' => 'am-thuc-an-uong', 'slugs' => ['ung-dung-so-dich-vu-giai-tri', 'rap-chieu-phim']],
                'config' => ['min' => 1, 'max' => 1, 'change_rule' => null, 'options' => [
                    $opt('am-thuc', 'Ẩm thực, nhà hàng', 'MCC 5811–5814', ['cat:am-thuc-an-uong']),
                    $opt('giai-tri', 'Giải trí', 'Rạp phim, sự kiện, dịch vụ số giải trí', ['cat:ung-dung-so-dich-vu-giai-tri', 'cat:rap-chieu-phim']),
                ]],
            ],
            'vib-family-link' => [
                'add' => ['like' => 'giao-duc-hoc-phi', 'slugs' => ['bao-hiem'], 'combos' => array_filter([$healthCombo])],
                'config' => ['min' => 1, 'max' => 1, 'change_rule' => null, 'options' => [
                    $opt('giao-duc', 'Giáo dục', 'MCC 8211, 8220, 8241…', ['cat:giao-duc-hoc-phi']),
                    $opt('y-te', 'Y tế, bệnh viện, nhà thuốc', 'Tối đa 500.000đ cho cả nhóm', $healthCombo === null ? ['cat:y-te-benh-vien'] : ['combo:'.$healthCombo]),
                    $opt('bao-hiem', 'Bảo hiểm', 'MCC 6300', ['cat:bao-hiem']),
                ]],
            ],
            'msb-mdigi-mastercard' => [
                'add' => ['like' => 'am-thuc-an-uong', 'slugs' => ['ve-may-bay-du-lich', 'khach-san-luu-tru', 'ung-dung-so-dich-vu-giai-tri']],
                'config' => ['min' => 1, 'max' => 1, 'change_rule' => 'Thể lệ MSB: đổi 1 lần/kỳ, áp dụng từ ngày đầu kỳ sao kê tiếp theo.', 'options' => [
                    $opt('an-uong', 'Ăn uống', 'MCC 5812, 5813, 5814', ['cat:am-thuc-an-uong']),
                    $opt('du-lich', 'Du lịch (Agoda, Traveloka…)', 'MCC 4722, 7011', $travel),
                    $opt('san-pham-so', 'Sản phẩm số (game, Netflix…)', 'MCC 5815–5818, 4899, 7829, 7841', ['cat:ung-dung-so-dich-vu-giai-tri']),
                ]],
            ],
            'vib-one-card-visa-gold' => [
                'add' => ['like' => 'combo:vib-one-card-mua-sam', 'slugs' => ['ve-may-bay-du-lich', 'khach-san-luu-tru', 'giao-duc-hoc-phi', 'bao-hiem']],
                'config' => ['min' => 1, 'max' => 1, 'change_rule' => $vibOneRule, 'options' => $vibOne],
            ],
            'vib-one-card-visa-platinum' => [
                'add' => ['like' => 'combo:vib-one-card-mua-sam', 'slugs' => ['ve-may-bay-du-lich', 'khach-san-luu-tru', 'giao-duc-hoc-phi', 'bao-hiem']],
                'config' => ['min' => 1, 'max' => 2, 'change_rule' => $vibOneRule, 'options' => $vibOne],
            ],
            'vib-one-card-visa-signature' => [
                'add' => ['like' => 'combo:vib-one-card-mua-sam', 'slugs' => ['ve-may-bay-du-lich', 'khach-san-luu-tru', 'giao-duc-hoc-phi', 'bao-hiem']],
                'config' => ['min' => 1, 'max' => 3, 'change_rule' => $vibOneRule, 'options' => $vibOne],
            ],
            'seabank-visa-flexcard' => [
                // Tỷ lệ riêng từng danh mục theo thể lệ (bảo hiểm/du lịch: mẫu lấy mức thấp 2%).
                'add' => ['like' => 'combo:combo-mua-sam-truc-tuyen', 'rates' => [
                    'sieu-thi-tien-loi' => '15.000', 'cua-hang-tien-loi' => '15.000', 'am-thuc-an-uong' => '8.000', 'giao-duc-hoc-phi' => '5.000',
                    'bao-hiem' => '2.000', 've-may-bay-du-lich' => '2.000', 'khach-san-luu-tru' => '2.000',
                ]],
                'maps' => [
                    ['5811', 'chi-tieu-khac', 'FlexCard: nhóm Ăn uống chỉ gồm MCC 5814 (đồ ăn nhanh).'],
                    ['5812', 'chi-tieu-khac', 'FlexCard: nhóm Ăn uống chỉ gồm MCC 5814 (đồ ăn nhanh).'],
                    ['5813', 'chi-tieu-khac', 'FlexCard: nhóm Ăn uống chỉ gồm MCC 5814 (đồ ăn nhanh).'],
                ],
                'config' => ['min' => 1, 'max' => 3, 'change_rule' => 'Chọn trên SeAMobile → Hoàn tiền linh hoạt, theo từng kỳ sao kê.', 'options' => [
                    $opt('sieu-thi', 'Siêu thị, cửa hàng tiện lợi', 'MCC 5411, 5499', ['cat:sieu-thi-tien-loi', 'cat:cua-hang-tien-loi']),
                    $opt('online', 'Mua sắm trực tuyến', 'TikTok Shop 10%, còn lại 1%', ['combo:combo-mua-sam-truc-tuyen', 'cat:tiktok']),
                    $opt('an-uong', 'Ăn uống (đồ ăn nhanh)', 'Chỉ MCC 5814', ['cat:am-thuc-an-uong']),
                    $opt('giao-duc', 'Giáo dục', 'MCC 8211, 8220', ['cat:giao-duc-hoc-phi']),
                    $opt('bao-hiem', 'Bảo hiểm', 'Mẫu tính 2% (3% chỉ với đối tác SeABank)', ['cat:bao-hiem']),
                    $opt('du-lich', 'Du lịch, hàng không, khách sạn', 'Mẫu tính 2% (3% chỉ với giao dịch nước ngoài)', $travel),
                ]],
            ],
        ];
    }

    /**
     * Thêm rule TẮT cho các lựa chọn chưa có rule, ở mọi bậc đang có rule "mẫu" (`like`): copy cấu
     * hình của rule mẫu, chỉ đổi đích (và tỷ lệ nếu có `rates`). Tạo blueprint version mới.
     *
     * @param  array<string, mixed>  $add
     */
    private function addDisabledRules(PolicyTemplate $template, array $add): void
    {
        $blueprint = $template->defaultBlueprint();
        if ($blueprint === null) {
            return;
        }
        $tiers = $this->payload($blueprint);
        $likeKey = $this->targetKey($add['like']);

        $targets = [];
        foreach (array_keys($add['rates'] ?? []) as $slug) {
            $targets[] = ['cat:'.$slug, $add['rates'][$slug]];
        }
        foreach ($add['slugs'] ?? [] as $slug) {
            $targets[] = ['cat:'.$slug, null];
        }
        foreach ($add['combos'] ?? [] as $slug) {
            $targets[] = ['combo:'.$slug, null];
        }

        $changed = false;
        foreach ($tiers as &$tier) {
            $like = collect($tier['rules'])->first(fn (array $r): bool => $this->ruleKey($r) === $likeKey);
            if ($like === null) {
                continue;
            }
            foreach ($targets as [$target, $rate]) {
                $key = $this->targetKey($target);
                if ($key === null || collect($tier['rules'])->contains(fn (array $r): bool => $this->ruleKey($r) === $key)) {
                    continue;
                }
                [$kind, $id] = explode(':', $key);
                $tier['rules'][] = array_merge($like, [
                    'category_id' => $kind === 'c' ? (int) $id : null,
                    'combo_id' => $kind === 'm' ? (int) $id : null,
                    'name' => null,
                    'is_enabled' => false,
                    'is_quota_category' => false,
                    'note' => null,
                    'sort_order' => count($tier['rules']) + 1,
                ], $rate === null ? [] : ['cashback_percent' => $rate]);
                $changed = true;
            }
        }
        unset($tier);

        if (! $changed) {
            return;
        }

        $db = DB::connection($this->connection);
        $db->transaction(function () use ($db, $template, $blueprint, $tiers): void {
            $all = $db->table('credit_card_policies')->where('template_id', $template->id)->whereNull('user_card_id')->count();
            if ($all === 1 && $blueprint->status === 'superseded' && $blueprint->effective_to !== null && $blueprint->effective_to->lessThan($blueprint->effective_from)) {
                $db->table('credit_card_policies')->where('id', $blueprint->id)->update(['status' => 'active', 'effective_to' => null, 'updated_at' => now()]);
            }

            $new = app(PolicyService::class)->createSystemVersion($template->refresh(), CarbonImmutable::parse(self::EFFECTIVE), [
                'name' => $blueprint->name,
                'min_total_spend' => (string) $blueprint->min_total_spend,
                'max_cashback_total_per_period' => $blueprint->max_cashback_total_per_period,
                'rounding_mode' => $blueprint->rounding_mode,
                'note' => self::NOTE,
                'tiers' => $tiers,
            ]);

            if ($template->default_version_id !== null) {
                $db->table('credit_card_policy_templates')->where('id', $template->id)->update(['default_version_id' => $new->id, 'updated_at' => now()]);
            }
        });
    }

    /** @return array<int, array<string, mixed>> */
    private function payload(PolicyVersion $blueprint): array
    {
        $db = DB::connection($this->connection);
        $tiers = PolicyTier::query()->where('policy_id', $blueprint->id)->orderBy('sort_order')->orderBy('id')->get();
        $rules = $db->table('credit_card_policy_tier_categories')->whereIn('tier_id', $tiers->pluck('id'))->orderBy('sort_order')->orderBy('id')->get()->groupBy('tier_id');

        return $tiers->map(fn (PolicyTier $t): array => [
            'name' => $t->name, 'sort_order' => (int) $t->sort_order, 'min_total_spend' => (string) $t->min_total_spend,
            'max_total_spend' => $t->max_total_spend, 'max_cashback_per_period' => $t->max_cashback_per_period,
            'transaction_caps' => app(TierService::class)->capsPayload($t),
            'rules' => collect($rules->get($t->id, []))->map(fn ($r): array => [
                'scope_type' => $r->scope_type, 'category_id' => $r->category_id, 'combo_id' => $r->combo_id,
                'cashback_percent' => (string) $r->cashback_percent, 'spend_from' => (string) $r->spend_from, 'spend_to' => $r->spend_to,
                'counts_toward_tier_cap' => (bool) $r->counts_toward_tier_cap, 'is_quota_category' => (bool) $r->is_quota_category,
                'max_cashback_per_transaction' => $r->max_cashback_per_transaction, 'max_cashback_per_category_per_period' => $r->max_cashback_per_category_per_period,
                'min_transaction_amount' => $r->min_transaction_amount, 'is_enabled' => (bool) $r->is_enabled, 'note' => $r->note,
                'name' => $r->name, 'sort_order' => (int) $r->sort_order,
            ])->values()->all(),
        ])->all();
    }

    /** @param array<string, mixed> $rule */
    private function ruleKey(array $rule): ?string
    {
        if (($rule['scope_type'] ?? 'category') === 'other') {
            return null;
        }
        if (($rule['category_id'] ?? null) !== null) {
            return 'c:'.(int) $rule['category_id'];
        }

        return ($rule['combo_id'] ?? null) === null ? null : 'm:'.(int) $rule['combo_id'];
    }

    private function targetKey(string $target): ?string
    {
        [$kind, $slug] = str_contains($target, ':') ? explode(':', $target, 2) : ['cat', $target];
        if ($kind === 'cat') {
            return isset($this->cat[$slug]) ? 'c:'.$this->cat[$slug] : null;
        }
        $id = DB::connection($this->connection)->table('credit_card_category_combos')->where('scope', 'system')->where('slug', $slug)->value('id');

        return $id === null ? null : 'm:'.(int) $id;
    }

    /** @param array<int, array{0: string, 1: string, 2: string}> $maps */
    private function adminMaps(PolicyTemplate $template, array $maps): void
    {
        foreach ($maps as [$mcc, $slug, $note]) {
            $categoryId = $this->cat[$slug] ?? null;
            if ($categoryId === null) {
                continue;
            }
            DB::connection($this->connection)->table('credit_card_policy_mcc_category_maps')
                ->where('policy_template_id', $template->id)->where('mcc', $mcc)->update(['is_primary' => false]);
            PolicyMccCategoryMap::query()->updateOrCreate(
                ['policy_template_id' => $template->id, 'mcc' => $mcc, 'category_id' => $categoryId],
                ['source' => PolicyMccCategoryMap::SOURCE_ADMIN, 'is_primary' => true, 'note' => $note],
            );
        }
    }

    private function ensureCategory(): void
    {
        $db = DB::connection($this->connection);
        if ($db->table('credit_card_categories')->where('scope', 'system')->where('slug', 'hang-khong')->exists()) {
            return;
        }
        $db->table('credit_card_categories')->insert([
            'scope' => 'system', 'owner_user_id' => 0, 'name' => 'Hàng không', 'slug' => 'hang-khong',
            'description' => 'Vé máy bay mua trực tiếp của hãng hàng không (MCC 4511). Dùng cho thẻ tách riêng nhóm hàng không (Cake Freedom).',
            'is_active' => true, 'is_default' => false, 'sort_order' => 61, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** Combo "Y tế, nhà thuốc" cho VIB Family Link (trần 500.000đ chung cả nhóm). */
    private function ensureHealthCombo(): ?string
    {
        $slug = 'vib-family-link-y-te-nha-thuoc';
        if (! isset($this->cat['y-te-benh-vien'], $this->cat['nha-thuoc'])) {
            return null;
        }
        $db = DB::connection($this->connection);
        $id = $db->table('credit_card_category_combos')->where('scope', 'system')->where('slug', $slug)->value('id');
        if ($id === null) {
            $id = $db->table('credit_card_category_combos')->insertGetId([
                'scope' => 'system', 'owner_user_id' => 0, 'name' => 'Y tế, nhà thuốc (VIB Family Link)', 'slug' => $slug,
                'description' => 'VIB Family Link — nhóm Y tế, bệnh viện, nhà thuốc: tối đa 500.000đ/kỳ cho cả nhóm.',
                'is_active' => true, 'sort_order' => 77, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        foreach (['y-te-benh-vien', 'nha-thuoc'] as $i => $member) {
            if (! $db->table('credit_card_category_combo_items')->where('combo_id', $id)->where('category_id', $this->cat[$member])->exists()) {
                $db->table('credit_card_category_combo_items')->insert([
                    'combo_id' => $id, 'category_id' => $this->cat[$member], 'sort_order' => $i, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }

        return $slug;
    }
};
