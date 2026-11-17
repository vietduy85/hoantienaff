<?php

use App\Services\CreditCard\PolicyMccProfileService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * HỒ SƠ MCC cho các thẻ bổ sung ngày 16/11/2026 (additive, idempotent, có guard).
 *
 * Cùng quy tắc với `2026_11_15_000001_seed_new_card_mcc_profiles`:
 *   - Chỉ tạo khi template tồn tại và CHƯA có hồ sơ (không ghi đè hồ sơ admin đã sửa).
 *   - Chỉ ghi mã CÓ trong MCC master; mã tài liệu nêu nhưng master chưa có được ghi
 *     vào note hồ sơ (không tự tạo master).
 *   - Phí thường niên: chỉ điền khi nguồn chính thức nêu số; "miễn phí"/không rõ ⇒ NULL.
 * KHÔNG đụng engine cashback, blueprint hay dữ liệu thẻ người dùng.
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    /**
     * @return array<string, array<string, mixed>>
     */
    private function profiles(): array
    {
        // Techcombank Spark: 4 template (mỗi lựa chọn lĩnh vực) dùng chung nội dung hồ sơ.
        $spark = [
            'note' => 'Nguồn: Techcombank — "Thể lệ Chương trình Khách hàng Thân thiết Techcombank OneU" (PDF 12/09/2026; thẻ Spark áp dụng 01/05/2026–31/12/2026, ngân sách có hạn) và "Danh sách MCC áp dụng và loại trừ Spark" (cập nhật 15/10/2026). Khách hàng chọn 1 trong 5 lĩnh vực (đổi tối đa 1 lần/ngày): Du lịch 8%, Thời trang 8%, Giải trí 8%, Ẩm thực 2%, Tiêu dùng Online 2%; lĩnh vực không chọn và giao dịch khác 0,1%; tối đa 500.000 điểm/tháng (gồm thẻ phụ). Phí thường niên 699.000đ/năm (hiệu lực từ 15/11/2026), hoàn phí từ năm 2 khi tổng chi tiêu năm liền trước từ 120 triệu; Priority/Private miễn phí trọn đời.',
            'extra_note' => 'Danh sách MCC Du lịch còn liệt kê từng mã hãng hàng không 3000–3308. Danh sách Giải trí có ghi MCC 5815, 5816 nhưng hai mã này đồng thời nằm trong danh sách loại trừ của Spark ⇒ hồ sơ chỉ ghi ở phần loại trừ.',
            'annual_fee_primary' => '699000',
            'annual_spend_for_annual_fee_waiver' => '120000000',
            'included' => [
                ['category_name' => 'Du lịch', 'description' => '8% điểm khi khách hàng chọn lĩnh vực Du lịch: hãng hàng không, đại lý du lịch, khách sạn.', 'note' => 'Tối đa 500.000 điểm/tháng.', 'codes' => ['4511', '4722', '7011']],
                ['category_name' => 'Thời trang', 'description' => '8% điểm khi khách hàng chọn lĩnh vực Thời trang: quần áo, giày dép, phụ kiện, mỹ phẩm, trang sức.', 'note' => 'Tối đa 500.000 điểm/tháng.', 'codes' => ['5611', '5621', '5631', '5641', '5651', '5655', '5661', '5691', '5699', '5944', '5977']],
                ['category_name' => 'Giải trí', 'description' => '8% điểm khi khách hàng chọn lĩnh vực Giải trí: rạp phim, bán vé, bowling, bi-a, công viên, câu lạc bộ thể thao, golf, điểm tham quan, khu trò chơi, spa.', 'note' => 'Tối đa 500.000 điểm/tháng.', 'codes' => ['7832', '7922', '7841', '7032', '7933', '7911', '7033', '7932', '7996', '7997', '7992', '7941', '7929', '7991', '7998', '7994', '7993', '7298']],
                ['category_name' => 'Nhà hàng (Ẩm thực)', 'description' => '2% điểm khi khách hàng chọn lĩnh vực Ẩm thực.', 'note' => 'Tối đa 500.000 điểm/tháng.', 'codes' => ['5811', '5812', '5813', '5814']],
                ['category_name' => 'Tiêu dùng Online', 'description' => '2% điểm khi khách hàng chọn lĩnh vực Tiêu dùng Online. Xác định theo hình thức giao dịch trực tuyến, tài liệu không liệt kê mã MCC.', 'note' => 'Tối đa 500.000 điểm/tháng.', 'codes' => []],
                ['category_name' => 'Giao dịch khác', 'description' => '0,1% điểm cho lĩnh vực không được chọn và các giao dịch khác.', 'note' => null, 'codes' => []],
            ],
            'excluded' => [
                ['category_name' => 'Chuyển tiền, tiền mặt, tài chính', 'description' => 'Không tích điểm.', 'codes' => ['4829', '6050', '6051', '6010', '6011', '6530', '6211', '6538']],
                ['category_name' => 'Cờ bạc, cá cược', 'description' => 'Không tích điểm.', 'codes' => ['7801', '7802', '7995', '9754']],
                ['category_name' => 'Quảng cáo, dịch vụ kinh doanh, bất động sản', 'description' => 'Không tích điểm.', 'codes' => ['5960', '6513', '7311', '7999', '7399', '5966', '5967', '5968', '5969', '8999']],
                ['category_name' => 'Hàng số, game, giải trí số', 'description' => 'Không tích điểm.', 'codes' => ['5734', '5815', '5816', '5817', '5818', '4899', '5945']],
                ['category_name' => 'Hóa đơn, viễn thông', 'description' => 'Không tích điểm.', 'codes' => ['4900', '4814', '4816']],
                ['category_name' => 'Đá quý, sửa chữa điện tử, khác', 'description' => 'Không tích điểm.', 'codes' => ['5094', '7631', '5999']],
                ['category_name' => 'Loại hình giao dịch không tích điểm', 'description' => 'Nạp tiền vào ví điện tử (Paypal, Alipay, Google Wallet…), rút tiền mặt, các MCC bổ sung theo từng thời kỳ.', 'codes' => []],
            ],
        ];

        // BVBank: danh mục MCC hạn chế chung của thể lệ "Tích điểm ngay – Nhận quà mê say".
        $bvbankExcluded = [
            ['category_name' => 'Tài chính, chuyển tiền, tiền mặt', 'description' => 'MCC hạn chế — không tích điểm.', 'codes' => ['4829', '6010', '6011', '6012', '6050', '6051', '6211', '6529', '6530', '6532', '6533', '6536', '6537', '6538', '6540']],
            ['category_name' => 'Cờ bạc, cá cược', 'description' => 'MCC hạn chế — không tích điểm.', 'codes' => ['7800', '7801', '7802', '7995', '9754', '9406']],
            ['category_name' => 'Cơ quan nhà nước, thuế, từ thiện, tôn giáo', 'description' => 'MCC hạn chế — không tích điểm.', 'codes' => ['9211', '9222', '9223', '9311', '9399', '9402', '9405', '8398', '8661']],
            ['category_name' => 'Xăng dầu, hóa đơn, viễn thông', 'description' => 'MCC hạn chế — không tích điểm.', 'codes' => ['5541', '5542', '5983', '5172', '4900', '4814', '4816', '4899']],
            ['category_name' => 'Dịch vụ kinh doanh, quảng cáo, tiếp thị trực tiếp', 'description' => 'MCC hạn chế — không tích điểm.', 'codes' => ['7311', '7321', '7333', '7338', '7339', '7342', '7349', '7361', '7372', '7392', '7393', '7394', '7395', '7399', '7523', '7999', '8999', '5960', '5962', '5963', '5964', '5965', '5966', '5967', '5968', '5969', '6513']],
            ['category_name' => 'Hàng số, game, bán lẻ khác', 'description' => 'MCC hạn chế — không tích điểm.', 'codes' => ['5734', '5735', '5815', '5816', '5817', '5818', '5945', '5499', '5999', '5944', '5094', '7631']],
            ['category_name' => 'Loại hình giao dịch không tích điểm', 'description' => 'Rút/ứng tiền mặt, phí và lãi, đặt cọc/chuyển nhượng bất động sản, thanh toán hóa đơn điện/nước/viễn thông, quảng cáo trực tuyến, giao dịch qua ngân hàng số Digimi.', 'codes' => []],
        ];

        $hiPointExcluded = [
            ['category_name' => 'Loại hình giao dịch không tích điểm', 'description' => 'Rút/ứng trước tiền mặt, Tạm ứng linh hoạt, Trả góp 0% lãi suất, thanh toán hóa đơn qua dịch vụ Thanh toán hóa đơn qua Thẻ của Shinhan, phí, lãi, hoàn thuế, khoản nộp thanh toán sau ngày đến hạn.', 'codes' => []],
        ];
        $hiPointNote = 'Nguồn: Shinhan Việt Nam — "Điều khoản và điều kiện Chương trình Tích lũy Điểm thưởng Shinhan — Thẻ tín dụng Shinhan Hi-point" (PDF 07/01/2026) và trang sản phẩm. Điểm Đặc Biệt I/II chỉ áp dụng khi tổng chi tiêu kỳ sao kê từ 3.000.000đ; nếu không, mọi chi tiêu tính Điểm Cố Định. Mỗi giao dịch chỉ nhận một loại điểm theo thứ tự Đặc Biệt I → Đặc Biệt II → Cố Định. Đổi điểm thành tiền: tối thiểu 15.000 điểm = 15.000đ (1 điểm = 1đ). Đối tác Shinhan: Samsung Experience Store, Nguyễn Kim, Grab, Shopee, Vietnam Airlines, Agoda, Tous Les Jours, Paris Baguette (xác định theo MCC và Merchant ID). Phí thường niên: chưa xác minh trên biểu phí chính thức.';
        $hiPointPartner = ['category_name' => 'Đối tác Shinhan (Điểm Đặc Biệt I)', 'description' => '5% (50 điểm/1.000đ) tại Samsung Experience Store, Nguyễn Kim, Grab, Shopee, Vietnam Airlines, Agoda, Tous Les Jours, Paris Baguette. Xác định theo Merchant ID nên không gắn mã MCC.', 'note' => 'Tối đa 400.000 điểm/kỳ sao kê; cần tổng chi tiêu kỳ từ 3.000.000đ.', 'codes' => []];

        return [
            // -----------------------------------------------------------------
            // SACOMBANK TIKI PLATINUM — "Điều kiện và điều khoản hoàn tiền thẻ tín
            // dụng Sacombank Tiki Platinum". Phí thường niên: không nêu số ⇒ NULL.
            // -----------------------------------------------------------------
            'sacombank-tiki-platinum' => [
                'name' => 'Sacombank Tiki Platinum - Danh mục hoàn tiền (MCC)',
                'note' => 'Nguồn: Sacombank — "Điều kiện và điều khoản hoàn tiền thẻ tín dụng Sacombank Tiki Platinum". Tối đa 600.000đ/kỳ TBGD (7.200.000đ/năm), tối thiểu 10.000đ/kỳ. Hoàn 100% phí thường niên năm đầu (khách hàng lần đầu mở thẻ, chi tiêu từ 2 triệu tại Tiki/Ticketbox trong 30 ngày) và 20% phí năm 2–5 khi doanh số năm trước từ 12 triệu. Mức phí thường niên gốc không nêu trong tài liệu.',
                'included' => [
                    ['category_name' => 'Tiki, Ticketbox (thanh toán online)', 'description' => 'Thanh toán online trên website/ứng dụng Tiki và Ticketbox (không gồm thanh toán hóa đơn tại Tiki; không áp dụng khi thanh toán qua mPos/POS): 15% trong 180 ngày đầu kể từ kích hoạt thẻ, 10% từ ngày thứ 181.', 'note' => 'Dùng chung trần 600.000đ/kỳ.', 'codes' => []],
                    ['category_name' => 'Thanh toán online tại đơn vị khác', 'description' => 'Hoàn 3% giao dịch thanh toán online tại ĐVCNT khác (không phải Tiki và MCC đặc biệt). Xác định theo hình thức giao dịch.', 'note' => 'Dùng chung trần 600.000đ/kỳ.', 'codes' => []],
                    ['category_name' => 'Giao dịch khác', 'description' => 'Hoàn 0,5% các giao dịch còn lại (bao gồm MCC đặc biệt theo tổ chức thẻ).', 'note' => 'Dùng chung trần 600.000đ/kỳ.', 'codes' => []],
                ],
                'excluded' => [
                    ['category_name' => 'Chứng khoán, chuyển tiền, rút tiền mặt', 'description' => 'Không hoàn tiền.', 'codes' => ['6211', '4829', '6051', '6011']],
                    ['category_name' => 'Trang sức, thanh toán hóa đơn', 'description' => 'Không hoàn tiền.', 'codes' => ['5944', '4900']],
                    ['category_name' => 'Loại hình giao dịch không hoàn tiền', 'description' => 'Rút/ứng tiền mặt, nạp ví điện tử, phí và lệ phí, Facebook, iTunes, sòng bạc, cá cược, chứng khoán, giao dịch DCC (vd. Uber, Agoda), giao dịch hoàn trả/tranh chấp.', 'codes' => []],
                ],
            ],

            // -----------------------------------------------------------------
            // OCB iGEN MASTERCARD PLATINUM — Thể lệ bản 1.9 (01/06/2026–31/05/2027);
            // phí: trang sản phẩm OCB.
            // -----------------------------------------------------------------
            'ocb-igen-mastercard-platinum' => [
                'name' => 'OCB iGen Mastercard Platinum - Danh mục hoàn tiền (MCC)',
                'note' => 'Nguồn: OCB — "Thể lệ chương trình ưu đãi dành cho thẻ tín dụng quốc tế OCB iGen Mastercard Platinum" (bản cập nhật 1.9; 01/06/2026–31/05/2027; kỳ xét thưởng theo tháng dương lịch). Cần tổng chi tiêu hợp lệ từ 5 triệu/tháng. Mỗi giao dịch chỉ hoàn một lần theo tỷ lệ cao nhất. Phí thường niên: trang sản phẩm OCB (miễn năm đầu; hoàn phí từ năm 2 khi tổng giao dịch năm trước từ 60 triệu); phí thẻ phụ chưa tìm thấy.',
                'annual_fee_primary' => '999000',
                'annual_spend_for_annual_fee_waiver' => '60000000',
                'included' => [
                    ['category_name' => 'Thương mại điện tử: Shopee, TikTok Shop', 'description' => 'Tổng chi tiêu ≥30 triệu/tháng: hoàn 12%, tối đa 700.000đ; từ 5 đến dưới 30 triệu: 7%, tối đa 350.000đ. Xác định theo đơn vị (Shopee, TikTok Shop).', 'note' => 'Tổng hoàn tối đa 1.000.000đ (≥30 triệu) hoặc 500.000đ/tháng.', 'codes' => []],
                    ['category_name' => 'Giao dịch qua Apple Pay, Google Pay', 'description' => 'Hoàn 3%; tối đa 300.000đ (≥30 triệu) hoặc 150.000đ (5–<30 triệu). Xác định theo phương thức thanh toán, không theo MCC.', 'note' => 'Tổng hoàn tối đa 1.000.000đ hoặc 500.000đ/tháng.', 'codes' => []],
                ],
                'excluded' => [
                    ['category_name' => 'Cửa hàng thực phẩm/tạp hóa (MCC 5499)', 'description' => 'Không tính hoàn tiền, ngoại trừ GS25, Circle K, Family Mart, MiniStop, 7-Eleven, Cheers.', 'codes' => ['5499']],
                    ['category_name' => 'Loại hình giao dịch không hoàn tiền', 'description' => 'Rút tiền mặt, chuyển khoản, phí và lãi, nạp ví điện tử, trả góp hàng tháng, chuyển tiền trên trang TMĐT, lệnh chuyển tiền, séc du lịch, game, cá cược, xổ số, chuyển đổi ngoại tệ, chứng khoán/ngoại hối, quảng cáo, thanh toán hóa đơn, giao dịch trên OCB OMNI, nhiên liệu, dịch vụ công.', 'codes' => []],
                ],
            ],

            // -----------------------------------------------------------------
            // OCB MASTERCARD LIFESTYLE — Thể lệ bản cập nhật 11/11/2026
            // (01/06/2026–31/05/2027), Phụ lục "Danh mục mã ngành hoàn tiền".
            // -----------------------------------------------------------------
            'ocb-mastercard-lifestyle' => [
                'name' => 'OCB Mastercard Lifestyle - Danh mục hoàn tiền (MCC)',
                'note' => 'Nguồn: OCB — "Thể lệ chương trình ưu đãi dành cho thẻ tín dụng quốc tế OCB Mastercard Lifestyle" (bản cập nhật 11/11/2026; 01/06/2026–31/05/2027; kỳ xét thưởng theo tháng dương lịch) và Phụ lục danh mục mã ngành hoàn tiền (bổ sung mã mới từ 11/11/2026). Điều kiện: tối thiểu 7 giao dịch hợp lệ/tháng. Phí thường niên thẻ chính 399.000đ (trang sản phẩm); thẻ phụ miễn phí với thẻ phát hành từ 01/01/2025.',
                'annual_fee_primary' => '399000',
                'included' => [
                    ['category_name' => 'Giải trí', 'description' => 'Xem phim, nghe nhạc, Ticketbox, biểu diễn âm nhạc, kịch, trò chơi trực tuyến, truyện, triển lãm; công viên giải trí & điểm tham quan; hoạt động vui chơi (bowling, khu trò chơi điện tử…). Tổng chi tiêu ≥30 triệu/tháng: 15%, tối đa 1.200.000đ; dưới 30 triệu: 7%, tối đa 600.000đ.', 'note' => 'Tổng hoàn tối đa 1.500.000đ (≥30 triệu) hoặc 700.000đ/tháng.', 'codes' => ['4899', '5815', '5816', '5817', '5818', '7841', '7832', '7922', '7829', '7996', '7999', '7991', '7998', '7929', '7933', '7932', '7994', '5945']],
                    ['category_name' => 'Làm đẹp & Chăm sóc cá nhân — Spa, Gym, Pilates', 'description' => 'Chăm sóc sắc đẹp, chăm sóc cơ thể và rèn luyện thể chất. ≥30 triệu/tháng: 7%, tối đa 300.000đ; dưới 30 triệu: 3%, tối đa 150.000đ (dùng chung với nhóm mua sắm thời trang, mỹ phẩm).', 'note' => 'MCC 7997 chỉ áp dụng cho Gym, Fitness, Yoga, Pilates.', 'codes' => ['7911', '5941', '7997', '7298', '7297', '5698', '7230']],
                    ['category_name' => 'Làm đẹp & Chăm sóc cá nhân — Mua sắm thời trang, mỹ phẩm', 'description' => '≥30 triệu/tháng: 7%, tối đa 300.000đ; dưới 30 triệu: 3%, tối đa 150.000đ (dùng chung với nhóm Spa, Gym, Pilates).', 'note' => null, 'codes' => ['5977', '5611', '5691', '5641', '5651', '5661', '5621', '5631', '5137', '5699', '5948', '5949', '5931', '5139', '5681', '5655', '5697']],
                ],
                'excluded' => [
                    ['category_name' => 'Cửa hàng thực phẩm/tạp hóa (MCC 5499)', 'description' => 'Không tính hoàn tiền, ngoại trừ GS25, Circle K, Family Mart, MiniStop, 7-Eleven, Cheers.', 'codes' => ['5499']],
                    ['category_name' => 'Loại hình giao dịch không hoàn tiền', 'description' => 'Rút tiền mặt, chuyển khoản, phí và lãi, nạp ví điện tử, trả góp hàng tháng, chuyển tiền trên trang TMĐT, lệnh chuyển tiền, séc du lịch, cá cược, xổ số, chuyển đổi ngoại tệ, chứng khoán/ngoại hối, quảng cáo, thanh toán hóa đơn, giao dịch trên OCB OMNI, nhiên liệu, dịch vụ công.', 'codes' => []],
                ],
            ],

            'techcombank-spark-du-lich' => ['name' => 'Techcombank Spark (Du lịch) - Danh mục tích điểm (MCC)'] + $spark,
            'techcombank-spark-thoi-trang' => ['name' => 'Techcombank Spark (Thời trang) - Danh mục tích điểm (MCC)'] + $spark,
            'techcombank-spark-am-thuc' => ['name' => 'Techcombank Spark (Ẩm thực) - Danh mục tích điểm (MCC)'] + $spark,
            'techcombank-spark-online' => ['name' => 'Techcombank Spark (Online) - Danh mục tích điểm (MCC)'] + $spark,

            // -----------------------------------------------------------------
            // BVBANK VISA MS. / JCB MS. — Thể lệ "Tích điểm ngay – Nhận quà mê say"
            // (22/09/2026–31/12/2026); phí: "Biểu phí, lãi suất thẻ tín dụng
            // BVBank" (áp dụng từ 11/10/2026).
            // -----------------------------------------------------------------
            'bvbank-visa-ms' => [
                'name' => 'BVBank Visa Ms. - Danh mục tích điểm (MCC)',
                'note' => 'Nguồn: BVBank — Thể lệ chương trình khuyến mãi "Tích điểm ngay – Nhận quà mê say" (22/09/2026–31/12/2026), mục 6.2.2.5 và Phụ lục 1 – Danh mục MCC hạn chế. 1 điểm = 1đ; chỉ tích điểm khi tổng doanh số từ 3 triệu/tháng. Phí thường niên: Biểu phí thẻ tín dụng BVBank (áp dụng từ 11/10/2026); miễn phí trọn đời khi đạt doanh số (năm 1: chi tiêu từ 5 triệu trong 60 ngày; từ năm 2: tổng chi tiêu năm trước từ 100 triệu).',
                'annual_fee_primary' => '499000',
                'annual_spend_for_annual_fee_waiver' => '100000000',
                'included' => [
                    ['category_name' => 'Shopee, TikTok Shop, Lazada', 'description' => 'Tổng chi tiêu từ 15 triệu/tháng: 5% (tối đa 200.000 điểm); dưới 15 triệu: 2% (tối đa 100.000 điểm). Xác định theo đơn vị.', 'note' => null, 'codes' => []],
                    ['category_name' => 'Giao dịch trực tuyến khác', 'description' => '0,5% (tối đa 200.000 điểm khi từ 15 triệu/tháng; 100.000 điểm khi dưới 15 triệu). Xác định theo hình thức giao dịch.', 'note' => null, 'codes' => []],
                    ['category_name' => 'Metro Hồ Chí Minh', 'description' => 'Tích điểm 100% giá trị giao dịch tại Metro Hồ Chí Minh: tối đa 100.000 điểm/tháng (từ 15 triệu) hoặc 50.000 điểm/tháng.', 'note' => null, 'codes' => []],
                ],
                'excluded' => $bvbankExcluded,
            ],
            'bvbank-jcb-ms' => [
                'name' => 'BVBank JCB Ms. - Danh mục tích điểm (MCC)',
                'note' => 'Nguồn: BVBank — Thể lệ chương trình khuyến mãi "Tích điểm ngay – Nhận quà mê say" (22/09/2026–31/12/2026), mục 6.2.2.6 và Phụ lục 1 – Danh mục MCC hạn chế. 1 điểm = 1đ; chỉ tích điểm khi tổng doanh số từ 3 triệu/tháng. Phí thường niên: Biểu phí thẻ tín dụng BVBank (áp dụng từ 11/10/2026).',
                'annual_fee_primary' => '299000',
                'included' => [
                    ['category_name' => 'Lazada, Shopee, Tiki', 'description' => 'Tích 1% giá trị giao dịch tại các trang TMĐT Lazada, Shopee, Tiki. Xác định theo đơn vị.', 'note' => 'Tối đa 100.000 điểm/tháng.', 'codes' => []],
                    ['category_name' => 'Cửa hàng mỹ phẩm', 'description' => 'Tích 2% giá trị giao dịch tại cửa hàng mỹ phẩm.', 'note' => 'Tối đa 200.000 điểm/tháng.', 'codes' => ['5977']],
                ],
                'excluded' => $bvbankExcluded,
            ],

            // -----------------------------------------------------------------
            // SHINHAN VISA HI-POINT — T&C chương trình tích điểm (PDF 07/01/2026).
            // -----------------------------------------------------------------
            'shinhan-visa-hi-point-chuan' => [
                'name' => 'Shinhan Visa Hi-Point Chuẩn - Danh mục tích điểm (MCC)',
                'note' => $hiPointNote,
                'included' => [
                    $hiPointPartner,
                    ['category_name' => 'Siêu thị, cửa hàng tiện lợi (Điểm Đặc Biệt II)', 'description' => '1% (10 điểm/1.000đ).', 'note' => 'Tối đa 200.000 điểm/kỳ sao kê; cần tổng chi tiêu kỳ từ 3.000.000đ.', 'codes' => ['5411']],
                    ['category_name' => 'Mọi chi tiêu khác (Điểm Cố Định)', 'description' => '0,3% (3 điểm/1.000đ), không giới hạn, không yêu cầu chi tiêu tối thiểu.', 'note' => null, 'codes' => []],
                ],
                'excluded' => $hiPointExcluded,
            ],
            'shinhan-visa-hi-point-vang' => [
                'name' => 'Shinhan Visa Hi-Point Vàng - Danh mục tích điểm (MCC)',
                'note' => $hiPointNote,
                'included' => [
                    $hiPointPartner,
                    ['category_name' => 'Siêu thị, cửa hàng tiện lợi (Điểm Đặc Biệt II)', 'description' => '1% (10 điểm/1.000đ).', 'note' => 'Tối đa 200.000 điểm/kỳ sao kê (dùng chung với ẩm thực); cần tổng chi tiêu kỳ từ 3.000.000đ.', 'codes' => ['5411']],
                    ['category_name' => 'Nhà hàng ăn uống (Điểm Đặc Biệt II)', 'description' => '1% (10 điểm/1.000đ).', 'note' => 'Tối đa 200.000 điểm/kỳ sao kê (dùng chung với siêu thị).', 'codes' => ['5812', '5813', '5814']],
                    ['category_name' => 'Mọi chi tiêu khác (Điểm Cố Định)', 'description' => '0,3% (3 điểm/1.000đ), không giới hạn, không yêu cầu chi tiêu tối thiểu.', 'note' => null, 'codes' => []],
                ],
                'excluded' => $hiPointExcluded,
            ],
            'shinhan-visa-hi-point-bach-kim' => [
                'name' => 'Shinhan Visa Hi-Point Bạch Kim - Danh mục tích điểm (MCC)',
                'note' => $hiPointNote,
                'included' => [
                    $hiPointPartner,
                    ['category_name' => 'Siêu thị, cửa hàng tiện lợi (Điểm Đặc Biệt II)', 'description' => '2% (20 điểm/1.000đ).', 'note' => 'Tối đa 200.000 điểm/kỳ sao kê (dùng chung với ẩm thực, quốc tế); cần tổng chi tiêu kỳ từ 3.000.000đ.', 'codes' => ['5411']],
                    ['category_name' => 'Nhà hàng ăn uống (Điểm Đặc Biệt II)', 'description' => '2% (20 điểm/1.000đ).', 'note' => 'Dùng chung trần 200.000 điểm/kỳ.', 'codes' => ['5812', '5813', '5814']],
                    ['category_name' => 'Chi tiêu quốc tế (Điểm Đặc Biệt II)', 'description' => '2% cho chi tiêu thanh toán bằng ngoại tệ trong nước, nước ngoài hoặc trực tuyến. Xác định theo loại tiền, không theo MCC.', 'note' => 'Dùng chung trần 200.000 điểm/kỳ.', 'codes' => []],
                    ['category_name' => 'Mọi chi tiêu khác (Điểm Cố Định)', 'description' => '0,4% (4 điểm/1.000đ), không giới hạn, không yêu cầu chi tiêu tối thiểu.', 'note' => null, 'codes' => []],
                ],
                'excluded' => $hiPointExcluded,
            ],
        ];
    }

    public function up(): void
    {
        foreach ($this->profiles() as $slug => $profile) {
            $this->seedProfile($slug, $profile);
        }
    }

    /**
     * @param  array<string, mixed>  $profile
     */
    private function seedProfile(string $slug, array $profile): void
    {
        $connection = DB::connection($this->connection);

        $templateId = $connection->table('credit_card_policy_templates')
            ->where('slug', $slug)
            ->orderBy('id')
            ->value('id');

        if ($templateId === null) {
            return;
        }

        if ($connection->table('credit_card_policy_mcc_profiles')->where('policy_template_id', $templateId)->exists()) {
            return;
        }

        $codes = [];

        foreach (['included', 'excluded'] as $type) {
            foreach ($profile[$type] as $row) {
                foreach ($row['codes'] as $code) {
                    $codes[] = $code;
                }
            }
        }

        $codes = array_values(array_unique($codes));

        $existing = $connection->table('credit_card_mcc_codes')
            ->whereIn('mcc', $codes)
            ->pluck('mcc')
            ->map(fn ($mcc): string => (string) $mcc)
            ->all();

        $missing = array_values(array_diff($codes, $existing));
        $note = $profile['note'];

        if ($missing !== []) {
            $note .= ' Mã MCC tài liệu có nêu nhưng CHƯA có trong MCC master (chưa ghi vào hồ sơ): '.implode(', ', $missing).'.';
        }

        if (! empty($profile['extra_note'])) {
            $note .= ' '.$profile['extra_note'];
        }

        $normalize = fn (array $row): array => [
            'category_name' => $row['category_name'],
            'description' => $row['description'] ?? null,
            'note' => $row['note'] ?? null,
            'codes' => array_values(array_intersect($row['codes'], $existing)),
        ];

        app(PolicyMccProfileService::class)->create([
            'policy_template_id' => (int) $templateId,
            'name' => $profile['name'],
            'note' => $note,
            'annual_fee_primary' => $profile['annual_fee_primary'] ?? null,
            'annual_fee_supplementary' => $profile['annual_fee_supplementary'] ?? null,
            'annual_spend_for_annual_fee_waiver' => $profile['annual_spend_for_annual_fee_waiver'] ?? null,
            'included' => array_map($normalize, $profile['included']),
            'excluded' => array_map($normalize, $profile['excluded']),
        ], [], null);
    }

    public function down(): void
    {
        // Không xoá dữ liệu người dùng đã chỉnh: hạ cấp schema KHÔNG gỡ hồ sơ.
    }
};
