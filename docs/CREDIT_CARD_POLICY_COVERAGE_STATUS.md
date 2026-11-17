# Tình trạng chính sách hoàn tiền & hồ sơ MCC theo thẻ

Cập nhật: **16/11/2026**. Số liệu đọc trực tiếp từ DB `creditcard` local (chỉ đọc). Chính sách của thẻ = chính sách đang hiệu lực hôm nay.

Quy ước:
- **Đầy đủ** = có template hệ thống (chính sách hoàn tiền theo nguồn chính thức) **và** có hồ sơ MCC.
- `Tn` = id template trên DB live. `T1` = "Cashback phổ thông", template khởi đầu, **không** phải chính sách của ngân hàng.
- Nguồn, cách mô hình hoá và hạn chế engine của từng template: xem `CREDIT_CARD_NEW_TEMPLATES_RESEARCH_REPORT.md`, `CREDIT_CARD_MCC_POLICY_COVERAGE_AUDIT_REPORT.md`, và comment nguồn trong `CreditCardSeeder::seedResearchedTemplates()`.

---

## 1. Template ĐÃ ĐẦY ĐỦ trên DB live (40)

Tất cả có hồ sơ MCC (trừ T1, không phải sản phẩm ngân hàng).

| Ngân hàng | Template |
|---|---|
| VPBank | T4 StepUp Mastercard · T5 Lady Mastercard · T6 Z Card JCB · T7 Super Shopee Platinum Visa · T26 Flex Mastercard · T30 S Rewards Mastercard |
| Cake by VPBank | T10 Cake Freedom Visa · T29 Cake 2in1 Premium |
| Sacombank | T2 Uniq Visa · T22 Visa Platinum Cashback · T23 Platinum American Express |
| MB | T3 Ultimate JCB · T24 JCB Platinum · T38 JCB Gold / Classic / Modern Youth |
| MSB | T8 mDigi Mastercard · T9 Online Visa |
| LPBank | T11 Ultimate JCB |
| BIDV | T12 Cashback Online Visa · T32 Visa Cashback 360 |
| SeABank | T13 SeA-Easy Visa |
| Shinhan | T14 Supreme Visa · T27 365 Cashback Platinum · T28 MyLife Visa Bạch Kim |
| VIB | T15–T18 Max Card Visa (Starter/Plus/Pro/Elite) · T19–T21 One Card (Gold/Platinum/Signature) · T34 Online Plus 2in1 |
| UOB | T25 UOB One |
| HSBC | T31 Cash Back · T36 Live+ |
| TPBank | T33 EVO |
| OCB | T35 JCB Platinum |
| ACB | T37 Visa Signature |
| Techcombank | T39 Everyday · T40 Visa Signature |
| VietinBank | T41 Visa Platinum Cashback |

## 2. Template bổ sung ngày 16/11/2026 — ĐÃ seed lên DB live (12, T42–T53)

Có template + hồ sơ MCC (migration `2026_11_16_000001_seed_more_card_mcc_profiles`) + bậc tra cứu (49 dòng, 58 bậc). Sao lưu trước khi ghi; đối chiếu trước/sau: không bản ghi cũ nào bị đổi. Tổng template hệ thống: **53**.

| Ngân hàng | Template | Ghi chú |
|---|---|---|
| Sacombank | T42 `sacombank-tiki-platinum` | Tiki 10% (không mô hình 15% 180 ngày đầu) |
| OCB | T43 `ocb-igen-mastercard-platinum` | Apple/Google Pay không mô hình |
| OCB | T44 `ocb-mastercard-lifestyle` | Điều kiện ≥7 giao dịch/kỳ không mô hình |
| Techcombank | T45–T48 `techcombank-spark-du-lich` / `-thoi-trang` / `-am-thuc` / `-online` | Mỗi lĩnh vực khách chọn là 1 template; lĩnh vực Giải trí chưa có danh mục |
| BVBank (Bản Việt) | T49 `bvbank-visa-ms` · T50 `bvbank-jcb-ms` | Trần chung nhiều sàn bị engine áp theo từng danh mục |
| Shinhan | T51–T53 `shinhan-visa-hi-point-chuan` / `-vang` / `-bach-kim` | Chỉ mô hình đối tác Shopee |

