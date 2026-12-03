# Module Quản trị & người dùng

Tài khoản, đăng nhập (Breeze + Google), hồ sơ, giới thiệu, thống kê truy cập, xoá dữ liệu, và các trang Admin chung (không thuộc riêng module thẻ hay affiliate).

## File chính
| Phần | Vị trí |
|---|---|
| Model trung tâm | `app/Models/User.php`: 79 file phụ thuộc, 10 module. Đổi quan hệ, cast hay accessor đều phải kiểm tra rộng |
| Auth | `app/Http/Controllers/Auth/`, `routes/auth.php` |
| Hồ sơ, giới thiệu | `ProfileController.php`, `ReferralController.php`, `app/Services/ReferralService.php` |
| Best Seller (chỉ Admin) | `Admin/BestSellerController.php`, view `admin/best-sellers/index.blade.php`: top 10/ngành (`category_l1`) + tab Top 20 lượt mua / Top 20 người mua (mọi ngành, `?view=orders|buyers`), từ `affiliate_order_items` của khách, bỏ đơn huỷ/REFUNDED, ảnh từ `link_requests.product_image` |
| Thống kê truy cập | `UsageEventController.php`, model `UsageEvent` (có dữ liệu từ 13/11/2026, chỉ user đã đăng nhập), `Admin/UsageStatsController.php` (mục "Theo khung giờ" 3 tiếng: link tạo từ `link_requests`, bấm Mua ngay, đơn theo `ordered_at` đếm theo đơn) |
| Admin người dùng | `Admin/UserController.php` (ô tổng: `userTotals()`, `INACTIVE_DAYS=7`, `ACTIVE_DAYS=3`), view `admin/users/` |
| Admin người dùng thẻ | `Admin/CreditCard/CreditCardUserAdminController.php`, view `admin/credit-card-users/` |
| Admin khác | `ServerStatsController`, `UiVersionController`, `GeminiPricingController`, `DataDeletionRequestController`, `PromotionNewsController`, `ShopeeFashionAlertConfigController` |
| Phân quyền | Route `middleware(['auth'])->prefix('admin')->name('admin.')` (`routes/web.php` ~dòng 444), `role:Admin` / `role:Admin\|Operator` |
| Cấu hình chung | `app/Models/Setting.php` (key/value, đọc ở 8 module) |
| Layout | `resources/views/layouts/`, `components/` |

## Bẫy đã gặp
- **Đổi key trong `Setting`** ảnh hưởng nhiều module. Chạy `graphify affected "app/Models/Setting.php::Setting"` và grep tên key trước khi đổi.
- **Thống kê "hoạt động":**
  - Nguồn dữ liệu: `usage_events` và `link_requests`.
  - Với thẻ: tính theo `created_at`/`deleted_at`, **không** tính theo `updated_at`, vì hệ thống tính lại sẽ chạm hàng loạt bản ghi.
  - Các ô tổng chỉ hiện ở trang 1.
- **Trang Admin thẻ** lấy dữ liệu từ hai DB (chính và `creditcard`). Không JOIN chéo được, phải ghép trong PHP.
- **Xoá tài khoản (26/11/2026):**
  - Người dùng không tự xoá được nữa. Họ gõ email (hoặc username) để gửi yêu cầu (`users.deletion_requested_at`). Lý do: tài khoản Google có mật khẩu ngẫu nhiên, người dùng không biết.
  - Admin duyệt ở trang chi tiết người dùng qua `AccountDeletionService::close`: ẩn danh, khoá đăng nhập, đặt `closed_at`.
  - **Không bao giờ `$user->delete()`**: FK cascade sẽ xoá `wallet_transactions`, `withdraw_requests`, `withdrawals`.
  - Email được giữ lại, để người dùng không đăng ký lại bằng Google và nhận thêm tiền chào mừng.
  - Chặn đăng nhập ở middleware `EnsureAccountOpen`, `LoginRequest` và `GoogleController`.
  - GET `/login` chỉ chuyển về `/`, nên flash phải redirect thẳng `/`.
- **Giao diện:**
  - Thiết kế cả PC lẫn mobile.
  - Màu chủ đạo `#047857`, font Be Vietnam Pro.
  - Sửa xong chạy `npm run build` và `php artisan view:clear`.

## Test
- `tests/Feature/Admin/UserManagement*Test.php`, `UserPendingCashbackTest.php`.
- `tests/Feature/Auth/`, `ProfileTest.php`, `AccountDeletionTest.php`, `Referral*Test.php`, `UsageStatsTest.php`, `DataDeletionTest.php`, `AccountMenuTest.php`, `MobileBottomNavTest.php`.
- `tests/Feature/CreditCard/CreditCardUserAdminTest.php`.
