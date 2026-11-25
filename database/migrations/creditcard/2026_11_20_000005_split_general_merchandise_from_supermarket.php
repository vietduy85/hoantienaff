<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tách "Bách hoá tổng hợp" khỏi "Siêu thị" (20/11/2026).
 *
 * Rà hồ sơ MCC các thẻ hoàn siêu thị: mọi ngân hàng (Sacombank, Shinhan, VPBank, BIDV,
 * VietinBank, HSBC, Cake…) định nghĩa siêu thị = 5411 (một số thêm 5499/5451), KHÔNG gồm
 * 5300/5309/5310/5311/5331. Ngược lại nhóm "Mua sắm" của VIB Max Card / VIB One Card gồm
 * 5300–5331 nhưng KHÔNG gồm 5411/5499. Trước đây 5300/5310/5311/5331 mặc định là "Siêu thị"
 * và combo Mua sắm VIB chứa "Siêu thị" + "Cửa hàng tiện lợi" ⇒ tính sai cả hai chiều.
 *
 *   1. Tạo danh mục hệ thống `bach-hoa-tong-hop`.
 *   2. Đổi danh mục mặc định của 5300/5309/5310/5311/5331 sang danh mục mới — chỉ mã đang
 *      là "Siêu thị" hoặc trống (giữ lựa chọn khác của admin).
 *   3. Combo `vib-shopping`, `vib-one-card-mua-sam`: thêm Bách hoá tổng hợp, gỡ Siêu thị và
 *      Cửa hàng tiện lợi.
 *   4. Ánh xạ admin cho 7 mẫu VIB: 5411/5499 → "Chi tiêu khác" (ngoài nhóm, có cảnh báo).
 *
 * KHÔNG sửa giao dịch đã có: `category_id` giữ nguyên; snapshot hoàn tiền chỉ đổi khi kỳ
 * được tính lại. Sau khi chạy: `credit-card:mcc-map-build --write` để sinh lại ánh xạ hồ sơ.
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    public const SLUG = 'bach-hoa-tong-hop';

    public const MCCS = ['5300', '5309', '5310', '5311', '5331'];

    public const COMBOS = ['vib-shopping', 'vib-one-card-mua-sam'];

    public const REMOVED_FROM_COMBOS = ['sieu-thi-tien-loi', 'cua-hang-tien-loi'];

    public const VIB_TEMPLATES = [
        'vib-max-card-visa-starter', 'vib-max-card-visa-plus', 'vib-max-card-visa-pro', 'vib-max-card-visa-elite',
        'vib-one-card-visa-gold', 'vib-one-card-visa-platinum', 'vib-one-card-visa-signature',
    ];

    public const OUTSIDE_MCCS = ['5411', '5499'];

    private const MAP_NOTE = 'VIB: siêu thị (5411) / cửa hàng tiện lợi (5499) không thuộc nhóm Mua sắm — hoàn mức ngoài nhóm.';

    public function up(): void
    {
        $db = DB::connection($this->connection);

        // DB mới (chưa seed danh mục): không có gì để tách — seeder tự tạo danh mục mới.
        if ($db->table('credit_card_categories')->where('scope', 'system')->where('owner_user_id', 0)->where('slug', 'sieu-thi-tien-loi')->doesntExist()) {
            return;
        }

        $db->transaction(function () use ($db): void {
            $newId = $this->ensureCategory();
            $slugIds = $db->table('credit_card_categories')->where('scope', 'system')->where('owner_user_id', 0)->pluck('id', 'slug');

            // 2. Danh mục mặc định MCC.
            $db->table('credit_card_mcc_codes')
                ->whereIn('mcc', self::MCCS)
                ->where(fn ($q) => $q->whereNull('default_category_id')->orWhere('default_category_id', $slugIds['sieu-thi-tien-loi'] ?? 0))
                ->update(['default_category_id' => $newId, 'updated_at' => now()]);

            // 3. Combo Mua sắm của VIB.
            $removeIds = array_values(array_filter(array_map(fn (string $s) => $slugIds[$s] ?? null, self::REMOVED_FROM_COMBOS)));

            foreach ($db->table('credit_card_category_combos')->where('scope', 'system')->whereIn('slug', self::COMBOS)->pluck('id') as $comboId) {
                $db->table('credit_card_category_combo_items')->where('combo_id', $comboId)->whereIn('category_id', $removeIds)->delete();

                if (! $db->table('credit_card_category_combo_items')->where('combo_id', $comboId)->where('category_id', $newId)->exists()) {
                    $db->table('credit_card_category_combo_items')->insert([
                        'combo_id' => $comboId,
                        'category_id' => $newId,
                        'sort_order' => (int) $db->table('credit_card_category_combo_items')->where('combo_id', $comboId)->max('sort_order') + 1,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }

            // 4. 5411/5499 ngoài nhóm trên các mẫu VIB.
            $otherId = $slugIds['chi-tieu-khac'] ?? null;
            if ($otherId === null) {
                return;
            }

            $templateIds = $db->table('credit_card_policy_templates')->where('scope', 'system')->whereIn('slug', self::VIB_TEMPLATES)->pluck('id');

            foreach ($templateIds as $templateId) {
                foreach (self::OUTSIDE_MCCS as $mcc) {
                    if ($db->table('credit_card_mcc_codes')->where('mcc', $mcc)->doesntExist()) {
                        continue;
                    }

                    $existing = $db->table('credit_card_policy_mcc_category_maps')
                        ->where('policy_template_id', $templateId)->where('mcc', $mcc)->where('category_id', $otherId);

                    if ($existing->exists()) {
                        continue;
                    }

                    $db->table('credit_card_policy_mcc_category_maps')->insert([
                        'policy_template_id' => $templateId,
                        'mcc' => $mcc,
                        'category_id' => $otherId,
                        'is_primary' => true,
                        'source' => 'admin',
                        'policy_mcc_row_id' => null,
                        'note' => self::MAP_NOTE,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }
        });
    }

    private function ensureCategory(): int
    {
        $db = DB::connection($this->connection);
        $id = $db->table('credit_card_categories')->where('scope', 'system')->where('owner_user_id', 0)->where('slug', self::SLUG)->value('id');

        if ($id !== null) {
            return (int) $id;
        }

        return (int) $db->table('credit_card_categories')->insertGetId([
            'scope' => 'system',
            'owner_user_id' => 0,
            'name' => 'Bách hoá tổng hợp',
            'slug' => self::SLUG,
            'description' => 'Cửa hàng bách hoá, bán lẻ tổng hợp, cửa hàng giảm giá, miễn thuế (MCC 5300, 5309, 5310, 5311, 5331).',
            'is_active' => true,
            'is_default' => false,
            'sort_order' => 25,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Khôi phục cấu hình cũ. Danh mục mới chỉ bị xoá khi chưa có giao dịch/rule nào dùng.
     */
    public function down(): void
    {
        $db = DB::connection($this->connection);

        $db->transaction(function () use ($db): void {
            $slugIds = $db->table('credit_card_categories')->where('scope', 'system')->where('owner_user_id', 0)->pluck('id', 'slug');
            $newId = $slugIds[self::SLUG] ?? null;

            $templateIds = $db->table('credit_card_policy_templates')->where('scope', 'system')->whereIn('slug', self::VIB_TEMPLATES)->pluck('id');
            $db->table('credit_card_policy_mcc_category_maps')
                ->whereIn('policy_template_id', $templateIds)->whereIn('mcc', self::OUTSIDE_MCCS)
                ->where('source', 'admin')->where('note', self::MAP_NOTE)->delete();

            foreach ($db->table('credit_card_category_combos')->where('scope', 'system')->whereIn('slug', self::COMBOS)->pluck('id') as $comboId) {
                foreach (self::REMOVED_FROM_COMBOS as $slug) {
                    $categoryId = $slugIds[$slug] ?? null;
                    if ($categoryId !== null && ! $db->table('credit_card_category_combo_items')->where('combo_id', $comboId)->where('category_id', $categoryId)->exists()) {
                        $db->table('credit_card_category_combo_items')->insert([
                            'combo_id' => $comboId, 'category_id' => $categoryId, 'sort_order' => 0,
                            'created_at' => now(), 'updated_at' => now(),
                        ]);
                    }
                }
                if ($newId !== null) {
                    $db->table('credit_card_category_combo_items')->where('combo_id', $comboId)->where('category_id', $newId)->delete();
                }
            }

            if ($newId === null) {
                return;
            }

            $db->table('credit_card_mcc_codes')->whereIn('mcc', self::MCCS)->where('default_category_id', $newId)
                ->update(['default_category_id' => $slugIds['sieu-thi-tien-loi'] ?? null, 'updated_at' => now()]);

            if (! $db->table('credit_card_transactions')->where('category_id', $newId)->exists()
                && ! $db->table('credit_card_policy_tier_categories')->where('category_id', $newId)->exists()
                && ! $db->table('credit_card_category_combo_items')->where('category_id', $newId)->exists()
                && ! $db->table('credit_card_policy_mcc_category_maps')->where('category_id', $newId)->exists()) {
                $db->table('credit_card_categories')->where('id', $newId)->delete();
            }
        });
    }
};
