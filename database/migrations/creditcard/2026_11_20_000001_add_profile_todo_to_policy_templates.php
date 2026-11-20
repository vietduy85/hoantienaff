<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Lưu ý hồ sơ" (20/11/2026): ghi chú admin tự sửa cho từng mẫu thẻ — liệt kê thông tin
 * còn thiếu / chưa xác minh để đi tìm và điền sau (trang Quản trị → Lưu ý hồ sơ).
 *
 * Chỉ thêm một cột TEXT nullable ⇒ code cũ không đọc cột vẫn chạy; down() gỡ sạch.
 * Không ảnh hưởng engine cashback.
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    public function up(): void
    {
        if (Schema::connection($this->connection)->hasColumn('credit_card_policy_templates', 'profile_todo')) {
            return;
        }

        Schema::connection($this->connection)->table('credit_card_policy_templates', function (Blueprint $table): void {
            $table->text('profile_todo')->nullable()->after('option_hint');
        });
    }

    public function down(): void
    {
        if (! Schema::connection($this->connection)->hasColumn('credit_card_policy_templates', 'profile_todo')) {
            return;
        }

        Schema::connection($this->connection)->table('credit_card_policy_templates', function (Blueprint $table): void {
            $table->dropColumn('profile_todo');
        });
    }
};
