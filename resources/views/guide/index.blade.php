@php
    // Màu theo module (class viết đủ để Tailwind quét được). Thêm module mới ở GuideController::$modules rồi thêm một dòng ở đây.
    $moduleStyle = [
        'aff' => [
            'chip' => 'bg-emerald-100 text-emerald-700',
            'icon' => 'bg-emerald-50',
            'hero' => 'from-emerald-50 to-green-100 border-emerald-200 hover:border-emerald-400',
            'heroIcon' => 'bg-emerald-600',
            'heroTitle' => 'text-emerald-950',
            'heroArrow' => 'bg-emerald-100 text-emerald-700',
            'heroText' => 'Hướng dẫn tạo link, đồng bộ đơn hàng, ví hoàn tiền, affiliate và các mẹo tăng hoàn tiền.',
            'filter' => 'bg-emerald-600 text-white border-emerald-600',
            'svg' => 'M6 2L3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z M3 6h18 M16 10a4 4 0 0 1-8 0',
        ],
        'card' => [
            'chip' => 'bg-blue-100 text-blue-700',
            'icon' => 'bg-blue-50',
            'hero' => 'from-sky-50 to-blue-100 border-blue-200 hover:border-blue-400',
            'heroIcon' => 'bg-blue-600',
            'heroTitle' => 'text-blue-950',
            'heroArrow' => 'bg-blue-100 text-blue-700',
            'heroText' => 'Hướng dẫn quản lý thẻ, sao kê, báo cáo, sổ thu chi, chọn thẻ, tra cứu MCC và cài đặt.',
            'filter' => 'bg-blue-600 text-white border-blue-600',
            'svg' => 'M3 5h18a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2z M1 10h22',
        ],
        'tips' => [
            'chip' => 'bg-orange-100 text-orange-700',
            'icon' => 'bg-orange-50',
            'hero' => 'from-orange-50 to-amber-100 border-orange-200',
            'heroIcon' => 'bg-orange-500',
            'heroTitle' => 'text-orange-950',
            'heroArrow' => 'bg-orange-100 text-orange-700',
            'heroText' => '',
            'filter' => 'bg-orange-500 text-white border-orange-500',
            'svg' => 'M9 18h6 M10 22h4 M12 2a7 7 0 0 0-4 12.7c.6.5 1 1.2 1 2V17h6v-.3c0-.8.4-1.5 1-2A7 7 0 0 0 12 2z',
        ],
    ];
    $moduleStyle = array_intersect_key($moduleStyle, $modules);

    // Dữ liệu cho bộ lọc/tìm kiếm phía trình duyệt.
    $pinned = collect($guides)->filter(fn ($g) => $g['pinned'] ?? false);
    $guideIndex = collect($guides)->reject(fn ($g) => $g['pinned'] ?? false)->map(fn ($g, $slug) => [
        'slug' => $slug,
        'module' => $g['module'],
        'featured' => (bool) $g['featured'],
        'text' => $g['title'].' '.$g['description'].' '.($modules[$g['module']]['label'] ?? ''),
    ])->values();
