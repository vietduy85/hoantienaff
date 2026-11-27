<?php

namespace Database\Seeders;

use App\Models\CreditCard\Bank;
use App\Models\CreditCard\Category;
use App\Models\CreditCard\CategoryCombo;
use App\Models\CreditCard\CategoryComboItem;
use App\Models\CreditCard\Policy;
use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\PolicyTier;
use App\Models\CreditCard\PolicyTierCategory;
use App\Services\CreditCard\CategoryRuleService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * CreditCardSeeder — dữ liệu khởi tạo cho module Thẻ tín dụng.
 *
 * Chạy trên connection `creditcard` (database `hoantien_creditcard`):
 *   php artisan credit-card:migrate --seed
 *
 * ---------------------------------------------------------------------------
 * IDEMPOTENT
 * ---------------------------------------------------------------------------
 * Chạy lại nhiều lần vẫn cho cùng kết quả, không nhân bản dữ liệu. Bank dùng
 * `updateOrCreate` theo khoá tự nhiên (`slug`). Riêng danh mục hệ thống CHỈ tạo
 * khi còn thiếu và KHÔNG đè lên `name`/`description`/`sort_order`/`is_active`/
 * `is_default` mà admin đã chỉnh qua module "Quản lý danh mục hệ thống" — admin
 * là chủ thật sự của master data, seeder chỉ đảm bảo 19 danh mục gốc có mặt.
 *
 * ---------------------------------------------------------------------------
 * KHÔNG BAO GIỜ ĐỤNG DB CHÍNH
 * ---------------------------------------------------------------------------
 * Seeder này KHÔNG tạo `User` nào. `user_id` trong module là logical reference
 * sang `hoantienaff.users`, không có FK vật lý, nên seeder hoàn toàn không cần
 * (và không được) ghi vào database chính.
 *
 * ---------------------------------------------------------------------------
 * MINH HOẠ ĐÚNG CÁC BUSINESS RULE
 * ---------------------------------------------------------------------------
 * Template mẫu cố tình cấu hình:
 *   - 2 bậc chi tiêu RETROACTIVE (không có `tier_application_mode`)
 *   - category có nhiều mức theo khoảng chi tiêu
 *   - `min_total_spend` nằm ở POLICY, không nằm ở category
 *   - đủ 3 loại cap
 */
class CreditCardSeeder extends Seeder
{
    private const CONNECTION = 'creditcard';

    /**
     * Khi khác null, `seedResearchedTemplates()` chỉ xử lý các plan có slug trong
     * danh sách này (null = xử lý tất cả, hành vi mặc định của `run()`).
     *
     * @var list<string>|null
     */
    public ?array $onlySlugs = null;

    /**
     * 43 bank CANONICAL từ danh sách 44 DÒNG NGHIỆP VỤ của owner.
     *
     * VÌ SAO 43 MÀ KHÔNG PHẢI 44
     * --------------------------
     * Danh sách có 44 dòng, nhưng #23 "Sài Gòn (SCB)" và #33 "Sacombank (STB)"
     * là CÙNG MỘT pháp nhân: Ngân hàng TMCP Sài Gòn — Sacombank. `STB` là mã
     * chính thức hiện hành, `SCB` là mã viết tắt cũ/sai. Seed theo từng dòng sẽ
     * tạo HAI bản ghi cho một ngân hàng.
     *
     * → Vì vậy: 1 bản ghi canonical `slug = stb`, giữ `aliases = ['scb']`.
     *   `Bank::resolveByCode('scb')` vẫn trả về đúng Sacombank, nên dữ liệu cũ
     *   không hỏng mà database KHÔNG có bank trùng.
     *
     * LƯU Ý CHƯA GỘP (cần owner xác nhận): #5 "Việt Nam Thịnh Vượng (VPB)" và
     * #19 "Ngân hàng TMCP Thịnh vượng và Phát triển (PGB)". Tên pháp lý thứ hai
     * CHÍNH LÀ tên pháp lý của VPBank, nên về mặt kỹ thuật cũng là cùng entity —
     * nhưng owner liệt kê chúng thành hai dòng và không yêu cầu gộp, nên hiện
     * vẫn giữ 2 bản ghi riêng. Sẽ gộp thành alias nếu owner xác nhận.
     *
     * `slug` = mã canonical lowercase (UNIQUE). `name` giữ nguyên văn bản hiển
     * thị đã duyệt. `aliases` = các mã legacy được chấp nhận khi import.
     *
     * @var list<array{slug:string, name:string, short_name:string, aliases?:list<string>}>
     */
    private const BANKS = [
        ['slug' => 'vba', 'name' => 'Nông nghiệp và Phát triển nông thôn', 'short_name' => 'VBA'],
        ['slug' => 'vcb', 'name' => 'Ngoại thương Việt Nam', 'short_name' => 'VCB'],
        ['slug' => 'bidv', 'name' => 'Đầu tư và phát triển', 'short_name' => 'BIDV'],
        ['slug' => 'vietinbank', 'name' => 'Công Thương Việt Nam', 'short_name' => 'VIETINBANK'],
        ['slug' => 'vpb', 'name' => 'Việt Nam Thịnh Vượng', 'short_name' => 'VPB'],
        ['slug' => 'vib', 'name' => 'Quốc tế', 'short_name' => 'VIB'],
        ['slug' => 'eib', 'name' => 'Xuất nhập khẩu', 'short_name' => 'EIB'],
        ['slug' => 'shb', 'name' => 'Sài Gòn Hà Nội', 'short_name' => 'SHB'],
        ['slug' => 'tpb', 'name' => 'Tiên Phong', 'short_name' => 'TPB'],
        ['slug' => 'tcb', 'name' => 'Kỹ Thương', 'short_name' => 'TCB'],
        ['slug' => 'msb', 'name' => 'Hàng hải', 'short_name' => 'MSB'],
        ['slug' => 'lpb', 'name' => 'Ngân hàng Thương mại Cổ phần Lộc Phát Việt Nam', 'short_name' => 'LPB'],
        ['slug' => 'dab', 'name' => 'Đông Á', 'short_name' => 'DAB'],
        ['slug' => 'nasb', 'name' => 'Bắc Á', 'short_name' => 'NASB'],
        ['slug' => 'sgb', 'name' => 'Sài Gòn Công thương', 'short_name' => 'SGB'],
        ['slug' => 'vietbank', 'name' => 'Việt Nam Thương tín', 'short_name' => 'VIETBANK'],
        ['slug' => 'vccb', 'name' => 'BVBank – Ngân hàng TMCP Bản Việt', 'short_name' => 'VCCB'],
        ['slug' => 'klb', 'name' => 'Kiên Long', 'short_name' => 'KLB'],
        ['slug' => 'pgb', 'name' => 'Ngân hàng TMCP Thịnh vượng và Phát triển', 'short_name' => 'PGB'],
        ['slug' => 'pvc', 'name' => 'Đại chúng Việt Nam', 'short_name' => 'PVC'],
        ['slug' => 'acb', 'name' => 'Á Châu', 'short_name' => 'ACB'],
        ['slug' => 'namabank', 'name' => 'Nam Á', 'short_name' => 'NAMABANK'],
        // #23 "Sài Gòn (SCB)" của owner: KHÔNG seed dòng này, đã gộp vào `stb`.
        ['slug' => 'seab', 'name' => 'Đông Nam Á', 'short_name' => 'SEAB'],
        ['slug' => 'ocb', 'name' => 'Phương Đông', 'short_name' => 'OCB'],
        ['slug' => 'vab', 'name' => 'Việt Á', 'short_name' => 'VAB'],
        ['slug' => 'ncb', 'name' => 'Quốc Dân', 'short_name' => 'NCB'],
        ['slug' => 'vid', 'name' => 'Liên doanh VID Public Bank', 'short_name' => 'VID'],
        ['slug' => 'bvb', 'name' => 'Bảo Việt', 'short_name' => 'BVB'],
        ['slug' => 'mbv', 'name' => 'Ngân hàng TNHH MTV Việt Nam Hiện Đại', 'short_name' => 'MBV'],
        ['slug' => 'hdb', 'name' => 'Phát triển nhà TP HCM', 'short_name' => 'HDB'],
        ['slug' => 'gpb', 'name' => 'Dầu khí toàn cầu', 'short_name' => 'GPB'],
        ['slug' => 'stb', 'name' => 'Sacombank', 'short_name' => 'STB', 'aliases' => ['scb']],
        ['slug' => 'abbank', 'name' => 'An Bình', 'short_name' => 'ABBANK'],
        ['slug' => 'hlb', 'name' => 'TNHH MTV Hong Leong VN', 'short_name' => 'HLB'],
        ['slug' => 'shbvn', 'name' => 'MTV Shinhan Việt Nam', 'short_name' => 'SHBVN'],
        ['slug' => 'vrb', 'name' => 'Liên Doanh Việt Nga', 'short_name' => 'VRB'],
        ['slug' => 'cbb', 'name' => 'Xây dựng Việt Nam', 'short_name' => 'CBB'],
        ['slug' => 'uob', 'name' => 'United Overseas Bank Việt Nam', 'short_name' => 'UOB'],
        ['slug' => 'woori', 'name' => 'Woori Việt Nam', 'short_name' => 'Woori'],
        ['slug' => 'ivb', 'name' => 'IndoVina', 'short_name' => 'IVB'],
        ['slug' => 'cakevpb', 'name' => 'Việt Nam Thịnh Vượng CAKE BANK', 'short_name' => 'CAKEVPB'],
        ['slug' => 'ubankvpb', 'name' => 'Việt Nam Thịnh Vượng UBANK', 'short_name' => 'UBANKVPB'],
        ['slug' => 'mb', 'name' => 'Quân đội', 'short_name' => 'MB'],
        // Bổ sung cho chương trình thẻ tín dụng HSBC Cash Back (thẻ do HSBC
        // Việt Nam – ngân hàng 100% vốn nước ngoài – phát hành; chưa có
        // trong danh sách 43 bank gốc).
        ['slug' => 'hsbc', 'name' => 'Ngân hàng TNHH MTV HSBC Việt Nam', 'short_name' => 'HSBC'],
    ];

    /**
     * Mã legacy mà danh sách 44 dòng dùng, nhưng KHÔNG phải bank riêng.
     *
     * Dùng để (a) tự kiểm canonical identity trong seeder và (b) chứng minh mọi
     * dòng nghiệp vụ của owner đều được đại diện bởi đúng một bản ghi bank.
     *
     * @var array<string, string> mã legacy => slug canonical
     */
    private const LEGACY_CODES = [
        'scb' => 'stb',
    ];

    /**
     * 19 danh mục CHI TIÊU hệ thống. KHÔNG có cashback ở đây.
     *
     * Cố ý KHÔNG gộp Shopee/Tiki/Lazada/Tiktok vào một mục, đồng thời vẫn giữ mục
     * "Sàn thương mại điện tử" cho giao dịch không thuộc sàn nào cụ thể — nhờ vậy
     * policy có thể đặt tỷ lệ khác nhau cho từng sàn.
     *
     * @var list<array{slug:string, name:string, description:string, sort_order:int, is_default:bool}>
     */
    private const CATEGORIES = [
        ['slug' => 'am-thuc-an-uong', 'name' => 'Ẩm thực & Ăn uống', 'description' => 'Nhà hàng, quán ăn, cà phê, giao đồ ăn.', 'sort_order' => 10, 'is_default' => true],
        ['slug' => 'sieu-thi-tien-loi', 'name' => 'Siêu thị & Cửa hàng tiện lợi', 'description' => 'Siêu thị, cửa hàng thực phẩm, cửa hàng tiện lợi.', 'sort_order' => 20, 'is_default' => true],
        // Tách khỏi Siêu thị (20/11/2026): MCC 5300/5309/5310/5311/5331 — VIB tính vào "Mua sắm",
        // các ngân hàng khác không coi là siêu thị (siêu thị = 5411).
        ['slug' => 'bach-hoa-tong-hop', 'name' => 'Bách hoá tổng hợp', 'description' => 'Cửa hàng bách hoá, bán lẻ tổng hợp, cửa hàng giảm giá, miễn thuế (MCC 5300, 5309, 5310, 5311, 5331).', 'sort_order' => 25, 'is_default' => false],
        ['slug' => 'mua-sam-truc-tuyen', 'name' => 'Mua sắm trực tuyến', 'description' => 'Mua sắm online chung, website bán hàng.', 'sort_order' => 30, 'is_default' => false],
        ['slug' => 'xang-dau', 'name' => 'Xăng dầu', 'description' => 'Trạm xăng, dầu, bảo dưỡng xe.', 'sort_order' => 40, 'is_default' => false],
        ['slug' => 'goi-xe-di-chuyen', 'name' => 'Ứng dụng gọi xe & Di chuyển', 'description' => 'Grab, taxi, xe ôm công nghệ, phí gửi xe, tàu điện.', 'sort_order' => 50, 'is_default' => false],
        ['slug' => 've-may-bay-du-lich', 'name' => 'Vé máy bay & Du lịch', 'description' => 'Vé máy bay, tour, du lịch.', 'sort_order' => 60, 'is_default' => false],
        // 22/11/2026: Cake Freedom tách "Hàng không" (4511, tự chọn) khỏi nhóm cố định Đại lý du lịch (4722).
        ['slug' => 'hang-khong', 'name' => 'Hàng không', 'description' => 'Vé máy bay mua trực tiếp của hãng hàng không (MCC 4511). Dùng cho thẻ tách riêng nhóm hàng không (Cake Freedom).', 'sort_order' => 61, 'is_default' => false],
        ['slug' => 'khach-san-luu-tru', 'name' => 'Khách sạn & Lưu trú', 'description' => 'Khách sạn, homestay, nhà nghỉ.', 'sort_order' => 70, 'is_default' => false],
        ['slug' => 'bao-hiem', 'name' => 'Bảo hiểm', 'description' => 'Bảo hiểm nhân thọ, sức khoẻ, xe cộ, du lịch.', 'sort_order' => 80, 'is_default' => false],
        ['slug' => 'y-te-benh-vien', 'name' => 'Y tế & Bệnh viện', 'description' => 'Bệnh viện, phòng khám, nhà thuốc.', 'sort_order' => 90, 'is_default' => false],
        ['slug' => 'giao-duc-hoc-phi', 'name' => 'Giáo dục & Học phí', 'description' => 'Học phí, khóa học, sách vở.', 'sort_order' => 100, 'is_default' => false],
        ['slug' => 'hoa-don-dien-nuoc-internet', 'name' => 'Hóa đơn điện, nước, internet', 'description' => 'Tiền điện, nước, internet, viễn thông.', 'sort_order' => 110, 'is_default' => false],
        // Slug cũ giữ nguyên (đã có dữ liệu): người dùng nhập "chi tiêu nước ngoài" phần lớn là mua online.
        ['slug' => 'chi-tieu-nuoc-ngoai', 'name' => 'Chi tiêu nước ngoài Online', 'description' => 'Mua hàng, dịch vụ trực tuyến bằng ngoại tệ hoặc với đơn vị nước ngoài.', 'sort_order' => 120, 'is_default' => false],
        ['slug' => 'chi-tieu-nuoc-ngoai-offline', 'name' => 'Chi tiêu nước ngoài Offline', 'description' => 'Quẹt/chạm thẻ trực tiếp tại máy POS ở nước ngoài.', 'sort_order' => 121, 'is_default' => false],
        ['slug' => 'ung-dung-so-dich-vu-giai-tri', 'name' => 'Ứng dụng số & Dịch vụ giải trí trực tuyến', 'description' => 'Ứng dụng số, streaming, nhạc, xem phim.', 'sort_order' => 130, 'is_default' => false],
        // 22/11/2026: MSB Online hoàn riêng vé xem phim (CGV, BHD, Lotte, Beta — MCC 7832).
        ['slug' => 'rap-chieu-phim', 'name' => 'Rạp chiếu phim', 'description' => 'Mua vé xem phim tại rạp hoặc online (CGV, BHD, Galaxy, Lotte, Beta, Cinestar — MCC 7832).', 'sort_order' => 131, 'is_default' => false],
        ['slug' => 'thoi-trang', 'name' => 'Thời trang', 'description' => 'Quần áo, giày dép, phụ kiện.', 'sort_order' => 140, 'is_default' => false],
        ['slug' => 'shopee', 'name' => 'Shopee', 'description' => 'Giao dịch tại sàn Shopee.', 'sort_order' => 150, 'is_default' => false],
        ['slug' => 'tiki', 'name' => 'Tiki', 'description' => 'Giao dịch tại sàn Tiki.', 'sort_order' => 160, 'is_default' => false],
        ['slug' => 'lazada', 'name' => 'Lazada', 'description' => 'Giao dịch tại sàn Lazada.', 'sort_order' => 170, 'is_default' => false],
        ['slug' => 'tiktok', 'name' => 'Tiktok', 'description' => 'Giao dịch tại sàn TikTok Shop.', 'sort_order' => 180, 'is_default' => false],
        ['slug' => 'san-thuong-mai-dien-tu', 'name' => 'Sàn thương mại điện tử', 'description' => 'Giao dịch trên sàn TMĐT không xác định sàn cụ thể.', 'sort_order' => 190, 'is_default' => false],
    ];

    public function run(): void
    {
        DB::connection(self::CONNECTION)->transaction(function (): void {
            // KHÔNG seed `credit_card_products` nữa (Phase 1B): luồng chính là
            // Bank + tên thẻ gợi nhớ. Bảng vẫn còn nguyên trong DB, chỉ không
            // được đẩy dữ liệu vào nữa — xem migration 000011.
            $banks = $this->seedBanks();
            $categories = $this->seedCategories();
            $this->seedBuiltinTemplate($categories);
            $this->seedShinhanSupremeTemplate($categories);
            $combos = $this->seedVibCombos($categories);
            $this->seedVibMaxCardVisaTemplates($banks, $categories, $combos);
            $oneCardCombos = $this->seedVibOneCardCombos($categories);
            $this->seedVibOneCardTemplates($banks, $categories, $oneCardCombos);
            $researchedCombos = $this->seedResearchedCombos($categories) + $combos;
            $this->seedResearchedTemplates($banks, $categories, $researchedCombos);
        });
    }

    /**
     * @return array<string, Bank>
     */
    private function seedBanks(): array
    {
        $this->assertNoDuplicateCanonicalIdentity();

        $banks = [];

        foreach (self::BANKS as $row) {
            $banks[$row['slug']] = Bank::updateOrCreate(
                ['slug' => $row['slug']],
                [
                    'name' => $row['name'],
                    'short_name' => $row['short_name'],
                    'is_active' => true,
                    'aliases' => $row['aliases'] ?? [],
                ]
            );
        }

        $this->deactivateNonCanonicalBanks(array_keys($banks));

        return $banks;
    }

    /**
     * Chặn lỗi "hai bank cùng một pháp nhân" NGAY TRƯỚC khi ghi DB.
     *
     * Bắt buộc phải fail loudly: nếu sau này owner thêm lại dòng `scb`, seeder
     * phải báo lỗi chứ không âm thầm tạo bank trùng.
     */
    private function assertNoDuplicateCanonicalIdentity(): void
    {
        $seen = [
            'slug' => [],
            'short_name' => [],
            'alias' => [],
        ];

        foreach (self::BANKS as $row) {
            $slug = strtolower($row['slug']);
            $short = strtolower($row['short_name']);

            foreach (['slug' => $slug, 'short_name' => $short] as $field => $value) {
                if (isset($seen[$field][$value])) {
                    throw new RuntimeException(sprintf(
                        'Bank master trùng %s "%s": "%s" và "%s". Một pháp nhân chỉ được có MỘT bản ghi canonical.',
                        $field,
                        $value,
                        $seen[$field][$value],
                        $row['name']
                    ));
                }

                $seen[$field][$value] = $row['name'];
            }

            foreach ($row['aliases'] ?? [] as $alias) {
                $alias = strtolower($alias);

                // Alias phải là mã CỒ (không được là slug của bank khác) và
                // không được trùng bất kỳ mã canonical nào.
                if (isset($seen['slug'][$alias])) {
                    throw new RuntimeException(sprintf(
                        'Alias "%s" của bank "%s" trùng canonical slug của bank "%s".',
                        $alias,
                        $row['name'],
                        $seen['slug'][$alias]
                    ));
                }

                if (isset($seen['alias'][$alias])) {
                    throw new RuntimeException(sprintf(
                        'Alias "%s" bị dùng cho cả "%s" và "%s".',
                        $alias,
                        $seen['alias'][$alias],
                        $row['name']
                    ));
                }

                $seen['alias'][$alias] = $row['name'];
            }
        }

        // Mọi mã legacy phải trỏ tới một canonical bank thật.
        foreach (self::LEGACY_CODES as $legacy => $canonical) {
            $slugs = array_column(self::BANKS, 'slug');

            if (! in_array($canonical, $slugs, true)) {
                throw new RuntimeException(sprintf(
                    'Mã legacy "%s" trỏ tới canonical "%s" không tồn tại trong bank master.',
                    $legacy,
                    $canonical
                ));
            }
        }
    }

    /**
     * Tắt các bank không còn thuộc danh sách canonical (ví dụ fixture Phase 1A
     * như `techcombank`, hay dòng `scb` trước khi được gộp).
     *
     * CHỈ set `is_active = false`, KHÔNG xoá: `credit_card_user_cards.bank_id` là
     * NOT NULL + FK, và xoá bank sẽ phá dữ liệu thẻ của user.
     */
    private function deactivateNonCanonicalBanks(array $canonicalSlugs): void
    {
        Bank::query()
            ->whereNotIn('slug', $canonicalSlugs)
            ->where('is_active', true)
            ->update(['is_active' => false]);
    }

    /**
     * @return array<string, Category>
     */
    private function seedCategories(): array
    {
        $categories = [];

        foreach (self::CATEGORIES as $row) {
            $category = Category::query()
                ->where('scope', Category::SCOPE_SYSTEM)
                ->where('owner_user_id', Category::SYSTEM_OWNER_ID)
                ->where('slug', $row['slug'])
                ->first();

            // CHỈ tạo khi còn thiếu. KHÔNG overwrite `name`/`description`/
            // `sort_order`/`is_active`/`is_default` mà admin đã chỉnh qua module
            // "Quản lý danh mục hệ thống".
            if ($category === null) {
                $category = Category::create([
                    'scope' => Category::SCOPE_SYSTEM,
                    'owner_user_id' => Category::SYSTEM_OWNER_ID,
                    'slug' => $row['slug'],
                    'name' => $row['name'],
                    'description' => $row['description'],
                    'is_active' => true,
                    'is_default' => $row['is_default'],
                    'sort_order' => $row['sort_order'],
                ]);
            }

            $categories[$row['slug']] = $category;
        }

        return $categories;
    }

