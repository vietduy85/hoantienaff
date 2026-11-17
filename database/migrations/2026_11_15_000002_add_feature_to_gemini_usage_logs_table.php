<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ghi rõ mỗi lượt AI thuộc tính năng nào: `card` (nhập giao dịch thẻ) | `cash_book` (Sổ thu chi).
 * Phục vụ trang quản trị "Người dùng thẻ tín dụng" (số lần nhập bằng giọng nói / ảnh của các thẻ).
 *
 * KHÔNG đổi số tiền / trạng thái trừ ví nào. Điền ngược cho dòng cũ ĐÃ trừ ví, theo mô tả giao dịch
 * ví do GeminiUsageRecorder ghi ("Phí AI nhập giao dịch thẻ …" / "Phí AI nhập Sổ thu chi …").
 * Dòng cũ được miễn phí (không có giao dịch ví) giữ NULL = không rõ tính năng.
 * Rollback: bỏ chỉ mục + cột.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gemini_usage_logs', function (Blueprint $table) {
            $table->string('feature', 12)->nullable()->after('kind')
                ->comment('card | cash_book; NULL = lượt cũ không rõ');
            $table->index(['user_id', 'feature', 'kind']);
        });

        foreach (['card' => '%nhập giao dịch thẻ%', 'cash_book' => '%nhập Sổ thu chi%'] as $feature => $pattern) {
            DB::table('gemini_usage_logs')
                ->whereNull('feature')
                ->whereIn('wallet_transaction_id', DB::table('wallet_transactions')
                    ->select('id')
                    ->where('description', 'like', $pattern))
                ->update(['feature' => $feature]);
        }
    }

    public function down(): void
    {
        Schema::table('gemini_usage_logs', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'feature', 'kind']);
            $table->dropColumn('feature');
        });
    }
};
