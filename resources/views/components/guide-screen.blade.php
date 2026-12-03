@props(['url' => '/thetindung'])
{{-- Khung màn hình (rộng hơn khung điện thoại) cho ảnh minh họa module Thẻ tín dụng. --}}
<figure class="mx-auto w-full max-w-[400px]">
    <div class="overflow-hidden rounded-2xl border border-gray-300 bg-gray-50 shadow-lg">
        <div class="flex items-center gap-1.5 border-b border-gray-200 bg-white px-3 py-2">
            <span class="h-2 w-2 rounded-full bg-red-300"></span><span class="h-2 w-2 rounded-full bg-amber-300"></span><span class="h-2 w-2 rounded-full bg-emerald-300"></span>
            <span class="ml-2 flex-1 truncate rounded-md bg-gray-100 px-2 py-0.5 text-[10px] text-gray-500">hoantienpro.vn{{ $url }}</span>
        </div>
        <div class="space-y-2 p-3 text-[11px] leading-snug text-gray-700">
            {{ $slot }}
        </div>
    </div>
    <figcaption class="mt-2 text-center text-xs text-gray-400">Ảnh minh họa — phần khoanh đỏ là chỗ cần bấm</figcaption>
</figure>
