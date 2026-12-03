@php
$travelPlatforms = collect(config('travel.platforms'))
    ->where('enabled', true)
    ->values();
    $pendingWithdrawCount = (int) ($pendingWithdrawCount ?? 0);
    $shopeeFashionBadgeCount = (int) ($shopeeFashionBadgeCount ?? 0);
    $navUserInitial = mb_strtoupper(mb_substr((string) (auth()->user()->name ?? 'U'), 0, 1));
    $navIsHome = request()->routeIs('dashboard');
    $navIsWallet = request()->routeIs('wallet.*', 'orders.*', 'referrals.*', 'profile.*');
    $navIsCard = request()->routeIs('credit-cards.*');
    $navIsMore = request()->routeIs('guide.*', 'price-comparison.*', 'promotion-news.*');

    // Menu cá nhân (mọi user) và menu Quản trị gom theo module. Mỗi mục: [nhãn, route, mẫu route đang mở].
    $navUser = auth()->user();
    $navAccountItems = [
        ['Tài khoản', 'profile.edit', 'profile.*'],
        ['Ví tiền', 'wallet.index', 'wallet.*'],
        ['Giới thiệu bạn bè', 'referrals.index', 'referrals.index'],
        ['Tra cứu đơn hàng', 'orders.index', 'orders.*'],
        ['Hướng dẫn', 'guide.index', 'guide.*'],
    ];
    $navAdminGroups = array_filter([
        'Hoàn tiền' => array_values(array_filter([
            $navUser->hasRole(['Admin', 'Operator']) ? ['Đồng bộ đơn hàng', 'admin.tiktok-order-sync.index', 'admin.tiktok-order-sync.*'] : null,
            $navUser->hasRole(['Admin', 'Operator']) ? ['Tạo short link affiliate', 'admin.affiliate-short-link.index', 'admin.affiliate-short-link.*'] : null,
            $navUser->hasRole(['Admin', 'Operator']) ? ['Tạo link hàng loạt', 'admin.bulk-links.index', 'admin.bulk-links.*'] : null,
            $navUser->hasRole('Admin') ? ['Cấu hình tạo link', 'admin.affiliate-config.index', 'admin.affiliate-config.*'] : null,
            $navUser->hasRole('Admin') ? ['Quản lý Affiliate ID', 'admin.affiliate-accounts.index', 'admin.affiliate-accounts.*'] : null,
            $navUser->hasRole('Admin') ? ['Giao diện trang chủ', 'admin.ui-version.index', 'admin.ui-version.*'] : null,
            $navUser->hasRole('Admin') ? ['Link cào xu (đơn thời trang)', 'admin.shopee-fashion-alert-config.index', 'admin.shopee-fashion-alert-config.*'] : null,
            $navUser->hasRole('Admin') ? ['Chi phí AI (Gemini)', 'admin.gemini-pricing.index', 'admin.gemini-pricing.*'] : null,
            $navUser->hasRole(['Admin', 'Operator']) ? ['Thống kê truy cập', 'admin.usage-stats.index', 'admin.usage-stats.*'] : null,
            $navUser->hasRole('Admin') ? ['Best Seller', 'admin.best-sellers.index', 'admin.best-sellers.*'] : null,
            $navUser->hasRole(['Admin', 'Operator']) ? ['Tin tức khuyến mãi', 'admin.promotion-news.index', 'admin.promotion-news.*'] : null,
            $navUser->hasRole(['Admin', 'Operator']) ? ['Thông báo trang chủ', 'admin.announcements.index', 'admin.announcements.*'] : null,
            $navUser->hasRole(['Admin', 'Operator']) ? ['Kho Reels (comment link)', 'admin.social-reels.index', 'admin.social-reels.index'] : null,
            $navUser->hasRole(['Admin', 'Operator']) ? ['Hàng chờ Reels / Cấu hình Bot', 'admin.social-reels.queue', 'admin.social-reels.queue'] : null,
            $navUser->hasRole('Admin') ? ['Xoá dữ liệu Facebook/Instagram (theo yêu cầu Meta)', 'admin.data-deletion.index', 'admin.data-deletion.*'] : null,
        ])),
        'Tiền & người dùng' => array_values(array_filter([
            $navUser->can('withdrawals.view') ? ['Chuyển tiền rút (VietQR)', 'admin.payouts.index', 'admin.payouts.*'] : null,
            $navUser->can('withdrawals.view') ? ['Quản lý rút tiền', 'admin.withdraw-requests.index', 'admin.withdraw-requests.*'] : null,
            $navUser->can('withdrawals.view') ? ['Quản lý tài chính', 'admin.finance.index', 'admin.finance.*'] : null,
            $navUser->can('users.view') ? ['Quản lý người dùng', 'admin.users.index', 'admin.users.*'] : null,
            $navUser->can('users.view') ? ['Thống kê giới thiệu', 'admin.referrals.statistics', 'admin.referrals.*'] : null,
            $navUser->hasRole('Admin') ? ['Gửi tin nhắn', 'admin.messages.index', 'admin.messages.*'] : null,
        ])),
        'Thẻ tín dụng' => $navUser->can('credit-cards.view') ? array_values(array_filter([
            $navUser->hasRole('Admin') ? ['Người dùng thẻ tín dụng', 'admin.credit-card.users.index', 'admin.credit-card.users.*'] : null,
            ['Chính sách hoàn tiền', 'admin.credit-card-policies.index', 'admin.credit-card-policies.*'],
            ['Hồ sơ thẻ', 'admin.credit-card.profiles.index', ['admin.credit-card.profiles.*', 'admin.credit-card.profile-notes.*', 'admin.credit-card.mcc.*']],
            ['Quản trị thông tin mở thẻ', 'admin.credit-card.open-info.index', 'admin.credit-card.open-info.*'],
            ['Danh mục hệ thống', 'admin.credit-card.system-categories.index', 'admin.credit-card.system-categories.*'],
            ['Combo danh mục', 'admin.credit-card.system-combos.index', 'admin.credit-card.system-combos.*'],
            ['Mẫu điều kiện hoàn tiền đặc biệt', 'admin.credit-card.spend-qualifications.index', 'admin.credit-card.spend-qualifications.*'],
            ['Mã MCC & danh mục', 'admin.credit-card.mcc-codes.index', 'admin.credit-card.mcc-codes.*'],
            ['Merchant ↔ MCC', 'admin.credit-card.mcc-merchants.index', 'admin.credit-card.mcc-merchants.*'],
            ['Đồng bộ dữ liệu RCGV', 'admin.credit-card.rcgv-sync.index', 'admin.credit-card.rcgv-sync.*'],
        ])) : [],
    ]);
    $navIsAdmin = request()->routeIs('admin.*');
    // Giao diện 2 (xem App\Services\UiVersionService): header + thanh dưới + sheet "Thêm" của mobile.
    $navUiNew = app(\App\Services\UiVersionService::class)->isNew($navUser);

    // Menu tài khoản v2 (góc phải header): icon SVG nét mảnh + danh sách ô chức năng.
    $amIcons = [
        'user' => 'M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2 M12 3a4 4 0 1 0 0 8a4 4 0 1 0 0-8z',
        'wallet' => 'M3 7a2 2 0 0 1 2-2h14v4 M3 7v10a2 2 0 0 0 2 2h16V9H5a2 2 0 0 1-2-2z M17 14h.01',
        'users' => 'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2 M9 3a4 4 0 1 0 0 8a4 4 0 1 0 0-8z M22 21v-2a4 4 0 0 0-3-3.87 M16 3.13a4 4 0 0 1 0 7.75',
        'search' => 'M11 4a7 7 0 1 0 0 14a7 7 0 1 0 0-14z M21 21l-4.35-4.35',
        'book' => 'M2 4h6a4 4 0 0 1 4 4v13a3 3 0 0 0-3-3H2z M22 4h-6a4 4 0 0 0-4 4v13a3 3 0 0 1 3-3h7z',
        'headset' => 'M3 18v-6a9 9 0 0 1 18 0v6 M21 19a2 2 0 0 1-2 2h-1a2 2 0 0 1-2-2v-3a2 2 0 0 1 2-2h3z M3 19a2 2 0 0 0 2 2h1a2 2 0 0 0 2-2v-3a2 2 0 0 0-2-2H3z',
        'tag' => 'M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z M7 7h.01',
        'news' => 'M4 22h16a2 2 0 0 0 2-2V4a2 2 0 0 0-2-2H8a2 2 0 0 0-2 2v16a2 2 0 0 1-2 2zm0 0a2 2 0 0 1-2-2v-9c0-1.1.9-2 2-2h2 M18 14h-8 M15 18h-5 M10 6h8v4h-8z',
        'plane' => 'M17.8 19.2L16 11l3.5-3.5C21 6 21.5 4 21 3c-1-.5-3 0-4.5 1.5L13 8 4.8 6.2c-.5-.1-.9.1-1.1.5l-.3.5c-.2.5-.1 1 .3 1.3L9 12l-2 3H4l-1 1 3 2 2 3 1-1v-3l3-2 3.5 5.3c.3.4.8.5 1.3.3l.5-.2c.4-.3.6-.7.5-1.2z',
        'grid' => 'M3 3h7v7H3z M14 3h7v7h-7z M14 14h7v7h-7z M3 14h7v7H3z',
        'bag' => 'M6 2L3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z M3 6h18 M16 10a4 4 0 0 1-8 0',
        'card' => 'M3 5h18a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2z M1 10h22',
        'shield' => 'M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z',
        'logout' => 'M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4 M16 17l5-5-5-5 M21 12H9',
        'chevR' => 'M9 18l6-6-6-6',
        'chevD' => 'M6 9l6 6 6-6',
        'ext' => 'M7 17L17 7 M8 7h9v9',
        'check' => 'M20 6L9 17l-5-5',
        'home' => 'M3 10.5L12 3l9 7.5V20a1 1 0 0 1-1 1h-5v-7H9v7H4a1 1 0 0 1-1-1z',
        'bell' => 'M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9 M13.7 21a2 2 0 0 1-3.4 0',
    ];
    $amSvg = fn (string $key, int $size = 18, $stroke = 2) => '<svg width="'.$size.'" height="'.$size.'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="'.$stroke.'" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="'.$amIcons[$key].'"/></svg>';
    // [nhãn, mô tả, route, mẫu route đang mở, icon]
    $amAccountTiles = [
        ['Tài khoản', 'Thông tin, bảo mật', 'profile.edit', 'profile.*', 'user'],
        ['Ví tiền', 'Số dư, rút tiền', 'wallet.index', 'wallet.*', 'wallet'],
        ['Giới thiệu bạn bè', 'Nhận thưởng', 'referrals.index', 'referrals.index', 'users'],
        ['Tra cứu đơn hàng', 'Kiểm tra hoa hồng', 'orders.index', 'orders.*', 'search'],
        ['Hướng dẫn', 'Cách dùng, FAQ', 'guide.index', 'guide.*', 'book'],
    ];
    $amNameWords = preg_split('/\s+/u', trim((string) ($navUser->name ?? '')), -1, PREG_SPLIT_NO_EMPTY);
    $amInitials = mb_strtoupper(implode('', array_map(fn ($w) => mb_substr($w, 0, 1), array_slice($amNameWords, -2)))) ?: 'U';
    $amAdminCount = collect($navAdminGroups)->sum(fn ($items) => count($items));
    $amInCard = request()->routeIs('credit-cards.*');

    // Chuông thông báo. Hai nguồn:
    //  - "live" (đếm trực tiếp): đơn thời trang có thể cào xu, yêu cầu rút tiền chờ duyệt (Admin). Trạng thái đã đọc
    //    nhớ trong trình duyệt; id kèm số lượng ⇒ có thêm đơn/yêu cầu thì hiện lại là chưa đọc. Bấm mục thời trang
    //    KHÔNG xác nhận "Tôi đã biết" — cảnh báo trên trang Hoàn tiền giữ nguyên.
    //  - "db" (bảng user_notifications, BellNotificationComposer): chào mừng, đơn hàng, ví, rút tiền, thẻ — đã đọc lưu
    //    trên máy chủ (đồng bộ mọi thiết bị), tự xoá sau 30 ngày.
    // Thông báo đẩy cho mọi user: cần service worker (PWA bật) + khoá VAPID.
    $pushEnabled = auth()->check() && config('pwa.enabled') && filled(config('services.webpush.public_key'));
    $pushConfig = $pushEnabled ? [
        'key' => config('services.webpush.public_key'),
        'subscribe' => route('notifications.push.subscribe'),
        'unsubscribe' => route('notifications.push.unsubscribe'),
        'test' => route('notifications.push.test'),
        'guide' => route('guide.show', 'cai-dat-app'),
    ] : null;
    $bellItems = [];
    if ($shopeeFashionBadgeCount > 0) {
        $bellItems[] = ['id' => 'shopee-fashion-'.$shopeeFashionBadgeCount, 'source' => 'live', 'read' => false, 'icon' => '🪙', 'title' => 'Có '.$shopeeFashionBadgeCount.' đơn hàng Shopee có thể được cào xu', 'body' => 'Click để chuyển qua Shopee để xem đơn và cào xu (chỉ dùng trên điện thoại).', 'url' => \App\Models\Setting::shopeeFashionAlertDestinationUrl(), 'external' => true, 'tone' => 'warn', 'time' => null];
    }
    if ($pendingWithdrawCount > 0 && Route::has('admin.withdraw-requests.index')) {
        $bellItems[] = ['id' => 'withdraw-'.$pendingWithdrawCount, 'source' => 'live', 'read' => false, 'icon' => '💸', 'title' => $pendingWithdrawCount.' yêu cầu rút tiền đang chờ xử lý', 'body' => 'Mở Quản lý rút tiền để duyệt.', 'url' => route('admin.withdraw-requests.index'), 'external' => false, 'tone' => 'warn', 'time' => null];
    }
    foreach (($bellNotifications ?? collect()) as $n) {
        $bellItems[] = ['id' => 'n'.$n->id, 'source' => 'db', 'read' => $n->read_at !== null, 'icon' => $n->icon ?: '🔔', 'title' => $n->title, 'body' => $n->body, 'url' => $n->url, 'external' => (bool) $n->external, 'tone' => $n->category === \App\Models\UserNotification::CATEGORY_CARD ? 'card' : 'info', 'time' => $n->created_at];
    }
    $bellLiveIds = collect($bellItems)->where('source', 'live')->pluck('id')->values()->all();
    $bellDbUnread = collect($bellItems)->where('source', 'db')->where('read', false)->pluck('id')->values()->all();
