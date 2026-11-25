{{--
    Người dùng thẻ tín dụng (Admin) — App\Http\Controllers\Admin\CreditCard\CreditCardUserAdminController.
    PC: bảng, bấm tiêu đề cột để sắp xếp (bấm lại để đảo chiều). Mobile (< md): danh sách thẻ + ô chọn sắp xếp.
--}}
<x-app-layout>
    <x-slot name="header">
        <h2 class="font-bold text-2xl text-gray-800 leading-tight tracking-tight">Người dùng thẻ tín dụng</h2>
    </x-slot>

    @php
        $fmt = fn ($n) => number_format((int) $n, 0, ',', '.');
        $money = fn ($n) => number_format(round((float) $n), 0, ',', '.').'đ';
        // Cột tiền/link ở DB chính, hiện ngay sau "Số thẻ" (cùng thứ tự với $sorts).
        $moneyCols = [
            'ai_spend' => ['ai_spend', true, 'Tiền phí AI đã trừ ví khi nhập giao dịch bằng giọng nói / hình ảnh (thẻ + Sổ thu chi)'],
            'wallet' => ['wallet', true, 'Số dư ví hiện tại'],
            'pending' => ['pending', true, 'Hoa hồng của đơn chưa được cộng vào ví'],
            'cashback' => ['cashback', true, 'Tổng tiền hoàn đã cộng vào ví'],
            'links' => ['links', false, 'Số link hoàn tiền đã tạo'],
        ];
        // Bấm cột đang sắp xếp ⇒ đảo chiều; cột khác ⇒ mặc định giảm dần (nhiều nhất / mới nhất trước).
        $sortUrl = fn (string $key) => route('admin.credit-card.users.index', array_filter([
            'q' => $search !== '' ? $search : null,
            'sort' => $key,
            'dir' => $sort === $key && $dir === 'desc' ? 'asc' : 'desc',
        ]));
        $arrow = fn (string $key) => $sort === $key ? ($dir === 'desc' ? '↓' : '↑') : '';
        $canViewUser = auth()->user()->can('users.view');
    @endphp

    <div class="py-6 px-4 max-w-[1400px] mx-auto space-y-4 pb-40" data-testid="cc-users">
        {{-- Tổng --}}
        <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3">
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-3 sm:p-4"
                 title="Có thao tác với thẻ tín dụng trong {{ $summary['active_days'] }} ngày gần nhất: mở trang thẻ / form nhập, nhập hoặc xoá giao dịch, thêm thẻ hoặc dùng AI nhập giao dịch">
                <p class="text-xs sm:text-sm text-gray-500">Thường xuyên ({{ $summary['active_days'] }} ngày)</p>
                <p class="text-xl sm:text-2xl font-bold text-gray-900 tracking-tight" data-testid="cc-users-total-active">{{ $fmt($summary['active_users']) }}</p>
                <p class="text-xs text-gray-400 mt-0.5">người dùng</p>
            </div>
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-3 sm:p-4" title="Người dùng đã thêm ít nhất 1 thẻ">
                <p class="text-xs sm:text-sm text-gray-500">Đã thêm thẻ</p>
                <p class="text-xl sm:text-2xl font-bold text-gray-900 tracking-tight" data-testid="cc-users-total-users">{{ $fmt($summary['users']) }}</p>
                <p class="text-xs text-gray-400 mt-0.5">người dùng</p>
            </div>
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-3 sm:p-4" title="Người dùng đã nhập ít nhất 1 giao dịch thẻ (không tính giao dịch đã xoá)">
                <p class="text-xs sm:text-sm text-gray-500">Đã nhập giao dịch</p>
                <p class="text-xl sm:text-2xl font-bold text-gray-900 tracking-tight" data-testid="cc-users-total-tx-users">{{ $fmt($summary['tx_users']) }}</p>
                <p class="text-xs text-gray-400 mt-0.5">người dùng</p>
            </div>
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-3 sm:p-4" title="Người dùng đã nhập giao dịch thẻ bằng giọng nói hoặc hình ảnh (không tính Sổ thu chi)">
                <p class="text-xs sm:text-sm text-gray-500">Đã dùng AI nhập GD thẻ</p>
                <p class="text-xl sm:text-2xl font-bold text-gray-900 tracking-tight" data-testid="cc-users-total-ai-users">{{ $fmt($summary['ai_users']) }}</p>
                <p class="text-xs text-gray-400 mt-0.5">người dùng</p>
            </div>
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-3 sm:p-4">
                <p class="text-xs sm:text-sm text-gray-500">Thẻ</p>
                <p class="text-xl sm:text-2xl font-bold text-gray-900 tracking-tight" data-testid="cc-users-total-cards">{{ $fmt($summary['cards']) }}</p>
            </div>
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-3 sm:p-4">
                <p class="text-xs sm:text-sm text-gray-500">Giao dịch</p>
                <p class="text-xl sm:text-2xl font-bold text-gray-900 tracking-tight" data-testid="cc-users-total-transactions">{{ $fmt($summary['transactions']) }}</p>
            </div>
        </div>

        {{-- Hoạt động theo kỳ, so với cùng khoảng thời gian của kỳ trước --}}
        <div class="grid grid-cols-1 md:grid-cols-3 gap-3" data-testid="cc-users-activity">
            @foreach ($activity as $periodKey => $period)
                <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-3 sm:p-4" data-testid="cc-users-activity-{{ $periodKey }}">
                    <div class="flex items-baseline justify-between gap-2">
                        <p class="text-sm font-semibold text-gray-900">{{ $period['label'] }}</p>
                        <p class="text-xs text-gray-400">so với cùng kỳ {{ $period['prev_label'] }}</p>
                    </div>
                    <dl class="mt-2 divide-y divide-gray-100">
                        @foreach ($period['metrics'] as $metricKey => $m)
                            @php
                                $diff = $m['now'] - $m['prev'];
                                $pct = $m['prev'] > 0 ? round($diff / $m['prev'] * 100) : null;
                            @endphp
                            <div class="flex items-center justify-between gap-2 py-1.5 text-sm" data-testid="cc-users-activity-{{ $periodKey }}-{{ $metricKey }}">
                                <dt class="text-gray-500">{{ $m['label'] }}</dt>
                                <dd class="flex items-baseline gap-2 whitespace-nowrap">
                                    @php $unit = ($m['money'] ?? false) ? 'đ' : ''; @endphp
                                    <b class="text-gray-900">{{ $fmt($m['now']) }}{{ $unit }}</b>
                                    <span class="text-xs w-24 text-right {{ $diff > 0 ? 'text-emerald-600' : ($diff < 0 ? 'text-red-600' : 'text-gray-400') }}"
                                          title="{{ ucfirst($period['prev_label']) }} cùng kỳ: {{ $fmt($m['prev']) }}{{ $unit }}">
                                        @if ($diff === 0)
                                            =
                                        @else
                                            {{ $diff > 0 ? '▲' : '▼' }} {{ $fmt(abs($diff)) }}{{ $unit }}{{ $pct !== null ? ' ('.($pct > 0 ? '+' : '').$pct.'%)' : '' }}
                                        @endif
                                    </span>
                                </dd>
                            </div>
                        @endforeach
                    </dl>
                </div>
            @endforeach
        </div>

        {{-- Tìm + sắp xếp --}}
        <form method="GET" action="{{ route('admin.credit-card.users.index') }}" class="flex flex-wrap items-center gap-2">
            <input type="text" name="q" value="{{ $search }}" placeholder="Tìm theo tên, username, email..."
                   class="flex-1 min-w-[12rem] sm:max-w-xs h-11 px-3 rounded-xl border border-gray-300 bg-white text-sm">
            {{-- Ẩn trên PC (bấm tiêu đề cột) nhưng vẫn gửi kèm khi Tìm ⇒ giữ cách sắp xếp đang chọn. --}}
            <label class="md:hidden flex items-center gap-2 text-sm text-gray-600">
                <span class="sr-only">Sắp xếp</span>
                <select name="sort" onchange="this.form.submit()" class="h-11 pl-3 pr-8 rounded-xl border border-gray-300 bg-white text-sm" data-testid="cc-users-sort">
                    @foreach ($sorts as $key => $label)
                        <option value="{{ $key }}" @selected($sort === $key)>{{ $label }}</option>
                    @endforeach
                </select>
                <select name="dir" onchange="this.form.submit()" class="h-11 pl-3 pr-8 rounded-xl border border-gray-300 bg-white text-sm">
                    <option value="desc" @selected($dir === 'desc')>Nhiều → ít</option>
                    <option value="asc" @selected($dir === 'asc')>Ít → nhiều</option>
                </select>
            </label>
            <button type="submit" class="h-11 px-4 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-semibold rounded-xl">Tìm</button>
            @if ($search !== '')
                <a href="{{ route('admin.credit-card.users.index', ['sort' => $sort, 'dir' => $dir]) }}" class="h-11 px-4 inline-flex items-center bg-gray-200 hover:bg-gray-300 text-gray-700 text-sm font-medium rounded-xl">Xoá lọc</a>
            @endif
        </form>

        @if ($rows->isEmpty())
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-8 text-center text-sm text-gray-500">
                {{ $search !== '' ? 'Không có người dùng nào khớp "'.$search.'".' : 'Chưa có người dùng nào thêm thẻ tín dụng.' }}
            </div>
        @else
            {{-- PC --}}
            <div class="hidden md:block bg-white rounded-2xl shadow-sm border border-gray-100 overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b border-gray-100 bg-gray-50 text-xs text-gray-500">
                            <th class="px-4 py-3 text-left font-medium">Người dùng</th>
                            <th class="px-4 py-3 text-left font-medium whitespace-nowrap">Thiết bị</th>
                            @foreach ($sorts as $key => $label)
                                <th class="px-4 py-3 text-right font-medium whitespace-nowrap" @if ($sort === $key) aria-sort="{{ $dir === 'desc' ? 'descending' : 'ascending' }}" @endif
                                    @isset($moneyCols[$key]) title="{{ $moneyCols[$key][2] }}" @endisset>
                                    <a href="{{ $sortUrl($key) }}" data-testid="cc-users-sort-{{ $key }}"
                                       class="inline-flex items-center gap-1 hover:text-gray-900 {{ $sort === $key ? 'text-gray-900 font-semibold' : '' }}">
                                        {{ $label }} <span aria-hidden="true">{{ $arrow($key) }}</span>
                                    </a>
                                </th>
                                @if ($key === 'transactions')
                                    <th class="px-4 py-3 text-right font-medium whitespace-nowrap" title="Số lần nhập giao dịch thẻ bằng giọng nói (mỗi lần ghi âm = 1 lần)">Giọng nói</th>
                                    <th class="px-4 py-3 text-right font-medium whitespace-nowrap" title="Số lần nhập giao dịch thẻ bằng hình ảnh (mỗi lần gửi ảnh = 1 lần)">Hình ảnh</th>
                                @endif
                            @endforeach
                        </tr>
                    </thead>
                    @foreach ($rows as $row)
                        @php $u = $users[$row->user_id] ?? null; @endphp
                        {{-- Mỗi người dùng một <tbody>: dòng chính + dòng danh sách thẻ (bấm số thẻ để mở). --}}
                        <tbody x-data="{ open: false }" class="border-t border-gray-100">
                            <tr data-testid="cc-users-row" data-user-id="{{ $row->user_id }}">
                                <td class="px-4 py-3">
                                    @if ($u)
                                        @if ($canViewUser)
                                            <a href="{{ route('admin.users.show', $u->id) }}" class="font-semibold text-gray-900 hover:text-emerald-700">{{ $u->name ?: $u->username }}</a>
                                        @else
                                            <span class="font-semibold text-gray-900">{{ $u->name ?: $u->username }}</span>
                                        @endif
                                        <p class="text-xs text-gray-500">{{ $u->username }} · {{ $u->email }}</p>
                                    @else
                                        <span class="text-gray-500">#{{ $row->user_id }} (tài khoản không còn)</span>
                                    @endif
                                </td>
                                <td class="px-4 py-3">
                                    @include('admin.credit-card-users._devices', ['list' => $devices[$row->user_id] ?? null])
                                </td>
                                <td class="px-4 py-3 text-right whitespace-nowrap">
                                    <b class="text-gray-900">{{ $fmt($row->tx_count) }}</b>
                                </td>
                                <td class="px-4 py-3 text-right whitespace-nowrap text-gray-900" data-testid="cc-users-ai-voice">{{ $fmt($aiEntries[$row->user_id]->voice ?? 0) }}</td>
                                <td class="px-4 py-3 text-right whitespace-nowrap text-gray-900" data-testid="cc-users-ai-image">{{ $fmt($aiEntries[$row->user_id]->image ?? 0) }}</td>
                                <td class="px-4 py-2 text-right whitespace-nowrap">
                                    <button type="button" @click="open = ! open" :aria-expanded="open.toString()"
                                            aria-controls="cc-user-cards-{{ $row->user_id }}" data-testid="cc-users-cards-toggle"
                                            class="inline-flex items-center gap-1.5 min-h-[44px] px-3 -mr-3 rounded-xl text-right hover:bg-emerald-50">
                                        <span>
                                            <b class="text-emerald-700 underline decoration-dotted underline-offset-4">{{ $fmt($row->cards) }} thẻ</b>
                                            @if ((int) $row->active_cards !== (int) $row->cards)
                                                <span class="block text-xs text-gray-500">{{ $fmt($row->active_cards) }} đang dùng</span>
                                            @endif
                                        </span>
                                        <svg class="w-4 h-4 text-gray-400 transition-transform" :class="open && 'rotate-180'" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 9l6 6 6-6"/></svg>
                                    </button>
                                </td>
                                @foreach ($moneyCols as $key => [$field, $isMoney])
                                    <td class="px-4 py-3 text-right whitespace-nowrap {{ $key === 'pending' ? 'text-amber-700' : ($key === 'cashback' ? 'text-emerald-700' : 'text-gray-900') }}"
                                        data-testid="cc-users-{{ $key }}">{{ $isMoney ? $money($row->{$field}) : $fmt($row->{$field}) }}</td>
                                @endforeach
                                <td class="px-4 py-3 text-right whitespace-nowrap text-gray-700">
                                    {{ $row->last_tx_at ? \Illuminate\Support\Carbon::parse($row->last_tx_at)->format('d/m/Y H:i') : '—' }}
                                </td>
                            </tr>
                            <tr x-show="open" x-cloak id="cc-user-cards-{{ $row->user_id }}">
                                <td colspan="12" class="px-4 pb-3">
                                    <div class="ml-auto max-w-xl rounded-xl bg-gray-50 px-3 py-1">
                                        @include('admin.credit-card-users._cards', ['list' => $cards[$row->user_id] ?? null])
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    @endforeach
                </table>
            </div>

            {{-- Mobile --}}
            <ul class="md:hidden space-y-2">
                @foreach ($rows as $row)
                    @php $u = $users[$row->user_id] ?? null; @endphp
                    <li x-data="{ open: false }" class="bg-white rounded-2xl shadow-sm border border-gray-100 p-3">
                        <div class="min-w-0">
                            @if ($u)
                                <p class="font-semibold text-gray-900 truncate">{{ $u->name ?: $u->username }}</p>
                                <p class="text-xs text-gray-500 truncate">{{ $u->username }} · {{ $u->email }}</p>
                            @else
                                <p class="text-gray-500">#{{ $row->user_id }} (tài khoản không còn)</p>
                            @endif
                            <div class="mt-1.5">
                                @include('admin.credit-card-users._devices', ['list' => $devices[$row->user_id] ?? null])
                            </div>
                        </div>
                        <div class="mt-2 grid grid-cols-3 gap-2 text-center">
                            <div class="rounded-xl bg-gray-50 py-2">
                                <p class="text-base font-bold text-gray-900">{{ $fmt($row->tx_count) }}</p>
                                <p class="text-xs text-gray-500">giao dịch</p>
                            </div>
                            <button type="button" @click="open = ! open" :aria-expanded="open.toString()"
                                    class="rounded-xl py-2 border" :class="open ? 'bg-emerald-50 border-emerald-200' : 'bg-gray-50 border-transparent'">
                                <span class="block text-base font-bold text-emerald-700">{{ $fmt($row->cards) }} <span aria-hidden="true" class="text-xs" x-text="open ? '▲' : '▼'">▼</span></span>
                                <span class="block text-xs text-gray-500">thẻ{{ (int) $row->active_cards !== (int) $row->cards ? ' · '.$fmt($row->active_cards).' dùng' : '' }}</span>
                            </button>
                            <div class="rounded-xl bg-gray-50 py-2">
                                <p class="text-sm font-semibold text-gray-900 whitespace-nowrap">{{ $row->last_tx_at ? \Illuminate\Support\Carbon::parse($row->last_tx_at)->format('d/m/y') : '—' }}</p>
                                <p class="text-xs text-gray-500">nhập gần nhất</p>
                            </div>
                        </div>
                        <p class="mt-2 text-xs text-gray-600">
                            Nhập bằng giọng nói: <b class="text-gray-900">{{ $fmt($aiEntries[$row->user_id]->voice ?? 0) }}</b> lần
                            · hình ảnh: <b class="text-gray-900">{{ $fmt($aiEntries[$row->user_id]->image ?? 0) }}</b> lần
                        </p>
                        <dl class="mt-2 grid grid-cols-2 gap-x-3 gap-y-1 text-xs" data-testid="cc-users-mobile-money">
                            @foreach ($moneyCols as $key => [$field, $isMoney])
                                <div class="flex items-center justify-between gap-2 {{ $sort === $key ? 'font-semibold' : '' }}">
                                    <dt class="text-gray-500">{{ $sorts[$key] }}</dt>
                                    <dd class="whitespace-nowrap {{ $key === 'pending' ? 'text-amber-700' : ($key === 'cashback' ? 'text-emerald-700' : 'text-gray-900') }}">{{ $isMoney ? $money($row->{$field}) : $fmt($row->{$field}) }}</dd>
                                </div>
                            @endforeach
                        </dl>
                        <div x-show="open" x-cloak class="mt-2 rounded-xl bg-gray-50 px-3 py-1">
                            @include('admin.credit-card-users._cards', ['list' => $cards[$row->user_id] ?? null])
                        </div>
                        @if ($u && $canViewUser)
                            <a href="{{ route('admin.users.show', $u->id) }}" class="mt-2 flex items-center justify-center min-h-[44px] text-sm font-semibold text-emerald-700">Xem người dùng</a>
                        @endif
                    </li>
                @endforeach
            </ul>

            {{ $rows->links() }}
        @endif
    </div>
</x-app-layout>