    /**
     * Template mẫu: "Cashback phổ thông" — minh hoạ đủ cấu trúc policy thật.
     *
     * Chỉ là mẫu chuẩn basic của quản trị (21/11/2026) ⇒ `is_active = false`: không hiện ở
     * gợi ý thẻ, tìm quyền lợi, tối ưu danh mục thẻ và danh sách chọn chính sách; vẫn
     * xem/sửa được trong Quản trị → Chính sách hệ thống. Thẻ đã gắn trước đó giữ chính sách
     * đã sao chép.
     *
     * @param  array<string, Category>  $categories
     */
    private function seedBuiltinTemplate(array $categories): void
    {
        $template = PolicyTemplate::updateOrCreate(
            [
                'scope' => PolicyTemplate::SCOPE_SYSTEM,
                'owner_user_id' => PolicyTemplate::SYSTEM_OWNER_ID,
                'slug' => 'cashback-pho-thong',
            ],
            [
                'name' => 'Cashback phổ thông',
                'description' => 'Template khởi đầu: 2 bậc chi tiêu, cashback theo danh mục, có trần.',
                'is_builtin' => true,
                'is_active' => false,
                'sort_order' => 1,
            ]
        );

        $blueprint = $template->blueprint()->first();

        if ($blueprint !== null) {
            // Đã seed trước đó ⇒ giữ nguyên để không phá cấu hình đã chỉnh.
            return;
        }

        $blueprint = Policy::create([
            'user_card_id' => null,
            'template_id' => $template->id,
            'version_no' => 1,
            'status' => Policy::STATUS_ACTIVE,
            'name' => 'Cashback phổ thông',
            'effective_from' => now()->toDateString(),
            'effective_to' => null,
            // Minimum spend thuộc POLICY, KHÔNG thuộc từng danh mục.
            'min_total_spend' => '1000000.00',
            // Cap 3/3 — trần tổng mỗi kỳ.
            'max_cashback_total_per_period' => '5000000.00',
            'rounding_mode' => 'round',
            'note' => 'Template hệ thống, dùng làm mẫu cho thẻ mới.',
        ]);
        $blueprint->forceFill(['root_policy_id' => $blueprint->id])->save();

        $basic = PolicyTier::create([
            'policy_id' => $blueprint->id,
            'name' => 'Chi tiêu cơ bản',
            'sort_order' => 1,
            'min_total_spend' => 0,
            'max_total_spend' => '5000000.00',
        ]);

        $advanced = PolicyTier::create([
            'policy_id' => $blueprint->id,
            'name' => 'Chi tiêu nâng cao',
            'sort_order' => 2,
            'min_total_spend' => '5000000.00',
            'max_total_spend' => null,
        ]);

        // Mỗi bậc bắt buộc có đúng một fallback "📦 Các danh mục còn lại"
        // (category_id = NULL, 0%, không tính vào trần của bậc).
        $rulesService = app(CategoryRuleService::class);
        $rulesService->ensureSingleFallback($basic);
        $rulesService->ensureSingleFallback($advanced);

        $this->seedRules($basic, $categories, [
            ['slug' => 'mua-sam-truc-tuyen', 'from' => 0, 'to' => null, 'percent' => '2.000', 'cap_tx' => '100000.00', 'cap_cat' => '1000000.00'],
            ['slug' => 'am-thuc-an-uong', 'from' => 0, 'to' => null, 'percent' => '1.500', 'cap_tx' => '50000.00', 'cap_cat' => '500000.00'],
            ['slug' => 'goi-xe-di-chuyen', 'from' => 0, 'to' => null, 'percent' => '1.000', 'cap_tx' => null, 'cap_cat' => null],
            ['slug' => 've-may-bay-du-lich', 'from' => 0, 'to' => null, 'percent' => '3.000', 'cap_tx' => '500000.00', 'cap_cat' => '2000000.00'],
            ['slug' => 'sieu-thi-tien-loi', 'from' => 0, 'to' => null, 'percent' => '1.000', 'cap_tx' => null, 'cap_cat' => null],
            ['slug' => 'ung-dung-so-dich-vu-giai-tri', 'from' => 0, 'to' => null, 'percent' => '1.000', 'cap_tx' => null, 'cap_cat' => null],
            ['slug' => 'shopee', 'from' => 0, 'to' => null, 'percent' => '2.500', 'cap_tx' => '100000.00', 'cap_cat' => '1000000.00'],
        ]);

        // Bậc nâng cao: minh hoạ MỘT danh mục có nhiều mức theo khoảng chi tiêu.
        $this->seedRules($advanced, $categories, [
            ['slug' => 'mua-sam-truc-tuyen', 'from' => 0, 'to' => '5000000.00', 'percent' => '4.000', 'cap_tx' => '200000.00', 'cap_cat' => '2000000.00'],
            ['slug' => 'mua-sam-truc-tuyen', 'from' => '5000000.00', 'to' => null, 'percent' => '6.000', 'cap_tx' => '300000.00', 'cap_cat' => '3000000.00'],
            ['slug' => 'am-thuc-an-uong', 'from' => 0, 'to' => null, 'percent' => '2.000', 'cap_tx' => '50000.00', 'cap_cat' => '800000.00'],
            ['slug' => 'goi-xe-di-chuyen', 'from' => 0, 'to' => null, 'percent' => '2.000', 'cap_tx' => null, 'cap_cat' => null],
            ['slug' => 've-may-bay-du-lich', 'from' => 0, 'to' => null, 'percent' => '5.000', 'cap_tx' => '800000.00', 'cap_cat' => '3000000.00'],
            ['slug' => 'sieu-thi-tien-loi', 'from' => 0, 'to' => null, 'percent' => '1.500', 'cap_tx' => null, 'cap_cat' => null],
            ['slug' => 'ung-dung-so-dich-vu-giai-tri', 'from' => 0, 'to' => null, 'percent' => '2.000', 'cap_tx' => null, 'cap_cat' => null],
            ['slug' => 'shopee', 'from' => 0, 'to' => null, 'percent' => '4.000', 'cap_tx' => '200000.00', 'cap_cat' => '2500000.00'],
        ]);
    }

    /**
     * Chính sách hệ thống "Shinhan Supreme Visa" — theo PDF hoàn tiền
     * "Shinhan Supreme Card_VN".
     *
     * Cấu trúc (RETROACTIVE theo TỔNG chi tiêu hợp lệ của kỳ sao kê):
     *   - Bậc 1  [0, 3 triệu):   MỌI danh mục 0,3%. Bậc này CHỈ có fallback,
     *                             KHÔNG có rule danh mục nào ⇒ danh mục đặc biệt
     *                             tự động về 0,3% theo engine khi chi tiêu dưới
     *                             3 triệu. Không trần hoàn tiền.
     *   - Bậc 2  [3, 15 triệu):  TMĐT 12%, Giáo dục 12%, Y tế 6%, Bảo hiểm 6%,
     *                             còn lại 0,3%; trần TOÀN BẬC 300.000đ/kỳ.
     *   - Bậc 3  [≥ 15 triệu):   cùng tỷ lệ Bậc 2; trần TOÀN BẬC 1.000.000đ/kỳ.
     *
     * Trần toàn bậc do engine giữ ở `credit_card_policy_tiers.max_cashback_per_period`
     * (Cap 3), áp cho MỌI rule có `counts_toward_tier_cap = true`. Fallback 0,3%
     * CỦA SHINHAN cũng được seed với cờ `true` để nó TIÊU THỤ ngân sách trần của
     * bậc giống hệt danh mục đặc biệt — đúng nghĩa "hoàn tiền tối đa của bậc"
     * (PDF). Các đường clone/copy rule đều giữ nguyên cờ này (xem
     * `PolicyCloneService::copyChildren`, `CategoryRuleService::cloneRuleTo`).
     *
     * Ánh xạ danh mục (chỉ dùng danh mục hệ thống CÓ SẴN):
     *   - "Thương mại điện tử" → `san-thuong-mai-dien-tu`
     *     (Sàn thương mại điện tử — danh mục "hệ thống" cho TMĐT không thuộc
     *     sàn cụ thể nào; sàn cụ thể Shopee/Tiki/... vẫn do admin own).
     *   - "Giáo dục & Học phí" → `giao-duc-hoc-phi`.
     *   - "Bệnh viện/Y tế"     → `y-te-benh-vien`.
     *   - "Bảo hiểm"           → `bao-hiem`.
     *   - "Điện máy" / "Nhà sách": KHÔNG có danh mục hệ thống tương ứng ⇒ KHÔNG
     *     gán tỷ lệ (giữ fallback 0,3%), không gán lệch sang danh mục gần nghĩa.
     *   - Netflix/Spotify/ChatGPT 50% (trần 50.000đ/kỳ): engine KHÔNG khớp theo
     *     tên merchant ⇒ KHÔNG cấu hình ở đây. Ưu đãi sinh nhật / về thẻ / trả
     *     góp 0% không phải hoàn tiền định kỳ ⇒ KHÔNG cấu hình. Cả hai phần này
     *     được liệt kê trong báo cáo như "chưa hỗ trợ cấu hình".
     *
     * @param  array<string, Category>  $categories
     */
    private function seedShinhanSupremeTemplate(array $categories): void
    {
        $template = PolicyTemplate::updateOrCreate(
            [
                'scope' => PolicyTemplate::SCOPE_SYSTEM,
                'owner_user_id' => PolicyTemplate::SYSTEM_OWNER_ID,
                'slug' => 'shinhan-supreme-visa',
            ],
            [
                'name' => 'Shinhan Supreme Visa',
                'description' => 'Hoàn tiền 3 bậc theo tổng chi tiêu kỳ sao kê: TMĐT & Giáo dục 12%, Y tế & Bảo hiểm 6%, còn lại 0,3%.',
                'is_builtin' => true,
                'is_active' => true,
                'sort_order' => 2,
            ]
        );

        $blueprint = $template->blueprint()->first();

        if ($blueprint !== null) {
            // Đã seed trước đó ⇒ giữ nguyên để không phá cấu hình đã chỉnh.
            return;
        }

        $blueprint = Policy::create([
            'user_card_id' => null,
            'template_id' => $template->id,
            'version_no' => 1,
            'status' => Policy::STATUS_ACTIVE,
            'name' => 'Shinhan Supreme Visa',
            'effective_from' => now()->toDateString(),
            'effective_to' => null,
            // Không có điều kiện chi tiêu tối thiểu (Bậc 1 phủ từ 0đ).
            'min_total_spend' => 0,
            // Không dùng cột legacy: trần toàn bậc nằm ở TỪNG BẬC (Cap 3).
            'max_cashback_total_per_period' => null,
            'rounding_mode' => 'round',
            'note' => 'Chính sách hệ thống Shinhan Supreme Visa.',
        ]);
        $blueprint->forceFill(['root_policy_id' => $blueprint->id])->save();

        $tiersData = [
            ['name' => 'Bậc 1 – Dưới 3 triệu', 'min' => 0, 'max' => '3000000.00', 'cap' => null],
            ['name' => 'Bậc 2 – Từ 3 đến 15 triệu', 'min' => '3000000.00', 'max' => '15000000.00', 'cap' => '300000.00'],
            ['name' => 'Bậc 3 – Trên 15 triệu', 'min' => '15000000.00', 'max' => null, 'cap' => '1000000.00'],
        ];

        $rulesService = app(CategoryRuleService::class);
        $tiers = [];

        foreach ($tiersData as $index => $data) {
            $tier = PolicyTier::create([
                'policy_id' => $blueprint->id,
                'name' => $data['name'],
                'sort_order' => $index + 1,
                'min_total_spend' => $data['min'],
                'max_total_spend' => $data['max'],
                'max_cashback_per_period' => $data['cap'],
            ]);

            // Fallback 0,3% cho MỌI bậc, TÍNH VÀO trần toàn bậc (cờ true).
            $rulesService->ensureSingleFallback($tier, [
                'cashback_percent' => '0.300',
                'counts_toward_tier_cap' => true,
            ]);

            $tiers[] = $tier;
        }

        // Bậc 1: CHỈ fallback — danh mục đặc biệt rơi về 0,3% khi tổng dưới 3tr.

        // Bậc 2 & 3: cùng bộ tỷ lệ đặc biệt (PDF: cùng tỷ lệ, khác trần).
        foreach ([1, 2] as $index) {
            $this->seedShinhanRules($tiers[$index], $categories, [
                ['slug' => 'san-thuong-mai-dien-tu', 'percent' => '12.000'],
                ['slug' => 'giao-duc-hoc-phi', 'percent' => '12.000'],
                ['slug' => 'y-te-benh-vien', 'percent' => '6.000'],
                ['slug' => 'bao-hiem', 'percent' => '6.000'],
            ]);
        }

        // Thứ tự hiển thị chuẩn của TỪNG BẬC: danh mục cụ thể trước, fallback
        // "📦 Các danh mục còn lại" cuối cùng. `ensureSingleFallback` phía trên tạo
        // fallback TRƯỚC khi có rule ⇒ nếu không chuẩn hoá cuối hàm, fallback sẽ
        // chen giữa danh sách (sort_order = 1).
        foreach ($tiers as $tier) {
            $rulesService->normaliseRuleOrder($tier);
        }
    }

    /**
     * Rule danh mục của Shinhan: một mức duy nhất "từ 0, không trần giá trị hóa
     * đơn", cashback TÍNH vào trần toàn bậc.
     *
     * @param  array<string, Category>  $categories
     * @param  array<int, array{slug: string, percent: string}>  $rules
     */
    private function seedShinhanRules(PolicyTier $tier, array $categories, array $rules): void
    {
        $sortOrder = 0;

        foreach ($rules as $rule) {
            PolicyTierCategory::updateOrCreate(
                [
                    'tier_id' => $tier->id,
                    'category_id' => $categories[$rule['slug']]->id,
                    'spend_from' => 0,
                ],
                [
                    'spend_to' => null,
                    'counts_toward_tier_cap' => true,
                    'cashback_percent' => $rule['percent'],
                    'max_cashback_per_transaction' => null,
                    'max_cashback_per_category_per_period' => null,
                    'min_transaction_amount' => null,
                    'is_enabled' => true,
                    'sort_order' => $sortOrder++,
                ]
            );
        }
    }

    // =====================================================================
    // VIB Max Card Visa — 4 chính sách hệ thống (Starter / Plus / Pro / Elite)
    // =====================================================================

    /**
     * Combo "bộ danh mục" của VIB Max Card Visa.
     *
     * Sau chuẩn hoá, chính sách chỉ còn 3 NHÓM NHIỀU DANH MỤC cần gom combo
     * (Mua sắm / Du lịch / Online Transactions). Hai nhóm chỉ có ĐÚNG MỘT danh
     * mục — Ẩm thực (`am-thuc-an-uong`) và Giải trí
     * (`ung-dung-so-dich-vu-giai-tri`) — được chính sách trỏ THẲNG bằng
     * `category_id` (xem `seedVibMaxCardVisaTemplates`), không bọc combo
     * một-phần-tử nữa. Rule của chính sách trỏ combo bằng `combo_id` — một rule,
     * nhiều danh mục (migration 000020).
     *
     * Membership (ánh xạ sang danh mục hệ thống CÓ SẴN, chỉ bảo thủ):
     *   - Mua sắm   : siêu thị, thời trang, cửa hàng tiện lợi, điện máy,
     *                 nhà sách, chăm sóc sắc đẹp.
     *   - Du lịch   : vé máy bay & du lịch, khách sạn & lưu trú, chi tiêu
     *                 nước ngoài / ngoại tệ.
     *   - Online    : mua sắm trực tuyến, sàn TMĐT, Shopee, Tiki, Lazada, Tiktok.
     *
     * Các combo rời nhau hoàn toàn (một danh mục chỉ thuộc MỘT nhóm) nên engine
     * không bao giờ khớp một giao dịch vào hai rule combo trong cùng bậc. Danh
     * mục ngoài các nhóm rơi về fallback 0,1% của chính sách.
     *
     * Seeder CHỈ THÊM membership, KHÔNG gỡ: admin có thể đã bổ sung danh mục
     * qua module quản lý combo — bộ seed chỉ đảm bảo bộ gốc có mặt.
     *
     * @param  array<string, Category>  $categories  (slug ⇒ Category)
     * @return array<string, CategoryCombo> (combo slug ⇒ CategoryCombo)
     */
    private function seedVibCombos(array $categories): array
    {
        $combos = [];

        $definition = [
            [
                'slug' => 'vib-shopping',
                'name' => 'Mua sắm — Shopping',
                'description' => 'Nhóm "Mua sắm" của VIB Max Card Visa: bách hoá tổng hợp, thời trang, điện máy, nhà sách, chăm sóc sắc đẹp. KHÔNG gồm siêu thị (5411), cửa hàng tiện lợi (5499).',
                'sort_order' => 10,
                // Theo danh sách MCC của VIB (5300–5331, 56xx, 59xx…): không có 5411/5499 (20/11/2026).
                'category_slugs' => ['bach-hoa-tong-hop', 'thoi-trang', 'dien-may', 'nha-sach', 'cham-soc-sac-dep'],
            ],
            [
                'slug' => 'vib-travel',
                'name' => 'Du lịch — Travel',
                'description' => 'Nhóm "Du lịch" của VIB Max Card Visa: vé máy bay, khách sạn & lưu trú, chi tiêu nước ngoài tại POS (offline).',
                'sort_order' => 20,
                'category_slugs' => ['ve-may-bay-du-lich', 'khach-san-luu-tru', 'chi-tieu-nuoc-ngoai-offline'],
            ],
            [
                'slug' => 'vib-online',
                'name' => 'Giao dịch trực tuyến — Online Transactions',
                'description' => 'Nhóm "Giao dịch trực tuyến" của VIB Max Card Visa: mua sắm trực tuyến, sàn TMĐT, Shopee, Tiki, Lazada, Tiktok.',
                'sort_order' => 50,
                'category_slugs' => ['mua-sam-truc-tuyen', 'san-thuong-mai-dien-tu', 'shopee', 'tiki', 'lazada', 'tiktok'],
            ],
        ];

        foreach ($definition as $row) {
            $slug = $row['slug'];
            $categorySlugs = $row['category_slugs'];
            unset($row['slug'], $row['category_slugs']);

            $combo = CategoryCombo::updateOrCreate(
                [
                    'scope' => CategoryCombo::SCOPE_SYSTEM,
                    'owner_user_id' => CategoryCombo::SYSTEM_OWNER_ID,
                    'slug' => $slug,
                ],
                $row
            );

            $existingIds = $combo->items()->pluck('category_id')->all();
            $already = array_flip(array_map('intval', $existingIds));
            $sortOrder = count($existingIds);

            foreach ($categorySlugs as $categorySlug) {
                // Danh mục đã biết từ seeder hoặc được admin tạo trước (vd.
                // "Điện máy", "Nhà sách"...) — đọc theo slug để DB live có đủ,
                // DB test (mới) chỉ có bộ danh mục gốc ⇒ bỏ qua những cái thiếu.
                $category = $categories[$categorySlug] ?? Category::query()
                    ->where('scope', Category::SCOPE_SYSTEM)
                    ->where('owner_user_id', Category::SYSTEM_OWNER_ID)
                    ->where('slug', $categorySlug)
                    ->first();

                if ($category === null || isset($already[(int) $category->id])) {
                    continue;
                }

                CategoryComboItem::create([
                    'combo_id' => $combo->id,
                    'category_id' => $category->id,
                    'sort_order' => $sortOrder++,
                ]);
            }

            $combos[$slug] = $combo;
        }

        return $combos;
    }

    /**
     * 4 chính sách hệ thống VIB Max Card Visa (Starter / Plus / Pro / Elite).
     *
     * Mỗi chính sách MỘT bậc chi tiêu duy nhất, toàn bộ chi tiêu hợp lệ:
     *   - 5 mục tiêu ở TỶ LỆ ƯU ĐÃI CAO của hạng thẻ: 3 nhóm nhiều danh mục trỏ
     *     combo (Mua sắm / Du lịch / Online) + 2 danh mục trực tiếp (Ẩm thực,
     *     Giải trí) sau chuẩn hoá;
     *   - mọi danh mục còn lại ở TỶ LỆ NỀN 0,1%;
     *   - trần hoàn tiền/THÁNG = hạn mức riêng theo hạng (Cap 3: trần TOÀN BẬC).
     *
     * Starter 0,5% / Plus 5% / Pro 8% / Elite 10%; trần 500k / 500k / 1M / 1,5M.
     *
     * Cờ `counts_toward_tier_cap = true` cho CẢ rule nhóm lẫn fallback: đồng nào
     * hoàn cũng tiêu thụ ngân sách trần của bậc — đúng nghĩa "hoàn tối đa/kỳ".
     *
     * GIAN GIỚI (báo cáo X.7): chính sách gốc cho CHỌN MỘT nhóm ưu tiên, engine
     * không có khái niệm "1 nhóm được chọn" per-card ⇒ 5 mục tiêu đều nhận tỷ lệ
     * cao. Trần theo danh mục (Cap 2) và trần giao dịch đặc biệt 10k/kỳ: nguồn
     * chưa có số liệu / engine chưa có khái niệm ⇒ KHÔNG cấu hình (ghi trong
     * báo cáo).
     *
     * @param  array<string, Bank>  $banks  (slug ⇒ Bank)
     * @param  array<string, Category>  $categories
     * @param  array<string, CategoryCombo>  $combos
     */
    private function seedVibMaxCardVisaTemplates(array $banks, array $categories, array $combos): void
    {
        $vib = $banks['vib'];

        $plans = [
            ['slug' => 'vib-max-card-visa-starter', 'label' => 'Starter', 'sort_order' => 30, 'percent' => '0.500', 'cap' => '500000.00', 'description' => 'VIB Max Card Visa Starter: các nhóm mua sắm, du lịch, ẩm thực, giải trí, giao dịch trực tuyến được hoàn 0,5%, các danh mục còn lại 0,1%; tối đa 500.000đ/tháng.'],
            ['slug' => 'vib-max-card-visa-plus', 'label' => 'Plus', 'sort_order' => 31, 'percent' => '5.000', 'cap' => '500000.00', 'description' => 'VIB Max Card Visa Plus: các nhóm mua sắm, du lịch, ẩm thực, giải trí, giao dịch trực tuyến được hoàn 5%, các danh mục còn lại 0,1%; tối đa 500.000đ/tháng.'],
            ['slug' => 'vib-max-card-visa-pro', 'label' => 'Pro', 'sort_order' => 32, 'percent' => '8.000', 'cap' => '1000000.00', 'description' => 'VIB Max Card Visa Pro: các nhóm mua sắm, du lịch, ẩm thực, giải trí, giao dịch trực tuyến được hoàn 8%, các danh mục còn lại 0,1%; tối đa 1.000.000đ/tháng.'],
            ['slug' => 'vib-max-card-visa-elite', 'label' => 'Elite', 'sort_order' => 33, 'percent' => '10.000', 'cap' => '1500000.00', 'description' => 'VIB Max Card Visa Elite: các nhóm mua sắm, du lịch, ẩm thực, giải trí, giao dịch trực tuyến được hoàn 10%, các danh mục còn lại 0,1%; tối đa 1.500.000đ/tháng.'],
        ];

        foreach ($plans as $plan) {
            $name = 'VIB Max Card Visa - '.$plan['label'];

            $template = PolicyTemplate::updateOrCreate(
                [
                    'scope' => PolicyTemplate::SCOPE_SYSTEM,
                    'owner_user_id' => PolicyTemplate::SYSTEM_OWNER_ID,
                    'slug' => $plan['slug'],
                ],
                [
                    'name' => $name,
                    'description' => $plan['description'],
                    'is_builtin' => true,
                    'is_active' => true,
                    'sort_order' => $plan['sort_order'],
                    // Chỉ áp dụng cho thẻ VIB có tên chứa "max card visa" (logical
                    // reference bank id — không FK, bank không bị khoá theo vòng đời).
                    'applicable_bank_id' => (int) $vib->id,
                    'applicable_product_match' => 'max card visa',
                ]
            );

            // Đã seed trước đó ⇒ giữ nguyên blueprint để không phá cấu hình đã chỉnh.
            if ($template->blueprint()->exists()) {
                continue;
            }

            $blueprint = Policy::create([
                'user_card_id' => null,
                'template_id' => $template->id,
                'version_no' => 1,
                'status' => Policy::STATUS_ACTIVE,
                'name' => $name,
                'effective_from' => now()->toDateString(),
                'effective_to' => null,
                // Không điều kiện chi tiêu tối thiểu (bậc phủ từ 0đ).
                'min_total_spend' => 0,
                // Trần toàn kỳ nằm ở TỪNG BẬC (Cap 3), cột policy legacy bỏ trống.
                'max_cashback_total_per_period' => null,
                'rounding_mode' => 'round',
                'note' => 'Chính sách hệ thống '.$name.'.',
            ]);
            $blueprint->forceFill(['root_policy_id' => $blueprint->id])->save();

            $tier = PolicyTier::create([
                'policy_id' => $blueprint->id,
                'name' => 'Toàn bộ chi tiêu hợp lệ',
                'sort_order' => 1,
                'min_total_spend' => 0,
                'max_total_spend' => null,
                // Cap 3 — trần hoàn tiền TOÀN KỲ của hạng thẻ.
                'max_cashback_per_period' => $plan['cap'],
            ]);

            // Fallback 0,1% cho MỌI danh mục ngoài 5 nhóm. TÍNH vào trần toàn bậc
            // (cờ true) — giống cách Shinhan seed fallback: đồng hoàn nào cũng
            // tiêu thụ ngân sách trần, đúng nghĩa "hoàn tối đa/kỳ" của chính sách.
            $rulesService = app(CategoryRuleService::class);
            $rulesService->ensureSingleFallback($tier, [
                'cashback_percent' => '0.100',
                'counts_toward_tier_cap' => true,
            ]);

            // 5 mục tiêu chi tiêu — mỗi mục tiêu MỘT rule ở tỷ lệ ưu đãi cao:
            //   3 nhóm nhiều danh mục gom bằng combo (Mua sắm / Du lịch / Online);
            //   2 nhóm một danh mục trỏ THẲNG bằng `category_id` (Ẩm thực, Giải
            //   trí) — đã chuẩn hoá khỏi combo một-phần-tử.
            $sortOrder = 0;

            $targets = [
                ['combo_id' => $combos['vib-shopping']->id],
                ['combo_id' => $combos['vib-travel']->id],
                ['combo_id' => $combos['vib-online']->id],
                ['category_id' => $categories['am-thuc-an-uong']->id],
                ['category_id' => $categories['ung-dung-so-dich-vu-giai-tri']->id],
            ];

            foreach ($targets as $target) {
                PolicyTierCategory::updateOrCreate(
                    [
                        'tier_id' => $tier->id,
                        'combo_id' => $target['combo_id'] ?? null,
                        'category_id' => $target['category_id'] ?? null,
                        'spend_from' => 0,
                    ],
                    [
                        'spend_to' => null,
                        'scope_type' => PolicyTierCategory::SCOPE_CATEGORY,
                        'counts_toward_tier_cap' => true,
                        'cashback_percent' => $plan['percent'],
                        'max_cashback_per_transaction' => null,
                        'max_cashback_per_category_per_period' => null,
                        'min_transaction_amount' => null,
                        'is_enabled' => true,
                        'sort_order' => $sortOrder++,
                    ]
                );
            }

            // Thứ tự hiển thị chuẩn: danh mục cụ thể → combo → fallback cuối.
            // Fallback được tạo TRƯỚC ở trên (sort_order gốc = 1) nên phải chuẩn
            // hoá ở cuối.
            $rulesService->normaliseRuleOrder($tier);
        }
    }

