<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Xoá thẻ" phía người dùng = ẨN thẻ (soft delete): thẻ biến mất khỏi mọi màn hình
 * của user nhưng giao dịch / sao kê / chính sách vẫn còn để admin khôi phục.
 * Cột nullable, additive — bản cũ của ứng dụng bỏ qua cột này.
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    public function up(): void
    {
        if (Schema::connection($this->connection)->hasColumn('credit_card_user_cards', 'deleted_at')) {
            return;
        }

        Schema::connection($this->connection)->table('credit_card_user_cards', function (Blueprint $table): void {
            $table->softDeletes()->index();
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->table('credit_card_user_cards', function (Blueprint $table): void {
            $table->dropIndex(['deleted_at']);
            $table->dropSoftDeletes();
        });
    }
};
