<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\Policy;
use App\Models\CreditCard\PolicyTierCategory;
use App\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Migration `2026_11_18_000001_spread_quota_flags_across_tiers`.
 */
class SpreadQuotaFlagsMigrationTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private const MIGRATION = 'database/migrations/creditcard/2026_11_18_000001_spread_quota_flags_across_tiers.php';

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();
    }

    #[Test]
    public function ticked_targets_spread_to_every_tier_without_adding_new_ones(): void
    {
        $owner = User::factory()->create();
        $online = $this->makeSystemCategory();
        $food = $this->makeSystemCategory();
        $policy = $this->makePolicyForCard($this->makeUserCard($owner->id), [
            ['min' => 0, 'max' => 10000000],
            ['min' => 10000000, 'max' => 100000000],
            ['min' => 100000000, 'max' => null],
        ], [
            ['category_id' => $online->id, 'percent' => '15.000'],
            ['category_id' => $food->id, 'percent' => '4.000'],
        ]);

        // Như StepUp: chỉ tick "online" ở bậc 2.
        $this->rulesOf($policy)->first(fn ($r) => (int) $r->category_id === (int) $online->id && (int) $r->tier->sort_order === 1)
            ->forceFill(['is_quota_category' => true])->save();

        $this->migrate();
        $this->migrate();

        $ticked = $this->rulesOf($policy)->filter->is_quota_category;
        $this->assertCount(3, $ticked, 'Online được tick ở cả 3 bậc.');
        $this->assertSame([(int) $online->id], $ticked->pluck('category_id')->map(fn ($id) => (int) $id)->unique()->values()->all());
        $this->assertFalse($this->rulesOf($policy)->contains(fn ($r) => $r->isFallback() && $r->is_quota_category));
    }

    #[Test]
    public function policies_without_any_tick_stay_untouched(): void
    {
        $owner = User::factory()->create();
        $policy = $this->makePolicyForCard($this->makeUserCard($owner->id), [
            ['min' => 0, 'max' => 5000000],
            ['min' => 5000000, 'max' => null],
        ], [['category_id' => $this->makeSystemCategory()->id, 'percent' => '5.000']]);

        $this->migrate();

        $this->assertCount(0, $this->rulesOf($policy)->filter->is_quota_category);
    }

    private function rulesOf(Policy $policy)
    {
        return PolicyTierCategory::query()->with('tier')->whereIn('tier_id', $policy->tiers()->pluck('id'))->get();
    }

    private function migrate(): void
    {
        (require base_path(self::MIGRATION))->up();
    }
}
