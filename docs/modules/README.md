# Ghi chú theo module (đọc trước khi sửa)

Mỗi trang ngắn khoảng một màn hình: file chính, luồng xử lý, bẫy đã gặp, test cần chạy. Mục đích là để Claude (hoặc dev) **không phải dò lại cả dự án** mỗi lần sửa một module.

| Module | Trang | Phạm vi |
|---|---|---|
| Affiliate & nền tảng | [affiliate.md](affiliate.md) | Tạo link (Shopee, ShopeeFood, TikTok, Lazada, AccessTrade), tạo link hàng loạt, đồng bộ đơn |
| Thẻ tín dụng | [the-tin-dung.md](the-tin-dung.md) | Thẻ, chính sách, MCC, nhập giao dịch, hoàn tiền thẻ, tối ưu, báo cáo, admin thẻ |
| Ví & rút tiền | [vi-rut-tien.md](vi-rut-tien.md) | Sổ cái ví, cộng/thu hồi hoàn tiền, rút tiền, chi trả, phí AI |
| Thông báo & push | [thong-bao.md](thong-bao.md) | Chuông thông báo, Web Push, Zalo, thông báo trang chủ |
| Quản trị & người dùng | [quan-tri.md](quan-tri.md) | Tài khoản, đăng nhập, giới thiệu, thống kê, trang Admin chung |
| Social reels & Agent API | [social-agent.md](social-agent.md) | Bot bình luận Reels, gán đơn theo reel, API cho agent ngoài |

Bức tranh toàn dự án: [../ARCHITECTURE_MAP.md](../ARCHITECTURE_MAP.md).

## Cách dùng khi nhờ Claude sửa
Mở phiên mới (`/clear`) rồi viết, ví dụ:

> Module Thẻ. Đọc `docs/modules/the-tin-dung.md`. Sửa `transaction-form.blade.php`: … Chỉ sửa file này.

## Quy tắc chung cho mọi module
- Code chạy **thẳng trên site thật**, không có bước deploy. Sau mỗi lần sửa PHP: `php -l <file>`, rồi kiểm tra trang bằng curl.
- Sửa route → `php artisan route:cache`. Sửa `config/` hoặc `.env` → `php artisan config:cache`. Sửa view/CSS → `npm run build` và `php artisan view:clear`.
- Chỉ chạy `pint` trên file **mới tạo**, không chạy trên file có sẵn hay cả thư mục.
- Test chạy **từng file**: `php -d max_execution_time=0 vendor/bin/phpunit tests/Feature/…/XxxTest.php`.
- Không kill `php.exe` (queue worker thật đang chạy). Không sửa queue worker.
- Không chạy migration, không đổi lịch chạy và không sửa logic tiền khi chưa được duyệt (`AGENTS.md` §3).

## Giữ các trang này đúng
Khi thêm hoặc đổi tên file chính, hoặc gặp một bẫy mới, sửa luôn dòng tương ứng ở trang module. Mỗi trang chỉ nên dài khoảng một màn hình; chi tiết dài thì để ở tài liệu riêng trong `docs/` rồi trỏ link sang.
