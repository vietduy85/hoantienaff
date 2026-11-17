{{-- Khoanh đỏ vùng cần bấm trong ảnh minh họa hướng dẫn. `n` = số thứ tự hiện ở góc (tuỳ chọn). --}}
@props(['n' => null])
<span {{ $attributes->merge(['class' => 'relative inline-block max-w-full']) }}>
    {{ $slot }}
    <span class="pointer-events-none absolute -inset-1 rounded-xl border-[3px] border-red-500" aria-hidden="true"></span>
    @if ($n)
        <span class="pointer-events-none absolute -top-2.5 -right-2.5 z-10 flex h-5 w-5 items-center justify-center rounded-full bg-red-500 text-[11px] font-bold leading-none text-white shadow" aria-hidden="true">{{ $n }}</span>
    @endif
</span>
