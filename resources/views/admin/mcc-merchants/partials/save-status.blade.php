{{-- Trạng thái lưu của một dòng (lưu bằng fetch, không tải lại trang). Dùng trong x-data="mmRow(...)". --}}
<p class="mt-1 text-xs font-medium text-[#B42318]" x-show="error" x-cloak x-text="error" role="alert"></p>
<p class="mt-1 text-xs font-medium text-[#067647]" x-show="saved" x-cloak x-transition.opacity role="status">✓ Đã lưu</p>
