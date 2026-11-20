<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\Category;
use App\Models\CreditCard\Policy;
use App\Models\CreditCard\PolicyMccProfile;
use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\PolicyTier;
use App\Models\CreditCard\PolicyTierCategory;
use App\Models\CreditCard\PolicyVersion;
use App\Models\User;
use App\Services\CreditCard\MonthlyAnnualFeeService;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Tuỳ chọn "Tính phí thường niên" (chỉ Admin, thử nghiệm) cho Gợi ý thẻ + Tối ưu bộ thẻ:
 *   - phí tháng = phí năm / 12 (làm tròn tới đồng), miễn khi chi tiêu tháng × 12 ≥ mức miễn phí;
 *   - phí chưa có ⇒ known=false, không coi là thẻ miễn phí;
 *   - user thường gửi cờ cũng bị bỏ qua (hành vi cũ, không có số ròng).
 */
class AnnualFeeOptionTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private User $user;

    private User $admin;

    private Category $food;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Role::create(['name' => 'Admin']);

        $this->user = User::factory()->create();
        $this->admin = User::factory()->create();
        $this->admin->assignRole('Admin');

        $this->food = $this->makeSystemCategory(['name' => 'Ăn uống']);
    }

    private function makeMarketCard(string $name, string $percent, ?string $annualFee = null, ?string $waiver = null): PolicyTemplate
    {
        $template = $this->makeSystemTemplate(['name' => $name]);

        $version = PolicyVersion::create([
            'user_card_id' => null,
            'template_id' => $template->id,
            'version_no' => 1,
            'status' => Policy::STATUS_ACTIVE,
            'name' => $name,
            'effective_from' => '2000-01-01',
            'effective_to' => null,
            'min_total_spend' => 0,
            'rounding_mode' => 'round',
        ]);
        $version->forceFill(['root_policy_id' => $version->id])->save();

        $tier = PolicyTier::create([
            'policy_id' => $version->id,
            'name' => 'Tier 1',
            'sort_order' => 0,
            'min_total_spend' => 0,
        ]);

        PolicyTierCategory::create([
            'tier_id' => $tier->id,
            'category_id' => $this->food->id,
            'sort_order' => 0,
            'spend_from' => 0,
            'cashback_percent' => $percent,
            'is_enabled' => true,
            'counts_toward_tier_cap' => true,
            'is_quota_category' => false,
        ]);

        $template->forceFill(['default_version_id' => $version->id])->save();

        if ($annualFee !== null) {
            PolicyMccProfile::create([
                'policy_template_id' => $template->id,
                'name' => $name.' - hồ sơ',
                'annual_fee_primary' => $annualFee,
                'annual_spend_for_annual_fee_waiver' => $waiver,
            ]);
        }

        return $template;
    }

    #[Test]
    public function monthly_fee_is_annual_fee_divided_by_twelve_rounded_to_dong(): void
    {
        $this->assertSame('49917.00', MonthlyAnnualFeeService::monthlyOf('599000'));
        $this->assertSame('100000.00', MonthlyAnnualFeeService::monthlyOf('1200000'));
        $this->assertSame('0.00', MonthlyAnnualFeeService::monthlyOf('0'));

        $info = ['annual_fee' => '1200000', 'waiver_spend' => '120000000', 'source' => 'official'];

        $notWaived = MonthlyAnnualFeeService::monthly($info, '9999999');
        $this->assertTrue($notWaived['known']);
        $this->assertFalse($notWaived['waived']);
        $this->assertSame('100000.00', $notWaived['monthly_fee']);

        // Biên: 10.000.000 × 12 = 120.000.000 ⇒ đủ mức miễn phí.
        $waived = MonthlyAnnualFeeService::monthly($info, '10000000');
        $this->assertTrue($waived['waived']);
        $this->assertSame('0.00', $waived['monthly_fee']);
        $this->assertSame('100000.00', $waived['monthly_fee_full']);

        $unknown = MonthlyAnnualFeeService::monthly(['annual_fee' => null, 'waiver_spend' => null, 'source' => null], '5000000');
        $this->assertFalse($unknown['known']);
        $this->assertSame('0.00', $unknown['monthly_fee']);
    }

    #[Test]
    public function admin_optimizer_reports_monthly_fee_and_net_cashback(): void
    {
        $this->makeMarketCard('Thẻ có phí', '3', '1200000', '120000000');

        $plan = $this->actingAs($this->admin)
            ->getJson(route('credit-cards.compare.optimize', [
                'scope' => 'all',
                'amounts' => [$this->food->id => 5_000_000],
                'include_annual_fee' => 1,
            ]))
            ->assertOk()
            ->assertJsonPath('data.include_annual_fee', true)
            ->json('data.plans.0');

        $this->assertSame('150000.00', $plan['total_cashback']);
        $this->assertSame('100000.00', $plan['annual_fee_total']);
        $this->assertSame('50000.00', $plan['net_cashback']);
        $this->assertSame('100000.00', $plan['cards'][0]['annual_fee']['monthly_fee']);
        $this->assertFalse($plan['cards'][0]['annual_fee']['waived']);
    }

    #[Test]
    public function optimizer_fee_is_waived_when_monthly_spend_times_twelve_reaches_threshold(): void
    {
        $this->makeMarketCard('Thẻ có phí', '3', '1200000', '120000000');

        $plan = $this->actingAs($this->admin)
            ->getJson(route('credit-cards.compare.optimize', [
                'scope' => 'all',
                'amounts' => [$this->food->id => 10_000_000],
                'include_annual_fee' => 1,
            ]))
            ->assertOk()
            ->json('data.plans.0');

        $this->assertSame('0.00', $plan['annual_fee_total']);
        $this->assertSame($plan['total_cashback'], $plan['net_cashback']);
        $this->assertTrue($plan['cards'][0]['annual_fee']['waived']);
    }

    #[Test]
    public function non_admin_flag_is_ignored_and_output_is_unchanged(): void
    {
        $this->makeMarketCard('Thẻ có phí', '3', '1200000', '120000000');

        $plan = $this->actingAs($this->user)
            ->getJson(route('credit-cards.compare.optimize', [
                'scope' => 'all',
                'amounts' => [$this->food->id => 5_000_000],
                'include_annual_fee' => 1,
            ]))
            ->assertOk()
            ->assertJsonPath('data.include_annual_fee', false)
            ->json('data.plans.0');

        $this->assertNull($plan['net_cashback']);
        $this->assertNull($plan['cards'][0]['annual_fee']);

        $this->actingAs($this->user)
            ->getJson(route('credit-cards.compare.recommend', [
                'amount' => 1_000_000,
                'category_id' => $this->food->id,
                'include_annual_fee' => 1,
            ]))
            ->assertOk()
            ->assertJsonPath('data.include_annual_fee', false)
            ->assertJsonMissingPath('data.market_cards.0.annual_fee');
    }

    #[Test]
    public function only_admin_sees_the_annual_fee_toggles(): void
    {
        $this->actingAs($this->admin)
            ->get(route('credit-cards.compare'))
            ->assertOk()
            ->assertSee('compare-include-fee', false)
            ->assertSee('optimize-include-fee', false);

        $this->actingAs($this->user)
            ->get(route('credit-cards.compare'))
            ->assertOk()
            ->assertDontSee('compare-include-fee', false)
            ->assertDontSee('optimize-include-fee', false);
    }

    #[Test]
    public function admin_recommendation_ranks_market_cards_by_net_cashback(): void
    {
        $this->makeMarketCard('A phí cao 3%', '3', '6000000');
        $this->makeMarketCard('B không rõ phí 2%', '2');

        $query = ['amount' => 10_000_000, 'category_id' => $this->food->id];

        // Không bật cờ: thứ tự cũ (tỷ lệ cao nhất trước).
        $this->actingAs($this->admin)
            ->getJson(route('credit-cards.compare.recommend', $query))
            ->assertOk()
            ->assertJsonPath('data.market_cards.0.name', 'A phí cao 3%');

        // Bật cờ: A ròng = 300.000 − 500.000 = −200.000 < B ròng 200.000 (phí chưa rõ).
        $response = $this->actingAs($this->admin)
            ->getJson(route('credit-cards.compare.recommend', $query + ['include_annual_fee' => 1]))
            ->assertOk()
            ->assertJsonPath('data.include_annual_fee', true)
            ->assertJsonPath('data.market_cards.0.name', 'B không rõ phí 2%')
            ->assertJsonPath('data.market_cards.0.annual_fee.known', false)
            ->assertJsonPath('data.market_cards.1.annual_fee.monthly_fee', '500000.00')
            ->assertJsonPath('data.market_cards.1.net_cashback', '-200000.00');

        $this->assertSame('200000.00', $response->json('data.market_cards.0.net_cashback'));
    }
}
