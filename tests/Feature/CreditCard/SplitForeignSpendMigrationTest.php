<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\Category;
use App\Models\CreditCard\CategoryCombo;
use App\Models\CreditCard\CategoryComboItem;
use App\Models\CreditCard\Policy;
use App\Models\CreditCard\PolicyTierCategory;
use App\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Migration `2026_11_17_000003_split_foreign_spend_online_offline`.
 */
class SplitForeignSpendMigrationTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private const MIGRATION = 'database/migrations/creditcard/2026_11_17_000003_split_foreign_spend_online_offline.php';

    private User $owner;

    private Category $foreign;

    private Category $shopping;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();

        $this->owner = User::factory()->create();
        $this->foreign = $this->makeSystemCategory(['slug' => 'chi-tieu-nuoc-ngoai', 'name' => 'Chi tiêu nước ngoài / Ngoại tệ', 'sort_order' => 120]);
        $this->shopping = $this->makeSystemCategory(['slug' => 'mua-sam-truc-tuyen', 'name' => 'Mua sắm trực tuyến']);
    }

    #[Test]
    public function the_old_category_becomes_online_and_a_general_combo_holds_both(): void
    {
        $this->migrate();

        $offline = $this->offline();
        $this->assertSame('Chi tiêu nước ngoài Online', $this->foreign->refresh()->name);
        $this->assertSame('Chi tiêu nước ngoài Offline', $offline->name);
        $this->assertEqualsCanonicalizing(
            [$this->foreign->id, $offline->id],
            $this->members(CategoryCombo::query()->system()->where('slug', 'combo-chi-tieu-nuoc-ngoai')->firstOrFail()),
        );
    }

    #[Test]
    public function rules_follow_each_card_channel(): void
    {
        $everyday = $this->policyFor('techcombank-everyday', '8.000');
        $shinhan = $this->policyFor('shinhan-365-cashback-platinum', '3.000');
        $amex = $this->policyFor('sacombank-platinum-amex', '10.000');
        $custom = $this->policyFor(null, '2.000');

        $this->migrate();
        $this->migrate();

        $offline = $this->offline();
        $combo = CategoryCombo::query()->system()->where('slug', 'combo-chi-tieu-nuoc-ngoai')->firstOrFail();

        $this->assertSame([[$this->foreign->id, null, '8.000']], $this->rules($everyday));
        $this->assertSame([[$offline->id, null, '3.000']], $this->rules($shinhan));
        $this->assertEqualsCanonicalizing(
            [[$offline->id, null, '10.000'], [$this->foreign->id, null, '5.000']],
            $this->rules($amex),
        );
        $this->assertSame([[null, $combo->id, '2.000']], $this->rules($custom));
    }

    #[Test]
    public function combos_get_the_right_channel(): void
    {
        $shopping = $this->combo('combo-mua-sam-truc-tuyen', 'Combo Mua sắm trực tuyến', [$this->shopping->id]);
        $travel = $this->combo('vib-travel', 'Du lịch — Travel', [$this->foreign->id]);

        $this->migrate();

        $this->assertEqualsCanonicalizing([$this->shopping->id, $this->foreign->id], $this->members($shopping));
        $this->assertSame([$this->offline()->id], $this->members($travel));
    }

    private function policyFor(?string $templateSlug, string $percent): Policy
    {
        $card = $this->makeUserCard($this->owner->id);
        $policy = $this->makePolicyForCard($card, [['min' => 0, 'max' => null]], [
            ['category_id' => $this->foreign->id, 'percent' => $percent],
        ]);

        if ($templateSlug !== null) {
            $policy->forceFill(['template_id' => $this->makeSystemTemplate(['slug' => $templateSlug])->id])->save();
        }

        return $policy;
    }

    /**
     * @return list<array{0: ?int, 1: ?int, 2: string}>
     */
    private function rules(Policy $policy): array
    {
        return PolicyTierCategory::query()
            ->whereHas('tier', fn ($q) => $q->where('policy_id', $policy->id))
            ->where(fn ($q) => $q->whereNotNull('category_id')->orWhereNotNull('combo_id'))
            ->get()
            ->map(fn (PolicyTierCategory $rule) => [
                $rule->category_id === null ? null : (int) $rule->category_id,
                $rule->combo_id === null ? null : (int) $rule->combo_id,
                (string) $rule->cashback_percent,
            ])
            ->all();
    }

    private function combo(string $slug, string $name, array $categoryIds): CategoryCombo
    {
        $combo = CategoryCombo::create([
            'scope' => CategoryCombo::SCOPE_SYSTEM,
            'owner_user_id' => CategoryCombo::SYSTEM_OWNER_ID,
            'slug' => $slug,
            'name' => $name,
            'is_active' => true,
        ]);

        foreach ($categoryIds as $i => $categoryId) {
            CategoryComboItem::create(['combo_id' => $combo->id, 'category_id' => $categoryId, 'sort_order' => $i]);
        }

        return $combo;
    }

    /**
     * @return list<int>
     */
    private function members(CategoryCombo $combo): array
    {
        return array_map('intval', $combo->items()->pluck('category_id')->all());
    }

    private function offline(): Category
    {
        return Category::query()->where('slug', 'chi-tieu-nuoc-ngoai-offline')->firstOrFail();
    }

    private function migrate(): void
    {
        (require base_path(self::MIGRATION))->up();
    }
}