### Sửa Shinhan Supreme (T14) ngày 16/11/2026

Chính sách mẫu chỉ có Shopee cho nhóm TMĐT và thiếu Điện máy, Nhà sách so với điều khoản (Phụ lục 1). Migration `2026_11_16_000002_add_missing_shinhan_supreme_categories` thêm 12% cho Lazada, Tiki, TikTok, Sàn TMĐT, Điện máy, Nhà sách vào bậc 2 và 3 (chỉ thêm, không sửa rule cũ). **Chính sách đã gắn vào thẻ người dùng là bản sao độc lập, chưa được cập nhật.**

### Combo TMĐT / Mua sắm trực tuyến (16/11/2026)

Migration `2026_11_16_000003_ecommerce_and_online_shopping_combos`:
- Combo `san-thuong-mai-dien-tu` đổi tên **"Combo sàn TMĐT"**, thêm danh mục "Sàn thương mại điện tử" (cùng Shopee, Tiki, Lazada, TikTok).
- Combo mới **"Combo Mua sắm trực tuyến"** (`combo-mua-sam-truc-tuyen`): Mua sắm trực tuyến, Sàn TMĐT, Shopee, Lazada, TikTok, Tiki, Chi tiêu nước ngoài, Ứng dụng số.
- Shinhan Supreme (T14): 5 rule sàn lẻ → 1 rule Combo sàn TMĐT 12%.
- T1 Cashback phổ thông, T4 VPBank StepUp, T12 BIDV Cashback Online: rule "Mua sắm trực tuyến" → Combo Mua sắm trực tuyến (giữ tỷ lệ, khoảng chi tiêu, trần). Rule riêng của từng sàn (vd. Shopee 2,5% của T1, Shopee/TikTok 4–6% của T12) vẫn ưu tiên hơn combo.
- Áp lại cho **26 thẻ** có chính sách trùng khớp mẫu (chưa chỉnh riêng), hiệu lực từ đầu kỳ hiện tại; 19 thẻ đã chỉnh riêng giữ nguyên.

## 3. Sản phẩm CÒN THIẾU chính sách hoàn tiền + hồ sơ MCC

### 3.1 Đã tìm nhưng chưa có dữ liệu chính thức dùng được

| Sản phẩm | Lý do |
|---|---|
| VIB LazCard, VIB Super Card | vib.com.vn trả 403 với truy cập tự động |
| VPBank MWG | Trang chỉ nêu 10% MWG / 4% thời trang–ăn uống, không có trần; PDF tìm được là chương trình giảm 500k |
| VPBank Prime | Không có thẻ tín dụng Prime; chỉ có thẻ ghi nợ Visa Prime Platinum ("hoàn tới 3%", không chi tiết) |
| Eximbank Violet | File điều khoản hoàn tiền trả 404; tỷ lệ mới (10% → 5%) chưa xác minh từ nguồn chính thức |
| HDBank EZ, HDBank Vietjet | Không tìm thấy thẻ "EZ"; thể lệ Vietjet tìm được là bản 2023 |
| CIMB (tín dụng, ghi nợ) | Không phân giải được tên miền cimb.com.vn |
| UOB Lazada (thẻ Lazada Citibank cũ) | Trang UOB VN render bằng JS, không đọc được nội dung |
| Techcombank "thẻ đen" | Không có sản phẩm tên "Black"; nếu là Visa Signature thì đã có T40 |

### 3.2 Sản phẩm user đang dùng nhưng chưa nghiên cứu

VCB (Signature / thẻ khác) · Woori (thẻ Vàng, thẻ khác) · NCB Platinum · UOB PRVI Miles · MSB Signature · VIB Travel Elite · VIB Family Link · VIB Cashback · SHB Cashback · BIDV JCB Hybrid · VPBank Diamond World · MB Cashback · ACB (thẻ chưa rõ tên).

## 4. Thẻ user cần xử lý

