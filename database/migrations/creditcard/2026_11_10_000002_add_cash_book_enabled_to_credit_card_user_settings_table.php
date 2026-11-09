<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Công tắc bật "Sổ thu chi" theo từng người dùng. Mặc định TẮT: người không dùng sẽ không
 * thấy tab mới. Cột có default nên dòng thiết lập cũ tự là "tắt", không cần cập nhật dữ liệu.
 *
 * Rollback = bỏ cột (mất lựa chọn bật/tắt; dữ liệu sổ thu chi vẫn còn nguyên).
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    public function up(): void
    {
        Schema::connection($this->connection)->table('credit_card_user_settings', function (Blueprint $table) {
            $table->boolean('cash_book_enabled')->default(false)->comment('Bật tab Sổ thu chi');
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->table('credit_card_user_settings', function (Blueprint $table) {
            $table->dropColumn('cash_book_enabled');
        });
    }
};
