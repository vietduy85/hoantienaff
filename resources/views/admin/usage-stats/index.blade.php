{{--
    Thống kê truy cập (Admin / Operator) — App\Http\Controllers\Admin\UsageStatsController.
    PC: bảng nhiều cột; mobile (< md): mỗi nút một dòng thẻ. Biểu đồ theo ngày dạng thanh ngang
    (đọc được cả trên điện thoại, không cần thư viện).
--}}
<x-app-layout>
    <x-slot name="header">
        <h2 class="font-bold text-2xl text-gray-800 leading-tight tracking-tight">Thống kê truy cập</h2>
    </x-slot>

    @php
        $query = fn (array $extra = []) => array_filter(array_merge(
            ['range' => $range, 'from' => $range === 'custom' ? $from->toDateString() : null, 'to' => $range === 'custom' ? $to->toDateString() : null],
            $extra
        ), fn ($v) => $v !== null);
    @endphp

    <div class="py-6 px-4 max-w-6xl mx-auto space-y-4 pb-40" data-testid="usage-stats">
        {{-- Khoảng thời gian --}}
        <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-3 space-y-3">
            <div class="flex gap-2 overflow-x-auto -mx-1 px-1" role="group" aria-label="Khoảng thời gian">
                @foreach ($presets as $key => $label)
                    <a href="{{ route('admin.usage-stats.index', ['range' => $key, 'event' => $event]) }}"
                       @if ($range === (string) $key) aria-current="true" @endif
                       class="shrink-0 h-11 px-4 inline-flex items-center rounded-full text-sm font-semibold whitespace-nowrap border {{ $range === (string) $key ? 'bg-emerald-600 border-emerald-600 text-white' : 'bg-white border-gray-200 text-gray-700 hover:bg-gray-50' }}">
                        {{ $label }}
                    </a>
                @endforeach
            </div>
            <form method="GET" action="{{ route('admin.usage-stats.index') }}" class="flex flex-wrap items-end gap-2">
                <input type="hidden" name="range" value="custom">
                @if ($event)
                    <input type="hidden" name="event" value="{{ $event }}">
                @endif
                <label class="text-xs text-gray-500 space-y-1">
                    <span class="block">Từ ngày</span>
                    <x-vi-date name="from" :value="$from->toDateString()" aria-label="Từ ngày" class="w-40 h-11 px-3 rounded-xl border border-gray-300 text-sm" />
                </label>
                <label class="text-xs text-gray-500 space-y-1">
                    <span class="block">Đến ngày</span>
                    <x-vi-date name="to" :value="$to->toDateString()" aria-label="Đến ngày" class="w-40 h-11 px-3 rounded-xl border border-gray-300 text-sm" />
                </label>
                <button type="submit" class="h-11 px-4 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-semibold rounded-xl">Xem</button>
            </form>
            <p class="text-xs text-gray-500">
                Đang xem <span class="whitespace-nowrap font-semibold text-gray-700">{{ $from->format('d/m/Y') }} – {{ $to->format('d/m/Y') }}</span>.
                Chỉ tính người đã đăng nhập; dữ liệu chi tiết giữ {{ $retentionDays }} ngày.
            </p>
        </div>

        {{-- Tổng --}}
        <div class="grid grid-cols-2 md:grid-cols-3 gap-3">
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-4">
                <p class="text-sm text-gray-500">Người truy cập</p>
                <p class="text-2xl font-bold text-gray-900 tracking-tight" data-testid="usage-visitors">{{ number_format($visitors, 0, ',', '.') }}</p>
                <p class="text-xs text-gray-500 mt-0.5">tài khoản khác nhau</p>
            </div>
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-4">
                <p class="text-sm text-gray-500">Lượt bấm / xem</p>
                <p class="text-2xl font-bold text-gray-900 tracking-tight" data-testid="usage-clicks">{{ number_format($clicks, 0, ',', '.') }}</p>
                <p class="text-xs text-gray-500 mt-0.5">các mục bên dưới</p>
            </div>
            {{-- Mobile: ô thứ 3 chiếm cả hàng dưới; PC: 3 ô một hàng. --}}
            <a href="{{ route('admin.usage-stats.index', $query(['event' => \App\Support\UsageEvents::PWA_INSTALL_CLICK])) }}"
               class="col-span-2 md:col-span-1 block bg-white rounded-2xl shadow-sm border border-gray-100 p-4 hover:border-emerald-200">
                <p class="text-sm text-gray-500">Bấm "Cài ứng dụng"</p>
                <p class="text-2xl font-bold text-gray-900 tracking-tight" data-testid="usage-install">{{ number_format($installUsers, 0, ',', '.') }}</p>
                <p class="text-xs text-gray-500 mt-0.5 whitespace-nowrap">người · {{ number_format($installClicks, 0, ',', '.') }} lần bấm (menu Avatar)</p>
            </a>
        </div>

        {{-- Theo khung giờ (3 tiếng): cộng dồn cả khoảng ngày đang xem. PC: 3 cột; mobile: xếp dọc. --}}
        <section class="bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden" data-testid="usage-hourly">
            <div class="px-4 py-3 border-b border-gray-100 bg-gray-50">
                <h3 class="text-sm font-bold text-gray-800">Theo khung giờ (mỗi 3 tiếng)</h3>
                <p class="text-xs text-gray-500 mt-0.5">Cộng dồn {{ $from->format('d/m') }} – {{ $to->format('d/m') }}, giờ Việt Nam. Thanh đậm là khung nhiều nhất.</p>
            </div>
            <div class="grid md:grid-cols-3 divide-y md:divide-y-0 md:divide-x divide-gray-100">
                @foreach ($hourly['metrics'] as $key => $m)
                    <div class="p-4 space-y-2" data-testid="usage-hourly-{{ $key }}">
                        <div class="flex items-baseline justify-between gap-2">
                            <p class="text-sm font-semibold text-gray-800">{{ $m['label'] }}</p>
                            <p class="text-xs text-gray-500 whitespace-nowrap">
                                @if ($m['peak'] !== null)
                                    Nhiều nhất <b class="text-emerald-700">{{ $hourly['slots'][$m['peak']] }}</b>
                                @else
                                    Chưa có dữ liệu
                                @endif
                            </p>
                        </div>
                        <ul class="space-y-1">
                            @foreach ($hourly['slots'] as $i => $slot)
                                @php($v = $m['values'][$i])
                                <li class="flex items-center gap-2 text-xs">
                                    <span class="w-14 shrink-0 text-gray-500 whitespace-nowrap">{{ $slot }}</span>
                                    <span class="flex-1 h-4 bg-gray-100 rounded">
                                        <span class="block h-4 rounded {{ $m['peak'] === $i ? 'bg-emerald-700' : 'bg-emerald-300' }}" style="width: {{ round($v / $m['max'] * 100, 1) }}%"></span>
                                    </span>
                                    <span class="w-12 shrink-0 text-right whitespace-nowrap {{ $m['peak'] === $i ? 'font-bold text-gray-900' : 'text-gray-700' }}">{{ number_format($v, 0, ',', '.') }}</span>
                                </li>
                            @endforeach
                        </ul>
                        <p class="text-xs text-gray-500">Đơn vị: {{ $m['hint'] }}.</p>
                    </div>
                @endforeach
            </div>
        </section>

        {{-- Theo từng nút --}}
        @foreach ($groups as $group => $items)
            <section class="bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden" data-testid="usage-group">
                <h3 class="px-4 py-3 text-sm font-bold text-gray-800 border-b border-gray-100 bg-gray-50">{{ $group }}</h3>
                <table class="hidden md:table w-full text-sm">
                    <thead>
                        <tr class="text-xs text-gray-500">
                            <th class="px-4 py-2 text-left font-medium">Nút / trang</th>
                            <th class="px-4 py-2 text-right font-medium w-32">Số lần</th>
                            <th class="px-4 py-2 text-right font-medium w-32">Số người</th>
                            <th class="px-4 py-2 w-28"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach ($items as $item)
                            <tr @class(['bg-emerald-50' => $event === $item['key']]) data-testid="usage-row-{{ $item['key'] }}">
                                <td class="px-4 py-2.5 text-gray-800">{{ $item['label'] }}</td>
                                <td class="px-4 py-2.5 text-right font-semibold text-gray-900 whitespace-nowrap">{{ number_format($item['total'], 0, ',', '.') }}</td>
                                <td class="px-4 py-2.5 text-right text-gray-700 whitespace-nowrap">{{ number_format($item['users'], 0, ',', '.') }}</td>
                                <td class="px-4 py-2.5 text-right">
                                    <a href="{{ route('admin.usage-stats.index', $query(['event' => $item['key']])) }}" class="text-xs font-semibold text-emerald-700 hover:underline whitespace-nowrap">Chi tiết</a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                <ul class="md:hidden divide-y divide-gray-100">
                    @foreach ($items as $item)
                        <li>
                            <a href="{{ route('admin.usage-stats.index', $query(['event' => $item['key']])) }}"
                               class="flex items-center gap-3 px-4 py-3 min-h-[44px] {{ $event === $item['key'] ? 'bg-emerald-50' : '' }}">
                                <span class="flex-1 min-w-0 text-sm text-gray-800">{{ $item['label'] }}</span>
                                <span class="text-right shrink-0">
                                    <span class="block text-sm font-bold text-gray-900 whitespace-nowrap">{{ number_format($item['total'], 0, ',', '.') }} lần</span>
                                    <span class="block text-xs text-gray-500 whitespace-nowrap">{{ number_format($item['users'], 0, ',', '.') }} người</span>
                                </span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endforeach

        {{-- Theo ngày --}}
        <section class="bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden" data-testid="usage-daily">
            <div class="px-4 py-3 border-b border-gray-100 bg-gray-50 flex items-center justify-between gap-2">
                <h3 class="text-sm font-bold text-gray-800 min-w-0">
                    Theo ngày{{ $eventLabel ? ': '.$eventLabel : '' }}
                </h3>
                @if ($event)
                    <a href="{{ route('admin.usage-stats.index', $query()) }}" class="shrink-0 text-xs font-semibold text-emerald-700 hover:underline">Xem tất cả</a>
                @endif
            </div>
            <div class="px-4 py-2 flex gap-4 text-xs text-gray-500">
                <span class="inline-flex items-center gap-1.5"><span class="w-3 h-3 rounded-sm bg-emerald-500"></span>{{ $event ? 'Số lần' : 'Lượt bấm / xem' }}</span>
                <span>Số bên phải: lần · người</span>
            </div>
            <ul class="px-4 pb-3 space-y-1.5">
                @foreach (array_reverse($daily) as $day)
                    <li class="flex items-center gap-3 text-sm">
                        <span class="w-12 shrink-0 text-gray-500 whitespace-nowrap">{{ $day['label'] }}</span>
                        <span class="flex-1 h-5 bg-gray-100 rounded">
                            <span class="block h-5 rounded bg-emerald-500" style="width: {{ round($day['total'] / $dailyMax * 100, 1) }}%"></span>
                        </span>
                        <span class="w-28 shrink-0 text-right whitespace-nowrap">
                            <b class="text-gray-900">{{ number_format($day['total'], 0, ',', '.') }}</b>
                            <span class="text-gray-500">· {{ number_format($day['users'], 0, ',', '.') }}</span>
                        </span>
                    </li>
                @endforeach
            </ul>
        </section>

        {{-- Người dùng của mục đang chọn (vd. ai còn mở web cũ hoantien.xyz) --}}
        @if ($event)
            @php($canViewUser = auth()->user()?->can('users.view'))
            <section class="bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden" data-testid="usage-event-users">
                <div class="px-4 py-3 border-b border-gray-100 bg-gray-50">
                    <h3 class="text-sm font-bold text-gray-800">Người dùng: {{ $eventLabel }}</h3>
                    <p class="text-xs text-gray-500 mt-0.5">
                        {{ number_format($eventUsers->count(), 0, ',', '.') }} người, mới nhất trước{{ $eventUsers->count() >= $eventUsersLimit ? ' (hiện tối đa '.$eventUsersLimit.')' : '' }}.
                    </p>
                </div>
                @if ($eventUsers->isEmpty())
                    <p class="px-4 py-4 text-sm text-gray-500">Chưa có ai trong khoảng thời gian này.</p>
                @else
                    <ul class="divide-y divide-gray-100">
                        @foreach ($eventUsers as $u)
                            <li class="flex items-center gap-3 px-4 py-2.5 min-h-[44px] text-sm" data-testid="usage-event-user">
                                <span class="flex-1 min-w-0">
                                    @if ($canViewUser)
                                        <a href="{{ route('admin.users.show', $u->id) }}" class="font-semibold text-emerald-700 hover:underline">{{ $u->username }}</a>
                                    @else
                                        <span class="font-semibold text-gray-900">{{ $u->username }}</span>
                                    @endif
                                    @if ($u->name)
                                        <span class="block truncate text-xs text-gray-500">{{ $u->name }}</span>
                                    @endif
                                </span>
                                <span class="shrink-0 text-right">
                                    <span class="block font-semibold text-gray-900 whitespace-nowrap">{{ number_format($u->total, 0, ',', '.') }} lần</span>
                                    <span class="block text-xs text-gray-500 whitespace-nowrap">gần nhất {{ \Carbon\Carbon::parse($u->last_at)->format('d/m H:i') }}</span>
                                </span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
        @endif
    </div>
</x-app-layout>
