{{-- Khung điện thoại dùng cho ảnh minh họa trong trang hướng dẫn. --}}
<figure class="mx-auto w-full max-w-[260px]">
    <div class="rounded-[2rem] border-[6px] border-gray-800 bg-white shadow-xl overflow-hidden">
        <div class="h-5 bg-gray-800 flex justify-center items-start"><span class="w-16 h-3 bg-gray-900 rounded-b-xl"></span></div>
        <div class="min-h-[300px] text-[11px] leading-snug">
            {{ $slot }}
        </div>
    </div>
    <figcaption class="mt-2 text-center text-xs text-gray-400">Ảnh minh họa</figcaption>
</figure>
