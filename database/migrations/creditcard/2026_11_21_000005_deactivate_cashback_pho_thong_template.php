<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Ẩn mẫu hệ thống "Cashback phổ thông" (`cashback-pho-thong`) khỏi mọi gợi ý và danh sách chọn
 * thẻ (21/11/2026): đây chỉ là mẫu chuẩn basic của quản trị, không phải thẻ thật.
 *
 * Chỉ đổi `is_active` ⇒ các nơi lọc `is_active = true` (tìm quyền lợi, gợi ý thẻ, tối ưu danh
 * mục thẻ, chọn chính sách khi thêm/sửa thẻ, hướng dẫn) bỏ qua mẫu. Thẻ đã gắn trước đó giữ
 * nguyên chính sách đã sao chép (engine không đọc lại mẫu). Không xoá dữ liệu.
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    public function up(): void
    {
        DB::connection($this->connection)->table('credit_card_policy_templates')
            ->where('scope', 'system')->where('slug', 'cashback-pho-thong')
            ->update(['is_active' => false, 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::connection($this->connection)->table('credit_card_policy_templates')
            ->where('scope', 'system')->where('slug', 'cashback-pho-thong')
            ->update(['is_active' => true, 'updated_at' => now()]);
    }
};
