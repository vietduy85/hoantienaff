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
            $navUser->hasRole(['Admin', 'Operator']) ? ['Tin tức khuyến mãi', 'admin.promotion-news.index', 'admin.promotion-news.*'] : null,
            $navUser->hasRole(['Admin', 'Operator']) ? ['Thông báo trang chủ', 'admin.announcements.index', 'admin.announcements.*'] : null,
            $navUser->hasRole(['Admin', 'Operator']) ? ['Kho Reels (comment link)', 'admin.social-reels.index', 'admin.social-reels.index'] : null,
            $navUser->hasRole(['Admin', 'Operator']) ? ['Hàng chờ Reels / Cấu hình Bot', 'admin.social-reels.queue', 'admin.social-reels.queue'] : null,
            $navUser->hasRole('Admin') ? ['Yêu cầu xóa dữ liệu', 'admin.data-deletion.index', 'admin.data-deletion.*'] : null,
        ])),
        'Tiền & người dùng' => array_values(array_filter([
            $navUser->can('withdrawals.view') ? ['Chuyển tiền rút (VietQR)', 'admin.payouts.index', 'admin.payouts.*'] : null,
            $navUser->can('withdrawals.view') ? ['Quản lý rút tiền', 'admin.withdraw-requests.index', 'admin.withdraw-requests.*'] : null,
            $navUser->can('withdrawals.view') ? ['Quản lý tài chính', 'admin.finance.index', 'admin.finance.*'] : null,
            $navUser->can('users.view') ? ['Quản lý người dùng', 'admin.users.index', 'admin.users.*'] : null,
            $navUser->can('users.view') ? ['Thống kê giới thiệu', 'admin.referrals.statistics', 'admin.referrals.*'] : null,
        ])),
        'Thẻ tín dụng' => $navUser->can('credit-cards.view') ? [
            ['Chính sách hoàn tiền', 'admin.credit-card-policies.index', 'admin.credit-card-policies.*'],
            ['Danh mục hệ thống', 'admin.credit-card.system-categories.index', 'admin.credit-card.system-categories.*'],
            ['Combo danh mục', 'admin.credit-card.system-combos.index', 'admin.credit-card.system-combos.*'],
            ['Mẫu điều kiện hoàn tiền đặc biệt', 'admin.credit-card.spend-qualifications.index', 'admin.credit-card.spend-qualifications.*'],
            ['Quản lý MCC', 'admin.credit-card.mcc.index', 'admin.credit-card.mcc.*'],
        ] : [],
    ]);
    $navIsAdmin = request()->routeIs('admin.*');
    // Giao diện 2 (xem App\Services\UiVersionService): header + thanh dưới + sheet "Thêm" của mobile.
    $navUiNew = app(\App\Services\UiVersionService::class)->isNew($navUser);
@endphp

