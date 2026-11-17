{{-- Thiết bị người dùng đã dùng (thống kê truy cập 60 ngày). $list: list<'mobile'|'pc'>|null --}}
@if (empty($list))
    <span class="text-xs text-gray-400" title="Chưa có dữ liệu truy cập (ghi nhận từ 15/11/2026)">—</span>
@else
    <span class="inline-flex flex-wrap gap-1" data-testid="cc-users-devices">
        @foreach ($list as $device)
            @if ($device === \App\Support\UsageEvents::DEVICE_MOBILE)
                <span class="inline-flex items-center gap-1 rounded-full bg-sky-50 px-2 py-0.5 text-xs font-medium text-sky-700 whitespace-nowrap">
                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><rect x="7" y="2" width="10" height="20" rx="2"/><path d="M11 18h2"/></svg>
                    Điện thoại
                </span>
            @else
                <span class="inline-flex items-center gap-1 rounded-full bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-700 whitespace-nowrap">
                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4" width="18" height="12" rx="2"/><path d="M8 20h8M12 16v4"/></svg>
                    Máy tính
                </span>
            @endif
        @endforeach
    </span>
@endif
