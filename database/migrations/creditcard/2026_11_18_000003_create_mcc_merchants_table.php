<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Merchant ↔ MCC (18/11/2026) cho "Tra cứu → Tra cứu MCC": user gõ tên cửa hàng để biết
 * MCC thường gặp. Nhiều-nhiều (một merchant có thể ra nhiều MCC tuỳ POS/cổng thanh toán).
 * Dữ liệu tham khảo (nguồn RCGV), không tham gia tính hoàn tiền. Bảng mới ⇒ rollback = drop.
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    public function up(): void
    {
        if (Schema::connection($this->connection)->hasTable('credit_card_mcc_merchants')) {
            return;
        }

        Schema::connection($this->connection)->create('credit_card_mcc_merchants', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150)->comment('Tên hiển thị, vd "Bách Hóa Xanh"');
            $table->string('name_key', 150)->comment('Tên bỏ dấu, chữ thường — để tìm kiếm');
            $table->char('mcc', 4);
            $table->string('source', 50)->default('rcgv.vn');
            $table->string('source_url', 500)->nullable();
            $table->timestamps();

            $table->unique(['name_key', 'mcc']);
            $table->index('mcc');
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('credit_card_mcc_merchants');
    }
};
