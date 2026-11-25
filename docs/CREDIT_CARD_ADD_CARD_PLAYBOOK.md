# Quy trình thêm thẻ tín dụng mới (mẫu thẻ hệ thống)

Cập nhật: 20/11/2026, sau khi thêm MSB Visa Travel, Eximbank Visa Platinum Cash Back và SeABank Visa FlexCard.

Làm theo tài liệu này là thêm được một dòng thẻ mà **không cần đọc lại code**. Một lần thêm gồm 6 phần, theo thứ tự:

1. Nguồn chính thức (thể lệ hoàn tiền, biểu phí).
2. Mẫu chính sách và luật tính tiền: plan trong seeder.
3. Hồ sơ MCC, phí, chu kỳ, lưu ý: một migration dữ liệu.
4. Dữ liệu "Tra cứu MCC": file data.
5. Test.
6. Áp lên DB đang chạy bằng các lệnh có sẵn.

Ví dụ hoàn chỉnh nên copy: commit thêm `msb-visa-travel` và `eximbank-visa-platinum-cashback`.

---

## 1. Thu thập thông tin

### 1.1 Chỉ dùng nguồn chính thức

Nguồn hợp lệ là trang ngân hàng, PDF thể lệ và biểu phí.

- Trang ngân hàng chặn bot (403/503, ví dụ mbbank.com.vn): **không** giả User-Agent để lách. Nhờ user gửi file.
- Đọc PDF: tải bằng WebFetch (file lưu trong `tool-results`), rồi mở bằng **Read** (Read đọc PDF trực tiếp, kể cả bảng). Không cần poppler.
- Có nhiều bản thể lệ: dùng bản có **ngày hiệu lực mới nhất** và ghi ngày đó vào note.

### 1.2 Checklist thông tin cần có

Mục nào không tìm được thì ghi vào **Lưu ý hồ sơ** (mục 6.6), không bịa.

| Nhóm | Cần lấy | Lưu ở đâu |
|---|---|---|
| Hoàn tiền | Tỷ lệ từng lĩnh vực + **danh sách MCC** của lĩnh vực | Seeder (rule) + hồ sơ MCC (dòng `included`) |
| | Mức hoàn cho chi tiêu khác (0% nếu không hoàn) | Seeder (`fallback`) |
| | Trần: theo giao dịch / lĩnh vực / kỳ / năm | Seeder (`cap_tx`, `cap_cat`, `cap` của bậc) |
| | Điều kiện tổng chi tiêu theo kỳ (bậc) | Seeder (`tiers` min/max) |
| | Giao dịch tối thiểu | Seeder (`min_tx`) |
| | Chu kỳ: kỳ sao kê hay tháng dương lịch | Migration (`cashback_cycle`) |
| | Loại trừ (MCC hoặc loại giao dịch) | Hồ sơ MCC (dòng `excluded`) |
| | Cách nhận tiền, ngưỡng đổi điểm, hạn điểm | Note hồ sơ |
| Phí | Phí thường niên, mức chi tiêu miễn phí | Hồ sơ: `annual_fee_primary`, `annual_spend_for_annual_fee_waiver` |
| | Phí ngoại tệ (%), lượt phòng chờ/năm | Hồ sơ: `foreign_fee_percent`, `lounge_visits_per_year` |
| Mở thẻ | Mở online, mở sang ngang, khuyến mãi mở thẻ + hạn | Hồ sơ: `online_application`, `card_to_card_issuance`, `welcome_offer`, `welcome_offer_until` |

### 1.3 Quy ước dữ liệu (bắt buộc)

- **NULL = chưa rõ**, khác 0. "Miễn phí", nhiều hạng hoặc không rõ số ⇒ để NULL, giải thích trong note.
- `card_to_card_issuance`: chỉ ghi `true` khi ngân hàng công bố. Không thấy thì để NULL, không ghi `false`.
- `lounge_visits_per_year`: chỉ tính lượt miễn phí cố định. Lượt theo doanh số hoặc khuyến mãi ghi vào note. `0` nghĩa là trang chính thức không có quyền lợi phòng chờ.
- `foreign_fee_percent`: tổng phí một giao dịch ngoại tệ theo biểu phí chuẩn (cộng các cấu phần nếu ngân hàng tách ra).
- Phí thu theo quý/tháng: cột phí vẫn lưu **số quy năm**, kèm `annual_fee_cycle_months` (3/1).
- Chương trình có thời hạn: ghi ngày hiệu lực vào `description` và note.

---

## 2. Dịch thể lệ thành luật tính tiền

