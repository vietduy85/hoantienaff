<?php

use App\Services\CreditCard\PolicyMccProfileService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Hồ sơ cho 5 mẫu thẻ thêm 21/11/2026: VIB Cash Back, VIB Family Link, SeABank Visa Platinum,
 * SeABank Visa Signature, SeABank SeALady Cashback.
 * (Template + chính sách tạo bởi CreditCardSeeder::seedResearchedTemplates — chạy
 * `credit-card:seed-templates <slug…>` trước; combo `combo-cham-soc-sac-dep` do migration
 * 2026_11_21_000003 tạo.)
 *
 * Với từng mẫu, đều CÓ GUARD (mẫu không có ⇒ bỏ qua; ô đã có dữ liệu ⇒ giữ nguyên):
 *   1. Hồ sơ MCC (dòng hoàn tiền + loại trừ). Chỉ tạo khi mẫu CHƯA có hồ sơ. Mã tài liệu nêu
 *      mà MCC master chưa có ⇒ ghi vào note, không tự tạo master.
 *   2. Thông số: phí thường niên chính/phụ, mức chi tiêu miễn phí, phí ngoại tệ, phòng chờ,
 *      mở online, khuyến mãi mở thẻ, nguồn — chỉ điền ô trống.
 *   3. `option_hint` (thẻ cho đăng ký nhóm danh mục) và `profile_todo` — chỉ điền khi trống.
 *   4. Ánh xạ tay MCC (`source = admin`): nhóm tự chọn không có rule trong mẫu, và MCC phải
 *      về "Chi tiêu khác" (đồ ăn nhanh 5814 của Signature).
 *
 * down() không xoá dữ liệu (khôi phục bằng `credit-card:backup` nếu cần).
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    private const CHECKED = '2026-11-21';

    private const VIB_TNC = 'https://www.vib.com.vn/vn/the-tin-dung/diem-thuong-hoan-tien';

    private const VIB_EXCLUDED = [
        ['category_name' => 'Tiện ích điện, gas, nước', 'description' => 'Không tính điểm (MCC 4900), trừ khi sản phẩm có quy định riêng.', 'codes' => ['4900']],
        ['category_name' => 'Viễn thông', 'description' => 'Không tính điểm (MCC 4814), trừ khi sản phẩm có quy định riêng.', 'codes' => ['4814']],
        ['category_name' => 'Loại giao dịch không tính điểm', 'description' => 'Giao dịch không có MCC (thanh toán QR, thanh toán hoá đơn qua MyVIB/ngân hàng điện tử), thuế, tiền trả góp hàng tháng, phí/lãi, đặt cọc/chuyển nhượng bất động sản, thanh toán hoá đơn tiện ích qua đại lý, phí bảo hiểm mà chủ thẻ không phải bên mua bảo hiểm, rút/ứng tiền mặt.', 'codes' => []],
    ];

    private const SEA_EXCLUDED_COMMON = [
        ['category_name' => 'Chính trị, cơ quan nhà nước', 'description' => 'Không hoàn tiền.', 'codes' => ['9211', '9222', '9311', '9399', '9402', '9405']],
        ['category_name' => 'Giao thông công cộng', 'description' => 'Không hoàn tiền.', 'codes' => ['4111', '4112', '4131', '4784', '4789']],
        ['category_name' => 'Điện, gas, nước', 'description' => 'Không hoàn tiền.', 'codes' => ['4900']],
    ];

    /**
     * @return array<string, array<string, mixed>>
     */
    private function profiles(): array
    {
        $foodGroup = ['5811', '5812', '5813', '5814'];
        $entertainment = ['5815', '5816', '7829', '7832', '7841', '7911', '7922', '7929', '7932', '7933', '7941', '7991', '7992', '7993', '7994', '7996', '7997', '7998', '7999'];
        $vibTiers = 'Tỷ lệ theo tổng chi tiêu kỳ sao kê liền trước: đến 50 triệu 5%, trên 50–100 triệu 8%, trên 100 triệu 10%.';
        $hotelCodes = array_merge(['7011'], array_map('strval', array_diff(range(3501, 3838), [3547, 3605, 3606, 3610, 3611, 3616, 3733, 3803, 3804, 3805, 3806, 3809, 3810, 3817])));

        return [
            'vib-cash-back' => [
                'name' => 'VIB Cash Back - Danh mục hoàn tiền (MCC)',
                'note' => 'Nguồn: VIB — "Chương trình Điểm thưởng/hoàn tiền thẻ tín dụng VIB", mục 2.3 (hiệu lực từ 06/03/2025; tra 21/11/2026). Chọn Chương trình 1 (0,1% mọi chi tiêu, không giới hạn) hoặc Chương trình 2: đăng ký 1 trong 3 nhóm (Ẩm thực, Giải trí, Marketing/Quảng cáo) qua website, MyVIB hoặc tổng đài; nhóm có hiệu lực từ lúc đăng ký thành công. '.$vibTiers.' Tối đa 800.000 / 1.000.000 / 2.000.000 điểm/kỳ theo bậc; giao dịch đặc biệt (thẻ game, nạp điện thoại, thẻ quà tặng, tại nơi làm việc) tối đa 500.000 điểm/kỳ. Chi tiêu còn lại 0,1%. Điểm thưởng 1 điểm = 1đ. Ưu đãi 1: hoàn 50.000đ/giao dịch lưu thông tin thẻ trên app/website (Grab, Netflix, Tiki, Agoda…) từ ngày phát hành đến trước sao kê kỳ thứ 3, tối đa 100.000đ/kỳ và 300.000đ/khách hàng.',
                'annual_fee_primary' => '899000',
                'annual_fee_supplementary' => '599000',
                'foreign_fee_percent' => '3.00',
                'lounge_visits_per_year' => 0,
                'online_application' => true,
                'annual_fee_note' => 'Biểu phí VIB Cash Back hiệu lực 19/03/2026: thẻ chính 899.000đ, thẻ phụ 599.000đ; phí quản lý giao dịch ngoại tệ 3% (tối thiểu 10.000đ). Biểu phí không ghi mức chi tiêu để miễn phí thường niên.',
                'info_source_url' => 'https://www.vib.com.vn/vn/the-tin-dung/vib-cashback/bieu-phi-va-dieu-kien',
                'included' => [
                    ['category_name' => 'Ẩm thực, nhà hàng (nhóm 1)', 'description' => 'Hoàn 5%/8%/10% khi đăng ký nhóm Ẩm thực (nhóm mẫu đang đặt).', 'note' => $vibTiers, 'codes' => $foodGroup],
                    ['category_name' => 'Giải trí (nhóm 2)', 'description' => 'Hoàn 5%/8%/10% khi đăng ký nhóm Giải trí: rạp phim, nội dung số, game, câu lạc bộ thể thao, công viên giải trí…', 'note' => $vibTiers, 'codes' => $entertainment],
                    ['category_name' => 'Marketing, quảng cáo (nhóm 3)', 'description' => 'Hoàn 5%/8%/10% khi đăng ký nhóm Marketing/Quảng cáo (tiếp thị qua điện thoại, email, dịch vụ quảng cáo).', 'note' => $vibTiers, 'codes' => ['5966', '5967', '5968', '5969', '7311']],
                ],
                'excluded' => self::VIB_EXCLUDED,
                'option_hint' => 'VIB Cash Back cho đăng ký 1 trong 3 nhóm (MyVIB/website/tổng đài): Ẩm thực, Giải trí, Marketing/Quảng cáo — cùng tỷ lệ 5%/8%/10% theo chi tiêu kỳ trước. Mẫu đang để nhóm Ẩm thực. Nếu bạn đăng ký Giải trí, bấm "Chi tiết" và đổi quy tắc ở cả 3 bậc sang danh mục "Ứng dụng số & giải trí" (gần đúng). Nhóm Marketing/Quảng cáo chưa có danh mục tương ứng.',
                'todo' => "- Bậc hoàn tiền xét theo tổng chi tiêu KỲ SAO KÊ LIỀN TRƯỚC; engine xét theo kỳ hiện tại ⇒ tỷ lệ có thể lệch khi chi tiêu 2 kỳ khác bậc. Bậc nửa mở: đúng 50/100 triệu rơi vào bậc trên (thể lệ: \"đến 50 triệu\").\n- Trần mỗi bậc tính chung cả phần 0,1% (thể lệ ghi trần ở bảng nhóm danh mục; chưa rõ có gồm 0,1% không).\n- Nhóm Giải trí chỉ khớp gần đúng danh mục \"Ứng dụng số & giải trí\" (rạp phim, câu lạc bộ thể thao offline không có danh mục riêng); nhóm Marketing/Quảng cáo không có danh mục.\n- Trần giao dịch đặc biệt 500.000 điểm/kỳ và Ưu đãi 1 (hoàn 50.000đ/giao dịch lưu thẻ) không cấu hình.\n- Điều kiện miễn phí thường niên theo chi tiêu: biểu phí không ghi.\n- Chưa chọn danh mục \"Tính hạn mức chi tiêu còn lại\" (quota) cho chính sách.",
            ],
            'vib-family-link' => [
                'name' => 'VIB Family Link - Danh mục hoàn tiền (MCC)',
                'note' => 'Nguồn: VIB — "Chương trình Điểm thưởng/hoàn tiền thẻ tín dụng VIB", mục 2.7.2 Chương trình 2, áp dụng thẻ phát hành từ 27/04/2024 (thể lệ hiệu lực từ 06/03/2025; tra 21/11/2026). Đăng ký 1 trong 3 nhóm (Giáo dục, Y tế, Bảo hiểm) qua MyVIB/tổng đài; nhóm có hiệu lực từ lúc đăng ký thành công; thẻ không đăng ký chỉ nhận 0,1%. Tỷ lệ theo tổng chi tiêu kỳ sao kê liền trước của thẻ đăng ký và thẻ liên kết: đến 50 triệu 5%, trên 50–100 triệu 8%, trên 100 triệu 10%; còn lại 0,1%. Tối đa 1.000.000 điểm/kỳ, 500.000 điểm/nhóm/kỳ, giao dịch đặc biệt 10.000 điểm/kỳ. Phí bảo hiểm mà chủ thẻ là bên mua: từ lần thứ 3 trong cùng kỳ phải gửi chứng từ (cardpromo@vib.com.vn, trong 45 ngày) mới được cộng điểm. Thẻ phát hành trước 27/04/2024 theo Chương trình 1 (Smile) nếu chưa đăng ký chuyển.',
                'annual_fee_primary' => '899000',
                'annual_fee_supplementary' => '499000',
                'foreign_fee_percent' => '3.00',
                'lounge_visits_per_year' => 0,
                'online_application' => true,
                'annual_fee_note' => 'Biểu phí VIB Family Link hiệu lực 19/03/2026: thẻ chính 899.000đ (giảm 50% trọn đời còn 450.000đ cho 2 thẻ liên kết, nếu mở và liên kết trong 30 ngày từ thẻ đầu tiên và chỉ kích hoạt sau khi liên kết); thẻ phụ 499.000đ (miễn trọn đời khi mở cùng thẻ chính). Phí ngoại tệ 3% (tối thiểu 10.000đ).',
                'welcome_offer' => 'Miễn phí thường niên năm đầu cho thẻ chính mở mới: tối thiểu 2 giao dịch hợp lệ, tổng từ 3.000.000đ trong 30 ngày kể từ kích hoạt (không quá 45 ngày từ phát hành); thẻ phụ mở trong 30 ngày được miễn không điều kiện.',
                'welcome_offer_until' => '2026-12-31',
                'info_source_url' => 'https://www.vib.com.vn/vn/the-tin-dung/vib-family-link/bieu-phi-va-dieu-kien',
                'included' => [
                    ['category_name' => 'Giáo dục (nhóm 1)', 'description' => 'Hoàn 5%/8%/10% khi đăng ký nhóm Giáo dục (nhóm mẫu đang đặt).', 'note' => $vibTiers.' Tối đa 500.000đ/nhóm/kỳ.', 'codes' => ['8211', '8220', '8241', '8244', '8249', '8299']],
                    ['category_name' => 'Y tế, bệnh viện, nhà thuốc (nhóm 2)', 'description' => 'Hoàn 5%/8%/10% khi đăng ký nhóm Y tế. Thể lệ xếp cả chăm sóc tóc (7230) vào nhóm này.', 'note' => $vibTiers.' Tối đa 500.000đ/nhóm/kỳ.', 'codes' => ['5047', '5122', '5975', '5976', '8011', '8021', '8031', '8041', '8042', '8049', '8050', '8062', '8071', '8099', '8351', '7230']],
                    ['category_name' => 'Bảo hiểm (nhóm 3)', 'description' => 'Hoàn 5%/8%/10% khi đăng ký nhóm Bảo hiểm.', 'note' => $vibTiers.' Tối đa 500.000đ/nhóm/kỳ.', 'codes' => ['6300']],
                ],
                'excluded' => self::VIB_EXCLUDED,
                'option_hint' => 'VIB Family Link cho đăng ký 1 trong 3 nhóm (MyVIB/tổng đài): Giáo dục, Y tế, Bảo hiểm — 5%/8%/10% theo chi tiêu kỳ trước, tối đa 500.000đ/nhóm. Mẫu đang để nhóm Giáo dục. Nếu bạn đăng ký Y tế hoặc Bảo hiểm, bấm "Chi tiết" và đổi danh mục của quy tắc ở cả 3 bậc.',
                'todo' => "- Bậc hoàn tiền xét theo tổng chi tiêu KỲ SAO KÊ LIỀN TRƯỚC của thẻ đăng ký + thẻ liên kết; engine xét chi tiêu kỳ hiện tại của riêng thẻ. Bậc nửa mở: đúng 50/100 triệu rơi vào bậc trên.\n- Chăm sóc tóc (MCC 7230) thuộc nhóm Y tế theo thể lệ nhưng không ánh xạ (danh mục hợp lý là Chăm sóc sắc đẹp).\n- Trần giao dịch đặc biệt 10.000 điểm/kỳ và quy định chứng từ bảo hiểm từ lần thứ 3 không cấu hình.\n- Điều kiện miễn phí thường niên theo chi tiêu: biểu phí không ghi (chỉ có khuyến mãi năm đầu đến 31/12/2026).\n- Chưa chọn danh mục \"Tính hạn mức chi tiêu còn lại\" (quota) cho chính sách.",
                'selectable' => [
                    '5047' => ['y-te-benh-vien'], '5122' => ['y-te-benh-vien', 'nha-thuoc'], '5975' => ['y-te-benh-vien'], '5976' => ['y-te-benh-vien'],
                    '8011' => ['y-te-benh-vien'], '8021' => ['y-te-benh-vien'], '8031' => ['y-te-benh-vien'], '8041' => ['y-te-benh-vien'],
                    '8042' => ['y-te-benh-vien'], '8049' => ['y-te-benh-vien'], '8050' => ['y-te-benh-vien'], '8062' => ['y-te-benh-vien'],
                    '8071' => ['y-te-benh-vien'], '8099' => ['y-te-benh-vien'], '8351' => ['y-te-benh-vien'], '6300' => ['bao-hiem'],
                ],
            ],
            'seabank-visa-platinum' => [
                'name' => 'SeABank Visa Platinum - Danh mục hoàn tiền (MCC)',
                'note' => 'Nguồn: SeABank — "Thể lệ cashback của thẻ tín dụng Visa Platinum" (PDF trên trang sản phẩm seabank.com.vn, không ghi ngày hiệu lực; tra 21/11/2026). Áp dụng giao dịch thanh toán hàng hoá, dịch vụ tại POS/Ecommerce, kể cả giao dịch có đăng ký trả góp. 3% giao dịch tại POS bằng ngoại tệ (giá trị quy đổi VND), tối đa 3.000.000 điểm; 0,3% giao dịch khác, không giới hạn. 1 điểm = 1đ; điểm cộng dồn qua các kỳ, tự hoàn vào hạn mức khi đạt tối thiểu 50.000 điểm, theo bội số 50.000 điểm (phần dư bị huỷ). Điểm thẻ phụ tính cho thẻ chính. Huỷ điểm khi đóng thẻ hoặc nợ quá hạn.',
                'annual_fee_primary' => '990000',
                'annual_fee_supplementary' => '495000',
                'annual_spend_for_annual_fee_waiver' => '150000000',
                'foreign_fee_percent' => '1.65',
                'lounge_visits_per_year' => 0,
                'annual_fee_note' => 'Biểu phí thẻ tín dụng SeABank hiệu lực 05/12/2024: hạng Platinum 990.000đ thẻ chính, 495.000đ thẻ phụ; phí chuyển đổi ngoại tệ 1,65% (tối thiểu 11.000đ); giao dịch VND tại đơn vị nước ngoài (Facebook, Google, TikTok…) thu thêm 1,65%. Hoàn phí từ năm thứ 2 khi chi tiêu năm trước từ 150 triệu.',
                'welcome_offer' => 'Hoàn phí thường niên năm đầu: tối thiểu 2 giao dịch, tổng từ 2.000.000đ trong 30 ngày kể từ ngày kích hoạt.',
                'info_source_url' => 'https://www.seabank.com.vn/ca-nhan/the/the-tin-dung-quoc-te/the-tin-dung-quoc-te-seabank-visa-platinum',
                'included' => [
                    ['category_name' => 'Thanh toán tại POS bằng ngoại tệ (nước ngoài)', 'description' => 'Hoàn 3%, tối đa 3.000.000đ/kỳ. Xác định theo loại tiền giao dịch, không theo MCC.', 'note' => null, 'codes' => []],
                    ['category_name' => 'Giao dịch thanh toán khác', 'description' => 'Hoàn 0,3%, không giới hạn.', 'note' => null, 'codes' => []],
                ],
                'excluded' => array_merge([
                    ['category_name' => 'Xăng dầu', 'description' => 'Không hoàn tiền (MCC 5541).', 'codes' => ['5541']],
                ], self::SEA_EXCLUDED_COMMON, [
                    ['category_name' => 'Loại giao dịch không hoàn tiền', 'description' => 'Rút/ứng tiền mặt, giao dịch lỗi/huỷ/hoàn trả, giao dịch xác thực chưa thanh toán (đặt phòng, đặt xe…), giao dịch khiếu nại/tra soát, giao dịch có dấu hiệu gian lận.', 'codes' => []],
                ]),
                'todo' => "- Thể lệ không ghi ngày hiệu lực.\n- 3% chỉ cho giao dịch tại POS bằng ngoại tệ (danh mục Chi tiêu nước ngoài Offline); chi tiêu ngoại tệ online được 0,3%. Thể lệ ghi trần \"3 triệu điểm/tháng\", mẫu tính theo kỳ sao kê.\n- Đổi điểm theo bội số 50.000 điểm: không cấu hình.\n- Mở thẻ online, mở thẻ sang ngang: trang sản phẩm không ghi.\n- Chưa chọn danh mục \"Tính hạn mức chi tiêu còn lại\" (quota) cho chính sách.",
            ],
            'seabank-visa-signature' => [
                'name' => 'SeABank Visa Signature - Danh mục hoàn tiền (MCC)',
                'note' => 'Nguồn: SeABank — "Ưu đãi hoàn tiền thẻ tín dụng Visa Signature" (PDF trên trang sản phẩm seabank.com.vn, không ghi ngày hiệu lực; tra 21/11/2026). Điều kiện: giao dịch tối thiểu 2.000.000đ/kỳ sao kê. Y tế 10%, spa 5%, nghỉ dưỡng 3% — mỗi lĩnh vực tối đa 300.000đ/kỳ; ăn uống 0,5% không giới hạn; đổi tối đa 2.000.000 điểm/kỳ (24.000.000đ/năm). Nghỉ dưỡng: MCC 7011 và 3501–3838, trừ 3547, 3605, 3606, 3610, 3611, 3616, 3733, 3803–3806, 3809, 3810, 3817. 1 điểm = 1đ, tự hoàn vào hạn mức khi đạt tối thiểu 50.000 điểm. Trang tổng hợp thẻ SeABank ghi ăn uống 1%; PDF thể lệ và trang sản phẩm ghi 0,5% ⇒ dùng 0,5%. Phòng chờ: tặng 1 lượt phòng chờ quốc nội cho mỗi 100 triệu chi tiêu mỗi quý.',
                'annual_fee_primary' => '3300000',
                'annual_spend_for_annual_fee_waiver' => '250000000',
                'foreign_fee_percent' => '2.97',
                'annual_fee_note' => 'Biểu phí thẻ tín dụng SeABank hiệu lực 05/12/2024: Signature 3.300.000đ thẻ chính; phí chuyển đổi ngoại tệ 2,97% (tối thiểu 11.000đ); giao dịch VND tại đơn vị nước ngoài thu thêm 1,65%. Hoàn phí từ năm thứ 2 khi chi tiêu năm trước từ 250 triệu.',
                'welcome_offer' => 'Khách hàng ưu tiên: miễn phí thường niên năm đầu. Khách hàng thường: hoàn phí năm đầu khi có tối thiểu 2 giao dịch, tổng từ 10.000.000đ trong 30 ngày kể từ kích hoạt.',
                'info_source_url' => 'https://www.seabank.com.vn/ca-nhan/the/the-tin-dung-quoc-te/the-tin-dung-quoc-te-signature',
                'included' => [
                    ['category_name' => 'Y tế – thuốc, tá dược, bệnh viện', 'description' => 'Hoàn 10%, tối đa 300.000đ/kỳ.', 'note' => 'Cần tổng giao dịch từ 2.000.000đ/kỳ sao kê.', 'codes' => ['5912', '8062']],
                    ['category_name' => 'Spa – chăm sóc sắc đẹp, massage', 'description' => 'Hoàn 5%, tối đa 300.000đ/kỳ.', 'note' => 'Cần tổng giao dịch từ 2.000.000đ/kỳ sao kê.', 'codes' => ['7297', '7298']],
                    ['category_name' => 'Nghỉ dưỡng – khách sạn, khu nghỉ mát', 'description' => 'Hoàn 3%, tối đa 300.000đ/kỳ.', 'note' => 'Cần tổng giao dịch từ 2.000.000đ/kỳ sao kê. Trừ một số mã khách sạn chuỗi (xem note hồ sơ).', 'codes' => $hotelCodes],
                    ['category_name' => 'Dịch vụ ăn uống – nhà hàng, quán đồ uống', 'description' => 'Hoàn 0,5%, không giới hạn. Đồ ăn nhanh (5814) không thuộc lĩnh vực này.', 'note' => 'Cần tổng giao dịch từ 2.000.000đ/kỳ sao kê.', 'codes' => ['5812', '5813']],
                ],
                'excluded' => array_merge([
                    ['category_name' => 'Xăng dầu', 'description' => 'Không hoàn tiền.', 'codes' => ['5541', '5542']],
                ], self::SEA_EXCLUDED_COMMON, [
                    ['category_name' => 'Dịch vụ quảng cáo', 'description' => 'Không hoàn tiền.', 'codes' => ['7311']],
                    ['category_name' => 'Loại giao dịch không hoàn tiền', 'description' => 'Rút/ứng tiền mặt, giao dịch lỗi/huỷ/hoàn trả, giao dịch xác thực chưa thanh toán, thanh toán hoá đơn/nạp tiền điện thoại/nạp tiền dịch vụ trên Ebank, giao dịch khống/đại lý/trục lợi, chi phí kinh doanh.', 'codes' => []],
                ]),
                'map_to_other' => ['5814' => 'Signature: lĩnh vực ăn uống chỉ gồm MCC 5812, 5813; đồ ăn nhanh 5814 về Chi tiêu khác (0%).'],
                'todo' => "- Thể lệ không ghi ngày hiệu lực; ăn uống 0,5% (PDF) khác 1% trên trang tổng hợp thẻ.\n- Phòng chờ chỉ tặng theo chi tiêu (1 lượt quốc nội/100 triệu/quý) ⇒ để trống số lượt/năm.\n- Phí thường niên thẻ phụ: biểu phí 05/12/2024 không đọc được cột Signature.\n- Hoàn phí năm thứ 2 (250 triệu) trang sản phẩm ghi cho khách hàng ưu tiên; khách hàng thường \"theo quy định từng thời kỳ\".\n- Spa xấp xỉ bằng danh mục Chăm sóc sắc đẹp; nhà thuốc (5912) ánh xạ về Y tế.\n- Mã khách sạn chuỗi 3501–3838 chưa có trong bảng mã MCC (nếu note hồ sơ có ghi).\n- Mở thẻ online, mở thẻ sang ngang: chưa xác minh.\n- Chưa chọn danh mục \"Tính hạn mức chi tiêu còn lại\" (quota) cho chính sách.",
            ],
            'seabank-sealady-cashback' => [
                'name' => 'SeABank SeALady Cashback - Danh mục hoàn tiền (MCC)',
                'note' => 'Nguồn: trang sản phẩm SeABank "Thẻ tín dụng quốc tế SeALady Cashback (Visa/MasterCard)" (tra 21/11/2026; trang không có PDF thể lệ hoàn tiền). Hoàn 0,2% giao dịch VND, 0,4% giao dịch ngoại tệ; nhân 5 lần điểm vào ngày 8/3, 20/10, sinh nhật khách hàng và cho MCC 7298 (chăm sóc sức khoẻ và làm đẹp), 6300 (bảo hiểm). Đổi điểm khi đạt tối thiểu 50.000 điểm, tối đa 1.000.000 điểm/kỳ sao kê, 12.000.000đ/năm; tự hoàn vào hạn mức. Hai hạng: SeALady Titanium (Mastercard), SeALady Gold (Visa).',
                'annual_fee_primary' => '495000',
                'annual_fee_supplementary' => '220000',
                'annual_spend_for_annual_fee_waiver' => '70000000',
                'foreign_fee_percent' => '3.52',
                'lounge_visits_per_year' => 0,
                'annual_fee_note' => 'Biểu phí thẻ tín dụng SeABank hiệu lực 05/12/2024: SeALady Cashback 495.000đ thẻ chính, 220.000đ thẻ phụ; phí chuyển đổi ngoại tệ 3,52% (tối thiểu 11.000đ). Hoàn phí từ năm thứ 2 khi chi tiêu năm trước từ 70 triệu.',
                'welcome_offer' => 'Hoàn phí thường niên năm đầu: tối thiểu 2 giao dịch, tổng từ 1.000.000đ trong 30 ngày kể từ ngày kích hoạt.',
                'info_source_url' => 'https://www.seabank.com.vn/ca-nhan/the/the-tin-dung-quoc-te/the-tin-dung-quoc-te-sealady-cashback-visamastercard',
                'included' => [
                    ['category_name' => 'Chăm sóc sắc đẹp, làm đẹp (MCC 7298)', 'description' => 'Nhân 5 lần điểm: 1% giao dịch VND.', 'note' => 'Tối đa 1.000.000đ/kỳ chung cho mọi giao dịch.', 'codes' => ['7298']],
                    ['category_name' => 'Bảo hiểm (MCC 6300)', 'description' => 'Nhân 5 lần điểm: 1% giao dịch VND.', 'note' => 'Tối đa 1.000.000đ/kỳ chung cho mọi giao dịch.', 'codes' => ['6300']],
                    ['category_name' => 'Giao dịch ngoại tệ (nước ngoài)', 'description' => 'Hoàn 0,4%. Xác định theo loại tiền giao dịch, không theo MCC.', 'note' => 'Tối đa 1.000.000đ/kỳ chung cho mọi giao dịch.', 'codes' => []],
                    ['category_name' => 'Giao dịch VND khác', 'description' => 'Hoàn 0,2%.', 'note' => 'Tối đa 1.000.000đ/kỳ chung cho mọi giao dịch.', 'codes' => []],
                ],
                'excluded' => [],
                'todo' => "- Trang sản phẩm không có thể lệ hoàn tiền chi tiết: chưa có danh sách loại trừ, ngày hiệu lực.\n- Nhân 5 lần vào ngày 8/3, 20/10, sinh nhật: không cấu hình. 7298/6300 bằng ngoại tệ (×5 = 2%) không tách được, mẫu dùng 1%.\n- Đổi điểm theo bội số 50.000 điểm và trần 12 triệu/năm: không cấu hình.\n- Mở thẻ online, mở thẻ sang ngang: trang sản phẩm không ghi.\n- Chưa chọn danh mục \"Tính hạn mức chi tiêu còn lại\" (quota) cho chính sách.",
            ],
        ];
    }

    public function up(): void
    {
        $db = DB::connection($this->connection);

        foreach ($this->profiles() as $slug => $profile) {
            $templateId = $db->table('credit_card_policy_templates')
                ->where('scope', 'system')->where('slug', $slug)->value('id');

            if ($templateId === null) {
                continue;
            }

            $templateId = (int) $templateId;
            $this->seedProfile($templateId, $profile);
            $this->fillProfileSpecs($templateId, $profile);

            if (isset($profile['option_hint'])) {
                $this->fillTemplateText($templateId, 'option_hint', $profile['option_hint']);
            }

            $this->fillTemplateText($templateId, 'profile_todo', $profile['todo']);
            $this->mapSelectable($templateId, $profile['selectable'] ?? [], $slug);
            $this->mapToOther($templateId, $profile['map_to_other'] ?? []);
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
        $columns = [
            'annual_fee_primary', 'annual_fee_supplementary', 'annual_spend_for_annual_fee_waiver',
            'foreign_fee_percent', 'lounge_visits_per_year', 'online_application', 'annual_fee_note',
            'welcome_offer', 'welcome_offer_until', 'info_source_url',
        ];

        foreach ($columns as $column) {
            if (array_key_exists($column, $profile) && property_exists($row, $column) && $row->{$column} === null) {
                $changes[$column] = $profile[$column];
            }
        }

        if (isset($changes['info_source_url']) && property_exists($row, 'info_checked_at') && $row->info_checked_at === null) {
            $changes['info_checked_at'] = self::CHECKED;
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

    /**
     * Nhóm TỰ ĐĂNG KÝ không có rule trong mẫu ⇒ `mcc-map-build` không ánh xạ. Thêm tay để
     * user chọn đúng danh mục không bị cảnh báo. Chỉ mã có trong MCC master; danh mục thiếu
     * (vd. `nha-thuoc` chỉ có trên DB live) bỏ qua.
     *
     * @param  array<string, array<int, string>>  $mccToSlugs
     */
    private function mapSelectable(int $templateId, array $mccToSlugs, string $slug): void
    {
        if ($mccToSlugs === []) {
            return;
        }

        $db = DB::connection($this->connection);
        $categoryIds = $db->table('credit_card_categories')->where('scope', 'system')
            ->whereIn('slug', array_merge(...array_values($mccToSlugs)))->pluck('id', 'slug');
        $known = $db->table('credit_card_mcc_codes')->whereIn('mcc', array_map('strval', array_keys($mccToSlugs)))->pluck('mcc')
            ->map(fn ($mcc): string => (string) $mcc)->flip();
        $note = $slug.': nhóm danh mục tự đăng ký (mẫu chỉ có nhóm mặc định).';

        foreach ($mccToSlugs as $mcc => $slugs) {
            $mcc = (string) $mcc;

            if (! isset($known[$mcc])) {
                continue;
            }

            $hasPrimary = $db->table('credit_card_policy_mcc_category_maps')
                ->where('policy_template_id', $templateId)->where('mcc', $mcc)->where('is_primary', true)->exists();

            foreach ($slugs as $categorySlug) {
                $categoryId = $categoryIds[$categorySlug] ?? null;

                if ($categoryId === null || $db->table('credit_card_policy_mcc_category_maps')
                    ->where('policy_template_id', $templateId)->where('mcc', $mcc)->where('category_id', $categoryId)->exists()) {
                    continue;
                }

                $db->table('credit_card_policy_mcc_category_maps')->insert([
                    'policy_template_id' => $templateId,
                    'mcc' => $mcc,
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
     * MCC trùng danh mục có rule nhưng thẻ KHÔNG hoàn (vd. đồ ăn nhanh 5814 với Signature)
     * ⇒ ánh xạ chính về "Chi tiêu khác" để đối chiếu MCC báo đổi danh mục.
     *
     * @param  array<string, string>  $codes  mcc ⇒ ghi chú
     */
    private function mapToOther(int $templateId, array $codes): void
    {
        if ($codes === []) {
            return;
        }

        $db = DB::connection($this->connection);
        $otherId = $db->table('credit_card_categories')->where('scope', 'system')
            ->where('slug', 'chi-tieu-khac')->value('id');

        if ($otherId === null) {
            return;
        }

        foreach ($codes as $mcc => $note) {
            $mcc = (string) $mcc;

            if (! $db->table('credit_card_mcc_codes')->where('mcc', $mcc)->exists()
                || $db->table('credit_card_policy_mcc_category_maps')->where('policy_template_id', $templateId)->where('mcc', $mcc)->exists()) {
                continue;
            }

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

    /**
     * "3501, 3502, …, 3546" ⇒ "3501–3546".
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
