<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Số tiền THANH TOÁN TỐI THIỂU in trên bảng sao kê của ngân hàng.
 *
 * NULL = người dùng chưa nhập. Không tự suy ra (ví dụ 5% dư nợ): tỷ lệ và cách
 * cộng phí/lãi khác nhau theo từng ngân hàng, nên một con số tự tính sẽ là số
 * bịa. Tổng quan in "—" khi chưa có.
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    public function up(): void
    {
        Schema::connection($this->connection)->table('credit_card_statements', function (Blueprint $table): void {
            $table->decimal('minimum_payment', 18, 2)
                ->nullable()
                ->after('closing_balance')
                ->comment('Thanh toán tối thiểu theo sao kê ngân hàng (VNĐ) — NULL = chưa nhập');
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->table('credit_card_statements', function (Blueprint $table): void {
            $table->dropColumn('minimum_payment');
        });
    }
};