### 2.1 Danh mục hệ thống thường dùng (slug)

| slug | Tên | slug | Tên |
|---|---|---|---|
| `am-thuc-an-uong` | Ẩm thực & Ăn uống | `y-te-benh-vien` | Y tế & Bệnh viện |
| `sieu-thi-tien-loi` | Siêu thị | `giao-duc-hoc-phi` | Giáo dục & Học phí |
| `goi-xe-di-chuyen` | Di chuyển (Grab, taxi…) | `bao-hiem` | Bảo hiểm |
| `ve-may-bay-du-lich` | Vé máy bay & Du lịch | `khach-san-luu-tru` | Khách sạn & Lưu trú |
| `chi-tieu-nuoc-ngoai` | Chi tiêu nước ngoài Online | `chi-tieu-nuoc-ngoai-offline` | Chi tiêu nước ngoài Offline |
| `mua-sam-truc-tuyen` | Mua sắm trực tuyến | `san-thuong-mai-dien-tu` | Sàn TMĐT |
| `shopee` / `lazada` / `tiki` / `tiktok` | Từng sàn | `thoi-trang` | Thời trang |
| `xang-dau` | Xăng dầu | `hoa-don-dien-nuoc-internet` | Hóa đơn |
| `ung-dung-so-dich-vu-giai-tri` | Ứng dụng số & giải trí | | |

- **Chỉ có trên DB đang chạy, không có trong seeder:** `dien-may`, `nha-sach`, `cua-hang-tien-loi`, `cham-soc-sac-dep`, `nha-thuoc`. Muốn dùng thì phải đi qua combo (combo bỏ qua danh mục thiếu).
- **Danh mục đặc biệt, không đặt rule:** `chi-tieu-khac` (tính theo mức "còn lại"), `chi-tieu-khong-hoan-tien`, `chi-tieu-khong-tinh-doanh-so`.
- Danh sách combo hiện có: màn hình **Quản trị → Combo danh mục**.

### 2.2 Cách cấu hình

| Thể lệ nói | Cấu hình |
|---|---|
| Mỗi lĩnh vực một trần riêng | Rule danh mục + `cap_cat` |
| Nhiều lĩnh vực **dùng chung một trần** | Trần đặt ở **bậc** (`cap`) + `counts_cap => true` cho từng rule |
| Một tỷ lệ cho cả nhóm danh mục | Rule `combo` (combo phải có sẵn trên DB) |
| Chi tiêu khác x% | `fallback.percent`. `counts_cap => true` nếu phần này cũng chịu trần chung |
| Chỉ hoàn khi tổng chi kỳ ≥ N | Bậc 1 `[0, N)` không rule, fallback 0; bậc 2 `[N, ∞)` có rule |
| Tính theo tháng dương lịch | Migration đặt `cashback_cycle = calendar_month` |

**Bẫy đã gặp:**

- `cap_cat` của rule **combo** áp cho **từng** danh mục trong combo, không dùng chung. Muốn trần chung thì đặt trần ở bậc.
- Engine tự xếp rule danh mục trước, combo sau. Trong test, thứ tự rule kỳ vọng phải theo thứ tự đó.
- `match` (từ khoá tên thẻ) chỉ dùng để **gợi ý** mẫu, không chặn gắn. Chọn từ khoá ngắn mà tên thẻ user hay gõ (vd. `travel`, `cash`).
- **Thẻ cho tự chọn danh mục** (VPBank Flex, Cake, SeABank FlexCard, Liobank): từ 22/11/2026 dùng "danh mục tự chọn" (`PolicyChoiceService`). Trong plan seeder: khai báo rule cho **mọi** lựa chọn, lựa chọn chưa chọn thêm `'enabled' => false`; thêm khoá `'choice' => ['min', 'max', 'change_rule', 'options' => [['key', 'label', 'detail', 'targets' => ['cat:<slug>' | 'combo:<slug>']]]]` (seeder tự ghi `choice_config` + `option_hint`). `mcc-map-build` ánh xạ cả rule đang tắt. Lưu ý: tab Hoàn tiền ở Hồ sơ thẻ chỉ so rule đang bật ⇒ dòng hồ sơ của lựa chọn đang tắt hiện "Chưa đối chiếu"/"Cần xem". Mẫu: plan `ocb-liobank` + migration `2026_11_23_000001`.
- Trần thay đổi theo tổng chi tiêu (vd. dưới 10tr 300k, 10–50tr 600k, trên 50tr 1tr): mỗi mức một bậc, rule lặp lại ở từng bậc. Bậc là nửa mở `[min, max)` nên đúng ngưỡng trên rơi vào bậc sau; ghi lại nếu thể lệ khác.
- **Nhóm tự đăng ký** (VIB Cash Back, Family Link): dòng hồ sơ của nhóm không có rule bị `mcc-map-build` gán theo danh mục mặc định của MCC (`partial_mcc_default`), có thể sai nhóm. Ví dụ 8351 (chăm sóc trẻ em) mặc định Giáo dục, nhưng Family Link xếp vào Y tế. Sau `--write`, xem CSV và xoá dòng `source = profile` sai (dòng admin đã có). Chạy lại `--write` sẽ sinh lại dòng đó.
- Thể lệ xét bậc theo **kỳ sao kê liền trước** (VIB): engine chỉ xét kỳ hiện tại ⇒ dùng chi tiêu kỳ hiện tại, ghi "không cấu hình" vào mô tả và Lưu ý.
- Điều kiện engine không mô phỏng được: ghi "không cấu hình" vào `description` và Lưu ý hồ sơ. Ví dụ: mức hoàn tối thiểu mỗi tháng, ngưỡng đổi điểm, theo kênh Apple Pay, theo merchant cụ thể.

