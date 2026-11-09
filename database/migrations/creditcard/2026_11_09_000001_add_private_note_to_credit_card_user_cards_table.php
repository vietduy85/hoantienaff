<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ghi chú tự do của người dùng cho MỘT THẺ (không theo kỳ): số tài khoản thanh toán,
 * số thẻ, mật khẩu mở file sao kê…
 *
 * Vì có thể chứa thông tin nhạy cảm nên model lưu bản MÃ HOÁ (cast `encrypted`) —
 * cột là TEXT vì bản mã dài hơn nhiều so với văn bản gốc (giới hạn 500 ký tự đặt ở
 * request, trên văn bản gốc). NULL = chưa có ghi chú.
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    public function up(): void
    {
        Schema::connection($this->connection)->table('credit_card_user_cards', function (Blueprint $table): void {
            $table->text('private_note')->nullable()->comment('Ghi chú riêng của người dùng cho thẻ (mã hoá) — NULL = không có');
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->table('credit_card_user_cards', function (Blueprint $table): void {
            $table->dropColumn('private_note');
        });
    }
};