Không ghi tên chủ thẻ; dùng id thẻ (`credit_card_user_cards.id`).

### 4.1 Đã có template phù hợp, chỉ cần gắn

| Thẻ | Đang gắn | Nên gắn |
|---|---|---|
| #131 Tech Everyday BB | — | T39 |
| #146 TCB Every Day, #181 Every Day Techcombank | T1 | T39 |
| #147 Seabank | — | T13 |
| #110 Shinhan Mylife | — | T28 |
| #123 VIB MAX Elite | — | T18 |
| #126 VIB MAX Pro (chưa có ngân hàng) | — | T17 |
| #176 MB Bank JCB Ultimate | — | T3 |
| #149 VP Lady | — | T5 |
| #177 Cake Freedom | T1 | T10 |
| #129 Tech Spark | — | Template Spark theo lĩnh vực đã chọn (sau khi seed mục 2) |

### 4.2 Gắn sai / lẫn template ngân hàng khác

Một số thẻ bị bộ chặn từ khoá sản phẩm (`applicable_product_match`) chặn khi gắn tự động vì tên thẻ khác tên sản phẩm. Cần gắn tay hoặc sửa tên thẻ.

| Thẻ | Đang gắn | Vấn đề | Nên gắn |
|---|---|---|---|
| #32 HSBC Cashback | tự tạo + T2 (Sacombank Uniq) | sai ngân hàng | T31 |
| #35 MB JCB Platium | T9 (MSB) + T3 | sai ngân hàng | T24 |
| #37 Sacombank American Express | T2 | sai sản phẩm | T23 |
| #38 Sacombank CashBack | T2 | sai sản phẩm | T22 |
| #62 Techcombank | T12 (BIDV) | sai ngân hàng | cần xác nhận thẻ |
| #42, #45 ACB Visa Signature | T13 (SeABank) + T37 | thừa T13 | chỉ T37 |
| #56 TCB Visa Signature | T2 (Sacombank) + T40 | thừa T2 | chỉ T40 |
| #139 Cake Freedom | T8 (MSB) + T10 | thừa T8 | chỉ T10 |
| #13 Shopee (VPBank) | T2 (Sacombank) + T7 | thừa T2 | cần xác nhận |
| #68 VPBank Diamond World | T4 (StepUp) | sai sản phẩm | chưa có template |
| #175 Thẻ VP ăn uống | T6 (Z JCB) | có thể là Flex (T26) | cần xác nhận |

### 4.3 Tên thẻ chưa đủ rõ để chọn template

| Thẻ | Ứng viên |
|---|---|
| #98 Vib one card, #169 VIB OneCard (T1) | T19 / T20 / T21 (hạng?) |
| #95 MAX VIB, #108 VIB MAX (T1) | T15–T18 (hạng?) |
| #93 Thẻ MB JCB, #105 Mb platium | T3 / T24 / T38 |
| #47 Cake | T10 / T29 |
| #111 Sacombank Cashback (tự tạo), #170 Sacombank (T1) | T22? |
| #26 Thẻ Vietin Bank (T1) | T41? |
| #27, #77, #135 Techcombank (T1 hoặc trống) | T39 / T40 / Spark |
| #134, #164 UOB | T25? |
| #79 TPbank | T33? |
| #174 HSBC | T31 / T36 |
| #22 Shinhan Xanh, #78, #144 Shinhan | T14 / T27 / T28 / Hi-Point |
| #36, #67, #80 MB · #163, #167, #173 VIB | chưa rõ sản phẩm |

### 4.4 Thẻ thuộc sản phẩm chưa có template (xem 3.2)

#17 BIDV JCB Hybrid · #55 VIB Family Link · #60 ACB · #66 NCB · #70, #107, #152 Woori · #82, #113, #151, #166 VCB · #85 MB Cashback · #91, #116 UOB PRVI Miles · #120 VIB Cashback · #125 VIB Super · #153 MSB Signature · #154 VIB Travel Elite · #155 SHB Cashback · #179 VP World · #180 HD EZ Gold.

#18 "Chi tiêu tài khoản" không phải thẻ tín dụng.
