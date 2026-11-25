<?php

use App\Services\CreditCard\PolicyMccProfileService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Hồ sơ cho mẫu "LPBank Ultimate JCB – Trải nghiệm tinh hoa" (gói 2, thêm 21/11/2026).
 * (Thứ tự: migration 2026_11_21_000001 tạo combo → `credit-card:seed-templates
 * lpbank-ultimate-jcb-tinh-hoa` → migration này.)
 *
 * Đều CÓ GUARD (mẫu chưa có ⇒ bỏ qua; ô đã có dữ liệu ⇒ giữ nguyên):
 *   1. Hồ sơ MCC theo "Danh mục mã ngành hoàn tiền (MCC) lĩnh vực nghỉ dưỡng – ẩm thực – spa"
 *      của LPBank + loại trừ theo thể lệ 21/04/2026. Chỉ tạo khi mẫu CHƯA có hồ sơ. Mã khách sạn
 *      chuỗi 3501–3839 chưa có trong MCC master ⇒ ghi vào note, không tự tạo master.
 *   2. Phí thường niên, phí ngoại tệ, phòng chờ, ghi chú phí: CHÉP từ hồ sơ gói 1
 *      (`lpbank-ultimate-jcb`) — cùng một sản phẩm thẻ — chỉ điền ô trống.
 *   3. "Lưu ý hồ sơ" (`profile_todo`) — chỉ điền khi đang trống.
 *
 * down() không xoá dữ liệu (khôi phục bằng `credit-card:backup` nếu cần).
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    private const SLUG = 'lpbank-ultimate-jcb-tinh-hoa';

    private const PACKAGE_1_SLUG = 'lpbank-ultimate-jcb';

    private const CAP_NOTE = 'Gói 2 – Trải nghiệm tinh hoa: hoàn 10% khi tổng chi tiêu kỳ sao kê (thẻ chính + phụ) từ 8.000.000đ; tối đa 800.000đ/kỳ sao kê cho cả 3 lĩnh vực.';

    /**
     * Khách sạn/resort theo danh mục LPBank: 3501–3839 (tài liệu không có 3809, 3817) + 7011.
     *
     * @return list<string>
     */
    private function lodgingCodes(): array
    {
        $codes = array_diff(range(3501, 3839), [3809, 3817]);

        return array_merge(array_map('strval', array_values($codes)), ['7011']);
    }

    /**
     * @return array<string, mixed>
     */
    private function profile(): array
    {
        return [
            'name' => 'LPBank JCB Ultimate - Gói Trải nghiệm tinh hoa 2026',
            'note' => 'Nguồn: LPBank — "Điều khoản và thể lệ chương trình hoàn tiền theo tính năng thẻ tín dụng quốc tế LPBank JCB Ultimate" (hiệu lực từ 21/04/2026 đến khi có thông báo điều chỉnh/thay thế) và "Danh mục mã ngành hoàn tiền (MCC) lĩnh vực nghỉ dưỡng – ẩm thực – spa, Gói 2 – Trải nghiệm tinh hoa" (lpbank.com.vn, tra 21/11/2026). Chủ thẻ chọn 1 trong 2 gói khi phát hành thẻ (gói 1 Chăm sóc toàn diện là mẫu riêng). Hoàn 10% ẩm thực, nghỉ dưỡng, spa khi tổng chi tiêu kỳ sao kê từ 8.000.000đ; tối đa 800.000đ/khách hàng/kỳ sao kê, xét theo chủ thẻ chính (doanh số gồm thẻ chính và thẻ phụ). Kỳ xét: theo kỳ sao kê, từ ngày 21 tháng trước đến hết ngày 20 tháng hiện tại. Chi thưởng chậm nhất 60 ngày (bản thể lệ trên trang sản phẩm: kể từ ngày chốt sao kê), ghi có vào kỳ sao kê kế tiếp. Không áp dụng mức hoàn tối thiểu. Giao dịch huỷ/hoàn trả bị trừ khỏi doanh số và ghi nợ lại tiền đã hoàn.',
            'included' => [
                ['category_name' => 'Ẩm thực (nhà hàng, quán bar, đồ ăn nhanh)', 'description' => 'Hoàn 10% (gói Trải nghiệm tinh hoa).', 'note' => self::CAP_NOTE, 'codes' => ['5812', '5813', '5814']],
                ['category_name' => 'Nghỉ dưỡng – khách sạn, resort', 'description' => 'Hoàn 10% (gói Trải nghiệm tinh hoa). Gồm khách sạn chuỗi 3501–3839 (theo danh mục LPBank) và khách sạn/nhà nghỉ khác 7011.', 'note' => self::CAP_NOTE, 'codes' => $this->lodgingCodes()],
                ['category_name' => 'Spa (chăm sóc sắc đẹp, sức khoẻ)', 'description' => 'Hoàn 10% (gói Trải nghiệm tinh hoa). Chỉ MCC 7298 (Beauty & Health Spas); tiệm làm tóc, mỹ phẩm… KHÔNG thuộc danh mục.', 'note' => self::CAP_NOTE, 'codes' => ['7298']],
            ],
            'excluded' => [
                ['category_name' => 'Giao dịch thanh toán lãi/phí', 'description' => 'Lãi, phí thường niên, phí chậm thanh toán và các phí LPBank quy định.', 'codes' => ['9311', '7511']],
                ['category_name' => 'Rút tiền mặt', 'description' => 'Rút tiền mặt dưới mọi hình thức.', 'codes' => ['6011', '6010']],
                ['category_name' => 'Dịch vụ chuyển tiền', 'description' => 'Không hoàn tiền.', 'codes' => ['4829', '6051']],
                ['category_name' => 'Giao dịch quảng cáo', 'description' => 'Không hoàn tiền.', 'codes' => ['7311']],
                ['category_name' => 'Kinh doanh chứng khoán', 'description' => 'Không hoàn tiền.', 'codes' => ['6211']],
                ['category_name' => 'Giao dịch cá độ, casino, game', 'description' => 'Không hoàn tiền.', 'codes' => ['7995']],
                ['category_name' => 'Giao dịch tiền ảo', 'description' => 'Không hoàn tiền.', 'codes' => ['6050', '6051']],
                ['category_name' => 'Loại hình giao dịch không hoàn tiền', 'description' => 'Giao dịch trả góp; nạp tiền ví điện tử (ZaloPay, Momo, Moca, AirPay…); giao dịch trục lợi, nghi ngờ thanh toán khống, vi phạm pháp luật; trường hợp khác theo chính sách LPBank từng thời kỳ.', 'codes' => []],
            ],
        ];
    }

    private const TODO = "- Spa xấp xỉ bằng danh mục \"Chăm sóc sắc đẹp\": giao dịch MCC khác (mỹ phẩm 5977, làm tóc 7230…) nếu user tự chọn Chăm sóc sắc đẹp vẫn được tính 10% (không có cảnh báo vì MCC đó không thuộc hồ sơ).\n- MCC khách sạn chuỗi 3501–3839 chưa có trong bảng mã MCC (xem note hồ sơ).\n- Không cấu hình: loại trừ trả góp và nạp ví điện tử (không theo MCC); trần xét theo chủ thẻ chính gồm doanh số thẻ phụ.\n- Mở thẻ online, mở sang ngang, khuyến mãi mở thẻ hiện hành: chưa tìm thấy trên trang LPBank (chương trình AirPods 4 16/07–30/09/2025 đã kết thúc).\n- Phòng chờ: chỉ có lượt theo JCB Premium Service (có thời hạn, theo chi tiêu nước ngoài), không có lượt cố định.\n- Chưa chọn danh mục \"Tính hạn mức chi tiêu còn lại\" (quota) cho chính sách.";

    public function up(): void
    {
        $db = DB::connection($this->connection);
        $templateId = $db->table('credit_card_policy_templates')
            ->where('scope', 'system')->where('slug', self::SLUG)->value('id');

        if ($templateId === null) {
            return;
        }

        $templateId = (int) $templateId;
        $this->seedProfile($templateId, $this->profile());
        $this->copySpecsFromPackage1($templateId);
        $this->fillTemplateText($templateId, 'profile_todo', self::TODO);
    }

    /**
     * @param  array<string, mixed>  $profile
     */
    private function seedProfile(int $templateId, array $profile): void
    {
        $db = DB::connection($this->connection);

        if ($db->table('credit_card_policy_mcc_profiles')->where('policy_template_id', $templateId)->exists()) {
            return;
        }

        $codes = [];
        foreach (['included', 'excluded'] as $type) {
            foreach ($profile[$type] as $row) {
                array_push($codes, ...$row['codes']);
            }
        }
        $codes = array_values(array_unique($codes));

        $existing = $db->table('credit_card_mcc_codes')->whereIn('mcc', $codes)->pluck('mcc')
            ->map(fn ($mcc): string => (string) $mcc)->all();
        $missing = array_values(array_diff($codes, $existing));
        $note = $profile['note'];

        if ($missing !== []) {
            $note .= ' Mã MCC tài liệu có nêu nhưng CHƯA có trong MCC master (chưa ghi vào hồ sơ): '.$this->compactRanges($missing).'.';
        }

        $normalize = fn (array $row): array => [
            'category_name' => $row['category_name'],
            'description' => $row['description'] ?? null,
            'note' => $row['note'] ?? null,
            'codes' => array_values(array_intersect($row['codes'], $existing)),
        ];

        app(PolicyMccProfileService::class)->create([
            'policy_template_id' => $templateId,
            'name' => $profile['name'],
            'note' => $note,
            'included' => array_map($normalize, $profile['included']),
            'excluded' => array_map($normalize, $profile['excluded']),
        ], [], null);
    }

    /**
     * Cùng một sản phẩm thẻ ⇒ phí/phòng chờ giống gói 1. Chỉ chép ô gói 1 CÓ giá trị vào ô
     * gói 2 đang TRỐNG; hồ sơ phải là hồ sơ duy nhất của mỗi mẫu.
     */
    private function copySpecsFromPackage1(int $templateId): void
    {
        $db = DB::connection($this->connection);
        $package1Id = $db->table('credit_card_policy_templates')
            ->where('scope', 'system')->where('slug', self::PACKAGE_1_SLUG)->value('id');

        if ($package1Id === null) {
            return;
        }

        $sources = $db->table('credit_card_policy_mcc_profiles')->where('policy_template_id', $package1Id)->get();
        $targets = $db->table('credit_card_policy_mcc_profiles')->where('policy_template_id', $templateId)->get();

        if ($sources->count() !== 1 || $targets->count() !== 1) {
            return;
        }

        $source = $sources->first();
        $target = $targets->first();
        $changes = [];

        foreach (['annual_fee_primary', 'annual_fee_supplementary', 'annual_spend_for_annual_fee_waiver', 'annual_fee_cycle_months', 'foreign_fee_percent', 'lounge_visits_per_year', 'annual_fee_note'] as $column) {
            if (property_exists($source, $column) && property_exists($target, $column)
                && $source->{$column} !== null && $target->{$column} === null) {
                $changes[$column] = $source->{$column};
            }
        }

        if ($changes !== []) {
            $db->table('credit_card_policy_mcc_profiles')->where('id', $target->id)->update($changes + ['updated_at' => now()]);
        }
    }

    private function fillTemplateText(int $templateId, string $column, string $text): void
    {
        if (! Schema::connection($this->connection)->hasColumn('credit_card_policy_templates', $column)) {
            return;
        }

        DB::connection($this->connection)->table('credit_card_policy_templates')
            ->where('id', $templateId)
            ->where(fn ($q) => $q->whereNull($column)->orWhere($column, ''))
            ->update([$column => $text, 'updated_at' => now()]);
    }

    /**
     * "3501, 3502, …, 3839" ⇒ "3501–3839".
     *
     * @param  array<int, string>  $codes
     */
    private function compactRanges(array $codes): string
    {
        $numbers = array_map('intval', $codes);
        sort($numbers);
        $parts = [];
        $start = $prev = null;

        foreach ($numbers as $n) {
            if ($start === null) {
                $start = $prev = $n;

                continue;
            }

            if ($n === $prev + 1) {
                $prev = $n;

                continue;
            }

            $parts[] = $start === $prev ? (string) $start : $start.'–'.$prev;
            $start = $prev = $n;
        }

        if ($start !== null) {
            $parts[] = $start === $prev ? (string) $start : $start.'–'.$prev;
        }

        return implode(', ', $parts);
    }

    public function down(): void
    {
        // Dữ liệu tham khảo — không tự xoá; khôi phục bằng backup nếu cần.
    }
};
