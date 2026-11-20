<?php

use App\Services\CreditCard\PolicyMccProfileService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Hồ sơ cho mẫu thẻ SeABank Visa FlexCard (thêm 20/11/2026).
 * (Template + chính sách tạo bởi CreditCardSeeder::seedResearchedTemplates — chạy
 * `credit-card:seed-templates seabank-visa-flexcard` trước.)
 *
 * Làm 5 việc, đều CÓ GUARD (template không có ⇒ bỏ qua; ô đã có dữ liệu ⇒ giữ nguyên):
 *   1. Hồ sơ MCC (6 danh mục tự chọn + loại trừ). Chỉ tạo khi mẫu CHƯA có hồ sơ. Mã tài liệu
 *      nêu mà MCC master chưa có (dải hãng bay) ⇒ ghi vào note, không tự tạo master.
 *   2. Thông số sản phẩm: phí thường niên, mức miễn phí, khuyến mãi mở thẻ — chỉ điền ô trống.
 *   3. `option_hint` "Danh mục tuỳ chọn": nhắc user chỉnh 1–3 danh mục đã chọn trên SeAMobile.
 *   4. "Lưu ý hồ sơ" (`profile_todo`) — thông tin còn thiếu, chỉ điền khi đang trống.
 *   5. Ánh xạ tay MCC 5812/5813 → "Chi tiêu khác": danh mục Ăn uống của FlexCard CHỈ gồm
 *      MCC 5814 ⇒ nhà hàng/quán bar chọn Ẩm thực sẽ được đổi về Chi tiêu khác (có popup giữ).
 *      Dòng `source = admin` nên `credit-card:mcc-map-build --write` không xoá.
 *   6. Ánh xạ tay MCC của 5 danh mục tự chọn (siêu thị, ăn uống 5814, giáo dục, bảo hiểm,
 *      du lịch/khách sạn): mẫu không có rule cho chúng nên `mcc-map-build` không tự ánh xạ.
 *
 * down() không xoá dữ liệu (khôi phục bằng `credit-card:backup` nếu cần).
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    private const SLUG = 'seabank-visa-flexcard';

    private const CAP_NOTE = 'Chỉ hưởng khi đã chọn danh mục này (1–3/6 danh mục mỗi kỳ sao kê). Trần chung: 300.000đ (chi tiêu tháng dưới 10 triệu), 600.000đ (10–50 triệu), 1.000.000đ (trên 50 triệu); cần tổng chi tiêu tháng từ 5 triệu.';

    /**
     * @return array<string, mixed>
     */
    private function profile(): array
    {
        return [
            'name' => 'SeABank Visa FlexCard - Danh mục hoàn tiền (MCC)',
            'note' => 'Nguồn: SeABank — "Ưu đãi hoàn tiền thẻ tín dụng VISA FlexCard" (PDF trên trang sản phẩm seabank.com.vn, thẻ ra mắt 23/10/2026; tra 20/11/2026). Hoàn dưới dạng Điểm Cashback (1 điểm = 1đ). Chủ thẻ chọn tối thiểu 1, tối đa 3 trong 6 danh mục trên SeAMobile (Hoàn tiền linh hoạt); mặc định khi phát hành là Mua sắm trực tuyến. Đổi danh mục cho kỳ sao kê T+1 phải làm trước 24h ngày cuối kỳ T; kỳ hoàn tiền đầu tiên không được đổi. Danh mục xác định THEO MCC (TikTok theo nội dung giao dịch). Điều kiện: tổng chi tiêu chủ động trong tháng từ 5 triệu. Điểm quy đổi trong 15 ngày làm việc đầu tháng kế tiếp tháng sao kê, theo BỘI SỐ 50.000 điểm (phần dư và phần vượt trần bị huỷ). Điểm thẻ phụ tính cho thẻ chính. Bảo hiểm 3% chỉ với đối tác liên kết SeABank (PTI, Bảo Việt, PJICO, PVI, VNI, Bảo Minh, Tasco, Prudential), còn lại 2%.',
            'annual_fee_primary' => '660000',
            'annual_spend_for_annual_fee_waiver' => '70000000',
            'annual_fee_note' => 'Trang sản phẩm SeABank: phí thường niên 660.000đ/thẻ chính, 330.000đ/thẻ phụ. Miễn năm đầu khi có tối thiểu 2 giao dịch thanh toán, tổng từ 1.000.000đ trong 30 ngày kể từ kích hoạt; miễn từ năm thứ 2 khi tổng chi tiêu năm trước từ 70 triệu.',
            'welcome_offer' => 'Miễn phí thường niên năm đầu: tối thiểu 2 giao dịch thanh toán, tổng từ 1.000.000đ trong 30 ngày kể từ ngày kích hoạt.',
            'included' => [
                ['category_name' => 'Siêu thị, cửa hàng tiện lợi', 'description' => 'Hoàn 15% khi chọn danh mục này.', 'note' => self::CAP_NOTE, 'codes' => ['5411', '5499']],
                ['category_name' => 'Mua sắm trực tuyến – TikTok Shop', 'description' => 'Hoàn 10% khi chọn danh mục Mua sắm trực tuyến; nhận diện TikTok theo nội dung giao dịch, không theo MCC.', 'note' => self::CAP_NOTE, 'codes' => []],
                ['category_name' => 'Mua sắm trực tuyến (website, sàn TMĐT)', 'description' => 'Hoàn 1% mọi MCC chi tiêu online, trừ 5960 và 6300, khi chọn danh mục Mua sắm trực tuyến (danh mục mặc định khi phát hành).', 'note' => self::CAP_NOTE, 'codes' => []],
                ['category_name' => 'Ăn uống (đồ ăn nhanh)', 'description' => 'Hoàn 8% khi chọn danh mục này. Chỉ MCC 5814; nhà hàng 5812, quán bar 5813 KHÔNG thuộc danh mục.', 'note' => self::CAP_NOTE, 'codes' => ['5814']],
                ['category_name' => 'Giáo dục', 'description' => 'Hoàn 5% khi chọn danh mục này.', 'note' => self::CAP_NOTE, 'codes' => ['8211', '8220']],
                ['category_name' => 'Bảo hiểm', 'description' => 'Hoàn 3% với công ty bảo hiểm liên kết SeABank, 2% bảo hiểm khác, khi chọn danh mục này.', 'note' => self::CAP_NOTE, 'codes' => ['6300']],
                ['category_name' => 'Du lịch, hàng không, khách sạn', 'description' => 'Hoàn 3% giao dịch nước ngoài, 2% nội địa, khi chọn danh mục này.', 'note' => self::CAP_NOTE, 'codes' => array_merge(['4722', '4511', '7011'], array_map('strval', range(3000, 3294)))],
            ],
            'excluded' => [
                ['category_name' => 'Xăng dầu', 'description' => 'Không hoàn tiền.', 'codes' => ['5541', '5542']],
                ['category_name' => 'Chính trị, cơ quan nhà nước', 'description' => 'Không hoàn tiền.', 'codes' => ['9211', '9222', '9311', '9399', '9402', '9405']],
                ['category_name' => 'Giao thông công cộng', 'description' => 'Không hoàn tiền.', 'codes' => ['4111', '4112', '4131', '4784', '4789']],
                ['category_name' => 'Điện, gas, nước', 'description' => 'Không hoàn tiền.', 'codes' => ['4900']],
                ['category_name' => 'Dịch vụ quảng cáo', 'description' => 'Không hoàn tiền.', 'codes' => ['7311']],
                ['category_name' => 'Loại hình giao dịch không hoàn tiền', 'description' => 'Rút/ứng tiền mặt, giao dịch lỗi/huỷ/hoàn trả, giao dịch xác thực chưa thanh toán (đặt phòng, đặt xe…), thanh toán hoá đơn/nạp tiền điện thoại/nạp tiền dịch vụ trên Ebank không nhận diện là giao dịch thẻ, giao dịch khống/đại lý/trục lợi, chi phí kinh doanh. Chi tiêu ngoài danh mục đã chọn không được hoàn.', 'codes' => []],
            ],
        ];
    }

    private const OPTION_HINT = 'FlexCard cho chọn 1–3 trong 6 danh mục mỗi kỳ sao kê (trên SeAMobile → Hoàn tiền linh hoạt): Siêu thị/cửa hàng tiện lợi 15%; Mua sắm trực tuyến (TikTok 10%, còn lại 1%); Ăn uống (chỉ MCC 5814) 8%; Giáo dục 5%; Bảo hiểm 3% đối tác SeABank/2% khác; Du lịch 3% nước ngoài/2% nội địa. Mẫu đang để danh mục mặc định của ngân hàng là Mua sắm trực tuyến — hãy bấm "Chi tiết" và thêm/đổi quy tắc theo danh mục bạn đã chọn, ở cả 3 bậc từ 5 triệu.';

    private const TODO = "- Phí giao dịch ngoại tệ: trang sản phẩm không ghi; tab \"Biểu phí & Biểu mẫu\" không tải được. Cần biểu phí thẻ tín dụng SeABank.\n- Phòng chờ sân bay, mở thẻ online (eKYC), mở thẻ sang ngang: trang sản phẩm không ghi (chỉ nói thẻ phi vật lý phát hành ngay sau khi đăng ký).\n- Khuyến mãi mở thẻ: chỉ có miễn phí năm đầu, chưa thấy hạn kết thúc.\n- Danh mục tự chọn: mẫu chỉ cấu hình danh mục mặc định Mua sắm trực tuyến (TikTok 10% + combo online 1%); user tự thêm danh mục đã chọn.\n- Giới hạn mô hình: bậc chi tiêu nửa mở ⇒ đúng 50.000.000đ được tính trần 1.000.000đ (thể lệ: 600.000đ); bội số 50.000 điểm không mô phỏng; bảo hiểm 3%/2% và du lịch 3%/2% không tách được theo đối tác/quốc gia; \"mua sắm trực tuyến\" xấp xỉ bằng combo online (engine không có cờ kênh online).\n- Thể lệ nói trần/điều kiện \"trong tháng\" nhưng chọn danh mục và đổi điểm theo kỳ sao kê ⇒ mẫu tính theo kỳ sao kê.\n- MCC hãng bay 3000–3294 chưa có trong bảng mã MCC (nếu note hồ sơ có ghi).\n- Chưa chọn danh mục \"Tính hạn mức chi tiêu còn lại\" (quota) cho chính sách.";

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
        $this->fillProfileSpecs($templateId, $this->profile());
        $this->fillTemplateText($templateId, 'option_hint', self::OPTION_HINT);
        $this->fillTemplateText($templateId, 'profile_todo', self::TODO);
        $this->mapRestaurantsToOther($templateId);
        $this->mapSelectableCategories($templateId);
    }

    /**
     * Danh mục TỰ CHỌN không có rule trong mẫu (mẫu chỉ có danh mục mặc định) ⇒
     * `mcc-map-build` không ánh xạ được. Thêm tay để user chọn đúng danh mục không bị cảnh báo.
     * Chỉ mã có trong MCC master; danh mục chỉ có trên DB live (cửa hàng tiện lợi) bỏ qua nếu thiếu.
     */
    private function mapSelectableCategories(int $templateId): void
    {
        $db = DB::connection($this->connection);
        $mccToSlugs = [
            '5411' => ['sieu-thi-tien-loi', 'cua-hang-tien-loi'],
            '5499' => ['sieu-thi-tien-loi', 'cua-hang-tien-loi'],
            '5814' => ['am-thuc-an-uong'],
            '8211' => ['giao-duc-hoc-phi'],
            '8220' => ['giao-duc-hoc-phi'],
            '6300' => ['bao-hiem'],
            '4722' => ['ve-may-bay-du-lich'],
            '4511' => ['ve-may-bay-du-lich'],
            '7011' => ['khach-san-luu-tru'],
        ];

        $categoryIds = $db->table('credit_card_categories')->where('scope', 'system')
            ->whereIn('slug', array_merge(...array_values($mccToSlugs)))->pluck('id', 'slug');
        $known = $db->table('credit_card_mcc_codes')->whereIn('mcc', array_keys($mccToSlugs))->pluck('mcc')
            ->map(fn ($mcc): string => (string) $mcc)->flip();
        $note = 'FlexCard: danh mục tự chọn (mẫu chỉ có danh mục mặc định Mua sắm trực tuyến).';

        foreach ($mccToSlugs as $mcc => $slugs) {
            if (! isset($known[(string) $mcc])) {
                continue;
            }

            $hasPrimary = $db->table('credit_card_policy_mcc_category_maps')
                ->where('policy_template_id', $templateId)->where('mcc', $mcc)->where('is_primary', true)->exists();

            foreach ($slugs as $slug) {
                $categoryId = $categoryIds[$slug] ?? null;

                if ($categoryId === null || $db->table('credit_card_policy_mcc_category_maps')
                    ->where('policy_template_id', $templateId)->where('mcc', $mcc)->where('category_id', $categoryId)->exists()) {
                    continue;
                }

                $db->table('credit_card_policy_mcc_category_maps')->insert([
                    'policy_template_id' => $templateId,
                    'mcc' => (string) $mcc,
                    'category_id' => $categoryId,
                    'is_primary' => ! $hasPrimary,
                    'source' => 'admin',
                    'policy_mcc_row_id' => null,
                    'note' => $note,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $hasPrimary = true;
            }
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
     * Điền ô trống trên hồ sơ DUY NHẤT của mẫu.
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

        foreach (['annual_fee_primary', 'annual_spend_for_annual_fee_waiver', 'annual_fee_note', 'welcome_offer'] as $column) {
            if (array_key_exists($column, $profile) && property_exists($row, $column) && $row->{$column} === null) {
                $changes[$column] = $profile[$column];
            }
        }

        if ($changes !== []) {
            $db->table('credit_card_policy_mcc_profiles')->where('id', $row->id)->update($changes + ['updated_at' => now()]);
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

    private function mapRestaurantsToOther(int $templateId): void
    {
        $db = DB::connection($this->connection);
        $otherId = $db->table('credit_card_categories')->where('scope', 'system')
            ->where('slug', 'chi-tieu-khac')->value('id');

        if ($otherId === null) {
            return;
        }

        $note = 'FlexCard: danh mục Ăn uống chỉ gồm MCC 5814; nhà hàng/quán bar (5812, 5813) về Chi tiêu khác.';

        foreach (['5812', '5813'] as $mcc) {
            $exists = $db->table('credit_card_policy_mcc_category_maps')
                ->where('policy_template_id', $templateId)->where('mcc', $mcc)->exists();

            if (! $exists) {
                $db->table('credit_card_policy_mcc_category_maps')->insert([
                    'policy_template_id' => $templateId,
                    'mcc' => $mcc,
                    'category_id' => $otherId,
                    'is_primary' => true,
                    'source' => 'admin',
                    'policy_mcc_row_id' => null,
                    'note' => $note,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    /**
     * "3000, 3001, …, 3294" ⇒ "3000–3294".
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
