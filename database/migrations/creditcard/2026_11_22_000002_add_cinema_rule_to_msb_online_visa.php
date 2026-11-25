<?php

use App\Models\CreditCard\PolicyTemplate;
use App\Services\CreditCard\PolicyService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * MSB Online Visa: thêm hoàn 10% vé xem phim (22/11/2026).
 *
 * Điều khoản hoàn tiền MSB Visa Online (tài liệu đính kèm hồ sơ): khi tổng chi tiêu kỳ sao kê từ
 * 3.000.000đ, hoàn 10% (1) TMĐT Shopee/Lazada/TikTok và (2) "Mua vé xem phim online" tại CGV, BHD,
 * Lotte, Beta (MCC 7832), Galaxy (5411), Cinestar (5411, 7832); tối đa 300.000đ/kỳ cho cả hợp đồng.
 * Blueprint cũ chỉ có Shopee/Lazada/TikTok ⇒ vé phim đang tính 0%.
 *
 *   1. Tạo danh mục hệ thống `rap-chieu-phim` ("Rạp chiếu phim"). KHÔNG đặt làm danh mục mặc định
 *      của MCC 7832 (thẻ khác vẫn tính 7832 vào "Giải trí" như cũ).
 *   2. Sửa metadata vòng đời: blueprint duy nhất của mẫu đang `superseded` với effective_to trước
 *      effective_from ⇒ đưa về `active` (giống mb-ultimate-jcb 21/11/2026) để tạo version kế tiếp.
 *   3. Tạo blueprint version mới = version hiện tại + rule "Rạp chiếu phim" 10% ở bậc từ 3 triệu
 *      (trần danh mục 300.000đ, tính vào trần bậc 300.000đ); đặt làm version mặc định.
 *   Chỉ chạy khi blueprint mặc định CHƯA có rule rạp phim ⇒ chạy lại an toàn.
 *
 * Quản trị đã chọn (22/11/2026): danh mục mới, chỉ map 7832; Galaxy/Cinestar (5411, trùng siêu
 * thị) để User tự chọn danh mục. Ánh xạ MCC sinh lại bằng `credit-card:mcc-map-build`.
 * Chính sách đã sao chép trên thẻ người dùng KHÔNG đổi ở đây (áp riêng, có báo cáo).
 * down(): không tự hoàn tác (version cũ vẫn trong lịch sử).
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    public const SLUG = 'rap-chieu-phim';

    private const TEMPLATE = 'msb-online-visa';

    private const DESCRIPTION = 'MSB Online Visa: khi tổng chi tiêu kỳ sao kê từ 3.000.000đ, hoàn 10% mua sắm Shopee, Lazada, TikTok và mua vé xem phim (CGV, BHD, Galaxy, Lotte, Beta, Cinestar); tối đa 300.000đ/kỳ. Chi tiêu khác không hoàn. Phí thường niên 399.000đ/năm.';

    private const ROW_NOTE = 'Hoàn 10% vé xem phim: CGV, BHD, Lotte Cinema, Beta Cinema (MCC 7832), Cinestar (5411, 7832), Galaxy Cinema (5411). Mã 5411 trùng siêu thị nên không tự xếp vào Rạp chiếu phim — chọn danh mục "Rạp chiếu phim" khi nhập giao dịch Galaxy/Cinestar.';

    public function up(): void
    {
        $db = DB::connection($this->connection);

        if ($db->table('credit_card_categories')->where('scope', 'system')->where('owner_user_id', 0)->where('slug', 'shopee')->doesntExist()) {
            return; // DB mới chưa seed: seeder tự tạo danh mục.
        }

        $categoryId = $this->ensureCategory();
        $template = PolicyTemplate::query()->system()->where('slug', self::TEMPLATE)->first();

        if ($template === null || ($blueprint = $template->defaultBlueprint()) === null) {
            return;
        }

        $tiers = $db->table('credit_card_policy_tiers')->where('policy_id', $blueprint->id)->orderBy('sort_order')->orderBy('id')->get();
        $rules = $db->table('credit_card_policy_tier_categories')->whereIn('tier_id', $tiers->pluck('id'))->orderBy('sort_order')->orderBy('id')->get()->groupBy('tier_id');

        if ($rules->flatten(1)->contains(fn ($r): bool => (int) $r->category_id === $categoryId)) {
            return;
        }

        // Bậc hoàn tiền (có rule danh mục 10%) — nơi thêm rạp phim, cùng trần như Shopee.
        $target = $tiers->first(fn ($t): bool => collect($rules->get($t->id, []))->contains(fn ($r): bool => $r->scope_type === 'category' && (float) $r->cashback_percent > 0));
        if ($target === null) {
            return;
        }
        $model = collect($rules->get($target->id))->first(fn ($r): bool => $r->scope_type === 'category' && (float) $r->cashback_percent > 0);

        $db->transaction(function () use ($db, $template, $blueprint, $tiers, $rules, $target, $model, $categoryId): void {
            $all = $db->table('credit_card_policies')->where('template_id', $template->id)->whereNull('user_card_id')->get();
            if ($all->count() === 1 && $blueprint->status === 'superseded'
                && $blueprint->effective_to !== null && $blueprint->effective_to->lessThan($blueprint->effective_from)) {
                $db->table('credit_card_policies')->where('id', $blueprint->id)->update(['status' => 'active', 'effective_to' => null, 'updated_at' => now()]);
            }

            $payload = $tiers->map(function ($t) use ($rules, $target, $model, $categoryId): array {
                $items = collect($rules->get($t->id, []))->map(fn ($r): array => $r->scope_type === 'other'
                    ? ['scope_type' => 'other', 'cashback_percent' => (string) $r->cashback_percent, 'counts_toward_tier_cap' => (bool) $r->counts_toward_tier_cap,
                        'min_transaction_amount' => $r->min_transaction_amount, 'sort_order' => (int) $r->sort_order]
                    : ['scope_type' => 'category', 'category_id' => $r->category_id, 'combo_id' => $r->combo_id, 'cashback_percent' => (string) $r->cashback_percent,
                        'spend_from' => (string) $r->spend_from, 'spend_to' => $r->spend_to, 'counts_toward_tier_cap' => (bool) $r->counts_toward_tier_cap,
                        'is_quota_category' => (bool) $r->is_quota_category, 'max_cashback_per_transaction' => $r->max_cashback_per_transaction,
                        'max_cashback_per_category_per_period' => $r->max_cashback_per_category_per_period, 'min_transaction_amount' => $r->min_transaction_amount,
                        'name' => $r->name, 'sort_order' => (int) $r->sort_order])->values();

                if ((int) $t->id === (int) $target->id) {
                    // Chèn trước rule "còn lại" (sort cuối) — sort_order ngay sau rule danh mục cuối.
                    $lastCategory = $items->where('scope_type', 'category')->max('sort_order');
                    $items = $items->map(function (array $i) use ($lastCategory): array {
                        if ($i['scope_type'] === 'other' && $i['sort_order'] > $lastCategory) {
                            $i['sort_order']++;
                        }

                        return $i;
                    })->push([
                        'scope_type' => 'category', 'category_id' => $categoryId, 'combo_id' => null,
                        'cashback_percent' => (string) $model->cashback_percent, 'spend_from' => '0.00', 'spend_to' => null,
                        'counts_toward_tier_cap' => true, 'is_quota_category' => false, 'max_cashback_per_transaction' => null,
                        'max_cashback_per_category_per_period' => $model->max_cashback_per_category_per_period, 'min_transaction_amount' => null,
                        'name' => null, 'sort_order' => $lastCategory + 1,
                    ])->sortBy('sort_order')->values();
                }

                return ['name' => $t->name, 'sort_order' => (int) $t->sort_order, 'min_total_spend' => (string) $t->min_total_spend,
                    'max_total_spend' => $t->max_total_spend, 'max_cashback_per_period' => $t->max_cashback_per_period, 'rules' => $items->all()];
            })->all();

            $new = app(PolicyService::class)->createSystemVersion($template->refresh(), CarbonImmutable::parse('2026-11-22'), [
                'name' => $blueprint->name,
                'min_total_spend' => (string) $blueprint->min_total_spend,
                'max_cashback_total_per_period' => $blueprint->max_cashback_total_per_period,
                'rounding_mode' => $blueprint->rounding_mode,
                'note' => 'Version 2 (22/11/2026): thêm hoàn 10% vé xem phim (Rạp chiếu phim, MCC 7832) theo điều khoản hoàn tiền MSB Visa Online.',
                'tiers' => $payload,
            ]);

            $db->table('credit_card_policy_templates')->where('id', $template->id)
                ->update(['default_version_id' => $new->id, 'description' => self::DESCRIPTION, 'updated_at' => now()]);

            // Ghi chú dòng hồ sơ MCC (chỉ khi còn trống).
            $db->table('credit_card_policy_mcc_rows')
                ->whereIn('policy_mcc_profile_id', $db->table('credit_card_policy_mcc_profiles')->where('policy_template_id', $template->id)->select('id'))
                ->where('row_type', 'included')->where('category_name', 'Mua vé xem phim online')
                ->where(fn ($q) => $q->whereNull('description')->orWhere('description', ''))
                ->update(['description' => self::ROW_NOTE, 'updated_at' => now()]);
        });
    }

    private function ensureCategory(): int
    {
        $db = DB::connection($this->connection);
        $id = $db->table('credit_card_categories')->where('scope', 'system')->where('owner_user_id', 0)->where('slug', self::SLUG)->value('id');

        return $id !== null ? (int) $id : (int) $db->table('credit_card_categories')->insertGetId([
            'scope' => 'system',
            'owner_user_id' => 0,
            'name' => 'Rạp chiếu phim',
            'slug' => self::SLUG,
            'description' => 'Mua vé xem phim tại rạp hoặc online (CGV, BHD, Galaxy, Lotte, Beta, Cinestar — MCC 7832).',
            'is_active' => true,
            'is_default' => false,
            'sort_order' => 131,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // Không tự hoàn tác: version cũ vẫn trong lịch sử blueprint; khôi phục qua quản trị/credit-card:backup.
    }
};
