# HoanTienAff — Ghi chú bàn giao phiên làm việc (cập nhật 04/11/2026)

File này dành cho phiên Claude Code mới: đọc file này trước, sau đó mới đến `docs/PROJECT_KNOWLEDGE_BASE.md`,
`docs/CODEMAP.md` và `docs/CREDIT_CARD_README.md` khi cần chi tiết.

---

## 1. Dự án

- Website hoàn tiền mua sắm **hoantien.xyz** (Laravel 12). Người dùng dán link sản phẩm, hệ thống tạo link affiliate (Shopee, Lazada, TikTok, AccessTrade…), đồng bộ đơn hàng, cộng cashback vào ví và cho rút tiền (VietQR).
- Có thêm **module thẻ tín dụng** tại `/thetindung`: theo dõi chi tiêu theo kỳ sao kê, cashback theo chính sách từng thẻ, sao kê, báo cáo, gợi ý nên quẹt thẻ nào, so sánh thẻ.
- Code chạy local trên XAMPP Windows: `C:\xampp\htdocs\hoantienaff`. Branch đang làm là `toi-uu-toc-do-tao-link`, PR vào `main`.

## 2. Ràng buộc bắt buộc (người dùng đã dặn)

- **Trả lời bằng tiếng Việt.**
- **Chỉ commit hoặc push khi được yêu cầu.** Hiện còn rất nhiều thay đổi chưa commit (xem mục 6).
- **Không sửa code queue worker. Không kill `php.exe`** (`taskkill`, `Stop-Process`): queue worker đang chạy thật. Muốn dừng tác vụ nền của chính mình thì dùng TaskStop.
- Giữ `APP_ENV=local`. **Không đổi VAPID keys trong `.env`.**
- Không tải Xdebug và không tìm cách lách việc này (người dùng đã từ chối).
- **Dữ liệu phí thẻ chỉ lấy từ nguồn chính thức:**
  - Phí "miễn phí" không được ghi là 0.
  - Phí nhiều bậc thì để NULL.
- **Payout Mức B: chưa bắt đầu**, chỉ làm khi được giao.
- Task Scheduler do người dùng tự chạy bằng `scripts/schedule/update-sync-schedule.ps1` (quyền Admin). Không tự sửa lịch.
- Thiết kế giao diện theo skill `thiet-ke-giao-dien`. Người dùng thường gửi file mockup HTML (v2, v3…) và yêu cầu áp dụng.

## 3. Stack và lệnh hay dùng

- Laravel 12, Blade components, Alpine.js, Tailwind + Vite.
- **Sau khi sửa view hoặc CSS** phải chạy `npm run build`, rồi `php artisan view:clear`.
- DB chính là MySQL. Module thẻ dùng connection riêng **`creditcard`**.
- **Chạy test:**
  - Test dùng sqlite `:memory:`, nên chạy song song được.
  - **Không chạy cả thư mục một lần**: sẽ vượt `max_execution_time=300` và timeout 10 phút của tool.
  - Cách chạy: mỗi lần một file, thêm `-d max_execution_time=0`:
    ```
    php -d max_execution_time=0 vendor/bin/phpunit tests/Feature/CreditCard/XxxTest.php
    ```
  - Khi cần chạy cả bộ thì chia 4 nhóm chạy nền, dùng `--log-junit` rồi đọc file XML.
- Alpine trong Blade:
  - Muốn bật/tắt class tĩnh thì dùng `:class` dạng object.
  - **Tránh ký tự `>` trong thuộc tính**, vì regex trong test dùng `[^>]*`. Viết `! (x < 100)` thay cho `x >= 100`.

## 4. Module thẻ tín dụng — các điểm chính

### Trang Tổng quan `/thetindung` (thiết kế v3)

