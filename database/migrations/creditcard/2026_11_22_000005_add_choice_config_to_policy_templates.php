<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cấu hình "danh mục tự chọn" của mẫu (Cake Freedom chọn 2, VPBank Flex chọn 1, FlexCard chọn 1–3…).
 * NULL = mẫu không có lựa chọn. Cột mới, nullable ⇒ code cũ không đọc cột vẫn chạy.
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    public function up(): void
    {
        if (Schema::connection($this->connection)->hasColumn('credit_card_policy_templates', 'choice_config')) {
            return;
        }

        Schema::connection($this->connection)->table('credit_card_policy_templates', function (Blueprint $table): void {
            $table->json('choice_config')->nullable()->after('option_hint');
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->table('credit_card_policy_templates', function (Blueprint $table): void {
            $table->dropColumn('choice_config');
        });
    }
};
