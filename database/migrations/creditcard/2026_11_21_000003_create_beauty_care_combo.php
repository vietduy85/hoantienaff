<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Combo hệ thống `combo-cham-soc-sac-dep` (thêm 21/11/2026): một thành viên "Chăm sóc sắc đẹp"
 * (spa, massage, làm đẹp — MCC 7297, 7298). Danh mục này chỉ có trên DB đang chạy nên mẫu thẻ
 * phải trỏ qua combo. Dùng cho SeABank Visa Signature (spa 5%) và SeALady Cashback (7298 ×5).
 *
 * Phải chạy TRƯỚC `credit-card:seed-templates seabank-visa-signature seabank-sealady-cashback`
 * (lệnh đó lấy combo từ DB). Định nghĩa giống `CreditCardSeeder::seedResearchedCombos`.
 *
 * DB chưa có danh mục `cham-soc-sac-dep` ⇒ bỏ qua (seeder tạo combo rỗng). Chạy lại an toàn.
 * down() chỉ xoá combo khi chưa có rule nào dùng.
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    private const SLUG = 'combo-cham-soc-sac-dep';

    public function up(): void
    {
        $db = DB::connection($this->connection);
        $categoryId = $db->table('credit_card_categories')->where('scope', 'system')
            ->where('slug', 'cham-soc-sac-dep')->value('id');

        if ($categoryId === null) {
            return;
        }

        $db->transaction(function () use ($db, $categoryId): void {
            $comboId = $db->table('credit_card_category_combos')
                ->where('scope', 'system')->where('slug', self::SLUG)->value('id');

            if ($comboId === null) {
                $comboId = $db->table('credit_card_category_combos')->insertGetId([
                    'scope' => 'system',
                    'owner_user_id' => 0,
                    'name' => 'Chăm sóc sắc đẹp (spa, massage, làm đẹp)',
                    'slug' => self::SLUG,
                    'description' => 'Spa, massage, chăm sóc sắc đẹp (MCC 7297, 7298). Combo một danh mục để mẫu thẻ dùng được danh mục Chăm sóc sắc đẹp.',
                    'is_active' => true,
                    'sort_order' => 75,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $exists = $db->table('credit_card_category_combo_items')
                ->where('combo_id', $comboId)->where('category_id', $categoryId)->exists();

            if (! $exists) {
                $db->table('credit_card_category_combo_items')->insert([
                    'combo_id' => $comboId,
                    'category_id' => $categoryId,
                    'sort_order' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });
    }

    public function down(): void
    {
        $db = DB::connection($this->connection);
        $comboId = $db->table('credit_card_category_combos')
            ->where('scope', 'system')->where('slug', self::SLUG)->value('id');

        if ($comboId === null || $db->table('credit_card_policy_tier_categories')->where('combo_id', $comboId)->exists()) {
            return;
        }

        $db->table('credit_card_category_combo_items')->where('combo_id', $comboId)->delete();
        $db->table('credit_card_category_combos')->where('id', $comboId)->delete();
    }
};
