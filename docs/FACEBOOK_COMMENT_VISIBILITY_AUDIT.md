# Audit Facebook Graph API – Bình luận do API tạo không hiển thị với người khác

- Ngày audit: 2026-11-07
- Loại: **READ-ONLY** (chỉ đọc code, đọc DB, gọi Graph API bằng phương thức GET)
- Phạm vi: Meta App `AutoCommentReel` (App ID `1143130378294882`), Page "Trai Cay Gia Si" (`1146529672084040`)
- Credential: báo cáo **không chứa** access token, page token, app secret, cookie hay session. Chỉ ghi trạng thái "có/không".

---

## A. Executive Summary

**Hiện tượng:** bình luận đăng qua API được ghi nhận thành công, tồn tại trên máy chủ Facebook, nhưng chỉ tài khoản "Bé Xinh" (người tạo app) thấy; các tài khoản khác không thấy. Bình luận gõ tay bằng Page thì mọi người thấy.

**Kết luận sơ bộ (chưa phải kết luận cuối):**

1. Về phía API, **không có điểm bất thường nào** ở bình luận do API tạo: tồn tại, `is_hidden=false`, đúng Page, đúng luồng bình luận của Reel, đúng ID, không đăng trùng.
2. **Khác biệt duy nhất** tìm được giữa bình luận API (không ai thấy) và bình luận thủ công (mọi người thấy) là trường `application`: bình luận API do ứng dụng `AutoCommentReel`, bình luận thủ công do `Facebook for iPhone`.
3. App `AutoCommentReel` hiện chỉ có **1 người có vai trò: 1 Administrator** (khớp với việc chỉ "Bé Xinh" thấy bình luận). Đây là bằng chứng gián tiếp phù hợp với giả thuyết "bình luận của ứng dụng chưa Live chỉ hiện với người có vai trò trong app".
4. Tuy nhiên **chưa có bằng chứng trực tiếp**: Graph API không cho đọc chế độ Development/Live, mức truy cập (Standard/Advanced) hay trạng thái App Review; và API không thể cho biết người dùng thường thấy gì. Tôi cũng không tìm thấy tài liệu chính thức của Meta khẳng định rằng bình luận của app Development bị ẩn với người khác.
5. Có một thử nghiệm không tốn giấy tờ để kiểm chứng (mục G): thêm một tài khoản Facebook thường làm **Tester** rồi xem họ có thấy bình luận API không.

---

## B. Code Flow

Nguồn: `app/Services/Social/MetaGraphClient.php`, `app/Services/Social/ReelCommentService.php`, `app/Services/Social/MetaConfig.php` (đã đọc trực tiếp, không giả định).

| Mục | Thực tế trong code |
|---|---|
| Endpoint đăng comment | `POST {graph_url}/{version}/{media_id}/comments` (`MetaGraphClient::postComment`) |
| Graph API version | `v23.0` (config `services.meta.graph_version`, mặc định `v23.0`; không bị ghi đè bằng `.env`) |
| Loại token | **Page access token** (type=`PAGE`, xác nhận bằng `debug_token`), gửi qua header `Authorization: Bearer`, không nằm trong URL |
| Nguồn token | Bảng `settings` (`social.meta.page_token`, mã hoá `Crypt`). Không có bản dự phòng trong `.env` |
| Page ID | `1146529672084040` (khớp Page "Trai Cay Gia Si") |
| `media_id` dùng để đăng | `1650169743214612` (ID Reel, lấy từ `social_reels.media_id`) |
| Payload | Chỉ `message` (form-encoded). Không có `attachment`, `parent`, v.v. |
| Kiểm tra thành công | HTTP 2xx **và** `id` là chuỗi không rỗng; lưu `id` vào `social_reel_comments.platform_comment_id` |
| Chống đăng trùng | Ràng buộc unique `(link_request_id, platform)` + bước "giành quyền đăng" (`pending/failed → publishing` bằng một `UPDATE` có điều kiện). Không có retry tự động |
| Nhầm Page token | Không thể: chỉ cấu hình **một** Page. Instagram chưa cấu hình (`ig_user_id` rỗng) |
| Ghi log | Chỉ ghi `action`, `status`, `code`; không ghi token hay body |

