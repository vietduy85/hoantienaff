<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Combo hệ thống `lpb-ultimate-tinh-hoa` cho gói 2 "Trải nghiệm tinh hoa" của LPBank JCB
 * Ultimate (thêm 21/11/2026): Ẩm thực + Khách sạn & Lưu trú + Chăm sóc sắc đẹp (xấp xỉ spa),
 * dùng chung trần 800.000đ/kỳ.
 *
 * Phải chạy TRƯỚC `credit-card:seed-templates lpbank-ultimate-jcb-tinh-hoa` (lệnh đó lấy
 * combo từ DB). Định nghĩa giống `CreditCardSeeder::seedResearchedCombos` để DB mới và DB
 * đang chạy khớp nhau.
 *
 * DB mới (chưa seed danh mục) ⇒ bỏ qua; seeder sẽ tạo combo. Chạy lại an toàn: combo đã có thì
 * chỉ thêm thành viên còn thiếu. down() chỉ xoá combo khi chưa có rule nào dùng.
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    private const SLUG = 'lpb-ultimate-tinh-hoa';

    private const CATEGORY_SLUGS = ['am-thuc-an-uong', 'khach-san-luu-tru', 'cham-soc-sac-dep'];

    public function up(): void
    {
        $db = DB::connection($this->connection);
        $categoryIds = $db->table('credit_card_categories')->where('scope', 'system')
            ->whereIn('slug', self::CATEGORY_SLUGS)->pluck('id', 'slug');

        if (! isset($categoryIds['am-thuc-an-uong'])) {
            return;
        }

        $db->transaction(function () use ($db, $categoryIds): void {
            $comboId = $db->table('credit_card_category_combos')
                ->where('scope', 'system')->where('slug', self::SLUG)->value('id');

            if ($comboId === null) {
                $comboId = $db->table('credit_card_category_combos')->insertGetId([
                    'scope' => 'system',
                    'owner_user_id' => 0,
                    'name' => 'LPBank JCB Ultimate — Ẩm thực, Nghỉ dưỡng, Spa (gói Trải nghiệm tinh hoa)',
                    'slug' => self::SLUG,
                    'description' => 'Nhóm 10% của gói 2 "Trải nghiệm tinh hoa" thẻ LPBank JCB Ultimate, dùng chung trần 800.000đ/kỳ sao kê: ẩm thực (MCC 5812–5814), nghỉ dưỡng (khách sạn/resort 3501–3839, 7011), spa (7298, xấp xỉ bằng Chăm sóc sắc đẹp).',
                    'is_active' => true,
                    'sort_order' => 74,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $existing = $db->table('credit_card_category_combo_items')->where('combo_id', $comboId)
                ->pluck('category_id')->map(fn ($id): int => (int) $id)->all();
            $sortOrder = count($existing);

            foreach (self::CATEGORY_SLUGS as $slug) {
                $categoryId = $categoryIds[$slug] ?? null;

                if ($categoryId === null || in_array((int) $categoryId, $existing, true)) {
                    continue;
                }

                $db->table('credit_card_category_combo_items')->insert([
                    'combo_id' => $comboId,
                    'category_id' => $categoryId,
                    'sort_order' => $sortOrder++,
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
