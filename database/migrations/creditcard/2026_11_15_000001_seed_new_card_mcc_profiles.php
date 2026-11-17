<?php

use App\Services\CreditCard\PolicyMccProfileService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * HỒ SƠ MCC cho các thẻ mới bổ sung ngày 15/11/2026 (additive, idempotent, có guard).
 *
 * Mỗi mục trong `profiles()` được khoá theo SLUG template hệ thống và chỉ dùng số
 * liệu trích từ tài liệu CHÍNH THỨC của ngân hàng (xem `note` từng hồ sơ). Quy tắc:
 *   - Chỉ tạo khi template tồn tại và CHƯA có hồ sơ (không ghi đè hồ sơ admin đã sửa).
 *   - Mọi mã included phải CÓ trong MCC master; thiếu mã nào thì bỏ qua cả hồ sơ
 *     (không tự tạo master, không tạo hồ sơ dở dang).
 *   - Phí thường niên: chỉ điền khi biểu phí chính thức nêu số; "miễn phí" ⇒ NULL
 *     (không điền 0); nhiều hạng ⇒ NULL.
 * Trên schema rỗng (vd test `:memory:`) mọi thao tác bị bỏ qua. KHÔNG đụng engine
 * cashback, blueprint hay dữ liệu thẻ người dùng.
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    /**
     * @return array<string, array<string, mixed>>
     */
    private function profiles(): array
    {
        return [
            // -----------------------------------------------------------------
            // HSBC LIVE+ — "Terms and Conditions of HSBC Live+ Credit Card"
            // (hiệu lực 06/03/2026), Addendum Table 1; phí: "Biểu phí dịch vụ
            // tài chính cá nhân" HSBC (hiệu lực 01/09/2026), mục F.
            // -----------------------------------------------------------------
            'hsbc-live-plus' => [
                'name' => 'HSBC Live+ - Danh mục hoàn tiền (MCC)',
                'note' => 'Nguồn: HSBC Việt Nam — "Terms and Conditions of HSBC Live+ Credit Card" (hiệu lực từ 06/03/2026), Addendum — Table 1: Cashback rates and limits. Trần 200.000đ/tháng tính theo THÁNG DƯƠNG LỊCH, dùng chung cho nhóm Ăn uống và Mua sắm. Phí thường niên: Biểu phí dịch vụ tài chính cá nhân HSBC (hiệu lực 01/09/2026), mục F. Mã ngành hàng (MCC) do tổ chức phát hành thẻ quy định.',
                // Thẻ chính 880.000đ/năm (năm đầu và từ năm 2). Thẻ phụ "Miễn phí" ⇒ NULL.
                'annual_fee_primary' => '880000',
                'annual_fee_supplementary' => null,
                'annual_spend_for_annual_fee_waiver' => null,
                'document' => ['hsbc-live-plus-terms-en.pdf', 'application/pdf'],
                'included' => [
                    [
                        'category_name' => 'Ăn uống (Food & Beverage)',
                        'description' => '6% cho giao dịch Ăn uống. Hoàn thêm 2% (tổng 8%) khi Chủ Thẻ có Tài Khoản Nhận Lương và Giao Dịch Lương Chuyển Khoản Hợp Lệ từ 10.000.000đ/tháng.',
                        'note' => 'Trần hoàn tiền 200.000đ/tháng (theo tháng dương lịch), dùng chung với nhóm Mua sắm.',
                        'codes' => ['5812', '5813', '5814'],
                    ],
                    [
                        'category_name' => 'Mua sắm (Shopping)',
                        'description' => '6% cho giao dịch Mua sắm. Hoàn thêm 2% (tổng 8%) khi Chủ Thẻ có Tài Khoản Nhận Lương và Giao Dịch Lương Chuyển Khoản Hợp Lệ từ 10.000.000đ/tháng.',
                        'note' => 'Trần hoàn tiền 200.000đ/tháng (theo tháng dương lịch), dùng chung với nhóm Ăn uống.',
                        'codes' => ['5137', '5262', '5311', '5399', '5611', '5621', '5651', '5655', '5661', '5691', '5948', '5977', '4812'],
                    ],
                    [
                        'category_name' => 'Giải trí (Entertainment)',
                        'description' => 'Hoàn 1% cho giao dịch thuộc danh mục Giải trí.',
                        'note' => 'Không giới hạn số tiền hoàn.',
                        'codes' => ['4899', '5735', '5815', '5817', '5818', '7829', '7832', '7841'],
                    ],
                    [
                        'category_name' => 'Khác',
                        'description' => 'Mọi Giao Dịch Hợp Lệ khác không thuộc các danh mục nêu trên: hoàn 0,3%. Tài liệu không liệt kê mã MCC cho nhóm này.',
                        'note' => null,
                        'codes' => [],
                    ],
                ],
                'excluded' => [
                    ['category_name' => 'Siêu thị và cửa hàng tạp hóa (MCC 5411)', 'description' => 'Giao dịch Grocery Stores and Supermarkets không được hoàn tiền.', 'codes' => ['5411']],
                    ['category_name' => 'Vận tải hành khách nội đô, phà (MCC 4111)', 'description' => 'Local and Suburban Commuter Passenger Transportation, including Ferries.', 'codes' => ['4111']],
                    ['category_name' => 'Tổ chức tài chính, thanh toán nợ (MCC 6012)', 'description' => 'Giao dịch liên quan tổ chức tài chính, thanh toán nợ.', 'codes' => ['6012']],
                    ['category_name' => 'Sòng bạc trực tuyến (MCC 7801)', 'description' => 'Giao dịch liên quan sòng bạc trực tuyến.', 'codes' => ['7801']],
                    ['category_name' => 'Rút tiền mặt', 'description' => 'Giao dịch rút tiền mặt.', 'codes' => []],
                    ['category_name' => 'Phí và lãi', 'description' => 'Bao gồm lãi suất, phí chậm thanh toán, phí phát hành, phí thường niên.', 'codes' => []],
                    ['category_name' => 'Chuyển đổi dư nợ và trả góp', 'description' => 'Chương trình Chuyển Đổi Dư Nợ (Balance Conversion) và Trả Góp.', 'codes' => []],
                    ['category_name' => 'Chuyển khoản số dư', 'description' => 'Giao dịch chuyển khoản số dư (Balance transfer).', 'codes' => []],
                    ['category_name' => 'Mua bán chứng khoán, ngoại hối', 'description' => 'Giao dịch liên quan mua bán chứng khoán, ngoại hối.', 'codes' => []],
                    ['category_name' => 'Chuyển tiền trên các trang điện tử', 'description' => 'Ví dụ PayPal, Skrill.', 'codes' => []],
                    ['category_name' => 'Nạp tiền vào thẻ thanh toán trước', 'description' => 'Giao dịch nạp tiền vào thẻ trả trước.', 'codes' => []],
                    ['category_name' => 'Giao dịch tương tự tiền mặt (quasi-cash)', 'description' => 'Bao gồm lệnh chuyển tiền, séc du lịch, game, đánh cược, xổ số.', 'codes' => []],
                    ['category_name' => 'Chuyển đổi ngoại tệ', 'description' => 'Ví dụ giao dịch trên Forex.com.', 'codes' => []],
                    ['category_name' => 'Ví điện tử', 'description' => 'Bao gồm VTC Pay, Zalo Pay, Ngân Lượng, Alepay, MoMo, VNPay.', 'codes' => []],
                    ['category_name' => 'Thanh toán hóa đơn trực tuyến qua HSBC', 'description' => 'Thanh toán hóa đơn trên Internet Banking và ứng dụng HSBC Mobile Banking.', 'codes' => []],
                ],
            ],

            // -----------------------------------------------------------------
            // ACB VISA SIGNATURE / PRIVILEGE VISA SIGNATURE — "Thể lệ chương
            // trình dành cho chủ thẻ tín dụng ACB Privilege Visa Signature và
            // ACB Visa Signature" (01/04/2026 – 31/03/2027), mục 4, 7.3.2, 7.3.3, 11.
            // Phí: hai hạng KHÁC phí (Privilege 1.900.000 chính/miễn phí thẻ phụ;
            // Visa Signature 1.900.000 chính/950.000 phụ) ⇒ hồ sơ dùng chung nên
            // để NULL (quy tắc "phụ thuộc hạng").
            // -----------------------------------------------------------------
            'acb-visa-signature' => [
                'name' => 'ACB Visa Signature - Danh mục tích điểm (MCC)',
                'note' => 'Nguồn: ACB — "Thể lệ chương trình dành cho chủ thẻ tín dụng ACB Privilege Visa Signature và ACB Visa Signature" (01/04/2026–31/03/2027; ngân sách có hạn nên có thể kết thúc sớm). Tích điểm ACB Rewards, 01 điểm = 01 VND. Phí thường niên khác nhau theo hạng (Privilege/Visa Signature) nên không ghi một mức chung.',
                'extra_note' => 'Thể lệ liệt kê từng mã hãng hàng không 3000–3299 và khách sạn 3501–3799 (MCC master chưa có các dải này).',
                'document' => null,
                'included' => [
                    ['category_name' => 'Nhà hàng, địa điểm ăn uống', 'description' => 'Mỗi 1.000 VND chi tiêu tích lũy 50 điểm ACB Rewards (5%).', 'note' => 'Tối đa 500.000 điểm ACB Rewards mỗi tháng (dùng chung với vé máy bay, khách sạn, đại lý du lịch).', 'codes' => ['5812', '5814']],
                    ['category_name' => 'Đại lý du lịch', 'description' => 'Mỗi 1.000 VND chi tiêu tích lũy 50 điểm ACB Rewards (5%).', 'note' => 'Tối đa 500.000 điểm ACB Rewards mỗi tháng (dùng chung).', 'codes' => ['4722']],
                    ['category_name' => 'Vé máy bay', 'description' => 'Mỗi 1.000 VND chi tiêu tích lũy 50 điểm ACB Rewards (5%). Thể lệ còn liệt kê các mã hãng hàng không 3000–3299.', 'note' => 'Tối đa 500.000 điểm ACB Rewards mỗi tháng (dùng chung).', 'codes' => ['4511']],
                    ['category_name' => 'Phòng khách sạn', 'description' => 'Mỗi 1.000 VND chi tiêu tích lũy 50 điểm ACB Rewards (5%). Thể lệ còn liệt kê các mã khách sạn 3501–3799.', 'note' => 'Tối đa 500.000 điểm ACB Rewards mỗi tháng (dùng chung).', 'codes' => ['7011']],
                    ['category_name' => 'Chi tiêu khác', 'description' => 'Mỗi 1.000 VND chi tiêu tích lũy 10 điểm ACB Rewards (1%), không giới hạn điểm tích. Tài liệu không liệt kê mã MCC cho nhóm này.', 'note' => null, 'codes' => []],
                ],
                'excluded' => [
                    ['category_name' => 'Chuyển tiền, tiền mặt, tài chính', 'description' => 'Không tích điểm: dịch vụ chuyển tiền, rút/ứng tiền mặt, môi giới chứng khoán, nạp tiền/thẻ lưu trữ giá trị, MoneySend.', 'codes' => ['4829', '6050', '6051', '6010', '6011', '6012', '6530', '6211', '6538', '6540', '6529', '6532', '6533', '6536', '6537']],
                    ['category_name' => 'Cờ bạc, cá cược', 'description' => 'Không tích điểm: sòng bạc, đua ngựa/chó, trò chơi đặt cược.', 'codes' => ['7800', '7801', '7802', '7994', '7995', '9754']],
                    ['category_name' => 'Xăng dầu, hóa đơn, viễn thông', 'description' => 'Không tích điểm: cửa hàng xăng dầu, trụ bơm tự động, điện nước gas, viễn thông, mạng thông tin.', 'codes' => ['5541', '5542', '4900', '4814', '4816']],
                    ['category_name' => 'Quảng cáo, dịch vụ kinh doanh', 'description' => 'Không tích điểm: quảng cáo, tiếp thị trực tiếp, dịch vụ kinh doanh.', 'codes' => ['5960', '7311', '7999', '7399', '7333', '5968', '5969', '8999']],
                    ['category_name' => 'Hàng số, game, giải trí số', 'description' => 'Không tích điểm: hàng hóa/dịch vụ kỹ thuật số, game.', 'codes' => ['5734', '5735', '5815', '5816', '5817', '5818', '4899', '5945']],
                    ['category_name' => 'Trang sức, sửa chữa điện tử, bất động sản, khác', 'description' => 'Không tích điểm: trang sức, đá quý/đồng hồ, sửa chữa điện tử, môi giới/cho thuê bất động sản, phân phối hàng hóa.', 'codes' => ['5944', '5094', '7631', '6513', '5999']],
                    ['category_name' => 'Loại hình giao dịch không tích điểm', 'description' => 'Rút/ứng tiền mặt, nạp tiền (top up) tại PayPal, Alipay, Google Wallet…, thanh toán phí/lệ phí thẻ, hóa đơn, Facebook/Google, iTunes, sòng bạc.', 'codes' => []],
                ],
            ],

            // -----------------------------------------------------------------
            // MB JCB CLASSIC / GOLD / MODERN YOUTH — "Thông báo cập nhật đặc quyền
            // bộ 03 thẻ MB JCB" (đăng 02/10/2026; thẻ tín dụng áp dụng từ
            // 09/10/2026 đến khi có thông báo thay thế). Phí: chỉ có trên trang
            // blog của MB (không phải biểu phí chính thức) ⇒ để NULL.
            // -----------------------------------------------------------------
            'mb-jcb-classic-gold' => [
                'name' => 'MB JCB Classic/Gold/Modern Youth - Danh mục hoàn tiền (MCC)',
                'note' => 'Nguồn: MB — "Thông báo cập nhật đặc quyền bộ 03 thẻ MB JCB" (đăng 02/10/2026; thẻ tín dụng áp dụng từ 09/10/2026 cho tới khi có thông báo thay thế). Điều kiện: doanh số giao dịch lĩnh vực khác từ 500.000đ/kỳ sao kê; tổng hoàn tối đa 200.000đ/kỳ sao kê. Nhóm di chuyển (Grab, Green SM, Be Group) MB xác định theo tên đơn vị, không công bố mã MCC. Phí thường niên: chưa có biểu phí chính thức đã xác minh.',
                'document' => null,
                'included' => [
                    ['category_name' => 'Dịch vụ trả phí hàng kỳ: Google Store, Apple Billing, công cụ AI', 'description' => 'Hoàn 10% các dịch vụ trả phí hàng kỳ tại Google Store, Apple Billing và các công cụ AI (MCC 5734).', 'note' => 'Tối đa 100.000đ/kỳ sao kê; tổng hai nhóm tối đa 200.000đ/kỳ. Cần doanh số lĩnh vực khác từ 500.000đ.', 'codes' => ['5734']],
                    ['category_name' => 'Di chuyển: Grab, Green SM, Be Group', 'description' => 'Hoàn 10% di chuyển tại Grab, Green SM và Be Group. Chưa có thông tin mã MCC (MB xác định theo đơn vị).', 'note' => 'Tối đa 100.000đ/kỳ sao kê; tổng hai nhóm tối đa 200.000đ/kỳ. Cần doanh số lĩnh vực khác từ 500.000đ.', 'codes' => []],
                ],
                'excluded' => [
                    ['category_name' => 'MCC loại khỏi doanh số "lĩnh vực khác" (vận tải)', 'description' => 'Không tính vào điều kiện doanh số 500.000đ.', 'codes' => ['4111', '4131', '4789']],
                    ['category_name' => 'MCC loại khỏi doanh số "lĩnh vực khác" (tiền mặt, tài chính)', 'description' => 'Không tính vào điều kiện doanh số 500.000đ.', 'codes' => ['4829', '6011', '6051', '6211']],
                    ['category_name' => 'MCC loại khỏi doanh số "lĩnh vực khác" (tiện ích, xăng dầu)', 'description' => 'Không tính vào điều kiện doanh số 500.000đ.', 'codes' => ['4900', '5499', '5541', '5542']],
                    ['category_name' => 'MCC loại khỏi doanh số "lĩnh vực khác" (dịch vụ, cờ bạc)', 'description' => 'Không tính vào điều kiện doanh số 500.000đ.', 'codes' => ['5968', '7311', '7801', '7995']],
                ],
            ],

            // -----------------------------------------------------------------
            // TECHCOMBANK EVERYDAY — "Thể lệ Chương trình Khách hàng Thân thiết
            // Techcombank OneU" (PDF 12/09/2026), danh sách MCC loại trừ của thẻ
            // Everyday; phí: trang sản phẩm Everyday. Phí thẻ phụ: chưa tìm thấy.
            // -----------------------------------------------------------------
            'techcombank-everyday' => [
                'name' => 'Techcombank Everyday - Danh mục tích điểm (MCC)',
                'note' => 'Nguồn: Techcombank — "Thể lệ Chương trình Khách hàng Thân thiết Techcombank OneU" (PDF 12/09/2026) và danh sách MCC loại trừ của thẻ Everyday. Áp dụng 01/05/2026–31/12/2026, ngân sách có hạn nên có thể kết thúc sớm. Tích điểm theo thể lệ "1 điểm thưởng tương ứng 1 VNĐ". Thể lệ không công bố danh sách MCC "áp dụng": nhóm hoàn tiền xác định theo hình thức giao dịch (online nội địa/quốc tế), nên không gắn mã. Phí thường niên: trang sản phẩm; phí thẻ phụ chưa tìm thấy.',
                'annual_fee_primary' => '599000',
                'annual_spend_for_annual_fee_waiver' => '120000000',
                'document' => null,
                'included' => [
                    ['category_name' => 'Tiêu dùng online quốc tế', 'description' => 'Số điểm tương ứng 8% giá trị giao dịch với các giao dịch tiêu dùng online quốc tế (giao dịch từ 200.000đ). Chưa có thông tin mã MCC.', 'note' => 'Trần cơ bản 500.000 điểm/tháng. Tổng chi tiêu hợp lệ từ 15 triệu/tháng: thưởng thêm đúng số điểm đã tích (trần 500.000 điểm; từ 30 triệu: 700.000 điểm).', 'codes' => []],
                    ['category_name' => 'Tiêu dùng online nội địa', 'description' => 'Số điểm tương ứng 5% giá trị giao dịch với các giao dịch tiêu dùng online nội địa (giao dịch từ 200.000đ). Chưa có thông tin mã MCC.', 'note' => 'Trần cơ bản 500.000 điểm/tháng. Tổng chi tiêu hợp lệ từ 15 triệu/tháng: thưởng thêm đúng số điểm đã tích (trần 500.000 điểm; từ 30 triệu: 700.000 điểm).', 'codes' => []],
                ],
                'excluded' => [
                    ['category_name' => 'Chuyển tiền, tiền mặt, tài chính', 'description' => 'Không tích điểm.', 'codes' => ['4829', '6050', '6051', '6010', '6011', '6530', '6211', '6538']],
                    ['category_name' => 'Cờ bạc, cá cược', 'description' => 'Không tích điểm.', 'codes' => ['7801', '7802', '7995', '9754']],
                    ['category_name' => 'Quảng cáo, dịch vụ kinh doanh, bất động sản', 'description' => 'Không tích điểm.', 'codes' => ['5960', '6513', '7311', '7999', '7399', '5968', '5969', '5966', '5967', '8999']],
                    ['category_name' => 'Hàng số, game, giải trí số', 'description' => 'Không tích điểm.', 'codes' => ['5734', '5735', '5815', '5816', '5817', '5818', '4899', '5945']],
                    ['category_name' => 'Hóa đơn, viễn thông', 'description' => 'Không tích điểm.', 'codes' => ['4900', '4814', '4816']],
                    ['category_name' => 'Trang sức, sửa chữa điện tử, khác', 'description' => 'Không tích điểm.', 'codes' => ['5944', '5094', '7631', '5999']],
                    ['category_name' => 'Loại hình giao dịch không tích điểm', 'description' => 'Nạp ví điện tử, rút tiền mặt và các MCC bổ sung theo từng thời kỳ.', 'codes' => []],
                ],
            ],

            // -----------------------------------------------------------------
            // TECHCOMBANK VISA SIGNATURE — cùng thể lệ OneU (PDF 12/09/2026) +
            // "Danh sách MCC áp dụng và loại trừ" (DS-MCC-songngu-0107.pdf).
            // -----------------------------------------------------------------
            'techcombank-visa-signature' => [
                'name' => 'Techcombank Visa Signature - Danh mục tích điểm (MCC)',
                'note' => 'Nguồn: Techcombank — "Thể lệ Chương trình Khách hàng Thân thiết Techcombank OneU" (PDF 12/09/2026) và "Danh sách MCC áp dụng và loại trừ" (DS-MCC-songngu-0107.pdf). Áp dụng 01/07/2026–31/12/2026, ngân sách có hạn nên có thể kết thúc sớm. Điểm hoàn tiền 1 điểm = 1 VNĐ; trần điểm hoàn tiền 2.000.000/tháng (hội viên thường; Priority/Private 3.000.000). Nhà hàng 10% chỉ áp dụng cho một danh sách nhà hàng chọn lọc của Techcombank. Phí thường niên: trang sản phẩm; phí thẻ phụ chưa tìm thấy.',
                'extra_note' => 'Thể lệ còn liệt kê các mã hãng hàng không 3000–3308 và khách sạn 3501–3607.',
                'annual_fee_primary' => '1499000',
                'annual_spend_for_annual_fee_waiver' => '250000000',
                'document' => null,
                'included' => [
                    ['category_name' => 'Nhà hàng, địa điểm ăn uống', 'description' => 'Điểm hoàn tiền 5% (10% với nhà hàng thuộc danh sách chọn của Techcombank).', 'note' => 'Trần điểm hoàn tiền 2.000.000/tháng (Priority/Private 3.000.000), dùng chung với du lịch/khách sạn.', 'codes' => ['5812', '5814']],
                    ['category_name' => 'Du lịch', 'description' => 'Điểm hoàn tiền 3% cho du lịch (đại lý, vé, vận chuyển…).', 'note' => 'Dùng chung trần điểm hoàn tiền hàng tháng.', 'codes' => ['4722', '4112', '4121', '4131', '4411', '4511', '4789', '5962', '7512']],
                    ['category_name' => 'Khách sạn', 'description' => 'Điểm hoàn tiền 3% cho khách sạn, lưu trú.', 'note' => 'Dùng chung trần điểm hoàn tiền hàng tháng.', 'codes' => ['7011']],
                    ['category_name' => 'Giáo dục (thưởng thêm 2%)', 'description' => 'Thưởng thêm 2% (U-Point) khi chi tiêu từ 100 triệu/tháng, áp dụng cho giao dịch từ 30 triệu.', 'note' => 'Trần 2 triệu điểm/tháng.', 'codes' => ['8299', '8211', '8220']],
                    ['category_name' => 'Bảo hiểm (thưởng thêm 2%)', 'description' => 'Thưởng thêm 2% (U-Point) khi chi tiêu từ 100 triệu/tháng, áp dụng cho giao dịch từ 30 triệu.', 'note' => 'Trần 2 triệu điểm/tháng.', 'codes' => ['6300']],
                    ['category_name' => 'Mua sắm (thưởng thêm 2%)', 'description' => 'Thưởng thêm 2% (U-Point) cho mua sắm trực tiếp ở nước ngoài khi chi tiêu từ 50/100 triệu/tháng.', 'note' => 'Trần 1–2 triệu điểm/tháng tùy hạng hội viên.', 'codes' => ['5611', '5631', '5641', '5651', '5691', '5699', '5621', '5661', '5655', '5977', '5948', '5137', '5139', '5681', '5692', '5941', '5949', '5309']],
                ],
                'excluded' => [
                    ['category_name' => 'Chuyển tiền, tiền mặt, tài chính', 'description' => 'Không tích điểm.', 'codes' => ['4829', '6050', '6051', '6010', '6011', '6530', '6211', '6538']],
                    ['category_name' => 'Cờ bạc, cá cược', 'description' => 'Không tích điểm.', 'codes' => ['7801', '7802', '7995', '9754']],
                    ['category_name' => 'Quảng cáo, dịch vụ kinh doanh, bất động sản', 'description' => 'Không tích điểm.', 'codes' => ['5960', '6513', '7311', '7999', '7399', '5968', '5969', '8999']],
                    ['category_name' => 'Hàng số, game, giải trí số', 'description' => 'Không tích điểm.', 'codes' => ['5734', '5735', '5815', '5816', '5817', '5818', '4899', '5945']],
                    ['category_name' => 'Hóa đơn, viễn thông', 'description' => 'Không tích điểm.', 'codes' => ['4900', '4814', '4816']],
                    ['category_name' => 'Khác', 'description' => 'Không tích điểm.', 'codes' => ['5999']],
                    ['category_name' => 'Loại hình giao dịch không tích điểm', 'description' => 'Nạp ví điện tử, rút tiền mặt.', 'codes' => []],
                ],
            ],

            // -----------------------------------------------------------------
            // VIETINBANK VISA PLATINUM CASHBACK — "Thể lệ chương trình khuyến mại"
            // (01/09/2026 – 31/12/2026); phí: thông báo hoàn phí thường niên
            // (hiệu lực 08/09/2025). Mức phí thường niên gốc: KHÔNG tìm thấy ⇒ NULL.
            // -----------------------------------------------------------------
            'vietinbank-visa-platinum-cashback' => [
                'name' => 'VietinBank Visa Platinum Cashback - Danh mục hoàn tiền (MCC)',
                'note' => 'Nguồn: VietinBank — Thể lệ chương trình khuyến mại VietinBank Visa Platinum Cashback (01/09/2026–31/12/2026 hoặc đến khi hết ngân sách). Điều kiện: tổng doanh số chi tiêu tích lũy/tháng từ 5.000.000đ. Combo "Chi tiêu thiết yếu": Siêu thị 6% (tối đa 300.000đ/tháng), thanh toán online 3% (tối đa 300.000đ/tháng), giao dịch khác 0,1%, tối đa 350.000đ/tháng. Combo "An tâm tài chính": Bảo hiểm 5%, tối đa 350.000đ/tháng; chi thưởng theo combo có giá trị hoàn cao nhất trong tháng. Rule "online" xác định theo hình thức giao dịch, không theo MCC. Mức phí thường niên gốc: chưa tìm thấy trong nguồn chính thức.',
                'annual_spend_for_annual_fee_waiver' => '80000000',
                'document' => null,
                'included' => [
                    ['category_name' => 'Siêu thị', 'description' => 'Hoàn 6% cho chi tiêu Siêu thị (MCC 5411).', 'note' => 'Tối đa 300.000đ/khách hàng/tháng; tổng combo tối đa 350.000đ/tháng.', 'codes' => ['5411']],
                    ['category_name' => 'Thanh toán trực tuyến (online)', 'description' => 'Hoàn 3% cho giao dịch thanh toán online (xác định theo hình thức giao dịch). Chưa có thông tin mã MCC.', 'note' => 'Tối đa 300.000đ/khách hàng/tháng; tổng combo tối đa 350.000đ/tháng.', 'codes' => []],
                    ['category_name' => 'Bảo hiểm (combo An tâm tài chính)', 'description' => 'Hoàn 5% cho chi tiêu Bảo hiểm (MCC 6300).', 'note' => 'Tối đa 350.000đ/khách hàng/tháng; chi thưởng theo combo cao nhất trong tháng.', 'codes' => ['6300']],
                    ['category_name' => 'Chi tiêu khác', 'description' => 'Hoàn 0,1% cho các giao dịch chi tiêu khác. Tài liệu không liệt kê mã MCC.', 'note' => null, 'codes' => []],
                ],
                'excluded' => [
                    ['category_name' => 'Vàng bạc, trang sức', 'description' => 'Không áp dụng hoàn tiền.', 'codes' => ['5944', '5094']],
                    ['category_name' => 'Điện, nước, gas, xăng dầu', 'description' => 'Không áp dụng hoàn tiền.', 'codes' => ['4900', '5542', '5541']],
                    ['category_name' => 'Chứng khoán, chuyển tiền', 'description' => 'Không áp dụng hoàn tiền.', 'codes' => ['6211', '4829', '6051', '6012']],
                    ['category_name' => 'Loại hình giao dịch không hoàn tiền', 'description' => 'Giao dịch trên VietinBank iPay (chỉ tính vào tổng doanh số), rút tiền mặt, phí và lãi, sòng bạc/cờ bạc, ngoại hối, DCC, giao dịch tương tự tiền mặt (lệnh chuyển tiền, séc du lịch, game, đánh cược, xổ số), ví điện tử và nạp tiền thẻ trả trước, vấn tin/hóa đơn/sao kê, giao dịch ảo/hủy/hoàn trả.', 'codes' => []],
                ],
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

        // Chỉ ghi mã CÓ trong master (không tự tạo master). Mã tài liệu công bố nhưng
        // thiếu trong master được ghi lại ở note hồ sơ để bổ sung khi có căn cứ.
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
        ], $this->documents($profile['document'] ?? null), null);
    }

    /**
     * @param  array{0:string,1:string}|null  $document  [tên file trong database/data/credit_card_documents, mime]
     * @return array<int, UploadedFile>
     */
    private function documents(?array $document): array
    {
        if ($document === null) {
            return [];
        }

        $source = database_path('data/credit_card_documents/'.$document[0]);

        if (! is_file($source)) {
            return [];
        }

        return [new UploadedFile($source, $document[0], $document[1], null, true)];
    }

    public function down(): void
    {
        // Không xoá dữ liệu người dùng đã chỉnh: hạ cấp schema KHÔNG gỡ hồ sơ.
    }
};
