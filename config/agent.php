<?php

/*
|--------------------------------------------------------------------------
| Agent API Gateway (/api/agent/v1)
|--------------------------------------------------------------------------
| Cổng cho Zalo Bot Agent / Social Agent. MẶC ĐỊNH TẮT: khi `enabled` = false
| mọi route /api/agent/v1/* trả 404 và website không bị ảnh hưởng.
*/
return [
    'enabled' => (bool) env('AGENT_API_ENABLED', false),

    // Công tắc riêng cho từng nhóm chức năng (chỉ có tác dụng khi `enabled` = true).
    'features' => [
        'link' => (bool) env('AGENT_FEATURE_LINK', true),
        'cashback' => (bool) env('AGENT_FEATURE_CASHBACK', true),
        'credit_card' => (bool) env('AGENT_FEATURE_CREDIT_CARD', true),
        'links' => (bool) env('AGENT_FEATURE_LINKS', true),
    ],

    // Cho phép lệch đồng hồ giữa Agent và Laravel khi kiểm tra chữ ký (giây).
    'signature_ttl' => (int) env('AGENT_SIGNATURE_TTL', 300),

    // Từng kênh liên kết được hỗ trợ.
    'channels' => ['zalo'],

    // Nút "Liên kết Zalo (để sử dụng ZaloBot)" trên web: chỉ hiện với các username này
    // (so sánh không phân biệt hoa thường, cách nhau dấu phẩy; "*" = mọi user).
    // Độc lập với `enabled`: bật nút không mở route /api/agent/v1.
    'web_button_users' => array_values(array_filter(array_map(
        fn ($u) => strtolower(trim($u)),
        explode(',', (string) env('AGENT_WEB_BUTTON_USERS', 'tintuctonghop103,vietduy85'))
    ))),

    // Mã liên kết Zalo do user tạo trên web (nút ở trang chủ), nhắn cho bot `#lienket MÃ`.
    'link_code' => [
        'length' => 8,
        'ttl_minutes' => (int) env('AGENT_LINK_CODE_TTL_MINUTES', 10),
        // Giới hạn thử mã sai theo Zalo ID.
        'claim_limit_per_external' => 10,
        'claim_window_minutes' => 60,
    ],

    'orders_per_page' => 10,

    'links' => [
        'create_per_minute' => (int) env('AGENT_LINK_CREATE_PER_MINUTE', 10),
        // Quá thời gian này mà vẫn processing thì API báo timed_out (không đổi dữ liệu trong DB).
        'processing_timeout_seconds' => (int) env('AGENT_LINK_PROCESSING_TIMEOUT', 90),
    ],
];
