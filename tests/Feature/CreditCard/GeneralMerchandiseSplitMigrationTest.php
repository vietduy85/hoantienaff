<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\Category;
use App\Models\CreditCard\CategoryCombo;
use App\Models\CreditCard\CategoryComboItem;
use App\Models\CreditCard\MccCode;
use App\Models\CreditCard\PolicyMccCategoryMap;
use App\Models\CreditCard\PolicyTemplate;
use Database\Seeders\CreditCardSeeder;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Tách "Bách hoá tổng hợp" khỏi "Siêu thị" (migration 20/11/2026): MCC 5300–5331 sang danh mục
 * mới, combo Mua sắm VIB bỏ Siêu thị/Cửa hàng tiện lợi, 5411/5499 ngoài nhóm trên mẫu VIB.
 */
class GeneralMerchandiseSplitMigrationTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private const MIGRATION = 'database/migrations/creditcard/2026_11_20_000005_split_general_merchandise_from_supermarket.php';

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();
    }

    private function categoryId(string $slug): int
    {
        return (int) Category::query()->where('scope', Category::SCOPE_SYSTEM)->where('slug', $slug)->value('id');
    }

    private function comboMembers(string $slug): array
    {
        $combo = CategoryCombo::query()->where('scope', CategoryCombo::SCOPE_SYSTEM)->where('slug', $slug)->sole();

        return $combo->items()->pluck('category_id')->map(fn ($id): int => (int) $id)->sort()->values()->all();
    }

    /** Dựng lại trạng thái TRƯỚC khi sửa: 5311/5331 mặc định Siêu thị, combo VIB chứa Siêu thị + Cửa hàng tiện lợi. */
    private function seedLegacyState(): void
    {
        app(CreditCardSeeder::class)->run();

        $supermarket = $this->categoryId('sieu-thi-tien-loi');
        $convenience = Category::query()->firstOrCreate(
            ['scope' => Category::SCOPE_SYSTEM, 'owner_user_id' => Category::SYSTEM_OWNER_ID, 'slug' => 'cua-hang-tien-loi'],
            ['name' => 'Cửa hàng tiện lợi', 'is_active' => true, 'is_default' => false, 'sort_order' => 21],
        );

        foreach (['5311' => $supermarket, '5331' => $supermarket, '5411' => $supermarket, '5499' => $convenience->id, '5300' => $this->categoryId('thoi-trang')] as $mcc => $categoryId) {
            MccCode::query()->updateOrCreate(['mcc' => (string) $mcc], ['description_vi' => 'MCC '.$mcc, 'verification_status' => MccCode::STATUS_UNVERIFIED, 'default_category_id' => $categoryId]);
        }

        foreach (['vib-shopping', 'vib-one-card-mua-sam'] as $slug) {
            $combo = CategoryCombo::query()->where('scope', CategoryCombo::SCOPE_SYSTEM)->where('slug', $slug)->sole();
            $combo->items()->where('category_id', $this->categoryId('bach-hoa-tong-hop'))->delete();
            foreach ([$supermarket, $convenience->id] as $categoryId) {
                CategoryComboItem::query()->firstOrCreate(['combo_id' => $combo->id, 'category_id' => $categoryId], ['sort_order' => 0]);
            }
        }
    }

    #[Test]
    public function migration_moves_general_merchandise_out_of_supermarket_and_fixes_vib_shopping(): void
    {
        $this->seedLegacyState();

        (require base_path(self::MIGRATION))->up();
        (require base_path(self::MIGRATION))->up(); // chạy lại an toàn

        $merchandise = $this->categoryId('bach-hoa-tong-hop');
        $this->assertGreaterThan(0, $merchandise);
        $this->assertSame(1, Category::query()->where('slug', 'bach-hoa-tong-hop')->count());

        $default = fn (string $mcc): ?int => MccCode::query()->where('mcc', $mcc)->value('default_category_id');
        $this->assertSame($merchandise, $default('5311'));
        $this->assertSame($merchandise, $default('5331'));
        $this->assertSame($this->categoryId('sieu-thi-tien-loi'), $default('5411'), '5411 vẫn là Siêu thị.');
        $this->assertSame($this->categoryId('thoi-trang'), $default('5300'), 'Lựa chọn khác của admin được giữ.');

        foreach (['vib-shopping', 'vib-one-card-mua-sam'] as $slug) {
            $members = $this->comboMembers($slug);
            $this->assertContains($merchandise, $members);
            $this->assertNotContains($this->categoryId('sieu-thi-tien-loi'), $members);
            $this->assertNotContains($this->categoryId('cua-hang-tien-loi'), $members);
            $this->assertSame($members, array_values(array_unique($members)));
        }

        $vib = PolicyTemplate::query()->system()->whereIn('slug', ['vib-max-card-visa-elite', 'vib-one-card-visa-gold'])->pluck('id');
        $this->assertCount(2, $vib);
        foreach ($vib as $templateId) {
            $maps = PolicyMccCategoryMap::query()->where('policy_template_id', $templateId)->whereIn('mcc', ['5411', '5499'])->get();
            $this->assertCount(2, $maps);
            $this->assertSame([$this->categoryId('chi-tieu-khac')], $maps->pluck('category_id')->map(fn ($id) => (int) $id)->unique()->values()->all());
            $this->assertSame(PolicyMccCategoryMap::SOURCE_ADMIN, $maps[0]->source);
        }

        $other = PolicyTemplate::query()->system()->where('slug', 'bidv-visa-cashback-360')->value('id');
        if ($other !== null) {
            $this->assertSame(0, PolicyMccCategoryMap::query()->where('policy_template_id', $other)->whereIn('mcc', ['5411', '5499'])->count(), 'Thẻ không phải VIB không bị đụng.');
        }
    }

    #[Test]
    public function down_restores_the_previous_configuration(): void
    {
        $this->seedLegacyState();
        $migration = require base_path(self::MIGRATION);
        $migration->up();
        $migration->down();

        $supermarket = $this->categoryId('sieu-thi-tien-loi');
        $this->assertSame($supermarket, MccCode::query()->where('mcc', '5311')->value('default_category_id'));
        $this->assertContains($supermarket, $this->comboMembers('vib-shopping'));
        $this->assertSame(0, PolicyMccCategoryMap::query()->whereIn('mcc', ['5411', '5499'])->count());
    }
}