<nav x-data="{ open: false, showMore: false, showSupport: false, showTravel: false }" class="bg-white border-b border-gray-100" style="padding-top: env(safe-area-inset-top, 0px);">
    <!-- Primary Navigation Menu -->
    <div class="max-w-[105rem] mx-auto px-4 sm:px-6 lg:px-8">
        <div class="flex justify-between h-14 sm:h-16">
            {{-- Mobile: thanh trên chỉ còn logo + chấm thông báo; menu chính nằm ở thanh dưới. --}}
            @if ($navUiNew)
                <a href="{{ route('dashboard') }}" class="sm:hidden flex items-center gap-2.5 min-w-0" aria-label="Hoàn Tiền AFF" data-testid="ui2-header">
                    <img src="/icon-192.png" width="40" height="40" alt="" aria-hidden="true" class="w-10 h-10 rounded-xl shrink-0">
                    <span class="min-w-0 leading-tight">
                        <span class="block font-extrabold text-lg text-[#079b5b] truncate">Hoàn Tiền AFF</span>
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

            {{-- Desktop: menu chính nằm ngang ở thanh trên:
                 Hoàn tiền → Đơn & Ví → Thẻ tín dụng → So sánh giá → Tin tức KM → Đặt vé → Hỗ trợ.
                 Mobile dùng thanh điều hướng dưới (xem cuối file). --}}
            <div class="hidden sm:flex flex-1 min-w-0 items-center gap-5 sm:gap-6 overflow-x-auto [scrollbar-width:none] [&::-webkit-scrollbar]:hidden"
                 x-init="$nextTick(() => { const el = $el.querySelector('[aria-current=\"page\"]'); if (el && el.scrollIntoView) el.scrollIntoView({ inline: 'nearest', block: 'nearest' }); })">

                <!-- Hoàn tiền (trang chủ) -->
                <a href="{{ route('dashboard') }}"
                   class="shrink-0 inline-flex items-center gap-1.5 font-semibold text-emerald-600 hover:text-emerald-700 active:text-emerald-800 transition-colors text-sm sm:text-base whitespace-nowrap"
                   aria-label="Hoàn tiền{{ $pendingWithdrawCount > 0 ? ' ('.$pendingWithdrawCount.' yêu cầu rút tiền đang chờ xử lý)' : '' }}{{ $shopeeFashionBadgeCount > 0 ? ' ('.$shopeeFashionBadgeCount.' đơn Shopee thời trang cần cào xu)' : '' }}">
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
                   @class([
                       'shrink-0 font-semibold text-emerald-600 hover:text-emerald-700 active:text-emerald-800 transition-colors text-sm sm:text-base whitespace-nowrap',
                       'text-emerald-700' => $navIsWallet,
                   ])
                   aria-label="Đơn và Ví">
                    Đơn &amp; Ví
                </a>

                <!-- Thẻ tín dụng -->
                <a href="{{ route('credit-cards.index') }}"
                   @if (request()->routeIs('credit-cards.*')) aria-current="page" @endif
                   @class([
                       'shrink-0 font-semibold text-emerald-600 hover:text-emerald-700 active:text-emerald-800 transition-colors text-sm sm:text-base whitespace-nowrap',
                       'text-emerald-700' => request()->routeIs('credit-cards.*'),
                   ])
                   aria-label="Thẻ tín dụng">
                    💳 Thẻ tín dụng
                </a>

                <!-- So sánh giá -->
                <a href="{{ route('price-comparison.index') }}"
                   class="shrink-0 font-semibold text-emerald-600 hover:text-emerald-700 active:text-emerald-800 transition-colors text-sm sm:text-base whitespace-nowrap"
                   aria-label="So sánh giá">
                    🔎 So sánh giá
                </a>

                <!-- Tin tức KM -->
                <a href="{{ route('promotion-news.index') }}"
                   class="shrink-0 font-semibold text-emerald-600 hover:text-emerald-700 active:text-emerald-800 transition-colors text-sm sm:text-base whitespace-nowrap"
                   aria-label="Tin tức KM">
                    📰 Tin tức KM
                </a>

                <!-- Đặt vé máy bay, khách sạn (Desktop: dropdown; Mobile: bottom-sheet bên dưới) -->
                <div class="relative shrink-0" @click.away="showTravel = false">
                    <button @click="showTravel = !showTravel"
                            class="font-semibold text-emerald-600 hover:text-emerald-700 active:text-emerald-800 transition-colors text-sm sm:text-base whitespace-nowrap inline-flex items-center gap-1"
                            aria-label="Đặt vé máy bay, khách sạn">
                        Đặt vé máy bay, khách sạn
                        <svg class="w-3 h-3" :class="{'rotate-180': showTravel}" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
                        </svg>
                    </button>

                    {{-- Dropdown chỉ cho >=sm (mobile dùng bottom-sheet, tránh bị cắt bởi overflow). --}}
                    <div class="hidden sm:block absolute left-0 mt-2 w-48 bg-white rounded-xl shadow-lg border border-gray-100 py-1 z-50">
                        <div x-show="showTravel"
                             x-transition:enter="transition ease-out duration-150"
                             x-transition:enter-start="opacity-0 scale-95"
                             x-transition:enter-end="opacity-100 scale-100"
                             x-transition:leave="transition ease-in duration-100"
                             x-transition:leave-start="opacity-100 scale-100"
                             x-transition:leave-end="opacity-0 scale-95">
                            @foreach($travelPlatforms as $platform)
                                <a href="{{ $platform['url'] }}"
                                   target="_blank" rel="noopener noreferrer"
                                   class="block px-4 py-2.5 text-sm text-gray-700 hover:bg-gray-50 transition-colors">
                                    {{ $platform['name'] }}
                                </a>
                            @endforeach
                        </div>
                    </div>
                </div>

                <!-- Hỗ trợ -->
                <button @click="showSupport = true"
                        class="shrink-0 font-semibold text-emerald-600 hover:text-emerald-700 active:text-emerald-800 transition-colors text-sm sm:text-base whitespace-nowrap"
                        aria-label="Hỗ trợ">
                    Hỗ trợ
                </button>
            </div>

            <!-- Quản trị (gom theo module) + menu cá nhân -->
            <div class="hidden sm:flex sm:items-center sm:ms-6 gap-1">
                @if ($navAdminGroups)
                    <x-dropdown align="right" width="w-[min(44rem,calc(100vw-2rem))]" contentClasses="p-4 bg-white">
                        <x-slot name="trigger">
                            <button data-testid="nav-admin-trigger" class="inline-flex items-center gap-1 px-3 py-2 text-sm leading-4 font-semibold rounded-md {{ $navIsAdmin ? 'text-emerald-700 bg-emerald-50' : 'text-gray-600 hover:text-gray-800' }} focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500 transition">
                                Quản trị
                                <svg class="fill-current h-4 w-4" viewBox="0 0 20 20" aria-hidden="true"><path fill-rule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clip-rule="evenodd" /></svg>
                            </button>
                        </x-slot>
                        <x-slot name="content">
                            <div class="grid gap-x-6 gap-y-4" style="grid-template-columns: repeat({{ count($navAdminGroups) }}, minmax(0, 1fr));" data-testid="nav-admin-menu">
                                @foreach ($navAdminGroups as $group => $items)
                                    <div class="min-w-0">
                                        <div class="px-2 pb-1.5 text-xs font-semibold text-gray-400">{{ $group }}</div>
                                        @foreach ($items as [$label, $route, $pattern])
                                            <a href="{{ route($route) }}" class="block rounded-md px-2 py-1.5 text-sm {{ request()->routeIs($pattern) ? 'bg-emerald-50 text-emerald-700 font-semibold' : 'text-gray-700 hover:bg-gray-100' }}">{{ $label }}</a>
                                        @endforeach
                                    </div>
                                @endforeach
                            </div>
                        </x-slot>
                    </x-dropdown>
                @endif

                <x-dropdown align="right" width="48">
                    <x-slot name="trigger">
                        <button class="inline-flex items-center px-3 py-2 border border-transparent text-sm leading-4 font-medium rounded-md text-gray-500 bg-white hover:text-gray-700 focus:outline-none transition ease-in-out duration-150">
                            <div>{{ Auth::user()->name }}</div>
                            <div class="ms-1">
                                <svg class="fill-current h-4 w-4" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20">
                                    <path fill-rule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clip-rule="evenodd" />
                                </svg>
                            </div>
                        </button>
                    </x-slot>

                    <x-slot name="content">
                        @foreach ($navAccountItems as [$label, $route])
                            <x-dropdown-link :href="route($route)">{{ $label }}</x-dropdown-link>
                        @endforeach
                        <form method="POST" action="{{ route('logout') }}" class="border-t border-gray-100 mt-1 pt-1">
                            @csrf
                            <x-dropdown-link :href="route('logout')" onclick="event.preventDefault(); this.closest('form').submit();">
                                {{ __('Đăng xuất') }}
                            </x-dropdown-link>
                        </form>
                    </x-slot>
                </x-dropdown>
            </div>

            <!-- Mobile: avatar mở "Thêm" -->
            <div class="flex items-center sm:hidden">
                @if ($navUiNew)
                    <a href="{{ route('dashboard') }}" class="relative inline-flex items-center justify-center w-11 h-11 text-gray-700" aria-label="Thông báo{{ $shopeeFashionBadgeCount > 0 ? ' ('.$shopeeFashionBadgeCount.' đơn cần xử lý)' : '' }}">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M14.857 17.082a23.848 23.848 0 005.454-1.31A8.967 8.967 0 0118 9.75V9A6 6 0 006 9v.75a8.967 8.967 0 01-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 01-5.714 0m5.714 0a3 3 0 11-5.714 0"/></svg>
                        @if ($shopeeFashionBadgeCount > 0 || $pendingWithdrawCount > 0)
                            <span class="absolute top-2 right-2.5 w-2.5 h-2.5 rounded-full bg-red-500 ring-2 ring-white"></span>
                        @endif
                    </a>
                    <button @click="showMore = true" class="inline-flex items-center justify-center w-11 h-11 rounded-full bg-[#079b5b] text-white focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500" aria-label="Tài khoản và chức năng khác">
                        <svg class="w-6 h-6" fill="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 12a4.5 4.5 0 100-9 4.5 4.5 0 000 9zm-8 8.25a8 8 0 0116 0 .75.75 0 01-.75.75H4.75a.75.75 0 01-.75-.75z"/></svg>
                    </button>
                @else
                <button @click="showMore = true" class="inline-flex items-center justify-center w-10 h-10 rounded-full bg-emerald-700 text-white font-bold text-lg focus:outline-none" aria-label="Thêm">
                    {{ $navUserInitial }}
                </button>
                @endif
            </div>
        </div>
    </div>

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
        <div class="pt-2 space-y-4">
            <div>
                <div class="px-1 pb-1">
                    <div class="font-medium text-base text-gray-800">{{ Auth::user()->name }}</div>
                    <div class="font-medium text-sm text-gray-500">{{ Auth::user()->email }}</div>
                </div>
                @foreach ($navAccountItems as [$label, $route, $pattern])
                    <x-responsive-nav-link :href="route($route)" :active="request()->routeIs($pattern)">{{ $label }}</x-responsive-nav-link>
                @endforeach
            </div>

            @foreach ($navAdminGroups as $group => $items)
                <div class="border-t border-gray-200 pt-3" data-testid="nav-admin-group">
                    <div class="px-1 pb-1 text-xs font-semibold text-gray-400">Quản trị · {{ $group }}</div>
                    @foreach ($items as [$label, $route, $pattern])
                        <x-responsive-nav-link :href="route($route)" :active="request()->routeIs($pattern)">{{ $label }}</x-responsive-nav-link>
                    @endforeach
                </div>
            @endforeach

            <form method="POST" action="{{ route('logout') }}" class="border-t border-gray-200 pt-2">
                @csrf
                <x-responsive-nav-link :href="route('logout')" onclick="event.preventDefault(); this.closest('form').submit();">
                    {{ __('Đăng xuất') }}
                </x-responsive-nav-link>
            </form>
        </div>
    </x-bottom-sheet>
    </div>

    {{-- Bottom Sheet: Hỗ trợ --}}
    <x-bottom-sheet show="showSupport" title="Hỗ trợ">
        {{-- Zalo cá nhân --}}
        <div class="bg-gray-50 rounded-2xl p-4 space-y-3">
            <div class="flex items-center gap-2">
                <span class="text-lg" aria-hidden="true">💬</span>
                <span class="font-semibold text-gray-800 text-sm">Zalo hỗ trợ</span>
            </div>
            <p class="text-sm text-gray-500 font-mono tracking-wide">090***990</p>
            <a href="https://zalo.me/0908505990"
               target="_blank" rel="noopener noreferrer"
               class="inline-flex items-center justify-center w-full h-11 bg-blue-500 hover:bg-blue-600 active:bg-blue-700 text-white font-semibold text-sm rounded-xl transition-colors shadow-sm focus:outline-none focus:ring-2 focus:ring-blue-300"
               aria-label="Mở Zalo hỗ trợ">
                Mở Zalo
            </a>
        </div>

        {{-- Nhóm Zalo --}}
        <div class="bg-gray-50 rounded-2xl p-4 space-y-3">
            <div class="flex items-center gap-2">
                <span class="text-lg" aria-hidden="true">👥</span>
                <span class="font-semibold text-gray-800 text-sm">Nhóm Săn Voucher, Deal Hot Shopee</span>
            </div>
            <div class="text-sm text-gray-500 leading-relaxed space-y-1">
                <p>Tham gia nhóm để nhận:</p>
                <ul class="list-disc list-inside space-y-0.5">
                    <li>Voucher Shopee mới nhất</li>
                    <li>Mã giảm giá</li>
                    <li>Deal Hot mỗi ngày</li>
                    <li>Thông báo cập nhật HoanTien.xyz</li>
                </ul>
            </div>
            <a href="https://zalo.me/g/zrlr2wd7pxkeqnjjfyus"
               target="_blank" rel="noopener noreferrer"
               class="inline-flex items-center justify-center w-full h-11 bg-blue-500 hover:bg-blue-600 active:bg-blue-700 text-white font-semibold text-sm rounded-xl transition-colors shadow-sm focus:outline-none focus:ring-2 focus:ring-blue-300"
               aria-label="Tham gia nhóm Zalo">
                Tham gia nhóm
            </a>
        </div>

        {{-- Email --}}
        <div class="bg-gray-50 rounded-2xl p-4 space-y-3">
            <div class="flex items-center gap-2">
                <span class="text-lg" aria-hidden="true">📧</span>
                <span class="font-semibold text-gray-800 text-sm">Email</span>
            </div>
            <p class="text-sm text-gray-500 select-all">tintuctonghop101@gmail.com</p>
            <a href="mailto:tintuctonghop101@gmail.com"
               class="inline-flex items-center justify-center w-full h-11 bg-blue-500 hover:bg-blue-600 active:bg-blue-700 text-white font-semibold text-sm rounded-xl transition-colors shadow-sm focus:outline-none focus:ring-2 focus:ring-blue-300"
               aria-label="Gửi Email">
                Gửi Email
            </a>
        </div>

        {{-- Thông điệp --}}
        <div class="bg-amber-50 border border-amber-200 rounded-2xl p-4">
            <p class="text-xs sm:text-sm text-amber-800 leading-relaxed">
                🎁 Mua Shopee qua HoanTien.xyz để được hoàn lại từ 50%–70% hoa hồng Affiliate (tùy từng sản phẩm và chính sách áp dụng). Nếu đã mua sắm, đừng bỏ lỡ khoản tiền hoàn dành cho bạn!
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
            count: 0, show: false, offline: false, offlineAgo: null, latest: 0,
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
         x-init="check(); setInterval(() => check(), 30000); document.addEventListener('visibilitychange', () => check())"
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