### 2.3 Lĩnh vực chỉ đúng một phần theo MCC

Ví dụ MSB Travel: "ăn uống **ở nước ngoài**" dùng MCC 5812–5814, trùng với ăn uống trong nước.

- Rule đặt trên `chi-tieu-nuoc-ngoai-offline`.
- Ánh xạ tay MCC 5812–5814 có hai dòng:
  - danh mục chính `chi-tieu-khac`;
  - danh mục phụ `chi-tieu-nuoc-ngoai-offline`.
- Kết quả:
  - user chọn "nước ngoài" ⇒ giữ (6%);
  - user chọn "Ẩm thực" ⇒ đổi về Chi tiêu khác (0%), có popup cho user chọn giữ.

Mẫu code: hàm `mapForeignDining` trong migration `2026_11_20_000002`.

---

## 3. Viết code (5 file)

| # | File | Việc |
|---|---|---|
| 1 | `database/seeders/CreditCardSeeder.php` | Thêm plan vào mảng `$plans` của `seedResearchedTemplates()`. Đặt `sort_order` = số lớn nhất + 1, kèm khối comment nguồn |
| 2 | `database/migrations/creditcard/<ngày>_seed_<thẻ>_profiles.php` | **Copy** `2026_11_20_000002_seed_msb_travel_and_eximbank_cashback_profiles.php`, sửa `profiles()` và `TODOS` |
| 3 | `database/data/credit_card_mcc_row_benefits.php` | Thêm khoá slug. Mỗi dòng `included` (đúng `category_name`) một mảng bậc `pct/cap/cap_period/cap_unit/cond` |
| 4 | `tests/Feature/CreditCard/ResearchedTemplatesPolicyTest.php` | Thêm vào `PLANS` (khoá rule là `cat`, không phải `category`), tăng số đếm `count(self::PLANS)`, thêm 1 test hành vi (tỷ lệ + trần) |
| 5 | (nếu cần) `tests/Feature/CreditCard/ProfileNotesAdminTest.php` | Thêm assert cho migration hồ sơ mới |

### 3.1 Plan seeder (mẫu)

```php
[
    'slug' => 'eximbank-visa-platinum-cashback',
    'name' => 'Eximbank Visa Platinum Cash Back',
    'sort_order' => 83,
    'bank' => 'eib',              // slug ngân hàng, xem bảng banks
    'match' => 'cash',            // từ khoá tên thẻ (gợi ý)
    'description' => '… (ghi ngày hiệu lực thể lệ, điều kiện không cấu hình) …',
    'tiers' => [[
        'name' => 'Toàn bộ chi tiêu hợp lệ', 'min' => 0, 'max' => null,
        'cap' => '1000000.00',                                   // trần chung của bậc
        'fallback' => ['percent' => '0.300', 'counts_cap' => true],
        'rules' => [
            ['category' => 'y-te-benh-vien', 'percent' => '8.000', 'counts_cap' => true],
            // ['combo' => 'slug-combo', 'percent' => …, 'cap_cat' => …, 'min_tx' => …]
        ],
    ]],
],
```

**Slug ngân hàng dễ nhầm:**

