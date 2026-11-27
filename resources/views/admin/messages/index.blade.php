@php
    $oldUserIds = collect(old('user_ids', []))->filter(fn ($id) => is_numeric($id))->map(fn ($id) => (int) $id)->take(500)->values();
    $oldUsers = $oldUserIds->isEmpty() ? [] : \App\Models\User::query()->whereIn('id', $oldUserIds)->get(['id', 'name', 'email'])
        ->map(fn ($u) => ['id' => $u->id, 'name' => (string) $u->name, 'sub' => (string) $u->email])->values()->all();
    $audienceLabel = fn (\App\Models\AdminMessage $m) => match ($m->audience) {
        'all' => 'Tất cả',
        'segment' => $segments[$m->segment] ?? $m->segment,
        default => 'Chọn từng người',
    };
    $initial = [
        'audience' => old('audience', 'all'),
        'segment' => old('segment', array_key_first($segments)),
        'title' => old('title', ''),
        'body' => old('body', ''),
        'url' => old('url', ''),
        'icon' => old('icon', ''),
        'push' => (bool) old('push', false),
        'users' => $oldUsers,
        'total' => $totalUsers,
        'counts' => $segmentCounts,
        'searchUrl' => route('admin.messages.search-users'),
    ];
    // Số in sẵn từ máy chủ (trước khi Alpine chạy) — cùng công thức với count() ở JS.
    $initialCount = match ($initial['audience']) {
        'segment' => $segmentCounts[$initial['segment']] ?? 0,
        'users' => count($oldUsers),
        default => $totalUsers,
    };
    $initialCountText = number_format($initialCount, 0, ',', '.').' người';