- **Nguồn dữ liệu duy nhất là `app/Services/CreditCard/CreditCardOverviewPageService.php`.** SSR và API `credit-cards.api.overview` (`/thetindung/api/tong-quan`, trả về `{data: ...}`) dùng chung service này.
- **Dữ liệu từng thẻ (`cardPayload`):**
  - `target` = `desired_spend`, tức mục tiêu cá nhân (có thể null).
  - `cashback.cap_left`.
  - `quotas[]`: label, rate, used, max, remaining, room, percent.
  - `policy_rows`: lấy từ `min_total_spend` của chính sách và `spend_qualification`.
  - `tip`: gợi ý "Nên làm".
- **Logic `actionTip`:**
  1. Ưu tiên điều kiện chính sách chưa đạt.
  2. Nếu không có, chọn danh mục còn nhiều cashback nhất, kẹp theo trần cashback còn lại của thẻ.
  3. Thẻ đã hết kỳ chi tiêu thì không có tip.
- **View:**
  - `resources/views/components/credit-card/overview/card.blade.php`
  - `cards-toolbar.blade.php` (7 lựa chọn hiển thị)
  - `resources/views/credit-card/partials/overview-js.blade.php`: localStorage key `cc-display-v3`, các hàm `cardPct`, `cardGoalLabel`, `hideTips`.
- **CSS:** `resources/css/credit-card-ui.css`. Breakpoint 900px.
  - Bản v2 cũ đã sao lưu ở scratchpad, không cần nữa.
- **Số tiền dạng gọn** (366K, 3,43tr) dùng `CreditCardMoneyFormatter::compact()` (port của `sk()` trong mockup). Bản JS tương ứng là `cardGoalLabel` trong overview-js.
- **Chỉnh UI mới nhất (04/11):**
  - Danh mục có nhãn tỉ lệ `10%` (`.qrow .rate`).
  - Chữ "cần chi X" in đậm, màu cam (`b.need`).
  - Ô "Đã chi kỳ này" ghi "Thiếu Xtr" hoặc "✓ Đã đạt" thay cho %.
  - Ô hero chia `1.25fr : 1fr` (ô Đã chi rộng hơn ô Cashback).

### Lũy kế chi tiêu (phí thường niên / miễn phí năm)

- `CreditCardCumulativeSpendService::row()` tính: cumulative = baseline + `closed_spend` (các kỳ đã đóng sau ngày baseline) + kỳ hiện tại.
  - Mỗi kỳ đã đóng ưu tiên `actual_spend` của sao kê nếu lớn hơn 0; nếu không thì cộng tổng giao dịch.
  - Tối đa 24 kỳ.
- Lỗi "qua kỳ sau bị duplicate hoặc sai số" thực chất là trước đây bị **mất** kỳ vừa đóng. Lỗi này đã sửa. Không có code nào nhân đôi sao kê.
- **Dữ liệu tồn đọng (chưa xử lý, đã báo người dùng):** thẻ id 1 (VPBank Stepup) còn một sao kê kỳ 20/08–19/09 bị chồng lấn, do trước đây đổi ngày sao kê từ 20 sang 21. Hiện không được tính vào đâu.

### Test thẻ

- Thư mục `tests/Feature/CreditCard` có 68 file, khoảng 1.620 test.
- **Lỗi có sẵn từ trước, không phải do thay đổi gần đây:**
  - `MoneyInputThousandRegressionTest::client_amount_parser_keeps_the_no_dot_branch_in_source`
  - `tests/Feature/CreditCardModuleTest`: 2 test (`credit_card_routes_do_not_override_existing_routes`, `index_shows_current_period_cashback_and_statement_date`).

## 5. Đồng bộ đơn Shopee (AddLiveTag): đơn "Không hợp lệ"

- API trả `status_code=cancelled` cho cả hai trường hợp: đơn hủy thật và **hoa hồng không hợp lệ**. Cột `commission_status` dùng để phân biệt:
  - `commission_status = "Không hợp lệ"` (order_value = 0) nghĩa là **hủy thật**.
  - `commission_status` có giá trị khác nghĩa là **đơn vẫn giao nhưng không được tính hoa hồng**. Trường hợp này hiển thị "Không hợp lệ" (màu cam).
