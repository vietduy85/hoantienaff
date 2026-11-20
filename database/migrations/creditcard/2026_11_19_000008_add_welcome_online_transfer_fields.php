<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Quyền lợi phục vụ tab "Tìm thẻ theo quyền lợi" (19/11/2026):
 *
 *   - `welcome_offer` / `welcome_offer_until` — chương trình khuyến mãi mở thẻ (mô tả
 *     ngắn + ngày kết thúc; NULL ngày = chưa rõ hạn).
 *   - `online_application` — mở thẻ online được (true/false; NULL = chưa rõ).
 *   - `card_to_card_issuance` — mở thẻ "sang ngang" (xét duyệt dựa trên thẻ tín dụng
 *     đang có ở ngân hàng khác; true/false; NULL = chưa rõ).
 *
 * Thêm cho hồ sơ MCC (giá trị chung) và bảng phí riêng từng mẫu (ghi đè theo hạng),
 * cùng quy ước với 2026_11_19_000005. CHỈ THÊM cột nullable ⇒ code cũ không ảnh hưởng.
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    private const TABLES = [
        'credit_card_policy_mcc_profiles',
        'credit_card_policy_mcc_profile_template_fees',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $tableName) {
            Schema::connection($this->connection)->table($tableName, function (Blueprint $table): void {
                $table->string('welcome_offer', 500)->nullable()->after('annual_fee_note');
                $table->date('welcome_offer_until')->nullable()->after('welcome_offer');
                $table->boolean('online_application')->nullable()->after('welcome_offer_until');
                $table->boolean('card_to_card_issuance')->nullable()->after('online_application');
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $tableName) {
            Schema::connection($this->connection)->table($tableName, function (Blueprint $table): void {
                $table->dropColumn(['welcome_offer', 'welcome_offer_until', 'online_application', 'card_to_card_issuance']);
            });
        }
    }
};