@endphp
<x-app-layout>
    <div class="bg-gradient-to-b from-sky-50 to-white"
         data-testid="guide-center"
         x-data="{
            filter: @js($initialFilter),
            q: '',
            showAll: false,
            items: @js($guideIndex),
            norm(s) { return (s || '').toString().toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/đ/g, 'd'); },
            visible(slug) {
                const g = this.items.find(i => i.slug === slug);
                if (!g) return false;
                const q = this.norm(this.q).trim();
                if (q !== '') return this.norm(g.text).includes(q) && (this.filter === 'all' || g.module === this.filter);
                if (this.filter === 'all') return this.showAll || g.featured;
                return g.module === this.filter;
            },
            count() { return this.items.filter(i => this.visible(i.slug)).length; },
            pick(f) { this.filter = f; this.showAll = false; this.$nextTick(() => this.$refs.list.scrollIntoView({ behavior: 'smooth', block: 'start' })); },
            heading() {
                if (this.q.trim() !== '') return 'Kết quả tìm kiếm';
                if (this.filter === 'all') return this.showAll ? 'Tất cả hướng dẫn' : 'Hướng dẫn nổi bật';
                return this.labels[this.filter];
            },
            init() {
                // Ghi bộ lọc lên URL để nút Back và nút quay lại từ bài chi tiết giữ đúng module.
                this.$watch('filter', (f) => {
                    try { const u = new URL(location.href); f === 'all' ? u.searchParams.delete('module') : u.searchParams.set('module', f); history.replaceState(null, '', u); } catch (e) {}
                });
            },
            labels: @js(collect($modules)->map(fn ($m) => $m['label'])),
         }">
        <div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 py-10 sm:py-14">

            {{-- Hero --}}
            <div class="text-center">
                <div class="inline-flex items-center justify-center w-14 h-14 rounded-2xl bg-sky-100 shadow-sm mb-5">
                    <svg class="w-8 h-8 text-sky-600" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M2 4h6a4 4 0 0 1 4 4v13a3 3 0 0 0-3-3H2z M22 4h-6a4 4 0 0 0-4 4v13a3 3 0 0 1 3-3h7z"/></svg>
                </div>
                <h1 class="text-3xl sm:text-4xl lg:text-5xl font-extrabold text-gray-900 tracking-tight">Trung tâm hướng dẫn</h1>
                <p class="mt-2 text-xl sm:text-2xl font-bold text-sky-600">HoanTienPro.VN</p>
                <p class="mt-3 max-w-2xl mx-auto text-base text-gray-500 leading-relaxed">
                    Hướng dẫn sử dụng, mẹo và kiến thức cho Hoàn Tiền AFF và Thẻ tín dụng.
                </p>
            </div>

            {{-- Tìm kiếm (không dấu cũng tìm được) --}}
            <div class="mt-8 max-w-xl mx-auto">
                <label for="guide-search" class="sr-only">Tìm kiếm hướng dẫn</label>
                <div class="relative">
                    <div class="absolute inset-y-0 left-0 pl-4 flex items-center pointer-events-none">
                        <svg class="h-5 w-5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
                    </div>
                    <input id="guide-search" type="search" x-model="q" placeholder="Tìm kiếm hướng dẫn..." autocomplete="off"
                           class="block w-full pl-12 pr-4 py-3.5 text-base bg-white border border-gray-200 rounded-xl shadow-sm placeholder-gray-400 focus:outline-none focus:ring-2 focus:ring-sky-500 focus:border-transparent transition">
                </div>
            </div>

            {{-- Hai khối module lớn --}}
            <div class="mt-8 grid gap-4 md:grid-cols-2" data-testid="guide-modules">
                @foreach ($modules as $key => $module)
                    @continue(! $module['hero'])
                    @php $st = $moduleStyle[$key]; @endphp
                    {{-- Thẻ lớn nối hai module: hàng trên cùng, căn giữa, phía dưới là hai khối module. --}}
                    @if ($loop->first)
                        @foreach ($pinned as $pSlug => $pGuide)
                            @if (($pGuide['pinned_style'] ?? null) === 'app')
                            {{-- Thẻ "Cài đặt App" — nằm trên thẻ Hoàn tiền kép. --}}
                            <a href="{{ route('guide.show', $pSlug) }}" data-testid="guide-install-app"
                               class="group w-full md:col-span-2 md:max-w-xl md:mx-auto flex items-center gap-4 rounded-2xl border border-sky-200 bg-gradient-to-br from-sky-50 via-white to-emerald-50 p-5 shadow-sm transition hover:border-sky-400 hover:shadow-lg focus:outline-none focus-visible:ring-2 focus-visible:ring-sky-500">
                                <img src="/icon-192.png" width="56" height="56" alt="" aria-hidden="true" class="h-14 w-14 shrink-0 rounded-2xl shadow ring-2 ring-white">
                                <span class="min-w-0 flex-1">
                                    <span class="flex items-center gap-2">
                                        <span class="text-xl font-extrabold text-gray-900">{{ $pGuide['title'] }}</span>
                                        <span class="rounded-full bg-sky-100 px-2.5 py-0.5 text-xs font-bold text-sky-700">{{ $pGuide['badge'] ?? 'Mới' }}</span>
                                    </span>
                                    <span class="mt-1 block text-sm leading-relaxed text-gray-600">iPhone · Android · Máy tính — mở HoanTienPro.VN bằng một chạm như ứng dụng.</span>
                                    <span class="mt-2 inline-flex items-center gap-1 text-sm font-semibold text-sky-700">Xem hướng dẫn <span class="transition group-hover:translate-x-0.5" aria-hidden="true">→</span></span>
                                </span>
                            </a>
                            @continue
                            @endif
                            <a href="{{ route('guide.show', $pSlug) }}" data-testid="guide-bridge"
                               class="group w-full md:col-span-2 md:max-w-xl md:mx-auto flex flex-col justify-between gap-3 rounded-2xl border border-violet-200 bg-gradient-to-br from-emerald-50 via-white to-blue-50 p-5 shadow-sm transition hover:border-violet-400 hover:shadow-lg focus:outline-none focus-visible:ring-2 focus-visible:ring-violet-500">
                                <div class="flex items-center justify-between gap-2">
                                    <span class="flex items-center">
                                        <span class="flex h-11 w-11 items-center justify-center rounded-full bg-emerald-600 text-white shadow ring-2 ring-white">🛍️</span>
                                        <span class="-ml-2 flex h-11 w-11 items-center justify-center rounded-full bg-blue-600 text-white shadow ring-2 ring-white">
                                            <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><path d="{{ $moduleStyle['card']['svg'] }}"/></svg>
                                        </span>
                                    </span>
                                    <span class="rounded-full bg-violet-100 px-2.5 py-0.5 text-xs font-bold text-violet-700">{{ $pGuide['badge'] ?? 'Mới' }}</span>
                                </div>
                                <div>
                                    <span class="block text-xl font-extrabold text-gray-900">{{ $pGuide['title'] }}</span>
                                    <span class="mt-1 block text-sm leading-relaxed text-gray-600">{{ $pGuide['description'] }}</span>
                                </div>
                                <span class="inline-flex items-center gap-1 text-sm font-semibold text-violet-700">Xem hướng dẫn <span class="transition group-hover:translate-x-0.5" aria-hidden="true">→</span></span>
                            </a>
                        @endforeach
                    @endif
                    <button type="button" @click="pick('{{ $key }}')" data-testid="guide-module-{{ $key }}"
                            class="group text-left flex items-center gap-4 rounded-2xl border bg-gradient-to-br {{ $st['hero'] }} p-5 shadow-sm transition focus:outline-none focus-visible:ring-2 focus-visible:ring-sky-500">
                        <span class="flex h-14 w-14 shrink-0 items-center justify-center rounded-2xl {{ $st['heroIcon'] }} text-white shadow">
                            <svg class="h-7 w-7" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><path d="{{ $st['svg'] }}"/></svg>
                        </span>
                        <span class="min-w-0 flex-1">
                            <span class="block text-xl font-extrabold {{ $st['heroTitle'] }}">{{ $module['label'] }}</span>
                            <span class="mt-1 block text-sm text-gray-600 leading-relaxed">{{ $st['heroText'] }}</span>
                        </span>
                        <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full {{ $st['heroArrow'] }} transition group-hover:translate-x-0.5" aria-hidden="true">
                            <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 6l6 6-6 6"/></svg>
                        </span>
                    </button>
                @endforeach
            </div>

            {{-- Bộ lọc --}}
            <div class="mt-6 flex gap-2 overflow-x-auto pb-1 [scrollbar-width:none] [&::-webkit-scrollbar]:hidden" role="tablist" aria-label="Lọc hướng dẫn" data-testid="guide-filters">
                @php $chipBase = 'shrink-0 inline-flex items-center gap-2 rounded-full border px-4 h-11 text-sm font-semibold transition focus:outline-none focus-visible:ring-2 focus-visible:ring-sky-500'; @endphp
                <button type="button" role="tab" @click="filter = 'all'; showAll = false" :aria-selected="filter === 'all'"
                        :class="filter === 'all' ? 'bg-sky-600 text-white border-sky-600' : 'bg-white text-gray-700 border-gray-200 hover:border-gray-300'"
                        class="{{ $chipBase }}">Tất cả</button>
                @foreach ($modules as $key => $module)
                    <button type="button" role="tab" @click="filter = '{{ $key }}'; showAll = false" :aria-selected="filter === '{{ $key }}'"
                            :class="filter === '{{ $key }}' ? '{{ $moduleStyle[$key]['filter'] }}' : 'bg-white text-gray-700 border-gray-200 hover:border-gray-300'"
                            class="{{ $chipBase }}">{{ $module['label'] }}</button>
                @endforeach
            </div>

            {{-- Danh sách --}}
            <div class="mt-6 flex items-center justify-between gap-3" x-ref="list">
                <h2 class="text-xl font-extrabold text-gray-900" x-text="heading()">Hướng dẫn nổi bật</h2>
                <button type="button" x-show="filter === 'all' && !showAll && q.trim() === ''" @click="showAll = true"
                        class="text-sm font-semibold text-sky-600 hover:text-sky-700">Xem tất cả →</button>
            </div>

            <div class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4" data-testid="guide-cards">
                @foreach ($guides as $slug => $guide)
                    @continue($guide['pinned'] ?? false)
                    @php $st = $moduleStyle[$guide['module']]; @endphp
                    <a href="{{ route('guide.show', $slug) }}" x-show="visible('{{ $slug }}')" data-module="{{ $guide['module'] }}"
                       class="group flex flex-col rounded-2xl border border-gray-100 bg-white p-5 shadow-sm hover:shadow-lg hover:border-sky-200 transition-all duration-200">
                        <div class="flex items-center justify-between gap-2">
                            <div class="w-11 h-11 rounded-xl {{ $st['icon'] }} flex items-center justify-center text-2xl group-hover:scale-110 transition-transform duration-200">{{ $guide['icon'] }}</div>
                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-semibold {{ $st['chip'] }}">{{ $modules[$guide['module']]['label'] }}</span>
                        </div>
                        <h3 class="mt-4 text-base font-bold text-gray-900 group-hover:text-sky-600 transition-colors">{{ $guide['title'] }}</h3>
                        <p class="mt-1.5 text-sm text-gray-500 line-clamp-3 leading-relaxed">{{ $guide['description'] }}</p>
                        @if ($guide['read_time'])
                            <div class="mt-auto pt-4 flex items-center text-xs text-gray-400">
                                <svg class="w-3.5 h-3.5 mr-1.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                                {{ $guide['read_time'] }} phút đọc
                            </div>
                        @endif
                    </a>
                @endforeach
            </div>

            <p x-show="count() === 0" x-cloak class="mt-8 text-center text-gray-500">Không tìm thấy hướng dẫn nào khớp. Hãy thử từ khóa khác.</p>
        </div>
    </div>
</x-app-layout>
