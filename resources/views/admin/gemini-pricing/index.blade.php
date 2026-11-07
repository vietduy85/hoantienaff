<x-app-layout>
    <x-slot name="header">
        <h2 class="font-bold text-2xl text-gray-800 leading-tight tracking-tight">
            {{ __('Chi phí AI (Gemini)') }}
        </h2>
    </x-slot>

    @php
        $vnd = fn ($n) => number_format((float) $n, 0, ',', '.').'đ';
        $vnd2 = fn ($n) => number_format((float) $n, 2, ',', '.').'đ';
        $kindLabel = ['audio' => 'Giọng nói', 'image' => 'Ảnh'];
    @endphp

    <div class="py-6 px-4 max-w-4xl mx-auto space-y-5">

        @if (session('success'))
            <div class="bg-emerald-50 border border-emerald-200 rounded-xl p-4 text-sm text-emerald-700">{{ session('success') }}</div>
        @endif

        @if ($errors->any())
            <div class="bg-red-50 border border-red-200 rounded-xl p-4 text-sm text-red-700">
                <ul class="list-disc ml-4 space-y-1">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        {{-- BẢNG GIÁ + HỆ SỐ --}}
        <form method="POST" action="{{ route('admin.gemini-pricing.update') }}"
              class="bg-white rounded-2xl shadow-sm border border-gray-100 p-6 space-y-4" data-testid="gemini-pricing-form">
            @csrf
            @method('PUT')

            <div>
                <h3 class="text-sm font-bold text-gray-800 uppercase tracking-wide">Bảng giá Gemini và hệ số tính phí</h3>
                <p class="text-xs text-gray-500 mt-1">
                    Nhập theo bảng giá hiện hành của Google (mặc định là giá lúc test, hãy đối chiếu lại). Đổi giá chỉ áp dụng cho
                    các lượt AI từ sau khi lưu; lịch sử đã chốt không đổi. Có thể gõ dấu phẩy (1,1) hoặc dấu chấm (1.1).
                </p>
            </div>

            <div class="grid sm:grid-cols-2 gap-4">
                @foreach ($fields as $key => $meta)
                    <div>
                        <label for="{{ $key }}" class="block text-sm font-semibold text-gray-700 mb-1">{{ $meta['label'] }}</label>
                        <input type="text" inputmode="decimal" name="{{ $key }}" id="{{ $key }}" required
                               value="{{ old($key, $settings[$key]) }}"
                               class="block w-full h-11 px-3.5 text-sm border-2 border-gray-200 rounded-xl focus:border-emerald-400 focus:ring-emerald-400 transition">
                        @if ($key === 'markup')
                            <p class="text-xs text-gray-500 mt-1">1,1 = tính khách gấp 1,1 lần chi phí thực của Gemini. Dưới 1 là bán lỗ.</p>
                        @endif
                    </div>
                @endforeach
            </div>

            @php $m = (float) ($settings['markup'] ?? 1); @endphp
            @if ($m < 1)
                <p class="text-xs text-amber-700 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2">Hệ số hiện tại nhỏ hơn 1: khách bị tính thấp hơn chi phí thực.</p>
            @endif

            <button type="submit" class="px-5 h-11 rounded-xl bg-emerald-500 hover:bg-emerald-600 text-white text-sm font-bold">Lưu bảng giá</button>
        </form>

        {{-- THỐNG KÊ --}}
        <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-6 space-y-4" data-testid="gemini-usage-report">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h3 class="text-sm font-bold text-gray-800 uppercase tracking-wide">Chi phí thực tế {{ $days }} ngày gần nhất</h3>
                <div class="flex gap-1 text-xs font-semibold">
                    @foreach ([7, 30, 90] as $d)
                        <a href="{{ route('admin.gemini-pricing.index', ['days' => $d]) }}"
                           class="px-3 py-1.5 rounded-lg border {{ $d === $days ? 'bg-emerald-500 text-white border-emerald-500' : 'bg-white text-gray-600 border-gray-200' }}">{{ $d }} ngày</a>
                    @endforeach
                </div>
            </div>

            <div class="grid grid-cols-2 sm:grid-cols-4 gap-3 text-sm">
                <div class="rounded-xl bg-gray-50 p-3"><div class="text-xs text-gray-500">Số lượt AI</div><div class="font-bold text-lg">{{ number_format((int) ($total->calls ?? 0), 0, ',', '.') }}</div></div>
                <div class="rounded-xl bg-gray-50 p-3"><div class="text-xs text-gray-500">Chi phí thực (Gemini)</div><div class="font-bold text-lg">{{ $vnd($total->cost_vnd ?? 0) }}</div></div>
                <div class="rounded-xl bg-emerald-50 p-3"><div class="text-xs text-gray-500">Tính khách</div><div class="font-bold text-lg text-emerald-700">{{ $vnd($total->charge_vnd ?? 0) }}</div></div>
                <div class="rounded-xl bg-gray-50 p-3"><div class="text-xs text-gray-500">Chênh lệch</div><div class="font-bold text-lg">{{ $vnd(((float) ($total->charge_vnd ?? 0)) - ((float) ($total->cost_vnd ?? 0))) }}</div></div>
            </div>

            <p class="text-xs text-gray-600" data-testid="gemini-settlement-summary">
                Toàn thời gian: đã trừ vào ví <strong>{{ $vnd($collected) }}</strong> · còn chờ quyết toán <strong>{{ $vnd2($uncollected) }}</strong>
                (tuần đang chạy, hoặc người dùng chưa đủ số dư khả dụng). Lệnh tuần: <code>php artisan gemini:settle-weekly --dry-run</code>.
            </p>

            <div class="overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead><tr class="text-left text-xs text-gray-500 border-b">
                        <th class="py-2 pr-3">Loại</th><th class="pr-3 text-right">Lượt</th><th class="pr-3 text-right">Giao dịch</th>
                        <th class="pr-3 text-right">Token vào</th><th class="pr-3 text-right">Token ra</th>
                        <th class="pr-3 text-right">Chi phí thực</th><th class="text-right">Tính khách</th>
                    </tr></thead>
                    <tbody>
                        @forelse ($byKind as $r)
                            <tr class="border-b border-gray-50">
                                <td class="py-2 pr-3 font-semibold">{{ $kindLabel[$r->kind] ?? $r->kind }}</td>
                                <td class="pr-3 text-right">{{ $r->calls }}</td>
                                <td class="pr-3 text-right">{{ $r->rows_total }}</td>
                                <td class="pr-3 text-right">{{ number_format((int) $r->tokens_in, 0, ',', '.') }}</td>
                                <td class="pr-3 text-right">{{ number_format((int) $r->tokens_out, 0, ',', '.') }}</td>
                                <td class="pr-3 text-right">{{ $vnd2($r->cost_vnd) }}</td>
                                <td class="text-right">{{ $vnd2($r->charge_vnd) }}</td>
                            </tr>
                            <tr><td colspan="7" class="pb-2 text-xs text-gray-500">Trung bình mỗi lượt: chi phí thực {{ $vnd2($r->cost_vnd / max(1, $r->calls)) }} · tính khách {{ $vnd2($r->charge_vnd / max(1, $r->calls)) }}</td></tr>
                        @empty
                            <tr><td colspan="7" class="py-4 text-center text-gray-400">Chưa có lượt AI nào trong khoảng này.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @if ($byDay->isNotEmpty())
                <div class="grid sm:grid-cols-2 gap-5">
                    <div>
                        <h4 class="text-xs font-bold text-gray-500 uppercase mb-2">Theo ngày</h4>
                        <table class="w-full text-sm">
                            @foreach ($byDay as $r)
                                <tr class="border-b border-gray-50"><td class="py-1.5">{{ \Carbon\Carbon::parse($r->day)->format('d/m/Y') }}</td><td class="text-right">{{ $r->calls }} lượt</td><td class="text-right">{{ $vnd2($r->cost_vnd) }}</td><td class="text-right text-emerald-700">{{ $vnd2($r->charge_vnd) }}</td></tr>
                            @endforeach
                        </table>
                    </div>
                    <div>
                        <h4 class="text-xs font-bold text-gray-500 uppercase mb-2">Người dùng dùng nhiều nhất</h4>
                        <table class="w-full text-sm">
                            @foreach ($topUsers as $r)
                                <tr class="border-b border-gray-50"><td class="py-1.5">{{ $r->user_name ?? ('#'.$r->user_id) }}</td><td class="text-right">{{ $r->calls }} lượt</td><td class="text-right text-emerald-700">{{ $vnd2($r->charge_vnd) }}</td></tr>
                            @endforeach
                        </table>
                    </div>
                </div>
            @endif
        </div>
    </div>
</x-app-layout>