- **Migration** `2026_11_04_100000_add_commission_status_to_affiliate_order_items.php`. Đã migrate local; **cần chạy migrate trên production khi deploy**.
- **`AffiliateOrderItem`:** các hàm `commissionInvalid()`, `commissionInvalidSql()`, `isCommissionInvalid()`, `displayStatus()`.
  - Logic ví vẫn coi `affiliate_status = 'Đã hủy'` là hủy. Nhãn "Không hợp lệ" **chỉ dùng để hiển thị**.
- **`ConversionsImporter`:**
  - `syncCommissionStatus()` backfill cột cho mọi dòng, không đụng `updated_at`, không tính là "updated".
  - `newlyCommissionInvalid()` trả về các đơn vừa chuyển sang không hợp lệ.
- **Cảnh báo:** `app/Services/AddLiveTag/ShopeeInvalidCommissionAlert.php` gửi Web Push cho admin có quyền `withdrawals.view`. Chống gửi trùng bằng `Cache::add` (giữ 90 ngày). Hàm `recent()` cấp dữ liệu cho khung cảnh báo màu vàng trên trang Admin → Đồng bộ đơn (`data-testid="shopee-invalid-commission-alert"`).
  - `ShopeeApiSyncService` trả thêm khóa `commission_invalid`. Chế độ dry-run không gửi cảnh báo.
- **Trang người dùng:** `orders/index` và `orders/show`, dashboard recent-orders, admin users/show.
  - Bộ lọc trạng thái tách riêng "Không hợp lệ" và "Đã hủy".
- **Test:** `tests/Feature/ShopeeInvalidCommissionTest.php`.
- Các đơn người dùng đã xác nhận là "nhận hàng nhưng không có hoa hồng": 261024F3W7HHKC, 261025JGQDPABC.

## 5b. Quản lý Affiliate ID (05/11)

- Admin → Hoàn tiền → **Quản lý Affiliate ID** (`/admin/affiliate-accounts`, role Admin). Mỗi tài khoản gồm tên, sàn, ID. ID được lưu mã hoá; ID bí mật hiển thị dạng che.
- Ý nghĩa của "ID" theo từng sàn:
  - Shopee / ShopeeFood: Affiliate ID.
  - TikTok: `creator_username` trên RioHub.
  - Lazada: `user_token`.
  - AccessTrade: access token.
- **Gán tài khoản cho từng người dùng:** tại Admin → Người dùng → Chi tiết (bảng `affiliate_account_user`).
- **Thứ tự chọn tài khoản:** `AffiliateAccountResolver` chọn tài khoản gán riêng (đang bật), rồi đến tài khoản mặc định của sàn, cuối cùng là cấu hình cũ (Setting/.env).
- `link_requests.affiliate_account_id` ghi lại link được tạo bằng tài khoản nào.
- **Đồng bộ đơn KHÔNG đổi**, vẫn dùng key hệ thống. Đơn của tài khoản khác chỉ về được nếu key hiện tại đọc được đơn đó.
- Extension Worker vẫn dùng tài khoản đang đăng nhập trong trình duyệt.
- **Migration** `2026_11_05_100000_create_affiliate_accounts_table`: đã migrate local, tự tạo sẵn tài khoản mặc định Shopee + ShopeeFood từ Affiliate ID cũ. **Cần chạy migrate trên production.**
- **Test:** `tests/Feature/Admin/AffiliateAccountTest.php`. 2 test AccessTrade lỗi từ trước, không do module này: `AccessTradeConfigTest::test_clearing_token_removes_it` và `AccessTradeDirectLinkTest::test_enabled_but_missing_token_falls_back_to_unsupported`.

### 5b. Cập nhật 09/11/2026: một Affiliate ID dùng cho nhiều kênh + link Reels theo kênh

