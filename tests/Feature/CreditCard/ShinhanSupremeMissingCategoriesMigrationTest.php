<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\Category;
use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\PolicyTier;
use App\Models\CreditCard\PolicyTierCategory;
use App\Models\CreditCard\Transaction;
use App\Models\User;
use App\Services\CreditCard\CashbackRecordService;
use App\Services\CreditCard\PolicyCloneService;
use App\Services\CreditCard\StatementPeriodService;
use Carbon\CarbonImmutable;
use Database\Seeders\CreditCardSeeder;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Migration `2026_11_16_000002_add_missing_shinhan_supreme_categories`: bổ sung
 * TMĐT (Lazada, Tiki, TikTok, sàn TMĐT), Điện máy, Nhà sách 12% vào bậc 2 và 3 của
 * blueprint Shinhan Supreme — chỉ thêm, không sửa rule cũ, chạy lại không nhân bản.
 */
class ShinhanSupremeMissingCategoriesMigrationTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private const MIGRATION = 'database/migrations/creditcard/2026_11_16_000002_add_missing_shinhan_supreme_categories.php';

    private const ADDED = ['lazada', 'tiki', 'tiktok', 'san-thuong-mai-dien-tu', 'dien-may', 'nha-sach'];

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();

        app(CreditCardSeeder::class)->run();

        // Hai danh mục này chỉ có trên DB live (không nằm trong bộ seed gốc).
        foreach (['dien-may' => 'Điện máy', 'nha-sach' => 'Nhà sách'] as $slug => $name) {
            Category::firstOrCreate(
                ['scope' => Category::SCOPE_SYSTEM, 'slug' => $slug],
                ['owner_user_id' => Category::SYSTEM_OWNER_ID, 'name' => $name, 'is_active' => true],
            );
        }
    }

    #[Test]
    public function adds_missing_12_percent_categories_to_tiers_two_and_three_only(): void
    {
        $before = $this->snapshot();

        $this->runMigration();

        $tiers = $this->tiers();
        $this->assertCount(3, $tiers);
        $this->assertSame($before[0], $this->snapshotTier($tiers[0]), 'Bậc 1 (chỉ fallback 0,3%) không đổi.');

        foreach ([1, 2] as $index) {
            $tier = $tiers[$index];
            $bySlug = $tier->tierCategoryRules()->with('category')->get()
                ->filter(fn (PolicyTierCategory $rule) => $rule->category !== null)
                ->keyBy(fn (PolicyTierCategory $rule) => $rule->category->slug);

            $oldIds = array_column($before[$index], 'id');

            foreach (self::ADDED as $slug) {
                $this->assertTrue($bySlug->has($slug), 'Bậc '.($index + 1)." phải có {$slug}.");
                $rule = $bySlug->get($slug);
                $this->assertSame('12.000', $rule->cashback_percent);
                $this->assertTrue((bool) $rule->counts_toward_tier_cap);

                // Rule mới thêm: trần danh mục = trần bậc (cùng mẫu rule cũ trên live).
                // Rule đã có sẵn (seeder tạo `san-thuong-mai-dien-tu`) được giữ nguyên.
                if (! in_array($rule->id, $oldIds, true)) {
                    $this->assertSame($tier->max_cashback_per_period, $rule->max_cashback_per_category_per_period);
                }
            }

            // Rule cũ giữ nguyên tỷ lệ / cờ / target.
            foreach ($before[$index] as $old) {
                $this->assertContains($old, $this->snapshotTier($tier));
            }

            $last = $tier->tierCategoryRules()->reorder('sort_order', 'desc')->first();
            $this->assertSame(PolicyTierCategory::SCOPE_OTHER, $last->scope_type, 'Fallback vẫn đứng cuối.');
        }

        $this->assertStringContainsString('Điện máy', $this->template()->description);
    }

    #[Test]
    public function running_twice_does_not_duplicate_rules(): void
    {
        $this->runMigration();
        $after = $this->snapshot();

        $this->runMigration();

        $this->assertSame($after, $this->snapshot());
    }

    #[Test]
    public function engine_pays_12_percent_for_electronics_once_period_reaches_3m(): void
    {
        $this->runMigration();

        $card = $this->makeUserCard(User::factory()->create()->id, ['statement_day' => 31]);
        app(PolicyCloneService::class)->attachTemplateToCard($card, $this->template(), CarbonImmutable::parse('2026-09-01'));

        $period = app(StatementPeriodService::class)->resolvePeriodForDate($card, CarbonImmutable::parse('2026-09-10'));
        $txn = Transaction::create([
            'user_card_id' => $card->id,
            'statement_period_id' => $period->id,
            'category_id' => Category::query()->where('slug', 'dien-may')->value('id'),
            'transaction_date' => '2026-09-05',
            'amount' => '2000000',
            'source' => Transaction::SOURCE_MANUAL,
        ]);
        Transaction::create([
            'user_card_id' => $card->id,
            'statement_period_id' => $period->id,
            'category_id' => Category::query()->where('slug', 'am-thuc-an-uong')->value('id'),
            'transaction_date' => '2026-09-06',
            'amount' => '1000000',
            'source' => Transaction::SOURCE_MANUAL,
        ]);

        app(CashbackRecordService::class)->calculatePeriod($card, $period);

        $this->assertSame('12.000', $txn->refresh()->cashback_percent_snapshot);
        $this->assertSame('240000.00', $txn->cashback_amount_snapshot, '12% × 2tr khi tổng kỳ 3tr (bậc 2).');
    }

    private function runMigration(): void
    {
        (require base_path(self::MIGRATION))->up();
    }

    private function template(): PolicyTemplate
    {
        return PolicyTemplate::query()->system()->where('slug', 'shinhan-supreme-visa')->firstOrFail();
    }

    /**
     * @return Collection<int, PolicyTier>
     */
    private function tiers(): Collection
    {
        return $this->template()->blueprint()->firstOrFail()
            ->tiers()->orderBy('min_total_spend')->get()->values();
    }

    private function snapshot(): array
    {
        return $this->tiers()->map(fn (PolicyTier $tier) => $this->snapshotTier($tier))->all();
    }

    private function snapshotTier(PolicyTier $tier): array
    {
        return $tier->tierCategoryRules()->orderBy('id')->get()
            ->map(fn (PolicyTierCategory $rule): array => [
                'id' => $rule->id,
                'category_id' => $rule->category_id,
                'scope_type' => $rule->scope_type,
                'cashback_percent' => $rule->cashback_percent,
                'counts_toward_tier_cap' => (bool) $rule->counts_toward_tier_cap,
                'cap_cat' => $rule->max_cashback_per_category_per_period,
            ])->all();
    }
}
