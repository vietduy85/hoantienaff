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
];
