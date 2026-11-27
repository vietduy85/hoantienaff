# Module Thông báo & push

Chuông thông báo cạnh avatar, Web Push, Zalo OA, thông báo trang chủ (announcement), thông báo chào mừng.

## File chính
| Phần | Vị trí |
|---|---|
| Chuông (dựng danh sách) | `app/Services/Notifications/UserNotificationSync.php` (đơn, ví, rút tiền, giới thiệu, thông báo, ví AI), `CardNotificationScanner.php` (nhắc thẻ) |
| Push | `app/Services/Notifications/UserPushDispatcher.php`, `app/Services/Push/WebPushSender.php`, model `PushSubscription`, `public/sw.js` |
| Zalo | `app/Services/Zalo/ZaloOaClient.php`, `ZaloLinkCodeController.php`, command `ZaloOaToken` |
| Controller | `UserNotificationController.php`, `AnnouncementClickController.php`, `Admin/AnnouncementController.php`, `Admin/PushSubscriptionController.php` |
| Chào mừng | `app/Services/WelcomeNoticeService.php` |
| Admin gửi tin (26/11/2026) | `Admin/AdminMessageController.php` → `app/Services/Notifications/AdminMessageService.php`; model `AdminMessage` (bảng `admin_messages`, chỉ lưu lịch sử gửi); route `admin.messages.*` (`/admin/gui-tin-nhan`, chỉ `role:Admin`); view `admin/messages/index.blade.php`; menu "Tiền & người dùng → Gửi tin nhắn" |
| Bảng | `user_notifications` (unique `user_id` + `dedupe_key`, tự xoá sau 30 ngày) |

## Luồng
- **Quét lười, không có lịch chạy:** `BellNotificationComposer` chạy khi render thanh điều hướng.
  - Phần A (`UserNotificationSync`): tối đa 1 lần/5 phút.
  - Phần B (`CardNotificationScanner`): 1 lần/ngày/user.
  - Cả hai **chỉ đọc** dữ liệu tiền.
- **Push:** model event trong `AppServiceProvider` (khi `AffiliateOrderItem` / `WalletTransaction` thay đổi) → `UserPushDispatcher`. Lớp này chỉ được gắn qua container nên Graphify không thấy.

## Bẫy đã gặp
- Máy chủ **không chạy `schedule:run`**, nên cố ý dùng quét lười. Không thêm lịch chạy.
- **Cờ bật trong `Setting`:**
  - `notices.events.enabled` và `notices.events.since`;
  - `notices.welcome.enabled`.
  - Khi chưa đặt `'true'` thì chỉ Admin thấy. Cả hai đã bật cho mọi user từ 19/11/2026.
- `CardNotificationScanner` phụ thuộc chặt vào nội bộ module thẻ (`StatementPeriodService`, `UserCard`, `Decimal`, `CreditCardCumulativeSpendService`). Sửa các lớp đó thì chạy `CardNotificationTest`.
- **Mục "live"** (đơn thời trang có nguy cơ bị cào xu, rút tiền chờ duyệt) được đếm trực tiếp, trạng thái đã đọc lưu ở localStorage.
  - Đơn ngành Thể thao 7% không cảnh báo cào xu.
- Không đổi VAPID key trong `.env`.
- **B6** (thông báo đổi chính sách thẻ) đang hoãn.
- **Tin Admin gửi:**
  - Mỗi người nhận có một dòng `user_notifications`, ghi thẳng lúc bấm gửi bằng insertOrIgnore theo lô 500. Dòng có kind `admin_message`, `dedupe_key = msg:{id}`.
  - Gửi thử dùng `msgtest:…` và không lưu lịch sử.
  - Thu hồi = xoá các dòng có `dedupe_key` đó. Push đã gửi thì không thu lại được.
  - Định nghĩa nhóm trong `AdminMessageService::segments()` giống ô thống kê ở Quản lý người dùng. Đổi định nghĩa ở một nơi thì sửa cả nơi kia.
  - Nhóm `shopee_low_rate` (chỉ có ở trang Gửi tin): có đơn Shopee `shopee_commission_rate` = 2.5 đặt trong 30 ngày (mọi trạng thái) và chưa từng có đơn Shopee 7.5.
  - Link chỉ nhận `/…` hoặc `http(s)://` để chặn `javascript:`.

## Test
- `tests/Feature/BellNotificationTest.php`, `UserNotificationTest.php`, `UserPushNotificationTest.php`.
- `tests/Feature/Admin/AnnouncementTest.php`, `AdminMessageTest.php`.
- `tests/Feature/CreditCard/CardNotificationTest.php`.
