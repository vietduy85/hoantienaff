{{--
    Chuông thông báo cạnh avatar (PC + mobile giao diện 2). Danh sách $bellItems dựng ở đầu layouts/navigation.
    Số đỏ = số mục chưa đọc. Bấm một mục ⇒ mục đó đã đọc: mục "db" lưu trên máy chủ (notifications.read),
    mục "live" nhớ trong trình duyệt. Hiện 5 mục đầu, phần còn lại sau "Xem thêm".
    @param string $bellVariant 'pc' | 'mobile'
--}}
@php
    $bellIsPc = $bellVariant === 'pc';
    $bellTotal = count($bellItems);
    $bellLimit = 5;
    $bellInitialUnread = count($bellLiveIds) + count($bellDbUnread);
    $bellTones = [
        'warn' => ['bg-amber-50/60', 'bg-amber-100'],
        'card' => ['bg-sky-50/50', 'bg-sky-100'],
        'info' => ['bg-emerald-50/40', 'bg-emerald-100'],
    ];
@endphp
<div class="relative {{ $bellIsPc ? 'hidden sm:block' : 'sm:hidden' }}" data-testid="{{ $bellIsPc ? 'pc-bell' : 'mobile-bell' }}"
     x-data="{
        bellOpen: false,
        showAll: false,
        live: @js($bellLiveIds),
        dbUnread: @js($bellDbUnread),
        localRead: [],
        readUrl: @js(route('notifications.read', ['notification' => '__ID__'])),
        readAllUrl: @js(route('notifications.read-all')),
        token: @js(csrf_token()),
        init() { try { this.localRead = JSON.parse(localStorage.getItem('hx-bell-read') || '[]') || []; } catch (e) { this.localRead = []; } },
        isRead(id) { return id.charAt(0) === 'n' ? ! this.dbUnread.includes(id) : this.localRead.includes(id); },
        get unread() { return this.live.filter(id => ! this.localRead.includes(id)).length + this.dbUnread.length; },
        post(url) { try { fetch(url, { method: 'POST', keepalive: true, credentials: 'same-origin', headers: { 'X-CSRF-TOKEN': this.token, 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } }); } catch (e) {} },
        markRead(id) {
            if (id.charAt(0) === 'n') {
                if (! this.dbUnread.includes(id)) return;
                this.dbUnread = this.dbUnread.filter(x => x !== id);
                this.post(this.readUrl.replace('__ID__', id.slice(1)));
            } else {
                this.localRead = [...new Set([...this.localRead.filter(x => this.live.includes(x)), id])];
                try { localStorage.setItem('hx-bell-read', JSON.stringify(this.localRead)); } catch (e) {}
            }
        },
        markAll() {
            this.live.forEach(id => { if (! this.localRead.includes(id)) this.markRead(id); });
            if (this.dbUnread.length) { this.dbUnread = []; this.post(this.readAllUrl); }
        }
     }"
     @click.outside="bellOpen = false; showAll = false" @keydown.escape.window="bellOpen = false">
    <button type="button" @click="bellOpen = ! bellOpen" :aria-expanded="bellOpen ? 'true' : 'false'" aria-haspopup="true"
            :aria-label="'Thông báo' + (unread ? ' (' + unread + ' chưa đọc)' : '')"
            aria-label="Thông báo{{ $bellInitialUnread > 0 ? ' ('.$bellInitialUnread.' chưa đọc)' : '' }}"
            class="{{ $bellIsPc
                ? 'relative inline-flex h-10 w-10 items-center justify-center rounded-full text-white/90 hover:bg-white/10 hover:text-white transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-white/70'
                : 'relative inline-flex items-center justify-center w-11 h-11 text-gray-700' }}">
        @if ($bellIsPc)
            {!! $amSvg('bell', 22, 1.8) !!}
        @else
            <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M14.857 17.082a23.848 23.848 0 005.454-1.31A8.967 8.967 0 0118 9.75V9A6 6 0 006 9v.75a8.967 8.967 0 01-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 01-5.714 0m5.714 0a3 3 0 11-5.714 0"/></svg>
        @endif
        @if ($bellInitialUnread > 0)
            <span x-show="unread > 0" x-text="unread > 99 ? '99+' : unread" data-testid="bell-count"
                  class="absolute top-0.5 right-0 inline-flex h-5 min-w-[1.25rem] items-center justify-center rounded-full bg-red-500 px-1 text-[11px] font-bold leading-none text-white tabular-nums ring-2 {{ $bellIsPc ? 'ring-[#0a7040]' : 'ring-white' }}">{{ $bellInitialUnread > 99 ? '99+' : $bellInitialUnread }}</span>
        @endif
    </button>

    <div x-show="bellOpen" x-cloak x-transition.opacity.duration.150ms data-testid="bell-panel"
         class="{{ $bellIsPc ? 'absolute right-0 top-full mt-2 w-96' : 'fixed inset-x-3 top-14' }} z-50 overflow-hidden rounded-2xl border border-gray-200 bg-white text-left shadow-xl"
         style="display: none;">
        <div class="flex items-center justify-between gap-2 border-b border-gray-100 px-4 py-3">
            <p class="text-sm font-bold text-gray-900">Thông báo</p>
            <div class="flex items-center gap-1">
                <button type="button" x-show="unread > 0" @click="markAll()" class="rounded-lg px-2 py-1 text-xs font-semibold text-emerald-700 hover:bg-emerald-50">Đánh dấu đã đọc hết</button>
                <button type="button" @click="bellOpen = false" class="text-gray-400 hover:text-gray-600" aria-label="Đóng thông báo">
                    <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                </button>
            </div>
        </div>
        <div class="max-h-[70vh] overflow-y-auto overscroll-contain">
        @forelse ($bellItems as $item)
            @php [$bellUnreadBg, $bellIconBg] = $bellTones[$item['tone']] ?? $bellTones['info']; @endphp
            <a href="{{ $item['url'] ?: '#' }}" data-testid="bell-item" data-bell-id="{{ $item['id'] }}"
               @if ($loop->index >= $bellLimit) x-show="showAll" style="display: none;" @endif
               @if ($item['external']) target="_blank" rel="noopener noreferrer" @endif
               @click="markRead(@js($item['id'])){{ $item['url'] ? '' : '; $event.preventDefault()' }}"
               :class="isRead(@js($item['id'])) ? 'bg-white opacity-60' : '{{ $bellUnreadBg }}'"
               class="relative flex gap-3 border-b border-gray-100 px-4 py-3 last:border-b-0 hover:bg-gray-50">
                <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full {{ $bellIconBg }} text-lg" aria-hidden="true">{{ $item['icon'] }}</span>
                <span class="min-w-0 flex-1">
                    <span class="block text-sm font-semibold leading-snug text-gray-900">{{ $item['title'] }}</span>
                    @if ($item['body'])
                        <span class="mt-0.5 block text-[13px] leading-snug text-gray-600">{{ $item['body'] }}</span>
                    @endif
                    @if ($item['time'])
                        <span class="mt-1 block text-[11px] text-gray-400">{{ \Illuminate\Support\Carbon::parse($item['time'])->locale('vi')->diffForHumans() }}</span>
                    @endif
                </span>
                <span x-show="! isRead(@js($item['id']))" class="mt-1.5 h-2 w-2 shrink-0 rounded-full bg-red-500" aria-label="Chưa đọc"></span>
            </a>
        @empty
            <p class="px-4 py-6 text-center text-sm text-gray-500">Chưa có thông báo mới.</p>
        @endforelse
        </div>
        @if ($bellTotal > $bellLimit)
            <button type="button" @click="showAll = ! showAll" data-testid="bell-more"
                    class="block w-full border-t border-gray-100 py-2.5 text-center text-sm font-semibold text-emerald-700 hover:bg-emerald-50">
                <span x-show="! showAll">Xem thêm ({{ $bellTotal - $bellLimit }})</span>
                <span x-show="showAll" style="display: none;">Thu gọn</span>
            </button>
        @endif
        <p class="border-t border-gray-100 px-4 py-2 text-center text-[11px] text-gray-400">Thông báo tự xoá sau 30 ngày</p>
    </div>
</div>
