{{--
    Đầu khối "Tiến độ chi tiêu theo thẻ": tiêu đề · tìm kiếm · sắp xếp · nút
    "Hiển thị" (mobile) · 7 lựa chọn hiển thị (v3) · tab lọc.

    - Tìm kiếm: lọc CLIENT-SIDE trên danh sách server đã sắp (tên HOẶC ngân hàng,
      bỏ dấu) — không gọi mạng, không đổi thứ tự.
    - Sắp xếp: CHUNG partial với Quản lý thẻ và Sao kê (server sắp, nhớ bằng cookie).
    - Hiển thị: 7 tuỳ chọn ĐỘC LẬP, chỉ ẩn/hiện phần tương ứng trên mọi thẻ; nhớ
      trong localStorage key `cc-display-v3`. PC luôn hiện hàng chip; mobile THU GỌN
      sẵn, bấm nút "Hiển thị" mới xổ ra.
    - Mobile: ô tìm kiếm luôn hiện (không thu gọn), Sắp xếp hiện như PC.
    - Tab: Tất cả · Cần chi thêm · Đã đạt · Cần thanh toán (cờ + thứ tự do server tính,
      xem CreditCardOverviewPageService::cardPayload).
--}}
@props(['total', 'tabCounts', 'hasQualification', 'sortModes', 'sortMode', 'sortAction', 'sortStorageKey'])
@php
    // 7 lựa chọn của thiết kế v3 (OPTIONS trong the-tin-dung-v3.html), cùng thứ tự.
    $ccDisplayOptions = [
        ['key' => 'spent', 'testid' => 'toggle-spent', 'label' => 'Đã chi & mục tiêu cá nhân'],
        ['key' => 'cb', 'testid' => 'toggle-cb', 'label' => 'Cashback dự kiến'],
        ['key' => 'quota', 'testid' => 'toggle-quota', 'label' => 'Cashback theo danh mục'],
        ['key' => 'policy', 'testid' => 'toggle-policy', 'label' => 'Điều kiện của thẻ'],
        ['key' => 'stmt', 'testid' => 'toggle-stmt', 'label' => 'Sao kê kỳ trước'],
        ['key' => 'time', 'testid' => 'toggle-time', 'label' => 'Thời gian chi tiêu'],
        ['key' => 'tip', 'testid' => 'toggle-tip', 'label' => 'Gợi ý hành động'],
        // Nút "Lưu ý" cam dưới "còn N ngày" — mặc định TẮT (xem ccDefaultDisplay).
        ['key' => 'notice', 'testid' => 'toggle-notice', 'label' => 'Lưu ý chính sách'],
    ];
    $ccTabs = [
        ['id' => 'all', 'label' => 'Tất cả'],
        ['id' => 'need', 'label' => 'Cần chi thêm'],
        ['id' => 'achieved', 'label' => 'Đã đạt'],
        ['id' => 'pay', 'label' => 'Cần thanh toán'],
    ];
@endphp

<div class="cards-head">
    <h2 id="cards-h">Tiến độ chi tiêu theo thẻ <span>{{ $total }}</span></h2>
    <div class="tools">
        @if ($total > 0)
            <label class="search">
                <x-credit-card.icon name="search" :size="16" />
                <span class="sr-only">Tìm thẻ tín dụng</span>
                {{-- Lọc NGAY từng chữ như PC: bàn phím tiếng Việt trên điện thoại gõ ở chế độ
                     "soạn chữ" nên ngoài `input` còn đọc lại giá trị ở keyup/compositionend. --}}
                <input type="search"
                       inputmode="search"
                       autocomplete="off"
                       x-model="cardQuery"
                       @keyup="cardQuery = $event.target.value"
                       @compositionupdate="$nextTick(() => cardQuery = $event.target.value)"
                       @compositionend="cardQuery = $event.target.value"
                       data-testid="card-search-input"
                       placeholder="Tìm tên thẻ hoặc ngân hàng...">
            </label>
        @endif
        <div class="sort">
            <span aria-hidden="true">Sắp xếp</span>
            @include('credit-card.partials.sort-picker', [
                'sortModes' => $sortModes,
                'sortMode' => $sortMode,
                'sortAction' => $sortAction,
                'sortStorageKey' => $sortStorageKey,
                'sortBare' => true,
            ])
        </div>
        <button type="button" class="btn display-toggle" data-testid="display-toggle"
                @click="displayOpen = ! displayOpen"
                :aria-expanded="displayOpen ? 'true' : 'false'" aria-controls="display-opts">
            <x-credit-card.icon name="sliders" :size="16" />Hiển thị · <span x-text="shownCount()">{{ count($ccDisplayOptions) }}</span>/{{ count($ccDisplayOptions) }}
        </button>
    </div>
</div>

<fieldset class="display-opts" id="display-opts" data-testid="overview-display-options"
          :class="displayOpen ? '' : 'is-closed'"
          data-option-keys="{{ implode(',', array_column($ccDisplayOptions, 'key')) }}">
    <legend class="sr-only">Thông tin hiển thị trên thẻ</legend>
    <div class="opts-head">
        <span class="eyebrow">Hiển thị</span>
        <button type="button" @click="showAllSections()">Hiện tất cả</button>
    </div>
    @foreach ($ccDisplayOptions as $option)
        <label class="opt">
            <input type="checkbox" x-model="display.{{ $option['key'] }}" @change="persistDisplay()"
                   data-testid="{{ $option['testid'] }}" @checked($option['key'] !== 'notice')>
            <span>{{ $option['label'] }}</span>
        </label>
    @endforeach
</fieldset>

@if ($total > 0)
    <div class="tabs" role="tablist" aria-label="Lọc thẻ" data-testid="overview-card-tabs">
        @foreach ($ccTabs as $tab)
            <button type="button" class="tab" role="tab"
                    data-tab="{{ $tab['id'] }}"
                    aria-selected="{{ $tab['id'] === 'all' ? 'true' : 'false' }}"
                    :aria-selected="cardTab === @js($tab['id']) ? 'true' : 'false'"
                    @click="setCardTab(@js($tab['id']))">
                {{ $tab['label'] }}<span class="count num" x-text="ov.tab_counts[@js($tab['id'])]">{{ $tabCounts[$tab['id']] }}</span>
            </button>
        @endforeach
    </div>
@endif
