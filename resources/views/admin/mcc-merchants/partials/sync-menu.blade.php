{{-- Menu "Đồng bộ từ RCGV": cập nhật bảng từ dữ liệu đã quét, hoặc mở trang đồng bộ. --}}
<div class="relative" x-data="{ open: false }" @keydown.escape.window="open = false" @click.outside="open = false">
    <button type="button" @click="open = ! open" :aria-expanded="open"
            class="inline-flex items-center gap-2 h-11 px-4 rounded-full min-[900px]:rounded-xl border border-[#D0D5DD] bg-white hover:bg-[#F9FAFB] text-sm font-medium text-[#344054] whitespace-nowrap">
        <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12a9 9 0 0 1-15.5 6.2L3 16"/><path d="M3 12a9 9 0 0 1 15.5-6.2L21 8"/><path d="M21 3v5h-5M3 21v-5h5"/></svg>
        Đồng bộ từ RCGV
        <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M6 9l6 6 6-6"/></svg>
    </button>
    <div x-show="open" x-cloak x-transition.opacity
         class="absolute right-0 mt-2 w-72 z-40 rounded-xl border border-[#EAECF0] bg-white shadow-lg p-1.5">
        <form method="POST" action="{{ route('admin.credit-card.rcgv-sync.sync-merchants') }}">
            @csrf
            <button class="w-full text-left rounded-lg px-3 py-2.5 hover:bg-[#F9FAFB]">
                <span class="block text-sm font-medium text-[#101828]">Cập nhật bảng từ RCGV</span>
                <span class="block text-xs text-[#475467]">Đọc lại hỏi đáp Check MCC + dữ liệu đã quét. Dòng admin thêm/sửa chỉ nhận đề xuất chờ duyệt.</span>
            </button>
        </form>
        <a href="{{ route('admin.credit-card.rcgv-sync.index') }}" class="block rounded-lg px-3 py-2.5 hover:bg-[#F9FAFB]">
            <span class="block text-sm font-medium text-[#101828]">Mở trang Đồng bộ dữ liệu RCGV</span>
            <span class="block text-xs text-[#475467]">Quét lại trang RCGV, xem báo cáo đối chiếu.</span>
        </a>
    </div>
</div>
