<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Chu kỳ tính hoàn tiền" của chính sách hệ thống — CHỈ admin đổi:
 *   - `statement`       theo kỳ sao kê của thẻ (mặc định, hành vi cũ).
 *   - `calendar_month`  theo tháng dương lịch (01 → cuối tháng).
 *
 * Chỉ ảnh hưởng SỐ HIỂN THỊ (Cashback dự kiến, quota, chi tiêu tháng này, gợi ý thẻ);
 * snapshot cashback do engine ghi theo kỳ sao kê KHÔNG đổi.
 *
 * Bật sẵn cho 4 mẫu có thể lệ/điều khoản ghi rõ "tháng dương lịch" (HSBC Live+, HSBC
 * Cash Back, OCB iGen, OCB Lifestyle). Cột additive, mặc định `statement` ⇒ mọi thẻ khác
 * giữ nguyên. Rollback: bỏ cột.
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    private const CALENDAR_MONTH_SLUGS = [
        'hsbc-live-plus',
        'hsbc-cash-back',
        'ocb-igen-mastercard-platinum',
        'ocb-mastercard-lifestyle',
    ];

    public function up(): void
    {
        $schema = Schema::connection($this->connection);

        if (! $schema->hasColumn('credit_card_policy_templates', 'cashback_cycle')) {
            $schema->table('credit_card_policy_templates', function (Blueprint $table): void {
                $table->string('cashback_cycle', 20)->default('statement')->after('option_hint');
            });
        }

        DB::connection($this->connection)->table('credit_card_policy_templates')
            ->where('scope', 'system')
            ->whereIn('slug', self::CALENDAR_MONTH_SLUGS)
            ->update(['cashback_cycle' => 'calendar_month']);
    }

    public function down(): void
    {
        Schema::connection($this->connection)->table('credit_card_policy_templates', function (Blueprint $table): void {
            $table->dropColumn('cashback_cycle');
        });
    }
};
