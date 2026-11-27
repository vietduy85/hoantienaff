<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\Bank;
use App\Models\CreditCard\Category;
use App\Models\CreditCard\CategoryCombo;
use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\PolicyTier;
use App\Models\CreditCard\PolicyTierCategory;
use App\Models\CreditCard\SpendQualification;
use App\Models\CreditCard\StatementPeriod;
use App\Models\CreditCard\Transaction;
use App\Models\CreditCard\UserCard;
use App\Models\User;
use App\Services\CreditCard\CashbackRecordService;
use App\Services\CreditCard\PolicyCloneService;
use App\Services\CreditCard\PolicyService;
use App\Services\CreditCard\StatementPeriodService;
use Carbon\CarbonImmutable;
use Database\Seeders\CreditCardSeeder;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Chính sách hệ thống mở rộng (12/10/2026) — seeded từ CreditCardSeeder.
 *
 * ---------------------------------------------------------------------------
 * PHẠM VI
 * ---------------------------------------------------------------------------
 * 8 template cho các thẻ hoàn tiền có tài liệu chính thức đối chiếu đủ (xem
 * docs/CREDIT_CARD_NEW_TEMPLATES_RESEARCH_REPORT.md). KHÔNG tạo template cho
 * "VPBank Reward Visa" (không có sản phẩm Visa chính thức) và "Shinhan
 * Cashback Visa" (3 hạng + T&C xung đột tỷ lệ nền + ưu đãi cuối tuần không cấu
 * hình được) — các sản phẩm này bị chặn ở seeder và được ghi nhận ở báo cáo.
 *
 * Mọi rule chỉ trỏ danh mục hệ thống trong bộ seed gốc (19 danh mục) nên DB
 * test (mới) và DB live đều khớp. Điểm quy đổi 1:1 được mô hình hoá như phần
 * trăm hoàn tiền (tiền lệ VIB Max Card Visa / One Card).
 */
class ResearchedTemplatesPolicyTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    /** slug ⇒ cấu hình kỳ vọng để kiểm tra cấu trúc blueprint. */
    private const PLANS = [
        'sacombank-visa-platinum-cashback' => [
            'bank' => 'stb',
            'name' => 'Sacombank Visa Platinum Cashback',
            'match' => 'platinum cashback',
            'tiers' => [
                [
                    'name' => 'Toàn bộ chi tiêu hợp lệ',
                    'min' => 0,
                    'max' => null,
                    'cap' => '680000.00',
                    'fallback' => ['percent' => '0.390', 'counts_cap' => false, 'min_tx' => 100000],
                    'rules' => [
                        ['cat' => 'sieu-thi-tien-loi', 'percent' => '6.800', 'min_tx' => 100000, 'counts_cap' => true],
                        ['cat' => 'goi-xe-di-chuyen', 'percent' => '16.800', 'min_tx' => 100000, 'counts_cap' => true],
                    ],
                ],
            ],
        ],
        'sacombank-platinum-amex' => [
            'bank' => 'stb',
            'name' => 'Sacombank Platinum American Express',
            'match' => 'platinum american express',
            'tiers' => [
                [
                    'name' => 'Toàn bộ chi tiêu hợp lệ',
                    'min' => 0,
                    'max' => null,
                    'cap' => '1000000.00',
                    'fallback' => ['percent' => '0.500', 'counts_cap' => true, 'min_tx' => null],
                    'rules' => [
                        ['cat' => 've-may-bay-du-lich', 'percent' => '20.000', 'counts_cap' => true],
                        ['cat' => 'khach-san-luu-tru', 'percent' => '20.000', 'counts_cap' => true],
                        ['cat' => 'chi-tieu-nuoc-ngoai-offline', 'percent' => '10.000', 'counts_cap' => true],
                        ['cat' => 'chi-tieu-nuoc-ngoai', 'percent' => '5.000', 'counts_cap' => true],
                    ],
                ],
            ],
        ],
        'mb-jcb-platinum' => [
            'bank' => 'mb',
            'name' => 'MB JCB Platinum',
            'match' => 'jcb platinum',
            'tiers' => [
                [
                    'name' => 'Toàn bộ chi tiêu hợp lệ',
                    'min' => 0,
                    'max' => null,
                    'cap' => '500000.00',
                    'fallback' => ['percent' => '0.000', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [
                        ['cat' => 'shopee', 'percent' => '10.000', 'from' => '2000000.00', 'counts_cap' => true, 'cap_cat' => 500000],
                        ['cat' => 'tiktok', 'percent' => '10.000', 'from' => '2000000.00', 'counts_cap' => true, 'cap_cat' => 500000],
                    ],
                ],
            ],
        ],
        'uob-one' => [
            'bank' => 'uob',
            'name' => 'UOB One',
            'match' => 'uob one',
            'tiers' => [
                [
                    'name' => 'Toàn bộ chi tiêu hợp lệ',
                    'min' => 0,
                    'max' => null,
                    'cap' => '600000.00',
                    'fallback' => ['percent' => '0.300', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [
                        ['cat' => 'goi-xe-di-chuyen', 'percent' => '10.000', 'counts_cap' => true],
                        ['cat' => 'ung-dung-so-dich-vu-giai-tri', 'percent' => '5.000', 'counts_cap' => true],
                        ['cat' => 'bao-hiem', 'percent' => '3.000', 'counts_cap' => true],
                        ['cat' => 'thoi-trang', 'percent' => '2.000', 'counts_cap' => true],
                    ],
                ],
            ],
        ],
        'vpbank-flex' => [
            'bank' => 'vpb',
            'name' => 'VPBank Flex Mastercard',
            'match' => 'flex',
            'tiers' => [
                [
                    'name' => 'Bậc 1 – Dưới 2 triệu',
                    'min' => 0,
                    'max' => 2000000,
                    'cap' => null,
                    'fallback' => ['percent' => '0.000', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [],
                ],
                [
                    'name' => 'Bậc 2 – Từ 2 triệu',
                    'min' => 2000000,
                    'max' => null,
                    'cap' => '500000.00',
                    'fallback' => ['percent' => '0.000', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [
                        ['cat' => 'am-thuc-an-uong', 'percent' => '8.000', 'counts_cap' => true],
                    ],
                ],
            ],
        ],
        'shinhan-365-cashback-platinum' => [
            'bank' => 'shbvn',
            'name' => 'Shinhan 365 Cashback Platinum',
            'match' => '365',
            'tiers' => [
                [
                    'name' => 'Bậc 1 – Dưới 3 triệu',
                    'min' => 0,
                    'max' => 3000000,
                    'cap' => null,
                    'fallback' => ['percent' => '0.400', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [],
                ],
                [
                    'name' => 'Bậc 2 – Từ 3 triệu',
                    'min' => 3000000,
                    'max' => null,
                    'cap' => '400000.00',
                    'fallback' => ['percent' => '0.400', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [
                        ['cat' => 'sieu-thi-tien-loi', 'percent' => '10.000', 'counts_cap' => true],
                        ['cat' => 'chi-tieu-nuoc-ngoai-offline', 'percent' => '3.000', 'counts_cap' => false, 'cap_cat' => 200000],
                    ],
                ],
            ],
        ],
        'shinhan-mylife-visa-bach-kim' => [
            'bank' => 'shbvn',
            'name' => 'Shinhan MyLife Visa - Bạch Kim',
            'match' => 'mylife',
            'tiers' => [
                [
                    'name' => 'Bậc 1 – Dưới 3 triệu',
                    'min' => 0,
                    'max' => 3000000,
                    'cap' => null,
                    'fallback' => ['percent' => '0.400', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [],
                ],
                [
                    'name' => 'Bậc 2 – Từ 3 triệu',
                    'min' => 3000000,
                    'max' => null,
                    'cap' => null,
                    'fallback' => ['percent' => '0.400', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [
                        ['cat' => 'goi-xe-di-chuyen', 'percent' => '10.000', 'cap_cat' => 300000],
                        ['cat' => 'sieu-thi-tien-loi', 'percent' => '10.000', 'cap_cat' => 300000],
                        ['cat' => 'am-thuc-an-uong', 'percent' => '10.000', 'cap_cat' => 300000],
                        ['cat' => 'ung-dung-so-dich-vu-giai-tri', 'percent' => '10.000', 'cap_cat' => 300000],
                    ],
                ],
            ],
        ],
        'cake-2in1-premium' => [
            'bank' => 'cakevpb',
            'name' => 'Thẻ Cake 2in1 – Gói Premium',
            'match' => 'cake 2in1',
            'tiers' => [
                [
                    'name' => 'Bậc 1 – Dưới 20 triệu',
                    'min' => 0,
                    'max' => 20000000,
                    'cap' => null,
                    'fallback' => ['percent' => '0.000', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [],
                ],
                [
                    'name' => 'Bậc 2 – Từ 20 triệu',
                    'min' => 20000000,
                    'max' => null,
                    'cap' => '2000000.00',
                    'fallback' => ['percent' => '0.000', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [
                        ['cat' => 'giao-duc-hoc-phi', 'percent' => '20.000', 'cap_tx' => 200000, 'counts_cap' => true],
                    ],
                ],
            ],
        ],
        'vpbank-s-rewards-mastercard' => [
            'bank' => 'vpb',
            'name' => 'VPBank S Rewards Mastercard',
            'match' => 's rewards',
            'tiers' => [
                [
                    'name' => 'Bậc 1 – Dưới 5 triệu',
                    'min' => 0,
                    'max' => 5000000,
                    'cap' => null,
                    'fallback' => ['percent' => '0.000', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [],
                ],
                [
                    'name' => 'Bậc 2 – Từ 5 triệu',
                    'min' => 5000000,
                    'max' => null,
                    'cap' => null,
                    'fallback' => ['percent' => '0.100', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [
                        ['cat' => 'shopee', 'percent' => '12.000', 'cap_cat' => 400000, 'counts_cap' => true],
                        ['combo' => 'vpb-s-rewards-uu-dai', 'percent' => '4.000', 'cap_cat' => 200000, 'counts_cap' => true],
                    ],
                ],
            ],
        ],
        'hsbc-cash-back' => [
            'bank' => 'hsbc',
            'name' => 'HSBC Cash Back',
            'match' => 'cash back',
            'tiers' => [
                [
                    'name' => 'Toàn bộ chi tiêu hợp lệ',
                    'min' => 0,
                    'max' => null,
                    'cap' => null,
                    // 22/11/2026 (quản trị duyệt A2): Chăm sóc sức khỏe thay Bảo hiểm; khác 0,3%.
                    'fallback' => ['percent' => '0.300', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [
                        ['cat' => 'sieu-thi-tien-loi', 'percent' => '6.000', 'cap_cat' => 200000],
                        ['cat' => 'y-te-benh-vien', 'percent' => '1.000'],
                        ['cat' => 'giao-duc-hoc-phi', 'percent' => '1.000'],
                    ],
                ],
            ],
        ],
        'bidv-visa-cashback-360' => [
            'bank' => 'bidv',
            'name' => 'BIDV Visa Cashback 360',
            'match' => 'cashback 360',
            'tiers' => [
                [
                    'name' => 'Toàn bộ chi tiêu hợp lệ',
                    'min' => 0,
                    'max' => null,
                    'cap' => '500000.00',
                    'fallback' => ['percent' => '0.000', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [
                        ['cat' => 'sieu-thi-tien-loi', 'from' => 0, 'to' => 10000000, 'percent' => '2.000', 'cap_cat' => 300000, 'counts_cap' => true],
                        ['cat' => 'sieu-thi-tien-loi', 'from' => 10000000, 'to' => null, 'percent' => '10.000', 'cap_cat' => 300000, 'counts_cap' => true],
                        ['cat' => 'y-te-benh-vien', 'percent' => '2.000', 'cap_cat' => 300000, 'counts_cap' => true],
                        ['cat' => 'giao-duc-hoc-phi', 'percent' => '2.000', 'cap_cat' => 300000, 'counts_cap' => true],
                    ],
                ],
            ],
        ],
        'tpb-evo' => [
            'bank' => 'tpb',
            'name' => 'TPBank EVO',
            'match' => 'evo',
            'tiers' => [
                [
                    'name' => 'Bậc 1 – Dưới 10 triệu',
                    'min' => 0,
                    'max' => 10000000,
                    'cap' => '500000.00',
                    'fallback' => ['percent' => '0.000', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [
                        ['combo' => 'tpb-evo-online', 'percent' => '1.000', 'counts_cap' => true],
                    ],
                ],
                [
                    'name' => 'Bậc 2 – Từ 10 đến 30 triệu',
                    'min' => 10000000,
                    'max' => 30000000,
                    'cap' => '500000.00',
                    'fallback' => ['percent' => '0.000', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [
                        ['combo' => 'tpb-evo-online', 'percent' => '5.000', 'counts_cap' => true],
                    ],
                ],
                [
                    'name' => 'Bậc 3 – Từ 30 triệu',
                    'min' => 30000000,
                    'max' => null,
                    'cap' => '500000.00',
                    'fallback' => ['percent' => '0.000', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [
                        ['combo' => 'tpb-evo-online', 'percent' => '10.000', 'counts_cap' => true],
                    ],
                ],
            ],
        ],
        'vib-online-plus-2in1' => [
            'bank' => 'vib',
            'name' => 'VIB Online Plus 2in1',
            'match' => 'online plus 2in1',
            'tiers' => [
                [
                    'name' => 'Toàn bộ chi tiêu hợp lệ',
                    'min' => 0,
                    'max' => null,
                    'cap' => '600000.00',
                    'fallback' => ['percent' => '0.100', 'counts_cap' => true, 'min_tx' => null],
                    'rules' => [
                        ['cat' => 'chi-tieu-nuoc-ngoai', 'percent' => '5.000', 'counts_cap' => true],
                        ['combo' => 'vib-online', 'percent' => '3.000', 'counts_cap' => true],
                    ],
                ],
            ],
        ],
        'ocb-jcb-platinum' => [
            'bank' => 'ocb',
            'name' => 'OCB JCB Platinum',
            'match' => 'jcb platinum',
            'tiers' => [
                [
                    'name' => 'Bậc 1 – Dưới 30 triệu',
                    'min' => 0,
                    'max' => 30000000,
                    'cap' => '700000.00',
                    'fallback' => ['percent' => '0.100', 'counts_cap' => true, 'min_tx' => null],
                    'rules' => [
                        ['cat' => 'y-te-benh-vien', 'percent' => '7.000', 'cap_cat' => 150000, 'counts_cap' => true],
                        ['cat' => 'bao-hiem', 'percent' => '7.000', 'cap_cat' => 150000, 'counts_cap' => true],
                    ],
                ],
                [
                    'name' => 'Bậc 2 – Từ 30 triệu',
                    'min' => 30000000,
                    'max' => null,
                    'cap' => '1500000.00',
                    'fallback' => ['percent' => '0.100', 'counts_cap' => true, 'min_tx' => null],
                    'rules' => [
                        ['cat' => 'y-te-benh-vien', 'percent' => '15.000', 'cap_cat' => 300000, 'counts_cap' => true],
                        ['cat' => 'bao-hiem', 'percent' => '15.000', 'cap_cat' => 300000, 'counts_cap' => true],
                    ],
                ],
            ],
        ],
        'hsbc-live-plus' => [
            'bank' => 'hsbc',
            'name' => 'HSBC Live+',
            'match' => 'live+',
            'tiers' => [
                [
                    'name' => 'Toàn bộ chi tiêu hợp lệ',
                    'min' => 0,
                    'max' => null,
                    'cap' => '200000.00',
                    'fallback' => ['percent' => '0.300', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [
                        // Engine xếp rule danh mục trước, rule combo sau.
                        ['cat' => 'ung-dung-so-dich-vu-giai-tri', 'percent' => '1.000'],
                        ['combo' => 'hsbc-live-plus-an-uong-mua-sam', 'percent' => '6.000', 'counts_cap' => true],
                    ],
                ],
            ],
        ],
        'acb-visa-signature' => [
            'bank' => 'acb',
            'name' => 'ACB Visa Signature',
            'match' => 'visa signature',
            'tiers' => [
                [
                    'name' => 'Toàn bộ chi tiêu hợp lệ',
                    'min' => 0,
                    'max' => null,
                    'cap' => '500000.00',
                    'fallback' => ['percent' => '1.000', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [
                        ['combo' => 'acb-visa-signature-uu-dai', 'percent' => '5.000', 'counts_cap' => true],
                    ],
                ],
            ],
        ],
        'mb-jcb-classic-gold' => [
            'bank' => 'mb',
            'name' => 'MB JCB Gold / Classic / Modern Youth',
            'match' => 'jcb gold',
            'tiers' => [
                [
                    'name' => 'Bậc 1 – Dưới 500.000đ',
                    'min' => 0,
                    'max' => 500000,
                    'cap' => null,
                    'fallback' => ['percent' => '0.000', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [],
                ],
                [
                    'name' => 'Bậc 2 – Từ 500.000đ',
                    'min' => 500000,
                    'max' => null,
                    'cap' => '200000.00',
                    'fallback' => ['percent' => '0.000', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [
                        ['cat' => 'ung-dung-so-dich-vu-giai-tri', 'percent' => '10.000', 'cap_cat' => 100000, 'counts_cap' => true],
                        ['cat' => 'goi-xe-di-chuyen', 'percent' => '10.000', 'cap_cat' => 100000, 'counts_cap' => true],
                    ],
                ],
            ],
        ],
        'techcombank-everyday' => [
            'bank' => 'tcb',
            'name' => 'Techcombank Everyday',
            'match' => 'everyday',
            'tiers' => [
                [
                    'name' => 'Bậc 1 – Dưới 15 triệu',
                    'min' => 0,
                    'max' => 15000000,
                    'cap' => '500000.00',
                    'fallback' => ['percent' => '0.000', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [
                        ['cat' => 'chi-tieu-nuoc-ngoai', 'percent' => '8.000', 'min_tx' => 200000, 'counts_cap' => true],
                        ['combo' => 'combo-mua-sam-truc-tuyen', 'percent' => '5.000', 'min_tx' => 200000, 'counts_cap' => true],
                    ],
                ],
                [
                    'name' => 'Bậc 2 – Từ 15 đến 30 triệu',
                    'min' => 15000000,
                    'max' => 30000000,
                    'cap' => '500000.00',
                    'fallback' => ['percent' => '0.000', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [
                        ['cat' => 'chi-tieu-nuoc-ngoai', 'percent' => '16.000', 'min_tx' => 200000, 'counts_cap' => true],
                        ['combo' => 'combo-mua-sam-truc-tuyen', 'percent' => '10.000', 'min_tx' => 200000, 'counts_cap' => true],
                    ],
                ],
                [
                    'name' => 'Bậc 3 – Từ 30 triệu',
                    'min' => 30000000,
                    'max' => null,
                    'cap' => '700000.00',
                    'fallback' => ['percent' => '0.000', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [
                        ['cat' => 'chi-tieu-nuoc-ngoai', 'percent' => '16.000', 'min_tx' => 200000, 'counts_cap' => true],
                        ['combo' => 'combo-mua-sam-truc-tuyen', 'percent' => '10.000', 'min_tx' => 200000, 'counts_cap' => true],
                    ],
                ],
            ],
        ],
        'techcombank-visa-signature' => [
            'bank' => 'tcb',
            'name' => 'Techcombank Visa Signature',
            'match' => 'signature',
            'tiers' => [
                [
                    'name' => 'Toàn bộ chi tiêu hợp lệ',
                    'min' => 0,
                    'max' => null,
                    'cap' => '2000000.00',
                    'fallback' => ['percent' => '0.000', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [
                        ['cat' => 'am-thuc-an-uong', 'percent' => '5.000', 'counts_cap' => true],
                        ['cat' => 've-may-bay-du-lich', 'percent' => '3.000', 'counts_cap' => true],
                        ['cat' => 'khach-san-luu-tru', 'percent' => '3.000', 'counts_cap' => true],
                    ],
                ],
            ],
        ],
        'vietinbank-visa-platinum-cashback' => [
            'bank' => 'vietinbank',
            'name' => 'VietinBank Visa Platinum Cashback',
            'match' => 'vietin',
            'tiers' => [
                [
                    'name' => 'Bậc 1 – Dưới 5 triệu',
                    'min' => 0,
                    'max' => 5000000,
                    'cap' => null,
                    'fallback' => ['percent' => '0.000', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [],
                ],
                [
                    'name' => 'Bậc 2 – Từ 5 triệu',
                    'min' => 5000000,
                    'max' => null,
                    'cap' => '350000.00',
                    'fallback' => ['percent' => '0.100', 'counts_cap' => true, 'min_tx' => null],
                    'rules' => [
                        ['cat' => 'sieu-thi-tien-loi', 'percent' => '6.000', 'cap_cat' => 300000, 'counts_cap' => true],
                        ['combo' => 'tpb-evo-online', 'percent' => '3.000', 'cap_cat' => 300000, 'counts_cap' => true],
                    ],
                ],
            ],
        ],
        'sacombank-tiki-platinum' => [
            'bank' => 'stb',
            'name' => 'Sacombank Tiki Platinum',
            'match' => 'tiki',
            'tiers' => [
                [
                    'name' => 'Toàn bộ chi tiêu hợp lệ',
                    'min' => 0,
                    'max' => null,
                    'cap' => '600000.00',
                    'fallback' => ['percent' => '0.500', 'counts_cap' => true, 'min_tx' => null],
                    'rules' => [
                        ['cat' => 'tiki', 'percent' => '10.000', 'counts_cap' => true],
                        ['combo' => 'tpb-evo-online', 'percent' => '3.000', 'counts_cap' => true],
                    ],
                ],
            ],
        ],
        'ocb-igen-mastercard-platinum' => [
            'bank' => 'ocb',
            'name' => 'OCB iGen Mastercard Platinum',
            'match' => 'igen',
            'tiers' => [
                [
                    'name' => 'Bậc 1 – Dưới 5 triệu',
                    'min' => 0,
                    'max' => 5000000,
                    'cap' => null,
                    'fallback' => ['percent' => '0.000', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [],
                ],
                [
                    'name' => 'Bậc 2 – Từ 5 đến 30 triệu',
                    'min' => 5000000,
                    'max' => 30000000,
                    'cap' => '350000.00',
                    'fallback' => ['percent' => '0.000', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [
                        ['combo' => 'ocb-igen-shopee-tiktok', 'percent' => '7.000', 'counts_cap' => true],
                    ],
                ],
                [
                    'name' => 'Bậc 3 – Từ 30 triệu',
                    'min' => 30000000,
                    'max' => null,
                    'cap' => '700000.00',
                    'fallback' => ['percent' => '0.000', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [
                        ['combo' => 'ocb-igen-shopee-tiktok', 'percent' => '12.000', 'counts_cap' => true],
                    ],
                ],
            ],
        ],
        'ocb-mastercard-lifestyle' => [
            'bank' => 'ocb',
            'name' => 'OCB Mastercard Lifestyle',
            'match' => 'lifestyle',
            'tiers' => [
                [
                    'name' => 'Bậc 1 – Dưới 30 triệu',
                    'min' => 0,
                    'max' => 30000000,
                    'cap' => '700000.00',
                    'fallback' => ['percent' => '0.000', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [
                        ['cat' => 'ung-dung-so-dich-vu-giai-tri', 'percent' => '7.000', 'cap_cat' => 600000, 'counts_cap' => true],
                        ['combo' => 'ocb-lifestyle-lam-dep', 'percent' => '3.000', 'cap_cat' => 150000, 'counts_cap' => true],
                    ],
                ],
                [
                    'name' => 'Bậc 2 – Từ 30 triệu',
                    'min' => 30000000,
                    'max' => null,
                    'cap' => '1500000.00',
                    'fallback' => ['percent' => '0.000', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [
                        ['cat' => 'ung-dung-so-dich-vu-giai-tri', 'percent' => '15.000', 'cap_cat' => 1200000, 'counts_cap' => true],
                        ['combo' => 'ocb-lifestyle-lam-dep', 'percent' => '7.000', 'cap_cat' => 300000, 'counts_cap' => true],
                    ],
                ],
            ],
        ],
        'techcombank-spark-du-lich' => [
            'bank' => 'tcb',
            'name' => 'Techcombank Spark – Du lịch 8%',
            'match' => 'spark',
            'tiers' => [
                [
                    'name' => 'Toàn bộ chi tiêu hợp lệ',
                    'min' => 0,
                    'max' => null,
                    'cap' => '500000.00',
                    'fallback' => ['percent' => '0.100', 'counts_cap' => true, 'min_tx' => null],
                    'rules' => [
                        ['cat' => 've-may-bay-du-lich', 'percent' => '8.000', 'counts_cap' => true],
                        ['cat' => 'khach-san-luu-tru', 'percent' => '8.000', 'counts_cap' => true],
                    ],
                ],
            ],
        ],
        'techcombank-spark-thoi-trang' => [
            'bank' => 'tcb',
            'name' => 'Techcombank Spark – Thời trang 8%',
            'match' => 'spark',
            'tiers' => [
                [
                    'name' => 'Toàn bộ chi tiêu hợp lệ',
                    'min' => 0,
                    'max' => null,
                    'cap' => '500000.00',
                    'fallback' => ['percent' => '0.100', 'counts_cap' => true, 'min_tx' => null],
                    'rules' => [
                        ['cat' => 'thoi-trang', 'percent' => '8.000', 'counts_cap' => true],
                    ],
                ],
            ],
        ],
        'techcombank-spark-am-thuc' => [
            'bank' => 'tcb',
            'name' => 'Techcombank Spark – Ẩm thực 2%',
            'match' => 'spark',
            'tiers' => [
                [
                    'name' => 'Toàn bộ chi tiêu hợp lệ',
                    'min' => 0,
                    'max' => null,
                    'cap' => '500000.00',
                    'fallback' => ['percent' => '0.100', 'counts_cap' => true, 'min_tx' => null],
                    'rules' => [
                        ['cat' => 'am-thuc-an-uong', 'percent' => '2.000', 'counts_cap' => true],
                    ],
                ],
            ],
        ],
        'techcombank-spark-online' => [
            'bank' => 'tcb',
            'name' => 'Techcombank Spark – Tiêu dùng Online 2%',
            'match' => 'spark',
            'tiers' => [
                [
                    'name' => 'Toàn bộ chi tiêu hợp lệ',
                    'min' => 0,
                    'max' => null,
                    'cap' => '500000.00',
                    'fallback' => ['percent' => '0.100', 'counts_cap' => true, 'min_tx' => null],
                    'rules' => [
                        ['combo' => 'tcb-spark-online', 'percent' => '2.000', 'counts_cap' => true],
                    ],
                ],
            ],
        ],
        'bvbank-visa-ms' => [
            'bank' => 'vccb',
            'name' => 'BVBank Visa Ms.',
            'match' => 'ms',
            'tiers' => [
                [
                    'name' => 'Bậc 1 – Dưới 3 triệu',
                    'min' => 0,
                    'max' => 3000000,
                    'cap' => null,
                    'fallback' => ['percent' => '0.000', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [],
                ],
                [
                    'name' => 'Bậc 2 – Từ 3 đến 15 triệu',
                    'min' => 3000000,
                    'max' => 15000000,
                    'cap' => '200000.00',
                    'fallback' => ['percent' => '0.000', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [
                        ['combo' => 'bvb-ms-shopee-tiktok-lazada', 'percent' => '2.000', 'cap_cat' => 100000, 'counts_cap' => true],
                        ['combo' => 'bvb-ms-online-khac', 'percent' => '0.500', 'cap_cat' => 100000, 'counts_cap' => true],
                    ],
                ],
                [
                    'name' => 'Bậc 3 – Từ 15 triệu',
                    'min' => 15000000,
                    'max' => null,
                    'cap' => '400000.00',
                    'fallback' => ['percent' => '0.000', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [
                        ['combo' => 'bvb-ms-shopee-tiktok-lazada', 'percent' => '5.000', 'cap_cat' => 200000, 'counts_cap' => true],
                        ['combo' => 'bvb-ms-online-khac', 'percent' => '0.500', 'cap_cat' => 200000, 'counts_cap' => true],
                    ],
                ],
            ],
        ],
        'bvbank-jcb-ms' => [
            'bank' => 'vccb',
            'name' => 'BVBank JCB Ms.',
            'match' => 'ms',
            'tiers' => [
                [
                    'name' => 'Bậc 1 – Dưới 3 triệu',
                    'min' => 0,
                    'max' => 3000000,
                    'cap' => null,
                    'fallback' => ['percent' => '0.000', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [],
                ],
                [
                    'name' => 'Bậc 2 – Từ 3 triệu',
                    'min' => 3000000,
                    'max' => null,
                    'cap' => '300000.00',
                    'fallback' => ['percent' => '0.000', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [
                        ['combo' => 'bvb-jcb-ms-tmdt', 'percent' => '1.000', 'cap_cat' => 100000, 'counts_cap' => true],
                        ['combo' => 'bvb-jcb-ms-my-pham', 'percent' => '2.000', 'cap_cat' => 200000, 'counts_cap' => true],
                    ],
                ],
            ],
        ],
        'shinhan-visa-hi-point-chuan' => [
            'bank' => 'shbvn',
            'name' => 'Shinhan Visa Hi-Point – Chuẩn',
            'match' => 'point',
            'tiers' => [
                [
                    'name' => 'Bậc 1 – Dưới 3 triệu',
                    'min' => 0,
                    'max' => 3000000,
                    'cap' => null,
                    'fallback' => ['percent' => '0.300', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [],
                ],
                [
                    'name' => 'Bậc 2 – Từ 3 triệu',
                    'min' => 3000000,
                    'max' => null,
                    'cap' => '600000.00',
                    'fallback' => ['percent' => '0.300', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [
                        ['cat' => 'shopee', 'percent' => '5.000', 'cap_cat' => 400000, 'counts_cap' => true],
                        ['combo' => 'shinhan-hi-point-sieu-thi', 'percent' => '1.000', 'cap_cat' => 200000, 'counts_cap' => true],
                    ],
                ],
            ],
        ],
        'shinhan-visa-hi-point-vang' => [
            'bank' => 'shbvn',
            'name' => 'Shinhan Visa Hi-Point – Vàng',
            'match' => 'point',
            'tiers' => [
                [
                    'name' => 'Bậc 1 – Dưới 3 triệu',
                    'min' => 0,
                    'max' => 3000000,
                    'cap' => null,
                    'fallback' => ['percent' => '0.300', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [],
                ],
                [
                    'name' => 'Bậc 2 – Từ 3 triệu',
                    'min' => 3000000,
                    'max' => null,
                    'cap' => '600000.00',
                    'fallback' => ['percent' => '0.300', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [
                        ['cat' => 'shopee', 'percent' => '5.000', 'cap_cat' => 400000, 'counts_cap' => true],
                        ['combo' => 'shinhan-hi-point-sieu-thi-am-thuc', 'percent' => '1.000', 'cap_cat' => 200000, 'counts_cap' => true],
                    ],
                ],
            ],
        ],
        'shinhan-visa-hi-point-bach-kim' => [
            'bank' => 'shbvn',
            'name' => 'Shinhan Visa Hi-Point – Bạch Kim',
            'match' => 'point',
            'tiers' => [
                [
                    'name' => 'Bậc 1 – Dưới 3 triệu',
                    'min' => 0,
                    'max' => 3000000,
                    'cap' => null,
                    'fallback' => ['percent' => '0.400', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [],
                ],
                [
                    'name' => 'Bậc 2 – Từ 3 triệu',
                    'min' => 3000000,
                    'max' => null,
                    'cap' => '600000.00',
                    'fallback' => ['percent' => '0.400', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [
                        ['cat' => 'shopee', 'percent' => '5.000', 'cap_cat' => 400000, 'counts_cap' => true],
                        ['combo' => 'shinhan-hi-point-sieu-thi-am-thuc-quoc-te', 'percent' => '2.000', 'cap_cat' => 200000, 'counts_cap' => true],
                    ],
                ],
            ],
        ],
        'msb-visa-travel' => [
            'bank' => 'msb',
            'name' => 'MSB Visa Travel',
            'match' => 'travel',
            'tiers' => [
                [
                    'name' => 'Toàn bộ chi tiêu hợp lệ',
                    'min' => 0,
                    'max' => null,
                    'cap' => '600000.00',
                    'fallback' => ['percent' => '0.000', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [
                        ['cat' => 'chi-tieu-nuoc-ngoai-offline', 'percent' => '6.000', 'counts_cap' => true],
                        ['cat' => 've-may-bay-du-lich', 'percent' => '6.000', 'counts_cap' => true],
                        ['cat' => 'khach-san-luu-tru', 'percent' => '6.000', 'counts_cap' => true],
                        ['cat' => 'goi-xe-di-chuyen', 'percent' => '6.000', 'counts_cap' => true],
                    ],
                ],
            ],
        ],
        'eximbank-visa-platinum-cashback' => [
            'bank' => 'eib',
            'name' => 'Eximbank Visa Platinum Cash Back',
            'match' => 'cash',
            'tiers' => [
                [
                    'name' => 'Toàn bộ chi tiêu hợp lệ',
                    'min' => 0,
                    'max' => null,
                    'cap' => '500000.00',
                    'fallback' => ['percent' => '0.000', 'counts_cap' => true, 'min_tx' => null],
                    'rules' => [
                        ['cat' => 'y-te-benh-vien', 'percent' => '5.000', 'counts_cap' => true],
                        ['cat' => 'giao-duc-hoc-phi', 'percent' => '3.000', 'counts_cap' => true],
                        ['cat' => 'am-thuc-an-uong', 'percent' => '3.000', 'counts_cap' => true],
                        ['cat' => 'goi-xe-di-chuyen', 'percent' => '10.000', 'counts_cap' => true],
                        ['cat' => 'bao-hiem', 'percent' => '2.000', 'counts_cap' => true],
                    ],
                ],
            ],
        ],
        'seabank-visa-flexcard' => [
            'bank' => 'seab',
            'name' => 'SeABank Visa FlexCard',
            'match' => 'flexcard',
            'tiers' => [
                [
                    'name' => 'Dưới 5 triệu (chưa đủ điều kiện)',
                    'min' => 0,
                    'max' => 5000000,
                    'cap' => null,
                    'fallback' => ['percent' => '0.000', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [],
                ],
                [
                    'name' => 'Từ 5 đến dưới 10 triệu',
                    'min' => 5000000,
                    'max' => 10000000,
                    'cap' => '300000.00',
                    'fallback' => ['percent' => '0.000', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [
                        ['cat' => 'tiktok', 'percent' => '10.000', 'counts_cap' => true],
                        ['combo' => 'combo-mua-sam-truc-tuyen', 'percent' => '1.000', 'counts_cap' => true],
                    ],
                ],
                [
                    'name' => 'Từ 10 đến 50 triệu',
                    'min' => 10000000,
                    'max' => 50000000,
                    'cap' => '600000.00',
                    'fallback' => ['percent' => '0.000', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [
                        ['cat' => 'tiktok', 'percent' => '10.000', 'counts_cap' => true],
                        ['combo' => 'combo-mua-sam-truc-tuyen', 'percent' => '1.000', 'counts_cap' => true],
                    ],
                ],
                [
                    'name' => 'Trên 50 triệu',
                    'min' => 50000000,
                    'max' => null,
                    'cap' => '1000000.00',
                    'fallback' => ['percent' => '0.000', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [
                        ['cat' => 'tiktok', 'percent' => '10.000', 'counts_cap' => true],
                        ['combo' => 'combo-mua-sam-truc-tuyen', 'percent' => '1.000', 'counts_cap' => true],
                    ],
                ],
            ],
        ],
        'lpbank-ultimate-jcb-tinh-hoa' => [
            'bank' => 'lpb',
            'name' => 'LPBank Ultimate JCB – Trải nghiệm tinh hoa',
            'match' => 'ultimate',
            'tiers' => [
                [
                    'name' => 'Dưới 8 triệu (chưa đủ điều kiện)',
                    'min' => 0,
                    'max' => 8000000,
                    'cap' => null,
                    'fallback' => ['percent' => '0.000', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [],
                ],
                [
                    'name' => 'Từ 8 triệu',
                    'min' => 8000000,
                    'max' => null,
                    'cap' => '800000.00',
                    'fallback' => ['percent' => '0.000', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [
                        ['combo' => 'lpb-ultimate-tinh-hoa', 'percent' => '10.000', 'counts_cap' => true],
                    ],
                ],
            ],
        ],
        'vib-cash-back' => [
            'bank' => 'vib',
            'name' => 'VIB Cash Back',
            'match' => 'cash back',
            'tiers' => [
                [
                    'name' => 'Đến 50 triệu', 'min' => 0, 'max' => 50000000, 'cap' => '800000.00',
                    'fallback' => ['percent' => '0.100', 'counts_cap' => true, 'min_tx' => null],
                    'rules' => [['cat' => 'am-thuc-an-uong', 'percent' => '5.000', 'counts_cap' => true]],
                ],
                [
                    'name' => 'Trên 50 đến 100 triệu', 'min' => 50000000, 'max' => 100000000, 'cap' => '1000000.00',
                    'fallback' => ['percent' => '0.100', 'counts_cap' => true, 'min_tx' => null],
                    'rules' => [['cat' => 'am-thuc-an-uong', 'percent' => '8.000', 'counts_cap' => true]],
                ],
                [
                    'name' => 'Trên 100 triệu', 'min' => 100000000, 'max' => null, 'cap' => '2000000.00',
                    'fallback' => ['percent' => '0.100', 'counts_cap' => true, 'min_tx' => null],
                    'rules' => [['cat' => 'am-thuc-an-uong', 'percent' => '10.000', 'counts_cap' => true]],
                ],
            ],
        ],
        'vib-family-link' => [
            'bank' => 'vib',
            'name' => 'VIB Family Link',
            'match' => 'family link',
            'tiers' => [
                [
                    'name' => 'Đến 50 triệu', 'min' => 0, 'max' => 50000000, 'cap' => '1000000.00',
                    'fallback' => ['percent' => '0.100', 'counts_cap' => true, 'min_tx' => null],
                    'rules' => [['cat' => 'giao-duc-hoc-phi', 'percent' => '5.000', 'cap_cat' => '500000.00', 'counts_cap' => true]],
                ],
                [
                    'name' => 'Trên 50 đến 100 triệu', 'min' => 50000000, 'max' => 100000000, 'cap' => '1000000.00',
                    'fallback' => ['percent' => '0.100', 'counts_cap' => true, 'min_tx' => null],
                    'rules' => [['cat' => 'giao-duc-hoc-phi', 'percent' => '8.000', 'cap_cat' => '500000.00', 'counts_cap' => true]],
                ],
                [
                    'name' => 'Trên 100 triệu', 'min' => 100000000, 'max' => null, 'cap' => '1000000.00',
                    'fallback' => ['percent' => '0.100', 'counts_cap' => true, 'min_tx' => null],
                    'rules' => [['cat' => 'giao-duc-hoc-phi', 'percent' => '10.000', 'cap_cat' => '500000.00', 'counts_cap' => true]],
                ],
            ],
        ],
        'seabank-visa-platinum' => [
            'bank' => 'seab',
            'name' => 'SeABank Visa Platinum',
            'match' => 'visa platinum',
            'tiers' => [
                [
                    'name' => 'Toàn bộ chi tiêu hợp lệ', 'min' => 0, 'max' => null, 'cap' => null,
                    'fallback' => ['percent' => '0.300', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [['cat' => 'chi-tieu-nuoc-ngoai-offline', 'percent' => '3.000', 'cap_cat' => '3000000.00']],
                ],
            ],
        ],
        'seabank-visa-signature' => [
            'bank' => 'seab',
            'name' => 'SeABank Visa Signature',
            'match' => 'signature',
            'tiers' => [
                [
                    'name' => 'Dưới 2 triệu (chưa đủ điều kiện)', 'min' => 0, 'max' => 2000000, 'cap' => null,
                    'fallback' => ['percent' => '0.000', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [],
                ],
                [
                    'name' => 'Từ 2 triệu', 'min' => 2000000, 'max' => null, 'cap' => '2000000.00',
                    'fallback' => ['percent' => '0.000', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [
                        ['cat' => 'y-te-benh-vien', 'percent' => '10.000', 'cap_cat' => '300000.00', 'counts_cap' => true],
                        ['cat' => 'khach-san-luu-tru', 'percent' => '3.000', 'cap_cat' => '300000.00', 'counts_cap' => true],
                        ['cat' => 'am-thuc-an-uong', 'percent' => '0.500', 'counts_cap' => true],
                        ['combo' => 'combo-cham-soc-sac-dep', 'percent' => '5.000', 'cap_cat' => '300000.00', 'counts_cap' => true],
                    ],
                ],
            ],
        ],
        'seabank-sealady-cashback' => [
            'bank' => 'seab',
            'name' => 'SeABank SeALady Cashback',
            'match' => 'lady',
            'tiers' => [
                [
                    'name' => 'Toàn bộ chi tiêu hợp lệ', 'min' => 0, 'max' => null, 'cap' => '1000000.00',
                    'fallback' => ['percent' => '0.200', 'counts_cap' => true, 'min_tx' => null],
                    'rules' => [
                        ['cat' => 'bao-hiem', 'percent' => '1.000', 'counts_cap' => true],
                        ['cat' => 'chi-tieu-nuoc-ngoai', 'percent' => '0.400', 'counts_cap' => true],
                        ['cat' => 'chi-tieu-nuoc-ngoai-offline', 'percent' => '0.400', 'counts_cap' => true],
                        ['combo' => 'combo-cham-soc-sac-dep', 'percent' => '1.000', 'counts_cap' => true],
                    ],
                ],
            ],
        ],
        'ocb-liobank' => [
            'bank' => 'ocb',
            'name' => 'OCB Liobank Mastercard/Visa',
            'match' => 'liobank',
            'tiers' => [
                [
                    'name' => 'Toàn bộ chi tiêu hợp lệ', 'min' => 0, 'max' => null, 'cap' => '500000.00',
                    'fallback' => ['percent' => '0.000', 'counts_cap' => false, 'min_tx' => null],
                    'rules' => [
                        ['cat' => 'am-thuc-an-uong', 'percent' => '1.000', 'counts_cap' => true],
                        ['cat' => 'sieu-thi-tien-loi', 'percent' => '1.000', 'counts_cap' => true],
                        ['cat' => 'goi-xe-di-chuyen', 'percent' => '1.000', 'counts_cap' => true, 'enabled' => false],
                        ['cat' => 'rap-chieu-phim', 'percent' => '3.000', 'counts_cap' => true, 'enabled' => false],
                    ],
                ],
            ],
        ],
    ];

    /** Các sản phẩm CỐ TÌNH không có template (chặn ở seeder, ghi nhận ở báo cáo). */
    private const NOT_SEEDED_SLUGS = [
        'vpbank-reward-visa',
        'shinhan-cashback-visa',
    ];

    private CreditCardSeeder $creditCardSeeder;

    private PolicyCloneService $cloner;

    private PolicyService $policies;

    private CashbackRecordService $records;

    private StatementPeriodService $periods;

    private User $user;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();

        $this->creditCardSeeder = app(CreditCardSeeder::class);
        $this->cloner = app(PolicyCloneService::class);
        $this->policies = app(PolicyService::class);
        $this->records = app(CashbackRecordService::class);
        $this->periods = app(StatementPeriodService::class);

        $this->user = User::factory()->create();
    }

    // =====================================================================
    // A · Cấu trúc seeder
    // =====================================================================

    #[Test]
    public function seeder_creates_the_researched_templates_with_applicability(): void
    {
        $this->creditCardSeeder->run();

        $this->assertSame(42, count(self::PLANS));

        foreach (self::PLANS as $slug => $plan) {
            $template = $this->seededTemplate($slug);

            $this->assertSame($plan['name'], $template->name);
            $this->assertSame(PolicyTemplate::SCOPE_SYSTEM, $template->scope);
            $this->assertSame(PolicyTemplate::SYSTEM_OWNER_ID, (int) $template->owner_user_id);
            $this->assertTrue((bool) $template->is_builtin);
            $this->assertTrue((bool) $template->is_active);
            $this->assertSame((int) $this->bankBySlug($plan['bank'])->id, (int) $template->applicable_bank_id);
            $this->assertSame($plan['match'], $template->applicable_product_match);

            $blueprint = $template->blueprint()->first();
            $this->assertNotNull($blueprint);
            $this->assertNull($blueprint->user_card_id);
            $this->assertSame(1, (int) $blueprint->version_no);
            $this->assertSame('0.00', $blueprint->min_total_spend);
            $this->assertNull($blueprint->max_cashback_total_per_period, 'Trần toàn bậc nằm ở TIER.');
            $this->assertSame('round', $blueprint->rounding_mode);
        }
    }

    #[Test]
    public function each_template_has_the_expected_tiers_rules_and_fallback(): void
    {
        $this->creditCardSeeder->run();

        foreach (self::PLANS as $slug => $plan) {
            $tiers = $this->seededTemplate($slug)
                ->blueprint()->firstOrFail()
                ->tiers()->orderBy('sort_order')->orderBy('id')->get();

            $this->assertSame(count($plan['tiers']), $tiers->count(), "{$slug}: số bậc đúng cấu hình.");

            foreach ($plan['tiers'] as $index => $expected) {
                $tier = $tiers[$index];
                $asMoney = fn ($value) => $value === null ? null : (float) $value;

                $this->assertSame($expected['name'], $tier->name);
                $this->assertSame($asMoney($expected['min']), $asMoney($tier->min_total_spend));
                $this->assertSame($asMoney($expected['max']), $asMoney($tier->max_total_spend));
                $this->assertSame($expected['cap'], $tier->max_cashback_per_period);

                $rules = $tier->tierCategoryRules()->orderBy('sort_order')->orderBy('id')->get();
                $fallback = $rules->filter(fn (PolicyTierCategory $r): bool => $r->isFallback())->first();
                $targets = $rules->reject(fn (PolicyTierCategory $r): bool => $r->isFallback())->values();

                $this->assertNotNull($fallback, "{$slug} bậc {$index}: phải có đúng 1 fallback.");
                $this->assertSame($expected['fallback']['percent'], $fallback->cashback_percent);
                $this->assertSame($expected['fallback']['counts_cap'], (bool) $fallback->counts_toward_tier_cap);
                $this->assertSame(
                    $asMoney($expected['fallback']['min_tx']),
                    $asMoney($fallback->min_transaction_amount),
                );
                $this->assertNull($fallback->category_id);
                $this->assertNull($fallback->combo_id);
                $this->assertSame(PolicyTierCategory::SCOPE_OTHER, $fallback->scope_type);
                $this->assertSame(
                    $targets->max(fn (PolicyTierCategory $r): int => (int) $r->sort_order) + 1,
                    (int) $fallback->sort_order,
                    'Fallback luôn đứng cuối bậc.',
                );

                $this->assertSame(count($expected['rules']), $targets->count(), "{$slug} bậc {$index}: số rule ưu đãi.");

                foreach ($expected['rules'] as $offset => $rule) {
                    $model = $targets[$offset];

                    $this->assertSame($asMoney($rule['from'] ?? 0), $asMoney($model->spend_from));
                    $this->assertSame($asMoney($rule['to'] ?? null), $asMoney($model->spend_to));

                    if (isset($rule['combo'])) {
                        // Rule combo: nhiều danh mục chia sẻ chung một trần.
                        $this->assertNull($model->category_id);
                        $this->assertSame($this->comboBySlug($rule['combo'])->id, (int) $model->combo_id);
                    } else {
                        $this->assertSame($this->categoryBySlug($rule['cat'])->id, (int) $model->category_id);
                        $this->assertNull($model->combo_id);
                    }

                    $this->assertSame($rule['percent'], $model->cashback_percent);
                    $this->assertSame($rule['counts_cap'] ?? false, (bool) $model->counts_toward_tier_cap);
                    $this->assertSame($asMoney($rule['cap_tx'] ?? null), $asMoney($model->max_cashback_per_transaction));
                    $this->assertSame($asMoney($rule['cap_cat'] ?? null), $asMoney($model->max_cashback_per_category_per_period));
                    $this->assertSame($asMoney($rule['min_tx'] ?? null), $asMoney($model->min_transaction_amount));
                    // Danh mục tự chọn chưa chọn: rule có sẵn nhưng tắt.
                    $this->assertSame($rule['enabled'] ?? true, (bool) $model->is_enabled, "{$slug}: cờ bật rule.");
                }
            }
        }
    }

    #[Test]
    public function reporter_flagged_products_are_not_seeded(): void
    {
        $this->creditCardSeeder->run();

        foreach (self::NOT_SEEDED_SLUGS as $slug) {
            $this->assertNull(
                PolicyTemplate::query()->system()->where('slug', $slug)->first(),
                "Sản phẩm nghi ngờ ({$slug}) không được tạo template."
            );
        }
    }

    #[Test]
    public function seeder_is_idempotent_for_researched_templates(): void
    {
        $this->creditCardSeeder->run();
        $this->creditCardSeeder->run();

        foreach (self::PLANS as $slug => $plan) {
            $this->assertSame(
                1,
                PolicyTemplate::query()->system()->where('slug', $slug)->count(),
                "Chạy lại không được tạo template thứ hai ({$slug})."
            );

            $template = $this->seededTemplate($slug);
            $this->assertSame(1, $template->blueprints()->count());

            foreach ($plan['tiers'] as $index => $expected) {
                $tier = $template->blueprint()->firstOrFail()->tiers()->orderBy('sort_order')->orderBy('id')->get()[$index];
                $this->assertSame(1, $tier->tierCategoryRules()->fallback()->count());
                $this->assertSame(1 + count($expected['rules']), $tier->tierCategoryRules()->count());
            }
        }
    }

    // =====================================================================
    // B · Áp dụng sản phẩm
    // =====================================================================

    #[Test]
    public function researched_templates_attach_to_matching_cards_by_bank_and_product_keyword(): void
    {
        $this->creditCardSeeder->run();

        foreach (self::PLANS as $slug => $plan) {
            $bank = $this->bankBySlug($plan['bank']);

            $card = $this->makeUserCard($this->user->id, [
                'bank_id' => $bank->id,
                'name' => $plan['name'],
            ]);

            $version = $this->cloner->attachTemplateToCard(
                $card,
                $this->seededTemplate($slug),
                CarbonImmutable::parse('2026-10-01'),
            );

            $this->assertNotNull($version);
            $this->assertSame((int) $card->id, (int) $version->user_card_id);
            $this->assertSame(1, (int) $version->version_no);
            $this->assertSame((int) $version->id, (int) $card->refresh()->current_policy_id);
        }
    }

    #[Test]
    public function researched_templates_attach_regardless_of_bank_or_card_name(): void
    {
        // Quyết định 16/11/2026: không chặn theo ngân hàng/tên sản phẩm. Ràng buộc
        // applicable_* chỉ còn dùng để gợi ý (applicableToCard vẫn trả đúng/sai).
        $this->creditCardSeeder->run();

        $template = $this->seededTemplate('sacombank-platinum-amex');
        $effective = CarbonImmutable::parse('2026-10-01');

        $wrongBankCard = $this->makeUserCard($this->user->id, [
            'bank_id' => $this->bankBySlug('mb')->id,
            'name' => 'Sacombank Platinum American Express',
        ]);
        $wrongProductCard = $this->makeUserCard($this->user->id, [
            'bank_id' => $this->bankBySlug('stb')->id,
            'name' => 'Sacombank Uniq Visa',
        ]);

        foreach ([$wrongBankCard, $wrongProductCard] as $card) {
            $this->assertFalse($template->applicableToCard($card), 'Vẫn nhận biết được là không khớp (để gợi ý).');
            $version = $this->policies->cloneUserTemplate($card, (int) $template->id, $effective);
            $this->assertSame((int) $version->id, (int) $card->refresh()->current_policy_id);
        }
    }

    // =====================================================================
    // C · Hành vi engine (CashbackRecordService thật)
    // =====================================================================

    #[Test]
    public function sacombank_visa_cashback_applies_16_8_and_6_8_percent_with_039_fallback_and_min_transaction(): void
    {
        $card = $this->makeCardWithTemplate('sacombank-visa-platinum-cashback');
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card, $period, '2026-10-05', '3000000', $this->categoryBySlug('goi-xe-di-chuyen'));
        $this->addTxn($card, $period, '2026-10-06', '2000000', $this->categoryBySlug('sieu-thi-tien-loi'));
        $this->addTxn($card, $period, '2026-10-07', '1000000', $this->categoryBySlug('xang-dau'));
        $small = $this->addTxn($card, $period, '2026-10-08', '50000', $this->categoryBySlug('sieu-thi-tien-loi'));

        $this->records->calculatePeriod($card, $period);

        // Di chuyển 3tr × 16,8% = 504.000; Siêu thị 2tr × 6,8% = 136.000;
        // nền 0,39% cho xăng dầu 1tr = 3.900. Giao dịch 50k dưới mức
        // 100.000đ được hoàn ⇒ không sinh hoàn tiền.
        $this->assertSame('16.800', $this->snapshotPercent($card, $period, 'goi-xe-di-chuyen'));
        $this->assertSame('504000.00', $this->snapshotAmount($card, $period, 'goi-xe-di-chuyen'));
        $this->assertSame('6.800', $this->snapshotPercent($card, $period, 'sieu-thi-tien-loi'));
        $this->assertSame('136000.00', $this->snapshotAmount($card, $period, 'sieu-thi-tien-loi'));
        $this->assertSame('0.390', $this->snapshotPercent($card, $period, 'xang-dau'));
        $this->assertSame('3900.00', $this->snapshotAmount($card, $period, 'xang-dau'));

        $this->assertSame('0.00', $small->refresh()->cashback_amount_snapshot, 'Giao dịch dưới 100.000đ không được hoàn.');
        $this->assertSame('643900.00', $period->refresh()->total_cashback);
    }

    #[Test]
    public function sacombank_visa_cashback_caps_the_bonus_group_at_680000_per_period(): void
    {
        $card = $this->makeCardWithTemplate('sacombank-visa-platinum-cashback');
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card, $period, '2026-10-05', '4000000', $this->categoryBySlug('goi-xe-di-chuyen'));
        $this->addTxn($card, $period, '2026-10-06', '1000000', $this->categoryBySlug('sieu-thi-tien-loi'));

        $this->records->calculatePeriod($card, $period);

        // 4tr × 16,8% = 672.000 + 1tr × 6,8% = 68.000 ⇒ trần chung 680.000.
        $this->assertSame('680000.00', $period->refresh()->total_cashback);
    }

    #[Test]
    public function amex_applies_travel_and_foreign_rates_and_enforces_the_1m_total_cap(): void
    {
        $this->creditCardSeeder->run();

        // Cận dưới trần: du lịch 1tr (20%) + nước ngoài POS 1tr (10%) + nước ngoài online
        // 1tr (5%) + nền 1tr (0,5%).
        $card = $this->makeCardWithTemplate('sacombank-platinum-amex');
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card, $period, '2026-10-05', '1000000', $this->categoryBySlug('ve-may-bay-du-lich'));
        $this->addTxn($card, $period, '2026-10-06', '1000000', $this->categoryBySlug('chi-tieu-nuoc-ngoai-offline'));
        $this->addTxn($card, $period, '2026-10-06', '1000000', $this->categoryBySlug('chi-tieu-nuoc-ngoai'));
        $this->addTxn($card, $period, '2026-10-07', '1000000', $this->categoryBySlug('xang-dau'));

        $this->records->calculatePeriod($card, $period);
        $period->refresh();

        $this->assertSame('200000.00', $this->snapshotAmount($card, $period, 've-may-bay-du-lich'));
        $this->assertSame('100000.00', $this->snapshotAmount($card, $period, 'chi-tieu-nuoc-ngoai-offline'));
        $this->assertSame('50000.00', $this->snapshotAmount($card, $period, 'chi-tieu-nuoc-ngoai'));
        $this->assertSame('5000.00', $this->snapshotAmount($card, $period, 'xang-dau'));
        $this->assertSame('355000.00', $period->total_cashback);

        // Vượt trần: du lịch 6tr × 20% = 1,2tr thô ⇒ khoá ở 1.000.000 (trần cả nền).
        $card2 = $this->makeCardWithTemplate('sacombank-platinum-amex');
        $period2 = $this->periods->resolvePeriodForDate($card2, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card2, $period2, '2026-10-05', '6000000', $this->categoryBySlug('khach-san-luu-tru'));

        $this->records->calculatePeriod($card2, $period2);

        $this->assertSame('20.000', $this->snapshotPercent($card2, $period2, 'khach-san-luu-tru'));
        $this->assertSame('1000000.00', $period2->refresh()->total_cashback);
    }

    #[Test]
    public function mb_jcb_platinum_pays_shopee_and_tiktok_from_2m_each_with_shared_500k_cap(): void
    {
        $card = $this->makeCardWithTemplate('mb-jcb-platinum');
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));

        // Shopee dưới 2 triệu ⇒ chưa hoàn; ẩm thực, siêu thị không thuộc chương trình.
        $this->addTxn($card, $period, '2026-10-03', '1500000', $this->categoryBySlug('shopee'));
        $this->addTxn($card, $period, '2026-10-04', '3000000', $this->categoryBySlug('am-thuc-an-uong'));
        $this->addTxn($card, $period, '2026-10-05', '3000000', $this->categoryBySlug('sieu-thi-tien-loi'));
        $this->records->calculatePeriod($card, $period);
        $this->assertSame('0.00', $period->refresh()->total_cashback);

        // Shopee đạt 2 triệu ⇒ cả 2 triệu được 10% (hồi tố); TikTok 2 triệu ⇒ 10%.
        $this->addTxn($card, $period, '2026-10-06', '500000', $this->categoryBySlug('shopee'));
        $this->addTxn($card, $period, '2026-10-07', '2000000', $this->categoryBySlug('tiktok'));
        $this->records->calculatePeriod($card, $period);
        $this->assertSame('200000.00', $this->snapshotAmount($card, $period, 'tiktok'));
        $this->assertSame('0.00', $this->snapshotAmount($card, $period, 'am-thuc-an-uong'));
        $this->assertSame('400000.00', $period->refresh()->total_cashback);

        // Trần chung 500.000đ/kỳ cho cả 2 sàn.
        $this->addTxn($card, $period, '2026-10-08', '3000000', $this->categoryBySlug('tiktok'));
        $this->records->calculatePeriod($card, $period);
        $this->assertSame('500000.00', $period->refresh()->total_cashback);
    }

    #[Test]
    public function mb_jcb_platinum_fix_migration_adds_version_2_only_over_the_old_seed_config(): void
    {
        $this->creditCardSeeder->run();
        $template = $this->seededTemplate('mb-jcb-platinum');
        $v1 = $template->currentBlueprint();

        // Dựng lại cấu hình seed cũ trên DB đang chạy: Ẩm thực + Siêu thị.
        $rules = PolicyTierCategory::query()->whereIn('tier_id', $v1->tiers()->pluck('id'))->whereNotNull('category_id')->orderBy('id')->get();
        $rules[0]->forceFill(['category_id' => $this->categoryBySlug('am-thuc-an-uong')->id])->save();
        $rules[1]->forceFill(['category_id' => $this->categoryBySlug('sieu-thi-tien-loi')->id])->save();

        $migration = require base_path('database/migrations/creditcard/2026_11_21_000006_fix_mb_jcb_platinum_rules.php');
        $migration->up();

        $v2 = $template->fresh()->currentBlueprint();
        $this->assertNotSame($v1->id, $v2->id);
        $this->assertSame(2, (int) $v2->version_no);
        $tier = $v2->tiers()->sole();
        $this->assertSame('500000.00', $tier->max_cashback_per_period);
        $targets = $tier->tierCategoryRules()->whereNotNull('category_id')->get();
        $this->assertEqualsCanonicalizing(
            [$this->categoryBySlug('shopee')->id, $this->categoryBySlug('tiktok')->id],
            $targets->pluck('category_id')->map(fn ($id) => (int) $id)->all(),
        );
        $this->assertSame(['2000000.00'], $targets->pluck('spend_from')->unique()->values()->all());
        $this->assertStringContainsString('Shopee', (string) $template->fresh()->description);

        // Chạy lại: blueprint không còn là cấu hình cũ ⇒ không tạo version 3.
        $migration->up();
        $this->assertSame($v2->id, $template->fresh()->currentBlueprint()->id);
    }

    #[Test]
    public function mb_jcb_platinum_2026_10_terms_gate_other_spend_2m_and_reach_unmodified_cards_only(): void
    {
        $plain = $this->makeCardWithTemplate('mb-jcb-platinum');
        $custom = $this->makeCardWithTemplate('mb-jcb-platinum');
        $customPolicy = (int) $custom->fresh()->current_policy_id;
        PolicyTierCategory::query()->whereIn('tier_id', PolicyTier::query()->where('policy_id', $customPolicy)->pluck('id'))
            ->where('category_id', $this->categoryBySlug('tiktok')->id)->update(['cashback_percent' => '8.000']);

        $migration = require base_path('database/migrations/creditcard/2026_11_26_000001_apply_mb_jcb_platinum_2026_10_terms.php');
        $migration->up();

        $blueprint = $this->seededTemplate('mb-jcb-platinum')->currentBlueprint();
        $this->assertTrue(SpendQualification::query()->where('policy_version_id', $blueprint->id)->exists());
        $this->assertTrue(SpendQualification::query()->where('policy_version_id', $plain->fresh()->current_policy_id)->exists());
        $this->assertFalse(SpendQualification::query()->where('policy_version_id', $customPolicy)->exists(), 'Thẻ đã chỉnh riêng không bị đụng.');

        $period = $this->periods->resolvePeriodForDate($plain, CarbonImmutable::parse('2026-11-10'));
        $this->addTxn($plain, $period, '2026-11-03', '2000000', $this->categoryBySlug('shopee'));
        $this->addTxn($plain, $period, '2026-11-04', '2000000', $this->categoryBySlug('tiktok'));
        $this->addTxn($plain, $period, '2026-11-05', '1500000', $this->categoryBySlug('am-thuc-an-uong'));
        $this->addTxn($plain, $period, '2026-11-05', '900000', $this->categoryBySlug('chi-tieu-khong-hoan-tien'));
        $this->records->calculatePeriod($plain, $period);
        $this->assertSame('0.00', $period->refresh()->total_cashback, 'Lĩnh vực khác 1,5tr (không tính Shopee/TikTok/không hoàn) ⇒ chưa đạt 2tr.');

        // Gọi xe & di chuyển vẫn tính vào lĩnh vực khác (phương án user chọn).
        $this->addTxn($plain, $period, '2026-11-06', '500000', $this->categoryBySlug('goi-xe-di-chuyen'));
        $this->records->calculatePeriod($plain, $period);
        $this->assertSame('400000.00', $period->refresh()->total_cashback);

        // Chạy lại: không nhân đôi điều kiện.
        $migration->up();
        $this->assertSame(1, SpendQualification::query()->where('policy_version_id', $blueprint->id)->count());
    }

    #[Test]
    public function mb_jcb_platinum_shopee_2m_alone_earns_10_percent_without_tiktok(): void
    {
        $card = $this->makeCardWithTemplate('mb-jcb-platinum');
        (require base_path('database/migrations/creditcard/2026_11_26_000001_apply_mb_jcb_platinum_2026_10_terms.php'))->up();
        $card->refresh();
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-11-10'));
        $this->addTxn($card, $period, '2026-11-03', '2500000', $this->categoryBySlug('shopee'));
        $this->addTxn($card, $period, '2026-11-04', '1000000', $this->categoryBySlug('tiktok'));
        $this->addTxn($card, $period, '2026-11-05', '2000000', $this->categoryBySlug('am-thuc-an-uong'));

        $this->records->calculatePeriod($card, $period);

        // Mốc 2tr đo trên doanh số TỪNG sàn: Shopee 2,5tr ⇒ 10%; TikTok 1tr chưa đủ ⇒ 0.
        $this->assertSame('250000.00', $this->snapshotAmount($card, $period, 'shopee'));
        $this->assertSame('0.00', $this->snapshotAmount($card, $period, 'tiktok'));
        $this->assertSame('250000.00', $period->refresh()->total_cashback);
    }

    #[Test]
    public function shinhan_365_keeps_the_040_percent_base_below_the_spend_threshold(): void
    {
        // Dưới 3 triệu/kỳ ⇒ chỉ có nền 0,4% (siêu thị chưa được nhóm ưu đãi).
        $card = $this->makeCardWithTemplate('shinhan-365-cashback-platinum');
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card, $period, '2026-10-05', '1000000', $this->categoryBySlug('sieu-thi-tien-loi'));

        $this->records->calculatePeriod($card, $period);

        $this->assertSame('0.400', $this->snapshotPercent($card, $period, 'sieu-thi-tien-loi'));
        $this->assertSame('4000.00', $this->snapshotAmount($card, $period, 'sieu-thi-tien-loi'));
        $this->assertSame('4000.00', $period->refresh()->total_cashback);

        // Từ 3 triệu/kỳ ⇒ siêu thị nhận 10%.
        $card2 = $this->makeCardWithTemplate('shinhan-365-cashback-platinum');
        $period2 = $this->periods->resolvePeriodForDate($card2, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card2, $period2, '2026-10-05', '3000000', $this->categoryBySlug('sieu-thi-tien-loi'));

        $this->records->calculatePeriod($card2, $period2);

        $this->assertSame('10.000', $this->snapshotPercent($card2, $period2, 'sieu-thi-tien-loi'));
        $this->assertSame('300000.00', $period2->refresh()->total_cashback);
    }

    // =====================================================================
    // D · Hành vi engine cho 6 template bổ sung (12/10/2026)
    //
    // Mỗi test khẳng định ĐÚNG hành vi engine đọc từ blueprint đã seed. Các
    // test có tên "..._documented_limit" cố định một GIỚI HẠN đã biết của
    // engine (không phải bug): chúng mô tả engine xấp xỉ chính sách thật tới
    // đâu, để không ai tưởng nhầm là đã hỗ trợ đầy đủ.
    // =====================================================================

    #[Test]
    public function vpbank_s_rewards_pays_nothing_below_5m_and_applies_shopee_12_and_combo_4_above(): void
    {
        // Dưới 5 triệu/kỳ ⇒ bậc 1 (không rule), fallback 0% ⇒ KHÔNG hoàn.
        $below = $this->makeCardWithTemplate('vpbank-s-rewards-mastercard');
        $periodBelow = $this->periods->resolvePeriodForDate($below, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($below, $periodBelow, '2026-10-05', '2000000', $this->categoryBySlug('am-thuc-an-uong'));

        $this->records->calculatePeriod($below, $periodBelow);

        $this->assertSame('0.000', $this->snapshotPercent($below, $periodBelow, 'am-thuc-an-uong'));
        $this->assertSame('0.00', $this->snapshotAmount($below, $periodBelow, 'am-thuc-an-uong'));
        $this->assertSame('0.00', $periodBelow->refresh()->total_cashback, 'Dưới 5 triệu không hoàn.');

        // Đúng ngưỡng 5 triệu/kỳ ⇒ bậc 2: Shopee 12%, combo (Siêu thị/Ăn uống/
        // Di chuyển) 4%, còn lại 0,1%.
        $card = $this->makeCardWithTemplate('vpbank-s-rewards-mastercard');
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card, $period, '2026-10-05', '1000000', $this->categoryBySlug('shopee'));
        $this->addTxn($card, $period, '2026-10-06', '1000000', $this->categoryBySlug('am-thuc-an-uong'));
        $this->addTxn($card, $period, '2026-10-07', '2000000', $this->categoryBySlug('goi-xe-di-chuyen'));
        $this->addTxn($card, $period, '2026-10-08', '1000000', $this->categoryBySlug('xang-dau'));

        $this->records->calculatePeriod($card, $period);

        $this->assertSame('12.000', $this->snapshotPercent($card, $period, 'shopee'));
        $this->assertSame('120000.00', $this->snapshotAmount($card, $period, 'shopee'));
        $this->assertSame('4.000', $this->snapshotPercent($card, $period, 'am-thuc-an-uong'));
        $this->assertSame('40000.00', $this->snapshotAmount($card, $period, 'am-thuc-an-uong'));
        $this->assertSame('4.000', $this->snapshotPercent($card, $period, 'goi-xe-di-chuyen'));
        $this->assertSame('80000.00', $this->snapshotAmount($card, $period, 'goi-xe-di-chuyen'));
        $this->assertSame('0.100', $this->snapshotPercent($card, $period, 'xang-dau'));
        $this->assertSame('1000.00', $this->snapshotAmount($card, $period, 'xang-dau'));
        $this->assertSame('241000.00', $period->refresh()->total_cashback);
    }

    #[Test]
    public function vpbank_s_rewards_caps_shopee_at_400k(): void
    {
        $card = $this->makeCardWithTemplate('vpbank-s-rewards-mastercard');
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card, $period, '2026-10-05', '5000000', $this->categoryBySlug('shopee'));

        $this->records->calculatePeriod($card, $period);

        // 5tr × 12% = 600.000 thô ⇒ trần riêng Shopee 400.000.
        $this->assertSame('12.000', $this->snapshotPercent($card, $period, 'shopee'));
        $this->assertSame('400000.00', $this->snapshotAmount($card, $period, 'shopee'));
        $this->assertSame('400000.00', $period->refresh()->total_cashback);
    }

    #[Test]
    public function vpbank_s_rewards_combo_group_cap_is_shared_by_the_whole_group(): void
    {
        // Thể lệ: TRẦN CHUNG 200.000 xu/kỳ cho cả nhóm 4% (Siêu thị + Ăn uống + Di
        // chuyển). Trước 22/11/2026 engine áp trần theo TỪNG danh mục (tổng 400.000).
        $card = $this->makeCardWithTemplate('vpbank-s-rewards-mastercard');
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card, $period, '2026-10-05', '6000000', $this->categoryBySlug('am-thuc-an-uong'));
        $this->addTxn($card, $period, '2026-10-06', '6000000', $this->categoryBySlug('goi-xe-di-chuyen'));

        $this->records->calculatePeriod($card, $period);

        // Ăn uống 240.000 thô ⇒ chạm trần nhóm 200.000; Di chuyển hết phần ⇒ 0.
        $this->assertSame('200000.00', $this->snapshotAmount($card, $period, 'am-thuc-an-uong'));
        $this->assertSame('0.00', $this->snapshotAmount($card, $period, 'goi-xe-di-chuyen'));
        $this->assertSame('200000.00', $period->refresh()->total_cashback);
    }

    #[Test]
    public function hsbc_cash_back_applies_supermarket_bonus_health_education_and_03_fallback(): void
    {
        $card = $this->makeCardWithTemplate('hsbc-cash-back');
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card, $period, '2026-10-05', '1000000', $this->categoryBySlug('sieu-thi-tien-loi'));
        $this->addTxn($card, $period, '2026-10-06', '1000000', $this->categoryBySlug('y-te-benh-vien'));
        $this->addTxn($card, $period, '2026-10-07', '1000000', $this->categoryBySlug('giao-duc-hoc-phi'));
        $this->addTxn($card, $period, '2026-10-08', '1000000', $this->categoryBySlug('xang-dau'));
        $this->addTxn($card, $period, '2026-10-09', '1000000', $this->categoryBySlug('bao-hiem'));

        $this->records->calculatePeriod($card, $period);

        $this->assertSame('6.000', $this->snapshotPercent($card, $period, 'sieu-thi-tien-loi'));
        $this->assertSame('60000.00', $this->snapshotAmount($card, $period, 'sieu-thi-tien-loi'));
        $this->assertSame('1.000', $this->snapshotPercent($card, $period, 'y-te-benh-vien'));
        $this->assertSame('10000.00', $this->snapshotAmount($card, $period, 'y-te-benh-vien'));
        $this->assertSame('1.000', $this->snapshotPercent($card, $period, 'giao-duc-hoc-phi'));
        $this->assertSame('10000.00', $this->snapshotAmount($card, $period, 'giao-duc-hoc-phi'));
        // Chi tiêu khác (xăng dầu, bảo hiểm) 0,3% theo thể lệ.
        $this->assertSame('0.300', $this->snapshotPercent($card, $period, 'xang-dau'));
        $this->assertSame('3000.00', $this->snapshotAmount($card, $period, 'xang-dau'));
        $this->assertSame('0.300', $this->snapshotPercent($card, $period, 'bao-hiem'));
        $this->assertSame('86000.00', $period->refresh()->total_cashback);
    }

    #[Test]
    public function hsbc_cash_back_caps_supermarket_at_200k_and_ignores_salary_tier_documented_limit(): void
    {
        // GIỚI HẠN ĐÃ BIẾT: HSBC 8% nếu nhận lương qua HSBC không có cờ dữ liệu
        // ⇒ engine luôn áp 6%. Trần cũng được hiểu theo KỲ SAO KÊ (engine) chứ
        // không theo THÁNG DƯƠNG LỊCH (chính sách).
        $card = $this->makeCardWithTemplate('hsbc-cash-back');
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card, $period, '2026-10-05', '5000000', $this->categoryBySlug('sieu-thi-tien-loi'));

        $this->records->calculatePeriod($card, $period);

        $this->assertSame('6.000', $this->snapshotPercent($card, $period, 'sieu-thi-tien-loi'));
        $this->assertSame('200000.00', $this->snapshotAmount($card, $period, 'sieu-thi-tien-loi'));
        $this->assertSame('200000.00', $period->refresh()->total_cashback);
    }

    #[Test]
    public function bidv_cashback_360_uses_2pct_supermarket_2pct_health_and_education_below_10m(): void
    {
        $card = $this->makeCardWithTemplate('bidv-visa-cashback-360');
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card, $period, '2026-10-05', '3000000', $this->categoryBySlug('sieu-thi-tien-loi'));
        $this->addTxn($card, $period, '2026-10-06', '1000000', $this->categoryBySlug('y-te-benh-vien'));
        $this->addTxn($card, $period, '2026-10-07', '1000000', $this->categoryBySlug('giao-duc-hoc-phi'));
        $this->addTxn($card, $period, '2026-10-08', '1000000', $this->categoryBySlug('xang-dau'));

        $this->records->calculatePeriod($card, $period);

        $this->assertSame('2.000', $this->snapshotPercent($card, $period, 'sieu-thi-tien-loi'));
        $this->assertSame('60000.00', $this->snapshotAmount($card, $period, 'sieu-thi-tien-loi'));
        $this->assertSame('2.000', $this->snapshotPercent($card, $period, 'y-te-benh-vien'));
        $this->assertSame('20000.00', $this->snapshotAmount($card, $period, 'y-te-benh-vien'));
        $this->assertSame('2.000', $this->snapshotPercent($card, $period, 'giao-duc-hoc-phi'));
        $this->assertSame('20000.00', $this->snapshotAmount($card, $period, 'giao-duc-hoc-phi'));
        $this->assertSame('0.000', $this->snapshotPercent($card, $period, 'xang-dau'));
        $this->assertSame('100000.00', $period->refresh()->total_cashback);
    }

    #[Test]
    public function bidv_cashback_360_switches_supermarket_band_to_10pct_at_exactly_10m(): void
    {
        $card = $this->makeCardWithTemplate('bidv-visa-cashback-360');
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card, $period, '2026-10-05', '10000000', $this->categoryBySlug('sieu-thi-tien-loi'));

        $this->records->calculatePeriod($card, $period);

        // Doanh số siêu thị đúng 10 triệu ⇒ rơi vào dải [10tr, ∞) → 10%.
        // 10tr × 10% = 1.000.000 thô ⇒ trần nhóm 300.000.
        $this->assertSame('10.000', $this->snapshotPercent($card, $period, 'sieu-thi-tien-loi'));
        $this->assertSame('300000.00', $this->snapshotAmount($card, $period, 'sieu-thi-tien-loi'));
        $this->assertSame('300000.00', $period->refresh()->total_cashback);
    }

    #[Test]
    public function bidv_cashback_360_enforces_the_500k_per_period_total_cap(): void
    {
        $card = $this->makeCardWithTemplate('bidv-visa-cashback-360');
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card, $period, '2026-10-05', '20000000', $this->categoryBySlug('y-te-benh-vien'));
        $this->addTxn($card, $period, '2026-10-06', '20000000', $this->categoryBySlug('giao-duc-hoc-phi'));

        $this->records->calculatePeriod($card, $period);

        // Y tế: 20tr × 2% = 400.000 thô ⇒ trần nhóm 300.000.
        // Giáo dục: 400.000 thô ⇒ trần nhóm 300.000, rồi trần kỳ còn 500.000-300.000
        // = 200.000 ⇒ còn 200.000. Tổng kỳ = 500.000.
        $this->assertSame('300000.00', $this->snapshotAmount($card, $period, 'y-te-benh-vien'));
        $this->assertSame('200000.00', $this->snapshotAmount($card, $period, 'giao-duc-hoc-phi'));
        $this->assertSame('500000.00', $period->refresh()->total_cashback);
    }

    #[Test]
    public function tpb_evo_switches_online_rate_by_period_spend_and_caps_at_500k(): void
    {
        // Bậc 1 (< 10 triệu/kỳ): 1%.
        $card = $this->makeCardWithTemplate('tpb-evo');
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card, $period, '2026-10-05', '5000000', $this->categoryBySlug('shopee'));

        $this->records->calculatePeriod($card, $period);

        $this->assertSame('1.000', $this->snapshotPercent($card, $period, 'shopee'));
        $this->assertSame('50000.00', $period->refresh()->total_cashback);

        // Bậc 2 (10–30 triệu/kỳ): 5%, trần 500.000.
        $card2 = $this->makeCardWithTemplate('tpb-evo');
        $period2 = $this->periods->resolvePeriodForDate($card2, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card2, $period2, '2026-10-05', '10000000', $this->categoryBySlug('shopee'));

        $this->records->calculatePeriod($card2, $period2);

        $this->assertSame('5.000', $this->snapshotPercent($card2, $period2, 'shopee'));
        $this->assertSame('500000.00', $period2->refresh()->total_cashback);
    }

    #[Test]
    public function tpb_evo_applies_10pct_at_30m_and_caps_at_500k(): void
    {
        $card = $this->makeCardWithTemplate('tpb-evo');
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card, $period, '2026-10-05', '30000000', $this->categoryBySlug('shopee'));

        $this->records->calculatePeriod($card, $period);

        // 30tr × 10% = 3.000.000 thô ⇒ trần kỳ 500.000.
        $this->assertSame('10.000', $this->snapshotPercent($card, $period, 'shopee'));
        $this->assertSame('500000.00', $period->refresh()->total_cashback);
    }

    #[Test]
    public function tpb_evo_only_rewards_the_approximated_online_combo_documented_limit(): void
    {
        // GIỚI HẠN ĐÃ BIẾT: TPBank EVO hoàn theo KÊNH trực tuyến; engine không có
        // cờ kênh nên xấp xỉ bằng combo danh mục TMĐT `tpb-evo-online`. Danh mục
        // không nằm trong combo (vd. thời trang mua online) rơi về fallback 0%.
        $card = $this->makeCardWithTemplate('tpb-evo');
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card, $period, '2026-10-05', '5000000', $this->categoryBySlug('shopee'));
        $this->addTxn($card, $period, '2026-10-06', '5000000', $this->categoryBySlug('thoi-trang'));

        $this->records->calculatePeriod($card, $period);

        // Tổng 10tr ⇒ bậc 2: Shopee (trong combo) 5%; thời trang fallback 0%.
        $this->assertSame('5.000', $this->snapshotPercent($card, $period, 'shopee'));
        $this->assertSame('250000.00', $this->snapshotAmount($card, $period, 'shopee'));
        $this->assertSame('0.000', $this->snapshotPercent($card, $period, 'thoi-trang'));
        $this->assertSame('0.00', $this->snapshotAmount($card, $period, 'thoi-trang'));
        $this->assertSame('250000.00', $period->refresh()->total_cashback);
    }

    #[Test]
    public function vib_online_plus_applies_foreign_5_online_3_and_01_fallback(): void
    {
        $card = $this->makeCardWithTemplate('vib-online-plus-2in1');
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card, $period, '2026-10-05', '1000000', $this->categoryBySlug('chi-tieu-nuoc-ngoai'));
        $this->addTxn($card, $period, '2026-10-06', '1000000', $this->categoryBySlug('shopee'));
        $this->addTxn($card, $period, '2026-10-07', '1000000', $this->categoryBySlug('xang-dau'));

        $this->records->calculatePeriod($card, $period);

        $this->assertSame('5.000', $this->snapshotPercent($card, $period, 'chi-tieu-nuoc-ngoai'));
        $this->assertSame('50000.00', $this->snapshotAmount($card, $period, 'chi-tieu-nuoc-ngoai'));
        $this->assertSame('3.000', $this->snapshotPercent($card, $period, 'shopee'));
        $this->assertSame('30000.00', $this->snapshotAmount($card, $period, 'shopee'));
        $this->assertSame('0.100', $this->snapshotPercent($card, $period, 'xang-dau'));
        $this->assertSame('1000.00', $this->snapshotAmount($card, $period, 'xang-dau'));
        $this->assertSame('81000.00', $period->refresh()->total_cashback);
    }

    #[Test]
    public function vib_online_plus_enforces_600k_per_period_cap_across_all_rewarded_spend(): void
    {
        $card = $this->makeCardWithTemplate('vib-online-plus-2in1');
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card, $period, '2026-10-05', '12000000', $this->categoryBySlug('chi-tieu-nuoc-ngoai'));
        $this->addTxn($card, $period, '2026-10-06', '1000000', $this->categoryBySlug('shopee'));

        $this->records->calculatePeriod($card, $period);

        // Nước ngoài 12tr × 5% = 600.000 ⇒ chạm trần kỳ 600.000 (mọi rule đều
        // counts_toward_tier_cap) ⇒ Shopee 3% còn 0.
        $this->assertSame('600000.00', $this->snapshotAmount($card, $period, 'chi-tieu-nuoc-ngoai'));
        $this->assertSame('0.00', $this->snapshotAmount($card, $period, 'shopee'));
        $this->assertSame('600000.00', $period->refresh()->total_cashback);
    }

    #[Test]
    public function ocb_jcb_platinum_applies_7pct_health_and_insurance_below_30m(): void
    {
        $card = $this->makeCardWithTemplate('ocb-jcb-platinum');
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card, $period, '2026-10-05', '1000000', $this->categoryBySlug('y-te-benh-vien'));
        $this->addTxn($card, $period, '2026-10-06', '1000000', $this->categoryBySlug('bao-hiem'));
        $this->addTxn($card, $period, '2026-10-07', '1000000', $this->categoryBySlug('xang-dau'));

        $this->records->calculatePeriod($card, $period);

        $this->assertSame('7.000', $this->snapshotPercent($card, $period, 'y-te-benh-vien'));
        $this->assertSame('70000.00', $this->snapshotAmount($card, $period, 'y-te-benh-vien'));
        $this->assertSame('7.000', $this->snapshotPercent($card, $period, 'bao-hiem'));
        $this->assertSame('70000.00', $this->snapshotAmount($card, $period, 'bao-hiem'));
        $this->assertSame('0.100', $this->snapshotPercent($card, $period, 'xang-dau'));
        $this->assertSame('1000.00', $this->snapshotAmount($card, $period, 'xang-dau'));
        $this->assertSame('141000.00', $period->refresh()->total_cashback);
    }

    // ---------------------------------------------------------------------
    // Thẻ bổ sung 15/11/2026: HSBC Live+, ACB Visa Signature, MB JCB Gold,
    // Techcombank Everyday/Visa Signature, VietinBank Visa Platinum Cashback
    // ---------------------------------------------------------------------

    #[Test]
    public function hsbc_live_plus_applies_6pct_dining_shopping_1pct_entertainment_and_03_fallback(): void
    {
        $card = $this->makeCardWithTemplate('hsbc-live-plus');
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card, $period, '2026-10-05', '1000000', $this->categoryBySlug('am-thuc-an-uong'));
        $this->addTxn($card, $period, '2026-10-06', '1000000', $this->categoryBySlug('thoi-trang'));
        $this->addTxn($card, $period, '2026-10-07', '1000000', $this->categoryBySlug('ung-dung-so-dich-vu-giai-tri'));
        $this->addTxn($card, $period, '2026-10-08', '1000000', $this->categoryBySlug('xang-dau'));

        $this->records->calculatePeriod($card, $period);

        $this->assertSame('6.000', $this->snapshotPercent($card, $period, 'am-thuc-an-uong'));
        $this->assertSame('60000.00', $this->snapshotAmount($card, $period, 'am-thuc-an-uong'));
        $this->assertSame('60000.00', $this->snapshotAmount($card, $period, 'thoi-trang'));
        $this->assertSame('10000.00', $this->snapshotAmount($card, $period, 'ung-dung-so-dich-vu-giai-tri'));
        $this->assertSame('0.300', $this->snapshotPercent($card, $period, 'xang-dau'));
        $this->assertSame('3000.00', $this->snapshotAmount($card, $period, 'xang-dau'));
        $this->assertSame('133000.00', $period->refresh()->total_cashback);
    }

    #[Test]
    public function hsbc_live_plus_shares_one_200k_cap_between_dining_and_shopping(): void
    {
        // Ăn uống + Mua sắm cùng nhóm combo ⇒ MỘT trần 200.000đ (không phải 200.000đ mỗi nhóm).
        $card = $this->makeCardWithTemplate('hsbc-live-plus');
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card, $period, '2026-10-05', '4000000', $this->categoryBySlug('am-thuc-an-uong'));
        $this->addTxn($card, $period, '2026-10-06', '4000000', $this->categoryBySlug('thoi-trang'));

        $this->records->calculatePeriod($card, $period);

        $this->assertSame(
            '200000.00',
            $period->refresh()->total_cashback,
            'Hai nhóm dùng chung trần 200.000đ/tháng của HSBC Live+ (cấu hình theo kỳ sao kê — giới hạn đã ghi chú).',
        );
    }

    #[Test]
    public function acb_visa_signature_applies_5pct_travel_dining_group_and_1pct_everything_else(): void
    {
        $card = $this->makeCardWithTemplate('acb-visa-signature');
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card, $period, '2026-10-05', '1000000', $this->categoryBySlug('am-thuc-an-uong'));
        $this->addTxn($card, $period, '2026-10-06', '2000000', $this->categoryBySlug('ve-may-bay-du-lich'));
        $this->addTxn($card, $period, '2026-10-07', '1000000', $this->categoryBySlug('xang-dau'));

        $this->records->calculatePeriod($card, $period);

        $this->assertSame('5.000', $this->snapshotPercent($card, $period, 'am-thuc-an-uong'));
        $this->assertSame('50000.00', $this->snapshotAmount($card, $period, 'am-thuc-an-uong'));
        $this->assertSame('1.000', $this->snapshotPercent($card, $period, 'xang-dau'));
        $this->assertSame('10000.00', $this->snapshotAmount($card, $period, 'xang-dau'));
        // Vé máy bay không có rule riêng ở danh mục hệ thống này ⇒ thuộc combo (5%): 100.000.
        $this->assertSame('160000.00', $period->refresh()->total_cashback);
    }

    #[Test]
    public function acb_visa_signature_caps_the_5pct_group_at_500k_points_per_period(): void
    {
        $card = $this->makeCardWithTemplate('acb-visa-signature');
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card, $period, '2026-10-05', '20000000', $this->categoryBySlug('am-thuc-an-uong'));

        $this->records->calculatePeriod($card, $period);

        $this->assertSame('500000.00', $this->snapshotAmount($card, $period, 'am-thuc-an-uong'));
    }

    #[Test]
    public function mb_jcb_gold_pays_nothing_below_500k_and_10pct_with_100k_group_caps_above(): void
    {
        $below = $this->makeCardWithTemplate('mb-jcb-classic-gold');
        $belowPeriod = $this->periods->resolvePeriodForDate($below, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($below, $belowPeriod, '2026-10-05', '400000', $this->categoryBySlug('ung-dung-so-dich-vu-giai-tri'));
        $this->records->calculatePeriod($below, $belowPeriod);
        $this->assertSame('0.00', $belowPeriod->refresh()->total_cashback);

        $card = $this->makeUserCard($this->user->id, [
            'bank_id' => $this->bankBySlug('mb')->id,
            'name' => 'MB JCB Gold',
        ]);
        $this->cloner->attachTemplateToCard($card, $this->seededTemplate('mb-jcb-classic-gold'), CarbonImmutable::parse('2026-10-01'));
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card, $period, '2026-10-05', '5000000', $this->categoryBySlug('ung-dung-so-dich-vu-giai-tri'));
        $this->addTxn($card, $period, '2026-10-06', '5000000', $this->categoryBySlug('goi-xe-di-chuyen'));

        $this->records->calculatePeriod($card, $period);

        $this->assertSame('100000.00', $this->snapshotAmount($card, $period, 'ung-dung-so-dich-vu-giai-tri'));
        $this->assertSame('100000.00', $this->snapshotAmount($card, $period, 'goi-xe-di-chuyen'));
        $this->assertSame('200000.00', $period->refresh()->total_cashback);
    }

    #[Test]
    public function techcombank_everyday_doubles_online_rates_from_15m_and_ignores_transactions_below_200k(): void
    {
        $card = $this->makeCardWithTemplate('techcombank-everyday');
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card, $period, '2026-10-05', '2000000', $this->categoryBySlug('chi-tieu-nuoc-ngoai'));
        $this->addTxn($card, $period, '2026-10-06', '150000', $this->categoryBySlug('mua-sam-truc-tuyen'));

        $this->records->calculatePeriod($card, $period);

        // Dưới 15 triệu: online quốc tế 8% (giao dịch ≥200.000đ); giao dịch 150.000đ không đạt tối thiểu.
        $this->assertSame('8.000', $this->snapshotPercent($card, $period, 'chi-tieu-nuoc-ngoai'));
        $this->assertSame('160000.00', $this->snapshotAmount($card, $period, 'chi-tieu-nuoc-ngoai'));
        $this->assertSame('0.00', $this->snapshotAmount($card, $period, 'mua-sam-truc-tuyen'));

        $high = $this->makeUserCard($this->user->id, [
            'bank_id' => $this->bankBySlug('tcb')->id,
            'name' => 'Tech Everyday 5% online',
        ]);
        $this->cloner->attachTemplateToCard($high, $this->seededTemplate('techcombank-everyday'), CarbonImmutable::parse('2026-10-01'));
        $highPeriod = $this->periods->resolvePeriodForDate($high, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($high, $highPeriod, '2026-10-05', '10000000', $this->categoryBySlug('chi-tieu-nuoc-ngoai'));
        $this->addTxn($high, $highPeriod, '2026-10-06', '6000000', $this->categoryBySlug('xang-dau'));

        $this->records->calculatePeriod($high, $highPeriod);

        // Tổng 16 triệu ≥ 15 triệu ⇒ nhân đôi: 16% quốc tế = 1.600.000, bị trần 500.000.
        $this->assertSame('16.000', $this->snapshotPercent($high, $highPeriod, 'chi-tieu-nuoc-ngoai'));
        $this->assertSame('500000.00', $this->snapshotAmount($high, $highPeriod, 'chi-tieu-nuoc-ngoai'));
    }

    #[Test]
    public function techcombank_visa_signature_applies_5pct_dining_3pct_travel_and_2m_total_cap(): void
    {
        $card = $this->makeCardWithTemplate('techcombank-visa-signature');
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card, $period, '2026-10-05', '1000000', $this->categoryBySlug('am-thuc-an-uong'));
        $this->addTxn($card, $period, '2026-10-06', '1000000', $this->categoryBySlug('khach-san-luu-tru'));
        $this->addTxn($card, $period, '2026-10-07', '1000000', $this->categoryBySlug('xang-dau'));

        $this->records->calculatePeriod($card, $period);

        $this->assertSame('5.000', $this->snapshotPercent($card, $period, 'am-thuc-an-uong'));
        $this->assertSame('50000.00', $this->snapshotAmount($card, $period, 'am-thuc-an-uong'));
        $this->assertSame('30000.00', $this->snapshotAmount($card, $period, 'khach-san-luu-tru'));
        $this->assertSame('0.00', $this->snapshotAmount($card, $period, 'xang-dau'));
        $this->assertSame('80000.00', $period->refresh()->total_cashback);

        $capped = $this->makeUserCard($this->user->id, [
            'bank_id' => $this->bankBySlug('tcb')->id,
            'name' => 'TCB Visa Signature',
        ]);
        $this->cloner->attachTemplateToCard($capped, $this->seededTemplate('techcombank-visa-signature'), CarbonImmutable::parse('2026-10-01'));
        $cappedPeriod = $this->periods->resolvePeriodForDate($capped, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($capped, $cappedPeriod, '2026-10-05', '60000000', $this->categoryBySlug('am-thuc-an-uong'));

        $this->records->calculatePeriod($capped, $cappedPeriod);

        $this->assertSame('2000000.00', $cappedPeriod->refresh()->total_cashback);
    }

    #[Test]
    public function vietinbank_visa_platinum_cashback_pays_only_from_5m_with_6pct_supermarket_and_350k_total_cap(): void
    {
        $below = $this->makeCardWithTemplate('vietinbank-visa-platinum-cashback');
        $belowPeriod = $this->periods->resolvePeriodForDate($below, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($below, $belowPeriod, '2026-10-05', '3000000', $this->categoryBySlug('sieu-thi-tien-loi'));
        $this->records->calculatePeriod($below, $belowPeriod);
        $this->assertSame('0.00', $belowPeriod->refresh()->total_cashback, 'Dưới 5 triệu/tháng không đủ điều kiện hoàn tiền.');

        $card = $this->makeUserCard($this->user->id, [
            'bank_id' => $this->bankBySlug('vietinbank')->id,
            'name' => 'Thẻ Vietin Bank',
        ]);
        $this->cloner->attachTemplateToCard($card, $this->seededTemplate('vietinbank-visa-platinum-cashback'), CarbonImmutable::parse('2026-10-01'));
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card, $period, '2026-10-05', '10000000', $this->categoryBySlug('sieu-thi-tien-loi'));

        $this->records->calculatePeriod($card, $period);

        // 6% × 10 triệu = 600.000 ⇒ bị trần nhóm 300.000.
        $this->assertSame('6.000', $this->snapshotPercent($card, $period, 'sieu-thi-tien-loi'));
        $this->assertSame('300000.00', $this->snapshotAmount($card, $period, 'sieu-thi-tien-loi'));
    }

    #[Test]
    public function ocb_jcb_platinum_caps_each_reward_group_at_150k_below_30m(): void
    {
        $card = $this->makeCardWithTemplate('ocb-jcb-platinum');
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card, $period, '2026-10-05', '10000000', $this->categoryBySlug('y-te-benh-vien'));
        $this->addTxn($card, $period, '2026-10-06', '10000000', $this->categoryBySlug('bao-hiem'));

        $this->records->calculatePeriod($card, $period);

        // Mỗi nhóm 10tr × 7% = 700.000 thô ⇒ trần nhóm 150.000.
        $this->assertSame('150000.00', $this->snapshotAmount($card, $period, 'y-te-benh-vien'));
        $this->assertSame('150000.00', $this->snapshotAmount($card, $period, 'bao-hiem'));
        $this->assertSame('300000.00', $period->refresh()->total_cashback);
    }

    #[Test]
    public function ocb_jcb_platinum_switches_to_15pct_and_300k_group_cap_at_30m(): void
    {
        $card = $this->makeCardWithTemplate('ocb-jcb-platinum');
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card, $period, '2026-10-05', '30000000', $this->categoryBySlug('y-te-benh-vien'));

        $this->records->calculatePeriod($card, $period);

        // Đúng 30 triệu ⇒ bậc 2: 15%, trần nhóm 300.000.
        $this->assertSame('15.000', $this->snapshotPercent($card, $period, 'y-te-benh-vien'));
        $this->assertSame('300000.00', $this->snapshotAmount($card, $period, 'y-te-benh-vien'));
        $this->assertSame('300000.00', $period->refresh()->total_cashback);
    }

    #[Test]
    public function ocb_jcb_platinum_does_not_enforce_the_7_transaction_condition_documented_limit(): void
    {
        // GIỚI HẠN ĐÃ BIẾT: chính sách yêu cầu tối thiểu 7 giao dịch hợp lệ/kỳ.
        // Engine KHÔNG có điều kiện theo SỐ GIAO DỊCH (`SpendQualificationService`
        // chỉ hỗ trợ "danh mục đạt mức chi tiêu" và "lĩnh vực khác đạt mức chi tiêu"),
        // nên cổng này KHÔNG được áp. Một giao dịch duy nhất vẫn được hoàn.
        $card = $this->makeCardWithTemplate('ocb-jcb-platinum');
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card, $period, '2026-10-05', '1000000', $this->categoryBySlug('y-te-benh-vien'));

        $this->records->calculatePeriod($card, $period);

        $this->assertSame('70000.00', $this->snapshotAmount($card, $period, 'y-te-benh-vien'));
        $this->assertSame('70000.00', $period->refresh()->total_cashback);
    }

    #[Test]
    public function sacombank_tiki_applies_10pct_tiki_half_pct_other_and_600k_period_cap(): void
    {
        $card = $this->makeCardWithTemplate('sacombank-tiki-platinum');
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card, $period, '2026-10-05', '2000000', $this->categoryBySlug('tiki'));
        $this->addTxn($card, $period, '2026-10-06', '1000000', $this->categoryBySlug('am-thuc-an-uong'));

        $this->records->calculatePeriod($card, $period);

        // Tiki 2tr × 10% = 200.000; ăn uống 1tr × 0,5% = 5.000.
        $this->assertSame('200000.00', $this->snapshotAmount($card, $period, 'tiki'));
        $this->assertSame('5000.00', $this->snapshotAmount($card, $period, 'am-thuc-an-uong'));
        $this->assertSame('205000.00', $period->refresh()->total_cashback);

        $this->addTxn($card, $period, '2026-10-07', '10000000', $this->categoryBySlug('tiki'));
        $this->records->calculatePeriod($card, $period);

        // Tổng thô 1.205.000 ⇒ trần 600.000đ/kỳ.
        $this->assertSame('600000.00', $period->refresh()->total_cashback);
    }

    #[Test]
    public function ocb_igen_pays_nothing_below_5m_and_caps_shopee_tiktok_at_tier_cap(): void
    {
        $card = $this->makeCardWithTemplate('ocb-igen-mastercard-platinum');
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card, $period, '2026-10-05', '4000000', $this->categoryBySlug('shopee'));

        $this->records->calculatePeriod($card, $period);

        $this->assertSame('0.00', $period->refresh()->total_cashback, 'Dưới 5 triệu/kỳ không hoàn.');

        $this->addTxn($card, $period, '2026-10-06', '6000000', $this->categoryBySlug('tiktok'));
        $this->records->calculatePeriod($card, $period);

        // Tổng 10tr ⇒ bậc 2: 7% × 10tr = 700.000 thô ⇒ trần nhóm 350.000.
        $this->assertSame('7.000', $this->snapshotPercent($card, $period, 'shopee'));
        $this->assertSame('350000.00', $period->refresh()->total_cashback);
    }

    #[Test]
    public function shinhan_hi_point_special_rates_require_3m_spend_otherwise_fixed_rate(): void
    {
        $card = $this->makeCardWithTemplate('shinhan-visa-hi-point-bach-kim');
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card, $period, '2026-10-05', '2000000', $this->categoryBySlug('shopee'));

        $this->records->calculatePeriod($card, $period);

        // Dưới 3 triệu ⇒ Điểm Cố Định 0,4%.
        $this->assertSame('0.400', $this->snapshotPercent($card, $period, 'shopee'));
        $this->assertSame('8000.00', $period->refresh()->total_cashback);

        $this->addTxn($card, $period, '2026-10-06', '2000000', $this->categoryBySlug('am-thuc-an-uong'));
        $this->records->calculatePeriod($card, $period);

        // Tổng 4 triệu ⇒ Shopee 5% (100.000) + ẩm thực 2% (40.000).
        $this->assertSame('5.000', $this->snapshotPercent($card, $period, 'shopee'));
        $this->assertSame('100000.00', $this->snapshotAmount($card, $period, 'shopee'));
        $this->assertSame('40000.00', $this->snapshotAmount($card, $period, 'am-thuc-an-uong'));
        $this->assertSame('140000.00', $period->refresh()->total_cashback);
    }

    #[Test]
    public function bvbank_visa_ms_switches_to_5pct_at_15m_and_group_cap_is_shared_by_all_platforms(): void
    {
        $card = $this->makeCardWithTemplate('bvbank-visa-ms');
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card, $period, '2026-10-05', '5000000', $this->categoryBySlug('shopee'));

        $this->records->calculatePeriod($card, $period);

        // 5 triệu ⇒ bậc 2: 2% = 100.000 (đúng trần 100.000).
        $this->assertSame('2.000', $this->snapshotPercent($card, $period, 'shopee'));
        $this->assertSame('100000.00', $period->refresh()->total_cashback);

        $this->addTxn($card, $period, '2026-10-06', '10000000', $this->categoryBySlug('lazada'));
        $this->records->calculatePeriod($card, $period);

        // Tổng 15 triệu ⇒ bậc 3: Shopee 5% × 5tr = 250.000 ⇒ trần 200.000/danh mục.
        $this->assertSame('5.000', $this->snapshotPercent($card, $period, 'shopee'));
        $this->assertSame('200000.00', $this->snapshotAmount($card, $period, 'shopee'));
        // Thể lệ: MỘT trần 200.000 điểm cho cả nhóm Shopee/TikTok Shop/Lazada ⇒ Lazada
        // không còn phần (trước 22/11/2026 mỗi sàn nhận 200.000, tổng 400.000).
        $this->assertSame('0.00', $this->snapshotAmount($card, $period, 'lazada'));
        $this->assertSame('200000.00', $period->refresh()->total_cashback);
    }

    #[Test]
    public function msb_visa_travel_pays_6pct_on_travel_groups_nothing_elsewhere_and_caps_at_600k(): void
    {
        $card = $this->makeCardWithTemplate('msb-visa-travel');
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card, $period, '2026-10-05', '1000000', $this->categoryBySlug('goi-xe-di-chuyen'));
        $this->addTxn($card, $period, '2026-10-06', '2000000', $this->categoryBySlug('khach-san-luu-tru'));
        $this->addTxn($card, $period, '2026-10-07', '3000000', $this->categoryBySlug('am-thuc-an-uong'));

        $this->records->calculatePeriod($card, $period);

        // Gọi xe 6% = 60.000; khách sạn 6% = 120.000; ăn uống trong nước không hoàn.
        $this->assertSame('60000.00', $this->snapshotAmount($card, $period, 'goi-xe-di-chuyen'));
        $this->assertSame('120000.00', $this->snapshotAmount($card, $period, 'khach-san-luu-tru'));
        $this->assertSame('0.00', $this->snapshotAmount($card, $period, 'am-thuc-an-uong'));
        $this->assertSame('180000.00', $period->refresh()->total_cashback);

        $this->addTxn($card, $period, '2026-10-08', '20000000', $this->categoryBySlug('ve-may-bay-du-lich'));
        $this->records->calculatePeriod($card, $period);

        // Thô 180.000 + 1.200.000 ⇒ trần chung 600.000đ/kỳ.
        $this->assertSame('600000.00', $period->refresh()->total_cashback);
    }

    #[Test]
    public function eximbank_cashback_applies_2026_09_rates_zero_fallback_and_500k_cap(): void
    {
        $card = $this->makeCardWithTemplate('eximbank-visa-platinum-cashback');
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card, $period, '2026-10-04', '1000000', $this->categoryBySlug('goi-xe-di-chuyen'));
        $this->addTxn($card, $period, '2026-10-05', '1000000', $this->categoryBySlug('y-te-benh-vien'));
        $this->addTxn($card, $period, '2026-10-06', '1000000', $this->categoryBySlug('am-thuc-an-uong'));
        $this->addTxn($card, $period, '2026-10-07', '1000000', $this->categoryBySlug('bao-hiem'));
        $this->addTxn($card, $period, '2026-10-08', '1000000', $this->categoryBySlug('xang-dau'));

        $this->records->calculatePeriod($card, $period);

        // Thể lệ 01/09/2026: taxi 10%, bệnh viện 5%, nhà hàng 3%, bảo hiểm 2%, khác 0%.
        $this->assertSame('100000.00', $this->snapshotAmount($card, $period, 'goi-xe-di-chuyen'));
        $this->assertSame('50000.00', $this->snapshotAmount($card, $period, 'y-te-benh-vien'));
        $this->assertSame('30000.00', $this->snapshotAmount($card, $period, 'am-thuc-an-uong'));
        $this->assertSame('20000.00', $this->snapshotAmount($card, $period, 'bao-hiem'));
        $this->assertSame('0.00', $this->snapshotAmount($card, $period, 'xang-dau'));
        $this->assertSame('200000.00', $period->refresh()->total_cashback);

        $this->addTxn($card, $period, '2026-10-09', '20000000', $this->categoryBySlug('giao-duc-hoc-phi'));
        $this->records->calculatePeriod($card, $period);

        // Thô 200.000 + 600.000 ⇒ trần 500.000đ/tháng.
        $this->assertSame('500000.00', $period->refresh()->total_cashback);
    }

    #[Test]
    public function seabank_flexcard_pays_nothing_below_5m_and_default_online_rates_above(): void
    {
        // Dưới 5 triệu/kỳ ⇒ không hoàn, kể cả TikTok.
        $below = $this->makeCardWithTemplate('seabank-visa-flexcard');
        $periodBelow = $this->periods->resolvePeriodForDate($below, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($below, $periodBelow, '2026-10-05', '4000000', $this->categoryBySlug('tiktok'));
        $this->records->calculatePeriod($below, $periodBelow);
        $this->assertSame('0.00', $periodBelow->refresh()->total_cashback, 'Dưới 5 triệu không hoàn.');

        // Đủ 5 triệu: TikTok 10%, Shopee (combo online) 1%, siêu thị (chưa chọn) 0%.
        $card = $this->makeCardWithTemplate('seabank-visa-flexcard');
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card, $period, '2026-10-05', '1000000', $this->categoryBySlug('tiktok'));
        $this->addTxn($card, $period, '2026-10-06', '2000000', $this->categoryBySlug('shopee'));
        $this->addTxn($card, $period, '2026-10-07', '2000000', $this->categoryBySlug('sieu-thi-tien-loi'));

        $this->records->calculatePeriod($card, $period);

        $this->assertSame('10.000', $this->snapshotPercent($card, $period, 'tiktok'));
        $this->assertSame('100000.00', $this->snapshotAmount($card, $period, 'tiktok'));
        $this->assertSame('1.000', $this->snapshotPercent($card, $period, 'shopee'));
        $this->assertSame('20000.00', $this->snapshotAmount($card, $period, 'shopee'));
        $this->assertSame('0.00', $this->snapshotAmount($card, $period, 'sieu-thi-tien-loi'));
        $this->assertSame('120000.00', $period->refresh()->total_cashback);
    }

    #[Test]
    public function ocb_liobank_pays_the_two_default_groups_and_caps_500k_per_month(): void
    {
        // Mặc định Nhà hàng + Siêu thị 1%; Rạp phim (chưa chọn) và chi tiêu khác 0%.
        $card = $this->makeCardWithTemplate('ocb-liobank');
        $template = $this->seededTemplate('ocb-liobank');
        $this->assertSame(2, $template->choice_config['max']);
        $this->assertSame(['an-uong', 'sieu-thi', 'taxi', 'rap-phim'], array_column($template->choice_config['options'], 'key'));

        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card, $period, '2026-10-05', '2000000', $this->categoryBySlug('am-thuc-an-uong'));
        $this->addTxn($card, $period, '2026-10-06', '3000000', $this->categoryBySlug('sieu-thi-tien-loi'));
        $this->addTxn($card, $period, '2026-10-07', '1000000', $this->categoryBySlug('rap-chieu-phim'));
        $this->addTxn($card, $period, '2026-10-08', '1000000', $this->categoryBySlug('thoi-trang'));
        $this->records->calculatePeriod($card, $period);

        $this->assertSame('20000.00', $this->snapshotAmount($card, $period, 'am-thuc-an-uong'));
        $this->assertSame('30000.00', $this->snapshotAmount($card, $period, 'sieu-thi-tien-loi'));
        $this->assertSame('0.00', $this->snapshotAmount($card, $period, 'rap-chieu-phim'));
        $this->assertSame('50000.00', $period->refresh()->total_cashback);

        // Trần chung 500.000đ: thêm 60 triệu siêu thị ⇒ thô 650.000 ⇒ 500.000.
        $this->addTxn($card, $period, '2026-10-09', '60000000', $this->categoryBySlug('sieu-thi-tien-loi'));
        $this->records->calculatePeriod($card, $period);
        $this->assertSame('500000.00', $period->refresh()->total_cashback);
    }

    #[Test]
    public function seabank_flexcard_cap_rises_with_period_spend(): void
    {
        // 9 triệu TikTok ⇒ thô 900.000, bậc 5–10 triệu ⇒ trần 300.000đ.
        $card = $this->makeCardWithTemplate('seabank-visa-flexcard');
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card, $period, '2026-10-05', '9000000', $this->categoryBySlug('tiktok'));
        $this->records->calculatePeriod($card, $period);
        $this->assertSame('300000.00', $period->refresh()->total_cashback);

        // Tổng 20 triệu ⇒ bậc 10–50 triệu ⇒ trần 600.000đ.
        $this->addTxn($card, $period, '2026-10-06', '11000000', $this->categoryBySlug('sieu-thi-tien-loi'));
        $this->records->calculatePeriod($card, $period);
        $this->assertSame('600000.00', $period->refresh()->total_cashback);

        // Tổng 60 triệu ⇒ bậc trên 50 triệu ⇒ trần 1.000.000đ (thô 900.000 + 0 + 400.000).
        $this->addTxn($card, $period, '2026-10-07', '40000000', $this->categoryBySlug('lazada'));
        $this->records->calculatePeriod($card, $period);
        $this->assertSame('1000000.00', $period->refresh()->total_cashback);
    }

    #[Test]
    public function lpbank_tinh_hoa_pays_10_percent_dining_and_lodging_from_8m_with_800k_cap(): void
    {
        // Dưới 8 triệu/kỳ ⇒ không hoàn, kể cả ẩm thực.
        $below = $this->makeCardWithTemplate('lpbank-ultimate-jcb-tinh-hoa');
        $periodBelow = $this->periods->resolvePeriodForDate($below, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($below, $periodBelow, '2026-10-05', '7000000', $this->categoryBySlug('am-thuc-an-uong'));
        $this->records->calculatePeriod($below, $periodBelow);
        $this->assertSame('0.00', $periodBelow->refresh()->total_cashback, 'Dưới 8 triệu không hoàn.');

        // Đủ 8 triệu: ẩm thực 10%, khách sạn 10%, xăng (ngoài gói) 0%.
        $card = $this->makeCardWithTemplate('lpbank-ultimate-jcb-tinh-hoa');
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card, $period, '2026-10-05', '2000000', $this->categoryBySlug('am-thuc-an-uong'));
        $this->addTxn($card, $period, '2026-10-06', '3000000', $this->categoryBySlug('khach-san-luu-tru'));
        $this->addTxn($card, $period, '2026-10-07', '3000000', $this->categoryBySlug('xang-dau'));
        $this->records->calculatePeriod($card, $period);

        $this->assertSame('10.000', $this->snapshotPercent($card, $period, 'am-thuc-an-uong'));
        $this->assertSame('200000.00', $this->snapshotAmount($card, $period, 'am-thuc-an-uong'));
        $this->assertSame('300000.00', $this->snapshotAmount($card, $period, 'khach-san-luu-tru'));
        $this->assertSame('0.00', $this->snapshotAmount($card, $period, 'xang-dau'));
        $this->assertSame('500000.00', $period->refresh()->total_cashback);

        // Thô 500.000 + 600.000 ⇒ trần chung 800.000đ/kỳ.
        $this->addTxn($card, $period, '2026-10-08', '6000000', $this->categoryBySlug('khach-san-luu-tru'));
        $this->records->calculatePeriod($card, $period);
        $this->assertSame('800000.00', $period->refresh()->total_cashback);
    }

    #[Test]
    public function vib_cash_back_rate_steps_up_with_spend_and_shares_the_tier_cap(): void
    {
        $card = $this->makeCardWithTemplate('vib-cash-back');
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));

        // Tổng 20 triệu: ẩm thực 5%, còn lại 0,1%.
        $this->addTxn($card, $period, '2026-10-05', '10000000', $this->categoryBySlug('am-thuc-an-uong'));
        $this->addTxn($card, $period, '2026-10-06', '10000000', $this->categoryBySlug('xang-dau'));
        $this->records->calculatePeriod($card, $period);
        $this->assertSame('5.000', $this->snapshotPercent($card, $period, 'am-thuc-an-uong'));
        $this->assertSame('510000.00', $period->refresh()->total_cashback);

        // Tổng 60 triệu ⇒ bậc 8%: 800.000 + 0,1% × 50 triệu = 850.000 (trần 1.000.000).
        $this->addTxn($card, $period, '2026-10-07', '40000000', $this->categoryBySlug('sieu-thi-tien-loi'));
        $this->records->calculatePeriod($card, $period);
        $this->assertSame('8.000', $this->snapshotPercent($card, $period, 'am-thuc-an-uong'));
        $this->assertSame('850000.00', $period->refresh()->total_cashback);
    }

    #[Test]
    public function vib_family_link_caps_the_registered_group_at_500k(): void
    {
        $card = $this->makeCardWithTemplate('vib-family-link');
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));

        $this->addTxn($card, $period, '2026-10-05', '8000000', $this->categoryBySlug('giao-duc-hoc-phi'));
        $this->addTxn($card, $period, '2026-10-06', '2000000', $this->categoryBySlug('y-te-benh-vien'));
        $this->records->calculatePeriod($card, $period);
        $this->assertSame('400000.00', $this->snapshotAmount($card, $period, 'giao-duc-hoc-phi'));
        $this->assertSame('2000.00', $this->snapshotAmount($card, $period, 'y-te-benh-vien'), 'Nhóm chưa đăng ký chỉ 0,1%.');
        $this->assertSame('402000.00', $period->refresh()->total_cashback);

        // Giáo dục 12 triệu × 5% = 600.000 ⇒ trần nhóm 500.000.
        $this->addTxn($card, $period, '2026-10-07', '4000000', $this->categoryBySlug('giao-duc-hoc-phi'));
        $this->records->calculatePeriod($card, $period);
        $this->assertSame('502000.00', $period->refresh()->total_cashback);
    }

    #[Test]
    public function seabank_platinum_pays_3_percent_on_foreign_pos_with_3m_cap_and_03_elsewhere(): void
    {
        $card = $this->makeCardWithTemplate('seabank-visa-platinum');
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));

        $this->addTxn($card, $period, '2026-10-05', '10000000', $this->categoryBySlug('chi-tieu-nuoc-ngoai-offline'));
        $this->addTxn($card, $period, '2026-10-06', '10000000', $this->categoryBySlug('chi-tieu-nuoc-ngoai'));
        $this->records->calculatePeriod($card, $period);
        $this->assertSame('300000.00', $this->snapshotAmount($card, $period, 'chi-tieu-nuoc-ngoai-offline'));
        $this->assertSame('30000.00', $this->snapshotAmount($card, $period, 'chi-tieu-nuoc-ngoai'), 'Ngoại tệ online chỉ 0,3%.');
        $this->assertSame('330000.00', $period->refresh()->total_cashback);

        // POS ngoại tệ 110 triệu × 3% = 3.300.000 ⇒ trần 3.000.000; 0,3% không giới hạn.
        $this->addTxn($card, $period, '2026-10-07', '100000000', $this->categoryBySlug('chi-tieu-nuoc-ngoai-offline'));
        $this->records->calculatePeriod($card, $period);
        $this->assertSame('3030000.00', $period->refresh()->total_cashback);
    }

    #[Test]
    public function seabank_signature_needs_2m_and_caps_each_field_at_300k(): void
    {
        $below = $this->makeCardWithTemplate('seabank-visa-signature');
        $periodBelow = $this->periods->resolvePeriodForDate($below, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($below, $periodBelow, '2026-10-05', '1500000', $this->categoryBySlug('y-te-benh-vien'));
        $this->records->calculatePeriod($below, $periodBelow);
        $this->assertSame('0.00', $periodBelow->refresh()->total_cashback, 'Dưới 2 triệu không hoàn.');

        $card = $this->makeCardWithTemplate('seabank-visa-signature');
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));
        $this->addTxn($card, $period, '2026-10-05', '2000000', $this->categoryBySlug('y-te-benh-vien'));
        $this->addTxn($card, $period, '2026-10-06', '5000000', $this->categoryBySlug('khach-san-luu-tru'));
        $this->addTxn($card, $period, '2026-10-07', '4000000', $this->categoryBySlug('am-thuc-an-uong'));
        $this->addTxn($card, $period, '2026-10-08', '1000000', $this->categoryBySlug('xang-dau'));
        $this->records->calculatePeriod($card, $period);
        $this->assertSame('200000.00', $this->snapshotAmount($card, $period, 'y-te-benh-vien'));
        $this->assertSame('150000.00', $this->snapshotAmount($card, $period, 'khach-san-luu-tru'));
        $this->assertSame('20000.00', $this->snapshotAmount($card, $period, 'am-thuc-an-uong'));
        $this->assertSame('0.00', $this->snapshotAmount($card, $period, 'xang-dau'));
        $this->assertSame('370000.00', $period->refresh()->total_cashback);

        // Y tế 5 triệu × 10% = 500.000 ⇒ trần lĩnh vực 300.000.
        $this->addTxn($card, $period, '2026-10-09', '3000000', $this->categoryBySlug('y-te-benh-vien'));
        $this->records->calculatePeriod($card, $period);
        $this->assertSame('470000.00', $period->refresh()->total_cashback);
    }

    #[Test]
    public function seabank_sealady_pays_insurance_5x_foreign_04_and_caps_1m(): void
    {
        $card = $this->makeCardWithTemplate('seabank-sealady-cashback');
        $period = $this->periods->resolvePeriodForDate($card, CarbonImmutable::parse('2026-10-10'));

        $this->addTxn($card, $period, '2026-10-05', '10000000', $this->categoryBySlug('bao-hiem'));
        $this->addTxn($card, $period, '2026-10-06', '10000000', $this->categoryBySlug('chi-tieu-nuoc-ngoai-offline'));
        $this->addTxn($card, $period, '2026-10-07', '10000000', $this->categoryBySlug('xang-dau'));
        $this->records->calculatePeriod($card, $period);
        $this->assertSame('100000.00', $this->snapshotAmount($card, $period, 'bao-hiem'));
        $this->assertSame('40000.00', $this->snapshotAmount($card, $period, 'chi-tieu-nuoc-ngoai-offline'));
        $this->assertSame('20000.00', $this->snapshotAmount($card, $period, 'xang-dau'));
        $this->assertSame('160000.00', $period->refresh()->total_cashback);

        $this->addTxn($card, $period, '2026-10-08', '100000000', $this->categoryBySlug('bao-hiem'));
        $this->records->calculatePeriod($card, $period);
        $this->assertSame('1000000.00', $period->refresh()->total_cashback);
    }

    // =====================================================================
    // Helpers
    // =====================================================================

    private function bankBySlug(string $slug): Bank
    {
        $bank = Bank::query()->where('slug', $slug)->first();

        $this->assertNotNull($bank, "Seeder phải tạo ngân hàng {$slug}.");

        return $bank;
    }

    private function seededTemplate(string $slug): PolicyTemplate
    {
        $template = PolicyTemplate::query()->system()->where('slug', $slug)->first();

        $this->assertNotNull($template, "Seeder phải tạo template {$slug}.");

        return $template;
    }

    private function categoryBySlug(string $slug): Category
    {
        $category = Category::query()
            ->where('scope', Category::SCOPE_SYSTEM)
            ->where('slug', $slug)
            ->first();

        $this->assertNotNull($category, 'Danh mục hệ thống "'.$slug.'" phải tồn tại sau khi seed.');

        return $category;
    }

    private function comboBySlug(string $slug): CategoryCombo
    {
        $combo = CategoryCombo::query()
            ->where('scope', CategoryCombo::SCOPE_SYSTEM)
            ->where('slug', $slug)
            ->first();

        $this->assertNotNull($combo, 'Combo hệ thống "'.$slug.'" phải tồn tại sau khi seed.');

        return $combo;
    }

    private function makeCardWithTemplate(string $slug): UserCard
    {
        $this->creditCardSeeder->run();

        $plan = self::PLANS[$slug];

        $card = $this->makeUserCard($this->user->id, [
            'bank_id' => $this->bankBySlug($plan['bank'])->id,
            'name' => $plan['name'],
        ]);

        $version = $this->cloner->attachTemplateToCard(
            $card,
            $this->seededTemplate($slug),
            CarbonImmutable::parse('2026-10-01'),
        );

        $this->assertNotNull($version);

        return $card;
    }

    private function addTxn(UserCard $card, $period, string $date, string $amount, Category $category): Transaction
    {
        return Transaction::create([
            'user_card_id' => $card->id,
            'statement_period_id' => $period->id,
            'category_id' => $category->id,
            'transaction_date' => $date,
            'amount' => $amount,
            'source' => Transaction::SOURCE_MANUAL,
        ]);
    }

    private function snapshotPercent(UserCard $card, StatementPeriod $period, string $categorySlug): string
    {
        return (string) Transaction::query()
            ->where('user_card_id', $card->id)
            ->where('statement_period_id', $period->id)
            ->where('category_id', $this->categoryBySlug($categorySlug)->id)
            ->firstOrFail()
            ->cashback_percent_snapshot;
    }

    private function snapshotAmount(UserCard $card, StatementPeriod $period, string $categorySlug): string
    {
        return (string) Transaction::query()
            ->where('user_card_id', $card->id)
            ->where('statement_period_id', $period->id)
            ->where('category_id', $this->categoryBySlug($categorySlug)->id)
            ->firstOrFail()
            ->cashback_amount_snapshot;
    }
}
