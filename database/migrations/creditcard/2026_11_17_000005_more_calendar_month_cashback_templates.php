<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Thêm các chính sách hệ thống tính hoàn tiền theo THÁNG DƯƠNG LỊCH (17/11/2026, theo
 * danh sách admin cung cấp): BIDV Visa Cashback 360, BIDV Cashback Online Visa,
 * Techcombank Visa Signature (gồm hạng Priority), OCB JCB Platinum, VietinBank Visa
 * Platinum Cashback. (HSBC Cash Back/Live+, OCB iGen/Lifestyle đã bật ở 000001.)
 *
 * Chỉ đổi SỐ HIỂN THỊ (Cashback dự kiến, quota, gợi ý thẻ); snapshot cashback do
 * engine ghi theo kỳ sao kê KHÔNG đổi. Rollback: đặt lại `statement` cho các slug này.
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    private const SLUGS = [
        'bidv-visa-cashback-360',
        'bidv-cashback-online-visa',
        'techcombank-visa-signature',
        'ocb-jcb-platinum',
        'vietinbank-visa-platinum-cashback',
    ];

    public function up(): void
    {
        DB::connection($this->connection)->table('credit_card_policy_templates')
            ->where('scope', 'system')
            ->whereIn('slug', self::SLUGS)
            ->update(['cashback_cycle' => 'calendar_month']);
    }

    public function down(): void
    {
        DB::connection($this->connection)->table('credit_card_policy_templates')
            ->where('scope', 'system')
            ->whereIn('slug', self::SLUGS)
            ->update(['cashback_cycle' => 'statement']);
    }
};