- **Mô hình mới:** bảng `affiliate_account_platforms` (account, kênh, `is_default`). Mỗi ID Shopee có đủ 4 dòng kênh; dòng `is_default = 1` là ID mà kênh đang dùng. Cột `affiliate_accounts.platform` / `is_default` là dữ liệu cũ, **không còn đọc** (`platform` chỉ giữ giá trị cho cột NOT NULL).
- **Giao diện:** trang Quản lý Affiliate ID có ô chọn ID cho từng kênh ở trên cùng (`PUT admin/affiliate-accounts/channels`), kèm dòng "Đang dùng: …". Phía dưới là danh sách ID (sửa tên/ID, bật/tắt, xoá) và form thêm ID (chỉ tên + ID, chưa tự áp dụng cho kênh nào). Tắt một ID thì các kênh đang dùng ID đó quay về mặc định hệ thống.
- **Kênh quản lý trên giao diện** (`AffiliateAccount::MANAGED`): Shopee, ShopeeFood, Facebook Reels, Instagram Reels. TikTok, Lazada, AccessTrade bị ẩn khỏi trang quản trị, dữ liệu cũ (nếu có) vẫn được resolver áp dụng.
- **Link Reels:** khi tạo link Shopee, `ShopeeLinkSetBuilder` tạo thêm link riêng cho Facebook / Instagram nếu kênh có ID KHÁC link thường. Lưu ở `link_requests.channel_links` (JSON), thiếu khóa nghĩa là dùng `affiliate_url`. Comment Reels (`ReelCommentService`, `ReelBotService`) lấy link qua `LinkRequest::urlForChannel()`. Comment đã tạo trước đó giữ nguyên nội dung.
- AddLiveTag được gọi 1 lần cho MỖI Affiliate ID khác nhau, kèm tham số `aff_id` (API chọn tài khoản theo ID, dùng cookie các tài khoản đã lưu ở addlivetag.com của chủ key). Link rút gọn chỉ được nhận khi `account.aff_id` trả về đúng ID đã yêu cầu; ID chưa có cookie ở AddLiveTag (404 `no_cookie_account`) hoặc API lỗi → link `an_redir` đầy đủ cho ID đó. Lỗi 404/422 chỉ tạm ngưng riêng ID đó (breaker theo ID), lỗi mạng/401/429/5xx tạm ngưng toàn bộ 60 giây. Giới hạn API: 30 request/phút/key.
- **Migration mới (cộng thêm, không xoá dữ liệu):** `2026_11_09_100000_create_affiliate_account_platforms_table` (chép dữ liệu cũ sang bảng nối), `2026_11_09_100100_add_channel_links_to_link_requests_table`. Đã chạy local, **cần chạy trên production trước/cùng lúc deploy code**.
- **Test:** `Admin/AffiliateAccountTest`, `AffiliateChannelLinksTest`.

### 5c. Cập nhật 09/11/2026: đồng bộ đơn Shopee / ShopeeFood theo từng Affiliate ID