Ghi chú: Page thứ hai bạn nêu ("I Love Sau Rieng", `17239324221193283`) **không được cấu hình** trong hệ thống và ID này dài 17 chữ số (Page ID đang dùng dài 16). Không audit được Page này.

---

## C. API Evidence

Thời gian trong DB theo giờ Việt Nam (UTC+7); thời gian Graph API theo UTC.

### C.1. Bình luận API ghi trong DB (`social_reel_comments`, 4 dòng)

| DB id | Loại | comment_id lưu | Đăng lúc (UTC) | Status |
|---|---|---|---|---|
| 1 | Test của admin | `1650169743214612_1796728724878393` | 07:33:25 | published |
| 2 | Link của user #5 | `1650169743214612_1788307509063293` | 09:21:43 | published |
| 3 | Link của user #3 | `1650169743214612_1603274268239296` | 09:33:46 | published |
| 4 | Link của user #5 | `1650169743214612_984410001386484` | 10:02:44 | published |

### C.2. `GET /{comment_id}?fields=id,message,is_hidden,from,created_time,can_hide,can_remove,permalink_url,parent,application`

Kết quả giống nhau cho cả 4 bình luận: HTTP thành công, `is_hidden=false`, `from` = Page "Trai Cay Gia Si", `can_remove=true`, `can_hide=false`, không phải reply, có `permalink_url`, `application` = `AutoCommentReel` (id `1143130378294882`, category `Business`). Không có lỗi permission hay giới hạn truy cập.

### C.3. `GET /{reel}/comments` (ba chế độ: `filter=stream`, `filter=toplevel`, mặc định)

Cả ba chế độ cho cùng kết quả: `summary.total_count=8`, trả về 8, trong đó 7 do Page đăng, 1 của tài khoản khác, **0 bình luận `is_hidden=true`**, không có lỗi.

**Phát hiện về ID:** bình luận trả về trong danh sách có tiền tố `1639153677575140_...` (nút bình luận thực), còn ID lưu trong DB có tiền tố `1650169743214612_...` (ID video Reel). Phần số sau dấu `_` **giống hệt** và thời gian tạo trùng khớp (ví dụ `…_1788307509063293` ↔ `09:21:43`). Tức đây là **cùng một bình luận** nhìn qua hai cách đặt tên node, không phải bình luận bị đăng nhầm chỗ. Bình luận thủ công nằm trong **cùng nút** `1639153677575140` với các bình luận API.

### C.4. Bảy bình luận của Page trong luồng bình luận của Reel

