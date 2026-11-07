<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Quyết toán HÀNG TUẦN phí AI (Gemini) vào ví người dùng.
 *
 * Mỗi dòng `gemini_settlements` = một lần trừ ví của một người dùng cho một tuần;
 * `unique(user_id, week_start)` chặn trừ hai lần cho cùng tuần. Các dòng
 * `gemini_usage_logs` đã được thu mang `settlement_id`; dòng còn NULL là chưa thu
 * (tuần này, hoặc tuần trước nhưng ví không đủ — sẽ gộp vào lần quyết toán sau).
 *
 * Chỉ thêm bảng + thêm một cột nullable: bản ứng dụng cũ không bị ảnh hưởng.
 * Rollback: bỏ cột `settlement_id` rồi drop bảng `gemini_settlements`
 * (giao dịch ví đã ghi vẫn nằm ở `wallet_transactions`, cần xử lý riêng nếu hoàn tác).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gemini_settlements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->date('week_start')->comment('Thứ Hai của tuần được quyết toán');
            $table->date('week_end')->comment('Chủ Nhật của tuần được quyết toán');
            $table->unsignedInteger('calls');
            $table->decimal('charge_exact', 14, 4)->comment('Tổng charge_vnd của các lượt, chưa làm tròn');
            $table->decimal('amount', 14, 2)->comment('Số đã trừ ví (VNĐ, làm tròn số nguyên)');
            $table->unsignedBigInteger('wallet_transaction_id')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'week_start'], 'gemini_settlements_user_week_unique');
        });

        Schema::table('gemini_usage_logs', function (Blueprint $table) {
            $table->unsignedBigInteger('settlement_id')->nullable()->after('charge_vnd');
            $table->index(['settlement_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::table('gemini_usage_logs', function (Blueprint $table) {
            $table->dropIndex(['settlement_id', 'user_id']);
            $table->dropColumn('settlement_id');
        });

        Schema::dropIfExists('gemini_settlements');
    }
};
