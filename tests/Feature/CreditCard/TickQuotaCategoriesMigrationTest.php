<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\Policy;
use App\Models\CreditCard\PolicyTierCategory;
use App\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Migration `2026_11_17_000006_tick_quota_categories_for_researched_templates`.
 */
class TickQuotaCategoriesMigrationTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private const MIGRATION = 'database/migrations/creditcard/2026_11_17_000006_tick_quota_categories_for_researched_templates.php';

    private User $owner;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();
        $this->owner = User::factory()->create();
    }

    #[Test]
    public function ticks_reward_rules_of_the_top_tier_only(): void
    {
        $policy = $this->twoTierPolicy('tpb-evo');

        $this->migrate();

        $ticked = $this->tickedRules($policy);
        $this->assertCount(2, $ticked);
        $this->assertSame([1], $ticked->pluck('tier.sort_order')->unique()->values()->all(), 'Chỉ bậc cao nhất.');
        $this->assertTrue($ticked->every(fn ($rule) => (float) $rule->cashback_percent > 0));
    }

    #[Test]
    public function keeps_existing_choices_and_ignores_unlisted_templates(): void
    {
        $chosen = $this->twoTierPolicy('techcombank-everyday');
        $firstTierRule = $chosen->tiers->sortBy('min_total_spend')->first()->tierCategoryRules->first();
        $firstTierRule->forceFill(['is_quota_category' => true])->save();
        $unlisted = $this->twoTierPolicy('shinhan-supreme-visa');

        $this->migrate();

        $this->assertSame([(int) $firstTierRule->id], $this->tickedRules($chosen)->pluck('id')->map(fn ($id) => (int) $id)->all());
        $this->assertCount(0, $this->tickedRules($unlisted));
    }

    private function twoTierPolicy(string $templateSlug): Policy
    {
        $a = $this->makeSystemCategory();
        $b = $this->makeSystemCategory();
        $card = $this->makeUserCard($this->owner->id);

        $policy = $this->makePolicyForCard($card, [
            ['min' => 0, 'max' => 5000000],
            ['min' => 5000000, 'max' => null],
        ], [
            ['category_id' => $a->id, 'percent' => '1.000'],
            ['category_id' => $b->id, 'percent' => '2.000'],
        ]);
        $policy->forceFill(['template_id' => $this->makeSystemTemplate(['slug' => $templateSlug])->id])->save();

        return $policy->load('tiers.tierCategoryRules');
    }

    private function tickedRules(Policy $policy)
    {
        return PolicyTierCategory::query()
            ->with('tier')
            ->whereIn('tier_id', $policy->tiers()->pluck('id'))
            ->where('is_quota_category', true)
            ->get();
    }

    private function migrate(): void
    {
        (require base_path(self::MIGRATION))->up();
    }
}
