<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Quyết định áp bảng "Ánh xạ MCC → danh mục" cho TỪNG thẻ (19/11/2026).
 *
 *   NULL  : tự động — chỉ áp khi chính sách thẻ khớp mặc định của mẫu hệ thống.
 *   1     : luôn áp (kể cả thẻ User đã chỉnh chính sách), miễn mẫu gốc có bảng ánh xạ.
 *   0     : không áp.
 *
 * Cột nullable, mặc định NULL ⇒ hành vi giữ nguyên với mọi thẻ đang có; code cũ không đọc cột.
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    public function up(): void
    {
        Schema::connection($this->connection)->table('credit_card_user_cards', function (Blueprint $table): void {
            $table->boolean('mcc_mapping_enabled')->nullable()->after('current_policy_id');
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->table('credit_card_user_cards', function (Blueprint $table): void {
            $table->dropColumn('mcc_mapping_enabled');
        });
    }
};
