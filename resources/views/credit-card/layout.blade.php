{{--
    Layout riêng cho Module Thẻ tín dụng (/thetindung/*).

    Kế thừa layout chính (layouts.app → layouts.navigation). Bố cục, màu (biến CSS)
    và mốc 900px theo bản thiết kế "Tổng quan thẻ tín dụng" — xem
    `resources/css/credit-card-ui.css`, mọi style của module nằm dưới `.cc-ui`.

    PC (≥ 900px): sidebar trái dính khi cuộn (nút "Nhập giao dịch" + menu module),
    nội dung bên phải.
    Mobile: KHÔNG có menu module — Tổng quan có hero + lối tắt, trang con có thanh tiêu đề
    với nút về Tổng quan. Nhóm Cài đặt (nhiều mục con) có hàng lối tắt riêng
    (`x-credit-card.settings-quick`).

    Props (title / subtitle / active) khai báo tại App\View\Components\CreditCard\Layout.
--}}
<x-app-layout>
    <div class="cc-ui">
        {{-- Mobile (< 900px), trang con: thanh tiêu đề "Thẻ tín dụng › <trang>" + nút về
             Tổng quan, theo bản thiết kế các trang con. Nút hành động bên phải (nếu có)
             truyền qua slot `appbarAction`. PC ẩn (đã có page-head). --}}
        @if ($appbar ?? $active !== 'index')
            <header class="cc-appbar" data-testid="cc-appbar">
                <a href="{{ route('credit-cards.index') }}" class="icon-btn" aria-label="Về Tổng quan thẻ">
                    <x-credit-card.icon name="back" :size="20" />
                </a>
                <div class="cc-appbar-title">
                    <div class="ctx">{{ $context }}</div>
                    <div class="h">{{ $title }}</div>
                </div>
                {{ $appbarAction ?? '' }}
            </header>
        @endif
        <div class="layout">
            <aside class="sidebar hide-on-mobile">
                {{-- Lối tắt "Nhập giao dịch". Đang ở Tổng quan ⇒ mở form ngay; trang
                     khác ⇒ về Tổng quan và tự mở (`?nhap=1`). Mobile có nút nổi riêng. --}}
                {{-- Sổ thu chi có form nhập riêng (thu/chi, không có thẻ): nút này mở form đó. --}}
                <a href="{{ $active === 'cash-book' ? route('credit-cards.cash-book', ['nhap' => 1]) : route('credit-cards.index', ['nhap' => 1]) }}"
                   data-testid="cc-nav-add-transaction"
                   @if (in_array($active, ['index', 'cash-book'], true)) @click.prevent="$dispatch('cc-open-transaction')" @endif
                   class="btn btn-primary">
                    <x-credit-card.icon name="plus" :size="18" />
                    Nhập giao dịch
                </a>

                @include('credit-card.partials.tabs', ['active' => $active])
            </aside>

            {{-- `div`, không phải `main`: layouts.app đã có `<main>` bọc ngoài. --}}
            <div class="cc-main">
                {{-- Mobile: các trang con KHÔNG có dải menu module (đã có thanh tiêu đề + nút về
                     Tổng quan). Riêng nhóm Cài đặt có nhiều mục con ⇒ hàng ô lối tắt như Tổng quan. --}}
                @if (in_array($active, ['manage', 'settings', 'policies', 'categories', 'cash-book-settings'], true))
                    <x-credit-card.settings-quick :active="$active" />
                @endif
                {{ $slot }}
            </div>
        </div>
    </div>
</x-app-layout>