| slug | Ngân hàng | slug | Ngân hàng |
|---|---|---|---|
| `vccb` | BVBank | `bvb` | Bảo Việt |
| `shbvn` | Shinhan | `shb` | SHB |
| `stb` | Sacombank | `seab` | SeABank |
| `eib` | Eximbank | `msb` | MSB |
| `tcb` | Techcombank | `vietinbank` | VietinBank |

### 3.2 Hồ sơ MCC trong migration

- Mỗi dòng `included` dùng `category_name`, `description`, `note`, `codes`.
- **Đặt tên dòng chứa từ khoá** để bộ sinh ánh xạ tự khớp danh mục:

  | Từ khoá trong tên dòng | Danh mục khớp |
  |---|---|
  | "ăn uống", "nhà hàng" | Ẩm thực |
  | "grab", "taxi", "di chuyển" | Di chuyển |
  | "du lịch", "hàng không", "vé máy bay" | Vé máy bay & Du lịch |
  | "khách sạn" | Khách sạn |
  | "bảo hiểm" | Bảo hiểm |
  | "bệnh viện", "y tế" | Y tế |
  | "giáo dục" | Giáo dục |
  | "siêu thị" | Siêu thị |
  | "shopee", "tmđt"… | Sàn tương ứng |

  Danh sách đầy đủ: `ALIASES` trong `app/Services/CreditCard/PolicyMccCategoryMapBuilder.php`.
- Dòng tên chứa "khác" hoặc "còn lại" được coi là mức cơ bản: không ánh xạ.
- MCC không có trong bảng mã MCC sẽ tự động được ghi vào note hồ sơ, không tự tạo mã mới (ví dụ dải hãng bay 3000–3298).
- Migration chỉ điền **ô trống** và chỉ tạo hồ sơ khi mẫu **chưa có** hồ sơ, nên chạy lại an toàn.

---

## 4. Chạy test

```bash
php -d max_execution_time=0 vendor/bin/phpunit tests/Feature/CreditCard/ResearchedTemplatesPolicyTest.php
php -d max_execution_time=0 vendor/bin/phpunit tests/Feature/CreditCard/ProfileNotesAdminTest.php
php -d max_execution_time=0 vendor/bin/pint <các file vừa sửa>     # chỉ pint file của mình
```

---

## 5. Áp lên DB đang chạy (đúng thứ tự)

```bash
# 0. Sao lưu
php artisan credit-card:backup --verify

# 1. Tạo mẫu + chính sách (chỉ slug mới; slug đã có sẽ bị bỏ qua, không ghi đè)
php artisan credit-card:seed-templates <slug1> <slug2> --dry-run
php artisan credit-card:seed-templates <slug1> <slug2>          # in ra #id từng mẫu

# 2. Hồ sơ MCC + phí + chu kỳ + lưu ý (migration ở bước 3.2)
php artisan credit-card:migrate:status                            # chỉ migration mới ở trạng thái Pending
php artisan credit-card:migrate

# 3. Bảng ánh xạ MCC → danh mục (chạy thử, đọc CSV, rồi ghi)
php artisan credit-card:mcc-map-build --template=<id1> --template=<id2>
php artisan credit-card:mcc-map-build --template=<id1> --template=<id2> --write

# 4. Dữ liệu "Tra cứu MCC": chỉ nạp slug mới (lọc ra file tạm, KHÔNG nạp lại cả file)
php -r '$d=require "database/data/credit_card_mcc_row_benefits.php"; file_put_contents($argv[1],"<?php\nreturn ".var_export(array_intersect_key($d,array_flip(array_slice($argv,2))),true).";\n");' <file_tạm.php> <slug1> <slug2>
php artisan credit-card:import-mcc-row-benefits --file=<file_tạm.php>

# 5. Nếu có sửa route/view/CSS
php artisan route:cache && php artisan view:clear && npm run build
```

**Lưu ý khi chạy:**

- Bước 4 trên PowerShell: lệnh `php -r '…'` bị lỗi trích dẫn chuỗi. Viết đoạn lọc thành file `.php` tạm rồi chạy.
- `credit-card:migrate` chạy **mọi** migration đang chờ, kể cả của người khác. Nếu `migrate:status` có migration lạ đang chờ, chỉ chạy file của mình: `php artisan migrate --database=creditcard --path=database/migrations/creditcard/<file>.php`.
- Lỡ sửa migration hồ sơ sau khi đã chạy: nếu `up()` an toàn khi chạy lại, gọi lại bằng `php artisan tinker --execute="(require base_path('<file>'))->up();"`.

**Quan trọng về thứ tự:**

