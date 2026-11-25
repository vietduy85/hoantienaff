<?php

use App\Models\CreditCard\PolicyTemplate;
use App\Services\CreditCard\PolicyMccCategoryMapBuilder;
use App\Services\CreditCard\PolicyMccProfileService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Hồ sơ cho mẫu OCB Liobank Mastercard/Visa (thêm 23/11/2026).
 * (Template + chính sách tạo bởi CreditCardSeeder::seedResearchedTemplates — chạy seeder trước.)
 *
 * Có GUARD (mẫu chưa có ⇒ bỏ qua; ô đã có dữ liệu ⇒ giữ nguyên):
 *   1. Hồ sơ MCC (4 nhóm đang cấu hình của tháng 11/2026 + loại trừ). Chỉ tạo khi mẫu CHƯA có hồ sơ.
 *   2. Thông số: phí ngoại tệ 2,99%, mở online (ngân hàng số), ghi chú phí — chỉ điền ô trống.
 *   3. Tính theo tháng dương lịch (`cashback_cycle = calendar_month`).
 *   4. "Lưu ý hồ sơ" (`profile_todo`).
 *   5. Ánh xạ tay: MCC mặc định "Di chuyển" nhưng KHÔNG thuộc nhóm Taxi (chỉ 4121) ⇒ Chi tiêu khác.
 *   6. Sinh bảng ánh xạ MCC (giữ dòng admin).
 *
 * down() không xoá dữ liệu (khôi phục bằng `credit-card:backup` nếu cần).
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    private const SLUG = 'ocb-liobank';

    private const CAP = 'Dùng chung trần 500.000đ/tháng dương lịch.';

    /** @return array<string, mixed> */
    private function profile(): array
    {
        return [
            'name' => 'OCB Liobank Mastercard/Visa - Danh mục hoàn tiền (MCC)',
            'note' => 'Nguồn: Liobank by OCB — "Thể lệ chương trình khuyến mại Hoàn tiền linh hoạt khi chi tiêu qua thẻ Liobank Mastercard/Visa" (01/01/2026–31/12/2026, liobank.vn/vn/legal), trang liobank.vn/cashback "Danh mục hoàn tiền cho Tháng 11" và Biểu phí Liobank KHCN hiệu lực 15/10/2026 (tra 23/11/2026). Thẻ đa năng (ghi nợ + hạn mức tín dụng). Mỗi tháng dương lịch đăng ký đủ 2 nhóm trên app (mục Hoàn tiền); hoàn tính từ lúc đăng ký đến hết tháng, không đổi/huỷ trong tháng. Tỷ lệ 0,5–10% từng nhóm do OCB cập nhật ngày 01 hằng tháng (tối đa 6 nhóm/tháng). Tiền hoàn vào Tài khoản Tích lũy Cashback, tối đa 500.000đ/tháng; rút về thẻ khi từ 100.000đ. Nhóm khác trong thể lệ (chưa mở tháng 11/2026): Du lịch/vé máy bay, Làm đẹp & y tế, Giải trí & thể thao, Dịch vụ xe & trạm xăng, Thời trang, Vật nuôi (0742, 5995), Sách báo, Hoa (5992, 5193), Thiết bị gia dụng, Trạm xăng, Thức ăn nhanh (5814), Nạp tiền điện thoại (4812), Metro HCMC, Mua sắm trực tuyến (Lazada, Tiki, Shopee, MCC 7399, TikTok Shop).',
            'foreign_fee_percent' => '2.99',
            'online_application' => true,
            'annual_fee_note' => 'Biểu phí Liobank KHCN (hiệu lực 15/10/2026): phát hành, thường niên, giao thẻ vật lý đều miễn phí; phí xử lý giao dịch ngoại tệ 2,99%; giao dịch VNĐ tại đại lý nước ngoài 1%; rút tiền mặt từ hạn mức tín dụng 4%; chậm thanh toán 200.000đ (02 lần liên tiếp trở lên 400.000đ)/kỳ; lãi suất 45–59%/năm; tài khoản không hoạt động 90 ngày: 11.000đ/tháng.',
            'included' => [
                ['category_name' => 'Nhà hàng & cafe (dịch vụ ăn uống và nhà hàng)', 'description' => 'Tháng 11/2026: hoàn 1% (khi đăng ký nhóm này).', 'note' => self::CAP, 'codes' => ['5811', '5812', '5813', '5814']],
                ['category_name' => 'Siêu thị và tạp hoá', 'description' => 'Cửa hàng tạp hoá tiện lợi và siêu thị (Winmart, Go!, Coopmart, Circle K…). Tháng 11/2026: hoàn 1% (khi đăng ký nhóm này).', 'note' => self::CAP, 'codes' => ['5297', '5298', '5300', '5311', '5331', '5399', '5411', '5412', '5422', '5441', '5451', '5462', '5499', '5715', '5921']],
                ['category_name' => 'Taxi (truyền thống và công nghệ)', 'description' => 'Grab, Gojek, Be, Xanh SM, Mai Linh, Vinasun. Tháng 11/2026: hoàn 1% (khi đăng ký nhóm này).', 'note' => self::CAP, 'codes' => ['4121']],
                ['category_name' => 'Rạp chiếu phim', 'description' => 'CGV, Lotte, Galaxy, MegaGS. Tháng 11/2026: hoàn 3% (khi đăng ký nhóm này).', 'note' => self::CAP, 'codes' => ['7829', '7832', '7841']],
            ],
            'excluded' => [
                ['category_name' => 'Loại hình giao dịch không hoàn tiền', 'description' => 'Giao dịch ngoài 2 nhóm đã đăng ký trong tháng; giao dịch huỷ/hoàn trả; giao dịch giả mạo, khống, có tính chất đại lý hoặc trục lợi; giao dịch đang tra soát/khiếu nại; giao dịch không phục vụ tiêu dùng cá nhân của chủ thẻ.', 'codes' => []],
            ],
        ];
    }

    private const TODO = "- Tỷ lệ từng nhóm đổi ngày 01 hằng tháng: mẫu đang theo danh mục THÁNG 11/2026 (liobank.vn/cashback) ⇒ cập nhật mẫu mỗi tháng.\n- Nhóm Động vật (3%), Hoa (5%), Nạp data (5%) của tháng 11/2026 chưa có danh mục hệ thống ⇒ chưa có trong danh mục tự chọn.\n- Hoàn chỉ tính từ thời điểm đăng ký trong tháng: không mô phỏng (mẫu tính cả tháng).\n- Phòng chờ sân bay, mở thẻ sang ngang, khuyến mãi mở thẻ: chưa tìm thấy trên trang chính thức.\n- Chưa chọn danh mục \"Tính hạn mức chi tiêu còn lại\" (quota) cho chính sách.";

    public function up(): void
    {
        $template = PolicyTemplate::query()->system()->where('slug', self::SLUG)->first();
        if ($template === null) {
            return;
        }

        $db = DB::connection($this->connection);
        $profile = $this->profile();

        $this->seedProfile((int) $template->id, $profile);
        $this->fillProfileSpecs((int) $template->id, $profile);

        $db->table('credit_card_policy_templates')->where('id', $template->id)
            ->where(fn ($q) => $q->whereNull('cashback_cycle')->orWhere('cashback_cycle', 'statement'))
            ->update(['cashback_cycle' => 'calendar_month', 'updated_at' => now()]);

        if (Schema::connection($this->connection)->hasColumn('credit_card_policy_templates', 'profile_todo')) {
            $db->table('credit_card_policy_templates')->where('id', $template->id)
                ->where(fn ($q) => $q->whereNull('profile_todo')->orWhere('profile_todo', ''))
                ->update(['profile_todo' => self::TODO, 'updated_at' => now()]);
        }

        $this->mapNonTaxiTransport((int) $template->id);

        app(PolicyMccCategoryMapBuilder::class)->build($template->refresh(), true);
    }

    /** @param  array<string, mixed>  $profile */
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
        $existing = $db->table('credit_card_mcc_codes')->whereIn('mcc', array_unique($codes))->pluck('mcc')
            ->map(fn ($mcc): string => (string) $mcc)->all();
        $missing = array_values(array_diff(array_unique($codes), $existing));
        $note = $profile['note'].($missing === [] ? '' : ' Mã MCC tài liệu có nêu nhưng CHƯA có trong MCC master (chưa ghi vào hồ sơ): '.implode(', ', $missing).'.');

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
            'annual_fee_primary' => null,
            'annual_spend_for_annual_fee_waiver' => null,
            'included' => array_map($normalize, $profile['included']),
            'excluded' => array_map($normalize, $profile['excluded']),
        ], [], null);
    }

    /** @param  array<string, mixed>  $profile */
    private function fillProfileSpecs(int $templateId, array $profile): void
    {
        $db = DB::connection($this->connection);
        $rows = $db->table('credit_card_policy_mcc_profiles')->where('policy_template_id', $templateId)->get();
        if ($rows->count() !== 1) {
            return;
        }

        $row = $rows->first();
        $changes = [];
        foreach (['foreign_fee_percent', 'online_application', 'annual_fee_note'] as $column) {
            if (array_key_exists($column, $profile) && property_exists($row, $column) && $row->{$column} === null) {
                $changes[$column] = $profile[$column];
            }
        }
        if ($changes !== []) {
            $db->table('credit_card_policy_mcc_profiles')->where('id', $row->id)->update($changes + ['updated_at' => now()]);
        }
    }

    /**
     * MCC có danh mục mặc định "Di chuyển" nhưng không phải taxi (4121) ⇒ Chi tiêu khác cho mẫu này,
     * để chọn nhóm Taxi không hoàn nhầm xe buýt, tàu, thuê xe…
     */
    private function mapNonTaxiTransport(int $templateId): void
    {
        $db = DB::connection($this->connection);
        $cat = $db->table('credit_card_categories')->where('scope', 'system')
            ->whereIn('slug', ['goi-xe-di-chuyen', 'chi-tieu-khac'])->pluck('id', 'slug');
        if (! isset($cat['goi-xe-di-chuyen'], $cat['chi-tieu-khac'])) {
            return;
        }

        $codes = $db->table('credit_card_mcc_codes')->where('default_category_id', $cat['goi-xe-di-chuyen'])
            ->where('mcc', '!=', '4121')->pluck('mcc');

        foreach ($codes as $mcc) {
            $exists = $db->table('credit_card_policy_mcc_category_maps')
                ->where('policy_template_id', $templateId)->where('mcc', $mcc)->where('source', 'admin')->exists();
            if (! $exists) {
                $db->table('credit_card_policy_mcc_category_maps')->insert([
                    'policy_template_id' => $templateId,
                    'mcc' => $mcc,
                    'category_id' => $cat['chi-tieu-khac'],
                    'is_primary' => true,
                    'source' => 'admin',
                    'policy_mcc_row_id' => null,
                    'note' => 'Liobank: nhóm Taxi chỉ gồm MCC 4121; mã di chuyển khác không thuộc nhóm nào đang mở.',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        $templateId = DB::connection($this->connection)->table('credit_card_policy_templates')
            ->where('scope', 'system')->where('slug', self::SLUG)->value('id');
        if ($templateId !== null) {
            DB::connection($this->connection)->table('credit_card_policy_mcc_category_maps')
                ->where('policy_template_id', $templateId)->where('source', 'admin')->delete();
        }
    }
};
