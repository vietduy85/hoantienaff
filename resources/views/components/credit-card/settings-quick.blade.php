{{--
    Mobile (< 900px): lối tắt nhóm "Cài đặt" — cùng kiểu ô icon vuốt ngang với lối tắt Tổng
    quan (`overview.hero`). Mobile không có sidebar module nên đây là chỗ chọn mục con của
    Cài đặt. Mục đang mở được tô (`aria-current`). PC ẩn (đã có nhóm Cài đặt ở sidebar).

    Danh sách mục con phải khớp `$ccSettingsMenu` trong `credit-card.partials.tabs`.
--}}
@props(['active'])
@php
    $items = [
        ['key' => 'manage', 'route' => 'credit-cards.manage', 'icon' => 'card', 'label' => 'Quản lý thẻ', 'tone' => 'green'],
        ['key' => 'settings', 'route' => 'credit-cards.settings', 'icon' => 'coins', 'label' => 'Đơn vị tiền', 'tone' => 'amber'],
        ['key' => 'policies', 'route' => 'credit-cards.policies', 'icon' => 'file', 'label' => 'Chính sách hoàn tiền', 'tone' => 'blue'],
        ['key' => 'categories', 'route' => 'credit-cards.categories', 'icon' => 'grid', 'label' => 'Danh mục', 'tone' => 'violet'],
        ['key' => 'cash-book-settings', 'route' => 'credit-cards.cash-book.settings', 'icon' => 'wallet', 'label' => 'Sổ thu chi', 'tone' => 'green'],
    ];
    $pages = (int) ceil(count($items) / 4);
@endphp
<div class="quick-wrap settings-quick" x-data="{ page: 0 }" data-testid="settings-quick">
    <nav class="quick" aria-label="Cài đặt"
         @scroll.debounce.50ms="page = Math.round($el.scrollLeft / Math.max(1, $el.clientWidth))"
         x-init="$nextTick(() => { const el = $el.querySelector('[aria-current]'); if (el && el.offsetLeft + el.offsetWidth > $el.clientWidth) $el.scrollLeft = $el.scrollWidth; })">
        @foreach ($items as $item)
            <a href="{{ route($item['route']) }}" class="tone-{{ $item['tone'] }}"
               data-testid="settings-quick-{{ $item['key'] }}"
               @if ($active === $item['key']) aria-current="page" @endif>
                <span class="qi"><x-credit-card.icon :name="$item['icon']" :size="26" /></span>{{ $item['label'] }}
            </a>
        @endforeach
    </nav>
    @if ($pages > 1)
        <div class="quick-dots" aria-hidden="true">
            @for ($p = 0; $p < $pages; $p++)
                <span :class="page === {{ $p }} ? 'on' : ''" @class(['on' => $p === 0])></span>
            @endfor
        </div>
    @endif
</div>
