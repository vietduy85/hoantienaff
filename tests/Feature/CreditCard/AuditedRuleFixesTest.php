<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\Category;
use App\Models\CreditCard\MccCode;
use App\Models\CreditCard\PolicyMccCategoryMap;
use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\PolicyTierCategory;
use App\Models\CreditCard\Transaction;
use App\Models\User;
use App\Services\CreditCard\CashbackRecordService;
use App\Services\CreditCard\PolicyCloneService;
use App\Services\CreditCard\PolicyMccCategoryMapBuilder;
use App\Services\CreditCard\PolicyMccProfileService;
use App\Services\CreditCard\PolicyService;
use App\Services\CreditCard\StatementPeriodService;
use Carbon\CarbonImmutable;
use Database\Seeders\CreditCardSeeder;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Sửa luật sau rà soát hồ sơ ↔ luật 22/11/2026 (quản trị duyệt A1–A4).
 * BIDV Cashback Online và VPBank Super Shopee do admin tạo trên live (không có trong seeder) ⇒
 * dựng lại đúng cấu hình live trong test.
 */
class AuditedRuleFixesTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private const MIGRATION = 'database/migrations/creditcard/2026_11_22_000003_fix_audited_cashback_rules.php';

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();
        app(CreditCardSeeder::class)->run();
        // "Nhà thuốc" chỉ có trên DB đang chạy.
        DB::connection('creditcard')->table('credit_card_categories')->insert([
            'scope' => 'system', 'owner_user_id' => 0, 'name' => 'Nhà thuốc', 'slug' => 'nha-thuoc', 'is_active' => true, 'is_default' => false,
            'sort_order' => 95, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    #[Test]
    public function bidv_tiktok_under_10m_earns_4_percent_after_removing_the_zero_per_transaction_cap(): void
    {
        $rule = fn (string $slug, string $pct, string $cap, ?string $txCap = null): array => [
            'scope_type' => 'category', 'category_id' => $this->category($slug)->id, 'cashback_percent' => $pct,
            'counts_toward_tier_cap' => true, 'max_cashback_per_category_per_period' => $cap, 'max_cashback_per_transaction' => $txCap,
        ];
        $template = $this->systemTemplate('BIDV Cashback Online Visa', 'bidv-cashback-online-visa', [
            ['name' => 'Dưới 10tr', 'sort_order' => 1, 'min_total_spend' => 0, 'max_total_spend' => '9999999.00', 'max_cashback_per_period' => '200000.00',
                'rules' => [$rule('shopee', '4.000', '150000.00'), $rule('tiktok', '4.000', '150000.00', '0.00'), ['scope_type' => 'other', 'cashback_percent' => '0.000', 'counts_toward_tier_cap' => false]]],
            ['name' => 'Từ 10tr', 'sort_order' => 2, 'min_total_spend' => '10000000.00', 'max_total_spend' => null, 'max_cashback_per_period' => '500000.00',
                'rules' => [$rule('shopee', '6.000', '300000.00'), $rule('tiktok', '6.000', '300000.00'), ['scope_type' => 'other', 'cashback_percent' => '0.000', 'counts_toward_tier_cap' => false]]],
        ]);

        // Trước khi sửa: TikTok 2 triệu ⇒ 0đ.
        $this->assertSame('0.00', $this->cashbackFor($template, 'tiktok', '2000000'));

        $migration = require base_path(self::MIGRATION);
        $migration->up();
        $v2 = $template->fresh()->defaultBlueprint();
        $this->assertSame(2, (int) $v2->version_no);
        $this->assertSame(0, PolicyTierCategory::query()->whereIn('tier_id', $v2->tiers()->pluck('id'))->where('max_cashback_per_transaction', 0)->count());
        $this->assertSame('80000.00', $this->cashbackFor($template->fresh(), 'tiktok', '2000000'));

        $migration->up(); // chạy lại: không tạo version 3
        $this->assertSame($v2->id, $template->fresh()->defaultBlueprint()->id);
    }

    #[Test]
    public function hsbc_health_replaces_insurance_and_other_spend_drops_to_03_percent(): void
    {
        $template = PolicyTemplate::query()->system()->where('slug', 'hsbc-cash-back')->firstOrFail();
        // Dựng lại cấu hình sai đang có trên live: Bảo hiểm 1%, khác 0,5%.
        $v1 = $template->currentBlueprint();
        $rules = PolicyTierCategory::query()->whereIn('tier_id', $v1->tiers()->pluck('id'))->get();
        $rules->firstWhere('category_id', $this->category('y-te-benh-vien')->id)->forceFill(['category_id' => $this->category('bao-hiem')->id])->save();
        $rules->firstWhere('scope_type', 'other')->forceFill(['cashback_percent' => '0.500'])->save();

        (require base_path(self::MIGRATION))->up();

        $v2 = $template->fresh()->currentBlueprint();
        $this->assertSame(2, (int) $v2->version_no);
        $live = PolicyTierCategory::query()->whereIn('tier_id', $v2->tiers()->pluck('id'))->get();
        $slugs = Category::query()->whereIn('id', $live->pluck('category_id')->filter())->pluck('slug')->all();
        $this->assertEqualsCanonicalizing(['sieu-thi-tien-loi', 'y-te-benh-vien', 'nha-thuoc', 'giao-duc-hoc-phi'], $slugs);
        $this->assertSame('0.300', (string) $live->firstWhere('scope_type', 'other')->cashback_percent);
    }

    #[Test]
    public function super_shopee_pays_2_percent_on_dining_supermarket_and_ride_hailing(): void
    {
        $template = $this->systemTemplate('VPBank Super Shopee Platinum Visa', 'vpbank-super-shopee-platinum-visa', [
            ['name' => 'Dưới 4tr', 'sort_order' => 1, 'min_total_spend' => 0, 'max_total_spend' => '3999999.00', 'max_cashback_per_period' => null,
                'rules' => [['scope_type' => 'other', 'cashback_percent' => '0.000', 'counts_toward_tier_cap' => false]]],
            ['name' => 'Từ 4tr', 'sort_order' => 2, 'min_total_spend' => '4000000.00', 'max_total_spend' => null, 'max_cashback_per_period' => null,
                'rules' => [
                    ['scope_type' => 'category', 'category_id' => $this->category('shopee')->id, 'cashback_percent' => '10.000', 'counts_toward_tier_cap' => true, 'max_cashback_per_category_per_period' => '400000.00'],
                    ['scope_type' => 'category', 'category_id' => $this->category('am-thuc-an-uong')->id, 'cashback_percent' => '2.000', 'counts_toward_tier_cap' => true, 'max_cashback_per_category_per_period' => '200000.00'],
                    ['scope_type' => 'other', 'cashback_percent' => '0.100', 'counts_toward_tier_cap' => false],
                ]],
        ]);
        $this->assertSame('5000.00', $this->cashbackFor($template, 'sieu-thi-tien-loi', '5000000')); // 0,1% trước khi sửa

        (require base_path(self::MIGRATION))->up();

        $this->assertSame('100000.00', $this->cashbackFor($template->fresh(), 'sieu-thi-tien-loi', '5000000'));
        $this->assertSame('100000.00', $this->cashbackFor($template->fresh(), 'goi-xe-di-chuyen', '5000000'));
        $this->assertStringContainsString('siêu thị', (string) $template->fresh()->description);
    }

    #[Test]
    public function mb_jcb_gold_subscription_row_maps_mcc_5734_to_digital_services(): void
    {
        $template = PolicyTemplate::query()->system()->where('slug', 'mb-jcb-classic-gold')->firstOrFail();
        MccCode::query()->firstOrCreate(['mcc' => '5734'], ['description_vi' => 'MCC 5734', 'verification_status' => MccCode::STATUS_UNVERIFIED]);
        DB::connection('creditcard')->table('credit_card_policy_mcc_profiles')->where('policy_template_id', $template->id)->delete();
        app(PolicyMccProfileService::class)->create([
            'policy_template_id' => $template->id, 'name' => 'MB JCB Gold - MCC',
            'included' => [['category_name' => 'Dịch vụ trả phí hàng kỳ: Google Store, Apple Billing, công cụ AI', 'codes' => ['5734']]], 'excluded' => [],
        ]);

        app(PolicyMccCategoryMapBuilder::class)->build($template, true);

        $map = PolicyMccCategoryMap::query()->where('policy_template_id', $template->id)->where('mcc', '5734')->sole();
        $this->assertSame($this->category('ung-dung-so-dich-vu-giai-tri')->id, (int) $map->category_id);
        $this->assertTrue($map->is_primary);
    }

    #[Test]
    public function card_specific_admin_map_overrides_profile_inference_for_spark_travel(): void
    {
        $template = PolicyTemplate::query()->system()->where('slug', 'techcombank-spark-du-lich')->firstOrFail();
        DB::connection('creditcard')->table('credit_card_policy_mcc_profiles')->where('policy_template_id', $template->id)->delete();
        // Danh mục mặc định của mã như trên live (nguồn suy luận gây lỗi).
        foreach (['4511' => 've-may-bay-du-lich', '7032' => 'khach-san-luu-tru', '7991' => 've-may-bay-du-lich'] as $mcc => $slug) {
            MccCode::query()->updateOrCreate(['mcc' => $mcc], ['description_vi' => 'MCC '.$mcc, 'verification_status' => MccCode::STATUS_UNVERIFIED,
                'default_category_id' => $this->category($slug)->id]);
        }
        app(PolicyMccProfileService::class)->create([
            'policy_template_id' => $template->id, 'name' => 'Spark Du lịch - MCC',
            'included' => [
                ['category_name' => 'Du lịch', 'codes' => ['4511']],
                ['category_name' => 'Giải trí', 'codes' => ['7032', '7991']],
            ], 'excluded' => [],
        ]);
        app(PolicyMccCategoryMapBuilder::class)->build($template, true);
        $slugOf = fn (string $mcc): array => PolicyMccCategoryMap::query()->where('policy_template_id', $template->id)->where('mcc', $mcc)
            ->where('is_primary', true)->get()->map(fn ($m) => Category::find($m->category_id)->slug)->all();
        $this->assertSame(['khach-san-luu-tru'], $slugOf('7032')); // lỗi: Giải trí lọt vào 8%

        (require base_path('database/migrations/creditcard/2026_11_22_000004_add_card_specific_mcc_maps.php'))->up();
        app(PolicyMccCategoryMapBuilder::class)->build($template, true); // "Sinh lại từ hồ sơ" lần nữa

        $this->assertSame(['chi-tieu-khac'], $slugOf('7032'));
        $this->assertSame(['chi-tieu-khac'], $slugOf('7991'));
        $this->assertSame(1, PolicyMccCategoryMap::query()->where('policy_template_id', $template->id)->where('mcc', '7991')->count());
        $this->assertSame(['ve-may-bay-du-lich'], $slugOf('4511'));
    }

    /** @param array<int, array<string, mixed>> $tiers */
    private function systemTemplate(string $name, string $slug, array $tiers): PolicyTemplate
    {
        $template = app(PolicyService::class)->createSystemTemplate($name, 'mô tả cũ', CarbonImmutable::parse('2026-09-30'), ['tiers' => $tiers]);
        $template->forceFill(['slug' => $slug, 'default_version_id' => $template->currentBlueprint()->id])->save();

        return $template->refresh();
    }

    /** Tiền hoàn một giao dịch duy nhất trên thẻ mới dùng mẫu. */
    private function cashbackFor(PolicyTemplate $template, string $slug, string $amount): string
    {
        $card = $this->makeUserCard(User::factory()->create()->id, ['name' => $template->name]);
        app(PolicyCloneService::class)->attachTemplateToCard($card, $template, CarbonImmutable::parse('2026-11-01'));
        $period = app(StatementPeriodService::class)->resolvePeriodForDate($card, CarbonImmutable::parse('2026-11-10'));
        Transaction::create([
            'user_card_id' => $card->id, 'statement_period_id' => $period->id, 'category_id' => $this->category($slug)->id,
            'transaction_date' => '2026-11-05', 'amount' => $amount, 'source' => Transaction::SOURCE_MANUAL,
        ]);
        app(CashbackRecordService::class)->calculatePeriod($card, $period);

        return (string) $period->refresh()->total_cashback;
    }

    private function category(string $slug): Category
    {
        return Category::query()->where('scope', Category::SCOPE_SYSTEM)->where('slug', $slug)->firstOrFail();
    }
}
