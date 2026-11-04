@props(['status' => null])
@php
    $cls = match ($status) {
        'Đang chờ xử lý', 'Đang xử lý' => 'bg-amber-50 text-amber-700 ring-amber-200',
        'Hoàn thành' => 'bg-emerald-50 text-emerald-700 ring-emerald-200',
        'Đã thanh toán' => 'bg-sky-50 text-sky-700 ring-sky-200',
        'Đã hủy' => 'bg-red-50 text-red-600 ring-red-200',
        'Không hợp lệ' => 'bg-orange-50 text-orange-700 ring-orange-200',
        default => 'bg-gray-50 text-gray-600 ring-gray-200',
    };
@endphp
<span {{ $attributes->merge(['class' => "inline-flex items-center gap-1.5 whitespace-nowrap rounded-full px-2.5 py-0.5 text-xs font-semibold ring-1 ring-inset {$cls}"]) }}>
    <span class="w-1.5 h-1.5 rounded-full bg-current" aria-hidden="true"></span>{{ $status }}
</span>