@endphp

<nav x-data="{ open: false, showMore: false, showSupport: false, showTravel: false, showUtil: false, accOpen: false, accTravel: false }"
     x-effect="document.body.style.overflow = (accOpen && window.innerWidth < 640) ? 'hidden' : ''"
     @keydown.escape.window="accOpen = false" class="bg-white border-b border-gray-100 sm:border-b-0 sm:bg-gradient-to-r sm:from-[#065f35] sm:via-[#0a7040] sm:to-[#0d8148] sm:shadow-md" style="padding-top: env(safe-area-inset-top, 0px);">
    <!-- Primary Navigation Menu -->
    <div class="max-w-[105rem] mx-auto px-4 sm:px-6 lg:px-8">
        <div class="flex justify-between h-14 sm:h-[72px]">
            {{-- Mobile: thanh trên chỉ còn logo + chấm thông báo; menu chính nằm ở thanh dưới. --}}
            @if ($navUiNew)
                <a href="{{ route('dashboard') }}" class="sm:hidden flex items-center gap-2.5 min-w-0" aria-label="HoanTienPro.VN" data-testid="ui2-header">
                    <img src="/icon-192.png" width="40" height="40" alt="" aria-hidden="true" class="w-10 h-10 rounded-xl shrink-0">
                    <span class="min-w-0 leading-tight">
                        <span class="block font-extrabold text-lg text-[#079b5b] truncate">HoanTienPro.VN</span>
                        <span class="block text-[11px] text-gray-500 truncate">Mua sắm thông minh • Hoàn tiền tối đa</span>
                    </span>
                </a>
            @else
            <a href="{{ route('dashboard') }}" class="sm:hidden flex items-center gap-2 min-w-0" aria-label="Mua gì cũng được hoàn">
                <img src="/icon-192.png" width="36" height="36" alt="" aria-hidden="true" class="w-9 h-9 rounded-xl shrink-0">
                <span class="font-extrabold text-base text-orange-600 leading-tight truncate">Mua gì cũng được hoàn</span>
                @if ($shopeeFashionBadgeCount > 0)
                    <span class="inline-flex items-center justify-center min-w-[1.25rem] h-5 px-1.5 rounded-full bg-red-500 text-white text-[11px] font-semibold leading-none tabular-nums">{{ $shopeeFashionBadgeCount > 99 ? '99+' : $shopeeFashionBadgeCount }}</span>
                @endif
            </a>
            @endif

            {{-- Desktop (>=sm): logo + menu chính dạng "pill" trên nền xanh đậm:
                 Hoàn tiền → Đơn & Ví → Thẻ tín dụng → So sánh giá → Tin tức KM → Đặt vé & Du lịch → Hỗ trợ.
                 Mobile dùng thanh điều hướng dưới (xem cuối file). --}}
            @php
                $pcLink = 'shrink-0 inline-flex items-center gap-2 h-10 px-2.5 lg:px-3 xl:px-3.5 rounded-full text-sm font-semibold whitespace-nowrap transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-white/70';
                $pcIdle = 'text-white/90 hover:bg-white/10 hover:text-white';
                $pcOn = 'bg-emerald-500 text-white shadow-sm';
                $pcIcon = fn (string $key) => '<span class="hidden xl:inline-flex" aria-hidden="true">'.$amSvg($key, 20, 1.8).'</span>';
            @endphp

            <a href="{{ route('dashboard') }}" class="hidden sm:flex shrink-0 items-center gap-3 me-4 xl:me-5" aria-label="HoanTienPro.VN" data-testid="pc-logo">
                <img src="/icon-192.png" width="44" height="44" alt="" aria-hidden="true" class="w-11 h-11 rounded-xl shrink-0 shadow-sm">
                <span class="leading-tight">
                    <span class="block text-xl font-extrabold tracking-tight text-white">HoanTienPro.VN</span>
                    <span class="hidden xl:block text-[11px] text-emerald-100/80">Mua sắm thông minh • Hoàn tiền tối đa</span>
                </span>
            </a>
            <span class="hidden sm:block self-center w-px h-9 bg-white/20 me-3 xl:me-4" aria-hidden="true"></span>

            <div class="hidden sm:flex flex-1 min-w-0 items-center justify-evenly gap-1 overflow-x-auto lg:overflow-visible [scrollbar-width:none] [&::-webkit-scrollbar]:hidden"
                 x-init="$nextTick(() => { const el = $el.querySelector('[aria-current=page]'); if (el && el.scrollIntoView) el.scrollIntoView({ inline: 'nearest', block: 'nearest' }); })">

                <!-- Hoàn tiền (trang chủ) -->
                <a href="{{ route('dashboard') }}"
                   @if ($navIsHome) aria-current="page" @endif
                   class="{{ $pcLink }} {{ $navIsHome ? $pcOn : $pcIdle }}"
                   aria-label="Hoàn tiền{{ $pendingWithdrawCount > 0 ? ' ('.$pendingWithdrawCount.' yêu cầu rút tiền đang chờ xử lý)' : '' }}{{ $shopeeFashionBadgeCount > 0 ? ' ('.$shopeeFashionBadgeCount.' đơn Shopee thời trang cần cào xu)' : '' }}">
                    {!! $pcIcon('home') !!}
                    Hoàn tiền
                    @can('withdrawals.view')
                        @if ($pendingWithdrawCount > 0)
                            <span data-testid="pending-withdraw-badge"
                                  title="{{ $pendingWithdrawCount }} yêu cầu rút tiền đang chờ xử lý"
                                  class="inline-flex items-center justify-center min-w-[1.25rem] h-5 px-1.5 rounded-full bg-red-500 text-white text-[11px] font-semibold leading-none tabular-nums">
                                {{ $pendingWithdrawCount > 99 ? '99+' : $pendingWithdrawCount }}
                            </span>
                        @endif
                    @endcan
                    @if ($shopeeFashionBadgeCount > 0)
                        <span data-testid="shopee-fashion-badge"
                              data-shopee-fashion-badge
                              title="{{ $shopeeFashionBadgeCount }} đơn Shopee thời trang cần cào xu"
                              class="inline-flex items-center justify-center min-w-[1.25rem] h-5 px-1.5 rounded-full bg-red-500 text-white text-[11px] font-semibold leading-none tabular-nums ring-2 ring-white">
                            {{ $shopeeFashionBadgeCount > 99 ? '99+' : $shopeeFashionBadgeCount }}
                        </span>
                    @endif
                </a>

                <!-- Đơn & Ví -->
                <a href="{{ route('wallet.index') }}"
                   @if ($navIsWallet) aria-current="page" @endif
                   class="{{ $pcLink }} {{ $navIsWallet ? $pcOn : $pcIdle }}"
                   aria-label="Đơn và Ví">
                    {!! $pcIcon('wallet') !!}Đơn &amp; Ví
                </a>

                <!-- Thẻ tín dụng -->
                <a href="{{ route('credit-cards.index') }}"
                   @if ($navIsCard) aria-current="page" @endif
                   class="{{ $pcLink }} {{ $navIsCard ? $pcOn : $pcIdle }}"
                   aria-label="Thẻ tín dụng">
                    {!! $pcIcon('card') !!}Thẻ tín dụng
                </a>

                <!-- Tiện ích khác: So sánh giá, Tin tức KM, Hướng dẫn, Đặt vé & khách sạn (Mobile dùng sheet "Thêm" / bottom-sheet bên dưới) -->
                @php $navUtilActive = request()->routeIs('price-comparison.*', 'promotion-news.*', 'guide.*'); @endphp
                <div class="relative shrink-0" @click.away="showUtil = false" @keydown.escape.window="showUtil = false" data-testid="pc-utilities">
                    <button type="button" @click="showUtil = !showUtil"
                            @if ($navUtilActive) aria-current="page" @endif
                            class="{{ $pcLink }} {{ $navUtilActive ? $pcOn : $pcIdle }}"
                            :class="showUtil ? 'bg-white/15 text-white' : ''"
                            :aria-expanded="showUtil ? 'true' : 'false'" aria-expanded="false" aria-haspopup="true"
                            aria-label="Tiện ích khác">
                        {!! $pcIcon('grid') !!}Tiện ích khác
                        <svg class="w-3.5 h-3.5 transition-transform" :class="{'rotate-180': showUtil}" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M19 9l-7 7-7-7"/>
                        </svg>
                    </button>

                    {{-- Chỉ >=sm (mobile dùng sheet "Thêm" và bottom-sheet đặt vé). x-show đặt ở khối ngoài để không lộ khung rỗng. --}}
                    <div class="hidden sm:block absolute left-1/2 -translate-x-1/2 mt-3 w-64 rounded-2xl border border-gray-100 bg-white p-2 shadow-xl z-50"
                         x-show="showUtil" x-cloak style="display: none;"
                         x-transition:enter="transition ease-out duration-150"
                         x-transition:enter-start="opacity-0 scale-95"
                         x-transition:enter-end="opacity-100 scale-100"
                         x-transition:leave="transition ease-in duration-100"
                         x-transition:leave-start="opacity-100 scale-100"
                         x-transition:leave-end="opacity-0 scale-95">
                        @foreach ([
                            ['So sánh giá', 'price-comparison.index', 'price-comparison.*', 'search'],
                            ['Tin tức KM', 'promotion-news.index', 'promotion-news.*', 'news'],
                            ['Hướng dẫn', 'guide.index', 'guide.*', 'book'],
                        ] as [$uLabel, $uRoute, $uPattern, $uIcon])
                            <a href="{{ route($uRoute) }}" @if (request()->routeIs($uPattern)) aria-current="page" @endif
                               class="flex items-center gap-3 rounded-xl px-3 py-2.5 text-sm font-semibold text-gray-700 hover:bg-emerald-50 hover:text-emerald-700 aria-[current=page]:bg-emerald-50 aria-[current=page]:text-emerald-700 transition-colors">
                                <span class="text-emerald-600">{!! $amSvg($uIcon, 20, 1.8) !!}</span>{{ $uLabel }}
                            </a>
                        @endforeach
                        @if ($travelPlatforms->isNotEmpty())
                            <div class="mt-1 border-t border-gray-100 pt-2">
                                <p class="flex items-center gap-2 px-3 pb-1 text-xs font-bold uppercase tracking-wide text-gray-400"><span class="text-emerald-600">{!! $amSvg('plane', 16, 1.8) !!}</span>Đặt vé &amp; khách sạn</p>
                                @foreach($travelPlatforms as $platform)
                                    <a href="{{ $platform['url'] }}" target="_blank" rel="noopener noreferrer"
                                       class="block rounded-xl px-3 py-2 ps-10 text-sm text-gray-700 hover:bg-gray-50 transition-colors">
                                        {{ $platform['name'] }}
                                    </a>
                                @endforeach
                            </div>
                        @endif
                    </div>
                </div>

                <!-- Hỗ trợ -->
                <button @click="showSupport = true"
                        class="{{ $pcLink }} {{ $pcIdle }}"
                        aria-label="Hỗ trợ">
                    {!! $pcIcon('headset') !!}Hỗ trợ
                </button>
            </div>

            {{-- Menu tài khoản v2: PC = nút avatar + tên mở panel 460px; Mobile = avatar tròn mở panel gần full màn hình.
                 Gồm cả khối Quản trị (theo quyền) và Đăng xuất, thay cho dropdown Quản trị/tài khoản cũ. --}}
            <div class="relative flex items-center sm:ms-4 gap-1 sm:gap-2">
                {{-- Admin (PC): CPU / RAM máy chủ ngay dưới avatar, làm mới mỗi 60 giây khi tab đang mở (server cache 60 giây). --}}
                @if ($navUser->hasRole('Admin'))
                    <div class="hidden sm:block absolute right-0 bottom-0.5 whitespace-nowrap text-[10px] leading-3 font-semibold text-white/80 tabular-nums" data-testid="server-stats"
                         x-data="{
                            cpu: null, ram: null, total: null,
                            async load() {
                                if (document.hidden) return;
                                try {
                                    const r = await fetch(@js(route('admin.server-stats')), { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' });
                                    if (!r.ok) throw new Error();
                                    const d = await r.json();
                                    this.cpu = d.cpu_percent; this.ram = d.ram_used_gb; this.total = d.ram_total_gb;
                                } catch (e) { this.cpu = null; this.ram = null; this.total = null; }
                            },
                            init() { this.load(); this.timer = setInterval(() => this.load(), 60000); },
                            destroy() { clearInterval(this.timer); }
                         }"
                         :title="'CPU ' + (cpu === null ? '—' : cpu + '%') + ' · RAM ' + (ram === null ? '—' : ram + '/' + total + ' GB')">
                        CPU <span x-text="cpu === null ? '—' : cpu + '%'">—</span>
                        <span class="opacity-60">·</span>
                        RAM <span x-text="ram === null ? '—' : ram + '/' + total + ' GB'">—</span>
                    </div>
                @endif
                {{-- Chuông: bấm mở danh sách thông báo (đơn thời trang cần cào xu, rút tiền chờ duyệt, chào mừng user mới). --}}
                @include('layouts.partials.nav-bell', ['bellOnMobile' => (bool) $navUiNew])
                <span class="hidden sm:block h-9 w-px bg-white/20 mx-1" aria-hidden="true"></span>

                <div class="am-wrap" data-testid="account-menu" @click.outside="accOpen = false">
                    {{-- PC: nút avatar + tên. --}}
                    <div class="hidden sm:block">
                        <button type="button" class="am-btn" data-testid="account-menu-trigger"
                                @click="accOpen = !accOpen"
                                :aria-expanded="accOpen ? 'true' : 'false'"
                                :aria-label="accOpen ? 'Đóng menu tài khoản' : 'Mở menu tài khoản'"
                                aria-haspopup="true" aria-controls="am-panel" aria-expanded="false" aria-label="Mở menu tài khoản">
                            <span class="am-avatar-sm">
                                <span class="am-ini">{{ $amInitials }}</span>
                                <svg class="am-x" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" aria-hidden="true"><path d="M18 6L6 18 M6 6l12 12"/></svg>
                            </span>
                            <span class="am-name">{{ $navUser->name }}</span>
                            <svg class="am-caret" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 9l6 6 6-6"/></svg>
                        </button>
                    </div>
                    {{-- Mobile: nút tròn dựng bằng class Tailwind (cùng kiểu nút avatar cũ) để luôn đúng hình tròn 44px. --}}
                    <button type="button" class="sm:hidden inline-flex shrink-0 items-center justify-center w-11 h-11 rounded-full bg-[#079b5b] text-white font-bold text-sm focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500" data-testid="account-menu-trigger-mobile"
                            @click="accOpen = !accOpen" :aria-expanded="accOpen ? true : false" aria-haspopup="true" aria-controls="am-panel" aria-expanded="false" aria-label="Tài khoản">
                        <span x-show="!accOpen">{{ $amInitials }}</span>
                        <svg x-show="accOpen" x-cloak style="display:none" class="w-5 h-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" aria-hidden="true"><path d="M18 6L6 18 M6 6l12 12"/></svg>
                    </button>

                    {{-- Nền tối chỉ hiện ở mobile (CSS ẩn ở PC); bấm vào để đóng. --}}
                    <button type="button" class="am-backdrop" :class="{ 'am-open': accOpen }" x-show="accOpen" x-cloak @click="accOpen = false" aria-label="Đóng menu tài khoản" tabindex="-1"></button>

                    <div id="am-panel" class="am-panel" role="dialog" aria-label="Menu tài khoản" x-show="accOpen" x-cloak
                         x-transition:enter="transition ease-out duration-150"
                         x-transition:enter-start="opacity-0 scale-95"
                         x-transition:enter-end="opacity-100 scale-100"
                         x-transition:leave="transition ease-in duration-100"
                         x-transition:leave-start="opacity-100"
                         x-transition:leave-end="opacity-0"
                         style="display: none;">
                        <div class="am-top">
                            <a class="am-user" href="{{ route('profile.edit') }}">
                                <span class="am-p-avatar">{{ $amInitials }}</span>
                                <span class="am-user-t">
                                    <span class="am-p-name">{{ $navUser->name }}</span>
                                    <span class="am-p-email">{{ $navUser->email }}</span>
                                </span>
                                <span class="am-go">Hồ sơ {!! $amSvg('chevR', 16) !!}</span>
                            </a>
                            @if ($amAdminCount > 0)
                                <details class="am-admin" data-testid="nav-admin-menu" @if ($navIsAdmin) open @endif
                                         x-init="(() => { try { if (localStorage.getItem('accAdminOpen') === '1') $el.open = true } catch (e) {} })()"
                                         @toggle="(() => { try { localStorage.setItem('accAdminOpen', $el.open ? '1' : '0') } catch (e) {} })()">
                                    <summary data-testid="nav-admin-trigger">
                                        <span class="am-admin-ic">{!! $amSvg('shield', 17) !!}</span>
                                        <span style="font-weight:600;flex:1">Quản trị</span>
                                        <span class="am-pill am-gray" style="font-size:12px">{{ $amAdminCount }} mục</span>
                                        <span class="am-admin-caret">{!! $amSvg('chevD') !!}</span>
                                    </summary>
                                    <div class="am-admin-cols" style="--am-cols: {{ count($navAdminGroups) }}">
                                        @foreach ($navAdminGroups as $group => $items)
                                            <div class="am-admin-col">
                                                <div class="am-admin-group">{{ $group }}</div>
                                                @foreach ($items as [$label, $route, $pattern])
                                                    <a href="{{ route($route) }}" @if (request()->routeIs($pattern)) aria-current="page" @endif>{{ $label }}</a>
                                                @endforeach
                                            </div>
                                        @endforeach
                                    </div>
                                </details>
                            @endif
                            <div class="am-apps" role="group" aria-label="Chuyển ứng dụng">
                                <a class="am-app {{ $amInCard ? '' : 'am-on' }}" href="{{ route('dashboard') }}" @if (! $amInCard) aria-current="page" @endif>
                                    <span class="am-app-head">
                                        <span class="am-app-ic am-green">{!! $amSvg('bag') !!}</span>
                                        @if (! $amInCard)
                                            <span class="am-pill am-green">{!! $amSvg('check', 11, 3) !!}Đang dùng</span>
                                        @else
                                            <span style="color:var(--text-4)">{!! $amSvg('ext') !!}</span>
                                        @endif
                                    </span>
                                    <span class="am-app-t"><span class="am-app-name">Hoàn Tiền AFF</span><span class="am-app-sub">Mua sắm hoàn tiền</span></span>
                                </a>
                                <a class="am-app {{ $amInCard ? 'am-on' : '' }}" href="{{ url('/thetindung') }}" @if ($amInCard) aria-current="page" @endif>
                                    <span class="am-app-head">
                                        <span class="am-app-ic am-blue">{!! $amSvg('card') !!}</span>
                                        @if ($amInCard)
                                            <span class="am-pill am-green">{!! $amSvg('check', 11, 3) !!}Đang dùng</span>
                                        @else
                                            <span style="color:var(--text-4)">{!! $amSvg('ext') !!}</span>
                                        @endif
                                    </span>
                                    <span class="am-app-t"><span class="am-app-name">Thẻ tín dụng</span><span class="am-app-sub">Tối ưu hoàn tiền thẻ</span></span>
                                </a>
                            </div>
                        </div>

                        <div class="am-sec">
                            <div class="am-sec-h">Tài khoản &amp; tiện ích</div>
                            <div class="am-grid2">
                                @foreach ($amAccountTiles as [$label, $sub, $route, $pattern, $icon])
                                    <a class="am-tile am-acc" href="{{ route($route) }}" @if (request()->routeIs($pattern)) aria-current="page" @endif>
                                        <span class="am-chip">{!! $amSvg($icon) !!}</span>
                                        <span class="am-tile-t"><span class="am-tile-title">{{ $label }}</span><span class="am-tile-sub">{{ $sub }}</span></span>
                                    </a>
                                @endforeach
                                <button type="button" class="am-tile am-acc" @click="accOpen = false; showSupport = true">
                                    <span class="am-chip">{!! $amSvg('headset') !!}</span>
                                    <span class="am-tile-t"><span class="am-tile-title">Hỗ trợ</span><span class="am-tile-sub">Zalo, Facebook, Email</span></span>
                                </button>
                                {{-- Cài app ra màn hình chính (PWA). Ẩn khi đang mở từ app đã cài. Xem layouts/partials/pwa-install. --}}
                                @if (config('pwa.enabled'))
                                    <button type="button" class="am-tile am-acc" data-testid="pwa-install-tile" data-track="pwa_install_click"
                                            x-show="! $store.pwa.installed" x-cloak
                                            @click="accOpen = false; $store.pwa.install()">
                                        <span class="am-chip"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="6" y="2" width="12" height="20" rx="2"/><path d="M12 7v7M9 11l3 3 3-3M10 18h4"/></svg></span>
                                        <span class="am-tile-t"><span class="am-tile-title">Cài ứng dụng</span><span class="am-tile-sub">{{ $amInCard ? 'App Thẻ tín dụng' : 'Ra màn hình chính' }}</span></span>
                                    </button>
                                @endif
                                {{-- Bật/tắt thông báo đẩy trên máy này — LUÔN hiện (kể cả khi đang mở từ app đã cài). Store: resources/js/push.js. --}}
                                @if ($pushEnabled)
                                    <button type="button" class="am-tile am-acc" data-testid="push-tile"
                                            @click="$store.push.state === 'need-install' ? (window.location.href = @js(route('guide.show', 'cai-dat-app'))) : ($store.push.panel = ! $store.push.panel)"
                                            :aria-expanded="$store.push.panel ? 'true' : 'false'" aria-controls="am-push">
                                        <span class="am-chip">{!! $amSvg('bell') !!}</span>
                                        <span class="am-tile-t"><span class="am-tile-title">Thông báo</span><span class="am-tile-sub" x-text="$store.push.label">Điện thoại</span></span>
                                    </button>
                                @endif
                            </div>
                            @if ($pushEnabled)
                                <div id="am-push" x-show="$store.push.panel" x-cloak style="display: none;" data-testid="push-panel"
                                     class="mt-2 rounded-xl border border-gray-200 bg-white p-3 text-sm text-gray-700">
                                    <template x-if="$store.push.state === 'off' || $store.push.state === 'loading'">
                                        <div class="space-y-2">
                                            <p>Nhận thông báo ngay trên máy này khi có <b>đơn mới, tiền hoàn vào ví, rút tiền được xử lý</b>.</p>
                                            <button type="button" @click="$store.push.enable()" :disabled="$store.push.busy"
                                                    class="w-full min-h-[44px] rounded-lg bg-emerald-700 font-semibold text-white disabled:opacity-60">Bật thông báo</button>
                                        </div>
                                    </template>
                                    <template x-if="$store.push.state === 'on'">
                                        <div class="flex flex-wrap items-center justify-between gap-2">
                                            <span class="font-semibold text-emerald-700">Đang bật trên máy này</span>
                                            <span class="flex gap-2">
                                                <button type="button" @click="$store.push.test()" class="min-h-[44px] rounded-lg border border-gray-300 px-3 font-semibold">Gửi thử</button>
                                                <button type="button" @click="$store.push.disable()" :disabled="$store.push.busy" class="min-h-[44px] rounded-lg px-3 text-gray-500">Tắt</button>
                                            </span>
                                        </div>
                                    </template>
                                    <template x-if="$store.push.state === 'denied'">
                                        <p class="text-red-700">Bạn đã chặn thông báo cho trang này. Vào Cài đặt của trình duyệt/điện thoại → Thông báo → cho phép hoantienpro.vn, rồi tải lại trang.</p>
                                    </template>
                                    <template x-if="$store.push.state === 'unsupported'">
                                        <p class="text-gray-500">Trình duyệt này chưa hỗ trợ thông báo đẩy. Hãy mở bằng Chrome/Safari hoặc từ app đã cài.</p>
                                    </template>
                                    <p x-show="$store.push.message" x-text="$store.push.message" class="mt-2 text-xs text-gray-500"></p>
                                </div>
                            @endif
                        </div>

                        <div class="am-sec">
                            <div class="am-sec-h">Các tiện ích khác</div>
                            <div class="am-grid4">
                                <a class="am-tile am-util" href="{{ route('price-comparison.index') }}" @if (request()->routeIs('price-comparison.*')) aria-current="page" @endif>
                                    <span class="am-chip">{!! $amSvg('tag') !!}</span><span class="am-util-t">So sánh giá</span>
                                </a>
                                <a class="am-tile am-util" href="{{ route('promotion-news.index') }}" @if (request()->routeIs('promotion-news.*')) aria-current="page" @endif>
                                    <span class="am-chip">{!! $amSvg('news') !!}</span><span class="am-util-t">Tin tức KM</span>
                                </a>
                                @if ($travelPlatforms->isNotEmpty())
                                    <button type="button" class="am-tile am-util" @click="accTravel = !accTravel" :aria-expanded="accTravel ? 'true' : 'false'" aria-expanded="false" aria-controls="am-travel">
                                        <span class="am-chip">{!! $amSvg('plane') !!}</span><span class="am-util-t">Đặt vé,<br>khách sạn</span>
                                    </button>
                                @endif
                                <button type="button" class="am-tile am-util am-soon" aria-disabled="true" title="Đang phát triển" @click.prevent>
                                    <span class="am-chip">{!! $amSvg('grid') !!}</span><span class="am-util-t">Xem thêm</span><span class="am-pill am-gray am-xs">Sắp có</span>
                                </button>
                            </div>
                            @if ($travelPlatforms->isNotEmpty())
                                <div id="am-travel" class="am-travel" x-show="accTravel" x-cloak style="display: none;">
                                    @foreach ($travelPlatforms as $platform)
                                        <a href="{{ $platform['url'] }}" target="_blank" rel="noopener noreferrer">
                                            <span>{{ $platform['name'] }}</span>
                                            <span style="color:var(--text-4)">{!! $amSvg('ext', 16) !!}</span>
                                        </a>
                                    @endforeach
                                </div>
                            @endif
                        </div>

                        <div class="am-foot">
                            <form method="POST" action="{{ route('logout') }}">
                                @csrf
                                <button type="submit" class="am-logout">{!! $amSvg('logout') !!}Đăng xuất</button>
                            </form>
                            <span class="am-domain">hoantienpro.vn</span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    @if (config('pwa.enabled'))
        @include('layouts.partials.pwa-install', ['pwaAppLabel' => $amInCard ? 'Thẻ tín dụng' : 'Hoàn Tiền'])
    @endif
    @if ($pushEnabled)
        <script type="application/json" id="hx-push-config">{!! json_encode($pushConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES) !!}</script>
    @endif

    {{-- Mobile: bottom sheet "Thêm" (tài khoản, hướng dẫn, công cụ phụ, admin). --}}
    <div class="sm:hidden">
    <x-bottom-sheet show="showMore" title="Thêm">
        <div class="grid grid-cols-2 gap-2">
            @if ($navUiNew)
                <a href="{{ route('credit-cards.compare') }}" class="flex items-center gap-2 bg-gray-50 rounded-2xl px-4 h-12 text-sm font-medium text-gray-700">💳 So sánh thẻ</a>
            @endif
            <a href="{{ route('price-comparison.index') }}" class="flex items-center gap-2 bg-gray-50 rounded-2xl px-4 h-12 text-sm font-medium text-gray-700">🔎 So sánh giá</a>
            <a href="{{ route('promotion-news.index') }}" class="flex items-center gap-2 bg-gray-50 rounded-2xl px-4 h-12 text-sm font-medium text-gray-700">📰 Tin tức KM</a>
            <button type="button" @click="showMore = false; showTravel = true" class="flex items-center gap-2 bg-gray-50 rounded-2xl px-4 h-12 text-sm font-medium text-gray-700 text-left">✈️ Đặt vé, khách sạn</button>
            <button type="button" @click="showMore = false; showSupport = true" class="flex items-center gap-2 bg-gray-50 rounded-2xl px-4 h-12 text-sm font-medium text-gray-700 text-left">💬 Hỗ trợ</button>
        </div>
        @php
            // Cùng class với component x-responsive-nav-link, viết thẳng <a> vì danh sách này có tới ~35 link
            // (Admin) và mỗi lần dựng component tốn ~0,4 ms trên MỌI trang.
            $rnlClass = fn (bool $active) => $active
                ? 'block w-full ps-3 pe-4 py-2 border-l-4 border-indigo-400 text-start text-base font-medium text-indigo-700 bg-indigo-50 focus:outline-none focus:text-indigo-800 focus:bg-indigo-100 focus:border-indigo-700 transition duration-150 ease-in-out'
                : 'block w-full ps-3 pe-4 py-2 border-l-4 border-transparent text-start text-base font-medium text-gray-600 hover:text-gray-800 hover:bg-gray-50 hover:border-gray-300 focus:outline-none focus:text-gray-800 focus:bg-gray-50 focus:border-gray-300 transition duration-150 ease-in-out';
        @endphp
        <div class="pt-2 space-y-4">
            <div>
                <div class="px-1 pb-1">
                    <div class="font-medium text-base text-gray-800">{{ Auth::user()->name }}</div>
                    <div class="font-medium text-sm text-gray-500">{{ Auth::user()->email }}</div>
                </div>
                @foreach ($navAccountItems as [$label, $route, $pattern])
                    <a class="{{ $rnlClass(request()->routeIs($pattern)) }}" href="{{ route($route) }}">{{ $label }}</a>
                @endforeach
            </div>

            @foreach ($navAdminGroups as $group => $items)
                <div class="border-t border-gray-200 pt-3" data-testid="nav-admin-group">
                    <div class="px-1 pb-1 text-xs font-semibold text-gray-400">Quản trị · {{ $group }}</div>
                    @foreach ($items as [$label, $route, $pattern])
                        <a class="{{ $rnlClass(request()->routeIs($pattern)) }}" href="{{ route($route) }}">{{ $label }}</a>
                    @endforeach
                </div>
            @endforeach

            <form method="POST" action="{{ route('logout') }}" class="border-t border-gray-200 pt-2">
                @csrf
                <a class="{{ $rnlClass(false) }}" href="{{ route('logout') }}" onclick="event.preventDefault(); this.closest('form').submit();">
                    {{ __('Đăng xuất') }}
                </a>
            </form>
        </div>
    </x-bottom-sheet>
    </div>

    {{-- Bottom Sheet: Hỗ trợ khách hàng --}}
    <x-bottom-sheet show="showSupport">
        <div class="flex items-start gap-3" data-testid="support-sheet-head">
            <span class="flex h-14 w-14 shrink-0 items-center justify-center rounded-2xl bg-emerald-50 text-emerald-600">{!! $amSvg('headset', 28) !!}</span>
            <div class="min-w-0 flex-1">
                <h3 class="text-xl font-extrabold leading-tight text-gray-900">Hỗ trợ khách hàng</h3>
                <p class="mt-0.5 text-sm text-gray-500">Giải đáp thắc mắc • Hướng dẫn • Góp ý</p>
            </div>
            <button type="button" @click="showSupport = false" class="-mr-1 -mt-1 rounded-full p-1.5 text-gray-400 hover:text-gray-600" aria-label="Đóng">
                <svg class="h-6 w-6" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>

        <div class="grid grid-cols-3 gap-2.5">
            <a href="{{ route('guide.show', 'cau-hoi-thuong-gap') }}" class="flex flex-col items-center gap-2 rounded-2xl bg-emerald-50 px-1.5 py-4 text-center text-[13px] font-bold leading-tight text-gray-900">
                <span class="text-emerald-600">
                    <svg width="30" height="30" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12a8 8 0 0 1-8 8H5l-2 2V12a8 8 0 0 1 8-8h2a8 8 0 0 1 8 8z"/><path d="M9.7 9.5a2.4 2.4 0 1 1 3.4 2.2c-.7.4-1.1.9-1.1 1.6 M12 16.2h.01"/></svg>
                </span>
                <span>Câu hỏi thường gặp (FAQ)</span>
            </a>
            <a href="{{ route('guide.index') }}" class="flex flex-col items-center gap-2 rounded-2xl bg-sky-50 px-1.5 py-4 text-center text-[13px] font-bold leading-tight text-gray-900">
                <span class="text-sky-600">{!! $amSvg('book', 30, 1.8) !!}</span>
                <span>Hướng dẫn sử dụng</span>
            </a>
            <a href="mailto:tintuctonghop101@gmail.com?subject={{ rawurlencode('Góp ý / báo lỗi HoanTienPro.VN') }}" class="flex flex-col items-center gap-2 rounded-2xl bg-violet-50 px-1.5 py-4 text-center text-[13px] font-bold leading-tight text-gray-900">
                <span class="text-violet-600">
                    <svg width="30" height="30" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17 3H5a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h1v3l3.5-3H17a2 2 0 0 0 2-2V5a2 2 0 0 0-2-2z"/><path d="M7.5 7.5h7 M7.5 11h4 M21 8v10a2 2 0 0 1-2 2h-1"/></svg>
                </span>
                <span>Góp ý &amp; báo lỗi</span>
            </a>
        </div>

        <div class="border-t border-gray-100 pt-4">
            <h4 class="text-lg font-extrabold text-gray-900">Liên hệ nhanh với chúng tôi</h4>
        </div>

        {{-- Zalo cá nhân --}}
        <div class="space-y-3 rounded-2xl border border-gray-100 bg-white p-3 shadow-sm">
            <div class="flex items-center gap-3">
                <span class="flex h-12 w-12 shrink-0 items-center justify-center rounded-xl bg-sky-50 text-sm font-extrabold text-blue-600">Zalo</span>
                <div class="min-w-0 flex-1">
                    <p class="text-base font-bold text-gray-900">Hỗ trợ qua Zalo</p>
                    <p class="text-sm text-gray-500">Phản hồi nhanh trong giờ làm việc</p>
                </div>
                <span class="text-gray-400">{!! $amSvg('chevR', 20) !!}</span>
            </div>
            <a href="https://zalo.me/0908505990" target="_blank" rel="noopener noreferrer"
               class="flex h-12 w-full items-center justify-center gap-2 rounded-xl bg-blue-600 text-sm font-bold text-white shadow-sm transition-colors hover:bg-blue-700 focus:outline-none focus:ring-2 focus:ring-blue-300"
               aria-label="Mở Zalo hỗ trợ">
                <span class="rounded-full bg-white px-1.5 py-0.5 text-[10px] font-extrabold leading-none text-blue-600">Zalo</span>
                Mở Zalo hỗ trợ
            </a>
        </div>

        {{-- Facebook (ngay dưới Zalo cá nhân) --}}
        <div class="space-y-3 rounded-2xl border border-gray-100 bg-white p-3 shadow-sm" data-testid="support-facebook">
            <div class="flex items-center gap-3">
                <span class="flex h-12 w-12 shrink-0 items-center justify-center rounded-xl bg-blue-50 text-[#1877F2]">
                    <svg width="26" height="26" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M13.5 21v-7.5h2.6l.4-3h-3V8.6c0-.9.3-1.5 1.6-1.5h1.6V4.4c-.3 0-1.2-.1-2.4-.1-2.4 0-4 1.4-4 4.1v2.1H7.5v3h2.8V21h3.2z"/></svg>
                </span>
                <div class="min-w-0 flex-1">
                    <p class="text-base font-bold text-gray-900">Kết nối Facebook</p>
                    <p class="text-sm text-gray-500">Nhắn tin trực tiếp qua Facebook</p>
                </div>
                <span class="text-gray-400">{!! $amSvg('chevR', 20) !!}</span>
            </div>
            <a href="https://www.facebook.com/duong.n.duy" target="_blank" rel="noopener noreferrer"
               class="flex h-12 w-full items-center justify-center gap-2 rounded-xl bg-[#1877F2] text-sm font-bold text-white shadow-sm transition-colors hover:bg-[#1468d8] focus:outline-none focus:ring-2 focus:ring-blue-300"
               aria-label="Mở Facebook hỗ trợ">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M13.5 21v-7.5h2.6l.4-3h-3V8.6c0-.9.3-1.5 1.6-1.5h1.6V4.4c-.3 0-1.2-.1-2.4-.1-2.4 0-4 1.4-4 4.1v2.1H7.5v3h2.8V21h3.2z"/></svg>Mở Facebook
            </a>
        </div>

        {{-- Nhóm Zalo --}}
        <div class="space-y-3 rounded-2xl border border-gray-100 bg-white p-3 shadow-sm">
            <div class="flex items-start gap-3">
                <span class="flex h-12 w-12 shrink-0 items-center justify-center rounded-xl bg-violet-50 text-violet-600">{!! $amSvg('users', 26) !!}</span>
                <div class="min-w-0 flex-1 space-y-1.5">
                    <p class="text-base font-bold leading-snug text-gray-900">Nhóm Săn Voucher, Deal Hot Shopee</p>
                    <ul class="space-y-1 text-sm text-gray-600">
                        @foreach (['Voucher Shopee mới nhất', 'Mã giảm giá hấp dẫn', 'Deal Hot mỗi ngày', 'Thông báo cập nhật HoanTienPro.VN'] as $perk)
                            <li class="flex items-center gap-2">
                                <span class="flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-emerald-500 text-white">{!! $amSvg('check', 12, 3) !!}</span>{{ $perk }}
                            </li>
                        @endforeach
                    </ul>
                </div>
                <span class="text-gray-400">{!! $amSvg('chevR', 20) !!}</span>
            </div>
            <a href="https://zalo.me/g/zrlr2wd7pxkeqnjjfyus" target="_blank" rel="noopener noreferrer"
               class="flex h-12 w-full items-center justify-center gap-2 rounded-xl bg-violet-600 text-sm font-bold text-white shadow-sm transition-colors hover:bg-violet-700 focus:outline-none focus:ring-2 focus:ring-violet-300"
               aria-label="Tham gia nhóm Zalo">
                {!! $amSvg('users', 18) !!}Tham gia nhóm
            </a>
        </div>

        {{-- Email --}}
        <div class="space-y-3 rounded-2xl border border-gray-100 bg-white p-3 shadow-sm">
            <div class="flex items-center gap-3">
                <span class="flex h-12 w-12 shrink-0 items-center justify-center rounded-xl bg-orange-50 text-orange-500">
                    <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 7l9 6 9-6"/></svg>
                </span>
                <div class="min-w-0 flex-1">
                    <p class="text-base font-bold text-gray-900">Hỗ trợ qua Email</p>
                    <p class="text-sm text-gray-500">Gửi yêu cầu, thắc mắc chi tiết</p>
                    <p class="select-all break-all text-xs text-gray-400">tintuctonghop101@gmail.com</p>
                </div>
                <span class="text-gray-400">{!! $amSvg('chevR', 20) !!}</span>
            </div>
            <a href="mailto:tintuctonghop101@gmail.com"
               class="flex h-12 w-full items-center justify-center gap-2 rounded-xl border border-blue-500 bg-white text-sm font-bold text-blue-600 transition-colors hover:bg-blue-50 focus:outline-none focus:ring-2 focus:ring-blue-300"
               aria-label="Gửi Email">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 7l9 6 9-6"/></svg>Gửi Email
            </a>
        </div>

        {{-- Giờ hỗ trợ --}}
        <div class="flex items-center gap-3 rounded-2xl bg-emerald-50 px-4 py-3.5">
            <span class="text-emerald-600">
                <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
            </span>
            <div class="min-w-0 flex-1">
                <p class="text-base font-bold text-emerald-700">Thời gian hỗ trợ</p>
                <p class="text-sm text-gray-600">Thứ 2 – Chủ nhật: 08:00 – 22:00</p>
            </div>
            <span class="text-emerald-500">{!! $amSvg('headset', 40, 1.6) !!}</span>
        </div>

        {{-- Thông điệp --}}
        <div class="rounded-2xl border border-amber-200 bg-amber-50 p-4">
            <p class="text-xs leading-relaxed text-amber-800 sm:text-sm">
                🎁 Mua Shopee qua HoanTienPro.VN để được hoàn lại từ 50%–70% hoa hồng Affiliate (tùy từng sản phẩm và chính sách áp dụng). Nếu đã mua sắm, đừng bỏ lỡ khoản tiền hoàn dành cho bạn!
            </p>
        </div>
    </x-bottom-sheet>

    {{-- Bottom Sheet: Đặt vé máy bay, khách sạn (chỉ Mobile) --}}
    <div class="sm:hidden">
        <x-bottom-sheet show="showTravel" title="Đặt vé máy bay, khách sạn">
            <div class="space-y-2">
                @foreach($travelPlatforms as $platform)
                    <a href="{{ $platform['url'] }}"
                       target="_blank" rel="noopener noreferrer"
                       class="flex items-center justify-between bg-gray-50 rounded-2xl px-4 h-12 text-sm font-medium text-gray-700 hover:bg-gray-100 transition-colors">
                        <span>{{ $platform['name'] }}</span>
                        <svg class="w-4 h-4 text-gray-400" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/>
                        </svg>
                    </a>
                @endforeach
            </div>
        </x-bottom-sheet>
    </div>
    {{-- Mobile: thanh điều hướng dưới (cố định). Chừa safe-area cho iPhone. --}}
    <div class="sm:hidden fixed inset-x-0 bottom-0 z-40 bg-white border-t border-gray-200" style="padding-bottom: env(safe-area-inset-bottom, 0px);" data-testid="bottom-nav">
        @if ($navUiNew)
        {{-- Giao diện 2: đúng 4 mục chia đều, icon trên nhãn dưới, active xanh. "So sánh" nằm trong "Thêm". --}}
        @php
            $tab2 = fn (bool $active) => 'relative flex flex-col items-center justify-center gap-0.5 mx-1 my-1 rounded-2xl text-[11px] leading-tight font-semibold min-h-[44px] focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500 '.($active ? 'bg-emerald-50 text-[#079b5b]' : 'text-gray-600');
        @endphp
        <div class="grid grid-cols-4 h-16">
            <a href="{{ route('dashboard') }}" @if ($navIsHome) aria-current="page" @endif class="{{ $tab2($navIsHome) }}">
                <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M3 10.5L12 3l9 7.5V20a1 1 0 01-1 1h-5v-6H9v6H4a1 1 0 01-1-1v-9.5z"/></svg>
                <span>Hoàn tiền AFF</span>
                @if ($shopeeFashionBadgeCount > 0 || $pendingWithdrawCount > 0)
                    <span class="absolute top-1 left-1/2 ml-3 w-2.5 h-2.5 rounded-full bg-red-500 ring-2 ring-white"></span>
                @endif
            </a>
            <a href="{{ route('wallet.index') }}" @if ($navIsWallet) aria-current="page" @endif class="{{ $tab2($navIsWallet) }}">
                <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M3 7a2 2 0 012-2h13a1 1 0 011 1v2M3 7v10a2 2 0 002 2h14a1 1 0 001-1v-3m-18-9h16a1 1 0 011 1v3m0 0h-4a2 2 0 100 4h4v-4z"/></svg>
                <span>Đơn &amp; Ví</span>
            </a>
            <a href="{{ route('credit-cards.index') }}" @if ($navIsCard) aria-current="page" @endif class="{{ $tab2($navIsCard) }}">
                <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M3 8a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2H5a2 2 0 01-2-2V8zm0 2.5h18M7 15h3"/></svg>
                <span>Thẻ tín dụng</span>
            </a>
            <button type="button" @click="showMore = true" class="{{ $tab2($navIsMore) }}">
                <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M4 4h6v6H4V4zm10 0h6v6h-6V4zM4 14h6v6H4v-6zm10 0h6v6h-6v-6z"/></svg>
                <span>Thêm</span>
            </button>
        </div>
        @else
        <div class="grid grid-cols-4 h-16">
            @php
                $tab = fn (bool $active) => $active ? 'text-orange-600' : 'text-gray-500';
            @endphp
            <a href="{{ route('dashboard') }}" @if ($navIsHome) aria-current="page" @endif class="relative flex flex-col items-center justify-center gap-0.5 text-xs font-medium {{ $tab($navIsHome) }}">
                <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M3 10.5L12 3l9 7.5V20a1 1 0 01-1 1h-5v-6H9v6H4a1 1 0 01-1-1v-9.5z"/></svg>
                Hoàn tiền
                @if ($shopeeFashionBadgeCount > 0 || $pendingWithdrawCount > 0)
                    <span class="absolute top-1.5 left-1/2 ml-2.5 w-2.5 h-2.5 rounded-full bg-red-500 ring-2 ring-white"></span>
                @endif
            </a>
            <a href="{{ route('wallet.index') }}" @if ($navIsWallet) aria-current="page" @endif class="flex flex-col items-center justify-center gap-0.5 text-xs font-medium {{ $tab($navIsWallet) }}">
                <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M3 7a2 2 0 012-2h13a1 1 0 011 1v2M3 7v10a2 2 0 002 2h14a1 1 0 001-1v-3m-18-9h16a1 1 0 011 1v3m0 0h-4a2 2 0 100 4h4v-4z"/></svg>
                Đơn &amp; Ví
            </a>
            <a href="{{ route('credit-cards.index') }}" @if ($navIsCard) aria-current="page" @endif class="flex flex-col items-center justify-center gap-0.5 text-xs font-medium {{ $tab($navIsCard) }}">
                <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M3 8a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2H5a2 2 0 01-2-2V8zm0 2.5h18M7 15h3"/></svg>
                Thẻ
            </a>
            <button type="button" @click="showMore = true" class="flex flex-col items-center justify-center gap-0.5 text-xs font-medium {{ $tab($navIsMore) }}">
                <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 12h.01M12 12h.01M19 12h.01"/></svg>
                Thêm
            </button>
        </div>
        @endif
    </div>
</nav>

{{-- Cảnh báo Admin/Operator (hỏi máy chủ mỗi 30 giây khi tab đang mở):
     - đang đăng tay: có link mới vào "Hàng chờ Reels / Cấu hình Bot";
     - đang bật bot tự đăng: máy chạy bot mất kết nối (link sẽ nằm chờ). --}}
@if ($navUser->hasRole(['Admin', 'Operator']) && ! request()->routeIs('admin.social-reels.queue'))
    <div x-data="{
            count: 0, show: false, offline: false, offlineAgo: null, latest: 0, timer: null,
            destroy() { clearInterval(this.timer); },
            seen() { try { return parseInt(localStorage.getItem('reelQueueSeen') || '0', 10) || 0 } catch (e) { return 0 } },
            offlineDismissed() { try { return sessionStorage.getItem('reelBotOfflineDismissed') === '1' } catch (e) { return false } },
            async check() {
                if (document.hidden) return;
                try {
                    const res = await fetch('{{ route('admin.social-reels.queue-status') }}', { credentials: 'same-origin', cache: 'no-store', headers: { 'Accept': 'application/json' } });
                    if (!res.ok) return;
                    const data = await res.json();
                    this.count = data.count || 0;
                    this.latest = data.latest_id || 0;
                    const lost = !!data.auto && !!data.bot && !data.bot.online;
                    if (!lost) { try { sessionStorage.removeItem('reelBotOfflineDismissed') } catch (e) {} }
                    this.offline = lost && !this.offlineDismissed();
                    this.offlineAgo = data.bot ? data.bot.last_seen_ago : null;
                    this.show = this.offline || (!data.auto && this.count > 0 && this.latest > this.seen());
                } catch (e) {}
            },
            dismiss() {
                this.show = false;
                try {
                    if (this.offline) sessionStorage.setItem('reelBotOfflineDismissed', '1');
                    else localStorage.setItem('reelQueueSeen', String(this.latest || 0));
                } catch (e) {}
            },
         }"
         x-init="check(); timer = setInterval(() => check(), 30000)"
         @visibilitychange.document="check()"
         x-show="show" x-cloak x-transition
         class="fixed right-4 bottom-20 sm:bottom-6 z-50 w-[calc(100%-2rem)] max-w-sm"
         data-testid="reel-queue-alert">
        <div class="flex items-start gap-3 rounded-2xl bg-white shadow-lg ring-1 p-4" x-bind:class="offline ? 'ring-red-300' : 'ring-orange-200'">
            <span class="text-2xl leading-none" x-text="offline ? '🤖' : '🎬'"></span>
            <a href="{{ route('admin.social-reels.queue') }}" class="flex-1 min-w-0 text-sm">
                <template x-if="offline">
                    <div>
                        <p class="font-semibold text-red-700">Bot đăng Reels mất kết nối</p>
                        <p class="text-gray-600">Đang bật Bot tự đăng nhưng bot không chạy<span x-show="offlineAgo !== null" x-text="' (lần cuối ' + (offlineAgo < 60 ? offlineAgo + ' giây' : Math.floor(offlineAgo / 60) + ' phút') + ' trước)'"></span>.
                            <b class="text-orange-600" x-text="count"></b> link đang chờ — bấm để xử lý.</p>
                    </div>
                </template>
                <template x-if="!offline">
                    <div>
                        <p class="font-semibold text-gray-800">Có link mới chờ comment Reels</p>
                        <p class="text-gray-600"><b class="text-orange-600" x-text="count"></b> link đang chờ đăng — bấm để xem hàng chờ.</p>
                    </div>
                </template>
            </a>
            <button type="button" @click="dismiss()" class="text-gray-400 hover:text-gray-600" aria-label="Đóng">✕</button>
        </div>
    </div>
