<?php

/**
 * DỮ LIỆU HOÀN TIỀN THEO DÒNG MCC — trích từ TÀI LIỆU NGÂN HÀNG GỐC.
 *
 * Khoá cấp 1: slug của `credit_card_policy_templates`.
 * Khoá cấp 2 (`rows`): `category_name` của dòng `included` trong hồ sơ MCC tương ứng.
 * Mỗi dòng là danh sách các BẬC hoàn tiền (tier), theo đúng thứ tự trong tài liệu:
 *   - pct        : tỷ lệ hoàn tiền dạng số (10.000 = 10%); null nếu tài liệu chỉ ghi nhãn.
 *   - label      : nhãn tỷ lệ nguyên văn (vd "tới 20%") khi không có số cụ thể.
 *   - min / max  : ngưỡng tổng chi tiêu (VND) của bậc; null nếu tài liệu không nêu.
 *   - cap        : trần hoàn tiền của bậc.
 *   - cap_period : kỳ áp dụng trần (vd "kỳ sao kê", "kỳ TBGD").
 *   - cap_unit   : đơn vị trần ("VND" hoặc "điểm").
 *   - cond       : điều kiện kèm theo của bậc (nguyên văn/rút gọn).
 *   - exc        : ngoại lệ đặc thù của dòng/bậc.
 *
 * `source_doc` : mảnh tên file tài liệu gốc đính kèm hồ sơ (để tra `source_document_id`).
 * `source_page`: trang/mục trích dẫn áp cho toàn bộ dòng nếu tier không tự nêu.
 * `product_name`: TÊN SẢN PHẨM ĐẠI DIỆN khi chương trình dùng CHUNG nhiều hạng thẻ
 *                 (VIB Max Card Visa / VIB One Card Visa). Trình nhập ghi vào
 *                 `credit_card_policy_mcc_profiles.product_name` để "Tra cứu MCC"
 *                 gộp các hạng về một kết quả. Bỏ trống = giữ hành vi cũ.
 *
 * NGUYÊN TẮC: KHÔNG suy diễn. Chỉ ghi tỷ lệ/điều kiện có căn cứ trong tài liệu.
 * Trình nhập: `php artisan credit-card:import-mcc-row-benefits` (idempotent).
 */