- Phải chạy **bước 1 trước bước 2**. Migration hồ sơ tự bỏ qua khi chưa có mẫu, và một khi đã bị đánh dấu là đã chạy thì sẽ không chạy lại.
- Nếu lỡ chạy sai thứ tự: chép migration sang file tên mới rồi chạy lại.

**Kiểm tra sau khi áp:**

- Trang **Quản trị → Lưu ý hồ sơ**: tìm theo tên thẻ, xem mục "Còn thiếu".
- CSV của bước 3 nằm trong `storage/app/backups/credit-card/mcc-map-build-*.csv`:
  - `matched_name` là dòng khớp được;
  - `unmatched` là dòng chưa có ánh xạ. Hoặc thêm ánh xạ tay (`source = admin`), hoặc chấp nhận để như vậy.

**Hoàn tác:**

- Xoá các dòng của mẫu mới: `credit_card_policy_mcc_category_maps`, `credit_card_policy_mcc_profiles` (xoá theo cascade) và template/policy, lọc theo `template id`.
- Hoặc khôi phục từ bản `credit-card:backup`.
- Mẫu mới chưa có thẻ user nào nên hoàn tác không ảnh hưởng dữ liệu tiền.

---

## 6. Kiểm tra ở trang "Hồ sơ thẻ"

Từ 22/11/2026, "Quản lý MCC" và "Lưu ý hồ sơ" đã gộp thành **Quản trị → Thẻ tín dụng → Hồ sơ thẻ** (`/admin/credit-card/profiles`; 2 đường dẫn cũ tự chuyển về đây).

- **Danh sách**: mỗi mẫu một nhãn trạng thái (Lệch / Nguồn cũ / Còn thiếu / Đủ / Chưa có hồ sơ), lọc ngay khi gõ.
- **Tab Hoàn tiền**: đối chiếu luật đang áp với tỷ lệ/trần của "Tra cứu MCC" (`CardProfileAuditService`). Sau khi thêm thẻ, mở tab này: không được có dòng "Lệch"; dòng "Cần xem" là danh mục có luật mà hồ sơ không có dòng tương ứng.
- **Tab Tài liệu**: tải file thể lệ/biểu phí, ghi loại, **ngày ban hành**, hiệu lực từ–đến, link gốc, ngày tra; đánh dấu "Đang áp dụng" (bản cũ cùng loại tự chuyển "Đã thay thế") và gắn làm **căn cứ cho phiên bản luật**. Tài liệu hết hiệu lực ⇒ mẫu hiện "Nguồn cũ".

Mục "Còn thiếu" và ô "Lưu ý" (mô tả dưới đây) nằm ở tab Tổng quan. Mỗi mẫu thẻ có:

- **Còn thiếu**, do hệ thống tự kiểm tra:
  - chưa có hồ sơ MCC hoặc bảng ánh xạ;
  - phí thường niên trống (hoặc chỉ có số từ RCGV);
  - phí ngoại tệ, phòng chờ, mở online, mở sang ngang đang trống;
  - khuyến mãi mở thẻ đã hết hạn;
  - chưa chọn danh mục quota.
- **Ghi chú hồ sơ có nhắc**: các câu trong note hoặc mô tả có chứa "chưa xác minh", "không cấu hình", "chưa có trong MCC master"…
- **Lưu ý**: ô ghi chú tự do, sửa và lưu trực tiếp trên trang (cột `credit_card_policy_templates.profile_todo`). Migration hồ sơ điền sẵn nội dung ban đầu qua `TODOS`.

Mặc định trang chỉ hiện các mẫu còn thiếu; tick **Hiện cả thẻ đã đủ** để xem tất cả. Khi đã tìm được thông tin:

- Điền ở **Quản lý MCC** (phí, phòng chờ…) hoặc ở màn hình chính sách.
- Xoá dòng tương ứng trong ô Lưu ý.

---

## 7. Checklist hoàn tất

- [ ] Nguồn chính thức + ngày hiệu lực được ghi trong `description` và note hồ sơ.
- [ ] Plan seeder + test cấu trúc + test hành vi đều đạt.
- [ ] Migration hồ sơ: chỉ điền ô trống, có `TODOS` liệt kê phần còn thiếu.
- [ ] Đã sao lưu → seed-templates → migrate → mcc-map-build (thử rồi ghi) → import row benefits.
- [ ] Đã kiểm tra đối chiếu MCC (`MccCategoryResolver::resolve`) cho vài MCC tiêu biểu.
- [ ] Lưu ý hồ sơ phản ánh đúng phần còn thiếu.
- [ ] Không commit khi user chưa yêu cầu.