    // =====================================================================
    // VIB One Card Visa — 3 chính sách hệ thống (Gold / Platinum / Signature)
    // =====================================================================

    /**
     * Combo "kho DMCT" nhiều danh mục của VIB One Card (PDF mục 2.12).
     *
     * Đặc trưng One Card khác Max Card Visa: KHÔNG phải bộ danh mục cố định —
     * khách hàng quyền CHỌN tối đa N DMCT theo hạng (Gold 01 / Platinum 02 /
     * Signature 03), các DMCT đã chọn cùng nhận tỷ lệ ưu đãi theo hạng, mọi chi
     * tiêu không nằm trong DMCT đã chọn rơi về nền 0,1%. Vì vậy:
     *   - 2 combo dưới là "kho danh mục nhiều phần tử để chọn" — blueprint của
     *     từng hạng CHỈ gắn rule cho các DMCT theo cấu hình khởi tạo (xem
     *     `seedVibOneCardTemplates`);
     *   - admin chuyển DMCT cho một thẻ = clone policy rồi đổi membership của bộ
     *     DMCT (thêm/bớt rule combo), không phải sửa chung trong seeder.
     *
     * Ánh xạ sang danh mục hệ thống CÓ SẴN (chỉ bảo thủ, không sinh danh mục mới),
     * giống cách `seedVibCombos` của Max Card Visa:
     *   - Mua sắm          : siêu thị, thời trang, điện máy, cửa hàng tiện lợi,
     *                          nhà sách, chăm sóc sắc đẹp (nhóm MCC mua sắm chung).
     *   - Du lịch          : vé máy bay & du lịch, khách sạn & lưu trú
     *                          (nhóm MCC 3000-3999 + 4511 + 4722 trong PDF).
     *
     * Ba DMCT chỉ có ĐÚNG MỘT danh mục — Giáo dục (`giao-duc-hoc-phi`), Bảo hiểm
     * (`bao-hiem`), Chi tiêu nước ngoài (`chi-tieu-nuoc-ngoai`) — sau chuẩn hoá
     * được chính sách trỏ THẲNG bằng `category_id`, không bọc combo một-phần-tử
     * nữa. "Chi tiêu nước ngoài" trong PDF xác định theo kênh POS + ngoại tệ chứ
     * KHÔNG theo MCC ⇒ danh mục hệ thống `chi-tieu-nuoc-ngoai` là phép xấp xỉ gần
     * nhất; cùng giới hạn như báo cáo Max Card.
     *
     * Các combo rời nhau hoàn toàn (một danh mục chỉ thuộc MỘT nhóm) nên trong
     * cùng một bậc không bao giờ có hai rule combo cùng khớp một giao dịch.
     *
     * Seeder CHỈ THÊM membership, KHÔNG gỡ — admin có thể đã bổ sung danh mục
     * qua module quản lý combo (đồng bộ cách `seedVibCombos`).
     *
     * @param  array<string, Category>  $categories  (slug ⇒ Category)
     * @return array<string, CategoryCombo> (combo slug ⇒ CategoryCombo)
     */
    private function seedVibOneCardCombos(array $categories): array
    {
        $combos = [];

        $definition = [
            [
                'slug' => 'vib-one-card-mua-sam',
                'name' => 'Mua sắm — Shopping',
                'description' => 'DMCT "Mua sắm" của VIB One Card (PDF mục 2.12): bách hoá tổng hợp, thời trang, điện máy, nhà sách, chăm sóc sắc đẹp. KHÔNG gồm siêu thị (5411), cửa hàng tiện lợi (5499).',
                'sort_order' => 60,
                // Theo danh sách MCC của VIB (5300–5331, 56xx, 59xx…): không có 5411/5499 (20/11/2026).
                'category_slugs' => ['bach-hoa-tong-hop', 'thoi-trang', 'dien-may', 'nha-sach', 'cham-soc-sac-dep'],
            ],
            [
                'slug' => 'vib-one-card-du-lich',
                'name' => 'Du lịch — Travel',
                'description' => 'DMCT "Du lịch" của VIB One Card (PDF mục 2.12): vé máy bay, khách sạn & lưu trú.',
                'sort_order' => 70,
                'category_slugs' => ['ve-may-bay-du-lich', 'khach-san-luu-tru'],
            ],
        ];

        foreach ($definition as $row) {
            $slug = $row['slug'];
            $categorySlugs = $row['category_slugs'];
            unset($row['slug'], $row['category_slugs']);

            $combo = CategoryCombo::updateOrCreate(
                [
                    'scope' => CategoryCombo::SCOPE_SYSTEM,
                    'owner_user_id' => CategoryCombo::SYSTEM_OWNER_ID,
                    'slug' => $slug,
                ],
                $row
            );

            $existingIds = $combo->items()->pluck('category_id')->all();
            $already = array_flip(array_map('intval', $existingIds));
            $sortOrder = count($existingIds);

            foreach ($categorySlugs as $categorySlug) {
                // Danh mục đã biết từ seeder hoặc được admin tạo trước — đọc theo
                // slug để DB live có đủ, DB test (mới) chỉ có bộ danh mục gốc ⇒
                // bỏ qua những cái thiếu (đồng bộ cách seedVibCombos).
                $category = $categories[$categorySlug] ?? Category::query()
                    ->where('scope', Category::SCOPE_SYSTEM)
                    ->where('owner_user_id', Category::SYSTEM_OWNER_ID)
                    ->where('slug', $categorySlug)
                    ->first();

                if ($category === null || isset($already[(int) $category->id])) {
                    continue;
                }

                CategoryComboItem::create([
                    'combo_id' => $combo->id,
                    'category_id' => $category->id,
                    'sort_order' => $sortOrder++,
                ]);
            }

            $combos[$slug] = $combo;
        }

        return $combos;
    }

    /**
     * 3 chính sách hệ thống VIB One Card Visa (Gold / Platinum / Signature).
     *
     * Trạng thái của One Card (PDF mục 2.12 "Ưu đãi 1 — Điểm thưởng"):
     *   - khách hàng được quyền đăng ký tối đa N DMCT theo hạng: Gold 01,
     *     Platinum 02, Signature 03; mọi DMCT đã đăng ký cùng nhận tỷ lệ theo
     *     hạng (Gold 3% / Platinum 6% / Signature 9%);
     *   - chi tiêu KHÔNG nằm trong DMCT đã đăng ký: nền 0,1% mọi hạng;
     *   - trần Điểm thưởng/kỳ sao kê: Gold 500k / Platinum 1M / Signature 1,5M;
     *   - đổi DMCT: 01 lượt/kỳ, hiệu lực ngay — không truy thu điểm cũ;
     *   - đăng ký/đổi qua website hoặc MyVIB.
     *
     * Blueprint của mỗi hạng = các rule DMCT theo CẤU HÌNH KHỞI TẠO (Gold: Mua
     * sắm; Platinum: Mua sắm, Bảo hiểm; Signature: Mua sắm, Giáo dục, Bảo hiểm) +
     * fallback 0,1%. Mua sắm là nhóm nhiều danh mục nên trỏ combo; Bảo hiểm /
     * Giáo dục chỉ một danh mục nên trỏ THẲNG `category_id` (đã chuẩn hoá). DMCT
     * không nằm trong cấu hình khởi tạo không có rule trong blueprint ⇒ được tính
     * nền 0,1% cho tới khi admin/thẻ đổi DMCT.
     *
     * GIAN GIỚI (báo cáo): trần riêng "Giao dịch đặc biệt" 10.000 điểm/kỳ và
     * khái niệm "DMCT được ĐĂNG KÝ / ĐƯỢC CHỌN" (tối đa N per thẻ) không có cơ
     * chế trong engine — chỉ có trần TOÀN BẬC (`max_cashback_per_period`) và rule
     * danh mục/combo cố định trong blueprint. KHÔNG cấu hình trần đặc biệt, ghi
     * nhận trong báo cáo (đồng bộ với Max Card Visa báo cáo X.7).
     *
     * Cờ `counts_toward_tier_cap = true` cho CẢ rule DMCT lẫn fallback: đồng nào
     * hoàn cũng tiêu thụ ngân sách trần của bậc — đúng nghĩa "hoàn tối đa/kỳ".
     *
     * @param  array<string, Bank>  $banks  (slug ⇒ Bank)
     * @param  array<string, Category>  $categories  (slug ⇒ Category)
     * @param  array<string, CategoryCombo>  $combos
     */
    private function seedVibOneCardTemplates(array $banks, array $categories, array $combos): void
    {
        $vib = $banks['vib'];

        $plans = [
            [
                'slug' => 'vib-one-card-visa-gold',
                'label' => 'Gold',
                'sort_order' => 40,
                'percent' => '3.000',
                'cap' => '500000.00',
                'default_targets' => [['combo' => 'vib-one-card-mua-sam']],
                'description' => 'VIB One Card Visa Gold: chi tiêu tại DMCT đã đăng ký (mặc định: Mua sắm) được hoàn 3%, ngoài DMCT đăng ký 0,1%; tối đa 500.000đ/kỳ sao kê. Đăng ký tối đa 1 DMCT, đổi 1 lần/kỳ.',
            ],
            [
                'slug' => 'vib-one-card-visa-platinum',
                'label' => 'Platinum',
                'sort_order' => 41,
                'percent' => '6.000',
                'cap' => '1000000.00',
                'default_targets' => [['combo' => 'vib-one-card-mua-sam'], ['category' => 'bao-hiem']],
                'description' => 'VIB One Card Visa Platinum: chi tiêu tại DMCT đã đăng ký (mặc định: Mua sắm, Bảo hiểm) được hoàn 6%, ngoài DMCT đăng ký 0,1%; tối đa 1.000.000đ/kỳ sao kê. Đăng ký tối đa 2 DMCT, đổi 1 lần/kỳ.',
            ],
            [
                'slug' => 'vib-one-card-visa-signature',
                'label' => 'Signature',
                'sort_order' => 42,
                'percent' => '9.000',
                'cap' => '1500000.00',
                'default_targets' => [['combo' => 'vib-one-card-mua-sam'], ['category' => 'giao-duc-hoc-phi'], ['category' => 'bao-hiem']],
                'description' => 'VIB One Card Visa Signature: chi tiêu tại DMCT đã đăng ký (mặc định: Mua sắm, Giáo dục, Bảo hiểm) được hoàn 9%, ngoài DMCT đăng ký 0,1%; tối đa 1.500.000đ/kỳ sao kê. Đăng ký tối đa 3 DMCT, đổi 1 lần/kỳ.',
            ],
        ];

        foreach ($plans as $plan) {
            $name = 'VIB One Card '.$plan['label'];

            $template = PolicyTemplate::updateOrCreate(
                [
                    'scope' => PolicyTemplate::SCOPE_SYSTEM,
                    'owner_user_id' => PolicyTemplate::SYSTEM_OWNER_ID,
                    'slug' => $plan['slug'],
                ],
                [
                    'name' => $name,
                    'description' => $plan['description'],
                    'is_builtin' => true,
                    'is_active' => true,
                    'sort_order' => $plan['sort_order'],
                    // Chỉ áp dụng cho thẻ VIB có tên chứa "one card" (logical
                    // reference bank id — không FK, bank không bị khoá theo vòng
                    // đời). One Card Visa / One Card Mastercard dùng chung chương
                    // trình (PDF chỉ ghi "Thẻ tín dụng VIB One Card") nên bỏ qua
                    // hậu tố thương hiệu trong từ khoá.
                    'applicable_bank_id' => (int) $vib->id,
                    'applicable_product_match' => 'one card',
                ]
            );

            // Đã seed trước đó ⇒ giữ nguyên blueprint để không phá cấu hình đã chỉnh.
            if ($template->blueprint()->exists()) {
                continue;
            }

            $blueprint = Policy::create([
                'user_card_id' => null,
                'template_id' => $template->id,
                'version_no' => 1,
                'status' => Policy::STATUS_ACTIVE,
                'name' => $name,
                'effective_from' => now()->toDateString(),
                'effective_to' => null,
                // Không điều kiện chi tiêu tối thiểu (bậc phủ từ 0đ).
                'min_total_spend' => 0,
                // Trần toàn kỳ nằm ở TỪNG BẬC (Cap toàn bậc), cột policy legacy bỏ trống.
                'max_cashback_total_per_period' => null,
                'rounding_mode' => 'round',
                'note' => 'Chính sách hệ thống '.$name.' ('.$plan['label'].').',
            ]);
            $blueprint->forceFill(['root_policy_id' => $blueprint->id])->save();

            $tier = PolicyTier::create([
                'policy_id' => $blueprint->id,
                'name' => 'Toàn bộ chi tiêu hợp lệ',
                'sort_order' => 1,
                'min_total_spend' => 0,
                'max_total_spend' => null,
                // Cap toàn bậc — trần Điểm thưởng/kỳ sao kê của hạng thẻ.
                'max_cashback_per_period' => $plan['cap'],
            ]);

            // Fallback 0,1% cho chi tiêu ngoài DMCT đã đăng ký. TÍNH vào trần toàn
            // bậc (cờ true) — đồng bộ cách seed Max Card / Shinhan: đồng hoàn nào
            // cũng tiêu thụ ngân sách trần.
            $rulesService = app(CategoryRuleService::class);
            $rulesService->ensureSingleFallback($tier, [
                'cashback_percent' => '0.100',
                'counts_toward_tier_cap' => true,
            ]);

            // Chỉ DMCT trong CẤU HÌNH KHỞI TẠO có rule ở tỷ lệ ưu đãi; DMCT còn
            // lại trong "kho" không có rule ở blueprint ⇒ rơi về nền 0,1% cho tới
            // khi được đăng ký (đổi DMCT = đổi bộ rule của bản sao thẻ). Nhóm nhiều
            // danh mục (Mua sắm) trỏ combo; DMCT một danh mục (Bảo hiểm, Giáo dục)
            // trỏ THẲNG `category_id`.
            $sortOrder = 0;

            foreach ($plan['default_targets'] as $target) {
                $comboId = isset($target['combo']) ? $combos[$target['combo']]->id : null;
                $categoryId = isset($target['category']) ? $categories[$target['category']]->id : null;

                PolicyTierCategory::updateOrCreate(
                    [
                        'tier_id' => $tier->id,
                        'combo_id' => $comboId,
                        'category_id' => $categoryId,
                        'spend_from' => 0,
                    ],
                    [
                        'spend_to' => null,
                        'scope_type' => PolicyTierCategory::SCOPE_CATEGORY,
                        'counts_toward_tier_cap' => true,
                        'cashback_percent' => $plan['percent'],
                        'max_cashback_per_transaction' => null,
                        'max_cashback_per_category_per_period' => null,
                        'min_transaction_amount' => null,
                        'is_enabled' => true,
                        'sort_order' => $sortOrder++,
                    ]
                );
            }

            // Thứ tự hiển thị chuẩn: danh mục cụ thể → combo → fallback cuối.
            // Fallback được tạo TRƯỚC (sort_order gốc = 1) nên phải chuẩn hoá ở cuối.
            $rulesService->normaliseRuleOrder($tier);
        }
    }

    // =====================================================================
    // Bộ chính sách hệ thống mở rộng (12/10/2026)
    // =====================================================================

    /**
     * Combo dùng cho các chính sách nghiên cứu (ngoài bộ VIB Max/One Card).
     *
     * Chỉ tạo combo khi CẦN: nhiều danh mục chia sẻ CHUNG một trần (Cap 2) mà
     * engine chỉ gắn được trần cho một target (danh mục hoặc combo). Trường hợp
     * một-nhóm một-danh-mục vẫn trỏ THẲNG `category_id` (không bọc combo).
     *
     * - `vpb-s-rewards-uu-dai`: nhóm "Siêu thị + Ăn uống + Di chuyển" của
     *   VPBank S Rewards Mastercard — 3 danh mục dùng chung trần 200.000 xu/kỳ.
     * - `tpb-evo-online`: xấp xỉ nhóm "giao dịch trực tuyến" của TPBank EVO
     *   (engine không có cờ kênh online) bằng các danh mục TMĐT/dịch vụ số.
     *
     * @param  array<string, Category>  $categories  (slug ⇒ Category)
     * @return array<string, CategoryCombo> (combo slug ⇒ CategoryCombo)
     */
    private function seedResearchedCombos(array $categories): array
    {
        $combos = [];

        $definition = [
            [
                'slug' => 'vpb-s-rewards-uu-dai',
                'name' => 'VPBank S Rewards — Siêu thị, Ăn uống, Di chuyển',
                'description' => 'Nhóm ưu đãi 4% dùng chung trần 200.000 xu/kỳ của thẻ VPBank S Rewards Mastercard: Siêu thị, Ăn uống, Di chuyển.',
                'sort_order' => 60,
                'category_slugs' => ['sieu-thi-tien-loi', 'am-thuc-an-uong', 'goi-xe-di-chuyen'],
            ],
            [
                'slug' => 'tpb-evo-online',
                'name' => 'TPBank EVO — Giao dịch trực tuyến (xấp xỉ)',
                'description' => 'Xấp xỉ nhóm "giao dịch trực tuyến" của TPBank EVO (engine không có cờ kênh online): mua sắm trực tuyến, sàn TMĐT, Shopee, Tiki, Lazada, TikTok, ứng dụng/dịch vụ giải trí số.',
                'sort_order' => 61,
                'category_slugs' => ['mua-sam-truc-tuyen', 'san-thuong-mai-dien-tu', 'shopee', 'tiki', 'lazada', 'tiktok', 'ung-dung-so-dich-vu-giai-tri'],
            ],
            [
                // Combo chung (migration 2026_11_16_000003 tạo trên DB live) — dùng cho
                // chính sách ưu đãi "giao dịch online" không gắn tên ngân hàng nào.
                'slug' => 'combo-mua-sam-truc-tuyen',
                'name' => 'Combo Mua sắm trực tuyến',
                'description' => 'Mua sắm trực tuyến, sàn TMĐT (Shopee, Lazada, TikTok, Tiki...), ứng dụng số, chi tiêu nước ngoài online.',
                'sort_order' => 0,
                'category_slugs' => ['mua-sam-truc-tuyen', 'san-thuong-mai-dien-tu', 'shopee', 'lazada', 'tiktok', 'tiki', 'ung-dung-so-dich-vu-giai-tri', 'chi-tieu-nuoc-ngoai'],
            ],
            [
                // Combo chung cho thẻ chỉ ghi "chi tiêu nước ngoài" mà không nói rõ kênh.
                'slug' => 'combo-chi-tieu-nuoc-ngoai',
                'name' => 'Combo Chi tiêu nước ngoài',
                'description' => 'Chi tiêu nước ngoài Online và Offline (quẹt thẻ tại POS nước ngoài).',
                'sort_order' => 0,
                'category_slugs' => ['chi-tieu-nuoc-ngoai', 'chi-tieu-nuoc-ngoai-offline'],
            ],
            [
                'slug' => 'hsbc-live-plus-an-uong-mua-sam',
                'name' => 'HSBC Live+ — Ăn uống & Mua sắm',
                'description' => 'Nhóm 6% dùng chung MỘT trần 200.000đ/tháng của thẻ HSBC Live+: Ăn uống (MCC 5812, 5813, 5814) và Mua sắm (cửa hàng bách hóa, thời trang, mỹ phẩm… — xấp xỉ bằng danh mục mua sắm có sẵn).',
                'sort_order' => 62,
                'category_slugs' => ['am-thuc-an-uong', 'mua-sam-truc-tuyen', 'thoi-trang', 'san-thuong-mai-dien-tu'],
            ],
            [
                'slug' => 'acb-visa-signature-uu-dai',
                'name' => 'ACB Visa Signature — Ăn uống, Vé máy bay, Khách sạn, Du lịch',
                'description' => 'Nhóm 5% (50 điểm/1.000đ) dùng chung trần 500.000 điểm/tháng của thẻ ACB Visa Signature / Privilege Visa Signature: nhà hàng/ăn uống, vé máy bay, khách sạn, đại lý du lịch.',
                'sort_order' => 63,
                'category_slugs' => ['am-thuc-an-uong', 've-may-bay-du-lich', 'khach-san-luu-tru'],
            ],
            [
                'slug' => 'ocb-igen-shopee-tiktok',
                'name' => 'OCB iGen — Shopee, TikTok Shop',
                'description' => 'Nhóm Thương mại điện tử (Shopee, TikTok Shop) của thẻ OCB iGen Mastercard Platinum, dùng chung một trần hoàn tiền/kỳ.',
                'sort_order' => 64,
                'category_slugs' => ['shopee', 'tiktok'],
            ],
            [
                'slug' => 'ocb-lifestyle-lam-dep',
                'name' => 'OCB Lifestyle — Làm đẹp & Chăm sóc cá nhân',
                'description' => 'Nhóm Làm đẹp & Chăm sóc cá nhân của thẻ OCB Mastercard Lifestyle: thời trang, mỹ phẩm, spa, gym, pilates.',
                'sort_order' => 65,
                'category_slugs' => ['thoi-trang', 'cham-soc-sac-dep'],
            ],
            [
                'slug' => 'tcb-spark-online',
                'name' => 'Techcombank Spark — Tiêu dùng online (xấp xỉ)',
                'description' => 'Xấp xỉ nhóm "Tiêu dùng Online" của thẻ Techcombank Spark (engine không có cờ kênh online): mua sắm trực tuyến, sàn TMĐT, Shopee, Tiki, Lazada, TikTok. Không gồm hàng số/ứng dụng (MCC 5815–5818 bị Spark loại trừ).',
                'sort_order' => 66,
                'category_slugs' => ['mua-sam-truc-tuyen', 'san-thuong-mai-dien-tu', 'shopee', 'tiki', 'lazada', 'tiktok'],
            ],
            [
                'slug' => 'bvb-ms-shopee-tiktok-lazada',
                'name' => 'BVBank Visa Ms. — Shopee, TikTok Shop, Lazada',
                'description' => 'Nhóm Shopee, TikTok Shop, Lazada của thẻ BVBank Visa Ms., dùng chung một trần điểm/tháng.',
                'sort_order' => 67,
                'category_slugs' => ['shopee', 'tiktok', 'lazada'],
            ],
            [
                'slug' => 'bvb-ms-online-khac',
                'name' => 'BVBank Visa Ms. — Giao dịch trực tuyến khác (xấp xỉ)',
                'description' => 'Xấp xỉ nhóm "các giao dịch trực tuyến khác" của thẻ BVBank Visa Ms. (engine không có cờ kênh online): mua sắm trực tuyến, sàn TMĐT khác, Tiki, ứng dụng/dịch vụ số.',
                'sort_order' => 68,
                'category_slugs' => ['mua-sam-truc-tuyen', 'san-thuong-mai-dien-tu', 'tiki', 'ung-dung-so-dich-vu-giai-tri'],
            ],
            [
                'slug' => 'bvb-jcb-ms-tmdt',
                'name' => 'BVBank JCB Ms. — Lazada, Shopee, Tiki',
                'description' => 'Nhóm sàn TMĐT Lazada, Shopee, Tiki của thẻ BVBank JCB Ms., dùng chung trần 100.000 điểm/tháng.',
                'sort_order' => 69,
                'category_slugs' => ['lazada', 'shopee', 'tiki'],
            ],
            [
                'slug' => 'bvb-jcb-ms-my-pham',
                'name' => 'BVBank JCB Ms. — Cửa hàng mỹ phẩm (MCC 5977)',
                'description' => 'Nhóm cửa hàng mỹ phẩm (MCC 5977) của thẻ BVBank JCB Ms. — xấp xỉ bằng danh mục Chăm sóc sắc đẹp.',
                'sort_order' => 70,
                'category_slugs' => ['cham-soc-sac-dep'],
            ],
            [
                'slug' => 'shinhan-hi-point-sieu-thi',
                'name' => 'Shinhan Hi-Point — Siêu thị, cửa hàng tiện lợi',
                'description' => 'Danh mục đặc biệt (Điểm Đặc Biệt II) của thẻ Shinhan Visa Hi-Point hạng Chuẩn: siêu thị, cửa hàng tiện lợi (MCC 5411).',
                'sort_order' => 71,
                'category_slugs' => ['sieu-thi-tien-loi', 'cua-hang-tien-loi'],
            ],
            [
                'slug' => 'shinhan-hi-point-sieu-thi-am-thuc',
                'name' => 'Shinhan Hi-Point — Siêu thị, cửa hàng tiện lợi, Ẩm thực',
                'description' => 'Danh mục đặc biệt (Điểm Đặc Biệt II) của thẻ Shinhan Visa Hi-Point hạng Vàng: siêu thị, cửa hàng tiện lợi (MCC 5411), nhà hàng ăn uống (MCC 5812, 5813, 5814).',
                'sort_order' => 72,
                'category_slugs' => ['sieu-thi-tien-loi', 'cua-hang-tien-loi', 'am-thuc-an-uong'],
            ],
            [
                'slug' => 'shinhan-hi-point-sieu-thi-am-thuc-quoc-te',
                'name' => 'Shinhan Hi-Point — Siêu thị, Ẩm thực, Quốc tế',
                'description' => 'Danh mục đặc biệt (Điểm Đặc Biệt II) của thẻ Shinhan Visa Hi-Point hạng Bạch Kim: siêu thị, cửa hàng tiện lợi (MCC 5411), nhà hàng ăn uống (MCC 5812, 5813, 5814), chi tiêu quốc tế (ngoại tệ).',
                'sort_order' => 73,
                'category_slugs' => ['sieu-thi-tien-loi', 'cua-hang-tien-loi', 'am-thuc-an-uong', 'chi-tieu-nuoc-ngoai', 'chi-tieu-nuoc-ngoai-offline'],
            ],
            [
                // Spa (MCC 7298) xấp xỉ bằng "Chăm sóc sắc đẹp" — danh mục chỉ có trên DB live,
                // DB test bỏ qua (xem vòng lặp dưới).
                'slug' => 'lpb-ultimate-tinh-hoa',
                'name' => 'LPBank JCB Ultimate — Ẩm thực, Nghỉ dưỡng, Spa (gói Trải nghiệm tinh hoa)',
                'description' => 'Nhóm 10% của gói 2 "Trải nghiệm tinh hoa" thẻ LPBank JCB Ultimate, dùng chung trần 800.000đ/kỳ sao kê: ẩm thực (MCC 5812–5814), nghỉ dưỡng (khách sạn/resort 3501–3839, 7011), spa (7298, xấp xỉ bằng Chăm sóc sắc đẹp).',
                'sort_order' => 74,
                'category_slugs' => ['am-thuc-an-uong', 'khach-san-luu-tru', 'cham-soc-sac-dep'],
            ],
            [
                // Một thành viên (spa/làm đẹp MCC 7297, 7298) — danh mục chỉ có trên DB live,
                // nên rule phải đi qua combo. Dùng cho SeABank Visa Signature, SeALady Cashback.
                'slug' => 'combo-cham-soc-sac-dep',
                'name' => 'Chăm sóc sắc đẹp (spa, massage, làm đẹp)',
                'description' => 'Spa, massage, chăm sóc sắc đẹp (MCC 7297, 7298). Combo một danh mục để mẫu thẻ dùng được danh mục Chăm sóc sắc đẹp.',
                'sort_order' => 75,
                'category_slugs' => ['cham-soc-sac-dep'],
            ],
        ];

        foreach ($definition as $row) {
            $slug = $row['slug'];
            $categorySlugs = $row['category_slugs'];
            unset($row['slug'], $row['category_slugs']);

            $combo = CategoryCombo::updateOrCreate(
                [
                    'scope' => CategoryCombo::SCOPE_SYSTEM,
                    'owner_user_id' => CategoryCombo::SYSTEM_OWNER_ID,
                    'slug' => $slug,
                ],
                $row
            );

            $existingIds = $combo->items()->pluck('category_id')->all();
            $already = array_flip(array_map('intval', $existingIds));
            $sortOrder = count($existingIds);

            foreach ($categorySlugs as $categorySlug) {
                // Danh mục có thể thiếu ở DB test (bộ seed gốc) ⇒ bỏ qua.
                $category = $categories[$categorySlug] ?? Category::query()
                    ->where('scope', Category::SCOPE_SYSTEM)
                    ->where('owner_user_id', Category::SYSTEM_OWNER_ID)
                    ->where('slug', $categorySlug)
                    ->first();

                if ($category === null || isset($already[(int) $category->id])) {
                    continue;
                }

                CategoryComboItem::create([
                    'combo_id' => $combo->id,
                    'category_id' => $category->id,
                    'sort_order' => $sortOrder++,
                ]);
            }

            $combos[$slug] = $combo;
        }

        return $combos;
    }

