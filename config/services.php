<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI'),
    ],

    // Zalo Official Account: báo admin khi có yêu cầu rút tiền. Token lưu ở bảng settings (zalo-oa:token).
    'zalo_oa' => [
        'app_id' => env('ZALO_OA_APP_ID'),
        'secret_key' => env('ZALO_OA_SECRET_KEY'),
        // user_id (theo OA) của admin nhận tin, nhiều người cách nhau dấu phẩy.
        'admin_user_ids' => env('ZALO_OA_ADMIN_USER_IDS', ''),
    ],

    // Web Push (VAPID): thông báo đẩy lên màn hình khoá cho admin khi có yêu cầu rút tiền.
    'webpush' => [
        'subject' => env('VAPID_SUBJECT', env('APP_URL')),
        'public_key' => env('VAPID_PUBLIC_KEY'),
        'private_key' => env('VAPID_PRIVATE_KEY'),
    ],

    'affiliate_worker' => [
        'url' => env('AFFILIATE_WORKER_URL', 'http://127.0.0.1:3001'),
    ],

    'affiliate_extension' => [
        'token' => env('AFFILIATE_EXTENSION_TOKEN', ''),
    ],

    'riohub' => [
        'base_url' => env('RIOHUB_BASE_URL'),
        'api_key' => env('RIOHUB_API_KEY'),
        'creator_username' => env('RIOHUB_CREATOR_USERNAME'),
    ],

    /*
     * Gemini — trích xuất giao dịch thẻ tín dụng từ giọng nói / ảnh.
     * Key CHỈ ở `.env` (GEMINI_API_KEY), chỉ server gọi, không bao giờ xuống trình duyệt.
     * `daily_limit` = số lượt AI mỗi người dùng mỗi ngày (chặn lạm dụng + chi phí).
     */
    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        'model' => env('GEMINI_MODEL', 'gemini-3.1-flash-lite'),
        'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta'),
        'daily_limit' => (int) env('GEMINI_DAILY_LIMIT', 30),
        // Bật lịch tự trừ phí AI vào ví mỗi Thứ Hai (xem routes/console.php). Từ 13/11/2026
        // phí được trừ NGAY sau mỗi lượt (GeminiUsageRecorder) nên lịch tuần không còn lượt nào để thu.
        'weekly_settlement' => (bool) env('GEMINI_WEEKLY_SETTLEMENT', false),
        // Số dư khả dụng tối thiểu cho MỖI tệp (ghi âm / ảnh) trước khi gọi AI. Phí thực tế
        // ~7đ (giọng nói), ~16đ (ảnh); ngưỡng để dư để lượt gọi không bao giờ thiếu tiền trừ.
        'min_balance_per_file' => (int) env('GEMINI_MIN_BALANCE_PER_FILE', 30),
    ],

    // Ví người dùng.
    'wallet' => [
        // Tiền chào mừng cộng vào ví khi đăng ký tài khoản mới (0 = tắt).
        'welcome_bonus' => (int) env('WALLET_WELCOME_BONUS', 1000),
    ],

    /*
     * Meta Graph API — comment link hoàn tiền lên Reels của CHÍNH Page Facebook / Instagram
     * Professional của HoanTien (kho Reels do admin nhập ở Admin > Kho Reels).
     * Token chỉ ở `.env`, chỉ server dùng, không ghi log. Mặc định TẮT.
     * Quyền cần: pages_manage_engagement, pages_read_engagement (FB);
     * instagram_basic, instagram_manage_comments (IG qua Facebook Login).
     */
    'meta' => [
        'reels_enabled' => (bool) env('SOCIAL_REELS_ENABLED', false),
        'graph_url' => env('META_GRAPH_URL', 'https://graph.facebook.com'),
        'graph_version' => env('META_GRAPH_VERSION', 'v23.0'),
        'page_id' => env('META_PAGE_ID'),
        'page_token' => env('META_PAGE_TOKEN'),
        'ig_user_id' => env('META_IG_USER_ID'),
        // Trống = dùng page_token (IG Professional gắn với Page).
        'ig_token' => env('META_IG_TOKEN'),
        'timeout' => (int) env('META_TIMEOUT', 10),
        // Số comment tối đa mỗi người dùng mỗi ngày (chống spam Reels).
        'daily_limit_per_user' => (int) env('SOCIAL_REELS_DAILY_LIMIT', 20),
        // queue = đưa link vào "Hàng chờ comment" để admin đăng tay bằng Page; api = Page tự đăng qua Graph API.
        'reels_mode' => env('SOCIAL_REELS_MODE', 'queue'),
    ],

    'shopeefood' => [
        'base_url' => env('SHOPEEFOOD_API_URL', 'https://data.addlivetag.com/shopeefood'),
        'cookie' => env('SHOPEEFOOD_COOKIE'),
        // Nguồn lấy đơn: 'api_key' = API key AddLiveTag dùng chung với Shopee (conversions.php?source=food,
        // không hết hạn); 'cookie' = đường cũ qua cookie ShopeeFood affiliate (dự phòng).
        'sync_source' => env('SHOPEEFOOD_SYNC_SOURCE', 'api_key'),
        // Đường API key: lấy đơn đặt trong N ngày gần nhất (đơn chờ hoàn thành / bị hủy vẫn được cập nhật).
        'lookback_days' => (int) env('SHOPEEFOOD_LOOKBACK_DAYS', 45),
    ],

    /*
     * AddLiveTag — Sàn Cam Product Data API.
     *
     * Từ 2026-10-01 mọi request bắt buộc kèm API key qua header `X-API-Key`
     * (hoặc `&key=` trong URL). Key lấy ở addlivetag.com → API Key → Tạo Key.
     *
     * `base_url` không kèm path — endpoint cụ thể do service quyết định
     * (vd: /product-data/product-data.php). Không lưu key trong repo.
     */
    'addlivetag' => [
        'base_url' => env('ADDLIVETAG_BASE_URL', 'https://data.addlivetag.com'),
        'conversions_base_url' => env('ADDLIVETAG_CONVERSIONS_URL', 'https://addlivetag.com/api/v1/conversions.php'),
        'api_key' => env('ADDLIVETAG_API_KEY'),
        // Tạo link Shopee qua API (chọn trong Admin > Cấu hình affiliate). Dùng chung api_key ở trên.
        'shopee_link_url' => env('ADDLIVETAG_SHOPEE_LINK_URL', 'https://addlivetag.com/api/v1/shopee-link.php'),
        'shopee_link_connect_timeout' => (int) env('ADDLIVETAG_SHOPEE_LINK_CONNECT_TIMEOUT', 3),
        'shopee_link_timeout' => (int) env('ADDLIVETAG_SHOPEE_LINK_TIMEOUT', 6),
        'max_sync_pages' => (int) env('ADDLIVETAG_MAX_SYNC_PAGES', 100),

        // Tier HH Sàn (Shopee) của tài khoản affiliate mình, đo từ đơn thực nhận 09–10/2026.
        // Product Data API chạy bằng tài khoản proxy xoay vòng (2,5% / 4% / 8%) nên rate trả về nhảy;
        // ProductDataService tính lại theo các mức dưới đây. Không dùng tham số base_rate của API vì nó
        // ghi đè cả ngành thời trang (7%) về cùng một mức.
        'shopee_base_rate' => (float) env('ADDLIVETAG_SHOPEE_BASE_RATE', 2.5),
        'shopee_fashion_rate' => (float) env('ADDLIVETAG_SHOPEE_FASHION_RATE', 7),
        'shopee_cap' => (int) env('ADDLIVETAG_SHOPEE_CAP', 40000),
    ],

    /*
     * AccessTrade affiliate network.
     *
     * The token is normally configured through the admin UI and stored
     * encrypted in the `settings` table. These env values are only a fallback
     * for headless deployments; never commit a real token.
     */
    'accesstrade' => [
        'base_url' => env('ACCESSTRADE_BASE_URL', 'https://api.accesstrade.vn'),
        'token' => env('ACCESSTRADE_TOKEN'),
        'timeout' => (int) env('ACCESSTRADE_TIMEOUT', 15),
        'connect_timeout' => (int) env('ACCESSTRADE_CONNECT_TIMEOUT', 8),
        'max_retries' => (int) env('ACCESSTRADE_MAX_RETRIES', 2),
    ],

    'lazada' => [
        'base_url' => env('LAZADA_BASE_URL', 'https://api.lazada.vn/rest'),
        'app_key' => env('LAZADA_APP_KEY'),
        'app_secret' => env('LAZADA_APP_SECRET'),
        'user_token' => env('LAZADA_USER_TOKEN'),
    ],

    /*
     * Bách Hóa Xanh product search.
     *
     * INTERNAL / UNDOCUMENTED API (reverse-engineered from the website's
     * Next.js bundles). It is not a public/partner API and may change
     * without notice. The API is location dependent: store_id drives
     * price, stock and availability, so it must be configured explicitly
     * per deployment (never guessed from the visitor).
     */
    'bachhoaxanh' => [
        'base_url' => env('BHX_API_BASE_URL', 'https://api.bachhoaxanh.com/gw'),
        'store_id' => env('BHX_STORE_ID'),
        'province_id' => env('BHX_PROVINCE_ID'),
        'ward_id' => env('BHX_WARD_ID'),
        'user_agent' => env(
            'BHX_USER_AGENT',
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/125.0.0.0 Safari/537.36',
        ),
    ],

    /*
     * Kingfoodmart product search.
     *
     * INTERNAL / UNDOCUMENTED API (reverse-engineered from the website's
     * Next.js bundles). It is not a public/partner API and may change
     * without notice. Search does NOT require authentication, cookies or
     * an API key, so no credentials are stored here.
     *
     * The API is location dependent: a store-codes header scopes price and
     * stock. That header is intentionally NOT sent in this phase because the
     * UI has no store selector yet (no store code is guessed or hard-coded).
     */
    'kingfoodmart' => [
        'base_url' => env(
            'KINGFOODMART_API_BASE_URL',
            'https://onelife-api.kingfoodmart.com/v1'
        ),
        'tenant' => env('KINGFOODMART_TENANT', 'kingfood'),
    ],

    /*
     * WinMart product search.
     *
     * PUBLIC catalog API (no authentication / API key required):
     *   POST https://api-crownx.winmart.vn/ss/api/v2/public/winmart/item-search
     *
     * The API is store scoped: store_group_code + store_no drive price, stock
     * and availability, so they must be configured per deployment. Defaults
     * below are the values verified against the live API (never guessed from
     * the visitor). The product page is public too:
     *   https://www.winmart.vn/products/{seoName}
     */
    'winmart' => [
        'base_url' => env(
            'WINMART_API_BASE_URL',
            'https://api-crownx.winmart.vn'
        ),
        'store_group_code' => env('WINMART_STORE_GROUP_CODE', '1998'),
        'store_no' => env('WINMART_STORE_NO', '1535'),
    ],

    /*
     * Product metadata (name/image/price) fetched from a merchant product page
     * via Open Graph / meta tags. Used to enrich AccessTrade links (e.g.
     * CellphoneS) where the network API does not return product information.
     *
     * This is a best-effort, read-only fetch with SSRF guards. It must NEVER
     * break link creation — a failure simply leaves the metadata fields empty.
     */
    'product_metadata' => [
        'enabled' => (bool) env('PRODUCT_METADATA_ENABLED', true),
        'timeout' => (int) env('PRODUCT_METADATA_TIMEOUT', 8),
        'connect_timeout' => (int) env('PRODUCT_METADATA_CONNECT_TIMEOUT', 4),
        'max_bytes' => (int) env('PRODUCT_METADATA_MAX_BYTES', 524288),
        'max_redirects' => (int) env('PRODUCT_METADATA_MAX_REDIRECTS', 3),
        'verify_dns' => (bool) env('PRODUCT_METADATA_VERIFY_DNS', true),
    ],

];
