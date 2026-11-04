{{--
    Layout riêng cho Module Thẻ tín dụng (/thetindung/*).

    Kế thừa layout chính (layouts.app → layouts.navigation). Bố cục, màu (biến CSS)
    và mốc 900px theo bản thiết kế "Tổng quan thẻ tín dụng" — xem
    `resources/css/credit-card-ui.css`, mọi style của module nằm dưới `.cc-ui`.

    PC (≥ 900px): sidebar trái dính khi cuộn (nút "Nhập giao dịch" + menu module),
    nội dung bên phải.
    Mobile: menu là dải chip cuộn ngang trên nội dung. Riêng Tổng quan ẩn dải này
    vì trang đã có hero + lối tắt riêng (đúng bản thiết kế).

    Props (title / subtitle / active) khai báo tại App\View\Components\CreditCard\Layout.
--}}
<x-app-layout>
    <div class="cc-ui">
        <div class="layout">
            <aside @class(['sidebar', 'hide-on-mobile' => $active === 'index'])>
                {{-- Lối tắt "Nhập giao dịch". Đang ở Tổng quan ⇒ mở form ngay; trang
                     khác ⇒ về Tổng quan và tự mở (`?nhap=1`). Mobile có nút nổi riêng. --}}
                <a href="{{ route('credit-cards.index', ['nhap' => 1]) }}"
                   data-testid="cc-nav-add-transaction"
                   @if ($active === 'index') @click.prevent="$dispatch('cc-open-transaction')" @endif
                   class="btn btn-primary">
                    <x-credit-card.icon name="plus" :size="18" />
                    Nhập giao dịch
                </a>

                @include('credit-card.partials.tabs', ['active' => $active])
            </aside>

            {{-- `div`, không phải `main`: layouts.app đã có `<main>` bọc ngoài. --}}
            <div class="cc-main">
                {{ $slot }}
            </div>
        </div>
    </div>
</x-app-layout>
