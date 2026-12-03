{{--
    Best Seller (chỉ Admin) — App\Http\Controllers\Admin\BestSellerController.
    Mỗi ngành 1 khối, top N sản phẩm. PC: 2 khối/hàng; mobile: 1 cột, thanh chọn ngành cuộn ngang.
--}}
<x-app-layout>
    <x-slot name="header">
        <h2 class="font-bold text-2xl text-gray-800 leading-tight tracking-tight">Best Seller</h2>
    </x-slot>

    @php
        $money = fn ($v) => number_format((float) $v, 0, ',', '.').' đ';
    @endphp

    <div class="py-6 px-4 max-w-7xl mx-auto space-y-4 pb-40" data-testid="best-sellers">
        {{-- Bộ lọc --}}
        <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-3 space-y-3">
            <form method="GET" action="{{ route('admin.best-sellers.index') }}" class="flex gap-2">
                <input type="hidden" name="range" value="{{ $range }}">
                @if ($mode !== 'category')
                    <input type="hidden" name="view" value="{{ $mode }}">
                @endif
                <input type="search" name="q" value="{{ $q }}" maxlength="100" placeholder="Tìm tên sản phẩm hoặc ngành…" aria-label="Tìm sản phẩm"
                       class="flex-1 min-w-0 h-11 px-3 rounded-xl border border-gray-300 text-sm focus:border-emerald-600 focus:ring-emerald-600">
                <button type="submit" class="shrink-0 h-11 px-4 bg-emerald-700 hover:bg-emerald-800 text-white text-sm font-semibold rounded-xl">Tìm</button>
            </form>
            <div class="flex gap-2 overflow-x-auto -mx-1 px-1" role="group" aria-label="Khoảng thời gian">
                @foreach ($ranges as $key => $label)
                    <a href="{{ route('admin.best-sellers.index', array_filter(['range' => $key, 'q' => $q, 'view' => $mode === 'category' ? null : $mode])) }}"
                       @if ($range === (string) $key) aria-current="true" @endif
                       class="shrink-0 h-11 px-4 inline-flex items-center rounded-full text-sm font-semibold whitespace-nowrap border {{ $range === (string) $key ? 'bg-emerald-700 border-emerald-700 text-white' : 'bg-white border-gray-200 text-gray-700 hover:bg-gray-50' }}">
                        {{ $label }}
                    </a>
                @endforeach
            </div>
            <p class="text-xs text-gray-500">
                Top {{ $perCategory }} sản phẩm khách của hoàn tiền mua nhiều nhất mỗi ngành, theo ngày đặt đơn; không tính đơn huỷ/hoàn.
                Lượt mua = số đơn; giá TB/đơn = tiền hàng của sản phẩm ÷ số đơn.
                @if ($q !== '')
                    Đang lọc: <b class="text-gray-700">“{{ $q }}”</b> · <a href="{{ route('admin.best-sellers.index', array_filter(['range' => $range, 'view' => $mode === 'category' ? null : $mode])) }}" class="font-semibold text-emerald-700 hover:underline">Bỏ lọc</a>
                @endif
            </p>
        </div>

        {{-- Cách xem: theo ngành / top chung mọi ngành --}}
        <div class="flex gap-1 p-1 bg-gray-100 rounded-xl overflow-x-auto" role="tablist" aria-label="Cách xem">
            @foreach ($views as $key => $label)
                <a href="{{ route('admin.best-sellers.index', array_filter(['range' => $range, 'q' => $q, 'view' => $key === 'category' ? null : $key])) }}"
                   role="tab" aria-selected="{{ $mode === $key ? 'true' : 'false' }}" data-testid="best-seller-view-{{ $key }}"
                   class="flex-1 shrink-0 h-11 px-3 inline-flex items-center justify-center rounded-lg text-sm font-semibold whitespace-nowrap {{ $mode === $key ? 'bg-white text-emerald-800 shadow-sm' : 'text-gray-600 hover:text-gray-900' }}">
                    {{ $label }}
                </a>
            @endforeach
        </div>

        @if ($mode !== 'category')
            @if ($top->isEmpty())
                <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-6 text-center text-sm text-gray-500" data-testid="best-sellers-empty">
                    Không có sản phẩm nào{{ $q !== '' ? ' khớp “'.$q.'”' : '' }} trong khoảng thời gian này.
                </div>
            @else
                <section class="bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden" data-testid="best-seller-top">
                    <div class="px-4 py-3 border-b border-gray-100 bg-gray-50">
                        <h3 class="text-sm font-bold text-gray-800">{{ $views[$mode] }} — {{ $topAll }} sản phẩm, tất cả các ngành</h3>
                        <p class="text-xs text-gray-500 mt-0.5">
                            {{ $mode === 'orders' ? 'Xếp theo số lượt mua; bằng nhau thì xét số người mua.' : 'Xếp theo số người mua khác nhau; bằng nhau thì xét số lượt mua.' }}
                        </p>
                    </div>
                    <ol class="divide-y divide-gray-100 lg:grid lg:grid-cols-2 lg:divide-y-0 lg:[&>li]:border-b lg:[&>li]:border-gray-100 lg:[&>li:nth-child(odd)]:border-r">
                        @foreach ($top as $rank => $p)
                            @include('admin.best-sellers._item', ['showCategory' => true])
                        @endforeach
                    </ol>
                </section>
            @endif
        @elseif ($categories->isEmpty())
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-6 text-center text-sm text-gray-500" data-testid="best-sellers-empty">
                Không có sản phẩm nào{{ $q !== '' ? ' khớp “'.$q.'”' : '' }} trong khoảng thời gian này.
            </div>
        @else
            {{-- Nhảy nhanh tới ngành --}}
            <nav class="flex gap-2 overflow-x-auto -mx-1 px-1" aria-label="Chọn ngành">
                @foreach ($categories as $i => $cat)
                    <a href="#nganh-{{ $i }}" class="shrink-0 h-11 px-3 inline-flex items-center gap-1.5 rounded-full bg-white border border-gray-200 text-sm text-gray-700 whitespace-nowrap hover:border-emerald-300">
                        {{ $cat['name'] }} <span class="text-xs text-gray-500">{{ number_format($cat['orders'], 0, ',', '.') }}</span>
                    </a>
                @endforeach
            </nav>

            <div class="grid lg:grid-cols-2 gap-4 items-start">
                @foreach ($categories as $i => $cat)
                    <section id="nganh-{{ $i }}" class="scroll-mt-24 bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden" data-testid="best-seller-category">
                        <div class="px-4 py-3 border-b border-gray-100 bg-gray-50 flex items-baseline justify-between gap-2">
                            <h3 class="text-sm font-bold text-gray-800 min-w-0">{{ $cat['name'] }}</h3>
                            <span class="shrink-0 text-xs text-gray-500 whitespace-nowrap">{{ number_format($cat['orders'], 0, ',', '.') }} lượt mua</span>
                        </div>
                        <ol class="divide-y divide-gray-100">
                            @foreach ($cat['products'] as $rank => $p)
                                @include('admin.best-sellers._item', ['showCategory' => false])
                            @endforeach
                        </ol>
                    </section>
                @endforeach
            </div>
        @endif
    </div>
</x-app-layout>