@endif

{{-- Cảnh báo Admin/Operator: có đơn nghi người khác mua bằng link đã đăng lên Reels (chưa kiểm tra). Ẩn trong phiên khi bấm ✕. --}}
@if ($navUser->hasRole(['Admin', 'Operator']) && ! request()->routeIs('admin.tiktok-order-sync.index')
    && ($reelSuspectCount = app(\App\Services\Social\ReelOrderAttributionAlert::class)->count()) > 0)
    <div x-data="{ show: (() => { try { return sessionStorage.getItem('reelSuspectDismissed') !== '{{ $reelSuspectCount }}' } catch (e) { return true } })() }"
         x-show="show" x-cloak x-transition
         class="fixed right-4 top-20 z-50 w-[calc(100%-2rem)] max-w-sm"
         data-testid="reel-suspect-toast">
        <div class="flex items-start gap-3 rounded-2xl bg-white shadow-lg ring-1 ring-red-300 p-4">
            <span class="text-2xl leading-none">🔴</span>
            <a href="{{ route('admin.tiktok-order-sync.index') }}#reel-suspects" class="flex-1 min-w-0 text-sm">
                <p class="font-semibold text-red-700">Đơn nghi người khác mua qua link Reels</p>
                <p class="text-gray-600"><b>{{ $reelSuspectCount }}</b> nhóm đơn cần kiểm tra — bấm để xem.</p>
            </a>
            <button type="button" @click="show = false; try { sessionStorage.setItem('reelSuspectDismissed', '{{ $reelSuspectCount }}') } catch (e) {}"
                    class="text-gray-400 hover:text-gray-600" aria-label="Đóng">✕</button>
        </div>
    </div>
