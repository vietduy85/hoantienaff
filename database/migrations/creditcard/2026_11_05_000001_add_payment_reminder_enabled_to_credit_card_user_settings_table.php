<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Công tắc "Nhắc thanh toán" ở màn Sao kê.
 *
 * Cờ này CHỈ tắt nhắc TRƯỚC HẠN (cửa sổ "còn N ngày"). Cảnh báo "đến hạn hôm nay"
 * và "quá hạn" vẫn luôn hiện — người dùng không thể vô tình tắt cảnh báo nợ quá hạn.
 * Số ngày nhắc vẫn được giữ nguyên khi tắt, bật lại là dùng tiếp.
 *
 * Mặc định `true`: dòng thiết lập cũ giữ đúng hành vi trước khi có cột này.
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    public function up(): void
    {
        $schema = Schema::connection($this->connection);

        if (! $schema->hasColumn('credit_card_user_settings', 'payment_reminder_enabled')) {
            $schema->table('credit_card_user_settings', function (Blueprint $table) {
                $table->boolean('payment_reminder_enabled')
                    ->default(true)
                    ->comment('Bật nhắc trước hạn thanh toán; tắt không ảnh hưởng cảnh báo đến hạn/quá hạn');
            });
        }
    }

    public function down(): void
    {
        $schema = Schema::connection($this->connection);

        if ($schema->hasColumn('credit_card_user_settings', 'payment_reminder_enabled')) {
            $schema->table('credit_card_user_settings', function (Blueprint $table) {
                $table->dropColumn('payment_reminder_enabled');
            });
        }
    }
};
