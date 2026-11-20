<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Thông số phí của thẻ (19/11/2026):
 *
 *   - `annual_fee_cycle_months` — CHU KỲ THU PHÍ (12 = năm, 3 = mỗi 3 kỳ sao kê, 1 = tháng).
 *     Cột phí (`annual_fee*`) VẪN là số QUY NĂM (đã ×12/chu kỳ) để mọi màn hình/nhắc phí
 *     cũ giữ đúng nghĩa; số tiền mỗi lần thu = phí năm × chu kỳ / 12 (chỉ hiển thị).
 *   - `foreign_fee_percent` — phí giao dịch ngoại tệ (%).
 *   - `lounge_visits_per_year` — số lượt phòng chờ sân bay miễn phí / năm.
 *   - `annual_fee_note` — ghi chú phí (điều kiện miễn/hoàn, phí gói hội viên…).
 *
 * Hồ sơ MCC: thêm các trường CHUNG (mặc định cho mọi hạng) + bảng
 * `credit_card_policy_mcc_profile_template_fees` ghi RIÊNG từng mẫu thẻ dùng hồ sơ
 * (VIB One Gold/Platinum/Signature…). Ô NULL ở bảng riêng = dùng giá trị chung.
 *
 * Thẻ user: thêm 3 cột cùng nghĩa, điền sẵn theo mẫu khi thêm/sửa, user sửa được.
 *
 * CHỈ THÊM (nullable hoặc có mặc định) ⇒ code cũ không đọc cột vẫn chạy; down() gỡ sạch.
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    public function up(): void
    {
        $schema = Schema::connection($this->connection);

        $schema->table('credit_card_policy_mcc_profiles', function (Blueprint $table): void {
            $table->unsignedTinyInteger('annual_fee_cycle_months')->default(12)->after('annual_spend_for_annual_fee_waiver');
            $table->decimal('foreign_fee_percent', 5, 2)->nullable()->after('annual_fee_cycle_months');
            $table->unsignedSmallInteger('lounge_visits_per_year')->nullable()->after('foreign_fee_percent');
            $table->string('annual_fee_note', 500)->nullable()->after('lounge_visits_per_year');
        });

        $schema->create('credit_card_policy_mcc_profile_template_fees', function (Blueprint $table): void {
            $table->id();
            // Đặt tên khoá ngoại ngắn: tên tự sinh vượt giới hạn 64 ký tự của MySQL.
            $table->foreignId('policy_mcc_profile_id')
                ->constrained('credit_card_policy_mcc_profiles', 'id', 'cc_ptf_profile_fk')
                ->cascadeOnDelete();
            $table->foreignId('policy_template_id')
                ->constrained('credit_card_policy_templates', 'id', 'cc_ptf_template_fk')
                ->cascadeOnDelete();
            $table->decimal('annual_fee', 16, 2)->nullable();
            $table->unsignedTinyInteger('annual_fee_cycle_months')->nullable();
            $table->decimal('annual_spend_for_annual_fee_waiver', 16, 2)->nullable();
            $table->decimal('foreign_fee_percent', 5, 2)->nullable();
            $table->unsignedSmallInteger('lounge_visits_per_year')->nullable();
            $table->string('annual_fee_note', 500)->nullable();
            $table->timestamps();

            $table->unique(['policy_mcc_profile_id', 'policy_template_id'], 'cc_profile_template_fee_unique');
        });

        $schema->table('credit_card_user_cards', function (Blueprint $table): void {
            $table->unsignedTinyInteger('annual_fee_cycle_months')->default(12)->after('annual_fee');
            $table->decimal('foreign_fee_percent', 5, 2)->nullable()->after('annual_fee_waiver_spend');
            $table->unsignedSmallInteger('lounge_visits_per_year')->nullable()->after('foreign_fee_percent');
        });
    }

    public function down(): void
    {
        $schema = Schema::connection($this->connection);

        $schema->table('credit_card_user_cards', function (Blueprint $table): void {
            $table->dropColumn(['annual_fee_cycle_months', 'foreign_fee_percent', 'lounge_visits_per_year']);
        });

        $schema->dropIfExists('credit_card_policy_mcc_profile_template_fees');

        $schema->table('credit_card_policy_mcc_profiles', function (Blueprint $table): void {
            $table->dropColumn(['annual_fee_cycle_months', 'foreign_fee_percent', 'lounge_visits_per_year', 'annual_fee_note']);
        });
    }
};