return [

    // =====================================================================
    // #1 — LPBank JCB Ultimate "Gói Chăm sóc toàn diện"
    // =====================================================================
    'lpbank-ultimate-jcb' => [
        'source_doc' => 'Điều khoản và thể lệ chương trình hoàn tiền theo tính năng TTD JCB Ultimate',
        'source_page' => '1',
        'rows' => [
            'Y tế' => [
                [
                    'pct' => 15,
                    'min' => 8000000,
                    'cap' => 800000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Tổng chi tiêu trong kỳ sao kê đạt từ 8.000.000đ trở lên',
                ],
            ],
            'Giáo dục' => [
                [
                    'pct' => 15,
                    'min' => 8000000,
                    'cap' => 800000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Tổng chi tiêu trong kỳ sao kê đạt từ 8.000.000đ trở lên',
                ],
            ],
            'Bảo hiểm' => [
                [
                    'pct' => 15,
                    'min' => 8000000,
                    'cap' => 800000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Tổng chi tiêu trong kỳ sao kê đạt từ 8.000.000đ trở lên',
                    'exc' => 'Riêng lĩnh vực Bảo hiểm tối đa 400.000đ/kỳ sao kê (trong tổng hạn mức 800.000đ)',
                ],
            ],
        ],
    ],

    // LPBank JCB Ultimate "Gói 2 – Trải nghiệm tinh hoa" (thể lệ hiệu lực 21/04/2026).
    'lpbank-ultimate-jcb-tinh-hoa' => (function (): array {
        $tier = [[
            'pct' => 10,
            'min' => 8000000,
            'cap' => 800000,
            'cap_period' => 'kỳ sao kê',
            'cap_unit' => 'VND',
            'cond' => 'Tổng chi tiêu trong kỳ sao kê đạt từ 8.000.000đ trở lên; tối đa 800.000đ/kỳ chung cho ẩm thực, nghỉ dưỡng, spa.',
        ]];

        return [
            'source_doc' => 'Điều khoản và thể lệ chương trình hoàn tiền theo tính năng thẻ tín dụng quốc tế LPBank JCB Ultimate (21/04/2026); Danh mục MCC lĩnh vực nghỉ dưỡng – ẩm thực – spa',
            'source_page' => '1',
            'rows' => [
                'Ẩm thực (nhà hàng, quán bar, đồ ăn nhanh)' => $tier,
                'Nghỉ dưỡng – khách sạn, resort' => $tier,
                'Spa (chăm sóc sắc đẹp, sức khoẻ)' => $tier,
            ],
        ];
    })(),

    // =====================================================================
    // #2 — VIB One Card (Gold/Platinum/Signature), mục 2.12
    // =====================================================================
    'vib-one-card-visa-gold' => [
        'source_doc' => 'Chuong_trinh_diem_thuong_hoan_tien_the_tin_dung_VIB',
        'source_page' => '2.12',
        'product_name' => 'VIB One Card Visa',
        'rows' => [
            'Mua sắm' => [
                [
                    'pct' => 9,
                    'cap' => 1500000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Hạng Signature — chi tiêu thuộc Danh mục Chi Tiêu đã đăng ký (tối đa 03 danh mục)',
                ],
                [
                    'pct' => 6,
                    'cap' => 1000000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Hạng Platinum — chi tiêu thuộc Danh mục Chi Tiêu đã đăng ký (tối đa 02 danh mục)',
                ],
                [
                    'pct' => 3,
                    'cap' => 500000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Hạng Gold — chi tiêu thuộc Danh mục Chi Tiêu đã đăng ký (01 danh mục)',
                ],
                [
                    'pct' => 0.1,
                    'cond' => 'Giao dịch không thuộc Danh mục Chi Tiêu đã đăng ký',
                ],
            ],
            'Du lịch' => [
                [
                    'pct' => 9,
                    'cap' => 1500000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Hạng Signature — chi tiêu thuộc Danh mục Chi Tiêu đã đăng ký (tối đa 03 danh mục)',
                ],
                [
                    'pct' => 6,
                    'cap' => 1000000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Hạng Platinum — chi tiêu thuộc Danh mục Chi Tiêu đã đăng ký (tối đa 02 danh mục)',
                ],
                [
                    'pct' => 3,
                    'cap' => 500000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Hạng Gold — chi tiêu thuộc Danh mục Chi Tiêu đã đăng ký (01 danh mục)',
                ],
                [
                    'pct' => 0.1,
                    'cond' => 'Giao dịch không thuộc Danh mục Chi Tiêu đã đăng ký',
                ],
            ],
            'Giáo dục' => [
                [
                    'pct' => 9,
                    'cap' => 1500000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Hạng Signature — chi tiêu thuộc Danh mục Chi Tiêu đã đăng ký (tối đa 03 danh mục)',
                ],
                [
                    'pct' => 6,
                    'cap' => 1000000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Hạng Platinum — chi tiêu thuộc Danh mục Chi Tiêu đã đăng ký (tối đa 02 danh mục)',
                ],
                [
                    'pct' => 3,
                    'cap' => 500000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Hạng Gold — chi tiêu thuộc Danh mục Chi Tiêu đã đăng ký (01 danh mục)',
                ],
                [
                    'pct' => 0.1,
                    'cond' => 'Giao dịch không thuộc Danh mục Chi Tiêu đã đăng ký',
                ],
            ],
            'Bảo hiểm' => [
                [
                    'pct' => 9,
                    'cap' => 1500000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Hạng Signature — chi tiêu thuộc Danh mục Chi Tiêu đã đăng ký (tối đa 03 danh mục)',
                ],
                [
                    'pct' => 6,
                    'cap' => 1000000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Hạng Platinum — chi tiêu thuộc Danh mục Chi Tiêu đã đăng ký (tối đa 02 danh mục)',
                ],
                [
                    'pct' => 3,
                    'cap' => 500000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Hạng Gold — chi tiêu thuộc Danh mục Chi Tiêu đã đăng ký (01 danh mục)',
                ],
                [
                    'pct' => 0.1,
                    'cond' => 'Giao dịch không thuộc Danh mục Chi Tiêu đã đăng ký',
                ],
            ],
        ],
    ],

    // =====================================================================
    // #3 — Sacombank Visa Uniq Platinum
    // =====================================================================
    'sacombank-uniq-visa' => [
        'source_doc' => 'sacombank_uniq_visa',
        'source_page' => '1',
        'rows' => [
            'Siêu thị, cửa hàng tiện lợi' => [
                [
                    'pct' => 50,
                    'type' => 'bonus',
                    'cap' => 300000,
                    'cap_period' => 'kỳ TBGD',
                    'cap_unit' => 'VND',
                    'cond' => 'Giao dịch đầu tiên của lĩnh vực trong vòng 30 ngày kể từ ngày kích hoạt thẻ',
                ],
                [
                    'pct' => 20,
                    'cap' => 300000,
                    'cap_period' => 'kỳ TBGD',
                    'cap_unit' => 'VND',
                    'cond' => 'Các giao dịch còn lại của lĩnh vực',
                ],
            ],
            'Ứng dụng di chuyển' => [
                [
                    'pct' => 50,
                    'type' => 'bonus',
                    'cap' => 300000,
                    'cap_period' => 'kỳ TBGD',
                    'cap_unit' => 'VND',
                    'cond' => 'Giao dịch đầu tiên của lĩnh vực trong vòng 30 ngày kể từ ngày kích hoạt thẻ',
                ],
                [
                    'pct' => 20,
                    'cap' => 300000,
                    'cap_period' => 'kỳ TBGD',
                    'cap_unit' => 'VND',
                    'cond' => 'Các giao dịch còn lại của lĩnh vực',
                ],
            ],
        ],
    ],

    // =====================================================================
    // #4 — MB JCB Ultimate
    // =====================================================================
    'mb-ultimate-jcb' => [
        'source_doc' => 'mb_ultimate_jcb',
        'source_page' => '1',
        'rows' => [
            // Thể lệ áp dụng từ 09/10/2026 (cập nhật 26/11/2026): tối đa 400.000đ MỖI lĩnh vực.
            'Y tế' => [
                [
                    'pct' => 10,
                    'cap' => 400000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Khi doanh số lĩnh vực khác từ 2.000.000đ/kỳ; tổng 3 lĩnh vực Bảo hiểm, Y tế, Giáo dục tối đa 800.000đ/kỳ sao kê',
                ],
            ],
            'Giáo dục' => [
                [
                    'pct' => 10,
                    'cap' => 400000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Khi doanh số lĩnh vực khác từ 2.000.000đ/kỳ; tổng 3 lĩnh vực Bảo hiểm, Y tế, Giáo dục tối đa 800.000đ/kỳ sao kê',
                ],
            ],
            'Bảo hiểm' => [
                [
                    'pct' => 10,
                    'cap' => 400000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Khi doanh số lĩnh vực khác từ 2.000.000đ/kỳ; tổng 3 lĩnh vực Bảo hiểm, Y tế, Giáo dục tối đa 800.000đ/kỳ sao kê',
                ],
            ],
        ],
    ],

    // =====================================================================
    // #5 — VPBank StepUp Mastercard
    // =====================================================================
    'vpbank-stepup-mastercars' => [
        'source_doc' => 'vpbank_stepup',
        'source_page' => '3',
        'rows' => [
            'Chi tiêu online' => [
                [
                    'pct' => 15,
                    'min' => 100000000,
                    'cap' => 1500000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Nhóm 1: tổng doanh số giao dịch từ 100 triệu đồng/kỳ sao kê trở lên',
                ],
                [
                    'pct' => 15,
                    'min' => 10000000,
                    'max' => 100000000,
                    'cap' => 700000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Nhóm 2: tổng doanh số từ 10 triệu đến dưới 100 triệu đồng/kỳ sao kê',
                ],
                [
                    'pct' => 6,
                    'cap' => 300000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Nhóm 3: tổng doanh số dưới 10 triệu đồng/kỳ sao kê',
                ],
            ],
            'Ăn uống' => [
                [
                    'pct' => 4,
                    'min' => 100000000,
                    'cap' => 200000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Nhóm 1: tổng doanh số giao dịch từ 100 triệu đồng/kỳ sao kê trở lên',
                ],
                [
                    'pct' => 4,
                    'min' => 10000000,
                    'max' => 100000000,
                    'cap' => 200000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Nhóm 2: tổng doanh số từ 10 triệu đến dưới 100 triệu đồng/kỳ sao kê',
                ],
                [
                    'pct' => 2,
                    'cap' => 100000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Nhóm 3: tổng doanh số dưới 10 triệu đồng/kỳ sao kê',
                ],
            ],
        ],
    ],

    // =====================================================================
    // #6 — VPBank Lady Mastercard
    // =====================================================================
    'vpbank-lady-mastercard' => [
        'source_doc' => 'vpbank_lady',
        'source_page' => '3',
        'rows' => [
            'Bảo hiểm trực tuyến' => [
                [
                    'pct' => 15,
                    'min' => 15000000,
                    'cap' => 300000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Nhóm 1: tổng doanh số giao dịch từ 15 triệu đồng/kỳ sao kê trở lên',
                ],
                [
                    'pct' => 7.5,
                    'cap' => 150000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Nhóm 2: tổng doanh số dưới 15 triệu đồng/kỳ sao kê',
                ],
            ],
            'Giáo dục' => [
                [
                    'pct' => 15,
                    'min' => 15000000,
                    'cap' => 200000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Nhóm 1: tổng doanh số giao dịch từ 15 triệu đồng/kỳ sao kê trở lên',
                ],
                [
                    'pct' => 7.5,
                    'cap' => 100000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Nhóm 2: tổng doanh số dưới 15 triệu đồng/kỳ sao kê',
                ],
            ],
            // Cập nhật 21/11/2026 theo trang sản phẩm VPBank (thẻ VPLady): nhóm "Chăm sóc
            // sắc đẹp/Y tế/Thời trang" 15% (từ 15 triệu) / 7,5% (dưới 15 triệu), trần chung
            // 300.000/150.000đ. File thể lệ đính kèm là bản cũ (10%/5%, chưa có Thời trang).
            'Chăm sóc sắc đẹp' => [
                [
                    'pct' => 15,
                    'min' => 15000000,
                    'cap' => 300000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Nhóm 1: tổng doanh số giao dịch từ 15 triệu đồng/kỳ sao kê trở lên; trần chung nhóm Chăm sóc sắc đẹp/Y tế/Thời trang (trang sản phẩm VPBank)',
                ],
                [
                    'pct' => 7.5,
                    'cap' => 150000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Nhóm 2: tổng doanh số dưới 15 triệu đồng/kỳ sao kê; trần chung nhóm Chăm sóc sắc đẹp/Y tế/Thời trang (trang sản phẩm VPBank)',
                ],
            ],
            'Y tế' => [
                [
                    'pct' => 15,
                    'min' => 15000000,
                    'cap' => 300000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Nhóm 1: tổng doanh số giao dịch từ 15 triệu đồng/kỳ sao kê trở lên; trần chung nhóm Chăm sóc sắc đẹp/Y tế/Thời trang (trang sản phẩm VPBank)',
                ],
                [
                    'pct' => 7.5,
                    'cap' => 150000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Nhóm 2: tổng doanh số dưới 15 triệu đồng/kỳ sao kê; trần chung nhóm Chăm sóc sắc đẹp/Y tế/Thời trang (trang sản phẩm VPBank)',
                ],
            ],
            'Siêu thị' => [
                [
                    'pct' => 5,
                    'min' => 15000000,
                    'cap' => 200000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Nhóm 1: tổng doanh số giao dịch từ 15 triệu đồng/kỳ sao kê trở lên',
                ],
                [
                    'pct' => 2.5,
                    'cap' => 100000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Nhóm 2: tổng doanh số dưới 15 triệu đồng/kỳ sao kê',
                ],
            ],
        ],
    ],

    // =====================================================================
    // #7 — VPBank Z Card JCB
    // =====================================================================
    'vpbank-z-card-jcb' => [
        'source_doc' => 'vpbank-z-card-jcb-uu-dai-dai-han-2026',
        'source_page' => '9.2',
        'rows' => [
            'Ăn uống' => [
                [
                    'pct' => 15,
                    'cap' => 500000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Tổng số tiền hoàn tối đa trong kỳ sao kê cho cả 3 nhóm ưu đãi: 1.000.000 VNĐ.',
                ],
            ],
            'Giải trí & Fitness' => [
                [
                    'pct' => 15,
                    'cap' => 500000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Bao gồm trò chơi điện tử (game), xem phim, âm nhạc trực tuyến… và các MCC tại Bảng 1. Tổng số tiền hoàn tối đa trong kỳ sao kê cho cả 3 nhóm ưu đãi: 1.000.000 VNĐ.',
                ],
            ],
            'Di chuyển & đặt đồ ăn' => [
                [
                    'pct' => 15,
                    'cap' => 500000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Bao gồm nền tảng gọi xe & giao đồ ăn như Be, Grab, ShopeeFood… và các MCC tại Bảng 1. Tổng số tiền hoàn tối đa trong kỳ sao kê cho cả 3 nhóm ưu đãi: 1.000.000 VNĐ.',
                ],
            ],
            'Ngành hàng khác' => [
                [
                    'pct' => 0,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Các ngành hàng không thuộc 3 nhóm ưu đãi: hoàn 0%.',
                ],
            ],
        ],
    ],

    // =====================================================================
    // #8 — MSB mDigi Mastercard
    // =====================================================================
    'msb-mdigi-mastercard' => [
        'source_doc' => 'msb_mdigi',
        'source_page' => '3',
        'rows' => [
            'Ăn uống' => [
                [
                    'label' => 'tới 20%',
                    'cap' => 300000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Chọn 01 trong 03 Danh mục hoàn tiền (Ăn uống / Du lịch / Sản phẩm số)',
                ],
            ],
            'Du lịch' => [
                [
                    'label' => 'tới 20%',
                    'cap' => 300000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Chọn 01 trong 03 Danh mục hoàn tiền (Ăn uống / Du lịch / Sản phẩm số)',
                ],
            ],
            'Sản phẩm số' => [
                [
                    'label' => 'tới 20%',
                    'cap' => 300000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Chọn 01 trong 03 Danh mục hoàn tiền (Ăn uống / Du lịch / Sản phẩm số)',
                ],
            ],
        ],
    ],

    // =====================================================================
    // #9 — MSB Visa Online
    // =====================================================================
    'msb-online-visa' => [
        'source_doc' => 'msb_online_visa',
        'source_page' => '3',
        'rows' => [
            'Thương mại điện tử' => [
                [
                    'pct' => 10,
                    'min' => 3000000,
                    'cap' => 300000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Tổng doanh số chi tiêu (thẻ chính + thẻ phụ) đạt từ 3.000.000đ/kỳ sao kê trở lên',
                ],
            ],
            'Mua vé xem phim online' => [
                [
                    'pct' => 10,
                    'min' => 3000000,
                    'cap' => 300000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Tổng doanh số chi tiêu (thẻ chính + thẻ phụ) đạt từ 3.000.000đ/kỳ sao kê trở lên',
                ],
            ],
        ],
    ],

    // =====================================================================
    // #10 — VPBank Cake Freedom Visa
    // =====================================================================
    'vpbank-cake-freedom-visa' => [
        'source_doc' => 'vpbank_cake_freedom',
        'source_page' => '1',
        'rows' => [
            'Hoàn tiền cố định' => [
                [
                    'pct' => 20,
                    'min' => 5000000,
                    'cap' => 200000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Tổng chi tiêu thanh quyết toán từ 5.000.000đ/kỳ sao kê trở lên; trần 200.000đ/danh mục/kỳ',
                    'exc' => 'Tối đa 50.000đ/giao dịch (từ 200.000đ) và 10.000đ/giao dịch (dưới 200.000đ); tổng hoàn tối đa 1.000.000đ/khách hàng/kỳ; Siêu thị (MCC 5411) hoàn tối đa 01 giao dịch/ngày',
                ],
            ],
            'Hoàn tiền linh hoạt (chọn 2 trong 9)' => [
                [
                    'pct' => 20,
                    'min' => 5000000,
                    'cap' => 200000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Tổng chi tiêu thanh quyết toán từ 5.000.000đ/kỳ sao kê trở lên; trần 200.000đ/danh mục/kỳ; khách hàng chọn 02 trong 09 danh mục mỗi kỳ',
                    'exc' => 'Tối đa 50.000đ/giao dịch (từ 200.000đ) và 10.000đ/giao dịch (dưới 200.000đ); tổng hoàn tối đa 1.000.000đ/khách hàng/kỳ; Siêu thị (MCC 5411) hoàn tối đa 01 giao dịch/ngày',
                ],
            ],
        ],
    ],

    // =====================================================================
    // #13 — Shinhan Supreme Visa
    // =====================================================================
    'shinhan-supreme-visa' => [
        'source_doc' => 'shinhan_supreme',
        'source_page' => '2',
        'rows' => [
            'Thương mại điện tử' => [
                [
                    'pct' => 12,
                    'min' => 15000000,
                    'cap' => 1000000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Tổng chi tiêu kỳ sao kê từ 15.000.000đ trở lên',
                ],
                [
                    'pct' => 12,
                    'min' => 3000000,
                    'max' => 15000000,
                    'cap' => 300000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Tổng chi tiêu kỳ sao kê từ 3.000.000đ đến dưới 15.000.000đ',
                ],
                [
                    'pct' => 0.3,
                    'max' => 3000000,
                    'cond' => 'Tổng chi tiêu kỳ sao kê dưới 3.000.000đ — chuyển sang Điểm Cơ Bản',
                ],
            ],
            'Điện máy' => [
                [
                    'pct' => 12,
                    'min' => 15000000,
                    'cap' => 1000000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Tổng chi tiêu kỳ sao kê từ 15.000.000đ trở lên',
                ],
                [
                    'pct' => 12,
                    'min' => 3000000,
                    'max' => 15000000,
                    'cap' => 300000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Tổng chi tiêu kỳ sao kê từ 3.000.000đ đến dưới 15.000.000đ',
                ],
                [
                    'pct' => 0.3,
                    'max' => 3000000,
                    'cond' => 'Tổng chi tiêu kỳ sao kê dưới 3.000.000đ — chuyển sang Điểm Cơ Bản',
                ],
            ],
            'Giáo dục' => [
                [
                    'pct' => 12,
                    'min' => 15000000,
                    'cap' => 1000000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Tổng chi tiêu kỳ sao kê từ 15.000.000đ trở lên',
                ],
                [
                    'pct' => 12,
                    'min' => 3000000,
                    'max' => 15000000,
                    'cap' => 300000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Tổng chi tiêu kỳ sao kê từ 3.000.000đ đến dưới 15.000.000đ',
                ],
                [
                    'pct' => 0.3,
                    'max' => 3000000,
                    'cond' => 'Tổng chi tiêu kỳ sao kê dưới 3.000.000đ — chuyển sang Điểm Cơ Bản',
                ],
            ],
            'Nhà sách' => [
                [
                    'pct' => 12,
                    'min' => 15000000,
                    'cap' => 1000000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Tổng chi tiêu kỳ sao kê từ 15.000.000đ trở lên',
                ],
                [
                    'pct' => 12,
                    'min' => 3000000,
                    'max' => 15000000,
                    'cap' => 300000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Tổng chi tiêu kỳ sao kê từ 3.000.000đ đến dưới 15.000.000đ',
                ],
                [
                    'pct' => 0.3,
                    'max' => 3000000,
                    'cond' => 'Tổng chi tiêu kỳ sao kê dưới 3.000.000đ — chuyển sang Điểm Cơ Bản',
                ],
            ],
            'Bệnh viện' => [
                [
                    'pct' => 6,
                    'min' => 15000000,
                    'cap' => 1000000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Tổng chi tiêu kỳ sao kê từ 15.000.000đ trở lên',
                ],
                [
                    'pct' => 6,
                    'min' => 3000000,
                    'max' => 15000000,
                    'cap' => 300000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Tổng chi tiêu kỳ sao kê từ 3.000.000đ đến dưới 15.000.000đ',
                ],
                [
                    'pct' => 0.3,
                    'max' => 3000000,
                    'cond' => 'Tổng chi tiêu kỳ sao kê dưới 3.000.000đ — chuyển sang Điểm Cơ Bản',
                ],
            ],
            'Bảo hiểm' => [
                [
                    'pct' => 6,
                    'min' => 15000000,
                    'cap' => 1000000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Tổng chi tiêu kỳ sao kê từ 15.000.000đ trở lên',
                ],
                [
                    'pct' => 6,
                    'min' => 3000000,
                    'max' => 15000000,
                    'cap' => 300000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Tổng chi tiêu kỳ sao kê từ 3.000.000đ đến dưới 15.000.000đ',
                ],
                [
                    'pct' => 0.3,
                    'max' => 3000000,
                    'cond' => 'Tổng chi tiêu kỳ sao kê dưới 3.000.000đ — chuyển sang Điểm Cơ Bản',
                ],
            ],
        ],
    ],

    // =====================================================================
    // #14 — VIB Max Card Visa (dùng chung 4 hạng)
    // =====================================================================
    'vib-max-card-visa-starter' => [
        'source_doc' => 'vib_max_card',
        'source_page' => '2',
        'product_name' => 'VIB Max Card Visa',
        'rows' => [
            'Mua sắm' => [
                [
                    'pct' => 10,
                    'cap' => 1500000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Gói Elite — chi tiêu thuộc Nhóm Danh Mục Chi Tiêu đã đăng ký (chọn 01 trong 05 nhóm)',
                ],
                [
                    'pct' => 8,
                    'cap' => 1000000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Gói Pro — chi tiêu thuộc Nhóm Danh Mục Chi Tiêu đã đăng ký',
                ],
                [
                    'pct' => 5,
                    'cap' => 500000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Gói Plus — chi tiêu thuộc Nhóm Danh Mục Chi Tiêu đã đăng ký',
                ],
                [
                    'pct' => 0.5,
                    'cap' => 500000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Gói Starter — chi tiêu thuộc Nhóm Danh Mục Chi Tiêu đã đăng ký',
                ],
                [
                    'pct' => 0.1,
                    'cond' => 'Giao dịch không thuộc Nhóm Danh Mục Chi Tiêu đã đăng ký',
                ],
            ],
            'Du lịch' => [
                [
                    'pct' => 10,
                    'cap' => 1500000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Gói Elite — chi tiêu thuộc Nhóm Danh Mục Chi Tiêu đã đăng ký (chọn 01 trong 05 nhóm)',
                ],
                [
                    'pct' => 8,
                    'cap' => 1000000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Gói Pro — chi tiêu thuộc Nhóm Danh Mục Chi Tiêu đã đăng ký',
                ],
                [
                    'pct' => 5,
                    'cap' => 500000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Gói Plus — chi tiêu thuộc Nhóm Danh Mục Chi Tiêu đã đăng ký',
                ],
                [
                    'pct' => 0.5,
                    'cap' => 500000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Gói Starter — chi tiêu thuộc Nhóm Danh Mục Chi Tiêu đã đăng ký',
                ],
                [
                    'pct' => 0.1,
                    'cond' => 'Giao dịch không thuộc Nhóm Danh Mục Chi Tiêu đã đăng ký',
                ],
            ],
            'Ẩm thực' => [
                [
                    'pct' => 10,
                    'cap' => 1500000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Gói Elite — chi tiêu thuộc Nhóm Danh Mục Chi Tiêu đã đăng ký (chọn 01 trong 05 nhóm)',
                ],
                [
                    'pct' => 8,
                    'cap' => 1000000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Gói Pro — chi tiêu thuộc Nhóm Danh Mục Chi Tiêu đã đăng ký',
                ],
                [
                    'pct' => 5,
                    'cap' => 500000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Gói Plus — chi tiêu thuộc Nhóm Danh Mục Chi Tiêu đã đăng ký',
                ],
                [
                    'pct' => 0.5,
                    'cap' => 500000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Gói Starter — chi tiêu thuộc Nhóm Danh Mục Chi Tiêu đã đăng ký',
                ],
                [
                    'pct' => 0.1,
                    'cond' => 'Giao dịch không thuộc Nhóm Danh Mục Chi Tiêu đã đăng ký',
                ],
            ],
            'Giải trí' => [
                [
                    'pct' => 10,
                    'cap' => 1500000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Gói Elite — chi tiêu thuộc Nhóm Danh Mục Chi Tiêu đã đăng ký (chọn 01 trong 05 nhóm)',
                ],
                [
                    'pct' => 8,
                    'cap' => 1000000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Gói Pro — chi tiêu thuộc Nhóm Danh Mục Chi Tiêu đã đăng ký',
                ],
                [
                    'pct' => 5,
                    'cap' => 500000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Gói Plus — chi tiêu thuộc Nhóm Danh Mục Chi Tiêu đã đăng ký',
                ],
                [
                    'pct' => 0.5,
                    'cap' => 500000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Gói Starter — chi tiêu thuộc Nhóm Danh Mục Chi Tiêu đã đăng ký',
                ],
                [
                    'pct' => 0.1,
                    'cond' => 'Giao dịch không thuộc Nhóm Danh Mục Chi Tiêu đã đăng ký',
                ],
            ],
            'Giao dịch trực tuyến' => [
                [
                    'pct' => 10,
                    'cap' => 1500000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Gói Elite — chi tiêu thuộc Nhóm Danh Mục Chi Tiêu đã đăng ký (chọn 01 trong 05 nhóm)',
                ],
                [
                    'pct' => 8,
                    'cap' => 1000000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Gói Pro — chi tiêu thuộc Nhóm Danh Mục Chi Tiêu đã đăng ký',
                ],
                [
                    'pct' => 5,
                    'cap' => 500000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Gói Plus — chi tiêu thuộc Nhóm Danh Mục Chi Tiêu đã đăng ký',
                ],
                [
                    'pct' => 0.5,
                    'cap' => 500000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Gói Starter — chi tiêu thuộc Nhóm Danh Mục Chi Tiêu đã đăng ký',
                ],
                [
                    'pct' => 0.1,
                    'cond' => 'Giao dịch không thuộc Nhóm Danh Mục Chi Tiêu đã đăng ký',
                    'exc' => 'Không áp dụng cho giao dịch MCC 6300 và MCC 7399',
                ],
            ],
        ],
    ],

    // =====================================================================
    // #13 — Sacombank Visa Bạch Kim Hoàn Tiền
    // =====================================================================
    'sacombank-visa-platinum-cashback' => [
        'source_doc' => 'sacombank_platinum_cashback',
        'source_page' => '1',
        'rows' => [
            'Siêu thị, cửa hàng tiện lợi' => [
                [
                    'pct' => 6.8,
                    'cap' => 680000,
                    'cap_period' => 'kỳ TBGD',
                    'cap_unit' => 'VND',
                    'cond' => 'Giao dịch từ 100.000đ trở lên; tiền hoàn tối thiểu 10.000đ/kỳ; trần chung nhóm siêu thị + di chuyển 680.000đ/kỳ TBGD',
                ],
            ],
            'Ứng dụng di chuyển' => [
                [
                    'pct' => 16.8,
                    'cap' => 680000,
                    'cap_period' => 'kỳ TBGD',
                    'cap_unit' => 'VND',
                    'cond' => 'Giao dịch từ 100.000đ trở lên; tiền hoàn tối thiểu 10.000đ/kỳ; trần chung nhóm siêu thị + di chuyển 680.000đ/kỳ TBGD',
                ],
            ],
        ],
    ],

    // =====================================================================
    // #14 — Sacombank Platinum American Express
    // =====================================================================
    'sacombank-platinum-amex' => [
        'source_doc' => 'sacombank_amex_tnc',
        'source_page' => '1',
        'rows' => [
            'Vé máy bay, khách sạn, đại lý du lịch (MCC 3000–3836)' => [
                [
                    'pct' => 20,
                    'cap' => 1000000,
                    'cap_period' => 'kỳ TBGD',
                    'cap_unit' => 'VND',
                    'cond' => 'Giao dịch vé máy bay/khách sạn/đại lý du lịch; tiền hoàn tối thiểu 10.000đ, tối đa 1.000.000đ/kỳ TBGD/chủ thẻ (~12.000.000đ/năm)',
                ],
            ],
            'Chi tiêu tại TBCNT nước ngoài' => [
                [
                    'pct' => 10,
                    'cap' => 1000000,
                    'cap_period' => 'kỳ TBGD',
                    'cap_unit' => 'VND',
                    'cond' => 'Giao dịch tại đơn vị chấp nhận thẻ nước ngoài; giao dịch trực tuyến nước ngoài 5%; giao dịch khác 0,5%',
                ],
            ],
            // Bổ sung 22/11/2026 (rà hồ sơ ↔ luật): thể lệ có, hồ sơ còn thiếu.
            'Giao dịch trực tuyến nước ngoài' => [
                [
                    'pct' => 5,
                    'cap' => 1000000,
                    'cap_period' => 'kỳ TBGD',
                    'cap_unit' => 'VND',
                    'cond' => 'Thanh toán trực tuyến với đơn vị nước ngoài; trần chung 1.000.000đ/kỳ TBGD cho mọi nhóm',
                ],
            ],
            'Giao dịch khác' => [
                [
                    'pct' => 0.5,
                    'cap' => 1000000,
                    'cap_period' => 'kỳ TBGD',
                    'cap_unit' => 'VND',
                    'cond' => 'Mọi giao dịch hợp lệ khác; trần chung 1.000.000đ/kỳ TBGD',
                ],
            ],
        ],
    ],

    // =====================================================================
    // Bổ sung 22/11/2026 — BIDV Cashback Online Visa (Thể lệ Loyalty 2026 giai đoạn 2, mục 3)
    // =====================================================================
    'bidv-cashback-online-visa' => [
        'source_doc' => 'bidv_cashback_online_visa',
        'source_page' => 'Bảng tỷ lệ tích điểm, dòng Visa Cashback Online',
        'rows' => [
            'Giao dịch online tại Shopee, TikTok Shop' => [
                [
                    'pct' => 4,
                    'max' => 9999999,
                    'cap' => 150000,
                    'cap_period' => 'tháng',
                    'cap_unit' => 'điểm',
                    'cond' => 'Tổng doanh số dưới 10.000.000đ/tháng: 40 điểm/1.000đ, tối đa 150.000 điểm/tháng; tổng tối đa 200.000 điểm/tháng/thẻ (Private, Elite: 300.000)',
                ],
                [
                    'pct' => 6,
                    'min' => 10000000,
                    'cap' => 300000,
                    'cap_period' => 'tháng',
                    'cap_unit' => 'điểm',
                    'cond' => 'Tổng doanh số từ 10.000.000đ/tháng: 60 điểm/1.000đ, tối đa 300.000 điểm/tháng; tổng tối đa 500.000 điểm/tháng/thẻ (Private, Elite: 600.000)',
                ],
            ],
            'Các giao dịch online còn lại' => [
                [
                    'pct' => 2,
                    'max' => 9999999,
                    'cap' => 200000,
                    'cap_period' => 'tháng',
                    'cap_unit' => 'điểm',
                    'cond' => 'Tổng doanh số dưới 10.000.000đ/tháng: 20 điểm/1.000đ; trần tổng 200.000 điểm/tháng/thẻ',
                ],
                [
                    'pct' => 3,
                    'min' => 10000000,
                    'cap' => 500000,
                    'cap_period' => 'tháng',
                    'cap_unit' => 'điểm',
                    'cond' => 'Tổng doanh số từ 10.000.000đ/tháng: 30 điểm/1.000đ; trần tổng 500.000 điểm/tháng/thẻ',
                ],
            ],
        ],
    ],

    // =====================================================================
    // Bổ sung 22/11/2026 — SeABank SeA-Easy Visa (Điều kiện điều khoản quyền lợi, mục A.3)
    // =====================================================================
    'seabank-sea-easy-visa' => [
        'source_doc' => 'SeA-Easy - Dieu kien dieu khoan',
        'source_page' => 'A.3',
        'rows' => [
            'Thanh toán trực tuyến tại iTunes, Amazon, AliExpress, Shopee' => [
                [
                    'pct' => 8,
                    'cap' => 600000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Nhận diện theo nội dung giao dịch (tên đơn vị) do SeABank quy định, không theo MCC; đổi tối đa 600.000 điểm/kỳ sao kê, bội số 50.000 điểm',
                ],
            ],
            'Thanh toán trực tuyến khác' => [
                [
                    'pct' => 0.3,
                    'cap' => 600000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Giao dịch thanh toán trực tuyến khác; trần đổi chung 600.000 điểm/kỳ sao kê',
                ],
            ],
        ],
    ],

    // =====================================================================
    // Bổ sung 22/11/2026 — TPBank EVO (Thể lệ hoàn tiền thẻ tín dụng quốc tế)
    // =====================================================================
    'tpb-evo' => [
        'source_doc' => 'tpb_evo_tnc',
        'source_page' => 'a–d',
        'rows' => [
            'Giao dịch chi tiêu trực tuyến (online)' => [
                [
                    'pct' => 1,
                    'max' => 9999999,
                    'cap' => 500000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Tổng giao dịch online dưới 10.000.000đ/kỳ sao kê; hoàn tối đa 500.000đ/kỳ (từ 21/10/2025)',
                ],
                [
                    'pct' => 5,
                    'min' => 10000000,
                    'max' => 29999999,
                    'cap' => 500000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Tổng giao dịch online từ 10.000.000đ đến dưới 30.000.000đ/kỳ',
                ],
                [
                    'pct' => 10,
                    'min' => 30000000,
                    'cap' => 500000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Tổng giao dịch online từ 30.000.000đ/kỳ',
                ],
            ],
        ],
    ],

    // =====================================================================
    // #31 — HSBC Cash Back (Điều khoản & Điều kiện, hiệu lực 06/03/2026)
    // =====================================================================
    'hsbc-cash-back' => [
        'source_doc' => 'hsbc-cash-back-terms-vn',
        'source_page' => '6',
        'rows' => [
            'Siêu thị, cửa hàng bách hóa và dịch vụ taxi, limousine' => [
                [
                    'pct' => 6,
                    'cap' => 200000,
                    'cap_period' => 'tháng',
                    'cap_unit' => 'VND',
                    'cond' => '6% cho giao dịch Siêu thị, cửa hàng bách hóa (kèm dịch vụ taxi, limousine). Hoàn thêm 2% (tổng cộng 8%) khi Chủ Thẻ có Tài Khoản Nhận Lương và Giao Dịch Lương Chuyển Khoản Hợp Lệ từ 10.000.000đ/tháng. Trần hoàn tiền 200.000đ/tháng (theo tháng dương lịch).',
                ],
            ],
            'Giáo dục' => [
                [
                    'pct' => 1,
                    'cond' => 'Hoàn 1% cho giao dịch thuộc danh mục Giáo dục; không giới hạn số tiền hoàn.',
                ],
            ],
            'Chăm sóc sức khỏe' => [
                [
                    'pct' => 1,
                    'cond' => 'Hoàn 1% cho giao dịch thuộc danh mục Chăm sóc sức khỏe; không giới hạn số tiền hoàn.',
                ],
            ],
            'Khác' => [
                [
                    'pct' => 0.3,
                    'cond' => 'Mọi Giao Dịch Hợp Lệ khác không thuộc các danh mục nêu trên: hoàn 0,3%. Tài liệu không liệt kê mã MCC cho nhóm này.',
                ],
            ],
        ],
    ],

    // =====================================================================
    // HSBC Live+ — "Terms and Conditions of HSBC Live+ Credit Card"
    // (hiệu lực 06/03/2026), Addendum Table 1 (trang 5/6)
    // =====================================================================
    'hsbc-live-plus' => [
        'source_doc' => 'hsbc-live-plus-terms-en',
        'source_page' => '5',
        'rows' => [
            'Ăn uống (Food & Beverage)' => [
                [
                    'pct' => 6,
                    'cap' => 200000,
                    'cap_period' => 'tháng',
                    'cap_unit' => 'VND',
                    'cond' => '6%; hoàn thêm 2% (tổng 8%) khi Chủ Thẻ có Tài Khoản Nhận Lương và Giao Dịch Lương Chuyển Khoản Hợp Lệ từ 10.000.000đ/tháng. Trần 200.000đ/tháng (theo tháng dương lịch), dùng chung với nhóm Mua sắm.',
                ],
            ],
            'Mua sắm (Shopping)' => [
                [
                    'pct' => 6,
                    'cap' => 200000,
                    'cap_period' => 'tháng',
                    'cap_unit' => 'VND',
                    'cond' => '6%; hoàn thêm 2% (tổng 8%) khi Chủ Thẻ có Tài Khoản Nhận Lương và Giao Dịch Lương Chuyển Khoản Hợp Lệ từ 10.000.000đ/tháng. Trần 200.000đ/tháng (theo tháng dương lịch), dùng chung với nhóm Ăn uống.',
                ],
            ],
            'Giải trí (Entertainment)' => [
                [
                    'pct' => 1,
                    'cond' => 'Hoàn 1% cho giao dịch thuộc danh mục Giải trí; không giới hạn số tiền hoàn.',
                ],
            ],
            'Khác' => [
                [
                    'pct' => 0.3,
                    'cond' => 'Mọi Giao Dịch Hợp Lệ khác không thuộc các danh mục nêu trên: hoàn 0,3%. Tài liệu không liệt kê mã MCC cho nhóm này.',
                ],
            ],
        ],
    ],

    // =====================================================================
    // ACB Visa Signature / Privilege Visa Signature — thể lệ 01/04/2026–31/03/2027
    // (tích điểm ACB Rewards, 01 điểm = 01 VND)
    // =====================================================================
    'acb-visa-signature' => [
        'source_page' => '1',
        'rows' => [
            'Nhà hàng, địa điểm ăn uống' => [
                ['pct' => 5, 'cap' => 500000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Mỗi 1.000 VND chi tiêu tích lũy 50 điểm ACB Rewards; tối đa 500.000 điểm/tháng (dùng chung với vé máy bay, khách sạn, đại lý du lịch).'],
            ],
            'Đại lý du lịch' => [
                ['pct' => 5, 'cap' => 500000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Mỗi 1.000 VND chi tiêu tích lũy 50 điểm ACB Rewards; tối đa 500.000 điểm/tháng (dùng chung).'],
            ],
            'Vé máy bay' => [
                ['pct' => 5, 'cap' => 500000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Mỗi 1.000 VND chi tiêu tích lũy 50 điểm ACB Rewards; tối đa 500.000 điểm/tháng (dùng chung).'],
            ],
            'Phòng khách sạn' => [
                ['pct' => 5, 'cap' => 500000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Mỗi 1.000 VND chi tiêu tích lũy 50 điểm ACB Rewards; tối đa 500.000 điểm/tháng (dùng chung).'],
            ],
            'Chi tiêu khác' => [
                ['pct' => 1, 'cond' => 'Mỗi 1.000 VND chi tiêu tích lũy 10 điểm ACB Rewards; không giới hạn điểm tích.'],
            ],
        ],
    ],

    // =====================================================================
    // MB JCB Classic / Gold / Modern Youth — thông báo 02/10/2026 (từ 09/10/2026)
    // =====================================================================
    'mb-jcb-classic-gold' => [
        'source_page' => '1',
        'rows' => [
            'Dịch vụ trả phí hàng kỳ: Google Store, Apple Billing, công cụ AI' => [
                ['pct' => 10, 'min' => 500000, 'cap' => 100000, 'cap_period' => 'kỳ sao kê', 'cap_unit' => 'VND', 'cond' => 'Khi doanh số giao dịch lĩnh vực khác từ 500.000 VNĐ trở lên. Tổng hoàn hai nhóm tối đa 200.000 VNĐ/kỳ sao kê.'],
            ],
            'Di chuyển: Grab, Green SM, Be Group' => [
                ['pct' => 10, 'min' => 500000, 'cap' => 100000, 'cap_period' => 'kỳ sao kê', 'cap_unit' => 'VND', 'cond' => 'Khi doanh số giao dịch lĩnh vực khác từ 500.000 VNĐ trở lên. Tổng hoàn hai nhóm tối đa 200.000 VNĐ/kỳ sao kê.'],
            ],
        ],
    ],

    // =====================================================================
    // Techcombank Everyday — thể lệ OneU (PDF 12/09/2026), 01/05/2026–31/12/2026
    // =====================================================================
    'techcombank-everyday' => [
        'source_page' => '5',
        'rows' => [
            'Tiêu dùng online quốc tế' => [
                ['pct' => 8, 'cap' => 500000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Giao dịch từ 200.000 VNĐ. Trần 500.000 điểm/tháng. Tổng chi tiêu hợp lệ từ 15 triệu/tháng: thưởng thêm đúng số điểm đã tích (trần 500.000 điểm; từ 30 triệu: 700.000 điểm).'],
            ],
            'Tiêu dùng online nội địa' => [
                ['pct' => 5, 'cap' => 500000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Giao dịch từ 200.000 VNĐ. Trần 500.000 điểm/tháng. Tổng chi tiêu hợp lệ từ 15 triệu/tháng: thưởng thêm đúng số điểm đã tích (trần 500.000 điểm; từ 30 triệu: 700.000 điểm).'],
            ],
        ],
    ],

    // =====================================================================
    // Techcombank Visa Signature — thể lệ OneU (PDF 12/09/2026), 01/07/2026–31/12/2026
    // =====================================================================
    'techcombank-visa-signature' => [
        'source_page' => '8',
        'rows' => [
            'Nhà hàng, địa điểm ăn uống' => [
                ['pct' => 5, 'cap' => 2000000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Điểm hoàn tiền 5% (10% với nhà hàng thuộc danh sách chọn). Trần điểm hoàn tiền 2.000.000/tháng (Priority/Private 3.000.000).'],
                ['pct' => 10, 'cap' => 2000000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Chỉ áp dụng cho nhà hàng thuộc danh sách chọn của Techcombank. Trần điểm hoàn tiền 2.000.000/tháng (Priority/Private 3.000.000).'],
            ],
            'Du lịch' => [
                ['pct' => 3, 'cap' => 2000000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Điểm hoàn tiền 3%; dùng chung trần điểm hoàn tiền hàng tháng.'],
            ],
            'Khách sạn' => [
                ['pct' => 3, 'cap' => 2000000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Điểm hoàn tiền 3%; dùng chung trần điểm hoàn tiền hàng tháng.'],
            ],
            'Giáo dục (thưởng thêm 2%)' => [
                ['pct' => 2, 'min' => 100000000, 'cap' => 2000000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'type' => 'bonus', 'cond' => 'Thưởng thêm (U-Point) khi chi tiêu từ 100 triệu/tháng, giao dịch từ 30 triệu.'],
            ],
            'Bảo hiểm (thưởng thêm 2%)' => [
                ['pct' => 2, 'min' => 100000000, 'cap' => 2000000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'type' => 'bonus', 'cond' => 'Thưởng thêm (U-Point) khi chi tiêu từ 100 triệu/tháng, giao dịch từ 30 triệu.'],
            ],
            'Mua sắm (thưởng thêm 2%)' => [
                ['pct' => 2, 'min' => 50000000, 'cap' => 1000000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'type' => 'bonus', 'cond' => 'Thưởng thêm (U-Point) cho mua sắm trực tiếp ở nước ngoài khi chi tiêu từ 50 triệu/tháng (từ 100 triệu: trần 2 triệu điểm).'],
            ],
        ],
    ],

    // =====================================================================
    // VietinBank Visa Platinum Cashback — CTKM 01/09/2026–31/12/2026
    // =====================================================================
    'vietinbank-visa-platinum-cashback' => [
        'source_page' => '1',
        'rows' => [
            'Siêu thị' => [
                ['pct' => 6, 'min' => 5000000, 'cap' => 300000, 'cap_period' => 'tháng', 'cap_unit' => 'VND', 'cond' => 'Khi tổng doanh số chi tiêu tích lũy trong tháng từ 5.000.000 VNĐ. Tối đa mức hoàn 1 tháng: 350.000 VNĐ/khách hàng.'],
            ],
            'Thanh toán trực tuyến (online)' => [
                ['pct' => 3, 'min' => 5000000, 'cap' => 300000, 'cap_period' => 'tháng', 'cap_unit' => 'VND', 'cond' => 'Hình thức giao dịch thanh toán trực tuyến. Tổng doanh số tháng từ 5.000.000 VNĐ. Tối đa mức hoàn 1 tháng: 350.000 VNĐ/khách hàng.'],
            ],
            'Bảo hiểm (combo An tâm tài chính)' => [
                ['pct' => 5, 'min' => 5000000, 'cap' => 350000, 'cap_period' => 'tháng', 'cap_unit' => 'VND', 'cond' => 'Combo "An tâm tài chính"; chi thưởng theo combo có giá trị hoàn cao nhất trong tháng. Tổng doanh số tháng từ 5.000.000 VNĐ.'],
            ],
            'Chi tiêu khác' => [
                ['pct' => 0.1, 'min' => 5000000, 'cond' => 'Hoàn 0,1% cho các giao dịch chi tiêu khác; tổng doanh số tháng từ 5.000.000 VNĐ.'],
            ],
        ],
    ],

    // =====================================================================
    // #15 — MB JCB Platinum
    // =====================================================================
    'mb-jcb-platinum' => [
        'source_doc' => 'mb_jcb_platinum',
        'source_page' => '1',
        'rows' => [
            'Mua sắm online – TikTok Shop' => [
                [
                    'pct' => 10,
                    'min' => 2000000,
                    'cap' => 500000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Doanh số TikTok Shop trong kỳ sao kê ≥ 2.000.000đ; MCC 5399; tổng hoàn tối đa 500.000đ/kỳ cho cả Shopee + TikTok Shop',
                ],
            ],
            'Mua sắm online – Shopee' => [
                [
                    'pct' => 10,
                    'min' => 2000000,
                    'cap' => 500000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Doanh số Shopee trong kỳ sao kê ≥ 2.000.000đ; giao dịch có merchant_name chứa "SHOPEE"; tổng hoàn tối đa 500.000đ/kỳ cho cả Shopee + TikTok Shop',
                ],
            ],
        ],
    ],

    // =====================================================================
    // #16 — UOB One
    // =====================================================================
    'uob-one' => [
        'source_doc' => 'uob_one_cashback',
        'source_page' => '4',
        'rows' => [
            'Grab & di chuyển mặt đất' => [
                [
                    'pct' => 10,
                    'cap' => 600000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Trần chung 600.000 điểm/kỳ sao kê cho các nhóm ưu đãi (Grab & di chuyển, gói đăng ký, mua sắm, bảo hiểm)',
                ],
            ],
            'Gói đăng ký định kỳ (recurring subscriptions)' => [
                [
                    'pct' => 5,
                    'cap' => 600000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Trần chung 600.000 điểm/kỳ sao kê cho các nhóm ưu đãi',
                ],
            ],
            'Bảo hiểm' => [
                [
                    'pct' => 3,
                    'cap' => 600000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Trần chung 600.000 điểm/kỳ sao kê cho các nhóm ưu đãi',
                ],
            ],
            'Mua sắm (trung tâm thương mại & chuỗi thời trang)' => [
                [
                    'pct' => 2,
                    'cap' => 600000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Trần chung 600.000 điểm/kỳ sao kê cho các nhóm ưu đãi',
                ],
            ],
        ],
    ],

    // =====================================================================
    // #17 — VPBank Flex Mastercard — trang sản phẩm VPBank (tra 22/11/2026). Thay số liệu
    // Loyalty quý 1/2026 (15%, trần 1.000.000đ — chương trình đã hết hạn 31/03/2026).
    // =====================================================================
    'vpbank-flex' => [
        'source_doc' => 'Bieu phi the tin dung VPBank (cap nhat 10-11-2026)',
        'source_page' => 'Trang sản phẩm VPBank Flex',
        'rows' => [
            'Nhóm ưu đãi được chọn (mặc định: Ăn uống)' => [
                [
                    'pct' => 8,
                    'min' => 2000000,
                    'cap' => 500000,
                    'cap_period' => 'tháng',
                    'cap_unit' => 'điểm',
                    'cond' => 'Tính năng tín dụng: chọn 1 trong 4 gói (ăn uống — mặc định, du lịch, thể thao, mua sắm thời trang/mỹ phẩm/nước hoa); tích 8% điểm LynkiD, tối đa 500.000đ/tháng; cần tổng doanh số tín dụng hợp lệ ≥ 2.000.000đ/kỳ sao kê (trang sản phẩm VPBank, tra 22/11/2026)',
                ],
            ],
        ],
    ],

    // =====================================================================
    // #18 — Shinhan 365 Cashback Platinum
    // =====================================================================
    'shinhan-365-cashback-platinum' => [
        'source_doc' => 'shinhan_365_tnc',
        'source_page' => '1',
        'rows' => [
            'Siêu thị, cửa hàng thực phẩm' => [
                [
                    'pct' => 10,
                    'cap' => 400000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Hoàn tiền Đặc Biệt 1; chỉ áp dụng chi tiêu quẹt POS, không áp dụng trực tuyến; tổng chi tiêu kỳ sao kê ≥ 3.000.000đ',
                ],
                [
                    'pct' => 12,
                    'cap' => 400000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Hoàn tiền Đặc Biệt 1 khi đồng thời là chủ thẻ ghi nợ Shinhan Be-SAFE; chỉ áp dụng quẹt POS; tổng chi tiêu kỳ sao kê ≥ 3.000.000đ',
                ],
            ],
            'Chi tiêu quốc tế' => [
                [
                    'pct' => 3,
                    'cap' => 200000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Hoàn tiền Đặc Biệt 2; giao dịch thanh toán bằng ngoại tệ ở nước ngoài; chỉ áp dụng quẹt POS, không áp dụng trực tuyến',
                ],
            ],
        ],
    ],

    // =====================================================================
    // #19 — Shinhan MyLife Visa Bạch Kim
    // =====================================================================
    'shinhan-mylife-visa-bach-kim' => [
        'source_doc' => 'shinhan_mylife_tnc',
        'source_page' => '1',
        'rows' => [
            'Di chuyển' => [
                [
                    'pct' => 10,
                    'cap' => 300000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Điểm Đặc Biệt 10%; tối đa 300.000 điểm/danh mục, 1.200.000 điểm/kỳ sao kê; tổng chi tiêu kỳ sao kê ≥ 3.000.000đ',
                ],
            ],
            'Siêu thị, cửa hàng tiện lợi' => [
                [
                    'pct' => 10,
                    'cap' => 300000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Điểm Đặc Biệt 10%; tối đa 300.000 điểm/danh mục, 1.200.000 điểm/kỳ sao kê; tổng chi tiêu kỳ sao kê ≥ 3.000.000đ',
                ],
            ],
            'Ăn uống' => [
                [
                    'pct' => 10,
                    'cap' => 300000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Điểm Đặc Biệt 10%; tối đa 300.000 điểm/danh mục, 1.200.000 điểm/kỳ sao kê; tổng chi tiêu kỳ sao kê ≥ 3.000.000đ',
                ],
            ],
            'Giải trí' => [
                [
                    'pct' => 10,
                    'cap' => 300000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Điểm Đặc Biệt 10%; tối đa 300.000 điểm/danh mục, 1.200.000 điểm/kỳ sao kê; tổng chi tiêu kỳ sao kê ≥ 3.000.000đ',
                ],
            ],
        ],
    ],

    // =====================================================================
    // #20 — Thẻ Cake 2in1 – Gói Premium
    // =====================================================================
    'cake-2in1-premium' => [
        'source_doc' => 'cake_premium_mcc',
        'source_page' => '1.2',
        'rows' => [
            'Nhóm Giáo dục' => [
                [
                    'pct' => 20,
                    'cap' => 2000000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Cơ chế Premium; Tier 1: chi tiêu ≥ 20.000.000đ/kỳ, không yêu cầu CASA; trần 200.000đ/giao dịch; tổng hoàn tối đa 2.000.000đ/kỳ',
                ],
                [
                    'pct' => 20,
                    'cap' => 5000000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Cơ chế Premium; Tier 2: chi tiêu ≥ 20.000.000đ/kỳ và CASA bình quân ≥ 200.000.000đ; trần 200.000đ/giao dịch; tổng hoàn tối đa 5.000.000đ/kỳ',
                ],
                [
                    'pct' => 20,
                    'cap' => 10000000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Cơ chế Premium; Tier 3: chi tiêu ≥ 20.000.000đ/kỳ và CASA bình quân ≥ 500.000.000đ; trần 200.000đ/giao dịch; tổng hoàn tối đa 10.000.000đ/kỳ',
                ],
            ],
            'Nhóm Đồ điện tử, điện máy' => [
                [
                    'pct' => 20,
                    'cap' => 2000000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Cơ chế Premium; Tier 1: chi tiêu ≥ 20.000.000đ/kỳ, không yêu cầu CASA; trần 200.000đ/giao dịch; tổng hoàn tối đa 2.000.000đ/kỳ',
                ],
                [
                    'pct' => 20,
                    'cap' => 5000000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Cơ chế Premium; Tier 2: chi tiêu ≥ 20.000.000đ/kỳ và CASA bình quân ≥ 200.000.000đ; trần 200.000đ/giao dịch; tổng hoàn tối đa 5.000.000đ/kỳ',
                ],
                [
                    'pct' => 20,
                    'cap' => 10000000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Cơ chế Premium; Tier 3: chi tiêu ≥ 20.000.000đ/kỳ và CASA bình quân ≥ 500.000.000đ; trần 200.000đ/giao dịch; tổng hoàn tối đa 10.000.000đ/kỳ',
                ],
            ],
            'Nhóm Du lịch, khách sạn, hàng không' => [
                [
                    'pct' => 20,
                    'cap' => 2000000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Cơ chế Premium; Tier 1: chi tiêu ≥ 20.000.000đ/kỳ, không yêu cầu CASA; trần 200.000đ/giao dịch; tổng hoàn tối đa 2.000.000đ/kỳ',
                ],
                [
                    'pct' => 20,
                    'cap' => 5000000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Cơ chế Premium; Tier 2: chi tiêu ≥ 20.000.000đ/kỳ và CASA bình quân ≥ 200.000.000đ; trần 200.000đ/giao dịch; tổng hoàn tối đa 5.000.000đ/kỳ',
                ],
                [
                    'pct' => 20,
                    'cap' => 10000000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Cơ chế Premium; Tier 3: chi tiêu ≥ 20.000.000đ/kỳ và CASA bình quân ≥ 500.000.000đ; trần 200.000đ/giao dịch; tổng hoàn tối đa 10.000.000đ/kỳ',
                ],
            ],
        ],
    ],

    // =====================================================================
    // #21 — VPBank S Rewards Mastercard — thể lệ 05/01/2026–05/01/2027 (Shopee Xu; 1 xu ≈ 1đ)
    // Sửa 22/11/2026: trần cũ ghi 2.400.000/kỳ là sai — thể lệ: Shopee 400.000 xu/kỳ; siêu
    // thị + ăn uống + di chuyển dùng CHUNG 200.000 xu/kỳ.
    // =====================================================================
    'vpbank-s-rewards-mastercard' => [
        'source_doc' => 'vpbank_s_rewards',
        'source_page' => 'Mục 9.2 & Phụ lục MCC',
        'rows' => [
            'Mua sắm online - Shopee, ShopeeFood' => [
                [
                    'pct' => 12,
                    'min' => 5000000,
                    'cap' => 400000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'xu',
                    'cond' => 'Tổng chi tiêu hợp lệ ≥ 5.000.000đ/kỳ sao kê; 12% chi tiêu Shopee/ShopeeFood (xác định theo MID Shopee đăng ký, không theo MCC; không tích xu thanh toán hoá đơn qua Shopee); tối đa 400.000 xu/kỳ',
                ],
            ],
            'Ăn uống' => [
                [
                    'pct' => 4,
                    'min' => 5000000,
                    'cap' => 200000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'xu',
                    'cond' => 'Tổng chi tiêu hợp lệ ≥ 5.000.000đ/kỳ sao kê; MCC 5811, 5812, 5813, 5921; trần 200.000 xu/kỳ DÙNG CHUNG cho siêu thị, ăn uống, di chuyển',
                ],
            ],
            'Siêu thị' => [
                [
                    'pct' => 4,
                    'min' => 5000000,
                    'cap' => 200000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'xu',
                    'cond' => 'Tổng chi tiêu hợp lệ ≥ 5.000.000đ/kỳ sao kê; MCC 5411; trần 200.000 xu/kỳ DÙNG CHUNG cho siêu thị, ăn uống, di chuyển',
                ],
            ],
            'Di chuyển' => [
                [
                    'pct' => 4,
                    'min' => 5000000,
                    'cap' => 200000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'xu',
                    'cond' => 'Tổng chi tiêu hợp lệ ≥ 5.000.000đ/kỳ sao kê; MCC 4121, 5814; trần 200.000 xu/kỳ DÙNG CHUNG cho siêu thị, ăn uống, di chuyển',
                ],
            ],
        ],
    ],

    // =====================================================================
    // #22 — BIDV Visa Cashback 360 (tích điểm hoàn tiền; 1 điểm hoàn ≈ 1đ)
    // =====================================================================
    'bidv-visa-cashback-360' => [
        'source_doc' => 'bidv_membership_rewards_2026',
        'source_page' => '6.3',
        'rows' => [
            'Siêu thị' => [
                [
                    'pct' => 2,
                    'min' => 3000000,
                    'cap' => 300000,
                    'cap_period' => 'tháng',
                    'cap_unit' => 'điểm',
                    'cond' => 'Tổng DSGD ghi nhận trong tháng tại siêu thị (MCC 5411) từ 0 đến 10 triệu đ → 20 điểm/1.000đ; trần 300.000 điểm/tháng; tổng doanh số giao dịch ≥ 3.000.000đ/tháng',
                ],
                [
                    'pct' => 10,
                    'min' => 3000000,
                    'cap' => 300000,
                    'cap_period' => 'tháng',
                    'cap_unit' => 'điểm',
                    'cond' => 'Tổng DSGD ghi nhận trong tháng tại siêu thị (MCC 5411) từ trên 10 triệu đ → 100 điểm/1.000đ; trần 300.000 điểm/tháng; tổng doanh số giao dịch ≥ 3.000.000đ/tháng',
                ],
            ],
            'Y tế sức khỏe' => [
                [
                    'pct' => 2,
                    'min' => 3000000,
                    'cap' => 300000,
                    'cap_period' => 'tháng',
                    'cap_unit' => 'điểm',
                    'cond' => 'Lĩnh vực y tế sức khỏe (MCC 7298, 8062, 8050, 8099, 8021, 8042, 8071): 20 điểm/1.000đ; trần 300.000 điểm/tháng; tổng doanh số giao dịch ≥ 3.000.000đ/tháng',
                ],
            ],
            'Giáo dục' => [
                [
                    'pct' => 2,
                    'min' => 3000000,
                    'cap' => 300000,
                    'cap_period' => 'tháng',
                    'cap_unit' => 'điểm',
                    'cond' => 'Lĩnh vực giáo dục (MCC 8244, 8351, 8220, 8211, 8299, 8249, 8241): 20 điểm/1.000đ; trần 300.000 điểm/tháng; tổng doanh số giao dịch ≥ 3.000.000đ/tháng',
                ],
            ],
        ],
    ],

    // =====================================================================
    // #23 — OCB JCB Platinum (Phụ lục A — Danh mục MCC hoàn tiền)
    // =====================================================================
    'ocb-jcb-platinum' => [
        'source_doc' => 'ocb_jcb_platinum_update19',
        'source_page' => 'Phụ lục A',
        'rows' => [
            'Sức khỏe' => [
                [
                    'pct' => 7,
                    'cap' => 150000,
                    'cap_period' => 'kỳ',
                    'cap_unit' => 'VND',
                    'cond' => 'Bậc tiêu < 30.000.000đ/kỳ: 7% mỗi nhóm; trần 150.000đ/nhóm; tổng hoàn tối đa 700.000đ/kỳ; điều kiện ≥ 7 giao dịch hợp lệ/kỳ',
                ],
                [
                    'pct' => 15,
                    'min' => 30000000,
                    'cap' => 300000,
                    'cap_period' => 'kỳ',
                    'cap_unit' => 'VND',
                    'cond' => 'Bậc tiêu ≥ 30.000.000đ/kỳ: 15% mỗi nhóm; trần 300.000đ/nhóm; tổng hoàn tối đa 1.500.000đ/kỳ; điều kiện ≥ 7 giao dịch hợp lệ/kỳ',
                ],
            ],
            'Bảo hiểm' => [
                [
                    'pct' => 7,
                    'cap' => 150000,
                    'cap_period' => 'kỳ',
                    'cap_unit' => 'VND',
                    'cond' => 'Bậc tiêu < 30.000.000đ/kỳ: 7% mỗi nhóm; trần 150.000đ/nhóm; tổng hoàn tối đa 700.000đ/kỳ; điều kiện ≥ 7 giao dịch hợp lệ/kỳ',
                ],
                [
                    'pct' => 15,
                    'min' => 30000000,
                    'cap' => 300000,
                    'cap_period' => 'kỳ',
                    'cap_unit' => 'VND',
                    'cond' => 'Bậc tiêu ≥ 30.000.000đ/kỳ: 15% mỗi nhóm; trần 300.000đ/nhóm; tổng hoàn tối đa 1.500.000đ/kỳ; điều kiện ≥ 7 giao dịch hợp lệ/kỳ',
                ],
            ],
        ],
    ],

    // =====================================================================
    // #7 — VPBank Super Shopee Platinum Visa ("Thể lệ ưu đãi dài hạn")
    // HỒ SƠ MÔ TẢ: VPBank KHÔNG công bố danh sách mã MCC cụ thể; các dòng
    // included chỉ mô tả quyền lợi theo danh mục/ĐVCNT.
    // =====================================================================
    'vpbank-super-shopee-platinum-visa' => [
        'source_doc' => 'vpbank-super-shopee-terms',
        'source_page' => '7.1',
        'rows' => [
            'Giao dịch tại Shopee, ShopeeFood' => [
                [
                    'pct' => 10,
                    'min' => 4000000,
                    'cap' => 400000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Tổng doanh số giao dịch của Khách hàng đạt từ 4.000.000đ trong kỳ sao kê xét hoàn tiền; số tiền hoàn tối đa 400.000đ/kỳ sao kê.',
                ],
            ],
            'Giao dịch ăn uống, siêu thị (Co.op, BigC, Lottemart, Winmart), Grab/Be' => [
                [
                    'pct' => 2,
                    'min' => 4000000,
                    'cap' => 200000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Tổng doanh số giao dịch của Khách hàng đạt từ 4.000.000đ trong kỳ sao kê xét hoàn tiền; số tiền hoàn tối đa 200.000đ/kỳ sao kê.',
                ],
            ],
            'Tất cả giao dịch còn lại' => [
                [
                    'pct' => 0.1,
                    'cond' => 'Hoàn 0,1% cho toàn bộ giao dịch còn lại; không giới hạn số tiền hoàn.',
                ],
            ],
        ],
    ],

    // =====================================================================
    // #34 — VIB Online Plus 2in1 (Chương trình điểm thưởng/hoàn tiền VIB, mục 2.6)
    // HỒ SƠ MÔ TẢ theo KÊNH giao dịch; VIB công bố loại trừ MCC 4900, 4814.
    // =====================================================================
    'vib-online-plus-2in1' => [
        'source_page' => '2.6',
        'rows' => [
            'Chi tiêu trực tuyến nước ngoài' => [
                [
                    'pct' => 5,
                    'cap' => 600000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Giao dịch chi tiêu trực tuyến tại ĐVCNT ngoài lãnh thổ Việt Nam và thực hiện bằng ngoại tệ; điểm thưởng tối đa 600.000 điểm/kỳ sao kê.',
                ],
            ],
            'Chi tiêu trực tuyến khác' => [
                [
                    'pct' => 3,
                    'cap' => 600000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'điểm',
                    'cond' => 'Giao dịch chi tiêu trực tuyến còn lại; điểm thưởng tối đa 600.000 điểm/kỳ sao kê.',
                ],
            ],
            'Giao dịch chi tiêu còn lại' => [
                [
                    'pct' => 0.1,
                    'cond' => 'Toàn bộ giá trị giao dịch chi tiêu còn lại trong kỳ (không phải giao dịch thanh toán trực tuyến), gồm cả thanh toán hóa đơn phí bảo hiểm Prudential của Chủ Thẻ cho chính Chủ Thẻ qua MyVIB; tối đa 600.000 điểm/kỳ sao kê.',
                ],
            ],
            'Giao dịch có lưu thông tin Thẻ (card-on-file)' => [
                [
                    'cap' => 100000,
                    'cap_period' => 'kỳ sao kê',
                    'cap_unit' => 'VND',
                    'cond' => 'Hoàn tiền 50.000đ/giao dịch lưu thông tin Thẻ tại ĐVCNT trực tuyến (Grab, Netflix, Tiki, Agoda, Booking.com, iTunes, CH Play, Spotify, Traveloka). Giao dịch từ ngày phát hành thẻ đến trước ngày lập bảng sao kê của kỳ sao kê thứ 03.',
                    'exc' => 'Số tiền hoàn tối đa 100.000đ/kỳ sao kê và tối đa 300.000đ/Khách hàng. Đây là hoàn tiền, không phải điểm thưởng.',
                ],
            ],
        ],
    ],

    // =====================================================================
    // Sacombank Tiki Platinum — "Điều kiện và điều khoản hoàn tiền thẻ tín dụng
    // Sacombank Tiki Platinum"
    // =====================================================================
    'sacombank-tiki-platinum' => [
        'source_page' => 'Mục 1',
        'rows' => [
            'Tiki, Ticketbox (thanh toán online)' => [
                ['pct' => 15, 'cap' => 600000, 'cap_period' => 'kỳ TBGD', 'cap_unit' => 'VND', 'cond' => 'Trong 180 ngày kể từ ngày kích hoạt thẻ. Thanh toán online trên website/ứng dụng Tiki, Ticketbox (không gồm thanh toán hóa đơn tại Tiki). Trần chung 600.000đ/kỳ.'],
                ['pct' => 10, 'cap' => 600000, 'cap_period' => 'kỳ TBGD', 'cap_unit' => 'VND', 'cond' => 'Từ ngày thứ 181 đến khi thẻ được thanh lý. Trần chung 600.000đ/kỳ.'],
            ],
            'Thanh toán online tại đơn vị khác' => [
                ['pct' => 3, 'cap' => 600000, 'cap_period' => 'kỳ TBGD', 'cap_unit' => 'VND', 'cond' => 'Thanh toán online tại ĐVCNT khác (không phải Tiki và MCC đặc biệt). Trần chung 600.000đ/kỳ.'],
            ],
            'Giao dịch khác' => [
                ['pct' => 0.5, 'cap' => 600000, 'cap_period' => 'kỳ TBGD', 'cap_unit' => 'VND', 'cond' => 'Các giao dịch còn lại (gồm MCC đặc biệt). Trần chung 600.000đ/kỳ; tối thiểu 10.000đ/kỳ.'],
            ],
        ],
    ],

    // =====================================================================
    // OCB iGen Mastercard Platinum — Thể lệ bản 1.9 (01/06/2026–31/05/2027)
    // =====================================================================
    'ocb-igen-mastercard-platinum' => [
        'source_page' => 'Mục 8',
        'rows' => [
            'Thương mại điện tử: Shopee, TikTok Shop' => [
                ['pct' => 7, 'min' => 5000000, 'max' => 30000000, 'cap' => 350000, 'cap_period' => 'tháng', 'cap_unit' => 'VND', 'cond' => 'Tổng chi tiêu từ 5 đến dưới 30 triệu/tháng; tổng hoàn tối đa 500.000đ/tháng.'],
                ['pct' => 12, 'min' => 30000000, 'cap' => 700000, 'cap_period' => 'tháng', 'cap_unit' => 'VND', 'cond' => 'Tổng chi tiêu từ 30 triệu/tháng; tổng hoàn tối đa 1.000.000đ/tháng.'],
            ],
            'Giao dịch qua Apple Pay, Google Pay' => [
                ['pct' => 3, 'min' => 5000000, 'max' => 30000000, 'cap' => 150000, 'cap_period' => 'tháng', 'cap_unit' => 'VND', 'cond' => 'Tổng chi tiêu từ 5 đến dưới 30 triệu/tháng; tổng hoàn tối đa 500.000đ/tháng.'],
                ['pct' => 3, 'min' => 30000000, 'cap' => 300000, 'cap_period' => 'tháng', 'cap_unit' => 'VND', 'cond' => 'Tổng chi tiêu từ 30 triệu/tháng; tổng hoàn tối đa 1.000.000đ/tháng.'],
            ],
        ],
    ],

    // =====================================================================
    // OCB Mastercard Lifestyle — Thể lệ cập nhật 11/11/2026 (01/06/2026–31/05/2027)
    // =====================================================================
    'ocb-mastercard-lifestyle' => [
        'source_page' => 'Mục 8, Phụ lục MCC',
        'rows' => [
            'Giải trí' => [
                ['pct' => 7, 'max' => 30000000, 'cap' => 600000, 'cap_period' => 'tháng', 'cap_unit' => 'VND', 'cond' => 'Tổng chi tiêu dưới 30 triệu/tháng; cần ≥7 giao dịch hợp lệ/tháng; tổng hoàn tối đa 700.000đ/tháng.'],
                ['pct' => 15, 'min' => 30000000, 'cap' => 1200000, 'cap_period' => 'tháng', 'cap_unit' => 'VND', 'cond' => 'Tổng chi tiêu từ 30 triệu/tháng; cần ≥7 giao dịch hợp lệ/tháng; tổng hoàn tối đa 1.500.000đ/tháng.'],
            ],
            'Làm đẹp & Chăm sóc cá nhân — Spa, Gym, Pilates' => [
                ['pct' => 3, 'max' => 30000000, 'cap' => 150000, 'cap_period' => 'tháng', 'cap_unit' => 'VND', 'cond' => 'Tổng chi tiêu dưới 30 triệu/tháng; trần dùng chung nhóm Làm đẹp & Chăm sóc cá nhân; cần ≥7 giao dịch hợp lệ/tháng.'],
                ['pct' => 7, 'min' => 30000000, 'cap' => 300000, 'cap_period' => 'tháng', 'cap_unit' => 'VND', 'cond' => 'Tổng chi tiêu từ 30 triệu/tháng; trần dùng chung nhóm Làm đẹp & Chăm sóc cá nhân; cần ≥7 giao dịch hợp lệ/tháng.'],
            ],
            'Làm đẹp & Chăm sóc cá nhân — Mua sắm thời trang, mỹ phẩm' => [
                ['pct' => 3, 'max' => 30000000, 'cap' => 150000, 'cap_period' => 'tháng', 'cap_unit' => 'VND', 'cond' => 'Tổng chi tiêu dưới 30 triệu/tháng; trần dùng chung nhóm Làm đẹp & Chăm sóc cá nhân; cần ≥7 giao dịch hợp lệ/tháng.'],
                ['pct' => 7, 'min' => 30000000, 'cap' => 300000, 'cap_period' => 'tháng', 'cap_unit' => 'VND', 'cond' => 'Tổng chi tiêu từ 30 triệu/tháng; trần dùng chung nhóm Làm đẹp & Chăm sóc cá nhân; cần ≥7 giao dịch hợp lệ/tháng.'],
            ],
        ],
    ],

    // =====================================================================
    // BVBank Visa Ms. / JCB Ms. — Thể lệ "Tích điểm ngay – Nhận quà mê say"
    // (22/09/2026–31/12/2026), mục 6.2.2.5–6.2.2.6
    // =====================================================================
    'bvbank-visa-ms' => [
        'source_page' => 'Mục 6.2.2.5',
        'rows' => [
            'Shopee, TikTok Shop, Lazada' => [
                ['pct' => 2, 'min' => 3000000, 'max' => 15000000, 'cap' => 100000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Tổng doanh số từ 3 đến dưới 15 triệu/tháng.'],
                ['pct' => 5, 'min' => 15000000, 'cap' => 200000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Tổng doanh số từ 15 triệu/tháng.'],
            ],
            'Giao dịch trực tuyến khác' => [
                ['pct' => 0.5, 'min' => 3000000, 'max' => 15000000, 'cap' => 100000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Tổng doanh số từ 3 đến dưới 15 triệu/tháng.'],
                ['pct' => 0.5, 'min' => 15000000, 'cap' => 200000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Tổng doanh số từ 15 triệu/tháng.'],
            ],
            'Metro Hồ Chí Minh' => [
                ['pct' => 100, 'min' => 3000000, 'max' => 15000000, 'cap' => 50000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Tổng doanh số từ 3 đến dưới 15 triệu/tháng.'],
                ['pct' => 100, 'min' => 15000000, 'cap' => 100000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Tổng doanh số từ 15 triệu/tháng.'],
            ],
        ],
    ],
    'bvbank-jcb-ms' => [
        'source_page' => 'Mục 6.2.2.6',
        'rows' => [
            'Lazada, Shopee, Tiki' => [
                ['pct' => 1, 'min' => 3000000, 'cap' => 100000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Chỉ tích điểm khi tổng doanh số từ 3 triệu/tháng.'],
            ],
            'Cửa hàng mỹ phẩm' => [
                ['pct' => 2, 'min' => 3000000, 'cap' => 200000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Chỉ tích điểm khi tổng doanh số từ 3 triệu/tháng.'],
            ],
        ],
    ],

    // =====================================================================
    // Shinhan Visa Hi-Point — T&C chương trình tích điểm (PDF 07/01/2026), mục 2
    // =====================================================================
    'shinhan-visa-hi-point-chuan' => [
        'source_page' => 'Mục 2',
        'rows' => [
            'Đối tác Shinhan (Điểm Đặc Biệt I)' => [
                ['pct' => 5, 'min' => 3000000, 'cap' => 400000, 'cap_period' => 'kỳ sao kê', 'cap_unit' => 'điểm', 'cond' => 'Tổng chi tiêu kỳ sao kê từ 3.000.000đ.'],
            ],
            'Siêu thị, cửa hàng tiện lợi (Điểm Đặc Biệt II)' => [
                ['pct' => 1, 'min' => 3000000, 'cap' => 200000, 'cap_period' => 'kỳ sao kê', 'cap_unit' => 'điểm', 'cond' => 'Tổng chi tiêu kỳ sao kê từ 3.000.000đ.'],
            ],
            'Mọi chi tiêu khác (Điểm Cố Định)' => [
                ['pct' => 0.3, 'cond' => 'Không giới hạn điểm, không yêu cầu chi tiêu tối thiểu.'],
            ],
        ],
    ],
    'shinhan-visa-hi-point-vang' => [
        'source_page' => 'Mục 2',
        'rows' => [
            'Đối tác Shinhan (Điểm Đặc Biệt I)' => [
                ['pct' => 5, 'min' => 3000000, 'cap' => 400000, 'cap_period' => 'kỳ sao kê', 'cap_unit' => 'điểm', 'cond' => 'Tổng chi tiêu kỳ sao kê từ 3.000.000đ.'],
            ],
            'Siêu thị, cửa hàng tiện lợi (Điểm Đặc Biệt II)' => [
                ['pct' => 1, 'min' => 3000000, 'cap' => 200000, 'cap_period' => 'kỳ sao kê', 'cap_unit' => 'điểm', 'cond' => 'Tổng chi tiêu kỳ sao kê từ 3.000.000đ; trần dùng chung với ẩm thực.'],
            ],
            'Nhà hàng ăn uống (Điểm Đặc Biệt II)' => [
                ['pct' => 1, 'min' => 3000000, 'cap' => 200000, 'cap_period' => 'kỳ sao kê', 'cap_unit' => 'điểm', 'cond' => 'Tổng chi tiêu kỳ sao kê từ 3.000.000đ; trần dùng chung với siêu thị.'],
            ],
            'Mọi chi tiêu khác (Điểm Cố Định)' => [
                ['pct' => 0.3, 'cond' => 'Không giới hạn điểm, không yêu cầu chi tiêu tối thiểu.'],
            ],
        ],
    ],
    'shinhan-visa-hi-point-bach-kim' => [
        'source_page' => 'Mục 2',
        'rows' => [
            'Đối tác Shinhan (Điểm Đặc Biệt I)' => [
                ['pct' => 5, 'min' => 3000000, 'cap' => 400000, 'cap_period' => 'kỳ sao kê', 'cap_unit' => 'điểm', 'cond' => 'Tổng chi tiêu kỳ sao kê từ 3.000.000đ.'],
            ],
            'Siêu thị, cửa hàng tiện lợi (Điểm Đặc Biệt II)' => [
                ['pct' => 2, 'min' => 3000000, 'cap' => 200000, 'cap_period' => 'kỳ sao kê', 'cap_unit' => 'điểm', 'cond' => 'Tổng chi tiêu kỳ sao kê từ 3.000.000đ; trần dùng chung với ẩm thực, quốc tế.'],
            ],
            'Nhà hàng ăn uống (Điểm Đặc Biệt II)' => [
                ['pct' => 2, 'min' => 3000000, 'cap' => 200000, 'cap_period' => 'kỳ sao kê', 'cap_unit' => 'điểm', 'cond' => 'Tổng chi tiêu kỳ sao kê từ 3.000.000đ; trần dùng chung.'],
            ],
            'Chi tiêu quốc tế (Điểm Đặc Biệt II)' => [
                ['pct' => 2, 'min' => 3000000, 'cap' => 200000, 'cap_period' => 'kỳ sao kê', 'cap_unit' => 'điểm', 'cond' => 'Thanh toán bằng ngoại tệ; tổng chi tiêu kỳ sao kê từ 3.000.000đ; trần dùng chung.'],
            ],
            'Mọi chi tiêu khác (Điểm Cố Định)' => [
                ['pct' => 0.4, 'cond' => 'Không giới hạn điểm, không yêu cầu chi tiêu tối thiểu.'],
            ],
        ],
    ],

    // =====================================================================
    // Techcombank Spark — thể lệ OneU (PDF 12/09/2026), 01/05/2026–31/12/2026;
    // DS MCC Spark (15/10/2026). Bốn template (mỗi lựa chọn lĩnh vực) dùng chung
    // dữ liệu; `product_name` gộp kết quả "Tra cứu MCC" về một sản phẩm.
    // =====================================================================
    'techcombank-spark-du-lich' => [
        'source_page' => '8',
        'product_name' => 'Techcombank Spark',
        'rows' => [
            'Du lịch' => [['pct' => 8, 'cap' => 500000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Khi khách hàng chọn lĩnh vực Du lịch (đổi tối đa 1 lần/ngày). Trần 500.000 điểm/tháng gồm thẻ phụ.']],
            'Thời trang' => [['pct' => 8, 'cap' => 500000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Khi khách hàng chọn lĩnh vực Thời trang. Trần 500.000 điểm/tháng gồm thẻ phụ.']],
            'Giải trí' => [['pct' => 8, 'cap' => 500000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Khi khách hàng chọn lĩnh vực Giải trí. Trần 500.000 điểm/tháng gồm thẻ phụ.']],
            'Nhà hàng (Ẩm thực)' => [['pct' => 2, 'cap' => 500000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Khi khách hàng chọn lĩnh vực Ẩm thực. Trần 500.000 điểm/tháng gồm thẻ phụ.']],
            'Tiêu dùng Online' => [['pct' => 2, 'cap' => 500000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Khi khách hàng chọn lĩnh vực Tiêu dùng Online. Trần 500.000 điểm/tháng gồm thẻ phụ.']],
            'Giao dịch khác' => [['pct' => 0.1, 'cap' => 500000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Lĩnh vực không được chọn và giao dịch khác. Trần 500.000 điểm/tháng gồm thẻ phụ.']],
        ],
    ],
    'techcombank-spark-thoi-trang' => [
        'source_page' => '8',
        'product_name' => 'Techcombank Spark',
        'rows' => [
            'Du lịch' => [['pct' => 8, 'cap' => 500000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Khi khách hàng chọn lĩnh vực Du lịch (đổi tối đa 1 lần/ngày). Trần 500.000 điểm/tháng gồm thẻ phụ.']],
            'Thời trang' => [['pct' => 8, 'cap' => 500000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Khi khách hàng chọn lĩnh vực Thời trang. Trần 500.000 điểm/tháng gồm thẻ phụ.']],
            'Giải trí' => [['pct' => 8, 'cap' => 500000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Khi khách hàng chọn lĩnh vực Giải trí. Trần 500.000 điểm/tháng gồm thẻ phụ.']],
            'Nhà hàng (Ẩm thực)' => [['pct' => 2, 'cap' => 500000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Khi khách hàng chọn lĩnh vực Ẩm thực. Trần 500.000 điểm/tháng gồm thẻ phụ.']],
            'Tiêu dùng Online' => [['pct' => 2, 'cap' => 500000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Khi khách hàng chọn lĩnh vực Tiêu dùng Online. Trần 500.000 điểm/tháng gồm thẻ phụ.']],
            'Giao dịch khác' => [['pct' => 0.1, 'cap' => 500000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Lĩnh vực không được chọn và giao dịch khác. Trần 500.000 điểm/tháng gồm thẻ phụ.']],
        ],
    ],
    'techcombank-spark-am-thuc' => [
        'source_page' => '8',
        'product_name' => 'Techcombank Spark',
        'rows' => [
            'Du lịch' => [['pct' => 8, 'cap' => 500000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Khi khách hàng chọn lĩnh vực Du lịch (đổi tối đa 1 lần/ngày). Trần 500.000 điểm/tháng gồm thẻ phụ.']],
            'Thời trang' => [['pct' => 8, 'cap' => 500000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Khi khách hàng chọn lĩnh vực Thời trang. Trần 500.000 điểm/tháng gồm thẻ phụ.']],
            'Giải trí' => [['pct' => 8, 'cap' => 500000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Khi khách hàng chọn lĩnh vực Giải trí. Trần 500.000 điểm/tháng gồm thẻ phụ.']],
            'Nhà hàng (Ẩm thực)' => [['pct' => 2, 'cap' => 500000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Khi khách hàng chọn lĩnh vực Ẩm thực. Trần 500.000 điểm/tháng gồm thẻ phụ.']],
            'Tiêu dùng Online' => [['pct' => 2, 'cap' => 500000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Khi khách hàng chọn lĩnh vực Tiêu dùng Online. Trần 500.000 điểm/tháng gồm thẻ phụ.']],
            'Giao dịch khác' => [['pct' => 0.1, 'cap' => 500000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Lĩnh vực không được chọn và giao dịch khác. Trần 500.000 điểm/tháng gồm thẻ phụ.']],
        ],
    ],
    'techcombank-spark-online' => [
        'source_page' => '8',
        'product_name' => 'Techcombank Spark',
        'rows' => [
            'Du lịch' => [['pct' => 8, 'cap' => 500000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Khi khách hàng chọn lĩnh vực Du lịch (đổi tối đa 1 lần/ngày). Trần 500.000 điểm/tháng gồm thẻ phụ.']],
            'Thời trang' => [['pct' => 8, 'cap' => 500000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Khi khách hàng chọn lĩnh vực Thời trang. Trần 500.000 điểm/tháng gồm thẻ phụ.']],
            'Giải trí' => [['pct' => 8, 'cap' => 500000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Khi khách hàng chọn lĩnh vực Giải trí. Trần 500.000 điểm/tháng gồm thẻ phụ.']],
            'Nhà hàng (Ẩm thực)' => [['pct' => 2, 'cap' => 500000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Khi khách hàng chọn lĩnh vực Ẩm thực. Trần 500.000 điểm/tháng gồm thẻ phụ.']],
            'Tiêu dùng Online' => [['pct' => 2, 'cap' => 500000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Khi khách hàng chọn lĩnh vực Tiêu dùng Online. Trần 500.000 điểm/tháng gồm thẻ phụ.']],
            'Giao dịch khác' => [['pct' => 0.1, 'cap' => 500000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Lĩnh vực không được chọn và giao dịch khác. Trần 500.000 điểm/tháng gồm thẻ phụ.']],
        ],
    ],

    // =====================================================================
    // MSB Visa Travel — Điều khoản hoàn tiền (TnC-hoan-tien-the-Visa-Travel-202604-1.pdf), Điều 4
    // =====================================================================
    'msb-visa-travel' => [
        'source_page' => '3',
        'rows' => [
            'Ăn uống ở nước ngoài' => [['pct' => 6, 'cap' => 600000, 'cap_period' => 'kỳ sao kê', 'cap_unit' => 'điểm', 'cond' => 'Chỉ ăn uống tại nước ngoài. Trần 600.000 điểm/kỳ dùng chung 6 lĩnh vực; 1 điểm = 1đ.']],
            'Khách sạn' => [['pct' => 6, 'cap' => 600000, 'cap_period' => 'kỳ sao kê', 'cap_unit' => 'điểm', 'cond' => 'Trần 600.000 điểm/kỳ dùng chung 6 lĩnh vực; 1 điểm = 1đ.']],
            'Hàng không' => [['pct' => 6, 'cap' => 600000, 'cap_period' => 'kỳ sao kê', 'cap_unit' => 'điểm', 'cond' => 'Trần 600.000 điểm/kỳ dùng chung 6 lĩnh vực; 1 điểm = 1đ.']],
            'Phương tiện giao thông (Grab, Be, Xanh SM, taxi…)' => [['pct' => 6, 'cap' => 600000, 'cap_period' => 'kỳ sao kê', 'cap_unit' => 'điểm', 'cond' => 'Trần 600.000 điểm/kỳ dùng chung 6 lĩnh vực; 1 điểm = 1đ.']],
            'Du lịch – Cửa hàng miễn thuế (Duty Free)' => [['pct' => 6, 'cap' => 600000, 'cap_period' => 'kỳ sao kê', 'cap_unit' => 'điểm', 'cond' => 'Trần 600.000 điểm/kỳ dùng chung 6 lĩnh vực; 1 điểm = 1đ.']],
            'Du lịch (Traveloka, Agoda, Booking.vn…)' => [['pct' => 6, 'cap' => 600000, 'cap_period' => 'kỳ sao kê', 'cap_unit' => 'điểm', 'cond' => 'Trần 600.000 điểm/kỳ dùng chung 6 lĩnh vực; 1 điểm = 1đ.']],
        ],
    ],

    // =====================================================================
    // Eximbank Visa Platinum Cash Back — Điều kiện và điều khoản hiệu lực 01/07/2025, mục 4–5
    // =====================================================================
    'eximbank-visa-platinum-cashback' => [
        'source_page' => '1',
        'rows' => [
            // Thể lệ hiệu lực 01/09/2026 (cập nhật 26/11/2026).
            'Bệnh viện' => [['pct' => 5, 'cap' => 500000, 'cap_period' => 'tháng', 'cap_unit' => 'VND', 'cond' => 'Tổng hoàn tối đa 500.000đ/tháng dương lịch cho mọi loại chi tiêu.']],
            'Giáo dục' => [['pct' => 3, 'cap' => 500000, 'cap_period' => 'tháng', 'cap_unit' => 'VND', 'cond' => 'Tổng hoàn tối đa 500.000đ/tháng dương lịch cho mọi loại chi tiêu.']],
            'Nhà hàng, quán ăn, quán bar' => [['pct' => 3, 'cap' => 500000, 'cap_period' => 'tháng', 'cap_unit' => 'VND', 'cond' => 'Tổng hoàn tối đa 500.000đ/tháng dương lịch cho mọi loại chi tiêu.']],
            'Taxi, gọi xe công nghệ (Grab, Be, Mai Linh, Vinasun…)' => [['pct' => 10, 'cap' => 500000, 'cap_period' => 'tháng', 'cap_unit' => 'VND', 'cond' => 'Tổng hoàn tối đa 500.000đ/tháng dương lịch cho mọi loại chi tiêu.']],
            'Bảo hiểm' => [['pct' => 2, 'cap' => 500000, 'cap_period' => 'tháng', 'cap_unit' => 'VND', 'cond' => 'Tổng hoàn tối đa 500.000đ/tháng dương lịch cho mọi loại chi tiêu.']],
            'Chi tiêu khác' => [['pct' => 0, 'cap' => 500000, 'cap_period' => 'tháng', 'cap_unit' => 'VND', 'cond' => 'Không hoàn; mức tối thiểu để được hoàn 100.000đ/tháng.']],
        ],
    ],

    // OCB Liobank — đăng ký 2 nhóm/tháng, tỷ lệ tháng 11/2026; trần chung 500.000đ/tháng.
    'ocb-liobank' => (function (): array {
        $row = fn (float $pct): array => [['pct' => $pct, 'cap' => 500000, 'cap_period' => 'tháng', 'cap_unit' => 'VND', 'cond' => 'Tỷ lệ tháng 11/2026, chỉ khi đăng ký nhóm này trên app Liobank (2 nhóm/tháng). Tổng hoàn tối đa 500.000đ/tháng dương lịch; tỷ lệ OCB cập nhật ngày 01 hằng tháng.']];

        return [
            'source_page' => '2',
            'rows' => [
                'Nhà hàng & cafe (dịch vụ ăn uống và nhà hàng)' => $row(1),
                'Siêu thị và tạp hoá' => $row(1),
                'Taxi (truyền thống và công nghệ)' => $row(1),
                'Rạp chiếu phim' => $row(3),
            ],
        ];
    })(),

    // SeABank Visa FlexCard — chọn 1–3/6 danh mục; trần chung theo chi tiêu tháng.
    'seabank-visa-flexcard' => (function (): array {
        $tiers = fn (float $pct, string $cond): array => [
            ['pct' => $pct, 'min' => 50000000, 'cap' => 1000000, 'cap_period' => 'tháng', 'cap_unit' => 'VND', 'cond' => $cond.' Chi tiêu tháng trên 50 triệu: tối đa 1.000.000đ.'],
            ['pct' => $pct, 'min' => 10000000, 'max' => 50000000, 'cap' => 600000, 'cap_period' => 'tháng', 'cap_unit' => 'VND', 'cond' => $cond.' Chi tiêu tháng 10–50 triệu: tối đa 600.000đ.'],
            ['pct' => $pct, 'min' => 5000000, 'max' => 10000000, 'cap' => 300000, 'cap_period' => 'tháng', 'cap_unit' => 'VND', 'cond' => $cond.' Chi tiêu tháng 5–dưới 10 triệu: tối đa 300.000đ; dưới 5 triệu không hoàn.'],
        ];

        return [
            'source_page' => '1',
            'rows' => [
                'Siêu thị, cửa hàng tiện lợi' => $tiers(15, 'Khi chọn danh mục này.'),
                'Mua sắm trực tuyến – TikTok Shop' => $tiers(10, 'Khi chọn danh mục Mua sắm trực tuyến; nhận diện theo nội dung giao dịch.'),
                'Mua sắm trực tuyến (website, sàn TMĐT)' => $tiers(1, 'Khi chọn danh mục Mua sắm trực tuyến (mặc định); trừ MCC 5960, 6300.'),
                'Ăn uống (đồ ăn nhanh)' => $tiers(8, 'Khi chọn danh mục này; chỉ MCC 5814.'),
                'Giáo dục' => $tiers(5, 'Khi chọn danh mục này.'),
                'Bảo hiểm' => $tiers(3, 'Khi chọn danh mục này; 3% đối tác liên kết SeABank, 2% bảo hiểm khác.'),
                'Du lịch, hàng không, khách sạn' => $tiers(3, 'Khi chọn danh mục này; 3% nước ngoài, 2% nội địa.'),
            ],
        ];
    })(),

    // =====================================================================
    // VIB Cash Back — thể lệ 06/03/2025, mục 2.3.2 Chương trình 2
    // =====================================================================
    'vib-cash-back' => (function (): array {
        $cond = 'Khi đăng ký nhóm này (1 trong 3 nhóm); bậc theo tổng chi tiêu kỳ sao kê liền trước.';
        $tiers = [
            ['pct' => 5, 'max' => 50000000, 'cap' => 800000, 'cap_period' => 'kỳ sao kê', 'cap_unit' => 'điểm', 'cond' => $cond.' Đến 50 triệu.'],
            ['pct' => 8, 'min' => 50000000, 'max' => 100000000, 'cap' => 1000000, 'cap_period' => 'kỳ sao kê', 'cap_unit' => 'điểm', 'cond' => $cond.' Trên 50 đến 100 triệu.'],
            ['pct' => 10, 'min' => 100000000, 'cap' => 2000000, 'cap_period' => 'kỳ sao kê', 'cap_unit' => 'điểm', 'cond' => $cond.' Trên 100 triệu.'],
        ];

        return [
            'source_doc' => 'Chuong_trinh_diem_thuong_hoan_tien_the_tin_dung_VIB',
            'source_page' => 'Mục 2.3.2',
            'rows' => [
                'Ẩm thực, nhà hàng (nhóm 1)' => $tiers,
                'Giải trí (nhóm 2)' => $tiers,
                'Marketing, quảng cáo (nhóm 3)' => $tiers,
            ],
        ];
    })(),

    // =====================================================================
    // VIB Family Link — thể lệ 06/03/2025, mục 2.7.2 Chương trình 2
    // =====================================================================
    'vib-family-link' => (function (): array {
        $cond = 'Khi đăng ký nhóm này (1 trong 3 nhóm); bậc theo tổng chi tiêu kỳ sao kê liền trước của thẻ đăng ký và thẻ liên kết. Tối đa 500.000 điểm/nhóm, 1.000.000 điểm/kỳ.';
        $tiers = [
            ['pct' => 5, 'max' => 50000000, 'cap' => 500000, 'cap_period' => 'kỳ sao kê', 'cap_unit' => 'điểm', 'cond' => $cond.' Đến 50 triệu.'],
            ['pct' => 8, 'min' => 50000000, 'max' => 100000000, 'cap' => 500000, 'cap_period' => 'kỳ sao kê', 'cap_unit' => 'điểm', 'cond' => $cond.' Trên 50 đến 100 triệu.'],
            ['pct' => 10, 'min' => 100000000, 'cap' => 500000, 'cap_period' => 'kỳ sao kê', 'cap_unit' => 'điểm', 'cond' => $cond.' Trên 100 triệu.'],
        ];

        return [
            'source_doc' => 'Chuong_trinh_diem_thuong_hoan_tien_the_tin_dung_VIB',
            'source_page' => 'Mục 2.7.2',
            'rows' => [
                'Giáo dục (nhóm 1)' => $tiers,
                'Y tế, bệnh viện, nhà thuốc (nhóm 2)' => $tiers,
                'Bảo hiểm (nhóm 3)' => $tiers,
            ],
        ];
    })(),

    // =====================================================================
    // SeABank Visa Platinum — Thể lệ cashback thẻ tín dụng Visa Platinum
    // =====================================================================
    'seabank-visa-platinum' => [
        'source_doc' => 'Thể lệ cashback thẻ tín dụng Visa Platinum',
        'source_page' => '1',
        'rows' => [
            'Thanh toán tại POS bằng ngoại tệ (nước ngoài)' => [
                ['pct' => 3, 'cap' => 3000000, 'cap_period' => 'tháng', 'cap_unit' => 'điểm', 'cond' => 'Giao dịch thanh toán tại POS bằng ngoại tệ (giá trị quy đổi VND).'],
            ],
            'Giao dịch thanh toán khác' => [
                ['pct' => 0.3, 'cond' => 'Không giới hạn số điểm hoàn.'],
            ],
        ],
    ],

    // =====================================================================
    // SeABank Visa Signature — Ưu đãi hoàn tiền thẻ tín dụng Visa Signature
    // =====================================================================
    'seabank-visa-signature' => (function (): array {
        $cond = 'Giao dịch tối thiểu 2.000.000đ/kỳ sao kê; đổi tối đa 2.000.000 điểm/kỳ.';

        return [
            'source_doc' => 'Thể lệ cashback thẻ tín dụng Signature',
            'source_page' => '1',
            'rows' => [
                'Y tế – thuốc, tá dược, bệnh viện' => [['pct' => 10, 'min' => 2000000, 'cap' => 300000, 'cap_period' => 'kỳ sao kê', 'cap_unit' => 'VND', 'cond' => $cond]],
                'Spa – chăm sóc sắc đẹp, massage' => [['pct' => 5, 'min' => 2000000, 'cap' => 300000, 'cap_period' => 'kỳ sao kê', 'cap_unit' => 'VND', 'cond' => $cond]],
                'Nghỉ dưỡng – khách sạn, khu nghỉ mát' => [['pct' => 3, 'min' => 2000000, 'cap' => 300000, 'cap_period' => 'kỳ sao kê', 'cap_unit' => 'VND', 'cond' => $cond, 'exc' => 'Trừ MCC 3547, 3605, 3606, 3610, 3611, 3616, 3733, 3803–3806, 3809, 3810, 3817.']],
                'Dịch vụ ăn uống – nhà hàng, quán đồ uống' => [['pct' => 0.5, 'min' => 2000000, 'cond' => $cond.' Không giới hạn trần riêng.']],
            ],
        ];
    })(),

    // =====================================================================
    // SeABank SeALady Cashback — trang sản phẩm (không có PDF thể lệ)
    // =====================================================================
    'seabank-sealady-cashback' => (function (): array {
        $cap = ['cap' => 1000000, 'cap_period' => 'kỳ sao kê', 'cap_unit' => 'điểm'];

        return [
            'source_page' => 'Trang sản phẩm',
            'rows' => [
                'Chăm sóc sắc đẹp, làm đẹp (MCC 7298)' => [['pct' => 1] + $cap + ['cond' => 'Nhân 5 lần điểm so với mức 0,2% giao dịch VND.']],
                'Bảo hiểm (MCC 6300)' => [['pct' => 1] + $cap + ['cond' => 'Nhân 5 lần điểm so với mức 0,2% giao dịch VND.']],
                'Giao dịch ngoại tệ (nước ngoài)' => [['pct' => 0.4] + $cap + ['cond' => 'Giao dịch bằng ngoại tệ.']],
                'Giao dịch VND khác' => [['pct' => 0.2] + $cap + ['cond' => 'Nhân 5 lần vào ngày 8/3, 20/10, sinh nhật chủ thẻ.']],
            ],
        ];
    })(),
];
