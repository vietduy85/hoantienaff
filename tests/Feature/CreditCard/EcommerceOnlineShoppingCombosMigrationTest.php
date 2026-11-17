<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\Category;
use App\Models\CreditCard\CategoryCombo;
use App\Models\CreditCard\CategoryComboItem;
use App\Models\CreditCard\Policy;
use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\PolicyTier;
use App\Models\CreditCard\PolicyTierCategory;
use App\Models\CreditCard\Transaction;
use App\Models\User;
use App\Services\CreditCard\CashbackRecordService;
use App\Services\CreditCard\CategoryRuleService;
use App\Services\CreditCard\PolicyCloneService;
use App\Services\CreditCard\StatementPeriodService;
use Carbon\CarbonImmutable;
use Database\Seeders\CreditCardSeeder;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Migration `2026_11_16_000003_ecommerce_and_online_shopping_combos`.
 */
class EcommerceOnlineShoppingCombosMigrationTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private const MIGRATIONS = [
        'database/migrations/creditcard/2026_11_16_000002_add_missing_shinhan_supreme_categories.php',
        'database/migrations/creditcard/2026_11_16_000003_ecommerce_and_online_shopping_combos.php',
        'database/migrations/creditcard/2026_11_16_000005_online_combo_without_foreign_and_platform_exclusions.php',
    ];

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();

        app(CreditCardSeeder::class)->run();

        // Combo sàn TMĐT có sẵn trên DB live (admin tạo), không nằm trong seeder.
        $combo = CategoryCombo::create([
            'scope' => CategoryCombo::SCOPE_SYSTEM,
            'owner_user_id' => CategoryCombo::SYSTEM_OWNER_ID,
            'slug' => 'san-thuong-mai-dien-tu',
            'name' => 'Sàn Thương mại điện tử',
            'is_active' => true,
        ]);
        foreach (['shopee', 'tiki', 'lazada', 'tiktok'] as $i => $slug) {
            CategoryComboItem::create(['combo_id' => $combo->id, 'category_id' => $this->cat($slug)->id, 'sort_order' => $i]);
        }
    }

    #[Test]
    public function tmdt_combo_gains_generic_category_and_is_renamed(): void
    {
        $this->migrate();

        $combo = CategoryCombo::query()->where('slug', 'san-thuong-mai-dien-tu')->firstOrFail();
        $this->assertSame('Combo sàn TMĐT', $combo->name);
        $this->assertEqualsCanonicalizing(
            ['shopee', 'tiki', 'lazada', 'tiktok', 'san-thuong-mai-dien-tu'],
            $this->members($combo),
        );
    }

    #[Test]
    public function online_shopping_combo_is_created_without_foreign_spend(): void
    {
        $this->migrate();

        $combo = CategoryCombo::query()->system()->where('slug', 'combo-mua-sam-truc-tuyen')->firstOrFail();
        $this->assertSame('Combo Mua sắm trực tuyến', $combo->name);
        $this->assertEqualsCanonicalizing([
            'mua-sam-truc-tuyen', 'san-thuong-mai-dien-tu', 'shopee', 'lazada', 'tiktok', 'tiki',
            'ung-dung-so-dich-vu-giai-tri',
        ], $this->members($combo));
    }

    #[Test]
    public function migration_000005_removes_foreign_spend_added_by_an_earlier_run(): void
    {
        // DB đã chạy bản 000003 cũ (combo có "Chi tiêu nước ngoài").
        $this->migrate();
        $combo = CategoryCombo::query()->where('slug', 'combo-mua-sam-truc-tuyen')->firstOrFail();
        CategoryComboItem::create(['combo_id' => $combo->id, 'category_id' => $this->cat('chi-tieu-nuoc-ngoai')->id, 'sort_order' => 99]);

        (require base_path(self::MIGRATIONS[2]))->up();

        $this->assertNotContains('chi-tieu-nuoc-ngoai', $this->members($combo));
    }

    #[Test]
    public function stepup_excludes_shopee_from_online_group_at_base_rate(): void
    {
        $this->makeStepUpTemplate();
        $this->migrate();

        foreach ($this->blueprintTiers('vpbank-stepup-mastercars') as $tier) {
            $rules = $tier->tierCategoryRules()->get();
            $shopee = $rules->firstWhere('category_id', $this->cat('shopee')->id);
            $fallback = $rules->first(fn ($rule) => $rule->isFallback());

            $this->assertNotNull($shopee, 'Bậc '.$tier->name.' phải có rule Shopee.');
            $this->assertSame($fallback->cashback_percent, $shopee->cashback_percent, 'Shopee chỉ hưởng mức cơ bản.');
            $this->assertSame((bool) $fallback->counts_toward_tier_cap, (bool) $shopee->counts_toward_tier_cap);
        }

        // Engine: Shopee không nhận tỷ lệ online của combo, sàn khác vẫn nhận.
        $card = $this->makeUserCard(User::factory()->create()->id, ['statement_day' => 31]);
        $template = PolicyTemplate::query()->system()->where('slug', 'vpbank-stepup-mastercars')->firstOrFail();
        app(PolicyCloneService::class)->attachTemplateToCard($card, $template, CarbonImmutable::parse('2026-09-01'));
        $period = app(StatementPeriodService::class)->resolvePeriodForDate($card, CarbonImmutable::parse('2026-09-10'));
        $shopee = $this->txn($card, $period, '1000000', 'shopee');
        $lazada = $this->txn($card, $period, '1000000', 'lazada');

        app(CashbackRecordService::class)->calculatePeriod($card, $period);

        $fallbackRate = $this->blueprintTiers('vpbank-stepup-mastercars')->first()
            ->tierCategoryRules()->get()->first(fn ($rule) => $rule->isFallback())->cashback_percent;
        $this->assertSame($fallbackRate, $shopee->refresh()->cashback_percent_snapshot);
        $this->assertNotSame($fallbackRate, $lazada->refresh()->cashback_percent_snapshot, 'Lazada vẫn thuộc nhóm online.');
    }

    #[Test]
    public function shinhan_supreme_uses_one_tmdt_combo_rule_per_special_tier(): void
    {
        $this->migrate();

        $combo = CategoryCombo::query()->where('slug', 'san-thuong-mai-dien-tu')->firstOrFail();
        $tiers = $this->blueprintTiers('shinhan-supreme-visa');
        $tmdtIds = collect(['shopee', 'lazada', 'tiki', 'tiktok', 'san-thuong-mai-dien-tu'])->map(fn ($s) => $this->cat($s)->id);

        foreach ($tiers->where('min_total_spend', '>=', 3000000) as $tier) {
            $rules = $tier->tierCategoryRules()->get();
            $this->assertCount(0, $rules->whereIn('category_id', $tmdtIds->all()), 'Không còn rule lẻ cho từng sàn.');

            $comboRule = $rules->firstWhere('combo_id', $combo->id);
            $this->assertNotNull($comboRule);
            $this->assertSame('12.000', $comboRule->cashback_percent);
            $this->assertTrue((bool) $comboRule->counts_toward_tier_cap);
            $this->assertSame($tier->max_cashback_per_period, $comboRule->max_cashback_per_category_per_period);
            $this->assertSame(PolicyTierCategory::SCOPE_OTHER, $tier->tierCategoryRules()->reorder('sort_order', 'desc')->first()->scope_type);
        }
    }

    #[Test]
    public function system_online_shopping_rules_are_retargeted_keeping_rates(): void
    {
        $online = $this->cat('mua-sam-truc-tuyen');
        $before = PolicyTierCategory::query()->where('category_id', $online->id)
            ->whereHas('tier.policyVersion', fn ($q) => $q->whereNull('user_card_id')->whereNull('effective_to'))
            ->get()->keyBy('id');
        $this->assertNotEmpty($before, 'Seeder phải có blueprint dùng danh mục Mua sắm trực tuyến.');

        $this->migrate();

        $combo = CategoryCombo::query()->where('slug', 'combo-mua-sam-truc-tuyen')->firstOrFail();
        foreach ($before as $id => $old) {
            $new = PolicyTierCategory::query()->findOrFail($id);
            $this->assertNull($new->category_id);
            $this->assertSame($combo->id, $new->combo_id);
            $this->assertSame($old->cashback_percent, $new->cashback_percent);
            $this->assertSame($old->spend_from, $new->spend_from);
            $this->assertSame($old->spend_to, $new->spend_to);
            $this->assertSame($old->max_cashback_per_category_per_period, $new->max_cashback_per_category_per_period);
        }
    }

    #[Test]
    public function running_twice_changes_nothing(): void
    {
        $this->migrate();
        $snapshot = [
            CategoryComboItem::query()->orderBy('id')->get(['combo_id', 'category_id'])->toArray(),
            PolicyTierCategory::query()->orderBy('id')->get(['id', 'category_id', 'combo_id', 'cashback_percent'])->toArray(),
        ];

        $this->migrate();

        $this->assertSame($snapshot, [
            CategoryComboItem::query()->orderBy('id')->get(['combo_id', 'category_id'])->toArray(),
            PolicyTierCategory::query()->orderBy('id')->get(['id', 'category_id', 'combo_id', 'cashback_percent'])->toArray(),
        ]);
    }

    #[Test]
    public function engine_pays_shinhan_12_percent_for_generic_marketplace_category(): void
    {
        $this->migrate();

        $card = $this->makeUserCard(User::factory()->create()->id, ['statement_day' => 31]);
        $template = PolicyTemplate::query()->system()->where('slug', 'shinhan-supreme-visa')->firstOrFail();
        app(PolicyCloneService::class)->attachTemplateToCard($card, $template, CarbonImmutable::parse('2026-09-01'));

        $period = app(StatementPeriodService::class)->resolvePeriodForDate($card, CarbonImmutable::parse('2026-09-10'));
        $generic = $this->txn($card, $period, '1000000', 'san-thuong-mai-dien-tu');
        $lazada = $this->txn($card, $period, '1000000', 'lazada');
        $this->txn($card, $period, '1000000', 'am-thuc-an-uong');

        app(CashbackRecordService::class)->calculatePeriod($card, $period);

        $this->assertSame('12.000', $generic->refresh()->cashback_percent_snapshot);
        $this->assertSame('120000.00', $generic->cashback_amount_snapshot);
        $this->assertSame('12.000', $lazada->refresh()->cashback_percent_snapshot);
        $this->assertSame('120000.00', $lazada->cashback_amount_snapshot);
    }

    /**
     * VPBank StepUp có trên DB live (admin tạo), không nằm trong seeder: dựng bản
     * tối giản — 1 bậc, Mua sắm trực tuyến 15%, còn lại 0,1%.
     */
    private function makeStepUpTemplate(): void
    {
        $template = PolicyTemplate::create([
            'scope' => PolicyTemplate::SCOPE_SYSTEM,
            'owner_user_id' => PolicyTemplate::SYSTEM_OWNER_ID,
            'name' => 'VPBank StepUp Mastercard',
            'slug' => 'vpbank-stepup-mastercars',
            'is_builtin' => true,
            'is_active' => true,
        ]);
        $blueprint = Policy::create([
            'template_id' => $template->id,
            'version_no' => 1,
            'status' => Policy::STATUS_ACTIVE,
            'name' => 'VPBank StepUp Mastercard',
            'effective_from' => '2026-01-01',
            'min_total_spend' => 0,
            'rounding_mode' => 'round',
        ]);
        $blueprint->forceFill(['root_policy_id' => $blueprint->id])->save();
        $template->forceFill(['default_version_id' => $blueprint->id])->save();

        $tier = PolicyTier::create([
            'policy_id' => $blueprint->id,
            'name' => 'Bậc 1',
            'sort_order' => 1,
            'min_total_spend' => 0,
            'max_cashback_per_period' => '400000.00',
        ]);
        $rules = app(CategoryRuleService::class);
        $rules->ensureSingleFallback($tier, ['cashback_percent' => '0.100', 'counts_toward_tier_cap' => false]);
        $rules->create($tier, [
            'category_id' => $this->cat('mua-sam-truc-tuyen')->id,
            'counts_toward_tier_cap' => true,
            'cashback_percent' => '15.000',
            'spend_from' => 0,
        ]);
    }

    private function migrate(): void
    {
        foreach (self::MIGRATIONS as $path) {
            (require base_path($path))->up();
        }
    }

    private function cat(string $slug): Category
    {
        return Category::query()->where('scope', Category::SCOPE_SYSTEM)->where('slug', $slug)->firstOrFail();
    }

    private function members(CategoryCombo $combo): array
    {
        return Category::query()->whereIn('id', $combo->items()->pluck('category_id'))->pluck('slug')->all();
    }

    private function blueprintTiers(string $slug)
    {
        return PolicyTemplate::query()->system()->where('slug', $slug)->firstOrFail()
            ->blueprint()->firstOrFail()->tiers()->get();
    }

    private function txn($card, $period, string $amount, string $slug): Transaction
    {
        return Transaction::create([
            'user_card_id' => $card->id,
            'statement_period_id' => $period->id,
            'category_id' => $this->cat($slug)->id,
            'transaction_date' => '2026-09-05',
            'amount' => $amount,
            'source' => Transaction::SOURCE_MANUAL,
        ]);
    }
}
