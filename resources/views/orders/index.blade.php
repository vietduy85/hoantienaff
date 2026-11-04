<x-app-layout>
    <x-slot name="header">
        <div class="flex items-center gap-3">
            <a href="{{ route('dashboard') }}" class="shrink-0">
                <svg class="w-6 h-6 text-gray-600" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 19.5L8.25 12l7.5-7.5"/>
                </svg>
            </a>
            <h2 class="font-bold text-2xl text-gray-800 leading-tight tracking-tight">
                {{ __('Tra cứu đơn hàng') }}
            </h2>
        </div>
    </x-slot>

    @php
        // Nhóm đơn của trang hiện tại theo ngày đặt.
        $orderGroups = $orders->getCollection()->groupBy(function ($order) {
            if (! $order->ordered_at) {
                return 'Chưa rõ ngày đặt';
            }
            $d = \Carbon\Carbon::parse($order->ordered_at);

            return $d->isToday() ? 'Hôm nay · '.$d->format('d/m') : ($d->isYesterday() ? 'Hôm qua · '.$d->format('d/m') : $d->format('d/m/Y'));
        });
        $chipBase = 'shrink-0 h-8 px-3.5 rounded-full text-[13px] font-semibold inline-flex items-center gap-1.5 whitespace-nowrap transition-colors border';
        $chipOn = 'bg-emerald-500 border-emerald-500 text-white shadow-sm';
        $chipOff = 'bg-white border-gray-200 text-gray-600 hover:border-emerald-300';
        $platformDots = ['Shopee' => 'bg-[#ee4d2d]', 'ShopeeFood' => 'bg-[#f05d23]', 'Lazada' => 'bg-[#0f146d]', 'TikTok' => 'bg-gray-900'];
        $copyIcon = '<svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><rect x="9" y="9" width="12" height="12" rx="2"/><path d="M5 15H4a1 1 0 01-1-1V4a1 1 0 011-1h10a1 1 0 011 1v1"/></svg>';
    @endphp

    <div class="min-h-screen bg-gradient-to-b from-emerald-50 to-white"
         x-data="{
            show: false, message: '',
            copy(text) {
                const done = () => { this.show = true; this.message = '✓ Đã sao chép mã đơn'; setTimeout(() => this.show = false, 2000); };
                navigator.clipboard ? navigator.clipboard.writeText(text).then(done).catch(done) : done();
            }
         }">
        <div class="max-w-lg lg:max-w-7xl mx-auto px-4 lg:px-8 py-4 lg:py-6 space-y-3 lg:space-y-4">
            <x-wallet-tabs />

            {{-- Tổng kết tháng --}}
            <div class="bg-white rounded-xl shadow-sm border border-gray-100 grid grid-cols-3 divide-x divide-gray-100 py-3 lg:py-4" data-testid="orders-month-summary">
                <div class="px-2 text-center lg:text-left lg:px-6">
                    <div class="text-base lg:text-2xl font-extrabold text-gray-800 tabular-nums">{{ $monthSummary->orders }}</div>
                    <div class="text-[11px] lg:text-xs text-gray-500">Đơn {{ mb_strtolower($monthSummary->label) }}</div>
                </div>
                <div class="px-2 text-center lg:text-left lg:px-6">
                    <div class="text-base lg:text-2xl font-extrabold text-amber-500 tabular-nums">{{ number_format(floor($monthSummary->pending), 0, ',', '.') }}đ</div>
                    <div class="text-[11px] lg:text-xs text-gray-500">Đang chờ hoàn</div>
                </div>
                <div class="px-2 text-center lg:text-left lg:px-6">
                    <div class="text-base lg:text-2xl font-extrabold text-emerald-600 tabular-nums">{{ number_format(floor($monthSummary->done), 0, ',', '.') }}đ</div>
                    <div class="text-[11px] lg:text-xs text-gray-500">Đã xác nhận</div>
                </div>
            </div>

            {{-- Tìm kiếm + lọc --}}
            <form method="GET" action="{{ route('orders.index') }}" class="space-y-2.5 lg:space-y-0 lg:flex lg:items-center lg:gap-4">
                @if ($platform)<input type="hidden" name="platform" value="{{ $platform }}">@endif
                @if ($status)<input type="hidden" name="status" value="{{ $status }}">@endif
                <div class="relative lg:w-80 lg:shrink-0">
                    <svg class="absolute left-3.5 top-1/2 -translate-y-1/2 w-5 h-5 text-gray-400 pointer-events-none" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-5.197-5.197m0 0A7.5 7.5 0 105.196 5.196a7.5 7.5 0 0010.607 10.607z"/>
                    </svg>
                    <input type="search" name="search" value="{{ $search }}" id="orders-search"
                           placeholder="Tìm mã đơn, shop hoặc sản phẩm..."
                           class="w-full h-11 pl-11 pr-4 rounded-xl border border-gray-200 bg-white text-sm focus:border-emerald-400 focus:ring-2 focus:ring-emerald-100 transition-shadow shadow-sm">
                </div>

                <div class="space-y-2 lg:space-y-0 lg:flex lg:items-center lg:gap-2 lg:flex-wrap min-w-0">
                    <div class="flex gap-1.5 overflow-x-auto [scrollbar-width:none] [&::-webkit-scrollbar]:hidden">
                        <a href="{{ route('orders.index', array_filter(['search' => $search])) }}"
                           class="{{ $chipBase }} {{ ! $status && ! $platform ? $chipOn : $chipOff }}">Tất cả</a>
                        @foreach ($platforms as $p)
                            <a href="{{ route('orders.index', array_filter(['search' => $search, 'status' => $status, 'platform' => $p == $platform ? null : $p])) }}"
                               class="{{ $chipBase }} {{ $p == $platform ? $chipOn : $chipOff }}">
                                <span class="w-2 h-2 rounded-sm {{ $p == $platform ? 'bg-white' : ($platformDots[$p] ?? 'bg-gray-400') }}" aria-hidden="true"></span>{{ $p }}
                            </a>
                        @endforeach
                    </div>
                    <span class="hidden lg:block w-px h-6 bg-gray-200" aria-hidden="true"></span>
                    <div class="flex gap-1.5 overflow-x-auto [scrollbar-width:none] [&::-webkit-scrollbar]:hidden">
                        @foreach ($statuses as $s)
                            <a href="{{ route('orders.index', array_filter(['search' => $search, 'platform' => $platform, 'status' => $s == $status ? null : $s])) }}"
                               class="{{ $chipBase }} {{ $s == $status ? $chipOn : $chipOff }}">{{ $s }}</a>
                        @endforeach
                    </div>
                </div>
            </form>

            {{-- Toast --}}
            <div x-cloak x-show="show" x-transition.duration.200ms @click="show = false"
                 class="fixed left-1/2 -translate-x-1/2 z-50 bg-gray-800 text-white text-sm font-medium px-4 py-2.5 rounded-xl shadow-lg cursor-pointer"
                 style="top: calc(1rem + env(safe-area-inset-top, 0px));">
                <span x-text="message"></span>
            </div>

            {{-- Danh sách đơn --}}
            @if ($orders->isEmpty())
                <div class="bg-white rounded-xl border border-dashed border-gray-200 p-8 text-center space-y-2">
                    <p class="text-sm text-gray-400">Chưa có đơn hàng nào</p>
                    @if ($search || $status || $platform)
                        <a href="{{ route('orders.index') }}" class="text-sm font-semibold text-emerald-600 hover:underline">Xóa bộ lọc</a>
                    @endif
                </div>
            @else
                <div class="bg-white rounded-xl shadow-sm border border-gray-100 overflow-hidden">
                    {{-- Tiêu đề cột (chỉ PC) --}}
                    <div class="hidden lg:grid grid-cols-[minmax(0,1fr)_140px_130px_120px_130px_16px] gap-4 px-5 py-2.5 bg-gray-50/70 border-b border-gray-100 text-[11px] font-semibold uppercase tracking-wide text-gray-400">
                        <span>Đơn hàng</span>
                        <span>Ngày đặt</span>
                        <span class="text-right">Giá trị</span>
                        <span class="text-right">Tiền hoàn</span>
                        <span>Trạng thái</span>
                        <span></span>
                    </div>

                    @foreach ($orderGroups as $day => $group)
                        <div class="px-4 lg:px-5 pt-3 pb-1.5 text-xs font-semibold text-gray-400 {{ ! $loop->first ? 'border-t border-gray-100' : '' }}">{{ $day }}</div>
                        <div class="divide-y divide-gray-50">
                            @foreach ($group as $order)
                                @php
                                    $orderedAt = $order->ordered_at ? \Carbon\Carbon::parse($order->ordered_at) : null;
                                    $isCancelled = $order->affiliate_status === 'Đã hủy';
                                    $isDone = in_array($order->affiliate_status, ['Hoàn thành', 'Đã thanh toán'], true);
                                    $cbClass = $isCancelled ? 'text-gray-400 line-through' : ($isDone ? 'text-emerald-600' : 'text-amber-600');
                                    $title = $order->item_name ?: ($order->shop_name ?: 'Đơn '.$order->platform);
                                @endphp
                                @php
                                    $cashbackText = (float) $order->total_cashback > 0 ? '+'.number_format($order->total_cashback, 0, ',', '.').'đ' : '—';
                                    $copyBtn = '<button type="button" @click="copy(\''.e($order->order_id).'\')" class="relative z-10 p-1 -m-1 rounded-md hover:bg-gray-100 hover:text-gray-600 transition-colors" title="Sao chép mã đơn" aria-label="Sao chép mã đơn">'.$copyIcon.'</button>';
                                @endphp
                                <div class="relative px-4 lg:px-5 py-4 lg:py-3.5 hover:bg-emerald-50/40 transition-colors" data-testid="order-row">
                                    <a href="{{ route('orders.show', $order->order_id) }}" data-testid="order-detail-link"
                                       class="absolute inset-0 z-0 focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-emerald-400"
                                       aria-label="Xem chi tiết đơn {{ $order->order_id }}"></a>

                                    {{-- Mobile: tên sản phẩm một dòng riêng; bên dưới chia 2 cột (ngày + giá trị | tiền hoàn + trạng thái + mã đơn) --}}
                                    <div class="lg:hidden flex gap-3">
                                        <x-orders.platform-badge :platform="$order->platform" />
                                        <div class="min-w-0 flex-1 space-y-2.5">
                                            <div class="text-[15px] font-semibold text-gray-800 leading-snug line-clamp-2">{{ $title }}</div>
                                            <div class="flex items-start justify-between gap-3">
                                                <div class="min-w-0 space-y-1 text-[13px] text-gray-500 tabular-nums">
                                                    <div class="flex items-center gap-1.5 whitespace-nowrap" data-testid="order-ordered-at" title="Ngày đặt">
                                                        <svg class="w-3.5 h-3.5 shrink-0 text-gray-400" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path stroke-linecap="round" d="M3 10h18M8 3v4m8-4v4"/></svg>
                                                        <span class="font-semibold text-gray-700">{{ $orderedAt ? $orderedAt->format('d/m/Y') : '—' }}</span>
                                                        <span>{{ $orderedAt ? $orderedAt->format('H:i') : '' }}</span>
                                                    </div>
                                                    <div class="whitespace-nowrap text-gray-700">{{ number_format($order->order_amount, 0, ',', '.') }}đ</div>
                                                    <div class="whitespace-nowrap">{{ $order->item_count }} sản phẩm</div>
                                                </div>
                                                <div class="shrink-0 flex flex-col items-end gap-1.5">
                                                    <div class="text-base font-extrabold tabular-nums whitespace-nowrap leading-none {{ $cbClass }}">{{ $cashbackText }}</div>
                                                    <x-orders.status-pill :status="$order->display_status" />
                                                    <div class="inline-flex items-center gap-1.5 text-[11px] text-gray-400">
                                                        <span class="font-mono">{{ $order->order_id }}</span>{!! $copyBtn !!}
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>

                                    {{-- PC: dạng bảng --}}
                                    <div class="hidden lg:grid grid-cols-[minmax(0,1fr)_140px_130px_120px_130px_16px] gap-4 items-center">
                                        <div class="flex items-center gap-3 min-w-0">
                                            <x-orders.platform-badge :platform="$order->platform" />
                                            <div class="min-w-0 space-y-0.5">
                                                <div class="text-sm font-semibold text-gray-800 leading-snug line-clamp-2">{{ $title }}</div>
                                                <div class="inline-flex items-center gap-1.5 text-xs text-gray-400">
                                                    <span class="font-mono">{{ $order->order_id }}</span>{!! $copyBtn !!}
                                                </div>
                                            </div>
                                        </div>
                                        <div class="text-sm text-gray-700 tabular-nums">
                                            <span class="font-semibold">{{ $orderedAt ? $orderedAt->format('d/m/Y') : '—' }}</span>
                                            <span class="text-gray-400">{{ $orderedAt ? $orderedAt->format('H:i') : '' }}</span>
                                        </div>
                                        <div class="text-right text-sm text-gray-700 tabular-nums">
                                            {{ number_format($order->order_amount, 0, ',', '.') }}đ
                                            <div class="text-xs text-gray-400">{{ $order->item_count }} sản phẩm</div>
                                        </div>
                                        <div class="text-right text-[15px] font-extrabold tabular-nums whitespace-nowrap {{ $cbClass }}">{{ $cashbackText }}</div>
                                        <div><x-orders.status-pill :status="$order->display_status" /></div>
                                        <svg class="w-4 h-4 text-gray-300" fill="none" stroke="currentColor" stroke-width="2.4" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 6l6 6-6 6"/></svg>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endforeach
                </div>
            @endif

            @if ($orders->hasPages())
                <div class="pt-2">
                    {{ $orders->appends(request()->query())->links() }}
                </div>
            @endif
        </div>
    </div>
</x-app-layout>
