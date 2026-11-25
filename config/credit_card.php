<?php

/*
|--------------------------------------------------------------------------
| Module Thẻ tín dụng — cấu hình chung
|--------------------------------------------------------------------------
|
| Giới hạn số request/phút của JSON API (xem AppServiceProvider). Đọc `env()`
| ở ĐÂY (không phải trong code) để `php artisan config:cache` vẫn giữ đúng giá
| trị — sau khi cache, `env()` ngoài thư mục config luôn trả null.
*/

return [
    'api_rate_limit' => env('CREDIT_CARD_API_RATE_LIMIT', 60),

    'admin_api_rate_limit' => env('CREDIT_CARD_ADMIN_API_RATE_LIMIT', 120),

    // Chuyển trang không tải lại (Turbo Drive, resources/js/turbo-nav.js) giữa các trang module thẻ.
    // 'off' = tắt (tải lại trang như cũ) · 'admin' = chỉ Admin dùng thử · 'all' = mọi người.
    // Đổi xong chạy `php artisan config:cache`.
    'fast_nav' => env('CREDIT_CARD_FAST_NAV', 'all'),

    // Nút "Mở thẻ online" + "Liên hệ Sale" ở các chỗ đề xuất thẻ (trang Lựa chọn thẻ).
    // Nội dung do Admin sửa ở Quản trị → Thẻ tín dụng → Quản trị thông tin mở thẻ.
    // 'off' = ẩn · 'admin' = chỉ Admin thấy · 'all' = mọi người. Đổi xong chạy `php artisan config:cache`.
    'open_card_buttons' => env('CREDIT_CARD_OPEN_CARD_BUTTONS', 'admin'),
];
