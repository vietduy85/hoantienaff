{{--
    Menu module Thẻ tín dụng: 1 markup cho PC & mobile, theo bản thiết kế
    "Tổng quan thẻ tín dụng" (mốc 900px, style ở `resources/css/credit-card-ui.css`).

    PC (≥ 900px): panel dọc trong sidebar — 5 mục chính, rồi nhóm "Cài đặt" luôn mở
    sẵn (4 mục con hiện thẳng, không cần bấm).
    Mobile: dải chip cuộn ngang; "Cài đặt" là nút mở menu xổ xuống.

    Thanh chính (6 mục): Tổng quan · Sao kê · Báo cáo · Lựa chọn thẻ · Tra cứu · Cài đặt.
    Menu Cài đặt: Quản lý thẻ · Đơn vị tiền · Chính sách hoàn tiền · Danh mục · Sổ thu chi.

    Vì sao menu xổ xuống nằm NGOÀI vùng cuộn ngang: vùng `overflow-x: auto` cắt
    (clip) mọi phần tử absolute/fixed bên trong. Trên mobile menu là `position:
    fixed` (Alpine đặt toạ độ theo nút); trên PC CSS ghi đè `x-show` để nhóm luôn hiện.

    Active state: khi `$active` thuộc nhóm Cài đặt thì nút "Cài đặt" sáng
    (`data-active`, `bg-emerald-500`) và đúng một mục con có `aria-current="page"`.
--}}
@php
    // "Sổ thu chi" (khoản thu/chi ngoài thẻ) chỉ hiện khi người dùng bật ở Cài đặt.
    $ccCashBookOn = auth()->check()
        && app(\App\Services\CreditCard\CreditCardUserSettingService::class)->cashBookEnabledFor((int) auth()->id());

    $ccTabsMain = array_values(array_filter([
        ['key' => 'index', 'label' => 'Tổng quan', 'route' => 'credit-cards.index', 'icon' => 'grid'],
        $ccCashBookOn ? ['key' => 'cash-book', 'label' => 'Sổ thu chi', 'route' => 'credit-cards.cash-book', 'icon' => 'wallet'] : null,
        ['key' => 'statements', 'label' => 'Sao kê', 'route' => 'credit-cards.statements', 'icon' => 'file'],
        ['key' => 'reports', 'label' => 'Báo cáo', 'route' => 'credit-cards.reports', 'icon' => 'chart'],
        ['key' => 'compare', 'label' => 'Lựa chọn thẻ', 'route' => 'credit-cards.compare', 'icon' => 'star'],
        ['key' => 'lookup', 'label' => 'Tra cứu', 'route' => 'credit-cards.lookup', 'icon' => 'search'],
    ]));

    $ccSettingsMenu = [
        ['key' => 'manage', 'label' => 'Quản lý thẻ', 'route' => 'credit-cards.manage'],
        ['key' => 'settings', 'label' => 'Đơn vị tiền', 'route' => 'credit-cards.settings'],
        ['key' => 'policies', 'label' => 'Chính sách hoàn tiền', 'route' => 'credit-cards.policies'],
        ['key' => 'categories', 'label' => 'Danh mục', 'route' => 'credit-cards.categories'],
        ['key' => 'cash-book-settings', 'label' => 'Bật / Tắt Sổ thu chi', 'route' => 'credit-cards.cash-book.settings'],
    ];

    $isSettingsActive = in_array($active, array_column($ccSettingsMenu, 'key'), true);
@endphp

<nav aria-label="Menu module Thẻ tín dụng"
     class="panel sidenav"
     x-data="{ settingsOpen: false }"
     @click.outside="settingsOpen = false"
     @keydown.escape.window="settingsOpen = false; $refs.settingsTrigger && $refs.settingsTrigger.focus()"
     @resize.window="settingsOpen = false">

    <div class="nav-main" @scroll="settingsOpen = false">
        @foreach ($ccTabsMain as $item)
            @php $isActive = $active === $item['key']; @endphp
            <a href="{{ route($item['route']) }}"
               @if ($isActive) aria-current="page" @endif
               class="nav-item">
                <x-credit-card.icon :name="$item['icon']" :size="18" />
                <span>{{ $item['label'] }}</span>
            </a>
        @endforeach

        {{-- "Cài đặt" là NÚT mở menu (mobile), là tiêu đề nhóm (PC). Không phải link. --}}
        <button type="button"
                x-ref="settingsTrigger"
                data-testid="cc-settings-trigger"
                class="nav-group {{ $isSettingsActive ? 'bg-emerald-500' : '' }}"
                @if ($isSettingsActive) data-active="true" @endif
                aria-haspopup="true"
                :aria-expanded="settingsOpen ? 'true' : 'false'"
                @click="
                    settingsOpen = ! settingsOpen;
                    if (settingsOpen) {
                        $nextTick(() => {
                            const trigger = $refs.settingsTrigger;
                            const menu = $refs.settingsMenu;
                            if (! trigger || ! menu) return;
                            const rect = trigger.getBoundingClientRect();
                            const width = menu.offsetWidth || 224;
                            let left = rect.right - width;
                            if (left < 8) left = 8;
                            const maxLeft = window.innerWidth - width - 8;
                            if (left > maxLeft) left = maxLeft;
                            menu.style.left = left + 'px';
                            menu.style.top = (rect.bottom + 6) + 'px';
                        });
                    }
                ">
            <x-credit-card.icon name="settings" :size="16" />
            <span>Cài đặt</span>
        </button>
    </div>

    <ul x-ref="settingsMenu"
        x-show="settingsOpen"
        x-cloak
        x-transition.opacity.duration.100ms
        data-testid="cc-settings-menu"
        aria-label="Menu Cài đặt"
        class="nav-sub">
        @foreach ($ccSettingsMenu as $item)
            @php $isActive = $active === $item['key']; @endphp
            <li>
                <a href="{{ route($item['route']) }}"
                   data-testid="cc-settings-item-{{ $item['key'] }}"
                   @if ($isActive) aria-current="page" @endif
                   @click="settingsOpen = false">
                    <span>{{ $item['label'] }}</span>
                </a>
            </li>
        @endforeach
    </ul>
</nav>
