<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Thông tin thẻ hiển thị cho user khi tìm thẻ (20/11/2026):
 *
 *   - `availability_note` — tình trạng phát hành khi thẻ KHÔNG còn mở mới / không còn trên
 *     trang chủ ngân hàng (vd "VPBank dừng phát hành mới từ 07/01/2026"). NULL = bình thường.
 *   - `info_source_url` — link nguồn chính thức của thông số (biểu phí, trang sản phẩm).
 *   - `info_checked_at` — ngày tra cứu/xác minh thông số gần nhất.
 *
 * Thêm cho hồ sơ MCC (giá trị chung) và bảng thông số riêng từng mẫu (ghi đè theo hạng),
 * cùng quy ước với 2026_11_19_000005/000008. CHỈ THÊM cột nullable ⇒ code cũ không ảnh hưởng.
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
                $table->string('availability_note', 500)->nullable()->after('card_to_card_issuance');
                $table->string('info_source_url', 500)->nullable()->after('availability_note');
                $table->date('info_checked_at')->nullable()->after('info_source_url');
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $tableName) {
            Schema::connection($this->connection)->table($tableName, function (Blueprint $table): void {
                $table->dropColumn(['availability_note', 'info_source_url', 'info_checked_at']);
            });
        }
    }
};
