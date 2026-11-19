<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Duyệt thay đổi từ RCGV cho bảng merchant ↔ MCC (18/11/2026):
 *  - `rcgv_note`: ghi chú RCGV lần gần nhất đã thấy ⇒ biết RCGV có ĐỔI hay không.
 *  - `pending_note` + `pending_at`: RCGV đổi ghi chú của dòng admin quản lý ⇒ chờ admin duyệt.
 *  - `review_status = 'pending_new'`: RCGV thêm mã mới cho cửa hàng admin đang quản lý ⇒
 *    ẩn với user tới khi admin duyệt.
 * Chỉ thêm cột nullable ⇒ code cũ chạy bình thường. Rollback: bỏ 4 cột.
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    public function up(): void
    {
        $schema = Schema::connection($this->connection);

        $schema->table('credit_card_mcc_merchants', function (Blueprint $table) use ($schema) {
            if (! $schema->hasColumn('credit_card_mcc_merchants', 'rcgv_note')) {
                $table->text('rcgv_note')->nullable()->after('note')->comment('Ghi chú RCGV lần gần nhất đã thấy');
            }
            if (! $schema->hasColumn('credit_card_mcc_merchants', 'pending_note')) {
                $table->text('pending_note')->nullable()->after('rcgv_note')->comment('RCGV đề xuất ghi chú mới, chờ admin duyệt');
            }
            if (! $schema->hasColumn('credit_card_mcc_merchants', 'pending_at')) {
                $table->timestamp('pending_at')->nullable()->after('pending_note');
            }
            if (! $schema->hasColumn('credit_card_mcc_merchants', 'review_status')) {
                $table->string('review_status', 20)->nullable()->after('pending_at')
                    ->comment('pending_new = cặp mới từ RCGV cho cửa hàng admin quản lý, chờ duyệt');
                $table->index('review_status');
            }
        });

        // Dòng RCGV chưa bị admin sửa: ghi chú hiện tại chính là ghi chú RCGV đã thấy.
        DB::connection($this->connection)->table('credit_card_mcc_merchants')
            ->where('edited_by_admin', false)
            ->where('source', '!=', 'admin')
            ->whereNull('rcgv_note')
            ->update(['rcgv_note' => DB::raw('note')]);
    }

    public function down(): void
    {
        Schema::connection($this->connection)->table('credit_card_mcc_merchants', function (Blueprint $table) {
            $table->dropIndex(['review_status']);
            $table->dropColumn(['rcgv_note', 'pending_note', 'pending_at', 'review_status']);
        });
    }
};
