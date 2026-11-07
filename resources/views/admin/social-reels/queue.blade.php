<x-app-layout>
    <x-slot name="header">
        <h2 class="font-bold text-2xl text-gray-800 leading-tight tracking-tight">
            📝 {{ __('Hàng chờ comment Reels') }}
        </h2>
    </x-slot>

    <div class="py-6 px-4 max-w-4xl mx-auto space-y-4"
         x-data="{ copied: null }"
         x-init="try { localStorage.setItem('reelQueueSeen', '{{ $stats['latest_id'] }}') } catch (e) {}">
        @if (session('success'))
            <div class="bg-emerald-50 border border-emerald-200 rounded-xl p-4 text-sm text-emerald-700">{{ session('success') }}</div>
        @endif
        @if (session('error'))
            <div class="bg-red-50 border border-red-200 rounded-xl p-4 text-sm text-red-700">{{ session('error') }}</div>
        @endif

        <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-4 text-sm space-y-1.5" data-testid="queue-summary">
            <p>Đang chờ đăng: <b class="text-orange-600">{{ $stats['count'] }}</b> link, gộp thành <b>{{ $batches->count() }}</b> comment.</p>
            <p class="text-gray-500">Cách làm: bấm <b>Sao chép</b> → <b>Mở Reels</b> → chọn bình luận dưới tên Page → dán và đăng → quay lại bấm <b>Đã đăng</b>.
                Link trùng (cùng người, cùng sản phẩm) đã được bỏ qua tự động.</p>
            <p><a href="{{ route('admin.social-reels.index') }}" class="text-emerald-700 font-semibold hover:underline">← Về Kho Reels</a></p>
        </div>

        @forelse ($batches as $i => $batch)
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-4 space-y-3" data-testid="queue-batch">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="min-w-0">
                        <p class="font-semibold text-gray-800">
                            🎬 {{ $batch['reel']?->title ?: 'Reels #'.($batch['reel']?->id ?? '?') }}
                            <span class="ml-1 text-xs font-medium text-orange-600 bg-orange-50 rounded-full px-2 py-0.5">{{ $batch['items']->count() }} sản phẩm</span>
                        </p>
                        @if ($batch['reel'] && ! $batch['reel']->is_active)
                            <p class="text-xs text-amber-700">Reels này đang tạm dừng.</p>
                        @endif
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <button type="button"
                                @click="navigator.clipboard.writeText($refs.msg{{ $i }}.value).then(() => { copied = {{ $i }}; setTimeout(() => { if (copied === {{ $i }}) copied = null }, 2000) })"
                                class="px-3 py-2 rounded-xl bg-emerald-600 text-white text-sm font-semibold hover:bg-emerald-700">
                            <span x-text="copied === {{ $i }} ? '✅ Đã chép' : '📋 Sao chép'"></span>
                        </button>
                        @if ($batch['reel'])
                            <a href="{{ $batch['reel']->permalink }}" target="_blank" rel="noopener noreferrer"
                               class="px-3 py-2 rounded-xl bg-blue-600 text-white text-sm font-semibold hover:bg-blue-700">🎬 Mở Reels</a>
                        @endif
                        <form method="POST" action="{{ route('admin.social-reels.queue-posted') }}"
                              onsubmit="return confirm('Xác nhận đã đăng comment này lên Reels?')">
                            @csrf
                            @foreach ($batch['items'] as $item)
                                <input type="hidden" name="ids[]" value="{{ $item->id }}">
                            @endforeach
                            <button type="submit" class="px-3 py-2 rounded-xl bg-orange-500 text-white text-sm font-semibold hover:bg-orange-600" data-testid="queue-posted">✔️ Đã đăng</button>
                        </form>
                    </div>
                </div>

                <textarea x-ref="msg{{ $i }}" readonly rows="{{ min(16, 4 + $batch['items']->count() * 3) }}"
                          class="w-full rounded-xl border-gray-200 bg-gray-50 text-sm font-mono">{{ $batch['message'] }}</textarea>

                <ul class="text-xs text-gray-500 space-y-0.5">
                    @foreach ($batch['items'] as $item)
                        <li>• {{ $item->user?->name ?? 'User #'.$item->user_id }} — {{ \Illuminate\Support\Str::limit((string) $item->linkRequest?->product_name, 60) }} · {{ $item->created_at?->format('d/m H:i') }}</li>
                    @endforeach
                </ul>
            </div>
        @empty
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-6 text-center text-sm text-gray-500" data-testid="queue-empty">
                🎉 Không có link nào đang chờ đăng.
            </div>
        @endforelse
    </div>
</x-app-layout>