- **Vì sao cần:** dữ liệu đơn từ AddLiveTag / ShopeeFood KHÔNG có trường cho biết đơn thuộc Affiliate ID nào, chỉ tách được theo thông tin đăng nhập đã dùng để lấy đơn. Nên mỗi ID có API key AddLiveTag (Shopee) và cookie ShopeeFood **riêng**, lưu mã hoá ở `affiliate_accounts.sync_api_key` / `sync_cookie` (nhập ở trang Quản lý Affiliate ID, không bao giờ hiển thị lại).
- **Nhãn đơn:** `affiliate_order_items.affiliate_account_id` (chỉ để thống kê). **Không đổi** công thức hoa hồng, cashback, ví, idempotency; đơn đã có nhãn không bị chuyển sang ID khác.
- **Nguồn lấy đơn:** `OrderSyncSources` trả danh sách (ID, thông tin đăng nhập). Nguồn **hệ thống** (key/cookie cũ trong .env/file) luôn đứng đầu khi chưa ID nào có thông tin riêng → hành vi cũ không đổi; nó được gắn nhãn cho ID có thông tin trùng, hoặc ID có Affiliate ID khớp `affiliate.direct.shopee_affiliate_id`. Khi các ID đã có thông tin riêng mà hệ thống không còn key/cookie thì bỏ qua nguồn hệ thống.
- **Điểm vào:** `ShopeeApiSyncService::runAll()` và `ShopeeFoodOrderSyncService::runAll()` lặp các nguồn, gộp kết quả cùng khuôn với `run()`; một nguồn lỗi không chặn nguồn khác nhưng kết quả gộp báo thất bại (ShopeeFood chỉ ném lỗi khi MỌI nguồn lỗi). `affiliate:sync-all` và nút "Đồng bộ ngay" đều gọi `runAll()`; **Task Scheduler không đổi**. `run()` vẫn là đồng bộ một nguồn.
- **Thống kê:** trang Đồng bộ đơn thêm hàng "↳ Shopee · {tên ID}" / "↳ ShopeeFood · {tên ID}" ở bảng số đơn theo ngày/tháng và bảng hoa hồng theo tháng (`OrderSyncAccountStats`), nhóm "Chưa phân loại" cho đơn chưa có nhãn, cột "Affiliate ID" ở Đơn gần đây, và dòng "Nguồn lấy đơn theo Affiliate ID" ở thẻ trạng thái.
- **Đơn cũ:** chạy `php artisan affiliate:backfill-order-accounts` (mặc định chỉ xem trước) rồi thêm `--apply`. Chỉ điền dòng còn trống, vào ID khớp cấu hình hệ thống, không đụng tiền / `updated_at`.
- **Migration mới (chỉ thêm cột nullable):** `2026_11_09_120000_add_order_sync_credentials_and_order_account`. Đã chạy local. **Production: chạy migrate TRƯỚC khi deploy code.**
- **Khi deploy:** (1) migrate, (2) nhập API key / cookie riêng cho từng ID, (3) chạy backfill xem trước rồi `--apply`. Nếu ID thứ hai chưa có key/cookie riêng thì đơn của nó chưa về hệ thống, và hệ thống không báo lỗi riêng cho việc này.
- **Phát hiện không thuộc phạm vi:** `app/Services/ShopeeFood/ShopeeFoodCookieService.php` có ký tự BOM đầu file (đã có trong git) nên không nạp được ("Namespace declaration ... first statement"); class này không được dùng ở đâu. Trang đồng bộ dùng logic cookie riêng trong `OrderSyncController`.
- **Test:** `AffiliateOrderSyncPerAccountTest`; `AffiliateSyncAllTest` đổi mock ShopeeFood từ `run` sang `runAll`.

## 6. Trạng thái git

- Toàn bộ các việc ở mục 4 và 5, cùng nhiều thay đổi trước đó (credit card v2/v3, wallet, navigation, order-sync…), **đều chưa commit** trên branch `toi-uu-toc-do-tao-link`.
- Chạy `git status` để xem danh sách đầy đủ. Chỉ commit khi người dùng yêu cầu.
- Commit gần nhất: `bb6d88d Sua loi iPhone mat CSS khi mo lai tab cu`.

## 7. Việc có thể làm tiếp (chỉ khi được yêu cầu)

- Dọn sao kê chồng lấn của thẻ id 1 (mục 4).
- Sửa 3 test lỗi có sẵn (mục 4).
- Commit hoặc deploy, kèm `php artisan migrate` cho cột `commission_status`.
- Người dùng có thể tiếp tục tinh chỉnh UI thẻ ở `/thetindung`, thường bằng ảnh chụp màn hình. Sửa trong `card.blade.php` và `credit-card-ui.css`, sau đó build.
