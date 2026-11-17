{{-- Dải menu module Thẻ tín dụng thu nhỏ dùng trong ảnh minh họa. `hl` = tên tab cần khoanh đỏ. --}}
@props(['active' => 'Tổng quan', 'hl' => null, 'n' => null])
<div class="flex flex-wrap gap-1.5">
    @foreach (['Tổng quan', 'Sao kê', 'Báo cáo', 'Lựa chọn thẻ', 'Tra cứu', 'Cài đặt'] as $tab)
        @php $chip = 'inline-block whitespace-nowrap rounded-full px-2 py-1 font-semibold '.($tab === $active ? 'bg-emerald-600 text-white' : 'bg-white text-gray-600 border border-gray-200'); @endphp
        @if ($tab === $hl)
            <x-guide-hl :n="$n"><span class="{{ $chip }}">{{ $tab }}</span></x-guide-hl>
        @else
            <span class="{{ $chip }}">{{ $tab }}</span>
        @endif
    @endforeach
</div>
