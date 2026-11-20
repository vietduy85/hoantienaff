<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Nạp dữ liệu phí thường niên do Admin cung cấp ngày 19/11/2026.
 *
 * Quy ước (xem 2026_11_19_000005): cột phí lưu số QUY NĂM; `annual_fee_cycle_months`
 * là chu kỳ thu (Cake 2in1 Premium 300.000đ / 3 kỳ sao kê ⇒ 1.200.000đ/năm, chu kỳ 3).
 * "Miễn phí năm đầu" không tính — lấy phí từ năm thứ hai.
 *
 * AN TOÀN: chỉ ĐIỀN Ô TRỐNG (không ghi đè số admin đã nhập), khớp theo slug mẫu;
 * mẫu/hồ sơ không tồn tại thì bỏ qua. Chạy lại không đổi gì (idempotent).
 * down() không xoá dữ liệu (đã có backup credit-card:backup trước khi chạy).
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    /**
     * Hồ sơ MCC thuộc riêng một mẫu: slug mẫu sở hữu ⇒ giá trị chung của hồ sơ.
     *
     * @var array<string, array{fee:int, waiver?:int|null, cycle?:int, note?:string}>
     */
    private const PROFILE_FEES = [
        'shinhan-visa-hi-point-chuan' => ['fee' => 350_000],
        'shinhan-visa-hi-point-vang' => ['fee' => 550_000],
        'shinhan-visa-hi-point-bach-kim' => ['fee' => 1_100_000],
        'cake-2in1-premium' => ['fee' => 1_200_000, 'cycle' => 3, 'note' => 'Thu 300.000đ mỗi 3 kỳ sao kê.'],
        'vpbank-super-shopee-platinum-visa' => ['fee' => 499_000, 'waiver' => 100_000_000, 'note' => 'Miễn phí năm tiếp theo nếu chi tiêu 100 triệu/năm.'],
        'tpb-evo' => ['fee' => 495_000, 'waiver' => 100_000_000, 'note' => 'Theo hạng EVO Gold. Miễn năm đầu; năm sau hoàn phí nếu chi tiêu 100 triệu/năm.'],
        'acb-visa-signature' => ['fee' => 1_900_000, 'waiver' => 150_000_000, 'note' => 'Miễn năm đầu nếu chi 8 triệu trong 30 ngày; năm sau miễn khi chi tiêu 150 triệu/năm.'],
        'sacombank-tiki-platinum' => ['fee' => 999_000, 'note' => 'Hoàn 100% phí năm đầu nếu đủ điều kiện; năm sau chỉ hoàn 20% phí khi chi tiêu 12 triệu/năm (không miễn toàn bộ).'],
        'mb-jcb-classic-gold' => ['fee' => 199_000, 'waiver' => 20_000_000, 'note' => 'Miễn năm đầu; miễn năm tiếp theo khi tổng chi tiêu năm liền trước từ 20 triệu.'],
        'mb-jcb-platinum' => ['fee' => 399_000, 'waiver' => 50_000_000, 'note' => 'Miễn năm đầu; miễn năm tiếp theo khi tổng chi tiêu năm liền trước từ 50 triệu.'],
        'mb-ultimate-jcb' => ['fee' => 800_000, 'waiver' => 100_000_000, 'note' => 'Miễn năm đầu; miễn năm tiếp theo khi tổng chi tiêu năm liền trước từ 100 triệu.'],
    ];

    /**
     * Hồ sơ dùng chung nhiều hạng: slug mẫu sở hữu hồ sơ ⇒ [slug hạng ⇒ phí riêng].
     *
     * @var array<string, array<string, array{fee:int, cycle?:int, note?:string}>>
     */
    private const TEMPLATE_FEES = [
        'vib-one-card-visa-gold' => [
            'vib-one-card-visa-gold' => ['fee' => 999_000],
            'vib-one-card-visa-platinum' => ['fee' => 1_999_000],
            'vib-one-card-visa-signature' => ['fee' => 2_999_000],
        ],
        'vib-max-card-visa-starter' => [
            'vib-max-card-visa-plus' => ['fee' => 1_200_000, 'cycle' => 3, 'note' => 'Phí gói hội viên 300.000đ mỗi 3 kỳ sao kê; phí thường niên chính (nếu có) chưa xác minh.'],
            'vib-max-card-visa-pro' => ['fee' => 2_000_000, 'cycle' => 3, 'note' => 'Phí gói hội viên 500.000đ mỗi 3 kỳ sao kê; phí thường niên chính (nếu có) chưa xác minh.'],
            'vib-max-card-visa-elite' => ['fee' => 4_000_000, 'cycle' => 3, 'note' => 'Phí gói hội viên 1.000.000đ mỗi 3 kỳ sao kê; phí thường niên chính (nếu có) chưa xác minh.'],
        ],
    ];

    public function up(): void
    {
        $db = DB::connection($this->connection);

        $slugs = array_merge(
            array_keys(self::PROFILE_FEES),
            array_keys(self::TEMPLATE_FEES),
            ...array_map('array_keys', array_values(self::TEMPLATE_FEES)),
        );
        $templateIds = $db->table('credit_card_policy_templates')
            ->where('scope', 'system')
            ->whereIn('slug', array_unique($slugs))
            ->pluck('id', 'slug');

        $db->transaction(function () use ($db, $templateIds): void {
            foreach (self::PROFILE_FEES as $slug => $data) {
                $profile = $this->ownedProfile($db, $templateIds[$slug] ?? null);

                if ($profile === null) {
                    continue;
                }

                $changes = [];

                if ($profile->annual_fee_primary === null) {
                    $changes['annual_fee_primary'] = $data['fee'];
                    // Chu kỳ chỉ đổi cùng lúc điền phí (phí cũ do admin nhập giữ chu kỳ của nó).
                    $changes['annual_fee_cycle_months'] = $data['cycle'] ?? 12;
                }

                if ($profile->annual_spend_for_annual_fee_waiver === null && isset($data['waiver'])) {
                    $changes['annual_spend_for_annual_fee_waiver'] = $data['waiver'];
                }

                if ($profile->annual_fee_note === null && isset($data['note'])) {
                    $changes['annual_fee_note'] = $data['note'];
                }

                if ($changes !== []) {
                    $db->table('credit_card_policy_mcc_profiles')->where('id', $profile->id)
                        ->update($changes + ['updated_at' => now()]);
                }
            }

            foreach (self::TEMPLATE_FEES as $ownerSlug => $members) {
                $profile = $this->ownedProfile($db, $templateIds[$ownerSlug] ?? null);

                if ($profile === null) {
                    continue;
                }

                foreach ($members as $slug => $data) {
                    $templateId = $templateIds[$slug] ?? null;

                    if ($templateId === null) {
                        continue;
                    }

                    $row = $db->table('credit_card_policy_mcc_profile_template_fees')
                        ->where('policy_mcc_profile_id', $profile->id)
                        ->where('policy_template_id', $templateId)
                        ->first();

                    if ($row === null) {
                        $db->table('credit_card_policy_mcc_profile_template_fees')->insert([
                            'policy_mcc_profile_id' => $profile->id,
                            'policy_template_id' => $templateId,
                            'annual_fee' => $data['fee'],
                            'annual_fee_cycle_months' => $data['cycle'] ?? 12,
                            'annual_fee_note' => $data['note'] ?? null,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);

                        continue;
                    }

                    if ($row->annual_fee === null) {
                        $db->table('credit_card_policy_mcc_profile_template_fees')->where('id', $row->id)->update([
                            'annual_fee' => $data['fee'],
                            'annual_fee_cycle_months' => $data['cycle'] ?? 12,
                            'annual_fee_note' => $row->annual_fee_note ?? ($data['note'] ?? null),
                            'updated_at' => now(),
                        ]);
                    }
                }
            }
        });
    }

    public function down(): void
    {
        // Dữ liệu tham khảo — không tự xoá; khôi phục bằng backup nếu cần.
    }

    private function ownedProfile($db, ?int $templateId): ?object
    {
        if ($templateId === null) {
            return null;
        }

        // Một mẫu có thể sở hữu nhiều hồ sơ: chỉ nạp khi DUY NHẤT (tránh ghi nhầm hồ sơ).
        $profiles = $db->table('credit_card_policy_mcc_profiles')->where('policy_template_id', $templateId)->get();

        return $profiles->count() === 1 ? $profiles->first() : null;
    }
};
