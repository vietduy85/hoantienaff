<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Sửa mẫu "MB Ultimate JCB" (`mb-ultimate-jcb`, 21/11/2026).
 *
 * Thể lệ: hoàn 10% bảo hiểm, y tế, giáo dục; tối đa 800.000đ/kỳ sao kê, RIÊNG bảo hiểm tối đa
 * 400.000đ. Blueprint đang đặt trần 400.000đ cho CẢ y tế và giáo dục ⇒ bỏ trần danh mục của hai
 * rule này (giữ trần bảo hiểm 400k và trần bậc 800k). Chỉ sửa rule còn đúng 400.000đ.
 *
 * Kèm sửa metadata vòng đời: blueprint duy nhất của mẫu đang `superseded` với effective_to trước
 * effective_from (không có version nào thay thế) ⇒ `currentBlueprint()` rỗng. Chỉ khi mẫu có
 * đúng MỘT blueprint mới đưa về `active`, effective_to = NULL.
 *
 * Chính sách đã sao chép trên thẻ người dùng không đổi ở đây (xử lý riêng, có báo cáo).
 * down(): không tự hoàn tác.
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    public function up(): void
    {
        $db = DB::connection($this->connection);
        $template = $db->table('credit_card_policy_templates')->where('scope', 'system')->where('slug', 'mb-ultimate-jcb')->first();

        if ($template === null) {
            return;
        }

        $blueprints = $db->table('credit_card_policies')->where('template_id', $template->id)->whereNull('user_card_id')->get();
        $blueprintId = $template->default_version_id ?? $blueprints->sortByDesc('version_no')->first()?->id;

        if ($blueprintId === null) {
            return;
        }

        $categoryIds = $db->table('credit_card_categories')->where('scope', 'system')
            ->whereIn('slug', ['y-te-benh-vien', 'giao-duc-hoc-phi'])->pluck('id');

        $db->table('credit_card_policy_tier_categories')
            ->whereIn('tier_id', $db->table('credit_card_policy_tiers')->where('policy_id', $blueprintId)->select('id'))
            ->whereIn('category_id', $categoryIds)
            ->where('max_cashback_per_category_per_period', 400000)
            ->update(['max_cashback_per_category_per_period' => null, 'updated_at' => now()]);

        $only = $blueprints->count() === 1 ? $blueprints->first() : null;

        if ($only !== null && (int) $only->id === (int) $blueprintId && $only->status === 'superseded'
            && $only->effective_to !== null && $only->effective_to < $only->effective_from) {
            $db->table('credit_card_policies')->where('id', $only->id)
                ->update(['status' => 'active', 'effective_to' => null, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // Không tự hoàn tác; khôi phục bằng credit-card:backup nếu cần.
    }
};
