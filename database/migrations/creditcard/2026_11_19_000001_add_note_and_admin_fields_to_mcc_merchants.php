<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Merchant ↔ MCC do admin quản lý (18/11/2026):
 *  - `note`: trường hợp nào ra MCC đó (vd "mua hàng trên app Shopee", "thanh toán qua ví").
 *  - `edited_by_admin`: admin đã sửa ⇒ lần đồng bộ RCGV sau KHÔNG ghi đè.
 *  - `deleted_at`: admin xoá ⇒ đồng bộ RCGV không thêm lại (unique tên+mcc vẫn giữ dòng đã xoá).
 * Chỉ thêm cột nullable/default ⇒ code cũ chạy bình thường. Rollback: bỏ 3 cột.
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    public function up(): void
    {
        $schema = Schema::connection($this->connection);

        $schema->table('credit_card_mcc_merchants', function (Blueprint $table) use ($schema) {
            if (! $schema->hasColumn('credit_card_mcc_merchants', 'note')) {
                $table->text('note')->nullable()->after('mcc')->comment('Trường hợp nào ra MCC này');
            }
            if (! $schema->hasColumn('credit_card_mcc_merchants', 'edited_by_admin')) {
                $table->boolean('edited_by_admin')->default(false)->after('source_url');
            }
            if (! $schema->hasColumn('credit_card_mcc_merchants', 'deleted_at')) {
                $table->softDeletes();
            }
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->table('credit_card_mcc_merchants', function (Blueprint $table) {
            $table->dropSoftDeletes();
            $table->dropColumn(['note', 'edited_by_admin']);
        });
    }
};
