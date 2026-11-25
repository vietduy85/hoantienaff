<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\CategoryCombo;
use App\Models\CreditCard\CategoryComboItem;
use App\Models\CreditCard\Policy;
use App\Models\CreditCard\PolicyMccProfile;
use App\Models\CreditCard\PolicyMccProfileTemplateFee;
use App\Models\CreditCard\PolicyMccProfileTemplateLink;
use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\PolicyTier;
use App\Models\CreditCard\PolicyTierCategory;
use App\Models\CreditCard\PolicyVersion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Tab "Tìm thẻ theo quyền lợi": endpoint JSON chỉ đọc trả mọi mẫu thẻ hệ thống + thông
 * số sản phẩm (ô riêng của hạng > ô chung của hồ sơ; NULL giữ nguyên là chưa có dữ liệu)
 * + mức hoàn cao nhất theo danh mục (combo trải ra thành viên, "còn lại" tách riêng).
 */
class CardBenefitSearchTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private User $user;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();
        $this->user = User::factory()->create();
    }

    /**
     * @param  list<array{min:int, rules: list<array{category_id?:int, percent:float, scope?:string, cap_cat?:int}>}>  $tiers
     */
    private function makeCard(string $name, array $tiers): PolicyTemplate
    {
        $template = $this->makeSystemTemplate(['name' => $name]);
        $version = PolicyVersion::create([
            'user_card_id' => null,
            'template_id' => $template->id,
            'version_no' => 1,
            'status' => Policy::STATUS_ACTIVE,
            'name' => $name,
            'effective_from' => '2000-01-01',
            'min_total_spend' => 0,
            'rounding_mode' => 'round',
        ]);
        $version->forceFill(['root_policy_id' => $version->id])->save();

        foreach ($tiers as $i => $tier) {
            $tierModel = PolicyTier::create([
                'policy_id' => $version->id,
                'name' => 'Bậc '.($i + 1),
                'sort_order' => $i,
                'min_total_spend' => $tier['min'],
            ]);

            foreach ($tier['rules'] as $rule) {
                PolicyTierCategory::create([
                    'tier_id' => $tierModel->id,
                    'category_id' => $rule['category_id'] ?? null,
                    'combo_id' => $rule['combo_id'] ?? null,
                    'scope_type' => $rule['scope'] ?? PolicyTierCategory::SCOPE_CATEGORY,
                    'sort_order' => 0,
                    'spend_from' => 0,
                    'cashback_percent' => $rule['percent'],
                    'max_cashback_per_category_per_period' => $rule['cap_cat'] ?? null,
                    'is_enabled' => true,
                    'counts_toward_tier_cap' => true,
                    'is_quota_category' => false,
                ]);
            }
        }

        $template->forceFill(['default_version_id' => $version->id])->save();

        return $template;
    }

    private function catalog(): array
    {
        return $this->actingAs($this->user)
            ->getJson(route('credit-cards.compare.benefits'))
            ->assertOk()
            ->json('data');
    }

    #[Test]
    public function the_compare_page_has_the_benefit_search_tab(): void
    {
        $this->makeSystemCategory(['name' => 'Ăn uống']);

        $this->actingAs($this->user)
            ->get(route('credit-cards.compare'))
            ->assertOk()
            ->assertSee('Tìm thẻ theo quyền lợi')
            ->assertSee('compare-benefit-search', false)
            ->assertSee('quyen-loi', false); // URL endpoint (trong @js, dấu "/" bị escape)
    }

    #[Test]
    public function guests_cannot_read_the_catalog(): void
    {
        $this->getJson(route('credit-cards.compare.benefits'))->assertUnauthorized();
    }

    #[Test]
    public function it_returns_best_cashback_per_category_across_tiers_and_the_general_rate(): void
    {
        $food = $this->makeSystemCategory(['name' => 'Ăn uống']);
        $travel = $this->makeSystemCategory(['name' => 'Du lịch']);

        $card = $this->makeCard('Thẻ A', [
            ['min' => 0, 'rules' => [
                ['category_id' => $food->id, 'percent' => 2],
                ['scope' => PolicyTierCategory::SCOPE_OTHER, 'percent' => 0.3],
            ]],
            ['min' => 5_000_000, 'rules' => [
                ['category_id' => $food->id, 'percent' => 5, 'cap_cat' => 300_000],
            ]],
        ]);

        $data = $this->catalog();
        $row = collect($data['cards'])->firstWhere('template_id', $card->id);

        $this->assertSame(5.0, (float) $row['cashback'][$food->id]['percent']);
        $this->assertSame(5_000_000.0, (float) $row['cashback'][$food->id]['tier_min_spend']);
        $this->assertSame(300_000.0, (float) $row['cashback'][$food->id]['category_cap']);
        $this->assertArrayNotHasKey($travel->id, $row['cashback']);
        $this->assertSame(0.3, (float) $row['other_cashback']['percent']);
        $this->assertContains(['id' => $food->id, 'name' => 'Ăn uống'], $data['categories']);
        $this->assertFalse($row['owned']);
    }

    #[Test]
    public function a_category_with_its_own_rule_does_not_take_the_combo_rate(): void
    {
        // Như VPBank StepUp: combo Online 15% có Shopee, nhưng Shopee có rule riêng 0.1%
        // ⇒ engine tính 0.1% (rule danh mục ưu tiên hơn combo), trang tìm phải hiện 0.1%.
        $online = $this->makeSystemCategory(['name' => 'Mua sắm trực tuyến']);
        $shopee = $this->makeSystemCategory(['name' => 'Shopee']);
        $combo = CategoryCombo::create([
            'scope' => CategoryCombo::SCOPE_SYSTEM,
            'name' => 'Online '.uniqid(),
            'slug' => 'online-'.uniqid(),
            'is_active' => true,
        ]);
        CategoryComboItem::create(['combo_id' => $combo->id, 'category_id' => $online->id, 'sort_order' => 0]);
        CategoryComboItem::create(['combo_id' => $combo->id, 'category_id' => $shopee->id, 'sort_order' => 1]);

        $card = $this->makeCard('StepUp giả lập', [
            ['min' => 0, 'rules' => [
                ['combo_id' => $combo->id, 'percent' => 15],
                ['category_id' => $shopee->id, 'percent' => 0.1],
            ]],
        ]);

        $row = collect($this->catalog()['cards'])->firstWhere('template_id', $card->id);

        $this->assertSame(15.0, (float) $row['cashback'][$online->id]['percent']);
        $this->assertSame(0.1, (float) $row['cashback'][$shopee->id]['percent']);
    }

    #[Test]
    public function specs_prefer_the_tier_override_then_the_shared_profile_and_keep_unknowns_null(): void
    {
        $category = $this->makeSystemCategory(['name' => 'Ăn uống']);
        $gold = $this->makeCard('VIB One Gold', [['min' => 0, 'rules' => [['category_id' => $category->id, 'percent' => 1]]]]);
        $platinum = $this->makeCard('VIB One Platinum', [['min' => 0, 'rules' => [['category_id' => $category->id, 'percent' => 1]]]]);

        $profile = PolicyMccProfile::create(['policy_template_id' => $gold->id, 'name' => 'Hồ sơ chung']);
        PolicyMccProfileTemplateLink::create(['policy_mcc_profile_id' => $profile->id, 'policy_template_id' => $platinum->id]);
        DB::connection('creditcard')->table('credit_card_policy_mcc_profiles')->where('id', $profile->id)->update([
            'annual_fee_primary' => 999000,
            'foreign_fee_percent' => 3.5,
            'lounge_visits_per_year' => 0,
            'online_application' => true,
            'welcome_offer' => 'Hoàn 500k khi chi 5 triệu',
            'welcome_offer_until' => now()->subDay()->toDateString(),
        ]);
        PolicyMccProfileTemplateFee::create([
            'policy_mcc_profile_id' => $profile->id,
            'policy_template_id' => $platinum->id,
            'annual_fee' => 1_200_000,
            'annual_fee_cycle_months' => 3,
            'lounge_visits_per_year' => 4,
        ]);

        $cards = collect($this->catalog()['cards'])->keyBy('template_id');
        $goldSpecs = $cards[$gold->id]['specs'];
        $platSpecs = $cards[$platinum->id]['specs'];

        $this->assertSame(999000.0, (float) $goldSpecs['annual_fee']);
        $this->assertSame(12, $goldSpecs['annual_fee_cycle_months']);
        $this->assertSame(0, $goldSpecs['lounge_visits_per_year']);
        $this->assertNull($goldSpecs['card_to_card_issuance']);
        $this->assertFalse($goldSpecs['welcome_offer_active']); // hết hạn hôm qua

        // Hạng Platinum: phí + chu kỳ + phòng chờ lấy ô riêng; phí ngoại tệ, online lấy ô chung.
        $this->assertSame(1_200_000.0, (float) $platSpecs['annual_fee']);
        $this->assertSame(3, $platSpecs['annual_fee_cycle_months']);
        $this->assertSame(300_000.0, (float) $platSpecs['annual_fee_per_cycle']);
        $this->assertSame(4, $platSpecs['lounge_visits_per_year']);
        $this->assertSame(3.5, (float) $platSpecs['foreign_fee_percent']);
        $this->assertTrue($platSpecs['online_application']);
    }
}
