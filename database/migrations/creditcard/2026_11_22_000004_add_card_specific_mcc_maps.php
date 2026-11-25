<?php

use App\Models\CreditCard\PolicyMccCategoryMap;
use App\Models\CreditCard\PolicyTemplate;
use App\Services\CreditCard\PolicyMccCategoryMapBuilder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Ánh xạ MCC riêng cho thẻ (nguồn admin — "Sinh lại từ hồ sơ" không xoá), quản trị duyệt 22/11/2026:
 *
 *   - VPBank Cake Freedom: 5262 nằm trong dòng "Hoàn tiền cố định" (Shopee MCC 5262) nhưng chưa có
 *     ánh xạ ⇒ giao dịch 5262 không vào Shopee 20%. Thêm 5262 ⇒ Shopee (chính).
 *   - Techcombank Spark – Du lịch: 7032, 7033 (khu cắm trại) và 7991 (điểm tham quan) thuộc lĩnh vực
 *     Giải trí nhưng bị suy theo mã sang Khách sạn / Du lịch 8%. Đưa về "Chi tiêu khác" (0,1%).
 *     7011 (khách sạn) trong dòng Du lịch ⇒ Khách sạn & Lưu trú (cùng 8%, đúng danh mục).
 *
 * Sau đó sinh lại ánh xạ của hai mẫu (bộ sinh bỏ ánh xạ hồ sơ của mã đã có dòng chính admin).
 * Chạy lại an toàn. down(): xoá đúng các dòng admin này rồi sinh lại.
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    private const MAPS = [
        'vpbank-cake-freedom-visa' => [
            ['5262', 'shopee', 'Thể lệ: Shopee (MCC 5262) thuộc nhóm hoàn tiền cố định.'],
        ],
        'techcombank-spark-du-lich' => [
            ['7011', 'khach-san-luu-tru', 'Khách sạn trong lĩnh vực Du lịch (tên dòng "Du lịch" kéo cả mã về Vé máy bay).'],
            ['7032', 'chi-tieu-khac', 'Thuộc lĩnh vực Giải trí, không phải Du lịch.'],
            ['7033', 'chi-tieu-khac', 'Thuộc lĩnh vực Giải trí, không phải Du lịch.'],
            ['7991', 'chi-tieu-khac', 'Thuộc lĩnh vực Giải trí, không phải Du lịch.'],
        ],
    ];

    public function up(): void
    {
        $this->apply(true);
    }

    public function down(): void
    {
        $this->apply(false);
    }

    private function apply(bool $add): void
    {
        $db = DB::connection($this->connection);
        $catIds = $db->table('credit_card_categories')->where('scope', 'system')->pluck('id', 'slug');

        foreach (self::MAPS as $templateSlug => $maps) {
            $template = PolicyTemplate::query()->system()->where('slug', $templateSlug)->first();
            if ($template === null) {
                continue;
            }

            $db->transaction(function () use ($db, $template, $maps, $catIds, $add): void {
                foreach ($maps as [$mcc, $slug, $note]) {
                    $categoryId = $catIds[$slug] ?? null;
                    if ($categoryId === null) {
                        continue;
                    }
                    $keys = ['policy_template_id' => $template->id, 'mcc' => $mcc, 'category_id' => $categoryId];

                    if (! $add) {
                        PolicyMccCategoryMap::query()->where($keys)->where('source', PolicyMccCategoryMap::SOURCE_ADMIN)->delete();

                        continue;
                    }

                    $db->table('credit_card_policy_mcc_category_maps')
                        ->where('policy_template_id', $template->id)->where('mcc', $mcc)->update(['is_primary' => false]);
                    PolicyMccCategoryMap::query()->updateOrCreate($keys, [
                        'source' => PolicyMccCategoryMap::SOURCE_ADMIN, 'is_primary' => true, 'note' => $note,
                    ]);
                }
            });

            app(PolicyMccCategoryMapBuilder::class)->build($template, true);
        }
    }
};
