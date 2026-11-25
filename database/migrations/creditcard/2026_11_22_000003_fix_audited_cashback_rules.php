<?php

use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\PolicyVersion;
use App\Services\CreditCard\PolicyService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Sửa luật sau đợt rà "hồ sơ ↔ luật" 22/11/2026 (quản trị duyệt A1, A2, A3).
 *
 *   A1 BIDV Cashback Online Visa: rule TikTok bậc dưới 10 triệu có trần/giao dịch = 0đ ⇒ TikTok
 *      được 0đ thay vì 4%. Bỏ trần 0 (NULL — các rule khác cùng bậc không có trần/giao dịch).
 *   A2 HSBC Cash Back: thể lệ hoàn 1% Chăm sóc sức khỏe (MCC y tế + nhà thuốc), luật lại hoàn 1%
 *      Bảo hiểm ⇒ thay bằng Y tế & Bệnh viện + Nhà thuốc 1%; chi tiêu khác 0,5% ⇒ 0,3%.
 *   A3 VPBank Super Shopee: thể lệ 2% ăn uống, siêu thị (Co.op, BigC, Lotte Mart, Winmart),
 *      Grab/Be tối đa 200.000đ; luật chỉ có ăn uống ⇒ thay bằng combo Ăn uống + Siêu thị + Di
 *      chuyển 2%, trần 200.000đ. Giới hạn: siêu thị tính mọi siêu thị (không lọc 4 chuỗi). Trần
 *      combo là trần chung cả nhóm (CashbackCalculator sửa cùng ngày).
 *
 * Mỗi mục tạo blueprint VERSION MỚI (append-only), chỉ khi cấu hình cũ còn nguyên ⇒ chạy lại an
 * toàn. Blueprint duy nhất bị `superseded` sai (effective_to < effective_from) được đưa về active
 * trước. Chính sách trên thẻ người dùng KHÔNG đổi ở đây (áp riêng, có báo cáo).
 * down(): không tự hoàn tác (version cũ vẫn trong lịch sử).
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    private const EFFECTIVE = '2026-11-22';

    private const COMBO_SLUG = 'vpb-super-shopee-an-uong-sieu-thi-di-chuyen';

    /** @var array<string, int> */
    private array $cat = [];

    public function up(): void
    {
        $db = DB::connection($this->connection);
        $this->cat = $db->table('credit_card_categories')->where('scope', 'system')->pluck('id', 'slug')->map(fn ($i): int => (int) $i)->all();

        if (! isset($this->cat['tiktok'], $this->cat['bao-hiem'], $this->cat['am-thuc-an-uong'])) {
            return; // DB mới chưa seed.
        }

        $this->fixBidv();
        $this->fixHsbc();
        $this->fixSuperShopee();
    }

    private function fixBidv(): void
    {
        $tiktok = $this->cat['tiktok'];
        $this->newVersion('bidv-cashback-online-visa',
            fn (array $tiers): bool => $this->hasRule($tiers, fn (array $r): bool => (int) ($r['category_id'] ?? 0) === $tiktok && ($r['max_cashback_per_transaction'] ?? null) !== null && (float) $r['max_cashback_per_transaction'] === 0.0),
            fn (array $tiers): array => $this->mapRules($tiers, function (array $r) use ($tiktok): array {
                if ((int) ($r['category_id'] ?? 0) === $tiktok && ($r['max_cashback_per_transaction'] ?? null) !== null && (float) $r['max_cashback_per_transaction'] === 0.0) {
                    $r['max_cashback_per_transaction'] = null;
                }

                return [$r];
            }),
            'Version 2 (22/11/2026): bỏ trần 0đ/giao dịch của TikTok bậc dưới 10 triệu (TikTok hoàn 4% theo thể lệ).');
    }

    private function fixHsbc(): void
    {
        $insurance = $this->cat['bao-hiem'];
        $health = $this->cat['y-te-benh-vien'] ?? null;
        $pharmacy = $this->cat['nha-thuoc'] ?? null;
        if ($health === null || $pharmacy === null) {
            return;
        }

        $this->newVersion('hsbc-cash-back',
            fn (array $tiers): bool => $this->hasRule($tiers, fn (array $r): bool => (int) ($r['category_id'] ?? 0) === $insurance)
                && ! $this->hasRule($tiers, fn (array $r): bool => (int) ($r['category_id'] ?? 0) === $health),
            fn (array $tiers): array => $this->mapRules($tiers, function (array $r) use ($insurance, $health, $pharmacy): array {
                if ($r['scope_type'] === 'other' && (float) $r['cashback_percent'] === 0.5) {
                    $r['cashback_percent'] = '0.300';

                    return [$r];
                }
                if ((int) ($r['category_id'] ?? 0) === $insurance) {
                    return [
                        ['category_id' => $health, 'name' => null] + $r,
                        ['category_id' => $pharmacy, 'name' => null, 'sort_order' => $r['sort_order'] + 1] + $r,
                    ];
                }

                return [$r];
            }),
            'Version 2 (22/11/2026): Chăm sóc sức khỏe 1% (Y tế & Bệnh viện, Nhà thuốc) thay cho Bảo hiểm; chi tiêu khác 0,3% theo thể lệ.');
    }

    private function fixSuperShopee(): void
    {
        $food = $this->cat['am-thuc-an-uong'];
        $template = PolicyTemplate::query()->system()->where('slug', 'vpbank-super-shopee-platinum-visa')->first();
        if ($template === null) {
            return;
        }
        $comboId = $this->ensureCombo();

        $this->newVersion('vpbank-super-shopee-platinum-visa',
            fn (array $tiers): bool => $this->hasRule($tiers, fn (array $r): bool => (int) ($r['category_id'] ?? 0) === $food && (float) $r['cashback_percent'] === 2.0),
            fn (array $tiers): array => $this->mapRules($tiers, function (array $r) use ($food, $comboId): array {
                if ((int) ($r['category_id'] ?? 0) === $food && (float) $r['cashback_percent'] === 2.0) {
                    $r['category_id'] = null;
                    $r['combo_id'] = $comboId;
                    $r['name'] = null;
                }

                return [$r];
            }),
            'Version 2 (22/11/2026): 2% Ăn uống + Siêu thị + Di chuyển (Grab/Be), trần 200.000đ, theo thể lệ.');

        DB::connection($this->connection)->table('credit_card_policy_templates')->where('id', $template->id)->update([
            'description' => 'VPBank Super Shopee Platinum Visa: chi tiêu tối thiểu 4 triệu/kỳ — hoàn 10% Shopee và ShopeeFood (tối đa 400.000đ); 2% ăn uống, siêu thị (Co.op, BigC, Lotte Mart, Winmart), Grab, Be (tối đa 200.000đ); 0,1% chi tiêu khác. Mẫu tính 2% cho mọi siêu thị (không lọc 4 chuỗi).',
            'updated_at' => now(),
        ]);
    }

    private function ensureCombo(): int
    {
        $db = DB::connection($this->connection);
        $id = $db->table('credit_card_category_combos')->where('scope', 'system')->where('slug', self::COMBO_SLUG)->value('id');
        if ($id === null) {
            $id = $db->table('credit_card_category_combos')->insertGetId([
                'scope' => 'system', 'owner_user_id' => 0,
                'name' => 'Ăn uống, siêu thị, di chuyển (VPBank Super Shopee)',
                'slug' => self::COMBO_SLUG,
                'description' => 'VPBank Super Shopee Platinum: 2% ăn uống, siêu thị (Co.op, BigC, Lotte Mart, Winmart), Grab/Be — tối đa 200.000đ/kỳ.',
                'is_active' => true, 'sort_order' => 76, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        foreach (['am-thuc-an-uong', 'sieu-thi-tien-loi', 'goi-xe-di-chuyen'] as $i => $slug) {
            if (! $db->table('credit_card_category_combo_items')->where('combo_id', $id)->where('category_id', $this->cat[$slug])->exists()) {
                $db->table('credit_card_category_combo_items')->insert([
                    'combo_id' => $id, 'category_id' => $this->cat[$slug], 'sort_order' => $i, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }

        return (int) $id;
    }

    /**
     * Tạo blueprint version mới từ version mặc định hiện tại khi `$needs` đúng.
     *
     * @param  callable(array<int, array<string, mixed>>): bool  $needs
     * @param  callable(array<int, array<string, mixed>>): array<int, array<string, mixed>>  $mutate
     */
    private function newVersion(string $slug, callable $needs, callable $mutate, string $note): void
    {
        $db = DB::connection($this->connection);
        $template = PolicyTemplate::query()->system()->where('slug', $slug)->first();
        $blueprint = $template?->defaultBlueprint();
        if ($blueprint === null) {
            return;
        }

        $tiers = $this->payload($blueprint);
        if (! $needs($tiers)) {
            return;
        }

        $db->transaction(function () use ($db, $template, $blueprint, $tiers, $mutate, $note): void {
            $all = $db->table('credit_card_policies')->where('template_id', $template->id)->whereNull('user_card_id')->count();
            if ($all === 1 && $blueprint->status === 'superseded' && $blueprint->effective_to !== null && $blueprint->effective_to->lessThan($blueprint->effective_from)) {
                $db->table('credit_card_policies')->where('id', $blueprint->id)->update(['status' => 'active', 'effective_to' => null, 'updated_at' => now()]);
            }

            $new = app(PolicyService::class)->createSystemVersion($template->refresh(), CarbonImmutable::parse(self::EFFECTIVE), [
                'name' => $blueprint->name,
                'min_total_spend' => (string) $blueprint->min_total_spend,
                'max_cashback_total_per_period' => $blueprint->max_cashback_total_per_period,
                'rounding_mode' => $blueprint->rounding_mode,
                'note' => $note,
                'tiers' => $mutate($tiers),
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
        $tiers = $db->table('credit_card_policy_tiers')->where('policy_id', $blueprint->id)->orderBy('sort_order')->orderBy('id')->get();
        $rules = $db->table('credit_card_policy_tier_categories')->whereIn('tier_id', $tiers->pluck('id'))->orderBy('sort_order')->orderBy('id')->get()->groupBy('tier_id');

        return $tiers->map(fn ($t): array => [
            'name' => $t->name, 'sort_order' => (int) $t->sort_order, 'min_total_spend' => (string) $t->min_total_spend,
            'max_total_spend' => $t->max_total_spend, 'max_cashback_per_period' => $t->max_cashback_per_period,
            'rules' => collect($rules->get($t->id, []))->map(fn ($r): array => $r->scope_type === 'other'
                ? ['scope_type' => 'other', 'cashback_percent' => (string) $r->cashback_percent, 'counts_toward_tier_cap' => (bool) $r->counts_toward_tier_cap,
                    'min_transaction_amount' => $r->min_transaction_amount, 'sort_order' => (int) $r->sort_order]
                : ['scope_type' => 'category', 'category_id' => $r->category_id, 'combo_id' => $r->combo_id, 'cashback_percent' => (string) $r->cashback_percent,
                    'spend_from' => (string) $r->spend_from, 'spend_to' => $r->spend_to, 'counts_toward_tier_cap' => (bool) $r->counts_toward_tier_cap,
                    'is_quota_category' => (bool) $r->is_quota_category, 'max_cashback_per_transaction' => $r->max_cashback_per_transaction,
                    'max_cashback_per_category_per_period' => $r->max_cashback_per_category_per_period, 'min_transaction_amount' => $r->min_transaction_amount,
                    'name' => $r->name, 'sort_order' => (int) $r->sort_order])->values()->all(),
        ])->all();
    }

    /** @param array<int, array<string, mixed>> $tiers */
    private function hasRule(array $tiers, callable $match): bool
    {
        foreach ($tiers as $tier) {
            foreach ($tier['rules'] as $rule) {
                if ($match($rule)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<int, array<string, mixed>>  $tiers
     * @param  callable(array<string, mixed>): array<int, array<string, mixed>>  $fn  một rule ⇒ 0..n rule
     * @return array<int, array<string, mixed>>
     */
    private function mapRules(array $tiers, callable $fn): array
    {
        foreach ($tiers as &$tier) {
            $out = [];
            foreach ($tier['rules'] as $rule) {
                array_push($out, ...$fn($rule));
            }
            // Đánh lại thứ tự liên tục (rule thêm vào nằm ngay sau rule gốc).
            foreach ($out as $i => &$rule) {
                $rule['sort_order'] = $i + 1;
            }
            unset($rule);
            $tier['rules'] = $out;
        }
        unset($tier);

        return $tiers;
    }

    public function down(): void
    {
        // Không tự hoàn tác: version cũ vẫn trong lịch sử blueprint; khôi phục qua quản trị/credit-card:backup.
    }
};
