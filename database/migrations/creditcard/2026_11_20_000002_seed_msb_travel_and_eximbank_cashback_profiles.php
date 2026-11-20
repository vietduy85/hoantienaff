<?php

use App\Services\CreditCard\PolicyMccProfileService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Hồ sơ cho 2 mẫu thẻ thêm ngày 20/11/2026: MSB Visa Travel, Eximbank Visa Platinum Cash Back.
 * (Template + chính sách tạo bởi CreditCardSeeder::seedResearchedTemplates — chạy seeder trước.)
 *
 * Làm 5 việc, đều CÓ GUARD (template không có ⇒ bỏ qua; ô đã có dữ liệu ⇒ giữ nguyên):
 *   1. Hồ sơ MCC (dòng hoàn tiền + loại trừ). Chỉ tạo khi mẫu CHƯA có hồ sơ. Mã tài liệu nêu
 *      mà MCC master chưa có (3000–3298 hãng bay) ⇒ ghi vào note, không tự tạo master.
 *   2. Thông số sản phẩm trên hồ sơ: phí thường niên, mức miễn phí, phí ngoại tệ, phòng chờ,
 *      mở online/sang ngang — chỉ điền ô trống, chỉ số có nguồn chính thức.
 *   3. Eximbank tính theo tháng dương lịch (`cashback_cycle = calendar_month`).
 *   4. "Lưu ý hồ sơ" (`profile_todo`) — thông tin còn thiếu, chỉ điền khi đang trống.
 *   5. MSB Travel: ánh xạ tay MCC 5812–5814 (ăn uống chỉ được 6% khi ở NƯỚC NGOÀI):
 *      danh mục chính "Chi tiêu khác", kèm "Chi tiêu nước ngoài Offline" ⇒ user chọn nước
 *      ngoài thì giữ, chọn Ẩm thực trong nước thì đổi về Chi tiêu khác (0%).
 *      Dòng `source = admin` nên `credit-card:mcc-map-build --write` không xoá.
 *
 * Bảng ánh xạ còn lại sinh bằng `php artisan credit-card:mcc-map-build --template=<id> --write`.
 * down() không xoá dữ liệu (khôi phục bằng `credit-card:backup` nếu cần).
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    private const MSB_TRAVEL = 'msb-visa-travel';

    private const EXIM_CASHBACK = 'eximbank-visa-platinum-cashback';

    /**
     * @return array<string, array<string, mixed>>
     */
    private function profiles(): array
    {
        return [
            self::MSB_TRAVEL => [
                'name' => 'MSB Visa Travel - Danh mục hoàn tiền (MCC)',
                'note' => 'Nguồn: MSB — "Điều khoản điều kiện hoàn tiền cho chủ thẻ tín dụng MSB Visa Travel" (TnC-hoan-tien-the-Visa-Travel-202604-1.pdf, tài liệu không ghi ngày hiệu lực; tra 20/11/2026) và trang sản phẩm MSB Visa Travel. Hoàn tiền dưới dạng điểm Loyalty (1 điểm = 1đ), tích sau 03 ngày làm việc kể từ ngày sao kê; tối đa 600.000đ/kỳ sao kê (~7,2 triệu/năm). Chỉ đổi được khi tích đủ 600.000 điểm (tự đổi trên MSB mBank → Rewards → Điểm hoàn tiền), tiền về thẻ trong 60 ngày làm việc; điểm hết hạn sau 12 tháng kể từ ngày sao kê của tháng tích lũy. Chỉ hoàn cho chủ thẻ chính (gồm chi tiêu thẻ phụ).',
                'annual_spend_for_annual_fee_waiver' => '150000000',
                'annual_fee_note' => 'Trang sản phẩm MSB: miễn phí năm đầu khi chi tiêu từ 1 triệu trong 30 ngày kể từ kích hoạt; miễn phí năm sau khi tổng chi tiêu năm trước từ 150 triệu. Mức phí thường niên chưa xác minh trên biểu phí chính thức.',
                'online_application' => true,
                'card_to_card_issuance' => true,
                'included' => [
                    ['category_name' => 'Ăn uống ở nước ngoài', 'description' => 'Hoàn 6% nhà hàng, ăn uống TẠI NƯỚC NGOÀI. Ăn uống trong nước không được hoàn.', 'note' => 'Dùng chung trần 600.000đ/kỳ sao kê.', 'codes' => ['5812', '5813', '5814']],
                    ['category_name' => 'Khách sạn', 'description' => 'Hoàn 6%.', 'note' => 'Dùng chung trần 600.000đ/kỳ sao kê.', 'codes' => ['7011']],
                    ['category_name' => 'Hàng không', 'description' => 'Hoàn 6% vé máy bay, hãng hàng không (MCC 4511, 4582 và dải 3000–3298).', 'note' => 'Dùng chung trần 600.000đ/kỳ sao kê.', 'codes' => array_merge(['4511', '4582'], array_map('strval', range(3000, 3298)))],
                    ['category_name' => 'Phương tiện giao thông (Grab, Be, Xanh SM, taxi…)', 'description' => 'Hoàn 6% gọi xe, taxi, tàu, xe khách, phí cầu đường.', 'note' => 'Dùng chung trần 600.000đ/kỳ sao kê.', 'codes' => ['4121', '4131', '4011', '4111', '4112', '4789']],
                    ['category_name' => 'Du lịch – Cửa hàng miễn thuế (Duty Free)', 'description' => 'Hoàn 6%.', 'note' => 'Dùng chung trần 600.000đ/kỳ sao kê.', 'codes' => ['5309']],
                    ['category_name' => 'Du lịch (Traveloka, Agoda, Booking.vn…)', 'description' => 'Hoàn 6% đại lý, nền tảng đặt du lịch.', 'note' => 'Dùng chung trần 600.000đ/kỳ sao kê.', 'codes' => ['4722']],
                ],
                'excluded' => [
                    ['category_name' => 'Loại hình giao dịch không hoàn tiền', 'description' => 'Giao dịch trả góp, rút tiền mặt, giao dịch hoàn/hủy, giao dịch thanh toán khống, gian lận. Chi tiêu ngoài 6 lĩnh vực trên không được hoàn.', 'codes' => []],
                ],
            ],
            self::EXIM_CASHBACK => [
                'name' => 'Eximbank Visa Platinum Cash Back - Danh mục hoàn tiền (MCC)',
                'note' => 'Nguồn: Eximbank — "Điều kiện và điều khoản chương trình hoàn tiền cho chủ thẻ Visa Platinum Cash Back" (có hiệu lực từ 01/07/2025; tra 20/11/2026). Tính theo tháng dương lịch (ngày 1 đến cuối tháng); tối đa 1.000.000đ/tháng, phần vượt không cộng dồn; mức tối thiểu để hoàn tiền 100.000đ/tháng; tiền hoàn ghi có vào ngày làm việc cuối cùng của tháng kế tiếp. Chi tiêu thẻ phụ tính cho thẻ chính. Trả góp chỉ hoàn trên giao dịch gốc. Biểu phí thẻ Eximbank hiệu lực 10/02/2025.',
                'annual_fee_primary' => '1200000',
                'foreign_fee_percent' => '4.00',
                'annual_fee_note' => 'Biểu phí Eximbank 10/02/2025: phí thường niên 1.200.000đ, phát hành miễn phí; phí chuyển đổi ngoại tệ 4%; giao dịch bằng VND tại ĐVCNT có mã quốc gia khác Việt Nam 1,2%. Biểu phí không ghi điều kiện miễn phí thường niên.',
                'included' => [
                    ['category_name' => 'Bệnh viện', 'description' => 'Hoàn 8% bệnh viện chữa trị cho người.', 'note' => 'Dùng chung trần 1.000.000đ/tháng.', 'codes' => ['8062']],
                    ['category_name' => 'Giáo dục', 'description' => 'Hoàn 8% trường mẫu giáo, cấp 1-2-3, cao đẳng, đại học, trung tâm ngoại ngữ, nghệ thuật, nấu ăn, thể thao.', 'note' => 'Dùng chung trần 1.000.000đ/tháng.', 'codes' => ['8211', '8220', '8299']],
                    ['category_name' => 'Nhà hàng, quán ăn, quán bar', 'description' => 'Hoàn 5%.', 'note' => 'Dùng chung trần 1.000.000đ/tháng.', 'codes' => ['5812', '5813', '5814']],
                    ['category_name' => 'Taxi, gọi xe công nghệ (Grab, Be, Mai Linh, Vinasun…)', 'description' => 'Hoàn 5%.', 'note' => 'Dùng chung trần 1.000.000đ/tháng.', 'codes' => ['4121']],
                    ['category_name' => 'Bảo hiểm', 'description' => 'Hoàn 3% bảo hiểm nhân thọ, phi nhân thọ.', 'note' => 'Dùng chung trần 1.000.000đ/tháng.', 'codes' => ['6300']],
                    ['category_name' => 'Chi tiêu khác', 'description' => 'Hoàn 0,3%.', 'note' => 'Dùng chung trần 1.000.000đ/tháng.', 'codes' => []],
                ],
                'excluded' => [
                    ['category_name' => 'Loại hình giao dịch không hoàn tiền', 'description' => 'Giao dịch không có mã MCC (thanh toán qua mã QR, thanh toán hóa đơn qua ngân hàng điện tử/ứng dụng Edigi), giao dịch hủy/hoàn trả, khoản trả góp hàng tháng, giao dịch có tính chất đại lý/trục lợi (thu hộ tiền điện, vé máy bay, cước viễn thông…), giao dịch kinh doanh.', 'codes' => []],
                ],
            ],
        ];
    }

    /** "Lưu ý hồ sơ" ban đầu — admin sửa tiếp ở Quản trị → Lưu ý hồ sơ. */
    private const TODOS = [
        self::MSB_TRAVEL => "- Phí thường niên: chưa có số trên trang/biểu phí chính thức (nguồn phụ ghi 599.000đ/năm — cần xác minh).\n- Phí giao dịch ngoại tệ: chưa thấy dòng riêng cho Visa Travel (MSB mDigi/Online là 3% theo biểu phí 26/03/2025).\n- Phòng chờ sân bay: chưa tìm thấy thông tin.\n- Khuyến mãi mở thẻ: chưa tra.\n- MCC hãng bay 3000–3298: chưa có trong bảng mã MCC ⇒ hồ sơ chỉ ghi 4511, 4582.\n- Thể lệ không ghi ngày hiệu lực (tên file gợi ý 04/2026).\n- Giới hạn mô hình: \"ăn uống ở nước ngoài\" dùng danh mục Chi tiêu nước ngoài Offline (mua sắm ở nước ngoài sẽ bị tính 6% nếu user chọn danh mục này); ngưỡng đổi 600.000 điểm và hạn 12 tháng không mô phỏng.\n- Chưa chọn danh mục \"Tính hạn mức chi tiêu còn lại\" (quota) cho chính sách.",
        self::EXIM_CASHBACK => "- Mức tối thiểu để hoàn tiền 100.000đ/tháng: chưa mô phỏng; thể lệ không giải thích rõ (nhiều khả năng tháng hoàn dưới 100.000đ thì không trả).\n- Điều kiện miễn phí thường niên: biểu phí không ghi.\n- Phòng chờ sân bay: chưa tìm thấy (trang sản phẩm Visa Platinum Cash Back trả lỗi 404).\n- Mở thẻ online / mở sang ngang / khuyến mãi mở thẻ: chưa tra được.\n- Chưa chọn danh mục \"Tính hạn mức chi tiêu còn lại\" (quota) cho chính sách.",
    ];

    public function up(): void
    {
        $db = DB::connection($this->connection);
        $templateIds = $db->table('credit_card_policy_templates')
            ->where('scope', 'system')
            ->whereIn('slug', array_keys($this->profiles()))
            ->pluck('id', 'slug');

        foreach ($this->profiles() as $slug => $profile) {
            $templateId = $templateIds[$slug] ?? null;

            if ($templateId === null) {
                continue;
            }

            $this->seedProfile((int) $templateId, $profile);
            $this->fillProfileSpecs((int) $templateId, $profile);
            $this->fillTodo((int) $templateId, self::TODOS[$slug]);
        }

        if (isset($templateIds[self::EXIM_CASHBACK])) {
            $db->table('credit_card_policy_templates')->where('id', $templateIds[self::EXIM_CASHBACK])
                ->where(fn ($q) => $q->whereNull('cashback_cycle')->orWhere('cashback_cycle', 'statement'))
                ->update(['cashback_cycle' => 'calendar_month', 'updated_at' => now()]);
        }

        if (isset($templateIds[self::MSB_TRAVEL])) {
            $this->mapForeignDining((int) $templateIds[self::MSB_TRAVEL]);
        }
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
            'annual_fee_primary' => $profile['annual_fee_primary'] ?? null,
            'annual_spend_for_annual_fee_waiver' => $profile['annual_spend_for_annual_fee_waiver'] ?? null,
            'included' => array_map($normalize, $profile['included']),
            'excluded' => array_map($normalize, $profile['excluded']),
        ], [], null);
    }

    /**
     * Điền ô trống trên hồ sơ DUY NHẤT của mẫu (cột thêm từ 19/11/2026, service create() chưa nhận).
     *
     * @param  array<string, mixed>  $profile
     */
    private function fillProfileSpecs(int $templateId, array $profile): void
    {
        $db = DB::connection($this->connection);
        $rows = $db->table('credit_card_policy_mcc_profiles')->where('policy_template_id', $templateId)->get();

        if ($rows->count() !== 1) {
            return;
        }

        $row = $rows->first();
        $changes = [];

        foreach (['annual_fee_primary', 'annual_spend_for_annual_fee_waiver', 'foreign_fee_percent', 'lounge_visits_per_year', 'annual_fee_note', 'online_application', 'card_to_card_issuance'] as $column) {
            if (array_key_exists($column, $profile) && property_exists($row, $column) && $row->{$column} === null) {
                $changes[$column] = $profile[$column];
            }
        }

        if ($changes !== []) {
            $db->table('credit_card_policy_mcc_profiles')->where('id', $row->id)->update($changes + ['updated_at' => now()]);
        }
    }

    private function fillTodo(int $templateId, string $todo): void
    {
        if (! Schema::connection($this->connection)->hasColumn('credit_card_policy_templates', 'profile_todo')) {
            return;
        }

        DB::connection($this->connection)->table('credit_card_policy_templates')
            ->where('id', $templateId)
            ->where(fn ($q) => $q->whereNull('profile_todo')->orWhere('profile_todo', ''))
            ->update(['profile_todo' => $todo, 'updated_at' => now()]);
    }

    private function mapForeignDining(int $templateId): void
    {
        $db = DB::connection($this->connection);
        $categoryIds = $db->table('credit_card_categories')->where('scope', 'system')
            ->whereIn('slug', ['chi-tieu-khac', 'chi-tieu-nuoc-ngoai-offline'])
            ->pluck('id', 'slug');

        if (! isset($categoryIds['chi-tieu-khac'], $categoryIds['chi-tieu-nuoc-ngoai-offline'])) {
            return;
        }

        $note = 'MSB Travel chỉ hoàn 6% ăn uống ở NƯỚC NGOÀI: chọn Chi tiêu nước ngoài Offline thì giữ, ăn uống trong nước về Chi tiêu khác.';

        foreach (['5812', '5813', '5814'] as $mcc) {
            foreach ([['chi-tieu-khac', true], ['chi-tieu-nuoc-ngoai-offline', false]] as [$slug, $primary]) {
                $exists = $db->table('credit_card_policy_mcc_category_maps')
                    ->where('policy_template_id', $templateId)->where('mcc', $mcc)
                    ->where('category_id', $categoryIds[$slug])->exists();

                if (! $exists) {
                    $db->table('credit_card_policy_mcc_category_maps')->insert([
                        'policy_template_id' => $templateId,
                        'mcc' => $mcc,
                        'category_id' => $categoryIds[$slug],
                        'is_primary' => $primary,
                        'source' => 'admin',
                        'policy_mcc_row_id' => null,
                        'note' => $note,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }
        }
    }

    /**
     * "3000, 3001, …, 3298" ⇒ "3000–3298".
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