@endif

@push('scripts')
<script>
    (function () {
        // Chuyển trang kiểu Turbo chạy lại script này mỗi trang ⇒ chỉ gắn sự kiện MỘT lần.
        if (window.__htLogoutBound) return;
        window.__htLogoutBound = true;
        const actionUrl = new URL('{{ route('logout') }}', window.location.origin);
        const loginPath = new URL('{{ route('login') }}', window.location.origin).pathname;
        const logoutPath = actionUrl.pathname;

        function sameLogout(url) {
            try {
                return new URL(url, window.location.origin).pathname === logoutPath;
            } catch (e) {
                return false;
            }
        }

        function runLogout(form, event) {
            if (event) {
                event.preventDefault();
            }

            const token = form.querySelector('input[name="_token"]');

            fetch(actionUrl.href, {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': token ? token.value : ''
                },
                body: new FormData(form),
                redirect: 'follow'
            }).then(function (r) {
                if (r.status === 401 || r.status === 419) {
                    window.location.href = loginPath;
                    return;
                }
                window.location.href = r.redirected ? r.url : actionUrl.href;
            }).catch(function () {
                if (event) {
                    form.submit();
                }
            });
        }

        document.addEventListener('click', function (e) {
            const anchor = e.target.closest('a[href]');
            if (!anchor || !sameLogout(anchor.getAttribute('href'))) return;
            const form = anchor.closest('form');
            if (!form) return;
            runLogout(form, e);
        });

        document.addEventListener('submit', function (e) {
            const form = e.target;
            if (!form || !form.method) return;
            if (form.method.toLowerCase() !== 'post' || !sameLogout(form.action)) return;
            e.preventDefault();
            runLogout(form, null);
        });
    })();
</script>
@endpush
