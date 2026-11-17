<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MCC (mã ngành 4 số) của giao dịch — KHÔNG bắt buộc. Có MCC thì engine đối chiếu
 * hồ sơ MCC của chính sách: mã bị loại trừ ⇒ không hoàn; mã ngoài các nhóm ưu đãi
 * định nghĩa theo MCC ⇒ chỉ hưởng mức "còn lại". Không có MCC ⇒ tính như cũ.
 * Cột nullable, additive.
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    public function up(): void
    {
        if (Schema::connection($this->connection)->hasColumn('credit_card_transactions', 'mcc')) {
            return;
        }

        Schema::connection($this->connection)->table('credit_card_transactions', function (Blueprint $table): void {
            $table->string('mcc', 4)->nullable()->after('merchant');
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->table('credit_card_transactions', function (Blueprint $table): void {
            $table->dropColumn('mcc');
        });
    }
};
