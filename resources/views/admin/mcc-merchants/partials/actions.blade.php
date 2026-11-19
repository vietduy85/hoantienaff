{{--
    Thao tác một cặp: Duplicate · Sửa/Lưu · Xoá (hoặc Khôi phục nếu đang xem mục đã xoá).
    "Sửa" bật chế độ sửa tên + MCC; khi đang sửa hoặc ghi chú vừa đổi ⇒ nút thành "Lưu".
    "Lưu" gửi bằng fetch (mmRow.save) ⇒ chỉ cập nhật dòng này, không tải lại trang.
    Dùng trong `x-data="mmRow(...)"` của dòng/thẻ cha.
--}}
@php($h = ($mobile ?? false) ? 'h-11' : 'h-9')
<div class="flex items-center justify-end gap-1.5 whitespace-nowrap">
    @if ($row->trashed())
        <form method="POST" action="{{ route('admin.credit-card.mcc-merchants.restore', $row->id) }}">@csrf
            <button class="inline-flex items-center gap-1.5 {{ $h }} px-3 rounded-lg border border-[#D0D5DD] bg-white hover:bg-[#F9FAFB] text-xs font-semibold text-[#344054]">
                <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5"/></svg>
                Khôi phục
            </button>
        </form>
    @else
        <button type="button" data-testid="mm-duplicate" @click="mmOpenAdd(name, note)"
                title="Tạo cặp mới cùng cửa hàng, nhập MCC khác"
                class="inline-flex items-center gap-1.5 {{ $h }} px-3 rounded-lg border border-[#EAECF0] bg-[#F9FAFB] hover:bg-[#F2F4F7] text-xs font-semibold text-[#344054]">
            <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="9" width="12" height="12" rx="2"/><path d="M5 15H4a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1h10a1 1 0 0 1 1 1v1"/></svg>
            Duplicate
        </button>
        <button type="button" :disabled="saving"
                @click="(edit || dirty) ? save('{{ $formId }}') : (edit = true)"
                class="inline-flex items-center gap-1.5 {{ $h }} px-3 rounded-lg bg-[#047857] hover:bg-[#065F46] disabled:opacity-60 text-xs font-semibold text-white">
            <svg x-show="! (edit || dirty)" class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/></svg>
            <svg x-show="edit || dirty" x-cloak class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6L9 17l-5-5"/></svg>
            <span x-text="saving ? 'Đang lưu…' : ((edit || dirty) ? 'Lưu' : 'Sửa')">Sửa</span>
        </button>
        <form method="POST" action="{{ route('admin.credit-card.mcc-merchants.destroy', $row) }}"
              onsubmit="return confirm('Xoá cặp ' + this.dataset.label + '? Đồng bộ RCGV sẽ không thêm lại (có thể khôi phục).')"
              data-label="{{ $row->name }} – {{ $row->mcc }}">
            @csrf
            @method('DELETE')
            <button class="inline-flex items-center gap-1.5 {{ $h }} px-3 rounded-lg bg-[#FEF3F2] hover:bg-[#FEE4E2] text-xs font-semibold text-[#B42318]">
                <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 6h18M8 6V4h8v2M19 6l-1 14H6L5 6"/></svg>
                Xoá
            </button>
        </form>
    @endif
</div>