| Thời gian (UTC) | Ứng dụng tạo (`application`) | `is_hidden` | Ghi trong DB? | Ghi chú |
|---|---|---|---|---|
| 07:33:25 | AutoCommentReel | false | Có (#1) | Test admin |
| 08:08:34 | AutoCommentReel | false | **Không** | Nội dung "Tinh chất cấp nước…". **Không xác định được nguồn** (xem H) |
| 09:21:43 | AutoCommentReel | false | Có (#2) | |
| 09:33:46 | AutoCommentReel | false | Có (#3) | |
| 10:02:44 | AutoCommentReel | false | Có (#4) | |
| 10:24:45 | AutoCommentReel | false | **Không** | "inbox em": comment thử có chủ đích trong phiên điều tra trước, đăng ngoài service nên không ghi DB |
| 10:48:27 | **Facebook for iPhone** | false | Không | **Bình luận thủ công** của Page |

### C.5. Đọc bằng quyền khác (thăm dò độ hiển thị công khai)

Đọc cùng bình luận bằng **app token** và **không token** đều thất bại (code 100/subcode 33 và code 104). Lỗi áp dụng **như nhau** cho cả bình luận API lẫn bình luận thủ công, nên phép thử này **không phân biệt được** gì (có thể do app chưa có tính năng đọc nội dung công khai của Page). Kết luận: **chưa đủ dữ liệu** từ hướng này.

---

## D. Manual vs API Comparison

| Tiêu chí | Bình luận API (6 cái, AutoCommentReel) | Bình luận thủ công (1 cái) |
|---|---|---|
| Comment ID | `1639153677575140_<…>` (nút bình luận thực) | `1639153677575140_2375426916557975` (cùng nút) |
| From/Page | Trai Cay Gia Si | Trai Cay Gia Si |
| Created time | 07:33–10:24 UTC | 10:48:27 UTC |
| `is_hidden` | false | false |
| Truy vấn được bằng Page token | Có | Có (qua danh sách) |
| Có trong danh sách comments | Có (cả 3 chế độ) | Có (cả 3 chế độ) |
| `application` | **AutoCommentReel** | **Facebook for iPhone** |
| Người thường thấy? (theo bạn báo) | **Không** (kể cả bình luận "inbox em" không có link) | **Có** |
| `can_hide` / `can_remove` | false / true (4 cái trong DB) | chưa lấy riêng |

Quan sát: `is_hidden=false` chỉ cho biết **Page chưa ẩn** bình luận; nó **không** nói bình luận có được Facebook phân phối cho người khác hay không. Đây chính là điểm API không trả lời được.

---

## E. Meta App Configuration

Xác định từ `debug_token` và app token (chỉ đọc):

| Mục | Giá trị |
|---|---|
| App | `AutoCommentReel`, ID `1143130378294882`, category `Business` (khớp App ID bạn nêu) |
| Privacy Policy URL (đã khai trong app) | `https://hoantien.xyz/privacy-policy` |
| Business Portfolio | `Hoan Tien XYZ`: **không kiểm tra được qua API** |
| Token | Loại `PAGE`, hợp lệ, `expires_at=0` (không hết hạn), `profile_id` = Page đúng |
| `data_access_expires_at` | `2027-02-05` (sau ngày này quyền đọc dữ liệu của token có thể cần cấp lại) |
| Permission đã cấp cho token | `pages_show_list`, `business_management`, `instagram_basic`, `instagram_manage_comments`, `instagram_content_publish`, `pages_read_engagement`, `pages_read_user_content`, `pages_manage_posts`, `pages_manage_engagement`, `instagram_manage_contents`, `public_profile` |
| Vai trò trong app | **1 Administrator**, không có Developer/Tester |
| Page | `not_verified`, 472 người theo dõi, `is_published=true` |
| Reel | Quyền riêng tư `EVERYONE` (Công khai), `can_comment=true`, thuộc đúng Page |

**Phân biệt các khái niệm (theo đúng yêu cầu):**

1. *Permission đã cấp cho token*: **đã xác nhận**; `pages_manage_engagement` có trong danh sách và việc đăng comment thành công cho thấy quyền hoạt động.
2. *Standard Access*: **không xác định được qua API.**
3. *Advanced Access*: **không xác định được qua API.**
4. *Business Verification*: **không xác định được qua API** (Page `not_verified` là trạng thái xác minh **Page**, không phải Business).
5. *App Review*: **không xác định được qua API.**
6. *Chế độ Development/Live*: **không xác định được qua API** (Graph API không có trường này). Chỉ biết app chưa có ai ngoài 1 admin.

Lưu ý khác: token có các scope Instagram nhưng hệ thống chưa cấu hình Instagram; scope `business_management` đang được cấp nhưng code không dùng.

---

## F. Root Cause Analysis

| Mức độ bằng chứng | Nguyên nhân | Bằng chứng / lý do |
|---|---|---|
| **Đã xác nhận (dữ liệu)** | Bình luận API **tồn tại** trên máy chủ Facebook, hiển thị với chủ Page/admin app | C.2, C.3 |
| **Đã loại trừ** | Bình luận bị Page **ẩn** (`is_hidden`) | `is_hidden=false` toàn bộ |
| **Đã loại trừ** | Đăng nhầm Page / nhầm token / nhầm nút bình luận | Một Page, một token, `from`=Page, cùng nút bình luận với comment thủ công (C.3, D) |
| **Đã loại trừ** | Đăng trùng / retry | Mỗi DB row = một comment_id; có unique + cơ chế giành quyền đăng |
| **Có khả năng cao (chưa xác nhận)** | Bình luận do ứng dụng `AutoCommentReel` tạo bị **giới hạn hiển thị theo trạng thái/vai trò của app**: chỉ người có vai trò (hiện chỉ "Bé Xinh") thấy | (1) Khác biệt duy nhất giữa comment ẩn và comment hiện là `application`; (2) app chỉ có 1 Administrator, khớp người duy nhất thấy; (3) bình luận **không có link** ("inbox em") cũng không hiện, nên không phải do nội dung link. **Thiếu:** không đọc được chế độ app, và không có tài liệu chính thức khẳng định cơ chế này. Không được xem là đã chứng minh |
| **Có khả năng (thấp hơn)** | Bộ lọc spam tự động của Facebook xử lý bình luận của app/Reel có sản phẩm affiliate | Phù hợp với việc Reel có gắn nhãn Shopee, nhưng bình luận "inbox em" không có link vẫn ẩn, nên giả thuyết này không giải thích đủ. Không có bằng chứng từ API |
| **Chưa đủ dữ liệu** | Hạn chế/giới hạn ở cấp Page (chất lượng Page, hạn chế đăng) | Không có trường API trả về; cần xem Meta Business Suite |
| **Chưa đủ dữ liệu** | Facebook UI ranking/phân phối bình luận khác với API | Danh sách API mặc định `order=ranked`; không thể quan sát UI từ code |
| **Chưa đủ dữ liệu** | Chế độ Development/Live, mức truy cập, App Review, Business Verification | Không có trong API (mục E) |

---

## G. Recommended Next Steps (ít rủi ro nhất trước)

1. **Thêm một Tester (không cần giấy tờ):** Meta for Developers → app `AutoCommentReel` → App Roles → Roles → thêm một tài khoản Facebook thường làm **Tester**, chấp nhận lời mời bằng tài khoản đó, rồi mở Reel và xem các bình luận do API đã đăng (không cần đăng thêm bình luận).
   - Nếu Tester **thấy** bình luận API: xác nhận hiển thị bị giới hạn theo vai trò app; bước tiếp theo là điều kiện để app được dùng công khai (xem bước 3).
   - Nếu Tester **không thấy**: giả thuyết vai trò app bị bác bỏ; chuyển sang kiểm tra cấp Page (bước 2).
2. **Chụp màn hình thanh đầu trang của app dashboard** (chế độ app: Development/Live) và mục **Customize use case / Permissions and features** (mức Standard/Advanced, trạng thái App Review nếu có). Đây là dữ liệu mà API không cho đọc.
3. **Kiểm tra cấp Page** trong Meta Business Suite: Page quality / Account Quality / Support Inbox xem Page hoặc Reel có hạn chế, và Settings → Privacy → Hidden words / Page moderation.
4. **Chưa nên thực hiện** Business Verification hoặc Publish app cho tới khi bước 1 và 2 cho kết quả. Hãy xác nhận điều kiện thực tế mà Meta yêu cầu với đúng trường hợp của bạn (chỉ dùng cho Page của chính mình) trước khi nộp giấy tờ.
5. **Ngừng đăng thêm comment thử** cho tới khi có kết quả bước 1. Nếu cần so sánh, một phép thử có kiểm soát là đăng một bình luận API lên **bài viết thường (không phải Reel)** của cùng Page: cần bạn đồng ý rõ ràng trước.
6. Xử lý riêng: bình luận 08:08 UTC không có trong DB (mục H) nên được xác định nguồn.

---

## H. Limitations

- Graph API **không** cho biết người dùng thường thấy gì. Mọi lần đọc dùng Page token (quyền admin Page) đều thấy đủ bình luận.
- **Không đọc được:** chế độ Development/Live, Standard/Advanced Access, trạng thái App Review, trạng thái Business Verification và Business Portfolio `Hoan Tien XYZ`.
- Thăm dò bằng app token và không token đều lỗi quyền (code 100/104) cho cả hai loại bình luận nên không có giá trị phân biệt.
- Chưa quan sát giao diện Facebook bằng tài khoản thường (Tester) nên chưa có bằng chứng thực nghiệm về hiển thị.
- **Bình luận 08:08 UTC** ("Tinh chất cấp nước…", ứng dụng `AutoCommentReel`) không có trong DB; audit không xác định được ai/đoạn mã nào đăng. Bình luận "inbox em" (10:24 UTC) là comment thử có chủ đích đăng ngoài service.
- Page "I Love Sau Rieng" không được cấu hình trong hệ thống, nên không audit.
- Tôi không tìm thấy tài liệu chính thức của Meta nói rõ bình luận do ứng dụng Development đăng sẽ bị ẩn với người dùng khác; các nguồn bên thứ ba chỉ gián tiếp và không đủ để kết luận.
- Hạn dùng dữ liệu của token (`data_access_expires_at`) là 2027-02-05: sau thời điểm này có thể cần cấp lại quyền.
