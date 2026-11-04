<x-app-layout>
    <x-slot name="header">
        <div class="flex items-center gap-3">
            <a href="{{ route('orders.index', request()->only(['search', 'status', 'platform'])) }}" class="shrink-0" aria-label="Quay lại danh sách">
                <svg class="w-6 h-6 text-gray-600" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 19.5L8.25 12l7.5-7.5"/>
                </svg>
            </a>
            <div class="min-w-0 flex-1">
                <h2 class="font-bold text-lg text-gray-800 truncate">Chi tiết đơn</h2>
            </div>
            <x-orders.status-pill :status="$summary->display_status" />
        </div>
    </x-slot>

    @php
        $status = $summary->affiliate_status;
        $isCancelled = $status === 'Đã hủy';
        $isDone = in_array($status, ['Hoàn thành', 'Đã thanh toán'], true);
        $isCredited = $summary->credited > 0;
        $orderedAt = $summary->ordered_at ? \Carbon\Carbon::parse($summary->ordered_at) : null;
        $platformName = $summary->platform ?: 'Sàn';

        if ($isCancelled && $summary->display_status === \App\Models\AffiliateOrderItem::STATUS_COMMISSION_INVALID) {
            [$heroLabel, $heroClass, $heroNote] = ['Tiền hoàn', 'text-gray-400 line-through', $platformName.' không tính hoa hồng cho đơn này (đơn vẫn giao bình thường) nên không có tiền hoàn.'];
        } elseif ($isCancelled) {
            [$heroLabel, $heroClass, $heroNote] = ['Tiền hoàn', 'text-gray-400 line-through', 'Đơn đã huỷ nên không có tiền hoàn.'];
        } elseif ($isDone && $isCredited) {
            [$heroLabel, $heroClass, $heroNote] = ['Tiền hoàn', 'text-emerald-600', 'Đã cộng '.number_format($summary->credited, 0, ',', '.').'đ vào ví của bạn.'];
        } elseif ($isDone) {
            [$heroLabel, $heroClass, $heroNote] = ['Tiền hoàn', 'text-emerald-600', $platformName.' đã xác nhận đơn, tiền đang chờ cộng vào ví.'];
        } else {
            [$heroLabel, $heroClass, $heroNote] = ['Tiền hoàn dự kiến', 'text-amber-500', 'Tiền được cộng vào ví khi '.$platformName.' xác nhận đơn hoàn thành.'];
        }

        // Tiến trình: 0 = Đặt hàng, 1 = Chờ duyệt, 2 = Hoàn thành, 3 = Vào ví. $current là bước đang diễn ra.
        $current = $isDone ? ($isCredited ? 4 : 3) : 1;
        $steps = [
            ['Đặt hàng', $orderedAt?->format('d/m')],
            ['Chờ duyệt', $platformName],
            ['Hoàn thành', null],
            ['Vào ví', null],
        ];

        $rateColors = [
            50 => 'bg-amber-100 text-amber-800',
            60 => 'bg-sky-100 text-sky-800',
            70 => 'bg-emerald-100 text-emerald-800',
        ];
    @endphp

    <div class="min-h-screen bg-gradient-to-b from-emerald-50 to-white"
         x-data="{ copied: false, copy(text) { const done = () => { this.copied = true; setTimeout(() => this.copied = false, 1500); }; navigator.clipboard ? navigator.clipboard.writeText(text).then(done).catch(done) : done(); } }">
        <div class="max-w-lg lg:max-w-7xl mx-auto px-4 lg:px-8 py-4 lg:py-6 space-y-3 lg:space-y-0 lg:grid lg:grid-cols-[minmax(0,380px)_minmax(0,1fr)] lg:gap-6 lg:items-start">

            {{-- Cột trái: tiền hoàn + tiến trình + thông tin đơn --}}
            <div class="space-y-3 lg:sticky lg:top-6">
                <div class="bg-white rounded-xl shadow-sm border border-gray-100" data-testid="order-show-hero">
                    <div class="px-4 pt-5 pb-4 text-center space-y-1">
                        <div class="text-sm text-gray-500">{{ $heroLabel }}</div>
                        <div class="text-[2rem] leading-tight font-extrabold tracking-tight tabular-nums {{ $heroClass }}">
                            +{{ number_format($summary->total_cashback, 0, ',', '.') }}đ
                        </div>
                        <div class="text-xs text-gray-500">{{ $heroNote }}</div>
                    </div>

                    @if ($isCancelled)
                        <div class="mx-4 mb-4 rounded-xl bg-red-50 border border-red-100 px-3 py-2.5 text-xs text-red-600 text-center">
                            {{ $platformName }} đã huỷ hoặc hoàn đơn này.
                        </div>
                    @else
                        <ol class="grid grid-cols-4 px-3 pb-4" data-testid="order-progress">
                            @foreach ($steps as $i => [$stepLabel, $stepSub])
                                @php
                                    $done = $i < $current;
                                    $now = $i === $current;
                                @endphp
                                <li class="relative flex flex-col items-center gap-1.5 text-center">
                                    @if ($i > 0)
                                        <span class="absolute top-[10px] right-1/2 w-full h-0.5 {{ $i <= $current ? 'bg-emerald-500' : 'bg-gray-200' }}" aria-hidden="true"></span>
                                    @endif
                                    <span class="relative z-10 w-[22px] h-[22px] rounded-full grid place-items-center border-2
                                        {{ $done ? 'bg-emerald-500 border-emerald-500 text-white' : ($now ? 'bg-white border-amber-400' : 'bg-white border-gray-200') }}">
                                        @if ($done)
                                            <svg class="w-3 h-3" fill="none" stroke="currentColor" stroke-width="3.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 12l5 5 9-10"/></svg>
                                        @elseif ($now)
                                            <span class="w-2 h-2 rounded-full bg-amber-400"></span>
                                        @endif
                                    </span>
                                    <span class="text-[11px] font-semibold leading-tight {{ $done ? 'text-gray-800' : ($now ? 'text-amber-600' : 'text-gray-400') }}">{{ $stepLabel }}</span>
                                    <span class="text-[10px] text-gray-400 leading-none min-h-[10px]">{{ $stepSub }}</span>
                                </li>
                            @endforeach
                        </ol>
                    @endif
                </div>

                <dl class="bg-white rounded-xl shadow-sm border border-gray-100 px-4 divide-y divide-gray-50 text-sm">
                    <div class="flex items-center justify-between gap-3 py-2.5">
                        <dt class="text-gray-500">Mã đơn</dt>
                        <dd class="flex items-center gap-2 min-w-0">
                            <span class="font-mono text-[13px] text-gray-800 truncate">{{ $summary->order_id }}</span>
                            <button type="button" @click="copy('{{ $summary->order_id }}')"
                                    class="shrink-0 text-xs font-semibold text-emerald-600 hover:underline"
                                    x-text="copied ? 'Đã chép' : 'Chép'">Chép</button>
                        </dd>
                    </div>
                    <div class="flex items-center justify-between gap-3 py-2.5">
                        <dt class="text-gray-500">Sàn</dt>
                        <dd class="flex items-center gap-2 font-semibold text-gray-800">
                            <x-orders.platform-badge :platform="$summary->platform" size="sm" class="!w-5 !h-5 !text-[10px] !rounded-md" />
                            {{ $summary->platform }}
                        </dd>
                    </div>
                    @if (filled($summary->shop_name))
                        <div class="flex items-center justify-between gap-3 py-2.5">
                            <dt class="text-gray-500">Shop</dt>
                            <dd class="font-semibold text-gray-800 text-right truncate">{{ $summary->shop_name }}</dd>
                        </div>
                    @endif
                    <div class="flex items-center justify-between gap-3 py-2.5" data-testid="order-show-ordered-at">
                        <dt class="text-gray-500">Ngày đặt</dt>
                        <dd class="font-semibold text-gray-800 tabular-nums">{{ $orderedAt ? $orderedAt->format('d/m/Y H:i') : '—' }}</dd>
                    </div>
                    <div class="flex items-center justify-between gap-3 py-2.5">
                        <dt class="text-gray-500">Giá trị đơn</dt>
                        <dd class="font-semibold text-gray-800 tabular-nums">{{ number_format($summary->order_amount, 0, ',', '.') }}đ</dd>
                    </div>
                    @if ($summary->last_sync_at)
                        <div class="flex items-center justify-between gap-3 py-2.5">
                            <dt class="text-gray-500">Cập nhật lần cuối</dt>
                            <dd class="text-gray-600 tabular-nums">{{ \Carbon\Carbon::parse($summary->last_sync_at)->format('d/m/Y H:i') }}</dd>
                        </div>
                    @endif
                </dl>
            </div>

            {{-- Cột phải: sản phẩm --}}
            <div class="space-y-3">
                <h3 class="px-1 text-sm font-semibold text-gray-700">Sản phẩm ({{ $summary->item_count }})</h3>

                @foreach ($items as $item)
                    @php
                        $paidAmount = (float) $item->order_amount > 0 ? (float) $item->order_amount : (float) $item->item_price * (int) $item->quantity;
                        $commission = (int) floor($item->total_product_commission * 0.90);
                        $rate = (int) $item->cashback_rate;
                        $itemCancelled = $item->affiliate_status === 'Đã hủy';
                        $itemDone = in_array($item->affiliate_status, ['Hoàn thành', 'Đã thanh toán'], true);
                    @endphp
                    <div class="bg-white rounded-xl shadow-sm border border-gray-100 p-4 space-y-3" data-testid="order-item">
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <p class="text-sm font-semibold text-gray-800 leading-snug line-clamp-2">{{ $item->item_name ?? '—' }}</p>
                                <p class="text-xs text-gray-500 mt-0.5">Số lượng <span class="font-semibold text-gray-700">{{ (int) $item->quantity }}</span></p>
                            </div>
                            @if ($item->displayStatus() !== $summary->display_status)
                                <x-orders.status-pill :status="$item->displayStatus()" />
                            @endif
                        </div>

                        <div class="rounded-xl bg-gray-50 px-3.5 py-3 space-y-2 text-sm lg:grid lg:grid-cols-3 lg:gap-4 lg:space-y-0">
                            <div class="flex items-center justify-between lg:block">
                                <span class="text-gray-500 lg:block lg:text-xs">Giá trị thanh toán</span>
                                <span class="font-semibold text-gray-800 tabular-nums lg:text-base" data-testid="order-item-paid-amount">{{ number_format($paidAmount, 0, ',', '.') }}đ</span>
                            </div>
                            <div class="flex items-center justify-between lg:block">
                                <span class="text-gray-500 lg:block lg:text-xs">Hoa hồng sau phí</span>
                                <span class="font-semibold text-gray-800 tabular-nums lg:text-base">{{ number_format($commission, 0, ',', '.') }}đ</span>
                            </div>
                            <div class="flex items-center justify-between border-t border-dashed border-gray-200 pt-2 lg:block lg:border-t-0 lg:pt-0 lg:border-l lg:pl-4">
                                <span class="font-semibold text-gray-700 lg:block lg:text-xs lg:font-normal lg:text-gray-500">
                                    Bạn nhận
                                    @if ($rate > 0)
                                        <span class="ml-1 rounded-md px-1.5 py-0.5 text-[11px] font-bold {{ $rateColors[$rate] ?? 'bg-gray-100 text-gray-700' }}">{{ $rate }}%</span>
                                    @endif
                                </span>
                                <span class="font-extrabold tabular-nums lg:text-lg {{ $itemCancelled ? 'text-gray-400 line-through' : ($itemDone ? 'text-emerald-600' : 'text-amber-500') }}">
                                    +{{ number_format($item->cashback_amount, 0, ',', '.') }}đ
                                </span>
                            </div>
                        </div>
                    </div>
                @endforeach

                <div class="pt-1 text-center lg:text-left">
                    <a href="{{ route('orders.index', request()->only(['search', 'status', 'platform'])) }}" class="text-sm font-semibold text-emerald-600 hover:underline">
                        ← Quay lại danh sách đơn
                    </a>
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
