<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phí AI chuyển từ "quyết toán mỗi tuần" sang "trừ ví ngay sau mỗi lượt".
 *
 *   - `wallet_transaction_id` / `charged_vnd`: giao dịch ví đã trừ cho lượt này và số đã trừ
 *     (VNĐ nguyên, tối thiểu 1đ). NULL = chưa trừ.
 *   - `waived_at`: lượt được MIỄN phí. Theo quyết định của chủ dự án (13/11/2026), mọi lượt
 *     CŨ chưa quyết toán tại thời điểm chạy migration được miễn — không thu gộp.
 *
 * Chỉ thêm cột + đánh dấu dòng cũ; không xóa, không đổi số tiền nào. Rollback: bỏ ba cột
 * (các lượt đã trừ từng lần vẫn nằm nguyên trong `wallet_transactions`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gemini_usage_logs', function (Blueprint $table) {
            $table->unsignedBigInteger('wallet_transaction_id')->nullable()->after('settlement_id');
            $table->decimal('charged_vnd', 14, 2)->nullable()->after('wallet_transaction_id')
                ->comment('Số đã trừ ví cho lượt này (VNĐ nguyên)');
            $table->timestamp('waived_at')->nullable()->after('charged_vnd')
                ->comment('Lượt được miễn phí (lượt cũ chưa quyết toán khi chuyển sang trừ từng lượt)');

            $table->index('wallet_transaction_id');
        });

        DB::table('gemini_usage_logs')
            ->whereNull('settlement_id')
            ->whereNull('wallet_transaction_id')
            ->update(['waived_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('gemini_usage_logs', function (Blueprint $table) {
            $table->dropIndex(['wallet_transaction_id']);
            $table->dropColumn(['wallet_transaction_id', 'charged_vnd', 'waived_at']);
        });
    }
};
