{{-- Nguồn của một cặp + nhãn "Đã sửa" nếu admin đã chỉnh dòng RCGV. --}}
@php($label = ['admin' => 'Admin thêm', 'rcgv-faq' => 'RCGV hỏi đáp', 'rcgv.vn' => 'RCGV trang MCC'][$row->source] ?? $row->source)
<div class="flex flex-wrap items-center gap-1.5">
    @if ($row->source_url)
        <a href="{{ $row->source_url }}" target="_blank" rel="noopener noreferrer" class="text-[#344054] underline decoration-[#D0D5DD] underline-offset-2 hover:text-[#047857] whitespace-nowrap">{{ $label }}</a>
    @else
        <span class="inline-flex rounded-full bg-[#F2F4F7] px-2 py-0.5 font-medium text-[#344054] whitespace-nowrap">{{ $label }}</span>
    @endif
    @if ($row->source !== 'admin')
        {{-- `edited` (mmRow) bật ngay khi vừa lưu bằng fetch, không cần tải lại trang. --}}
        <span x-show="edited" @unless ($row->edited_by_admin) x-cloak @endunless
              class="inline-flex rounded-full bg-[#ECFDF3] px-2 py-0.5 font-medium text-[#067647] whitespace-nowrap">Đã sửa</span>
    @endif
</div>
