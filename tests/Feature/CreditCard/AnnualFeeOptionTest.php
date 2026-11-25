<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\Category;
use App\Models\CreditCard\Policy;
use App\Models\CreditCard\PolicyMccProfile;
use App\Models\CreditCard\PolicyMccProfileTemplateFee;
use App\Models\CreditCard\PolicyMccProfileTemplateLink;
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
 * Tuỳ chọn "Tính phí thường niên" (mọi user, từ 21/11/2026) cho Gợi ý thẻ + Tối ưu bộ thẻ:
 *   - phí tháng = phí năm / 12 (làm tròn tới đồng), miễn khi chi tiêu tháng × 12 ≥ mức miễn phí;
 *   - phí chưa có ⇒ known=false, không coi là thẻ miễn phí;
 *   - không tick ⇒ hành vi cũ (không có số ròng).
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

    /**
     * Lỗi 21/11/2026: hồ sơ DÙNG CHUNG nhiều hạng (VIB Max) để trống phí ở ô chung, phí từng
     * hạng nằm ở ô riêng ⇒ trước đây bị coi "chưa rõ" (trừ 0đ) nên thẻ phí cao vẫn đứng đầu.
     */
    #[Test]
    public function optimizer_uses_tier_fee_of_shared_profile_and_ranks_by_net(): void
    {
        $starter = $this->makeMarketCard('Max Starter', '1');
        $elite = $this->makeMarketCard('Max Elite', '5');
        $this->makeMarketCard('Thẻ không phí', '3', '0');

        $shared = PolicyMccProfile::create(['policy_template_id' => $starter->id, 'name' => 'Max - hồ sơ']);
        PolicyMccProfileTemplateLink::create(['policy_mcc_profile_id' => $shared->id, 'policy_template_id' => $elite->id]);
        PolicyMccProfileTemplateFee::create(['policy_mcc_profile_id' => $shared->id, 'policy_template_id' => $starter->id, 'annual_fee' => '0']);
        PolicyMccProfileTemplateFee::create(['policy_mcc_profile_id' => $shared->id, 'policy_template_id' => $elite->id, 'annual_fee' => '4800000']);

        $fees = app(MonthlyAnnualFeeService::class)->forTemplates([$starter->id, $elite->id]);
        $this->assertSame('4800000.00', $fees[$elite->id]['annual_fee']);
        $this->assertSame('0.00', $fees[$starter->id]['annual_fee'], 'Phí 0đ = miễn phí, không phải chưa rõ.');

        $plans = $this->actingAs($this->admin)
            ->getJson(route('credit-cards.compare.optimize', [
                'scope' => 'all',
                'amounts' => [$this->food->id => 5_000_000],
                'include_annual_fee' => 1,
            ]))
            ->assertOk()
            ->json('data.plans');

        // Elite: hoàn 250.000đ − phí 400.000đ/tháng ⇒ ròng âm; thẻ không phí (150.000đ) đứng đầu.
        $this->assertSame(['Thẻ không phí'], array_column($plans[0]['cards'], 'name'));
        $this->assertSame('150000.00', $plans[0]['net_cashback']);

        foreach ($plans as $plan) {
            $this->assertSame(0, $plan['annual_fee_unknown']);

            foreach ($plan['cards'] as $card) {
                if ($card['name'] === 'Max Elite') {
                    $this->assertSame('400000.00', $card['annual_fee']['monthly_fee']);
                }
            }
        }
    }

    /**
     * Lỗi 23/11/2026: bỏ thẻ lỗ (Elite) thì bước sinh phân bổ (tối đa hoàn GỘP) chọn ngay
     * thẻ lỗ kế tiếp (Pro) ⇒ phương án có Elite vẫn đứng đầu. Phải cắt thẻ lỗ khỏi phương án.
     */
    #[Test]
    public function optimizer_drops_loss_making_cards_even_when_next_best_is_also_loss_making(): void
    {
        // Pro lỗ NẶNG hơn Elite ⇒ "thử bỏ Elite" cho ròng tệ hơn nên không được chọn.
        $this->makeMarketCard('Elite 10%', '10', '1800000');
        $this->makeMarketCard('Pro 8%', '8', '2400000');
        $this->makeMarketCard('Không phí 1%', '1', '0');

        $plans = $this->actingAs($this->user)
            ->getJson(route('credit-cards.compare.optimize', [
                'scope' => 'all',
                'amounts' => [$this->food->id => 1_000_000],
                'include_annual_fee' => 1,
            ]))
            ->assertOk()
            ->json('data.plans');

        // Elite: 100.000 − 150.000; Pro: 80.000 − 200.000; thẻ không phí: 10.000.
        $this->assertSame(['Không phí 1%'], array_column($plans[0]['cards'], 'name'));
        $this->assertSame('10000.00', $plans[0]['net_cashback']);
    }

    /**
     * Lỗi 23/11/2026: thẻ MỚI có điều kiện "chi tiêu khác ≥ 2tr" (MB Ultimate) được đề xuất chỉ
     * với Bảo hiểm — bỏ qua điều kiện. Khi trừ phí phải phân bổ đủ điều kiện (hoặc không dùng).
     *
     *   Bảo hiểm 3tr, Ăn uống 2tr. MB: bảo hiểm 10%, phí 800k/năm, đk ăn uống… ≥ 2tr (trừ bảo hiểm).
     *   Lady: bảo hiểm 8%, phí 1,2tr/năm. Thẻ ăn uống 4% không phí.
     *     - Sai (bỏ qua điều kiện): MB 300k − 66.667 + ăn uống 80k = 313.333
     *     - Lady + ăn uống: 240k − 100k + 80k = 220.000
     *     - Đúng: MB giữ cả Ăn uống 2tr để đạt điều kiện: 300k − 66.667 = 233.333
     */
    #[Test]
    public function optimizer_allocates_spend_to_meet_a_new_cards_spend_condition_when_fees_are_deducted(): void
    {
        $insurance = $this->makeSystemCategory(['name' => 'Bảo hiểm']);

        $mb = $this->makeMarketCard('MB điều kiện', '0', '800000');
        $this->setOnlyRule($mb, $insurance->id, '10');
        $lady = $this->makeMarketCard('Lady', '0', '1200000');
        $this->setOnlyRule($lady, $insurance->id, '8');
        $this->makeMarketCard('Ăn uống 4%', '4', '0');

        $qualification = \App\Models\CreditCard\SpendQualification::create([
            'policy_version_id' => $mb->default_version_id,
            'name' => 'Điều kiện kỳ',
            'enabled' => true,
        ]);
        $condition = \App\Models\CreditCard\SpendQualificationCondition::create([
            'qualification_id' => $qualification->id,
            'condition_type' => \App\Models\CreditCard\SpendQualificationCondition::TYPE_OTHER,
            'min_spend' => '2000000.00',
            'is_enabled' => true,
            'sort_order' => 0,
        ]);
        \App\Models\CreditCard\SpendQualificationConditionExcludedCategory::create([
            'condition_id' => $condition->id,
            'category_id' => $insurance->id,
        ]);

        $plans = $this->actingAs($this->user)
            ->getJson(route('credit-cards.compare.optimize', [
                'scope' => 'compare',
                'amounts' => [$insurance->id => 3_000_000, $this->food->id => 2_000_000],
                'include_annual_fee' => 1,
            ]))
            ->assertOk()
            ->json('data.plans');

        $this->assertSame(['MB điều kiện'], array_column($plans[0]['cards'], 'name'));
        $this->assertSame('233333.00', $plans[0]['net_cashback']);

        // Không phương án nào dùng thẻ MB mà chưa đạt điều kiện.
        foreach ($plans as $plan) {
            foreach ($plan['cards'] as $card) {
                if ($card['name'] !== 'MB điều kiện') {
                    continue;
                }

                $other = array_sum(array_map(
                    fn (array $row): float => (int) $row['category_id'] === $insurance->id ? 0.0 : (float) $row['amount'],
                    $card['categories'],
                ));
                $this->assertGreaterThanOrEqual(2_000_000, $other);
            }
        }
    }

    /** Thay rule ăn uống mặc định của mẫu bằng MỘT rule cho danh mục khác. */
    private function setOnlyRule(PolicyTemplate $template, int $categoryId, string $percent): void
    {
        PolicyTierCategory::query()
            ->whereIn('tier_id', PolicyTier::query()->where('policy_id', $template->default_version_id)->select('id'))
            ->update(['category_id' => $categoryId, 'cashback_percent' => $percent]);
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

    /** Mở cho mọi user từ 21/11/2026 (trước đó chỉ Admin). */
    #[Test]
    public function regular_user_can_use_the_annual_fee_option(): void
    {
        $this->makeMarketCard('Thẻ có phí', '3', '1200000', '120000000');

        $plan = $this->actingAs($this->user)
            ->getJson(route('credit-cards.compare.optimize', [
                'scope' => 'all',
                'amounts' => [$this->food->id => 5_000_000],
                'include_annual_fee' => 1,
            ]))
            ->assertOk()
            ->assertJsonPath('data.include_annual_fee', true)
            ->json('data.plans.0');

        $this->assertSame('50000.00', $plan['net_cashback']);
        $this->assertSame('100000.00', $plan['cards'][0]['annual_fee']['monthly_fee']);

        $this->actingAs($this->user)
            ->getJson(route('credit-cards.compare.recommend', [
                'amount' => 1_000_000,
                'category_id' => $this->food->id,
                'include_annual_fee' => 1,
            ]))
            ->assertOk()
            ->assertJsonPath('data.include_annual_fee', true)
            ->assertJsonPath('data.market_cards.0.annual_fee.monthly_fee', '100000.00');

        // Không tick ⇒ hành vi cũ, không có số ròng.
        $plain = $this->actingAs($this->user)
            ->getJson(route('credit-cards.compare.optimize', [
                'scope' => 'all',
                'amounts' => [$this->food->id => 5_000_000],
            ]))
            ->assertOk()
            ->assertJsonPath('data.include_annual_fee', false)
            ->json('data.plans.0');

        $this->assertNull($plain['net_cashback']);
        $this->assertNull($plain['cards'][0]['annual_fee']);
    }

    #[Test]
    public function every_user_sees_the_annual_fee_toggles(): void
    {
        foreach ([$this->admin, $this->user] as $viewer) {
            $this->actingAs($viewer)
                ->get(route('credit-cards.compare'))
                ->assertOk()
                ->assertSee('compare-include-fee', false)
                ->assertSee('optimize-include-fee', false)
                ->assertDontSee('Admin thử nghiệm');
        }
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
