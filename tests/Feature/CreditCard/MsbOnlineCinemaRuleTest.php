<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\Category;
use App\Models\CreditCard\MccCode;
use App\Models\CreditCard\PolicyMccCategoryMap;
use App\Models\CreditCard\PolicyMccProfile;
use App\Models\CreditCard\PolicyTemplate;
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
 * MSB Online Visa: hoàn 10% vé xem phim (danh mục "Rạp chiếu phim", MCC 7832) — 22/11/2026.
 * Mẫu trên live do admin tạo (không có trong seeder) ⇒ dựng lại đúng cấu hình live trong test.
 */
class MsbOnlineCinemaRuleTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private const MIGRATION = 'database/migrations/creditcard/2026_11_22_000002_add_cinema_rule_to_msb_online_visa.php';

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();
        app(CreditCardSeeder::class)->run();
    }

    #[Test]
    public function migration_adds_cinema_rule_as_version_2_and_cinema_spend_earns_10_percent(): void
    {
        $template = $this->liveLikeTemplate();
        $v1 = $template->defaultBlueprint();

        $migration = require base_path(self::MIGRATION);
        $migration->up();

        $template->refresh();
        $cinema = $this->category('rap-chieu-phim');
        $v2 = $template->defaultBlueprint();
        $this->assertSame(2, (int) $v2->version_no);
        $this->assertSame($v2->id, $template->currentBlueprint()->id);
        $this->assertSame('superseded', $v1->fresh()->status);
        $this->assertSame('3000000.00', (string) $v2->min_total_spend);

        $tier2 = $v2->tiers()->where('min_total_spend', 3000000)->sole();
        $rule = $tier2->tierCategoryRules()->where('category_id', $cinema->id)->sole();
        $this->assertSame(['10.000', '300000.00', true], [(string) $rule->cashback_percent, (string) $rule->max_cashback_per_category_per_period, (bool) $rule->counts_toward_tier_cap]);
        $this->assertSame('300000.00', (string) $tier2->max_cashback_per_period);
        $this->assertEqualsCanonicalizing(
            ['shopee', 'lazada', 'tiktok', 'rap-chieu-phim'],
            Category::query()->whereIn('id', $tier2->tierCategoryRules()->whereNotNull('category_id')->pluck('category_id'))->pluck('slug')->all(),
        );
        $this->assertStringContainsString('vé xem phim', (string) $template->description);

        // Chạy lại: đã có rule rạp phim ⇒ không tạo version 3.
        $migration->up();
        $this->assertSame($v2->id, $template->fresh()->defaultBlueprint()->id);

        // Thẻ dùng mẫu: đạt 3 triệu/kỳ ⇒ vé phim 10%; tổng vẫn chặn 300.000đ.
        $user = User::factory()->create();
        $card = $this->makeUserCard($user->id, ['name' => 'MSB Online Visa']);
        app(PolicyCloneService::class)->attachTemplateToCard($card, $template->fresh(), CarbonImmutable::parse('2026-11-01'));
        $period = app(StatementPeriodService::class)->resolvePeriodForDate($card, CarbonImmutable::parse('2026-11-10'));
        $this->txn($card, $period, '2026-11-05', '500000', $cinema);
        $this->txn($card, $period, '2026-11-06', '2500000', $this->category('am-thuc-an-uong'));
        app(CashbackRecordService::class)->calculatePeriod($card, $period);
        $this->assertSame('50000.00', $period->refresh()->total_cashback);

        $this->txn($card, $period, '2026-11-07', '5000000', $this->category('shopee'));
        app(CashbackRecordService::class)->calculatePeriod($card, $period);
        $this->assertSame('300000.00', $period->refresh()->total_cashback);
    }

    #[Test]
    public function mcc_7832_maps_to_cinema_only_for_templates_with_a_cinema_rule(): void
    {
        $template = $this->liveLikeTemplate();
        (require base_path(self::MIGRATION))->up();
        $template->refresh();
        $cinema = $this->category('rap-chieu-phim');
        foreach (['5399', '5411', '7832'] as $code) {
            MccCode::query()->firstOrCreate(['mcc' => $code], ['description_vi' => 'MCC '.$code, 'verification_status' => MccCode::STATUS_UNVERIFIED]);
        }

        $profile = app(PolicyMccProfileService::class)->create([
            'policy_template_id' => $template->id, 'name' => 'MSB Online Visa - MCC', 'included' => [
                ['category_name' => 'Thương mại điện tử', 'codes' => ['5399', '5411']],
                ['category_name' => 'Mua vé xem phim online', 'codes' => ['7832', '5411']],
            ], 'excluded' => [],
        ]);
        $this->assertInstanceOf(PolicyMccProfile::class, $profile);
        app(PolicyMccCategoryMapBuilder::class)->build($template, true);

        $maps = PolicyMccCategoryMap::query()->where('policy_template_id', $template->id)->get();        // 7832 → Rạp chiếu phim (chính). 5411: dòng chính vẫn là TMĐT (dòng đầu); Rạp chiếu phim chỉ là lựa chọn phụ.
        $this->assertTrue($maps->contains(fn ($m) => $m->mcc === '7832' && (int) $m->category_id === $cinema->id && $m->is_primary));
        $this->assertFalse($maps->contains(fn ($m) => $m->mcc === '5411' && (int) $m->category_id === $cinema->id && $m->is_primary));
        $this->assertTrue($maps->contains(fn ($m) => $m->mcc === '5411' && (int) $m->category_id === $cinema->id && ! $m->is_primary));

        // Mẫu khác (có rule Giải trí, không có rule Rạp chiếu phim): "xem phim" vẫn về Giải trí như cũ.
        $other = PolicyTemplate::query()->system()->where('slug', 'shinhan-mylife-visa-bach-kim')->firstOrFail();
        DB::connection('creditcard')->table('credit_card_policy_mcc_profiles')->where('policy_template_id', $other->id)->delete();
        app(PolicyMccProfileService::class)->create([
            'policy_template_id' => $other->id, 'name' => 'MyLife - MCC', 'included' => [
                ['category_name' => 'Giải trí – xem phim', 'codes' => ['7832']],
                ['category_name' => 'Rạp phim', 'codes' => ['7832']],
            ], 'excluded' => [],
        ]);
        $otherMaps = app(PolicyMccCategoryMapBuilder::class)->build($other)['maps'];
        $this->assertSame([$this->category('ung-dung-so-dich-vu-giai-tri')->id], array_values(array_unique(array_column($otherMaps, 'category_id'))));
    }

    /** Dựng mẫu giống live: 2 bậc, bậc từ 3tr hoàn 10% Shopee/Lazada/TikTok, trần 300k; blueprint duy nhất bị "superseded" sai. */
    private function liveLikeTemplate(): PolicyTemplate
    {
        $rule = fn (string $slug): array => [
            'scope_type' => 'category', 'category_id' => $this->category($slug)->id, 'cashback_percent' => '10.000',
            'counts_toward_tier_cap' => true, 'max_cashback_per_category_per_period' => '300000.00',
        ];
        $template = app(PolicyService::class)->createSystemTemplate('MSB Online Visa', 'mô tả cũ', CarbonImmutable::parse('2026-09-30'), [
            'min_total_spend' => '3000000.00',
            'max_cashback_total_per_period' => '300000.00',
            'rounding_mode' => 'floor',
            'tiers' => [
                ['name' => 'Bậc 1', 'sort_order' => 1, 'min_total_spend' => 0, 'max_total_spend' => '2999999.00', 'max_cashback_per_period' => null,
                    'rules' => [['scope_type' => 'other', 'cashback_percent' => '0.000', 'counts_toward_tier_cap' => false]]],
                ['name' => 'Bậc 2 - Từ 3tr', 'sort_order' => 2, 'min_total_spend' => '3000000.00', 'max_total_spend' => null, 'max_cashback_per_period' => '300000.00',
                    'rules' => [$rule('shopee'), $rule('lazada'), $rule('tiktok'), ['scope_type' => 'other', 'cashback_percent' => '0.000', 'counts_toward_tier_cap' => false]]],
            ],
        ]);
        $blueprint = $template->currentBlueprint();
        $template->forceFill(['slug' => 'msb-online-visa', 'default_version_id' => $blueprint->id])->save();
        $blueprint->forceFill(['status' => 'superseded', 'effective_to' => '2026-09-29'])->save();

        return $template->refresh();
    }

    private function category(string $slug): Category
    {
        return Category::query()->where('scope', Category::SCOPE_SYSTEM)->where('slug', $slug)->firstOrFail();
    }

    private function txn($card, $period, string $date, string $amount, Category $category): Transaction
    {
        return Transaction::create([
            'user_card_id' => $card->id, 'statement_period_id' => $period->id, 'category_id' => $category->id,
            'transaction_date' => $date, 'amount' => $amount, 'source' => Transaction::SOURCE_MANUAL,
        ]);
    }
}