@endphp
<x-app-layout>
    <x-slot name="header">
        <h2 class="font-bold text-2xl text-gray-800 leading-tight tracking-tight">Gửi tin nhắn</h2>
        <p class="mt-1 text-sm text-gray-500">Tin hiện ở chuông thông báo của người nhận; có thể đẩy thêm lên điện thoại.</p>
    </x-slot>

    <div class="py-6 px-4 max-w-6xl mx-auto space-y-6 pb-40 sm:pb-10" x-data="adminMessage(@js($initial))">
        @if (session('success'))
            <div class="bg-emerald-50 border border-emerald-200 rounded-xl p-4 text-sm text-emerald-800" data-testid="message-success">{{ session('success') }}</div>
        @endif
        @if ($errors->any())
            <div class="bg-red-50 border border-red-200 rounded-xl p-4 text-sm text-red-700" data-testid="message-errors">
                @foreach ($errors->all() as $error)<div>{{ $error }}</div>@endforeach
            </div>
        @endif

        <form method="POST" action="{{ route('admin.messages.store') }}" x-ref="form" @submit="confirmSend($event)"
              class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_360px]" data-testid="message-form">
            @csrf

            {{-- Cột soạn tin --}}
            <div class="bg-white rounded-2xl border border-gray-200 p-4 sm:p-6 space-y-6">
                {{-- 1. Người nhận --}}
                <section class="space-y-3">
                    <h3 class="text-sm font-semibold text-gray-900">1. Người nhận</h3>
                    <div class="grid grid-cols-3 gap-2" role="radiogroup">
                        @foreach (['all' => 'Tất cả', 'segment' => 'Một nhóm', 'users' => 'Từng người'] as $value => $label)
                            <label class="flex min-h-[44px] cursor-pointer items-center justify-center rounded-xl border px-2 text-sm font-medium text-center transition-colors"
                                   :class="audience === '{{ $value }}' ? 'border-emerald-600 bg-emerald-50 text-emerald-800' : 'border-gray-200 text-gray-700 hover:bg-gray-50'">
                                <input type="radio" name="audience" value="{{ $value }}" x-model="audience" class="sr-only">
                                {{ $label }}
                            </label>
                        @endforeach
                    </div>

                    <div x-show="audience === 'segment'" x-cloak>
                        <label for="segment" class="sr-only">Nhóm người nhận</label>
                        <select id="segment" name="segment" x-model="segment" :disabled="audience !== 'segment'"
                                class="w-full min-h-[44px] rounded-xl border-gray-300 text-sm focus:border-emerald-600 focus:ring-emerald-600">
                            @foreach ($segments as $key => $label)
                                <option value="{{ $key }}">{{ $label }} ({{ number_format($segmentCounts[$key] ?? 0, 0, ',', '.') }})</option>
                            @endforeach
                        </select>
                    </div>

                    <div x-show="audience === 'users'" x-cloak class="space-y-2">
                        <div class="relative">
                            <label for="user-search" class="sr-only">Tìm người dùng</label>
                            <input id="user-search" type="search" x-model="q" @input.debounce.300ms="search()" @keydown.enter.prevent="pickFirst()"
                                   placeholder="Tìm theo tên, email, username hoặc ID…" autocomplete="off"
                                   class="w-full min-h-[44px] rounded-xl border-gray-300 text-sm focus:border-emerald-600 focus:ring-emerald-600" data-testid="user-search">
                            <div x-show="results.length" x-cloak @click.outside="results = []"
                                 class="absolute z-20 mt-1 w-full overflow-hidden rounded-xl border border-gray-200 bg-white shadow-lg">
                                <template x-for="u in results" :key="u.id">
                                    <button type="button" @click="add(u)" class="flex w-full min-h-[44px] flex-col items-start px-3 py-2 text-left hover:bg-gray-50">
                                        <span class="text-sm font-medium text-gray-900" x-text="u.name"></span>
                                        <span class="text-xs text-gray-500" x-text="'#' + u.id + ' · ' + u.sub"></span>
                                    </button>
                                </template>
                            </div>
                            <p x-show="q.length >= 2 && searched && !results.length" x-cloak class="mt-1 text-xs text-gray-500">Không tìm thấy người dùng nào.</p>
                        </div>
                        <div class="flex flex-wrap gap-2" data-testid="picked-users">
                            <template x-for="u in users" :key="u.id">
                                <span class="inline-flex items-center gap-1 rounded-full bg-gray-100 py-1 pl-3 pr-1 text-sm text-gray-800">
                                    <span x-text="u.name || ('#' + u.id)"></span>
                                    <input type="hidden" name="user_ids[]" :value="u.id" :disabled="audience !== 'users'">
                                    <button type="button" @click="remove(u.id)" class="flex h-7 w-7 items-center justify-center rounded-full text-gray-500 hover:bg-gray-200" :aria-label="'Bỏ ' + u.name">×</button>
                                </span>
                            </template>
                        </div>
                    </div>

                    <p class="text-sm text-gray-600">Sẽ gửi tới <b class="text-gray-900 whitespace-nowrap" x-text="fmt(count()) + ' người'" data-testid="recipient-count">{{ $initialCountText }}</b></p>
                </section>

                {{-- 2. Nội dung --}}
                <section class="space-y-3 border-t border-gray-100 pt-6">
                    <h3 class="text-sm font-semibold text-gray-900">2. Nội dung</h3>
                    <div class="grid grid-cols-[72px_minmax(0,1fr)] gap-2">
                        <div>
                            <label for="icon" class="block text-xs font-medium text-gray-600 mb-1">Biểu tượng</label>
                            <input id="icon" name="icon" x-model="icon" maxlength="8" placeholder="📩"
                                   class="w-full min-h-[44px] rounded-xl border-gray-300 text-center text-lg focus:border-emerald-600 focus:ring-emerald-600">
                        </div>
                        <div>
                            <label for="title" class="block text-xs font-medium text-gray-600 mb-1">Tiêu đề <span class="text-red-600">*</span></label>
                            <input id="title" name="title" x-model="title" maxlength="200" required
                                   placeholder="VD: Shopee hoàn tiền x2 hôm nay"
                                   class="w-full min-h-[44px] rounded-xl border-gray-300 text-sm focus:border-emerald-600 focus:ring-emerald-600">
                        </div>
                    </div>
                    <div>
                        <div class="flex justify-between text-xs mb-1">
                            <label for="body" class="font-medium text-gray-600">Nội dung</label>
                            <span class="text-gray-400" x-text="body.length + '/1000'"></span>
                        </div>
                        <textarea id="body" name="body" x-model="body" maxlength="1000" rows="4"
                                  placeholder="Nội dung chi tiết (không bắt buộc)"
                                  class="w-full rounded-xl border-gray-300 text-sm focus:border-emerald-600 focus:ring-emerald-600"></textarea>
                    </div>
                    <div>
                        <label for="url" class="block text-xs font-medium text-gray-600 mb-1">Link khi bấm vào (không bắt buộc)</label>
                        <input id="url" name="url" x-model="url" maxlength="500" placeholder="/thetindung hoặc https://…"
                               class="w-full min-h-[44px] rounded-xl border-gray-300 text-sm focus:border-emerald-600 focus:ring-emerald-600">
                        <p class="mt-1 text-xs text-gray-500">Trang trong web bắt đầu bằng "/". Link ngoài sẽ mở tab mới.</p>
                    </div>
                    <label class="flex min-h-[44px] cursor-pointer items-start gap-3 rounded-xl border border-gray-200 p-3">
                        <input type="hidden" name="push" value="0">
                        <input type="checkbox" name="push" value="1" x-model="push" class="mt-0.5 rounded border-gray-300 text-emerald-600 focus:ring-emerald-600">
                        <span class="text-sm">
                            <span class="font-medium text-gray-900">Đẩy lên điện thoại</span>
                            <span class="block text-xs text-gray-500">Chỉ tới người đã bật thông báo ({{ number_format($segmentCounts['push_users'] ?? 0, 0, ',', '.') }} người trên toàn hệ thống). Push đã gửi thì không thu hồi được.</span>
                        </span>
                    </label>
                </section>

                <div class="flex flex-col-reverse gap-2 border-t border-gray-100 pt-6 sm:flex-row sm:justify-end">
                    <button type="submit" formaction="{{ route('admin.messages.test') }}" formnovalidate @click="testing = true"
                            class="min-h-[44px] rounded-xl border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 hover:bg-gray-50" data-testid="message-test">
                        Gửi thử cho tôi
                    </button>
                    <button type="submit" @click="testing = false" :disabled="!title.trim() || count() === 0"
                            class="min-h-[44px] rounded-xl bg-emerald-700 px-5 text-sm font-semibold text-white hover:bg-emerald-800 disabled:cursor-not-allowed disabled:opacity-50" data-testid="message-send">
                        <span x-text="'Gửi tới ' + fmt(count()) + ' người'">Gửi tới {{ $initialCountText }}</span>
                    </button>
                </div>
            </div>

            {{-- Cột xem trước --}}
            <aside class="space-y-3 lg:sticky lg:top-24 lg:self-start">
                <h3 class="text-sm font-semibold text-gray-900">Xem trước</h3>
                <div class="rounded-2xl border border-gray-200 bg-white">
                    <div class="border-b border-gray-100 px-4 py-2 text-xs font-medium text-gray-500">Chuông thông báo</div>
                    <div class="flex gap-3 bg-emerald-50/40 px-4 py-3">
                        <span class="text-xl leading-none shrink-0" x-text="icon.trim() || '{{ \App\Models\AdminMessage::DEFAULT_ICON }}'"></span>
                        <span class="min-w-0">
                            <span class="block text-sm font-semibold leading-snug text-gray-900 break-words" x-text="title.trim() || 'Tiêu đề tin nhắn'"></span>
                            <span x-show="body.trim()" class="mt-0.5 block whitespace-pre-line text-[13px] leading-snug text-gray-600 break-words" x-text="body"></span>
                            <span class="mt-1 block text-xs text-gray-400">Vừa xong</span>
                        </span>
                    </div>
                </div>
                <div x-show="push" x-cloak class="rounded-2xl bg-gray-900 p-3 text-white">
                    <div class="text-[11px] text-gray-400">Thông báo trên điện thoại</div>
                    <div class="mt-1 text-sm font-semibold break-words" x-text="title.trim() || 'Tiêu đề tin nhắn'"></div>
                    <div class="text-[13px] text-gray-300 line-clamp-2 break-words" x-text="body"></div>
                </div>
            </aside>
        </form>

        {{-- Lịch sử --}}
        <section class="space-y-3" data-testid="message-history">
            <h3 class="text-base font-semibold text-gray-900">Đã gửi</h3>
            @forelse ($history as $m)
                @php
                    $read = $readCounts[$m->id] ?? 0;
                    $pct = $m->recipient_count > 0 ? (int) round($read * 100 / $m->recipient_count) : 0;
                @endphp
                <div class="rounded-2xl border border-gray-200 bg-white p-4 {{ $m->isRevoked() ? 'opacity-60' : '' }}" data-testid="message-row">
                    <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                        <div class="flex min-w-0 gap-3">
                            <span class="text-xl leading-none shrink-0">{{ $m->icon ?: \App\Models\AdminMessage::DEFAULT_ICON }}</span>
                            <div class="min-w-0">
                                <div class="text-sm font-semibold text-gray-900 break-words">{{ $m->title }}</div>
                                @if ($m->body)
                                    <div class="mt-0.5 text-[13px] text-gray-600 line-clamp-2 break-words">{{ $m->body }}</div>
                                @endif
                                <div class="mt-2 flex flex-wrap gap-x-3 gap-y-1 text-xs text-gray-500">
                                    <span class="whitespace-nowrap">{{ $m->created_at->format('d/m/Y H:i') }}</span>
                                    <span class="whitespace-nowrap">{{ $audienceLabel($m) }}</span>
                                    @if ($m->creator)<span class="whitespace-nowrap">bởi {{ $m->creator->name }}</span>@endif
                                    @if ($m->url)<span class="truncate max-w-[16rem]" title="{{ $m->url }}">{{ $m->url }}</span>@endif
                                </div>
                            </div>
                        </div>
                        <div class="flex shrink-0 items-center gap-3 sm:flex-col sm:items-end">
                            @if ($m->isRevoked())
                                <span class="whitespace-nowrap rounded-full bg-gray-100 px-2.5 py-0.5 text-xs font-medium text-gray-700">Đã thu hồi {{ $m->revoked_at->format('d/m H:i') }}</span>
                            @else
                                <span class="whitespace-nowrap text-sm text-gray-700"><b class="text-gray-900">{{ number_format($m->recipient_count, 0, ',', '.') }}</b> người nhận</span>
                                <span class="whitespace-nowrap text-xs text-gray-500">Đã đọc {{ number_format($read, 0, ',', '.') }} ({{ $pct }}%)@if ($m->push) · push {{ $m->push_sent }} thiết bị @endif</span>
                                <form method="POST" action="{{ route('admin.messages.revoke', $m) }}"
                                      onsubmit="return confirm('Thu hồi tin này khỏi chuông của {{ $m->recipient_count }} người?')">
                                    @csrf
                                    <button type="submit" class="min-h-[36px] rounded-lg px-3 text-xs font-medium text-red-700 hover:bg-red-50" data-testid="message-revoke">Thu hồi</button>
                                </form>
                            @endif
                        </div>
                    </div>
                </div>
            @empty
                <div class="rounded-2xl border border-gray-200 bg-white p-8 text-center text-sm text-gray-500">Chưa gửi tin nào.</div>
            @endforelse
            <div>{{ $history->links() }}</div>
            <p class="text-xs text-gray-500">Tin ở chuông tự xoá sau {{ \App\Models\UserNotification::KEEP_DAYS }} ngày, nên số "đã đọc" chỉ đếm được trong thời gian đó.</p>
        </section>
    </div>

    <script>
        function adminMessage(init) {
            return {
                ...init,
                q: '', results: [], searched: false, testing: false,
                fmt(n) { return new Intl.NumberFormat('vi-VN').format(n); },
                count() {
                    if (this.audience === 'all') return this.total;
                    if (this.audience === 'segment') return this.counts[this.segment] ?? 0;
                    return this.users.length;
                },
                async search() {
                    const q = this.q.trim();
                    if (q.length < 2 && !/^\d+$/.test(q)) { this.results = []; this.searched = false; return; }
                    try {
                        const res = await fetch(this.searchUrl + '?q=' + encodeURIComponent(q), { headers: { 'Accept': 'application/json' } });
                        const data = await res.json();
                        this.results = (data.users || []).filter(u => !this.users.some(p => p.id === u.id));
                    } catch (e) { this.results = []; }
                    this.searched = true;
                },
                pickFirst() { if (this.results.length) this.add(this.results[0]); },
                add(u) {
                    if (!this.users.some(p => p.id === u.id)) this.users.push(u);
                    this.q = ''; this.results = []; this.searched = false;
                },
                remove(id) { this.users = this.users.filter(u => u.id !== id); },
                confirmSend(e) {
                    if (this.testing) return;
                    const n = this.count();
                    const msg = 'Gửi tin "' + this.title.trim() + '" tới ' + this.fmt(n) + ' người'
                        + (this.push ? ' (kèm thông báo điện thoại)' : '') + '?';
                    if (!confirm(msg)) e.preventDefault();
                },
            };
        }
    </script>
</x-app-layout>