    /**
     * Các chính sách hệ thống cho thẻ hoàn tiền phổ biến 2025–2026.
     *
     * ---------------------------------------------------------------------------
     * NGUYÊN TẮC CẤU HÌNH (xem docs/CREDIT_CARD_NEW_TEMPLATES_RESEARCH_REPORT.md)
     * ---------------------------------------------------------------------------
     * - Chỉ tạo cho sản phẩm có tài liệu CHÍNH THỨC (trang chủ / T&C / quy định
     *   hoàn tiền) của ngân hàng, đối chiếu 12/10/2026. Tên & mạng lưới lấy theo
     *   sản phẩm chính thức (nhiều nơi lệch với tên định danh yêu cầu, vd. VPBank
     *   Flex là MASTERCARD chứ không phải Visa).
     * - KHÔNG tạo template cho "VPBank Reward Visa" (không có sản phẩm Visa chính
     *   thức) và "Shinhan Cashback Visa" (3 hạng, T&C xung đột tỷ lệ nền, ưu đãi
     *   cuối tuần không cấu hình được) — xem báo cáo ở docs/.
     * - Chương trình ĐIỂM/XU (1 điểm/xu ≈ 1đ) được mô hình hoá như phần trăm hoàn
     *   tiền (tiền lệ VIB Max Card Visa / One Card), ghi rõ trong `description`.
     * - Ưu tiên trỏ danh mục hệ thống CÓ SẴN trong bộ seed để DB test (mới) và DB
     *   live đều khớp. Chỉ tạo combo (xem `seedResearchedCombos`) khi nhiều danh
     *   mục chia sẻ CHUNG một trần, không thể biểu diễn bằng trần từng danh mục.
     *
     * @param  array<string, Bank>  $banks  (slug ⇒ Bank)
     * @param  array<string, Category>  $categories  (slug ⇒ Category)
     * @param  array<string, CategoryCombo>  $combos  (combo slug ⇒ CategoryCombo)
     *
     * Public để lệnh `credit-card:seed-templates` gọi riêng (kèm `$onlySlugs`) trên DB đang chạy.
     */
    public function seedResearchedTemplates(array $banks, array $categories, array $combos): void
    {

        $plans = [
            // -----------------------------------------------------------------
            // SACOMBANK VISA PLATINUM CASHBACK
            // -----------------------------------------------------------------
            // Nguồn: "Quy định hoàn tiền thẻ SACOMBANK Visa Bạch Kim Hoàn Tiền"
            // (PDF chính thức). Siêu thị & cửa hàng tiện lợi 6,8%, Di chuyển 16,8%,
            // giao dịch khác 0,39% "không giới hạn"; trần CHUNG nhóm ưu đãi
            // 680.000đ/kỳ TBGD; mỗi giao dịch từ 100.000đ trở lên mới được hoàn.
            // "Cửa hàng tiện lợi" là danh mục riêng ở DB live (cua-hang-tien-loi)
            // nhưng KHÔNG có trong bộ seed gốc ⇒ gộp vào sieu-thi-tien-loi.
            [
                'slug' => 'sacombank-visa-platinum-cashback',
                'name' => 'Sacombank Visa Platinum Cashback',
                'sort_order' => 50,
                'bank' => 'stb',
                'match' => 'platinum cashback',
                'description' => 'SACOMBANK Visa Bạch Kim Hoàn Tiền: Siêu thị & cửa hàng tiện lợi 6,8%, Di chuyển 16,8%, giao dịch khác 0,39% (không giới hạn); trần chung nhóm ưu đãi 680.000đ/kỳ sao kê; giao dịch từ 100.000đ trở lên mới được hoàn.',
                'tiers' => [
                    [
                        'name' => 'Toàn bộ chi tiêu hợp lệ',
                        'min' => 0,
                        'max' => null,
                        // Trần CHUNG 680.000đ cho nhóm ưu đãi (Siêu thị + Di chuyển);
                        // nền 0,39% đặt cờ counts_cap=false ⇒ không bị trừ vào trần này
                        // (đúng nghĩa "0,39% không giới hạn" của quy định chính thức).
                        'cap' => '680000.00',
                        'fallback' => [
                            'percent' => '0.390',
                            'counts_cap' => false,
                            'min_tx' => 100000,
                        ],
                        'rules' => [
                            ['category' => 'sieu-thi-tien-loi', 'percent' => '6.800', 'min_tx' => 100000, 'counts_cap' => true],
                            ['category' => 'goi-xe-di-chuyen', 'percent' => '16.800', 'min_tx' => 100000, 'counts_cap' => true],
                        ],
                    ],
                ],
            ],
            // -----------------------------------------------------------------
            // SACOMBANK PLATINUM AMERICAN EXPRESS
            // -----------------------------------------------------------------
            // Nguồn: trang chính thức Sacombank (12/10/2026). Vé máy bay, khách
            // sạn, đại lý du lịch 20%; TBCNT nước ngoài 10%; giao dịch trực tuyến
            // nước ngoài 5%; các giao dịch khác 0,5%; tối đa 1.000.000đ/kỳ TBGD
            // (trần ĐÁNH TRÊN TẤT CẢ, kể cả nền). Nước ngoài tách kênh bằng danh
            // mục: Offline (TBCNT) 10%, Online 5%.
            [
                'slug' => 'sacombank-platinum-amex',
                'name' => 'Sacombank Platinum American Express',
                'sort_order' => 51,
                'bank' => 'stb',
                'match' => 'platinum american express',
                'description' => 'SACOMBANK Platinum American Express: Vé máy bay, khách sạn, đại lý du lịch 20%; giao dịch tại TBCNT nước ngoài (Chi tiêu nước ngoài Offline) 10%; giao dịch trực tuyến nước ngoài (Chi tiêu nước ngoài Online) 5%; giao dịch khác 0,5%; tối đa 1.000.000đ/kỳ sao kê.',
                'tiers' => [
                    [
                        'name' => 'Toàn bộ chi tiêu hợp lệ',
                        'min' => 0,
                        'max' => null,
                        'cap' => '1000000.00',
                        'fallback' => [
                            'percent' => '0.500',
                            'counts_cap' => true,
                        ],
                        'rules' => [
                            ['category' => 've-may-bay-du-lich', 'percent' => '20.000', 'counts_cap' => true],
                            ['category' => 'khach-san-luu-tru', 'percent' => '20.000', 'counts_cap' => true],
                            ['category' => 'chi-tieu-nuoc-ngoai-offline', 'percent' => '10.000', 'counts_cap' => true],
                            ['category' => 'chi-tieu-nuoc-ngoai', 'percent' => '5.000', 'counts_cap' => true],
                        ],
                    ],
                ],
            ],
            // -----------------------------------------------------------------
            // MB JCB PLATINUM
            // -----------------------------------------------------------------
            // Nguồn: MB "Thể lệ hoàn tiền thẻ MB JCB Platinum" (file đính kèm hồ sơ MCC,
            // áp dụng thẻ kích hoạt từ 01/11/2025; có cập nhật giao dịch Shopee từ
            // 12/08/2026). Hoàn 10% mua sắm online: Shopee (merchant_name chứa "SHOPEE",
            // trừ MCC 5462/5811–5814/4900, ShopeeFood/ShopeeMart) khi doanh số Shopee
            // trong kỳ sao kê ≥ 2 triệu; TikTok Shop (MCC 5399) khi doanh số TikTok Shop
            // ≥ 2 triệu. Tổng tối đa 500.000đ/kỳ cho cả 2. Chi tiêu khác: không hoàn.
            // Ngưỡng 2 triệu theo TỪNG sàn ⇒ `from` của rule (engine tính hồi tố: đạt
            // ngưỡng thì cả doanh số sàn đó được 10%).
            // (Bản seed 12/10/2026 dùng nhầm chương trình cũ "Ẩm thực & siêu thị Nhật";
            // DB đang chạy sửa bằng migration 2026_11_21_000006.)
            [
                'slug' => 'mb-jcb-platinum',
                'name' => 'MB JCB Platinum',
                'sort_order' => 52,
                'bank' => 'mb',
                'match' => 'jcb platinum',
                'description' => 'MB JCB Platinum (thể lệ hoàn tiền cho thẻ kích hoạt từ 01/11/2025): hoàn 10% mua sắm tại Shopee khi doanh số Shopee trong kỳ sao kê từ 2.000.000đ, 10% tại TikTok Shop (MCC 5399) khi doanh số TikTok Shop từ 2.000.000đ; tối đa 500.000đ/kỳ cho cả hai. Không hoàn ShopeeFood, ShopeeMart, nạp tiền, hoá đơn, vé, quảng cáo. Chi tiêu khác không hoàn.',
                'tiers' => [
                    [
                        'name' => 'Toàn bộ chi tiêu hợp lệ',
                        'min' => 0,
                        'max' => null,
                        'cap' => '500000.00',
                        'fallback' => [
                            'percent' => '0.000',
                            'counts_cap' => false,
                        ],
                        'rules' => [
                            // Trần từng sàn = trần bậc 500k (26/11/2026: hiển thị đúng, không để "không trần").
                            ['category' => 'shopee', 'percent' => '10.000', 'from' => '2000000.00', 'cap_cat' => '500000.00', 'counts_cap' => true],
                            ['category' => 'tiktok', 'percent' => '10.000', 'from' => '2000000.00', 'cap_cat' => '500000.00', 'counts_cap' => true],
                        ],
                    ],
                ],
            ],
            // -----------------------------------------------------------------
            // UOB ONE CREDIT CARD
            // -----------------------------------------------------------------
            // Nguồn: trang chính thức UOB (12/10/2026). Chương trình ĐIỂM THƯỞNG
            // đổi sang tiền hoàn: 10% Grab & di chuyển mặt đất; 5% gói đăng ký định
            // kỳ (Apple Music, Spotify, LinkedIn...); 3% bảo hiểm; 2% mua sắm tại
            // trung tâm thương mại & chuỗi thời trang; 0,3% cho mọi chi tiêu khác.
            // Trần 600.000 Điểm Thưởng/tháng áp cho 4 nhóm ưu đãi. Mạng lưới có cả
            // BIN Visa & Mastercard ⇒ chưa xác nhận network. Tỷ lệ quy đổi điểm→đ
            // CHƯA XÁC MINH (giả định 1 điểm = 1đ để đặt trần).
            [
                'slug' => 'uob-one',
                'name' => 'UOB One',
                'sort_order' => 53,
                'bank' => 'uob',
                'match' => 'uob one',
                'description' => 'UOB One (chương trình điểm Thưởng, quy đổi hoàn tiền): 10% Grab & di chuyển mặt đất, 5% gói đăng ký định kỳ (Apple Music, Spotify, LinkedIn...), 3% bảo hiểm, 2% mua sắm (trung tâm thương mại & chuỗi thời trang), còn lại 0,3% (không giới hạn); trần 4 nhóm ưu đãi 600.000 Điểm Thưởng/tháng. Mạng lưới Visa/Mastercard chưa xác nhận; tỷ lệ quy đổi điểm giả định 1:1.',
                'tiers' => [
                    [
                        'name' => 'Toàn bộ chi tiêu hợp lệ',
                        'min' => 0,
                        'max' => null,
                        'cap' => '600000.00',
                        'fallback' => [
                            'percent' => '0.300',
                            'counts_cap' => false,
                        ],
                        'rules' => [
                            ['category' => 'goi-xe-di-chuyen', 'percent' => '10.000', 'counts_cap' => true],
                            ['category' => 'ung-dung-so-dich-vu-giai-tri', 'percent' => '5.000', 'counts_cap' => true],
                            ['category' => 'bao-hiem', 'percent' => '3.000', 'counts_cap' => true],
                            ['category' => 'thoi-trang', 'percent' => '2.000', 'counts_cap' => true],
                        ],
                    ],
                ],
            ],
            // -----------------------------------------------------------------
            // VPBANK FLEX MASTERCARD
            // -----------------------------------------------------------------
            // Nguồn: trang chính thức VPBank (12/10/2026). Sản phẩm chính thức là
            // MASTERCARD (không phải Visa như tên định danh yêu cầu). Tích ĐIỂM
            // LynkiD: chọn 1 trong 4 nhóm → 8% điểm, trần 500.000đ/tháng; yêu cầu
            // tổng doanh số thanh toán thẻ tín dụng ≥2.000.000đ/kỳ, dưới ngưỡng
            // không có điểm nhóm. Cấu hình mặc định group = Ăn uống (admin đổi
            // theo nhóm khách đăng ký). Ngoài nhóm chưa được công bố ⇒ 0%.
            [
                'slug' => 'vpbank-flex',
                'name' => 'VPBank Flex Mastercard',
                'sort_order' => 54,
                'bank' => 'vpb',
                'match' => 'flex',
                'description' => 'VPBank Flex Mastercard (mạng lưới Mastercard; điểm LynkiD quy đổi 1:1): 8% điểm cho 1 trong 4 nhóm được chọn (mặc định: Ăn uống), trần 500.000đ/tháng; cần tổng doanh số thanh toán tín dụng ≥2.000.000đ/kỳ; ngoài nhóm 0% (chưa công bố).',
                'tiers' => [
                    [
                        'name' => 'Bậc 1 – Dưới 2 triệu',
                        'min' => 0,
                        'max' => 2000000,
                        'cap' => null,
                        'fallback' => [
                            'percent' => '0.000',
                            'counts_cap' => false,
                        ],
                        'rules' => [],
                    ],
                    [
                        'name' => 'Bậc 2 – Từ 2 triệu',
                        'min' => 2000000,
                        'max' => null,
                        'cap' => '500000.00',
                        'fallback' => [
                            'percent' => '0.000',
                            'counts_cap' => false,
                        ],
                        'rules' => [
                            ['category' => 'am-thuc-an-uong', 'percent' => '8.000', 'counts_cap' => true],
                        ],
                    ],
                ],
            ],
            // -----------------------------------------------------------------
            // SHINHAN 365 CASHBACK PLATINUM
            // -----------------------------------------------------------------
            // Nguồn: trang & T&C chính thức Shinhan (12/10/2026). Sản phẩm chính
            // thức là MASTERCARD (không phải Visa như tên định danh yêu cầu).
            // Siêu thị/tạp hóa 10% và chi tiêu nước ngoài 3% đều tính trên kênh
            // POS; nền 0,4% cho mọi chi tiêu; cần tổng chi tiêu ≥3.000.000đ/kỳ;
            // trần 400.000đ (siêu thị) & 200.000đ (nước ngoài). Nước ngoài chỉ kênh
            // POS ⇒ danh mục Chi tiêu nước ngoài Offline; siêu thị POS không có
            // engine flag ⇒ ghi chú, online có thể được tính nhầm.
            [
                'slug' => 'shinhan-365-cashback-platinum',
                'name' => 'Shinhan 365 Cashback Platinum',
                'sort_order' => 55,
                'bank' => 'shbvn',
                // "365" (không phải "365 cashback"): thẻ hay đặt tên tắt "Shinhan MC CB 365".
                'match' => '365',
                'description' => 'Shinhan 365 Cashback Platinum (mạng lưới Mastercard): Siêu thị/tạp hóa 10% (POS), chi tiêu nước ngoài 3% (POS), còn lại 0,4%; ưu đãi cần tổng chi tiêu ≥3.000.000đ/kỳ; trần 400.000đ (siêu thị) & 200.000đ (nước ngoài).',
                'tiers' => [
                    [
                        'name' => 'Bậc 1 – Dưới 3 triệu',
                        'min' => 0,
                        'max' => 3000000,
                        'cap' => null,
                        'fallback' => [
                            'percent' => '0.400',
                            'counts_cap' => false,
                        ],
                        'rules' => [],
                    ],
                    [
                        'name' => 'Bậc 2 – Từ 3 triệu',
                        'min' => 3000000,
                        'max' => null,
                        'cap' => '400000.00',
                        'fallback' => [
                            'percent' => '0.400',
                            'counts_cap' => false,
                        ],
                        'rules' => [
                            ['category' => 'sieu-thi-tien-loi', 'percent' => '10.000', 'counts_cap' => true],
                            ['category' => 'chi-tieu-nuoc-ngoai-offline', 'percent' => '3.000', 'counts_cap' => false, 'cap_cat' => 200000],
                        ],
                    ],
                ],
            ],
            // -----------------------------------------------------------------
            // SHINHAN MYLIFE VISA – BẠCH KIM
            // -----------------------------------------------------------------
            // Nguồn: trang & T&C chính thức Shinhan (12/10/2026). Chương trình
            // ĐIỂM my point (1 điểm = 1đ, tiền lệ quy đổi chính thức): 10% điểm
            // cho Di chuyển, Siêu thị & cửa hàng tiện lợi, Ăn uống, Giải trí;
            // 0,4% điểm cho phần còn lại; cần tổng chi tiêu ≥3.000.000đ/kỳ;
            // trần 300.000đ/nhóm, tối đa 1.200.000đ/kỳ. "Giải trí" xấp xỉ danh
            // mục ung-dung-so-dich-vu-giai-tri (theo MCC gần nhất).
            [
                'slug' => 'shinhan-mylife-visa-bach-kim',
                'name' => 'Shinhan MyLife Visa - Bạch Kim',
                'sort_order' => 56,
                'bank' => 'shbvn',
                'match' => 'mylife',
                'description' => 'Shinhan MyLife Platinum (mạng lưới Visa; điểm my point 1:1): 10% điểm cho Di chuyển, Siêu thị & cửa hàng tiện lợi, Ăn uống, Giải trí; 0,4% điểm còn lại; cần tổng chi tiêu ≥3.000.000đ/kỳ; trần 300.000đ/nhóm, tối đa 1.200.000đ/kỳ.',
                'tiers' => [
                    [
                        'name' => 'Bậc 1 – Dưới 3 triệu',
                        'min' => 0,
                        'max' => 3000000,
                        'cap' => null,
                        'fallback' => [
                            'percent' => '0.400',
                            'counts_cap' => false,
                        ],
                        'rules' => [],
                    ],
                    [
                        'name' => 'Bậc 2 – Từ 3 triệu',
                        'min' => 3000000,
                        'max' => null,
                        'cap' => null,
                        'fallback' => [
                            'percent' => '0.400',
                            'counts_cap' => false,
                        ],
                        'rules' => [
                            ['category' => 'goi-xe-di-chuyen', 'percent' => '10.000', 'cap_cat' => 300000],
                            ['category' => 'sieu-thi-tien-loi', 'percent' => '10.000', 'cap_cat' => 300000],
                            ['category' => 'am-thuc-an-uong', 'percent' => '10.000', 'cap_cat' => 300000],
                            ['category' => 'ung-dung-so-dich-vu-giai-tri', 'percent' => '10.000', 'cap_cat' => 300000],
                        ],
                    ],
                ],
            ],
            // -----------------------------------------------------------------
            // CAKE 2IN1 – GÓI PREMIUM
            // -----------------------------------------------------------------
            // Nguồn: trang & T&C chính thức Cake by VPBank (12/10/2026). Sản phẩm
            // là Visa Signature (không phải Mastercard như tên định danh yêu cầu).
            // Thẻ 2-trong-1: chọn 1 trong 3 nhóm → 20%: Giáo dục, Đồ điện tử/điện
            // máy, Du lịch–khách sạn–hàng không; trần 200.000đ/giao dịch; trần/kỳ
            // theo hạng: 2M / 5M / 10M (hạng CASA không mô hình được bằng bậc chi
            // tiêu); cần tổng chi tiêu ≥20.000.000đ/kỳ. Cấu hình mặc định nhóm
            // Giáo dục, trần 2.000.000đ (hạng thấp nhất).
            [
                'slug' => 'cake-2in1-premium',
                'name' => 'Thẻ Cake 2in1 – Gói Premium',
                'sort_order' => 57,
                'bank' => 'cakevpb',
                'match' => 'cake 2in1',
                'description' => 'Thẻ Cake 2in1 – Gói Premium (Visa Signature): 20% cho 1 trong 3 nhóm được chọn (mặc định: Giáo dục; Đồ điện tử/điện máy; Du lịch–khách sạn–hàng không), trần 200.000đ/giao dịch, trần 2.000.000đ/kỳ (hạng thấp nhất, hạng CASA không mô hình được); cần tổng chi tiêu ≥20.000.000đ/kỳ; ngoài nhóm 0%.',
                'tiers' => [
                    [
                        'name' => 'Bậc 1 – Dưới 20 triệu',
                        'min' => 0,
                        'max' => 20000000,
                        'cap' => null,
                        'fallback' => [
                            'percent' => '0.000',
                            'counts_cap' => false,
                        ],
                        'rules' => [],
                    ],
                    [
                        'name' => 'Bậc 2 – Từ 20 triệu',
                        'min' => 20000000,
                        'max' => null,
                        'cap' => '2000000.00',
                        'fallback' => [
                            'percent' => '0.000',
                            'counts_cap' => false,
                        ],
                        'rules' => [
                            ['category' => 'giao-duc-hoc-phi', 'percent' => '20.000', 'cap_tx' => 200000, 'counts_cap' => true],
                        ],
                    ],
                ],
            ],
            // -----------------------------------------------------------------
            // VPBANK S REWARDS MASTERCARD
            // -----------------------------------------------------------------
            // Nguồn: "Thể lệ ưu đãi tính năng dành cho chủ thẻ tín dụng VPBank S
            // Rewards Mastercard" (PDF chính thức; BIN 52439439; thời gian
            // 05/01/2026–05/01/2027; chương trình Xu Shopee). Shopee & ShopeeFood
            // 12% (xác định theo MID, KHÔNG theo MCC) trần 400.000 xu/kỳ; nhóm
            // Siêu thị + Ăn uống + Di chuyển 4% với trần CHUNG 200.000 xu/kỳ
            // (3 danh mục dùng combo `vpb-s-rewards-uu-dai` để chia sẻ chung
            // một trần); còn lại 0,1% không giới hạn. Điều kiện: tổng chi tiêu
            // ≥5.000.000đ/kỳ sao kê — dưới ngưỡng KHÔNG hoàn. 1 xu ≈ 1đ.
            // "Shopee/ShopeeFood theo MID" không có MCC ⇒ xấp xỉ danh mục
            // `shopee`. Loại trừ theo nguồn: mã hoàn tiền khác, giao dịch
            // VPBank NEO (không cấu hình được bằng engine).
            [
                'slug' => 'vpbank-s-rewards-mastercard',
                'name' => 'VPBank S Rewards Mastercard',
                'sort_order' => 58,
                'bank' => 'vpb',
                'match' => 's rewards',
                'description' => 'VPBank S Rewards Mastercard (BIN 52439439; chương trình Xu Shopee 2026): Shopee & ShopeeFood 12% (trần 400.000 xu/kỳ), Siêu thị + Ăn uống + Di chuyển 4% (trần chung 200.000 xu/kỳ), còn lại 0,1% (không giới hạn); cần tổng chi tiêu ≥5.000.000đ/kỳ; 1 xu ≈ 1đ.',
                'tiers' => [
                    [
                        'name' => 'Bậc 1 – Dưới 5 triệu',
                        'min' => 0,
                        'max' => 5000000,
                        'cap' => null,
                        'fallback' => [
                            'percent' => '0.000',
                            'counts_cap' => false,
                        ],
                        'rules' => [],
                    ],
                    [
                        'name' => 'Bậc 2 – Từ 5 triệu',
                        'min' => 5000000,
                        'max' => null,
                        'cap' => null,
                        'fallback' => [
                            'percent' => '0.100',
                            'counts_cap' => false,
                        ],
                        'rules' => [
                            ['category' => 'shopee', 'percent' => '12.000', 'cap_cat' => 400000, 'counts_cap' => true],
                            ['combo' => 'vpb-s-rewards-uu-dai', 'percent' => '4.000', 'cap_cat' => 200000, 'counts_cap' => true],
                        ],
                    ],
                ],
            ],
            // -----------------------------------------------------------------
            // HSBC CASH BACK
            // -----------------------------------------------------------------
            // Nguồn: "Điều khoản và Điều kiện của Thẻ tín dụng HSBC Cash Back"
            // (hiệu lực 06/03/2026), Phụ lục — Tỷ lệ và hạn mức hoàn tiền. Siêu
            // thị, cửa hàng bách hóa (MCC 5411, 4121) 6%, hoàn thêm 2% (tổng 8%)
            // khi có Tài khoản Nhận Lương + Giao dịch Lương Chuyển Khoản Hợp Lệ từ
            // 10.000.000đ/tháng, trần 200.000đ/tháng; Giáo dục 1% và Chăm sóc sức
            // khỏe 1% (không giới hạn); giao dịch khác 0,3%.
            // Blueprint mô hình hoá phần tỷ lệ theo danh mục; hồ sơ MCC chi tiết
            // (mã ngành hàng) do migration dữ liệu tạo. Trần tính theo THÁNG DƯƠNG
            // LỊCH, engine tính theo kỳ sao kê ⇒ ghi chú. "Cửa hàng bách hóa" gộp
            // về danh mục `sieu-thi-tien-loi` (bộ seed gốc).
            [
                'slug' => 'hsbc-cash-back',
                'name' => 'HSBC Cash Back',
                'sort_order' => 59,
                'bank' => 'hsbc',
                'match' => 'cash back',
                'description' => 'HSBC Cash Back: Siêu thị, cửa hàng bách hóa (MCC 5411, 4121) 6% — hoàn thêm 2% (tổng 8%) khi có Tài khoản Nhận Lương và Giao dịch Lương Chuyển Khoản Hợp Lệ từ 10.000.000đ/tháng, trần 200.000đ/tháng; Giáo dục (8211, 8220, 8241, 8244, 8249, 8299, 8351) 1% và Chăm sóc sức khỏe (5047, 5122, 5912, 8011, 8021, 8041, 8042, 8043, 8049, 8050, 8062, 8071, 8099) 1%, không giới hạn; giao dịch khác 0,3%.',
                'tiers' => [
                    [
                        'name' => 'Toàn bộ chi tiêu hợp lệ',
                        'min' => 0,
                        'max' => null,
                        'cap' => null,
                        // Sửa 22/11/2026: "Chăm sóc sức khỏe" thay cho Bảo hiểm; giao dịch khác 0,3%
                        // theo thể lệ (trước ghi nhầm 0,5%). Bộ seed gốc không có "Nhà thuốc" ⇒ dùng
                        // Y tế & Bệnh viện (gồm nhà thuốc); DB đang chạy thêm rule Nhà thuốc
                        // (migration 2026_11_22_000003).
                        'fallback' => [
                            'percent' => '0.300',
                            'counts_cap' => false,
                        ],
                        'rules' => [
                            ['category' => 'sieu-thi-tien-loi', 'percent' => '6.000', 'cap_cat' => 200000],
                            ['category' => 'y-te-benh-vien', 'percent' => '1.000'],
                            ['category' => 'giao-duc-hoc-phi', 'percent' => '1.000'],
                        ],
                    ],
                ],
            ],
            // -----------------------------------------------------------------
            // BIDV VISA CASHBACK 360
            // -----------------------------------------------------------------
            // Nguồn: BIDV "PHỤ LỤC 02 – Thể lệ chương trình tích lũy và đổi điểm
            // thưởng Loyalty năm 2026" (KH cá nhân, tích điểm từ 01/07/2026).
            // Sản phẩm Visa Cashback 360 (PVC0016, PVC0051, PVC0018). Siêu thị
            // (MCC 5411): 2% (20 điểm/1.000đ) khi doanh số siêu thị trong tháng
            // 0–10 triệu, 10% (100 điểm/1.000đ) khi trên 10 triệu; Y tế/sức khỏe
            // (8062,8050,8099,8021,8042,8071) 2%; Giáo dục (8244,8351,8220,8211,
            // 8299,8249,8241) 2%. Trần 300.000 điểm/nhóm/tháng; tổng trần/tháng:
            // Private/Elite 600.000đ, còn lại 500.000đ (cấu hình mức phổ biến
            // 500.000đ). 1 điểm ≈ 1đ.
            [
                'slug' => 'bidv-visa-cashback-360',
                'name' => 'BIDV Visa Cashback 360',
                'sort_order' => 60,
                'bank' => 'bidv',
                'match' => 'cashback 360',
                'description' => 'BIDV Visa Cashback 360 (chương trình Loyalty 2026, giai đoạn 2): Siêu thị 2% (doanh số siêu thị 0–10 triệu/tháng) hoặc 10% (trên 10 triệu/tháng), Y tế 2%, Giáo dục 2%; trần 300.000 điểm/nhóm/tháng, tổng trần/kỳ 500.000đ (Private/Elite 600.000đ); điểm ≈ 1đ.',
                'tiers' => [
                    [
                        'name' => 'Toàn bộ chi tiêu hợp lệ',
                        'min' => 0,
                        'max' => null,
                        'cap' => '500000.00',
                        'fallback' => [
                            'percent' => '0.000',
                            'counts_cap' => false,
                        ],
                        'rules' => [
                            ['category' => 'sieu-thi-tien-loi', 'from' => 0, 'to' => 10000000, 'percent' => '2.000', 'cap_cat' => 300000, 'counts_cap' => true],
                            ['category' => 'sieu-thi-tien-loi', 'from' => 10000000, 'to' => null, 'percent' => '10.000', 'cap_cat' => 300000, 'counts_cap' => true],
                            ['category' => 'y-te-benh-vien', 'percent' => '2.000', 'cap_cat' => 300000, 'counts_cap' => true],
                            ['category' => 'giao-duc-hoc-phi', 'percent' => '2.000', 'cap_cat' => 300000, 'counts_cap' => true],
                        ],
                    ],
                ],
            ],
            // -----------------------------------------------------------------
            // TPBANK EVO
            // -----------------------------------------------------------------
            // Nguồn: "Chương trình hoàn tiền cho khách hàng cá nhân là chủ thẻ
            // thẻ tín dụng quốc tế TPBank EVO Card" (áp dụng từ 21/10/2025; BIN
            // 498796). Hoàn tiền cho chi tiêu TRỰC TUYẾN (transaction type 680 +
            // card data input mode = e-commerce) theo tổng chi tiêu/kỳ: <10tr 1%,
            // 10–30tr 5%, ≥30tr 10%; trần 500.000đ/KH/thẻ chính/kỳ. Loại trừ
            // giao dịch ví điện tử/cổng thanh toán (AIRPAY, MOMO, VNPAY, ZALOPAY)
            // và MCC 6211, 4829, 6051, 4900, 6011, 7311, 5968, 7801, 7995.
            // "Trực tuyến" là tiêu chí KÊNH, engine không có cờ ⇒ xấp xỉ bằng
            // combo danh mục TMĐT `tpb-evo-online` (ghi chú CHƯA HỖ TRỢ chính xác).
            [
                'slug' => 'tpb-evo',
                'name' => 'TPBank EVO',
                'sort_order' => 61,
                'bank' => 'tpb',
                'match' => 'evo',
                'description' => 'TPBank EVO: hoàn tiền chi tiêu trực tuyến 1% (<10 triệu/kỳ), 5% (10–30 triệu/kỳ), 10% (≥30 triệu/kỳ); trần 500.000đ/kỳ. "Trực tuyến" xấp xỉ bằng nhóm danh mục TMĐT (engine không có cờ kênh).',
                'tiers' => [
                    [
                        'name' => 'Bậc 1 – Dưới 10 triệu',
                        'min' => 0,
                        'max' => 10000000,
                        'cap' => '500000.00',
                        'fallback' => [
                            'percent' => '0.000',
                            'counts_cap' => false,
                        ],
                        'rules' => [
                            ['combo' => 'tpb-evo-online', 'percent' => '1.000', 'counts_cap' => true],
                        ],
                    ],
                    [
                        'name' => 'Bậc 2 – Từ 10 đến 30 triệu',
                        'min' => 10000000,
                        'max' => 30000000,
                        'cap' => '500000.00',
                        'fallback' => [
                            'percent' => '0.000',
                            'counts_cap' => false,
                        ],
                        'rules' => [
                            ['combo' => 'tpb-evo-online', 'percent' => '5.000', 'counts_cap' => true],
                        ],
                    ],
                    [
                        'name' => 'Bậc 3 – Từ 30 triệu',
                        'min' => 30000000,
                        'max' => null,
                        'cap' => '500000.00',
                        'fallback' => [
                            'percent' => '0.000',
                            'counts_cap' => false,
                        ],
                        'rules' => [
                            ['combo' => 'tpb-evo-online', 'percent' => '10.000', 'counts_cap' => true],
                        ],
                    ],
                ],
            ],
            // -----------------------------------------------------------------
            // VIB ONLINE PLUS 2IN1
            // -----------------------------------------------------------------
            // Nguồn: "Chương trình Điểm thưởng/hoàn tiền thẻ tín dụng VIB", mục
            // 2.6 (Online Plus 2in1), trang vib.com.vn/the-tin-dung/diem-thuong-
            // hoan-tien. 5% điểm cho chi tiêu TRỰC TUYẾN NƯỚC NGOÀI (ngoại tệ);
            // 3% điểm cho chi tiêu trực tuyến còn lại; 0,1% điểm cho chi tiêu
            // còn lại; trần 600.000 điểm/kỳ sao kê (giao dịch đặc biệt 300.000).
            // Điểm 1:1. "Trực tuyến" theo KÊNH ⇒ xấp xỉ combo `vib-online` (3%)
            // và danh mục `chi-tieu-nuoc-ngoai` (5%). KHÔNG bật product_name.
            [
                'slug' => 'vib-online-plus-2in1',
                'name' => 'VIB Online Plus 2in1',
                'sort_order' => 62,
                'bank' => 'vib',
                'match' => 'online plus 2in1',
                'description' => 'VIB Online Plus 2in1: 5% điểm chi tiêu trực tuyến nước ngoài, 3% điểm chi tiêu trực tuyến còn lại, 0,1% cho phần còn lại; trần 600.000 điểm/kỳ (điểm 1:1). "Trực tuyến" xấp xỉ bằng nhóm danh mục TMĐT.',
                'tiers' => [
                    [
                        'name' => 'Toàn bộ chi tiêu hợp lệ',
                        'min' => 0,
                        'max' => null,
                        'cap' => '600000.00',
                        'fallback' => [
                            'percent' => '0.100',
                            'counts_cap' => true,
                        ],
                        'rules' => [
                            ['category' => 'chi-tieu-nuoc-ngoai', 'percent' => '5.000', 'counts_cap' => true],
                            ['combo' => 'vib-online', 'percent' => '3.000', 'counts_cap' => true],
                        ],
                    ],
                ],
            ],
            // -----------------------------------------------------------------
            // OCB JCB PLATINUM
            // -----------------------------------------------------------------
            // Nguồn: "Chương trình ưu đãi dành cho thẻ tín dụng quốc tế OCB JCB
            // Platinum" (hiệu lực 01/06/2026–31/05/2027; kỳ xét thưởng = tháng
            // dương lịch; Phụ lục A – MCC). Điều kiện: tối thiểu 7 giao dịch hợp
            // lệ/kỳ (không mô hình được bằng engine → ghi chú). Tổng chi tiêu
            // ≥30 triệu/kỳ: Sức khỏe (4119,5047,5122,5912,5975,5976,8011,8021,
            // 8031,8041,8042,8043,8049,8050,8062,8071,8099) 15% & Bảo hiểm (6300)
            // 15% (trần mỗi nhóm 300.000đ); <30 triệu/kỳ: 7% & 7% (trần 150.000đ
            // /nhóm); còn lại 0,1%; tổng trần/kỳ 1.500.000đ (≥30tr) hoặc 700.000đ.
            [
                'slug' => 'ocb-jcb-platinum',
                'name' => 'OCB JCB Platinum',
                'sort_order' => 63,
                'bank' => 'ocb',
                'match' => 'jcb platinum',
                'description' => 'OCB JCB Platinum: cần ≥7 giao dịch hợp lệ/kỳ. Tổng chi tiêu ≥30 triệu/kỳ: Sức khỏe 15%, Bảo hiểm 15% (trần 300.000đ/nhóm); dưới 30 triệu/kỳ: Sức khỏe 7%, Bảo hiểm 7% (trần 150.000đ/nhóm); còn lại 0,1%; tổng trần 1.500.000đ (≥30tr) hoặc 700.000đ (<30tr).',
                'tiers' => [
                    [
                        'name' => 'Bậc 1 – Dưới 30 triệu',
                        'min' => 0,
                        'max' => 30000000,
                        'cap' => '700000.00',
                        'fallback' => [
                            'percent' => '0.100',
                            'counts_cap' => true,
                        ],
                        'rules' => [
                            ['category' => 'y-te-benh-vien', 'percent' => '7.000', 'cap_cat' => 150000, 'counts_cap' => true],
                            ['category' => 'bao-hiem', 'percent' => '7.000', 'cap_cat' => 150000, 'counts_cap' => true],
                        ],
                    ],
                    [
                        'name' => 'Bậc 2 – Từ 30 triệu',
                        'min' => 30000000,
                        'max' => null,
                        'cap' => '1500000.00',
                        'fallback' => [
                            'percent' => '0.100',
                            'counts_cap' => true,
                        ],
                        'rules' => [
                            ['category' => 'y-te-benh-vien', 'percent' => '15.000', 'cap_cat' => 300000, 'counts_cap' => true],
                            ['category' => 'bao-hiem', 'percent' => '15.000', 'cap_cat' => 300000, 'counts_cap' => true],
                        ],
                    ],
                ],
            ],
            // -----------------------------------------------------------------
            // HSBC LIVE+
            // -----------------------------------------------------------------
            // Nguồn: "Terms and Conditions of HSBC Live+ Credit Card" (HSBC Bank
            // Vietnam, hiệu lực 06/03/2026), Addendum Table 1. Ăn uống (MCC 5812,
            // 5813, 5814) và Mua sắm (5137, 5262, 5311, 5399, 5611, 5621, 5651,
            // 5655, 5661, 5691, 5948, 5977, 4812): 6%, hoàn thêm 2% (tổng 8%) khi
            // có Tài khoản Nhận Lương + Giao dịch Lương Chuyển Khoản Hợp Lệ từ
            // 10.000.000đ/tháng; MỘT trần chung 200.000đ/tháng cho cả hai nhóm.
            // Giải trí (4899, 5735, 5815, 5817, 5818, 7829, 7832, 7841): 1%, không
            // giới hạn. Giao dịch khác: 0,3%. Loại trừ: siêu thị MCC 5411, di
            // chuyển nội đô MCC 4111, MCC 6012, 7801, rút tiền mặt, ví điện tử…
            // Giới hạn mô hình: tỷ lệ 8% theo lương không có cờ dữ liệu ⇒ cấu hình
            // 6%; trần tính theo THÁNG DƯƠNG LỊCH, engine tính theo kỳ sao kê;
            // "Mua sắm" xấp xỉ bằng các danh mục mua sắm có sẵn (combo).
            [
                'slug' => 'hsbc-live-plus',
                'name' => 'HSBC Live+',
                'sort_order' => 64,
                'bank' => 'hsbc',
                'match' => 'live+',
                'description' => 'HSBC Live+: Ăn uống (MCC 5812, 5813, 5814) và Mua sắm (5137, 5262, 5311, 5399, 5611, 5621, 5651, 5655, 5661, 5691, 5948, 5977, 4812) 6% — hoàn thêm 2% (tổng 8%) khi có Tài khoản Nhận Lương và Giao dịch Lương Chuyển Khoản Hợp Lệ từ 10.000.000đ/tháng (cấu hình 6%), chung một trần 200.000đ/tháng; Giải trí (4899, 5735, 5815, 5817, 5818, 7829, 7832, 7841) 1% không giới hạn; giao dịch khác 0,3%. Loại trừ MCC 5411, 4111, 6012, 7801.',
                'tiers' => [
                    [
                        'name' => 'Toàn bộ chi tiêu hợp lệ',
                        'min' => 0,
                        'max' => null,
                        // MỘT trần chung 200.000đ cho Ăn uống + Mua sắm: đặt ở BẬC (trần
                        // `cap_cat` của combo áp theo từng danh mục, không dùng chung).
                        // Giải trí (1%) và giao dịch khác (0,3%) không giới hạn ⇒ không tính vào trần.
                        'cap' => '200000.00',
                        'fallback' => [
                            'percent' => '0.300',
                            'counts_cap' => false,
                        ],
                        'rules' => [
                            ['combo' => 'hsbc-live-plus-an-uong-mua-sam', 'percent' => '6.000', 'counts_cap' => true],
                            ['category' => 'ung-dung-so-dich-vu-giai-tri', 'percent' => '1.000', 'counts_cap' => false],
                        ],
                    ],
                ],
            ],
            // -----------------------------------------------------------------
            // ACB VISA SIGNATURE / ACB PRIVILEGE VISA SIGNATURE
            // -----------------------------------------------------------------
            // Nguồn: ACB "Thể lệ chương trình dành cho chủ thẻ tín dụng ACB
            // Privilege Visa Signature và ACB Visa Signature" (hiệu lực 01/04/2026
            // – 31/03/2027, ngân sách có hạn nên có thể kết thúc sớm). Tích điểm
            // ACB Rewards, 01 điểm = 01 VND: nhà hàng/ăn uống, vé máy bay, khách
            // sạn, đại lý du lịch 5% (50 điểm/1.000đ), tối đa 500.000 điểm/tháng;
            // chi tiêu khác 1% (10 điểm/1.000đ) không giới hạn. Áp cho cả thẻ phụ.
            // Hai hạng dùng CHUNG thể lệ tích điểm (chỉ khác phí thường niên).
            // Không có thể lệ hoàn tiền % khác còn hiệu lực cho hai hạng này.
            [
                'slug' => 'acb-visa-signature',
                'name' => 'ACB Visa Signature',
                'sort_order' => 65,
                'bank' => 'acb',
                'match' => 'visa signature',
                'description' => 'ACB Visa Signature / Privilege Visa Signature (tích điểm ACB Rewards, 1 điểm = 1đ; thể lệ 01/04/2026–31/03/2027, có thể kết thúc sớm khi hết ngân sách): Nhà hàng/ăn uống, vé máy bay, khách sạn, đại lý du lịch 5% (tối đa 500.000 điểm/tháng); chi tiêu khác 1% không giới hạn. Loại trừ MCC 4900, 5541, 5542, 6010, 6011, 7311… theo thể lệ.',
                'tiers' => [
                    [
                        'name' => 'Toàn bộ chi tiêu hợp lệ',
                        'min' => 0,
                        'max' => null,
                        // MỘT trần chung 500.000 điểm/tháng cho nhóm 5% (đặt ở BẬC); chi
                        // tiêu khác 1% không giới hạn ⇒ không tính vào trần.
                        'cap' => '500000.00',
                        'fallback' => [
                            'percent' => '1.000',
                            'counts_cap' => false,
                        ],
                        'rules' => [
                            ['combo' => 'acb-visa-signature-uu-dai', 'percent' => '5.000', 'counts_cap' => true],
                        ],
                    ],
                ],
            ],
            // -----------------------------------------------------------------
            // MB JCB CLASSIC / GOLD / MODERN YOUTH
            // -----------------------------------------------------------------
            // Nguồn: MB "Thông báo cập nhật đặc quyền bộ 03 thẻ MB JCB" (đăng
            // 02/10/2026; thẻ tín dụng áp dụng từ 09/10/2026 cho tới khi có thông
            // báo thay thế). Khi doanh số giao dịch "lĩnh vực khác" từ 500.000đ trở
            // lên: hoàn 10% dịch vụ trả phí hàng kỳ tại Google Store, Apple Billing
            // và công cụ AI (MCC 5734), tối đa 100.000đ/kỳ; hoàn 10% di chuyển tại
            // Grab, Green SM, Be Group, tối đa 100.000đ/kỳ; tổng hoàn tối đa
            // 200.000đ/kỳ sao kê. "Lĩnh vực khác" = chi tiêu ngoài hai nhóm trên,
            // trừ các MCC loại trừ. Giới hạn mô hình: điều kiện 500.000đ tính trên
            // TỔNG chi tiêu của kỳ (bậc 2); nhóm "di chuyển" xác định theo tên đơn
            // vị (MB không công bố MCC) nên xấp xỉ bằng danh mục Di chuyển.
            [
                'slug' => 'mb-jcb-classic-gold',
                'name' => 'MB JCB Gold / Classic / Modern Youth',
                'sort_order' => 66,
                'bank' => 'mb',
                'match' => 'jcb gold',
                'description' => 'MB JCB Classic/Gold/Modern Youth (từ 09/10/2026): khi doanh số lĩnh vực khác từ 500.000đ/kỳ — hoàn 10% dịch vụ trả phí hàng kỳ tại Google Store, Apple Billing, công cụ AI (MCC 5734) tối đa 100.000đ/kỳ; hoàn 10% di chuyển Grab, Green SM, Be tối đa 100.000đ/kỳ; tổng hoàn tối đa 200.000đ/kỳ sao kê.',
                'tiers' => [
                    [
                        'name' => 'Bậc 1 – Dưới 500.000đ',
                        'min' => 0,
                        'max' => 500000,
                        'cap' => null,
                        'fallback' => [
                            'percent' => '0.000',
                            'counts_cap' => false,
                        ],
                        'rules' => [],
                    ],
                    [
                        'name' => 'Bậc 2 – Từ 500.000đ',
                        'min' => 500000,
                        'max' => null,
                        'cap' => '200000.00',
                        'fallback' => [
                            'percent' => '0.000',
                            'counts_cap' => false,
                        ],
                        'rules' => [
                            ['category' => 'ung-dung-so-dich-vu-giai-tri', 'percent' => '10.000', 'cap_cat' => 100000, 'counts_cap' => true],
                            ['category' => 'goi-xe-di-chuyen', 'percent' => '10.000', 'cap_cat' => 100000, 'counts_cap' => true],
                        ],
                    ],
                ],
            ],
            // -----------------------------------------------------------------
            // TECHCOMBANK EVERYDAY
            // -----------------------------------------------------------------
            // Nguồn: Techcombank "Thể lệ Chương trình Khách hàng Thân thiết
            // Techcombank OneU" (PDF 12/09/2026; áp dụng cho thẻ Everyday 01/05/2026
            // – 31/12/2026, ngân sách có hạn) + trang sản phẩm. Tích ĐIỂM, thể lệ
            // ghi "1 điểm thưởng tương ứng 1 VNĐ": tiêu dùng online quốc tế 8%, online
            // nội địa 5% (giao dịch từ 200.000đ), trần cơ bản 500.000 điểm/tháng;
            // tổng chi tiêu hợp lệ trong tháng từ 15 triệu: thưởng thêm đúng số điểm
            // đã tích (nhân đôi), trần 500.000 điểm (15–<30 triệu) hoặc 700.000
            // điểm (từ 30 triệu). Giao dịch khác: không tích điểm.
            // Giới hạn mô hình: "online" là tiêu chí KÊNH (engine không có cờ) nên
            // xấp xỉ bằng combo chung `combo-mua-sam-truc-tuyen` (nội địa) và danh mục Chi tiêu
            // nước ngoài (quốc tế); điểm U-Point đổi thành voucher OneU nên giá trị
            // 1 điểm ≈ 1đ chỉ là quy ước tính thưởng.
            [
                'slug' => 'techcombank-everyday',
                'name' => 'Techcombank Everyday',
                'sort_order' => 67,
                'bank' => 'tcb',
                'match' => 'everyday',
                'description' => 'Techcombank Everyday (điểm 1:1, thể lệ 01/05/2026–31/12/2026, có thể kết thúc sớm): online nội địa 5%, online quốc tế 8% cho giao dịch từ 200.000đ; tổng chi tiêu hợp lệ ≥15 triệu/tháng thưởng thêm gấp đôi (10%/16%). Trần 500.000 điểm/tháng (700.000 khi ≥30 triệu). "Online" xấp xỉ bằng nhóm danh mục TMĐT/nước ngoài.',
                'tiers' => [
                    [
                        'name' => 'Bậc 1 – Dưới 15 triệu',
                        'min' => 0,
                        'max' => 15000000,
                        'cap' => '500000.00',
                        'fallback' => [
                            'percent' => '0.000',
                            'counts_cap' => false,
                        ],
                        'rules' => [
                            ['category' => 'chi-tieu-nuoc-ngoai', 'percent' => '8.000', 'min_tx' => 200000, 'counts_cap' => true],
                            ['combo' => 'combo-mua-sam-truc-tuyen', 'percent' => '5.000', 'min_tx' => 200000, 'counts_cap' => true],
                        ],
                    ],
                    [
                        'name' => 'Bậc 2 – Từ 15 đến 30 triệu',
                        'min' => 15000000,
                        'max' => 30000000,
                        'cap' => '500000.00',
                        'fallback' => [
                            'percent' => '0.000',
                            'counts_cap' => false,
                        ],
                        'rules' => [
                            ['category' => 'chi-tieu-nuoc-ngoai', 'percent' => '16.000', 'min_tx' => 200000, 'counts_cap' => true],
                            ['combo' => 'combo-mua-sam-truc-tuyen', 'percent' => '10.000', 'min_tx' => 200000, 'counts_cap' => true],
                        ],
                    ],
                    [
                        'name' => 'Bậc 3 – Từ 30 triệu',
                        'min' => 30000000,
                        'max' => null,
                        'cap' => '700000.00',
                        'fallback' => [
                            'percent' => '0.000',
                            'counts_cap' => false,
                        ],
                        'rules' => [
                            ['category' => 'chi-tieu-nuoc-ngoai', 'percent' => '16.000', 'min_tx' => 200000, 'counts_cap' => true],
                            ['combo' => 'combo-mua-sam-truc-tuyen', 'percent' => '10.000', 'min_tx' => 200000, 'counts_cap' => true],
                        ],
                    ],
                ],
            ],
            // -----------------------------------------------------------------
            // TECHCOMBANK VISA SIGNATURE
            // -----------------------------------------------------------------
            // Nguồn: cùng thể lệ OneU (PDF 12/09/2026; thẻ Visa Signature 01/07/2026
            // – 31/12/2026, ngân sách có hạn) + trang sản phẩm + DS MCC. Điểm hoàn
            // tiền 1 điểm = 1 VNĐ: nhà hàng thuộc danh sách 10 nhà hàng chọn 10%,
            // nhà hàng khác 5%, du lịch/khách sạn 3%; trần điểm hoàn tiền
            // 2.000.000/tháng (hội viên thường; Priority/Private 3.000.000).
            // Giới hạn mô hình (KHÔNG cấu hình): 10% chỉ cho 10 nhà hàng cụ thể;
            // thưởng thêm 2% (U-Point) khi chi tiêu ≥50/100 triệu/tháng cho mua sắm
            // nước ngoài, giáo dục, bảo hiểm (giao dịch ≥30 triệu).
            [
                'slug' => 'techcombank-visa-signature',
                'name' => 'Techcombank Visa Signature',
                'sort_order' => 68,
                'bank' => 'tcb',
                'match' => 'signature',
                'description' => 'Techcombank Visa Signature (điểm hoàn tiền 1:1, thể lệ 01/07/2026–31/12/2026, có thể kết thúc sớm): nhà hàng 5% (10% với 10 nhà hàng chọn — không cấu hình), du lịch/khách sạn 3%; trần 2.000.000 điểm hoàn tiền/tháng (Priority/Private 3.000.000). Thưởng thêm 2% khi chi tiêu ≥50/100 triệu/tháng không cấu hình.',
                'tiers' => [
                    [
                        'name' => 'Toàn bộ chi tiêu hợp lệ',
                        'min' => 0,
                        'max' => null,
                        'cap' => '2000000.00',
                        'fallback' => [
                            'percent' => '0.000',
                            'counts_cap' => false,
                        ],
                        'rules' => [
                            ['category' => 'am-thuc-an-uong', 'percent' => '5.000', 'counts_cap' => true],
                            ['category' => 've-may-bay-du-lich', 'percent' => '3.000', 'counts_cap' => true],
                            ['category' => 'khach-san-luu-tru', 'percent' => '3.000', 'counts_cap' => true],
                        ],
                    ],
                ],
            ],
            // -----------------------------------------------------------------
            // VIETINBANK VISA PLATINUM CASHBACK
            // -----------------------------------------------------------------
            // Nguồn: VietinBank "Thể lệ chương trình khuyến mại — VietinBank Visa
            // Platinum Cashback" (01/09/2026 – 31/12/2026 hoặc đến khi hết ngân
            // sách 4.626.000.000đ). Điều kiện: tổng doanh số chi tiêu tích lũy
            // trong tháng từ 5.000.000đ. Combo "Chi tiêu thiết yếu": Siêu thị
            // (MCC 5411) 6% tối đa 300.000đ/tháng; thanh toán ONLINE 3% tối đa
            // 300.000đ/tháng; giao dịch khác 0,1%; tối đa 350.000đ/tháng.
            // Giới hạn mô hình (KHÔNG cấu hình): combo "An tâm tài chính" (Bảo
            // hiểm MCC 6300 5%, tối đa 350.000đ/tháng; chi thưởng theo combo có
            // giá trị cao nhất trong tháng); "Online" là tiêu chí KÊNH nên xấp xỉ
            // bằng combo TMĐT `tpb-evo-online`.
            [
                'slug' => 'vietinbank-visa-platinum-cashback',
                'name' => 'VietinBank Visa Platinum Cashback',
                'sort_order' => 69,
                'bank' => 'vietinbank',
                'match' => 'vietin',
                'description' => 'VietinBank Visa Platinum Cashback (CTKM 01/09/2026–31/12/2026, hết ngân sách thì kết thúc): khi tổng chi tiêu tháng từ 5.000.000đ — Siêu thị (MCC 5411) 6% tối đa 300.000đ/tháng; thanh toán online 3% tối đa 300.000đ/tháng; giao dịch khác 0,1%; tối đa 350.000đ/tháng. Combo Bảo hiểm 5% không cấu hình.',
                'tiers' => [
                    [
                        'name' => 'Bậc 1 – Dưới 5 triệu',
                        'min' => 0,
                        'max' => 5000000,
                        'cap' => null,
                        'fallback' => [
                            'percent' => '0.000',
                            'counts_cap' => false,
                        ],
                        'rules' => [],
                    ],
                    [
                        'name' => 'Bậc 2 – Từ 5 triệu',
                        'min' => 5000000,
                        'max' => null,
                        'cap' => '350000.00',
                        'fallback' => [
                            'percent' => '0.100',
                            'counts_cap' => true,
                        ],
                        'rules' => [
                            ['category' => 'sieu-thi-tien-loi', 'percent' => '6.000', 'cap_cat' => 300000, 'counts_cap' => true],
                            ['combo' => 'tpb-evo-online', 'percent' => '3.000', 'cap_cat' => 300000, 'counts_cap' => true],
                        ],
                    ],
                ],
            ],
            // -----------------------------------------------------------------
            // SACOMBANK TIKI PLATINUM
            // -----------------------------------------------------------------
            // Nguồn: Sacombank "Điều kiện và điều khoản hoàn tiền thẻ tín dụng
            // Sacombank Tiki Platinum" (PDF chính thức). Thanh toán online tại
            // website/ứng dụng Tiki và Ticketbox (trừ thanh toán hóa đơn tại Tiki):
            // 15% trong 180 ngày đầu từ ngày kích hoạt, 10% từ ngày thứ 181; online
            // tại ĐVCNT khác 3%; giao dịch khác 0,5%; tối đa 600.000đ/kỳ TBGD, tối
            // thiểu 10.000đ/kỳ. Giới hạn mô hình: cấu hình mức 10% dài hạn (15%
            // phụ thuộc ngày kích hoạt); Ticketbox không có danh mục riêng; mức hoàn
            // tối thiểu 10.000đ/kỳ không cấu hình; "online" xấp xỉ bằng combo TMĐT.
            [
                'slug' => 'sacombank-tiki-platinum',
                'name' => 'Sacombank Tiki Platinum',
                'sort_order' => 70,
                'bank' => 'stb',
                'match' => 'tiki',
                'description' => 'Sacombank Tiki Platinum: thanh toán online tại Tiki/Ticketbox 10% (15% trong 180 ngày đầu kể từ kích hoạt — cấu hình 10%); online tại đơn vị khác 3%; giao dịch khác 0,5%; tối đa 600.000đ/kỳ sao kê, tối thiểu 10.000đ/kỳ. "Online" xấp xỉ bằng nhóm danh mục TMĐT.',
                'tiers' => [
                    [
                        'name' => 'Toàn bộ chi tiêu hợp lệ',
                        'min' => 0,
                        'max' => null,
                        'cap' => '600000.00',
                        'fallback' => [
                            'percent' => '0.500',
                            'counts_cap' => true,
                        ],
                        'rules' => [
                            ['category' => 'tiki', 'percent' => '10.000', 'counts_cap' => true],
                            ['combo' => 'tpb-evo-online', 'percent' => '3.000', 'counts_cap' => true],
                        ],
                    ],
                ],
            ],
            // -----------------------------------------------------------------
            // OCB iGEN MASTERCARD PLATINUM
            // -----------------------------------------------------------------
            // Nguồn: OCB "Thể lệ chương trình ưu đãi dành cho thẻ tín dụng quốc tế
            // OCB iGen Mastercard Platinum" (bản cập nhật 1.9; 01/06/2026 –
            // 31/05/2027; kỳ xét thưởng = tháng dương lịch). Tổng chi tiêu ≥30
            // triệu/kỳ: Shopee, TikTok Shop 12% tối đa 700.000đ; Apple Pay/Google
            // Pay 3% tối đa 300.000đ; tổng tối đa 1.000.000đ. 5–<30 triệu: 7% tối
            // đa 350.000đ; 3% tối đa 150.000đ; tổng tối đa 500.000đ. Dưới 5 triệu:
            // không hoàn. Không nêu mức hoàn cho chi tiêu khác.
            // Giới hạn mô hình: nhóm Apple Pay/Google Pay là tiêu chí KÊNH thanh
            // toán (engine không có cờ) ⇒ KHÔNG cấu hình; trần bậc = trần nhóm
            // Shopee/TikTok Shop (dùng chung cho hai sàn).
            [
                'slug' => 'ocb-igen-mastercard-platinum',
                'name' => 'OCB iGen Mastercard Platinum',
                'sort_order' => 71,
                'bank' => 'ocb',
                'match' => 'igen',
                'description' => 'OCB iGen Mastercard Platinum (thể lệ 01/06/2026–31/05/2027): tổng chi tiêu tháng ≥30 triệu — Shopee, TikTok Shop 12% tối đa 700.000đ; Apple Pay/Google Pay 3% tối đa 300.000đ. Từ 5 đến dưới 30 triệu — 7% tối đa 350.000đ; 3% tối đa 150.000đ. Dưới 5 triệu không hoàn. Nhóm Apple Pay/Google Pay (theo kênh thanh toán) không cấu hình.',
                'tiers' => [
                    [
                        'name' => 'Bậc 1 – Dưới 5 triệu',
                        'min' => 0,
                        'max' => 5000000,
                        'cap' => null,
                        'fallback' => [
                            'percent' => '0.000',
                            'counts_cap' => false,
                        ],
                        'rules' => [],
                    ],
                    [
                        'name' => 'Bậc 2 – Từ 5 đến 30 triệu',
                        'min' => 5000000,
                        'max' => 30000000,
                        'cap' => '350000.00',
                        'fallback' => [
                            'percent' => '0.000',
                            'counts_cap' => false,
                        ],
                        'rules' => [
                            ['combo' => 'ocb-igen-shopee-tiktok', 'percent' => '7.000', 'counts_cap' => true],
                        ],
                    ],
                    [
                        'name' => 'Bậc 3 – Từ 30 triệu',
                        'min' => 30000000,
                        'max' => null,
                        'cap' => '700000.00',
                        'fallback' => [
                            'percent' => '0.000',
                            'counts_cap' => false,
                        ],
                        'rules' => [
                            ['combo' => 'ocb-igen-shopee-tiktok', 'percent' => '12.000', 'counts_cap' => true],
                        ],
                    ],
                ],
            ],
            // -----------------------------------------------------------------
            // OCB MASTERCARD LIFESTYLE
            // -----------------------------------------------------------------
            // Nguồn: OCB "Thể lệ chương trình ưu đãi dành cho thẻ tín dụng quốc tế
            // OCB Mastercard Lifestyle" (bản cập nhật 11/11/2026; 01/06/2026 –
            // 31/05/2027; kỳ xét thưởng = tháng dương lịch; Phụ lục MCC). Điều kiện:
            // tối thiểu 7 giao dịch hợp lệ/kỳ (không mô hình được → ghi chú). Tổng
            // chi tiêu ≥30 triệu/kỳ: Giải trí 15% tối đa 1.200.000đ, Làm đẹp &
            // Chăm sóc cá nhân 7% tối đa 300.000đ, tổng tối đa 1.500.000đ; <30
            // triệu: 7% tối đa 600.000đ, 3% tối đa 150.000đ, tổng tối đa 700.000đ.
            // Giới hạn mô hình: Giải trí xấp xỉ bằng danh mục Ứng dụng số & giải trí
            // (rạp phim, công viên, khu vui chơi chưa có danh mục riêng); trần
            // 300.000/150.000đ của nhóm Làm đẹp áp theo TỪNG danh mục trong combo.
            [
                'slug' => 'ocb-mastercard-lifestyle',
                'name' => 'OCB Mastercard Lifestyle',
                'sort_order' => 72,
                'bank' => 'ocb',
                'match' => 'lifestyle',
                'description' => 'OCB Mastercard Lifestyle (thể lệ 01/06/2026–31/05/2027): cần ≥7 giao dịch hợp lệ/tháng. Tổng chi tiêu tháng ≥30 triệu — Giải trí 15% tối đa 1.200.000đ, Làm đẹp & Chăm sóc cá nhân (thời trang, mỹ phẩm, spa, gym) 7% tối đa 300.000đ, tổng tối đa 1.500.000đ. Dưới 30 triệu — 7% tối đa 600.000đ, 3% tối đa 150.000đ, tổng tối đa 700.000đ.',
                'tiers' => [
                    [
                        'name' => 'Bậc 1 – Dưới 30 triệu',
                        'min' => 0,
                        'max' => 30000000,
                        'cap' => '700000.00',
                        'fallback' => [
                            'percent' => '0.000',
                            'counts_cap' => false,
                        ],
                        'rules' => [
                            ['category' => 'ung-dung-so-dich-vu-giai-tri', 'percent' => '7.000', 'cap_cat' => 600000, 'counts_cap' => true],
                            ['combo' => 'ocb-lifestyle-lam-dep', 'percent' => '3.000', 'cap_cat' => 150000, 'counts_cap' => true],
                        ],
                    ],
                    [
                        'name' => 'Bậc 2 – Từ 30 triệu',
                        'min' => 30000000,
                        'max' => null,
                        'cap' => '1500000.00',
                        'fallback' => [
                            'percent' => '0.000',
                            'counts_cap' => false,
                        ],
                        'rules' => [
                            ['category' => 'ung-dung-so-dich-vu-giai-tri', 'percent' => '15.000', 'cap_cat' => 1200000, 'counts_cap' => true],
                            ['combo' => 'ocb-lifestyle-lam-dep', 'percent' => '7.000', 'cap_cat' => 300000, 'counts_cap' => true],
                        ],
                    ],
                ],
            ],
            // -----------------------------------------------------------------
            // TECHCOMBANK SPARK (4 lựa chọn lĩnh vực ưu đãi)
            // -----------------------------------------------------------------
            // Nguồn: Techcombank "Thể lệ Chương trình Khách hàng Thân thiết
            // Techcombank OneU" (PDF 12/09/2026; thẻ Spark 01/05/2026 – 31/12/2026,
            // ngân sách có hạn) + "Danh sách MCC áp dụng và loại trừ Spark" (cập
            // nhật 15/10/2026). Khách hàng CHỌN 1 trong 5 lĩnh vực (đổi tối đa
            // 1 lần/ngày): Du lịch 8%, Thời trang 8%, Giải trí 8%, Ẩm thực 2%, Tiêu
            // dùng Online 2%; giao dịch khác 0,1%; tối đa 500.000 điểm/tháng (gồm
            // thẻ phụ). Điểm U-Point quy ước 1 điểm ≈ 1đ (như Everyday).
            // Mỗi lựa chọn là MỘT template để người dùng gắn đúng lĩnh vực đã chọn.
            // KHÔNG tạo lựa chọn Giải trí: lĩnh vực này của Spark là địa điểm giải
            // trí (rạp phim, công viên, bowling…), còn hàng số MCC 5815–5818 bị loại
            // trừ ⇒ không có danh mục hệ thống tương ứng.
            [
                'slug' => 'techcombank-spark-du-lich',
                'name' => 'Techcombank Spark – Du lịch 8%',
                'sort_order' => 73,
                'bank' => 'tcb',
                'match' => 'spark',
                'description' => 'Techcombank Spark — đã chọn lĩnh vực Du lịch (thể lệ OneU 01/05/2026–31/12/2026): vé máy bay, đại lý du lịch, khách sạn 8% điểm; giao dịch khác 0,1%; tối đa 500.000 điểm/tháng (1 điểm ≈ 1đ).',
                'tiers' => [
                    [
                        'name' => 'Toàn bộ chi tiêu hợp lệ',
                        'min' => 0,
                        'max' => null,
                        'cap' => '500000.00',
                        'fallback' => [
                            'percent' => '0.100',
                            'counts_cap' => true,
                        ],
                        'rules' => [
                            ['category' => 've-may-bay-du-lich', 'percent' => '8.000', 'counts_cap' => true],
                            ['category' => 'khach-san-luu-tru', 'percent' => '8.000', 'counts_cap' => true],
                        ],
                    ],
                ],
            ],
            [
                'slug' => 'techcombank-spark-thoi-trang',
                'name' => 'Techcombank Spark – Thời trang 8%',
                'sort_order' => 74,
                'bank' => 'tcb',
                'match' => 'spark',
                'description' => 'Techcombank Spark — đã chọn lĩnh vực Thời trang (thể lệ OneU 01/05/2026–31/12/2026): quần áo, giày dép, phụ kiện, mỹ phẩm, trang sức (MCC 5611, 5621, 5631, 5641, 5651, 5655, 5661, 5691, 5699, 5944, 5977) 8% điểm; giao dịch khác 0,1%; tối đa 500.000 điểm/tháng (1 điểm ≈ 1đ).',
                'tiers' => [
                    [
                        'name' => 'Toàn bộ chi tiêu hợp lệ',
                        'min' => 0,
                        'max' => null,
                        'cap' => '500000.00',
                        'fallback' => [
                            'percent' => '0.100',
                            'counts_cap' => true,
                        ],
                        'rules' => [
                            ['category' => 'thoi-trang', 'percent' => '8.000', 'counts_cap' => true],
                        ],
                    ],
                ],
            ],
            [
                'slug' => 'techcombank-spark-am-thuc',
                'name' => 'Techcombank Spark – Ẩm thực 2%',
                'sort_order' => 75,
                'bank' => 'tcb',
                'match' => 'spark',
                'description' => 'Techcombank Spark — đã chọn lĩnh vực Ẩm thực (thể lệ OneU 01/05/2026–31/12/2026): nhà hàng, quán ăn, bar (MCC 5811, 5812, 5813, 5814) 2% điểm; giao dịch khác 0,1%; tối đa 500.000 điểm/tháng (1 điểm ≈ 1đ).',
                'tiers' => [
                    [
                        'name' => 'Toàn bộ chi tiêu hợp lệ',
                        'min' => 0,
                        'max' => null,
                        'cap' => '500000.00',
                        'fallback' => [
                            'percent' => '0.100',
                            'counts_cap' => true,
                        ],
                        'rules' => [
                            ['category' => 'am-thuc-an-uong', 'percent' => '2.000', 'counts_cap' => true],
                        ],
                    ],
                ],
            ],
            [
                'slug' => 'techcombank-spark-online',
                'name' => 'Techcombank Spark – Tiêu dùng Online 2%',
                'sort_order' => 76,
                'bank' => 'tcb',
                'match' => 'spark',
                'description' => 'Techcombank Spark — đã chọn lĩnh vực Tiêu dùng Online (thể lệ OneU 01/05/2026–31/12/2026): 2% điểm; giao dịch khác 0,1%; tối đa 500.000 điểm/tháng (1 điểm ≈ 1đ). "Online" xấp xỉ bằng nhóm danh mục TMĐT.',
                'tiers' => [
                    [
                        'name' => 'Toàn bộ chi tiêu hợp lệ',
                        'min' => 0,
                        'max' => null,
                        'cap' => '500000.00',
                        'fallback' => [
                            'percent' => '0.100',
                            'counts_cap' => true,
                        ],
                        'rules' => [
                            ['combo' => 'tcb-spark-online', 'percent' => '2.000', 'counts_cap' => true],
                        ],
                    ],
                ],
            ],
            // -----------------------------------------------------------------
            // BVBANK VISA MS.
            // -----------------------------------------------------------------
            // Nguồn: BVBank "Thể lệ chương trình khuyến mãi Tích điểm ngay – Nhận
            // quà mê say" (22/09/2026 – 31/12/2026), mục 6.2.2.5; 1 điểm = 1 VNĐ.
            // Chỉ tích điểm khi tổng doanh số từ 3 triệu/tháng. Từ 15 triệu/tháng:
            // Shopee, TikTok Shop, Lazada 5% (tối đa 200.000 điểm); giao dịch trực
            // tuyến khác 0,5% (tối đa 200.000 điểm); Metro Hồ Chí Minh 100% (tối đa
            // 100.000 điểm). Dưới 15 triệu: 2% (100.000), 0,5% (100.000), Metro
            // 100% (50.000). Giới hạn mô hình: ưu đãi Metro Hồ Chí Minh (theo đơn
            // vị) KHÔNG cấu hình; "trực tuyến khác" xấp xỉ bằng combo TMĐT; trần
            // bậc = tổng trần hai nhóm cấu hình.
            [
                'slug' => 'bvbank-visa-ms',
                'name' => 'BVBank Visa Ms.',
                'sort_order' => 77,
                'bank' => 'vccb',
                'match' => 'ms',
                'description' => 'BVBank Visa Ms. (thể lệ 22/09/2026–31/12/2026; 1 điểm = 1đ; cần tổng chi tiêu từ 3 triệu/tháng): từ 15 triệu/tháng — Shopee, TikTok Shop, Lazada 5% (tối đa 200.000 điểm), giao dịch trực tuyến khác 0,5% (tối đa 200.000 điểm); từ 3 đến dưới 15 triệu — 2% (tối đa 100.000), 0,5% (tối đa 100.000). Ưu đãi 100% tại Metro Hồ Chí Minh không cấu hình.',
                'tiers' => [
                    [
                        'name' => 'Bậc 1 – Dưới 3 triệu',
                        'min' => 0,
                        'max' => 3000000,
                        'cap' => null,
                        'fallback' => [
                            'percent' => '0.000',
                            'counts_cap' => false,
                        ],
                        'rules' => [],
                    ],
                    [
                        'name' => 'Bậc 2 – Từ 3 đến 15 triệu',
                        'min' => 3000000,
                        'max' => 15000000,
                        'cap' => '200000.00',
                        'fallback' => [
                            'percent' => '0.000',
                            'counts_cap' => false,
                        ],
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
                        'fallback' => [
                            'percent' => '0.000',
                            'counts_cap' => false,
                        ],
                        'rules' => [
                            ['combo' => 'bvb-ms-shopee-tiktok-lazada', 'percent' => '5.000', 'cap_cat' => 200000, 'counts_cap' => true],
                            ['combo' => 'bvb-ms-online-khac', 'percent' => '0.500', 'cap_cat' => 200000, 'counts_cap' => true],
                        ],
                    ],
                ],
            ],
            // -----------------------------------------------------------------
            // BVBANK JCB MS.
            // -----------------------------------------------------------------
            // Nguồn: cùng thể lệ BVBank (22/09/2026 – 31/12/2026), mục 6.2.2.6;
            // 1 điểm = 1 VNĐ. Chỉ tích điểm khi tổng doanh số từ 3 triệu/tháng:
            // Lazada, Shopee, Tiki 1% (tối đa 100.000 điểm/tháng); cửa hàng mỹ phẩm
            // MCC 5977 2% (tối đa 200.000 điểm/tháng). Giới hạn mô hình: mỹ phẩm
            // xấp xỉ bằng danh mục Chăm sóc sắc đẹp; trần 100.000 điểm của nhóm
            // TMĐT áp theo TỪNG sàn (trần bậc 300.000 chặn tổng).
            [
                'slug' => 'bvbank-jcb-ms',
                'name' => 'BVBank JCB Ms.',
                'sort_order' => 78,
                'bank' => 'vccb',
                'match' => 'ms',
                'description' => 'BVBank JCB Ms. (thể lệ 22/09/2026–31/12/2026; 1 điểm = 1đ; cần tổng chi tiêu từ 3 triệu/tháng): Lazada, Shopee, Tiki 1% (tối đa 100.000 điểm/tháng); cửa hàng mỹ phẩm (MCC 5977) 2% (tối đa 200.000 điểm/tháng).',
                'tiers' => [
                    [
                        'name' => 'Bậc 1 – Dưới 3 triệu',
                        'min' => 0,
                        'max' => 3000000,
                        'cap' => null,
                        'fallback' => [
                            'percent' => '0.000',
                            'counts_cap' => false,
                        ],
                        'rules' => [],
                    ],
                    [
                        'name' => 'Bậc 2 – Từ 3 triệu',
                        'min' => 3000000,
                        'max' => null,
                        'cap' => '300000.00',
                        'fallback' => [
                            'percent' => '0.000',
                            'counts_cap' => false,
                        ],
                        'rules' => [
                            ['combo' => 'bvb-jcb-ms-tmdt', 'percent' => '1.000', 'cap_cat' => 100000, 'counts_cap' => true],
                            ['combo' => 'bvb-jcb-ms-my-pham', 'percent' => '2.000', 'cap_cat' => 200000, 'counts_cap' => true],
                        ],
                    ],
                ],
            ],
            // -----------------------------------------------------------------
            // SHINHAN VISA HI-POINT (Chuẩn / Vàng / Bạch Kim)
            // -----------------------------------------------------------------
            // Nguồn: Shinhan "Điều khoản và điều kiện Chương trình Tích lũy Điểm
            // thưởng Shinhan — Thẻ tín dụng Shinhan Hi-point" (PDF 07/01/2026) +
            // trang sản phẩm 3 hạng. 1 điểm = 1 VNĐ khi đổi tiền. Điểm Đặc Biệt I:
            // 5% tại đối tác Shinhan (Samsung Experience Store, Nguyễn Kim, Grab,
            // Shopee, Vietnam Airlines, Agoda, Tous Les Jours, Paris Baguette), tối
            // đa 400.000 điểm/kỳ. Điểm Đặc Biệt II: Chuẩn 1% siêu thị/cửa hàng tiện
            // lợi; Vàng 1% + ẩm thực; Bạch Kim 2% + ẩm thực + quốc tế; tối đa
            // 200.000 điểm/kỳ. Cả hai chỉ áp dụng khi tổng chi tiêu kỳ sao kê từ
            // 3.000.000đ (nếu không ⇒ Điểm Cố Định). Điểm Cố Định 0,3% (Chuẩn,
            // Vàng) / 0,4% (Bạch Kim), không giới hạn.
            // Giới hạn mô hình: đối tác chỉ cấu hình Shopee (các đối tác khác xác
            // định theo Merchant ID, không có danh mục riêng); trần 200.000 điểm
            // của Điểm Đặc Biệt II áp theo TỪNG danh mục trong combo (trần bậc =
            // 400.000 + 200.000 chặn tổng phần đặc biệt).
            [
                'slug' => 'shinhan-visa-hi-point-chuan',
                'name' => 'Shinhan Visa Hi-Point – Chuẩn',
                'sort_order' => 79,
                'bank' => 'shbvn',
                'match' => 'point',
                'description' => 'Shinhan Visa Hi-Point hạng Chuẩn (1 điểm = 1đ): khi tổng chi tiêu kỳ từ 3 triệu — Shopee (đối tác Shinhan) 5% tối đa 400.000 điểm/kỳ; siêu thị, cửa hàng tiện lợi 1% tối đa 200.000 điểm/kỳ. Mọi chi tiêu khác 0,3% không giới hạn. Đối tác khác (Grab, Nguyễn Kim, Samsung, Vietnam Airlines, Agoda…) không cấu hình.',
                'tiers' => [
                    [
                        'name' => 'Bậc 1 – Dưới 3 triệu',
                        'min' => 0,
                        'max' => 3000000,
                        'cap' => null,
                        'fallback' => [
                            'percent' => '0.300',
                            'counts_cap' => false,
                        ],
                        'rules' => [],
                    ],
                    [
                        'name' => 'Bậc 2 – Từ 3 triệu',
                        'min' => 3000000,
                        'max' => null,
                        'cap' => '600000.00',
                        'fallback' => [
                            'percent' => '0.300',
                            'counts_cap' => false,
                        ],
                        'rules' => [
                            ['category' => 'shopee', 'percent' => '5.000', 'cap_cat' => 400000, 'counts_cap' => true],
                            ['combo' => 'shinhan-hi-point-sieu-thi', 'percent' => '1.000', 'cap_cat' => 200000, 'counts_cap' => true],
                        ],
                    ],
                ],
            ],
            [
                'slug' => 'shinhan-visa-hi-point-vang',
                'name' => 'Shinhan Visa Hi-Point – Vàng',
                'sort_order' => 80,
                'bank' => 'shbvn',
                'match' => 'point',
                'description' => 'Shinhan Visa Hi-Point hạng Vàng (1 điểm = 1đ): khi tổng chi tiêu kỳ từ 3 triệu — Shopee (đối tác Shinhan) 5% tối đa 400.000 điểm/kỳ; siêu thị, cửa hàng tiện lợi, ẩm thực 1% tối đa 200.000 điểm/kỳ. Mọi chi tiêu khác 0,3% không giới hạn. Đối tác khác (Grab, Nguyễn Kim, Samsung, Vietnam Airlines, Agoda…) không cấu hình.',
                'tiers' => [
                    [
                        'name' => 'Bậc 1 – Dưới 3 triệu',
                        'min' => 0,
                        'max' => 3000000,
                        'cap' => null,
                        'fallback' => [
                            'percent' => '0.300',
                            'counts_cap' => false,
                        ],
                        'rules' => [],
                    ],
                    [
                        'name' => 'Bậc 2 – Từ 3 triệu',
                        'min' => 3000000,
                        'max' => null,
                        'cap' => '600000.00',
                        'fallback' => [
                            'percent' => '0.300',
                            'counts_cap' => false,
                        ],
                        'rules' => [
                            ['category' => 'shopee', 'percent' => '5.000', 'cap_cat' => 400000, 'counts_cap' => true],
                            ['combo' => 'shinhan-hi-point-sieu-thi-am-thuc', 'percent' => '1.000', 'cap_cat' => 200000, 'counts_cap' => true],
                        ],
                    ],
                ],
            ],
            [
                'slug' => 'shinhan-visa-hi-point-bach-kim',
                'name' => 'Shinhan Visa Hi-Point – Bạch Kim',
                'sort_order' => 81,
                'bank' => 'shbvn',
                'match' => 'point',
                'description' => 'Shinhan Visa Hi-Point hạng Bạch Kim (1 điểm = 1đ): khi tổng chi tiêu kỳ từ 3 triệu — Shopee (đối tác Shinhan) 5% tối đa 400.000 điểm/kỳ; siêu thị, cửa hàng tiện lợi, ẩm thực, chi tiêu quốc tế 2% tối đa 200.000 điểm/kỳ. Mọi chi tiêu khác 0,4% không giới hạn. Đối tác khác (Grab, Nguyễn Kim, Samsung, Vietnam Airlines, Agoda…) không cấu hình.',
                'tiers' => [
                    [
                        'name' => 'Bậc 1 – Dưới 3 triệu',
                        'min' => 0,
                        'max' => 3000000,
                        'cap' => null,
                        'fallback' => [
                            'percent' => '0.400',
                            'counts_cap' => false,
                        ],
                        'rules' => [],
                    ],
                    [
                        'name' => 'Bậc 2 – Từ 3 triệu',
                        'min' => 3000000,
                        'max' => null,
                        'cap' => '600000.00',
                        'fallback' => [
                            'percent' => '0.400',
                            'counts_cap' => false,
                        ],
                        'rules' => [
                            ['category' => 'shopee', 'percent' => '5.000', 'cap_cat' => 400000, 'counts_cap' => true],
                            ['combo' => 'shinhan-hi-point-sieu-thi-am-thuc-quoc-te', 'percent' => '2.000', 'cap_cat' => 200000, 'counts_cap' => true],
                        ],
                    ],
                ],
            ],
            // -----------------------------------------------------------------
            // MSB VISA TRAVEL
            // -----------------------------------------------------------------
            // Nguồn: MSB "Điều khoản điều kiện hoàn tiền cho chủ thẻ tín dụng MSB
            // Visa Travel" (TnC-hoan-tien-the-Visa-Travel-202604-1.pdf, tra
            // 20/11/2026). Hoàn 6% (điểm Loyalty, 1 điểm = 1đ) cho 6 lĩnh vực: ăn
            // uống Ở NƯỚC NGOÀI (5812–5814), khách sạn (7011), hàng không (4511,
            // 4582, 3000–3298), phương tiện giao thông (4121, 4131, 4011, 4111,
            // 4112, 4789), cửa hàng miễn thuế (5309), du lịch (4722). Chi tiêu
            // khác không hoàn. Tối đa 600.000đ/kỳ sao kê dùng chung.
            // Giới hạn mô hình: "ăn uống ở nước ngoài" xấp xỉ bằng danh mục Chi
            // tiêu nước ngoài Offline (mua sắm ở nước ngoài bị tính 6% nếu user
            // chọn danh mục này); ngưỡng đổi điểm 600.000 và hạn 12 tháng không
            // cấu hình.
            [
                'slug' => 'msb-visa-travel',
                'name' => 'MSB Visa Travel',
                'sort_order' => 82,
                'bank' => 'msb',
                'match' => 'travel',
                'description' => 'MSB Visa Travel: hoàn 6% (điểm Loyalty, 1 điểm = 1đ) cho ăn uống ở nước ngoài, khách sạn, hàng không, phương tiện giao thông (Grab, Be, taxi…), cửa hàng miễn thuế, du lịch (Traveloka, Agoda, Booking…); chi tiêu khác không hoàn; tối đa 600.000đ/kỳ sao kê. Đủ 600.000 điểm mới đổi được, điểm hết hạn sau 12 tháng.',
                'tiers' => [
                    [
                        'name' => 'Toàn bộ chi tiêu hợp lệ',
                        'min' => 0,
                        'max' => null,
                        'cap' => '600000.00',
                        'fallback' => [
                            'percent' => '0.000',
                            'counts_cap' => false,
                        ],
                        'rules' => [
                            ['category' => 'chi-tieu-nuoc-ngoai-offline', 'percent' => '6.000', 'counts_cap' => true],
                            ['category' => 've-may-bay-du-lich', 'percent' => '6.000', 'counts_cap' => true],
                            ['category' => 'khach-san-luu-tru', 'percent' => '6.000', 'counts_cap' => true],
                            ['category' => 'goi-xe-di-chuyen', 'percent' => '6.000', 'counts_cap' => true],
                        ],
                    ],
                ],
            ],
            // -----------------------------------------------------------------
            // EXIMBANK VISA PLATINUM CASH BACK
            // -----------------------------------------------------------------
            // Nguồn: Eximbank "Điều kiện và điều khoản chương trình hoàn tiền cho
            // chủ thẻ Visa Platinum Cash Back" (hiệu lực từ 01/09/2026, thay bản
            // 01/07/2025). Taxi/gọi xe (4121) 10%, bệnh viện (8062) 5%, giáo dục
            // (8211, 8220, 8299) 3%, nhà hàng (5812–5814) 3%, bảo hiểm (6300) 2%,
            // chi tiêu khác 0%; tối đa 500.000đ/tháng (tháng dương lịch). Giới hạn
            // mô hình: "mức tối thiểu để hoàn tiền 100.000đ/tháng" không cấu hình.
            [
                'slug' => 'eximbank-visa-platinum-cashback',
                'name' => 'Eximbank Visa Platinum Cash Back',
                'sort_order' => 83,
                'bank' => 'eib',
                'match' => 'cash',
                // Cập nhật 26/11/2026 theo thể lệ hiệu lực 01/09/2026 (migration 2026_11_26_000002).
                'description' => 'Eximbank Visa Platinum Cash Back (thể lệ hiệu lực 01/09/2026): taxi/gọi xe công nghệ (MCC 4121) 10%, bệnh viện (8062) 5%, giáo dục (8211, 8220, 8299) 3%, nhà hàng (5812–5814) 3%, bảo hiểm (6300) 2%, chi tiêu khác 0%; tối đa 500.000đ/tháng dương lịch. Mức tối thiểu để được hoàn 100.000đ/tháng không cấu hình.',
                'tiers' => [
                    [
                        'name' => 'Toàn bộ chi tiêu hợp lệ',
                        'min' => 0,
                        'max' => null,
                        'cap' => '500000.00',
                        'fallback' => [
                            'percent' => '0.000',
                            'counts_cap' => true,
                        ],
                        'rules' => [
                            ['category' => 'y-te-benh-vien', 'percent' => '5.000', 'counts_cap' => true],
                            ['category' => 'giao-duc-hoc-phi', 'percent' => '3.000', 'counts_cap' => true],
                            ['category' => 'am-thuc-an-uong', 'percent' => '3.000', 'counts_cap' => true],
                            ['category' => 'goi-xe-di-chuyen', 'percent' => '10.000', 'counts_cap' => true],
                            ['category' => 'bao-hiem', 'percent' => '2.000', 'counts_cap' => true],
                        ],
                    ],
                ],
            ],
            // -----------------------------------------------------------------
            // SEABANK VISA FLEXCARD
            // -----------------------------------------------------------------
            // Nguồn: SeABank "Ưu đãi hoàn tiền thẻ tín dụng VISA FlexCard"
            // (PDF trên trang sản phẩm, ra mắt 23/10/2026; tra 20/11/2026). Chủ thẻ
            // chọn 1–3 trong 6 danh mục mỗi kỳ sao kê: siêu thị/tiện lợi 15%, mua
            // sắm trực tuyến (TikTok 10%, còn lại 1%), ăn uống 5814 8%, giáo dục 5%,
            // bảo hiểm 3%/2%, du lịch 3% nước ngoài/2% nội địa. Ngoài danh mục đã
            // chọn: 0%. Chỉ hoàn khi tổng chi tiêu tháng ≥ 5 triệu; trần chung theo
            // chi tiêu tháng: < 10tr 300.000đ, 10–50tr 600.000đ, > 50tr 1.000.000đ.
            // Mẫu để danh mục MẶC ĐỊNH của ngân hàng (Mua sắm trực tuyến); user đổi
            // theo danh mục đã chọn trên SeAMobile (xem option_hint).
            // Giới hạn mô hình: bậc nửa mở [min, max) ⇒ đúng 50.000.000đ rơi vào
            // bậc 1 triệu (thể lệ: 600.000đ); bội số 50.000 điểm không mô phỏng.
            [
                'slug' => 'seabank-visa-flexcard',
                'name' => 'SeABank Visa FlexCard',
                'sort_order' => 84,
                'bank' => 'seab',
                'match' => 'flexcard',
                'description' => 'SeABank Visa FlexCard (thể lệ ra mắt 23/10/2026): chọn 1–3 trong 6 danh mục mỗi kỳ sao kê — siêu thị/cửa hàng tiện lợi 15%, mua sắm trực tuyến (TikTok 10%, còn lại 1%), ăn uống (MCC 5814) 8%, giáo dục 5%, bảo hiểm 3% (đối tác SeABank)/2%, du lịch 3% nước ngoài/2% nội địa; ngoài danh mục đã chọn 0%. Chỉ hoàn khi tổng chi tiêu tháng từ 5 triệu; tối đa 300.000đ (dưới 10 triệu), 600.000đ (10–50 triệu), 1.000.000đ (trên 50 triệu). Mẫu đặt danh mục mặc định của ngân hàng: Mua sắm trực tuyến. Hoàn theo bội số 50.000 điểm: không cấu hình.',
                'tiers' => [
                    [
                        'name' => 'Dưới 5 triệu (chưa đủ điều kiện)',
                        'min' => 0,
                        'max' => 5000000,
                        'cap' => null,
                        'fallback' => ['percent' => '0.000', 'counts_cap' => false],
                        'rules' => [],
                    ],
                    [
                        'name' => 'Từ 5 đến dưới 10 triệu',
                        'min' => 5000000,
                        'max' => 10000000,
                        'cap' => '300000.00',
                        'fallback' => ['percent' => '0.000', 'counts_cap' => false],
                        'rules' => [
                            ['category' => 'tiktok', 'percent' => '10.000', 'counts_cap' => true],
                            ['combo' => 'combo-mua-sam-truc-tuyen', 'percent' => '1.000', 'counts_cap' => true],
                        ],
                    ],
                    [
                        'name' => 'Từ 10 đến 50 triệu',
                        'min' => 10000000,
                        'max' => 50000000,
                        'cap' => '600000.00',
                        'fallback' => ['percent' => '0.000', 'counts_cap' => false],
                        'rules' => [
                            ['category' => 'tiktok', 'percent' => '10.000', 'counts_cap' => true],
                            ['combo' => 'combo-mua-sam-truc-tuyen', 'percent' => '1.000', 'counts_cap' => true],
                        ],
                    ],
                    [
                        'name' => 'Trên 50 triệu',
                        'min' => 50000000,
                        'max' => null,
                        'cap' => '1000000.00',
                        'fallback' => ['percent' => '0.000', 'counts_cap' => false],
                        'rules' => [
                            ['category' => 'tiktok', 'percent' => '10.000', 'counts_cap' => true],
                            ['combo' => 'combo-mua-sam-truc-tuyen', 'percent' => '1.000', 'counts_cap' => true],
                        ],
                    ],
                ],
            ],
            // -----------------------------------------------------------------
            // LPBANK JCB ULTIMATE — GÓI 2 "TRẢI NGHIỆM TINH HOA"
            // -----------------------------------------------------------------
            // Nguồn: LPBank "Điều khoản và thể lệ chương trình hoàn tiền theo tính
            // năng thẻ tín dụng quốc tế LPBank JCB Ultimate" (hiệu lực từ 21/04/2026
            // đến khi có thông báo thay thế) + "Danh mục mã ngành hoàn tiền (MCC) lĩnh
            // vực nghỉ dưỡng – ẩm thực – spa" (lpbank.com.vn, tra 21/11/2026). Chủ thẻ
            // chọn 1 trong 2 gói khi phát hành; gói 1 (Chăm sóc toàn diện) là mẫu
            // `lpbank-ultimate-jcb`. Gói 2: hoàn 10% ẩm thực, nghỉ dưỡng, spa khi tổng
            // chi tiêu kỳ sao kê từ 8.000.000đ; tối đa 800.000đ/kỳ; chi tiêu khác 0%.
            [
                'slug' => 'lpbank-ultimate-jcb-tinh-hoa',
                'name' => 'LPBank Ultimate JCB – Trải nghiệm tinh hoa',
                'sort_order' => 85,
                'bank' => 'lpb',
                'match' => 'ultimate',
                'description' => 'LPBank JCB Ultimate gói 2 "Trải nghiệm tinh hoa" (thể lệ hiệu lực từ 21/04/2026): hoàn 10% ẩm thực (MCC 5812–5814), nghỉ dưỡng (khách sạn/resort, MCC 3501–3839 và 7011), spa (MCC 7298) khi tổng chi tiêu kỳ sao kê từ 8.000.000đ; tối đa 800.000đ/kỳ sao kê; chi tiêu khác không hoàn. Gói chọn khi phát hành thẻ (gói 1 Chăm sóc toàn diện là mẫu riêng). Spa xấp xỉ bằng danh mục Chăm sóc sắc đẹp.',
                'tiers' => [
                    [
                        'name' => 'Dưới 8 triệu (chưa đủ điều kiện)',
                        'min' => 0,
                        'max' => 8000000,
                        'cap' => null,
                        'fallback' => ['percent' => '0.000', 'counts_cap' => false],
                        'rules' => [],
                    ],
                    [
                        'name' => 'Từ 8 triệu',
                        'min' => 8000000,
                        'max' => null,
                        'cap' => '800000.00',
                        'fallback' => ['percent' => '0.000', 'counts_cap' => false],
                        'rules' => [
                            ['combo' => 'lpb-ultimate-tinh-hoa', 'percent' => '10.000', 'counts_cap' => true],
                        ],
                    ],
                ],
            ],
            // -----------------------------------------------------------------
            // VIB CASH BACK
            // -----------------------------------------------------------------
            // Nguồn: "Chương trình Điểm thưởng/hoàn tiền thẻ tín dụng VIB" (hiệu lực từ
            // 06/03/2025), mục 2.3.2 Chương trình 2 (vib.com.vn/vn/the-tin-dung/diem-thuong-
            // hoan-tien, tra 21/11/2026). Chủ thẻ ĐĂNG KÝ 1 trong 3 nhóm: Ẩm thực (5811–5814),
            // Giải trí, Marketing/Quảng cáo. Tỷ lệ theo tổng chi tiêu KỲ SAO KÊ LIỀN TRƯỚC: đến
            // 50tr 5% (tối đa 800.000/kỳ), trên 50–100tr 8% (1.000.000), trên 100tr 10%
            // (2.000.000); chi tiêu còn lại 0,1%. Điểm 1:1.
            // Giới hạn mô hình: engine xét bậc theo chi tiêu kỳ HIỆN TẠI (không có cơ chế kỳ
            // liền trước); bậc nửa mở nên đúng 50tr/100tr rơi vào bậc trên. Trần tính chung
            // cả phần 0,1% (giống VIB Online Plus/One Card). Mẫu đặt nhóm Ẩm thực.
            [
                'slug' => 'vib-cash-back',
                'name' => 'VIB Cash Back',
                'sort_order' => 86,
                'bank' => 'vib',
                'match' => 'cash back',
                'description' => 'VIB Cash Back (thể lệ hiệu lực từ 06/03/2025): đăng ký 1 trong 3 nhóm Ẩm thực, Giải trí, Marketing/Quảng cáo; hoàn 5% (tổng chi tiêu kỳ sao kê liền trước đến 50 triệu, tối đa 800.000đ/kỳ), 8% (trên 50–100 triệu, tối đa 1.000.000đ), 10% (trên 100 triệu, tối đa 2.000.000đ); chi tiêu còn lại 0,1%. Mẫu đặt nhóm Ẩm thực. Không cấu hình: bậc theo kỳ liền trước (mẫu xét theo chi tiêu kỳ hiện tại), trần riêng giao dịch đặc biệt 500.000 điểm.',
                'tiers' => [
                    [
                        'name' => 'Đến 50 triệu',
                        'min' => 0,
                        'max' => 50000000,
                        'cap' => '800000.00',
                        'fallback' => ['percent' => '0.100', 'counts_cap' => true],
                        'rules' => [
                            ['category' => 'am-thuc-an-uong', 'percent' => '5.000', 'counts_cap' => true],
                        ],
                    ],
                    [
                        'name' => 'Trên 50 đến 100 triệu',
                        'min' => 50000000,
                        'max' => 100000000,
                        'cap' => '1000000.00',
                        'fallback' => ['percent' => '0.100', 'counts_cap' => true],
                        'rules' => [
                            ['category' => 'am-thuc-an-uong', 'percent' => '8.000', 'counts_cap' => true],
                        ],
                    ],
                    [
                        'name' => 'Trên 100 triệu',
                        'min' => 100000000,
                        'max' => null,
                        'cap' => '2000000.00',
                        'fallback' => ['percent' => '0.100', 'counts_cap' => true],
                        'rules' => [
                            ['category' => 'am-thuc-an-uong', 'percent' => '10.000', 'counts_cap' => true],
                        ],
                    ],
                ],
            ],
            // -----------------------------------------------------------------
            // VIB FAMILY LINK
            // -----------------------------------------------------------------
            // Nguồn: cùng thể lệ VIB (06/03/2025), mục 2.7.2 Chương trình 2 (thẻ phát hành từ
            // 27/04/2024). Đăng ký 1 trong 3 nhóm: Giáo dục, Y tế, Bảo hiểm. Tỷ lệ theo tổng chi
            // tiêu kỳ sao kê liền trước của thẻ đăng ký + thẻ liên kết: đến 50tr 5%, trên 50–100tr
            // 8%, trên 100tr 10%; còn lại 0,1%. Tối đa 1.000.000 điểm/kỳ, 500.000 điểm/nhóm/kỳ.
            // Mẫu đặt nhóm Giáo dục (cap_cat 500k + trần bậc 1tr). Cùng giới hạn mô hình như
            // VIB Cash Back (bậc theo kỳ hiện tại, không cộng chi tiêu thẻ liên kết).
            [
                'slug' => 'vib-family-link',
                'name' => 'VIB Family Link',
                'sort_order' => 87,
                'bank' => 'vib',
                'match' => 'family link',
                'description' => 'VIB Family Link (thể lệ hiệu lực từ 06/03/2025, thẻ phát hành từ 27/04/2024): đăng ký 1 trong 3 nhóm Giáo dục, Y tế, Bảo hiểm; hoàn 5% (tổng chi tiêu kỳ sao kê liền trước đến 50 triệu), 8% (trên 50–100 triệu), 10% (trên 100 triệu); còn lại 0,1%; tối đa 500.000đ/nhóm và 1.000.000đ/kỳ sao kê. Mẫu đặt nhóm Giáo dục. Không cấu hình: bậc theo kỳ liền trước và cộng chi tiêu thẻ liên kết (mẫu xét chi tiêu kỳ hiện tại của thẻ), trần giao dịch đặc biệt 10.000 điểm.',
                'tiers' => [
                    [
                        'name' => 'Đến 50 triệu',
                        'min' => 0,
                        'max' => 50000000,
                        'cap' => '1000000.00',
                        'fallback' => ['percent' => '0.100', 'counts_cap' => true],
                        'rules' => [
                            ['category' => 'giao-duc-hoc-phi', 'percent' => '5.000', 'cap_cat' => '500000.00', 'counts_cap' => true],
                        ],
                    ],
                    [
                        'name' => 'Trên 50 đến 100 triệu',
                        'min' => 50000000,
                        'max' => 100000000,
                        'cap' => '1000000.00',
                        'fallback' => ['percent' => '0.100', 'counts_cap' => true],
                        'rules' => [
                            ['category' => 'giao-duc-hoc-phi', 'percent' => '8.000', 'cap_cat' => '500000.00', 'counts_cap' => true],
                        ],
                    ],
                    [
                        'name' => 'Trên 100 triệu',
                        'min' => 100000000,
                        'max' => null,
                        'cap' => '1000000.00',
                        'fallback' => ['percent' => '0.100', 'counts_cap' => true],
                        'rules' => [
                            ['category' => 'giao-duc-hoc-phi', 'percent' => '10.000', 'cap_cat' => '500000.00', 'counts_cap' => true],
                        ],
                    ],
                ],
            ],
            // -----------------------------------------------------------------
            // SEABANK VISA PLATINUM
            // -----------------------------------------------------------------
            // Nguồn: SeABank "Thể lệ cashback của thẻ tín dụng Visa Platinum" (PDF trên trang
            // sản phẩm, không ghi ngày hiệu lực; tra 21/11/2026). 3% giao dịch thanh toán tại
            // POS bằng ngoại tệ, tối đa 3.000.000 điểm/tháng (đổi tối đa 3 triệu điểm/kỳ);
            // 0,3% các giao dịch khác, không giới hạn. Điểm 1:1, đổi theo bội số 50.000 điểm.
            [
                'slug' => 'seabank-visa-platinum',
                'name' => 'SeABank Visa Platinum',
                'sort_order' => 88,
                'bank' => 'seab',
                'match' => 'visa platinum',
                'description' => 'SeABank Visa Platinum (thể lệ cashback trên trang sản phẩm, tra 21/11/2026): hoàn 3% giao dịch thanh toán tại POS bằng ngoại tệ, tối đa 3.000.000đ/kỳ; 0,3% mọi giao dịch thanh toán khác, không giới hạn. Loại trừ xăng dầu (5541), chính trị, giao thông công cộng, điện/gas/nước. Không cấu hình: đổi điểm theo bội số 50.000 điểm.',
                'tiers' => [
                    [
                        'name' => 'Toàn bộ chi tiêu hợp lệ',
                        'min' => 0,
                        'max' => null,
                        'cap' => null,
                        'fallback' => ['percent' => '0.300', 'counts_cap' => false],
                        'rules' => [
                            ['category' => 'chi-tieu-nuoc-ngoai-offline', 'percent' => '3.000', 'cap_cat' => '3000000.00'],
                        ],
                    ],
                ],
            ],
            // -----------------------------------------------------------------
            // SEABANK VISA SIGNATURE
            // -----------------------------------------------------------------
            // Nguồn: SeABank "Ưu đãi hoàn tiền thẻ tín dụng Visa Signature" (PDF trên trang
            // sản phẩm, không ghi ngày hiệu lực; tra 21/11/2026). Y tế 10% (5912, 8062), spa 5%
            // (7297, 7298), nghỉ dưỡng 3% (7011, 3501–3838 trừ một số mã) — mỗi lĩnh vực tối đa
            // 300.000đ/kỳ; ăn uống 0,5% (5812, 5813) không giới hạn. Điều kiện: giao dịch tối
            // thiểu 2.000.000đ/kỳ sao kê. Đổi tối đa 2.000.000 điểm/kỳ. Chi tiêu khác: thể lệ
            // không có mức ⇒ 0%. Trang tổng hợp thẻ ghi ăn uống 1%, PDF và trang sản phẩm ghi
            // 0,5% ⇒ dùng 0,5%.
            [
                'slug' => 'seabank-visa-signature',
                'name' => 'SeABank Visa Signature',
                'sort_order' => 89,
                'bank' => 'seab',
                'match' => 'signature',
                'description' => 'SeABank Visa Signature (thể lệ hoàn tiền trên trang sản phẩm, tra 21/11/2026): khi tổng giao dịch kỳ sao kê từ 2.000.000đ, hoàn 10% y tế (thuốc, bệnh viện), 5% spa/massage, 3% khách sạn/khu nghỉ dưỡng — mỗi lĩnh vực tối đa 300.000đ/kỳ; 0,5% ăn uống (nhà hàng, quán đồ uống), không giới hạn; tối đa 2.000.000đ/kỳ. Chi tiêu khác không hoàn. Đồ ăn nhanh (5814) không thuộc lĩnh vực ăn uống. Spa xấp xỉ bằng danh mục Chăm sóc sắc đẹp.',
                'tiers' => [
                    [
                        'name' => 'Dưới 2 triệu (chưa đủ điều kiện)',
                        'min' => 0,
                        'max' => 2000000,
                        'cap' => null,
                        'fallback' => ['percent' => '0.000', 'counts_cap' => false],
                        'rules' => [],
                    ],
                    [
                        'name' => 'Từ 2 triệu',
                        'min' => 2000000,
                        'max' => null,
                        'cap' => '2000000.00',
                        'fallback' => ['percent' => '0.000', 'counts_cap' => false],
                        'rules' => [
                            ['category' => 'y-te-benh-vien', 'percent' => '10.000', 'cap_cat' => '300000.00', 'counts_cap' => true],
                            ['category' => 'khach-san-luu-tru', 'percent' => '3.000', 'cap_cat' => '300000.00', 'counts_cap' => true],
                            ['category' => 'am-thuc-an-uong', 'percent' => '0.500', 'counts_cap' => true],
                            ['combo' => 'combo-cham-soc-sac-dep', 'percent' => '5.000', 'cap_cat' => '300000.00', 'counts_cap' => true],
                        ],
                    ],
                ],
            ],
            // -----------------------------------------------------------------
            // SEABANK SEALADY CASHBACK
            // -----------------------------------------------------------------
            // Nguồn: trang sản phẩm SeABank "Thẻ tín dụng quốc tế SeALady Cashback (Visa/
            // MasterCard)" (tra 21/11/2026; không có PDF thể lệ riêng). 0,2% giao dịch VND,
            // 0,4% giao dịch ngoại tệ; nhân 5 điểm cho MCC 7298 (chăm sóc sức khoẻ và làm
            // đẹp), 6300 (bảo hiểm) và các ngày 8/3, 20/10, sinh nhật. Đổi tối đa 1.000.000
            // điểm/kỳ; tối đa 12 triệu/năm. 7298/6300 tính ×5 trên mức VND (1%).
            [
                'slug' => 'seabank-sealady-cashback',
                'name' => 'SeABank SeALady Cashback',
                'sort_order' => 90,
                'bank' => 'seab',
                'match' => 'lady',
                'description' => 'SeABank SeALady Cashback (trang sản phẩm, tra 21/11/2026): hoàn 0,2% giao dịch VND, 0,4% giao dịch ngoại tệ; nhân 5 lần cho chăm sóc sắc đẹp (MCC 7298) và bảo hiểm (MCC 6300) = 1%; tối đa 1.000.000đ/kỳ sao kê, 12.000.000đ/năm. Không cấu hình: nhân 5 lần vào ngày 8/3, 20/10, sinh nhật chủ thẻ; đổi điểm theo bội số 50.000 điểm.',
                'tiers' => [
                    [
                        'name' => 'Toàn bộ chi tiêu hợp lệ',
                        'min' => 0,
                        'max' => null,
                        'cap' => '1000000.00',
                        'fallback' => ['percent' => '0.200', 'counts_cap' => true],
                        'rules' => [
                            ['category' => 'bao-hiem', 'percent' => '1.000', 'counts_cap' => true],
                            ['category' => 'chi-tieu-nuoc-ngoai', 'percent' => '0.400', 'counts_cap' => true],
                            ['category' => 'chi-tieu-nuoc-ngoai-offline', 'percent' => '0.400', 'counts_cap' => true],
                            ['combo' => 'combo-cham-soc-sac-dep', 'percent' => '1.000', 'counts_cap' => true],
                        ],
                    ],
                ],
            ],
            // -----------------------------------------------------------------
            // OCB LIOBANK MASTERCARD/VISA (thẻ đa năng: ghi nợ + hạn mức tín dụng)
            // -----------------------------------------------------------------
            // Nguồn: Liobank by OCB — "Thể lệ CTKM Hoàn tiền linh hoạt khi chi tiêu qua thẻ
            // Liobank Mastercard/Visa" (01/01/2026–31/12/2026, liobank.vn/vn/legal) + trang
            // liobank.vn/cashback "Danh mục hoàn tiền cho Tháng 11" (tra 23/11/2026). Mỗi tháng
            // dương lịch đăng ký 2 nhóm trong danh sách OCB đưa ra (tối đa 6 nhóm/tháng), tỷ lệ
            // 0,5–10% do OCB cập nhật ngày 01 hằng tháng; chi tiêu khác 0%; tối đa 500.000đ/
            // tháng. Tỷ lệ dưới đây là của THÁNG 11/2026: nhà hàng & cafe 1%, siêu thị & tạp
            // hoá 1%, taxi 1%, rạp chiếu phim 3% (động vật 3%, hoa 5%, nạp data 5% chưa có danh
            // mục hệ thống ⇒ không đưa vào lựa chọn). Mẫu bật sẵn Nhà hàng + Siêu thị.
            [
                'slug' => 'ocb-liobank',
                'name' => 'OCB Liobank Mastercard/Visa',
                'sort_order' => 91,
                'bank' => 'ocb',
                'match' => 'liobank',
                'description' => 'Liobank by OCB — thẻ đa năng Mastercard/Visa (thể lệ hoàn tiền linh hoạt 01/01/2026–31/12/2026): mỗi tháng dương lịch đăng ký 2 nhóm chi tiêu trên app Liobank, tỷ lệ 0,5–10% do OCB công bố ngày 01 hằng tháng; chi tiêu khác không hoàn; tối đa 500.000đ/tháng; rút về thẻ khi tích lũy từ 100.000đ. Tỷ lệ cấu hình theo danh mục tháng 11/2026 (liobank.vn/cashback): nhà hàng & cafe 1%, siêu thị & tạp hoá 1%, taxi 1%, rạp chiếu phim 3%. Không cấu hình: tỷ lệ đổi hằng tháng (cần cập nhật mẫu), nhóm Động vật/Hoa/Nạp data (chưa có danh mục), hoàn chỉ tính từ lúc đăng ký trong tháng.',
                'choice' => [
                    'min' => 2,
                    'max' => 2,
                    'change_rule' => 'Đăng ký 2 nhóm trên app Liobank (mục Hoàn tiền) mỗi tháng dương lịch; hiệu lực từ lúc đăng ký đến hết tháng, không đổi được trong tháng.',
                    'options' => [
                        ['key' => 'an-uong', 'label' => 'Nhà hàng & cafe', 'detail' => 'MCC 5811–5814', 'targets' => ['cat:am-thuc-an-uong']],
                        ['key' => 'sieu-thi', 'label' => 'Siêu thị & tạp hoá', 'detail' => 'MCC 5411, 5499, 5311…', 'targets' => ['cat:sieu-thi-tien-loi']],
                        ['key' => 'taxi', 'label' => 'Taxi (truyền thống & công nghệ)', 'detail' => 'MCC 4121', 'targets' => ['cat:goi-xe-di-chuyen']],
                        ['key' => 'rap-phim', 'label' => 'Rạp chiếu phim', 'detail' => 'MCC 7829, 7832, 7841', 'targets' => ['cat:rap-chieu-phim']],
                    ],
                ],
                'tiers' => [
                    [
                        'name' => 'Toàn bộ chi tiêu hợp lệ',
                        'min' => 0,
                        'max' => null,
                        'cap' => '500000.00',
                        'fallback' => ['percent' => '0.000', 'counts_cap' => false],
                        'rules' => [
                            ['category' => 'am-thuc-an-uong', 'percent' => '1.000', 'counts_cap' => true],
                            ['category' => 'sieu-thi-tien-loi', 'percent' => '1.000', 'counts_cap' => true],
                            ['category' => 'goi-xe-di-chuyen', 'percent' => '1.000', 'counts_cap' => true, 'enabled' => false],
                            ['category' => 'rap-chieu-phim', 'percent' => '3.000', 'counts_cap' => true, 'enabled' => false],
                        ],
                    ],
                ],
            ],
        ];

        $rulesService = app(CategoryRuleService::class);

        foreach ($plans as $plan) {
            // Chạy giới hạn theo slug (vd. chỉ seed các template mới lên DB đang dùng,
            // không updateOrCreate lại template cũ đã được admin chỉnh).
            if ($this->onlySlugs !== null && ! in_array($plan['slug'], $this->onlySlugs, true)) {
                continue;
            }

            $template = PolicyTemplate::updateOrCreate(
                [
                    'scope' => PolicyTemplate::SCOPE_SYSTEM,
                    'owner_user_id' => PolicyTemplate::SYSTEM_OWNER_ID,
                    'slug' => $plan['slug'],
                ],
                [
                    'name' => $plan['name'],
                    'description' => $plan['description'],
                    'is_builtin' => true,
                    'is_active' => true,
                    'sort_order' => $plan['sort_order'],
                    'applicable_bank_id' => (int) $banks[$plan['bank']]->id,
                    'applicable_product_match' => $plan['match'],
                ] + (isset($plan['choice']) ? [
                    // Danh mục tự chọn (PolicyChoiceService): rule của lựa chọn chưa chọn để `enabled => false`.
                    'choice_config' => $plan['choice'],
                    'option_hint' => 'Chọn danh mục tự chọn ngay dưới ô "Chọn chính sách" ở form thẻ — đúng danh mục bạn đã đăng ký với ngân hàng.',
                ] : [])
            );

            // Đã seed trước đó ⇒ giữ nguyên blueprint để không phá cấu hình đã chỉnh.
            if ($template->blueprint()->exists()) {
                continue;
            }

            $blueprint = Policy::create([
                'user_card_id' => null,
                'template_id' => $template->id,
                'version_no' => 1,
                'status' => Policy::STATUS_ACTIVE,
                'name' => $plan['name'],
                'effective_from' => now()->toDateString(),
                'effective_to' => null,
                // Điều kiện tổng chi tiêu nằm ở TỪNG BẬC, cột policy legacy bỏ trống.
                'min_total_spend' => 0,
                'max_cashback_total_per_period' => null,
                'rounding_mode' => 'round',
                'note' => 'Chính sách hệ thống '.$plan['name'].'.',
            ]);
            $blueprint->forceFill(['root_policy_id' => $blueprint->id])->save();

            foreach ($plan['tiers'] as $index => $tierConfig) {
                $tier = PolicyTier::create([
                    'policy_id' => $blueprint->id,
                    'name' => $tierConfig['name'],
                    'sort_order' => $index + 1,
                    'min_total_spend' => $tierConfig['min'],
                    'max_total_spend' => $tierConfig['max'],
                    'max_cashback_per_period' => $tierConfig['cap'],
                ]);

                $fallback = $tierConfig['fallback'];
                $rulesService->ensureSingleFallback($tier, [
                    'cashback_percent' => $fallback['percent'],
                    'counts_toward_tier_cap' => $fallback['counts_cap'],
                    'min_transaction_amount' => $fallback['min_tx'] ?? null,
                ]);

                $sortOrder = 0;

                foreach ($tierConfig['rules'] as $rule) {
                    // Rule nhắm MỘT danh mục (`category`) hoặc MỘT combo
                    // (`combo`) — combo dùng khi nhiều danh mục chia sẻ chung
                    // một trần (vd. nhóm 4% của VPBank S Rewards).
                    // `from`/`to` = khoảng chi tiêu CỦA DANH MỤC trong kỳ (dùng
                    // cho ngưỡng siêu thị 0–10tr / ≥10tr của BIDV Cashback 360).
                    PolicyTierCategory::updateOrCreate(
                        [
                            'tier_id' => $tier->id,
                            'category_id' => isset($rule['combo']) ? null : $categories[$rule['category']]->id,
                            'combo_id' => isset($rule['combo']) ? $combos[$rule['combo']]->id : null,
                            'spend_from' => $rule['from'] ?? 0,
                        ],
                        [
                            'spend_to' => $rule['to'] ?? null,
                            'scope_type' => PolicyTierCategory::SCOPE_CATEGORY,
                            'counts_toward_tier_cap' => $rule['counts_cap'] ?? false,
                            'cashback_percent' => $rule['percent'],
                            'max_cashback_per_transaction' => $rule['cap_tx'] ?? null,
                            'max_cashback_per_category_per_period' => $rule['cap_cat'] ?? null,
                            'min_transaction_amount' => $rule['min_tx'] ?? null,
                            'is_enabled' => $rule['enabled'] ?? true,
                            'sort_order' => $sortOrder++,
                        ]
                    );
                }

                // Thứ tự hiển thị chuẩn: danh mục cụ thể → fallback cuối.
                $rulesService->normaliseRuleOrder($tier);
            }
        }
    }

    /**
     * @param  array<string, Category>  $categories
     * @param  array<int, array{slug:string, from:string, to:?string, percent:string, cap_tx:?string, cap_cat:?string}>  $rules
     */
    private function seedRules(PolicyTier $tier, array $categories, array $rules): void
    {
        $sortOrder = 0;

        foreach ($rules as $rule) {
            PolicyTierCategory::updateOrCreate(
                [
                    'tier_id' => $tier->id,
                    'category_id' => $categories[$rule['slug']]->id,
                    'spend_from' => $rule['from'],
                ],
                [
                    'spend_to' => $rule['to'],
                    'cashback_percent' => $rule['percent'],
                    'max_cashback_per_transaction' => $rule['cap_tx'],
                    'max_cashback_per_category_per_period' => $rule['cap_cat'],
                    'min_transaction_amount' => null,
                    'is_enabled' => true,
                    'sort_order' => $sortOrder++,
                ]
            );
        }
    }
}
