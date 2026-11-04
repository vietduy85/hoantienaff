@props(['key', 'name', 'state', 'stateLabel', 'rows' => []])
{{-- Thẻ tình trạng đồng bộ một sàn. $state: ok | warn | error. $rows: [nhãn, giá trị, data-testid?]. --}}
@php
    $badge = [
        'ok' => ['bg-emerald-50 text-emerald-700 ring-emerald-200', 'bg-emerald-500'],
        'warn' => ['bg-amber-50 text-amber-800 ring-amber-200', 'bg-amber-500'],
        'error' => ['bg-red-50 text-red-700 ring-red-200', 'bg-red-500'],
    ][$state];
@endphp
<section class="bg-white rounded-2xl border border-gray-200 p-4 flex flex-col gap-3" data-testid="sync-card-{{ $key }}">
    <div class="flex items-center justify-between gap-2">
        <h3 class="font-semibold text-gray-900">{{ $name }}</h3>
        <span class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-semibold ring-1 {{ $badge[0] }}">
            <span class="w-2 h-2 rounded-full {{ $badge[1] }}" aria-hidden="true"></span>{{ $stateLabel }}
        </span>
    </div>
    <div class="text-sm space-y-1">
        @foreach ($rows as $row)
            <div class="flex justify-between gap-3">
                <span class="text-gray-500">{{ $row[0] }}:</span>
                @if (! empty($row[2]))
                    <span class="font-mono" data-testid="{{ $row[2] }}">{{ $row[1] }}</span>
                @else
                    <span class="font-mono">{{ $row[1] }}</span>
                @endif
            </div>
        @endforeach
    </div>
    {{ $slot }}
</section>
