<x-app-layout>
    <x-slot name="header">
        <div class="min-w-0">
            <h2 class="font-bold text-2xl text-gray-800 leading-tight tracking-tight">🔄 Đồng bộ dữ liệu RCGV</h2>
            <p class="text-sm text-gray-500 mt-0.5">
                Quét thủ công rcgv.vn (đã được admin RCGV đồng ý) vào bảng tạm để xem và đối chiếu.
                Dữ liệu <strong>không tự ghi</strong> vào chính sách hoàn tiền. MCC chỉ được thêm mới/bổ sung khi bạn bấm áp.
            </p>
        </div>
    </x-slot>

    @php
        $canManage = auth()->user()?->can('credit-cards.manage');
        $kind = $filters['kind'];
        $labels = ['pending' => 'Chờ quét', 'new' => 'Mới', 'changed' => 'Có thay đổi', 'unchanged' => 'Không đổi', 'applied' => 'Đã áp', 'ignored' => 'Bỏ qua', 'error' => 'Lỗi'];
        $badge = ['pending' => 'bg-gray-100 text-gray-600', 'new' => 'bg-emerald-100 text-emerald-700', 'changed' => 'bg-amber-100 text-amber-700', 'unchanged' => 'bg-gray-100 text-gray-500', 'applied' => 'bg-sky-100 text-sky-700', 'ignored' => 'bg-gray-100 text-gray-400', 'error' => 'bg-rose-100 text-rose-700'];
        $pendingTotal = ($counts['mcc']['pending'] ?? 0) + ($counts['card']['pending'] ?? 0);
    @endphp

    <div class="py-6 px-4 max-w-6xl mx-auto space-y-4">
        @if (session('status'))
            <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-700">{{ session('status') }}</div>
        @endif
        @if ($errors->any())
            <div class="rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-700">
                @foreach ($errors->all() as $message)<p>{{ $message }}</p>@endforeach
            </div>
        @endif

        @if ($canManage)
            @php($isRunning = ($run['status'] ?? '') === 'running')
            <div class="rounded-2xl border border-gray-100 bg-white p-4 shadow-sm space-y-3" id="rcgv-panel">
                <p class="text-sm font-semibold text-gray-700">Chạy nền: lấy danh sách → quét MCC trước → quét bài thẻ → báo bạn khi xong</p>
                <div class="flex flex-wrap gap-2 items-center">
                    <form method="POST" action="{{ route('admin.credit-card.rcgv-sync.start') }}" id="rcgv-start-form" @if ($isRunning) hidden @endif>@csrf
                        <button class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium rounded-xl">▶ Chạy nền (<span id="rcgv-pending">{{ $pendingTotal }}</span> trang chờ)</button>
                    </form>
                    <form method="POST" action="{{ route('admin.credit-card.rcgv-sync.stop') }}" id="rcgv-stop-form" @if (! $isRunning) hidden @endif>@csrf
                        <button class="px-4 py-2 bg-rose-600 hover:bg-rose-700 text-white text-sm font-medium rounded-xl">⏹ Dừng</button>
                    </form>
                    <form method="POST" action="{{ route('admin.credit-card.rcgv-sync.rescan') }}"
                        onsubmit="return confirm('Quét lại toàn bộ trang chưa áp/bỏ qua?')">@csrf
                        <button class="px-4 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 text-sm font-medium rounded-xl">Quét lại để tìm thay đổi</button>
                    </form>
                    <form method="POST" action="{{ route('admin.credit-card.rcgv-sync.sync-merchants') }}">@csrf
                        <button class="px-4 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 text-sm font-medium rounded-xl">Cập nhật bảng merchant ↔ MCC</button>
                    </form>
                    <a href="{{ route('admin.credit-card.rcgv-sync.report') }}" class="px-4 py-2 bg-gray-800 hover:bg-gray-900 text-white text-sm font-medium rounded-xl">📊 Báo cáo đối chiếu</a>
                </div>
                <p id="rcgv-run-msg" class="text-sm {{ ($run['status'] ?? '') === 'failed' ? 'text-rose-600' : 'text-gray-600' }}">
                    @switch($run['status'] ?? 'idle')
                        @case('running') ⏳ {{ $run['message'] ?? 'Đang chạy…' }} @break
                        @case('done') ✅ {{ $run['summary'] ?? 'Hoàn tất.' }} @break
                        @case('stopped') ⏹ {{ $run['message'] ?? 'Đã dừng.' }} @break
                        @case('failed') ⚠️ {{ $run['message'] ?? 'Lỗi.' }} @break
                        @case('interrupted') ⚠️ Lượt quét trước bị ngắt giữa chừng (tắt máy/khởi động lại web?). Bấm "Chạy nền" để quét tiếp phần còn lại. @break
                        @default Chưa chạy lần nào.
                    @endswitch
                </p>
                <p class="text-xs text-gray-400">Chạy bằng tiến trình riêng, mỗi trang cách ~1 giây; có thể đóng trang. Xong sẽ có thông báo đẩy tới thiết bị admin đã bật thông báo.</p>
            </div>
        @endif

        <div class="flex flex-wrap gap-2">
            @foreach (['mcc' => 'Mã MCC', 'card' => 'Bài thẻ'] as $k => $name)
                <a href="{{ route('admin.credit-card.rcgv-sync.index', ['kind' => $k]) }}"
                    class="px-4 py-2 rounded-xl text-sm font-medium {{ $kind === $k ? 'bg-emerald-600 text-white' : 'bg-white border border-gray-200 text-gray-700' }}">
                    {{ $name }} ({{ number_format(collect($counts[$k] ?? [])->sum(), 0, ',', '.') }})
                </a>
            @endforeach
            @foreach ($labels as $s => $name)
                @if (($counts[$kind][$s] ?? 0) > 0)
                    <a href="{{ route('admin.credit-card.rcgv-sync.index', ['kind' => $kind, 'status' => $s]) }}"
                        class="px-3 py-2 rounded-xl text-xs font-medium {{ $badge[$s] }}">{{ $name }}: {{ $counts[$kind][$s] }}</a>
                @endif
            @endforeach
        </div>

        <form method="GET" action="{{ route('admin.credit-card.rcgv-sync.index') }}" class="flex gap-2">
            <input type="hidden" name="kind" value="{{ $kind }}">
            @if ($filters['status'] !== '')<input type="hidden" name="status" value="{{ $filters['status'] }}">@endif
            <input name="q" value="{{ $filters['q'] }}" placeholder="Tìm theo tên / mã MCC"
                class="flex-1 rounded-xl border-gray-200 text-sm">
            <button class="px-4 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 text-sm font-medium rounded-xl">Tìm</button>
        </form>

        <form method="POST" action="{{ route('admin.credit-card.rcgv-sync.apply-mcc') }}" id="rcgv-list-form">@csrf
            @if ($canManage && $kind === 'mcc')
                <div class="flex flex-wrap gap-2 mb-2">
                    <button type="submit" class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium rounded-xl"
                        onclick="return confirm('Áp các MCC đã tick? Chỉ thêm mã mới / điền ô trống / bổ sung merchant, không ghi đè.')">Áp MCC đã chọn</button>
                    <button type="submit" formaction="{{ route('admin.credit-card.rcgv-sync.ignore') }}"
                        class="px-4 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 text-sm font-medium rounded-xl">Bỏ qua mục đã chọn</button>
                </div>
            @endif

            <div class="rounded-2xl border border-gray-100 bg-white shadow-sm overflow-x-auto">
                @if ($kind === 'mcc')
                    <table class="min-w-full text-sm" data-testid="rcgv-mcc-table">
                        <thead class="bg-gray-50 text-xs text-gray-500"><tr>
                            <th class="p-3 w-8"><input type="checkbox" onclick="document.querySelectorAll('.rcgv-chk').forEach(c=>c.checked=this.checked)"></th>
                            <th class="p-3 text-left">MCC</th><th class="p-3 text-left">Tên (RCGV)</th>
                            <th class="p-3 text-left">Hiện có trong hệ thống</th><th class="p-3 text-left">Merchant (RCGV)</th><th class="p-3">Trạng thái</th>
                        </tr></thead>
                        <tbody class="divide-y divide-gray-50">
                        @forelse ($pages as $p)
                            @php($cur = $existing[$p->mcc] ?? null)
                            <tr>
                                <td class="p-3">@if (in_array($p->status, ['new','changed','unchanged']))<input type="checkbox" class="rcgv-chk" name="ids[]" value="{{ $p->id }}">@endif</td>
                                <td class="p-3 font-mono font-semibold"><a href="{{ $p->url }}" target="_blank" rel="noopener noreferrer" class="text-emerald-700 underline">{{ $p->mcc }}</a></td>
                                <td class="p-3">{{ $p->parsed['name'] ?? '—' }}</td>
                                <td class="p-3 text-gray-600">{!! $cur ? e($cur->description_vi ?: '(chưa có mô tả)') : '<span class="text-emerald-700">Chưa có — sẽ thêm mới</span>' !!}</td>
                                <td class="p-3 text-xs text-gray-500">{{ implode(', ', $p->parsed['merchants'] ?? []) }}</td>
                                <td class="p-3 text-center"><span class="px-2 py-1 rounded-lg text-xs {{ $badge[$p->status] ?? '' }}" @if($p->error) title="{{ $p->error }}" @endif>{{ $labels[$p->status] ?? $p->status }}</span></td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="p-6 text-center text-gray-400">Chưa có dữ liệu. Bấm "① Lấy danh sách từ sitemap".</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                @else
                    <table class="min-w-full text-sm" data-testid="rcgv-card-table">
                        <thead class="bg-gray-50 text-xs text-gray-500"><tr>
                            <th class="p-3 text-left">Thẻ</th><th class="p-3 text-left">Phí thường niên</th><th class="p-3 text-left">Hoàn tối đa</th>
                            <th class="p-3 text-left">Phí ngoại tệ</th><th class="p-3 text-left">MCC nêu trong bài</th><th class="p-3">Trạng thái</th>
                        </tr></thead>
                        <tbody class="divide-y divide-gray-50">
                        @forelse ($pages as $p)
                            @php($f = $p->parsed['facts'] ?? [])
                            <tr>
                                <td class="p-3"><a href="{{ $p->url }}" target="_blank" rel="noopener noreferrer" class="text-emerald-700 underline">{{ $p->title ?: $p->slug }}</a></td>
                                <td class="p-3">{{ $f['Phí thường niên'] ?? '—' }}</td>
                                <td class="p-3">{{ $f['Mức hoàn tối đa'] ?? '—' }}</td>
                                <td class="p-3">{{ $f['Phí ngoại tệ'] ?? '—' }}</td>
                                <td class="p-3 font-mono text-xs">{{ implode(', ', $p->parsed['mcc_codes'] ?? []) }}</td>
                                <td class="p-3 text-center"><span class="px-2 py-1 rounded-lg text-xs {{ $badge[$p->status] ?? '' }}" @if($p->error) title="{{ $p->error }}" @endif>{{ $labels[$p->status] ?? $p->status }}</span></td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="p-6 text-center text-gray-400">Chưa có dữ liệu. Bấm "① Lấy danh sách từ sitemap".</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                    <p class="p-3 text-xs text-gray-400">Dữ liệu thẻ chỉ để tham khảo/đối chiếu với nguồn chính thức của ngân hàng; không tự áp vào chính sách hoàn tiền.</p>
                @endif
            </div>
        </form>

        {{ $pages->links() }}
    </div>

    @if ($canManage)
        <script>
            (function () {
                var panel = document.getElementById("rcgv-panel");
                if (!panel) return;
                var msg = document.getElementById("rcgv-run-msg");
                var startF = document.getElementById("rcgv-start-form");
                var stopF = document.getElementById("rcgv-stop-form");
                var pending = document.getElementById("rcgv-pending");
                var url = @json(route("admin.credit-card.rcgv-sync.status"));
                var wasRunning = {{ $isRunning ? "true" : "false" }};

                function tick() {
                    fetch(url, {headers: {"Accept": "application/json"}}).then(function (r) { return r.ok ? r.json() : null; }).then(function (j) {
                        if (!j) return;
                        var running = j.status === "running";
                        startF.hidden = running; stopF.hidden = !running;
                        pending.textContent = (j.pending_mcc || 0) + (j.pending_card || 0);
                        if (running) { msg.textContent = "⏳ " + (j.message || "Đang chạy…"); }
                        if (wasRunning && !running) { location.reload(); return; }
                        wasRunning = running;
                    }).catch(function () {});
                }
                setInterval(tick, 5000);
            })();
        </script>
    @endif
</x-app-layout>
