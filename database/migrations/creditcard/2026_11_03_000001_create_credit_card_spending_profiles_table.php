<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bộ chi tiêu theo danh mục — user đặt tên và lưu lại để dùng ở "Tối ưu bộ thẻ".
 *
 * KHÁC `credit_card_reports` (chỉ lưu cấu hình, số tính lại mỗi lần mở): bảng này
 * CHỐT số tiền tại thời điểm lưu (`amounts` = {category_id: VND}). Mục đích chính
 * là giữ lại chi tiêu của một kỳ để so sánh/tối ưu sau này, kể cả khi giao dịch
 * gốc thay đổi. User có thể sửa số rồi lưu đè.
 *
 * `source_report_id` / `source_period_key` chỉ để hiển thị nguồn gốc (không FK:
 * xoá báo cáo không được xoá bộ chi tiêu đã lưu).
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    public function up(): void
    {
        Schema::connection($this->connection)->create('credit_card_spending_profiles', function (Blueprint $table) {
            $table->id();

            $table->unsignedBigInteger('user_id')
                ->comment('users.id ở hoantienaff.users — logical reference, KHÔNG FK cross-database');

            $table->string('name', 150);
            $table->json('amounts')->comment('{category_id: số tiền VND nguyên}');
            $table->unsignedBigInteger('source_report_id')->nullable();
            $table->string('source_period_key', 20)->nullable();

            $table->timestamps();

            $table->index(['user_id', 'id'], 'credit_card_spending_profiles_user_index');
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('credit_card_spending_profiles');
    }
};
