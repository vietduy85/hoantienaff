{{--
    Hồ sơ thẻ — App\Http\Controllers\Admin\CreditCard\CardProfileAdminController@index (22/11/2026).
    Gộp "Quản lý MCC" + "Lưu ý hồ sơ". Lọc (tìm, trạng thái, ngân hàng) chạy ngay trên trình duyệt
    khi gõ/bấm — không cần Enter, không tải lại trang. PC (≥900px): bảng; mobile: danh sách thẻ.
--}}
<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div class="min-w-0">
                <h2 class="font-bold text-lg min-[900px]:text-[26px] text-gray-900 leading-tight tracking-tight">Hồ sơ thẻ</h2>
                <p class="text-sm text-gray-600 mt-0.5">Luật hoàn tiền, hồ sơ MCC, thông số phí và tài liệu nguồn của từng mẫu thẻ.</p>
            </div>
            @can('credit-cards.manage')
                <a href="{{ route('admin.credit-card.mcc.create') }}"
                   class="shrink-0 inline-flex items-center h-11 px-4 bg-emerald-700 hover:bg-emerald-800 text-white text-sm font-semibold rounded-xl">+ Tạo hồ sơ</a>
            @endcan
        </div>
    </x-slot>

    @php
        $tones = [
            'lech' => 'bg-[#FEF3F2] text-[#B42318]',
            'xem' => 'bg-[#F4F3FF] text-[#5925DC]',
            'cu' => 'bg-[#FFFAEB] text-[#B54708]',
            'thieu' => 'bg-[#EFF8FF] text-[#175CD3]',
            'du' => 'bg-[#ECFDF3] text-[#067647]',
            'none' => 'bg-[#F2F4F7] text-[#344054]',
        ];
        $kpis = [
            ['all', 'Mẫu thẻ', 'text-gray-900'],
            ['lech', 'Lệch luật / hồ sơ', 'text-[#B42318]'],
            ['xem', 'Cần xem', 'text-[#5925DC]'],
            ['cu', 'Nguồn cũ', 'text-[#B54708]'],
            ['thieu', 'Còn thiếu thông tin', 'text-[#175CD3]'],
            ['none', 'Chưa có hồ sơ', 'text-[#344054]'],
            ['du', 'Đủ', 'text-[#067647]'],
        ];
        $meta = $rows->map(fn (array $r): array => ['status' => $r['status'], 'bank' => $r['bank'], 'search' => $r['search']])->values();
    @endphp

    <div class="py-6 px-4 max-w-[1400px] mx-auto space-y-4 pb-[170px] min-[900px]:pb-10" data-testid="card-profiles"
         x-data="{
            q: @js($initialSearch),
            status: @js($initialStatus),
            sort: @js($initialSort),
            bank: '',
            rows: @js($meta),
            norm(s) { return (s || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/đ/g, 'd'); },
            init() {
                this.rows = this.rows.map((r) => ({ ...r, key: this.norm(r.search) }));
                this.$watch('q', () => this.sync());
                this.$watch('status', () => this.sync());
                this.$watch('sort', () => { this.applySort(); this.sync(); });
                this.$nextTick(() => this.applySort());
            },
            {{-- Sắp xếp lại ngay trên trang: thẻ chưa ghi ngày ban hành luôn ở cuối khi xếp theo ngày. --}}
            applySort() {
                const cmp = (a, b) => {
                    const ia = a.dataset.issued, ib = b.dataset.issued;
                    if (this.sort === 'oldest' || this.sort === 'newest') {
                        if (!ia || !ib) return (ia ? -1 : 1) - (ib ? -1 : 1) || a.dataset.order - b.dataset.order;
                        return (this.sort === 'oldest' ? ia.localeCompare(ib) : ib.localeCompare(ia)) || a.dataset.order - b.dataset.order;
                    }
                    if (this.sort === 'name') return a.dataset.name.localeCompare(b.dataset.name, 'vi');
                    return a.dataset.order - b.dataset.order;
                };
                [this.$refs.tbody, this.$refs.cards].forEach((box) => {
                    if (box) [...box.children].sort(cmp).forEach((el) => box.appendChild(el));
                });
            },
            show(i) {
                const r = this.rows[i];
                const words = this.norm(this.q).split(/\s+/).filter(Boolean);
                return (this.status === 'all' || r.status === this.status)
                    && (this.bank === '' || r.bank === this.bank)
                    && words.every((w) => r.key.includes(w));
            },
            get visible() { return this.rows.filter((_, i) => this.show(i)).length; },
            sync() {
                try {
                    const u = new URL(window.location.href);
                    this.q.trim() ? u.searchParams.set('q', this.q.trim()) : u.searchParams.delete('q');
                    this.status !== 'all' ? u.searchParams.set('status', this.status) : u.searchParams.delete('status');
                    this.sort !== 'need' ? u.searchParams.set('sort', this.sort) : u.searchParams.delete('sort');
                    window.history.replaceState({}, '', u);
                } catch (e) {}
            },
         }">

        @if (session('status'))
            <div class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800" role="status">{{ session('status') }}</div>
        @endif

        {{-- Thống kê: bấm để lọc --}}
        <div class="grid grid-cols-2 sm:grid-cols-4 min-[900px]:grid-cols-7 gap-3">
            @foreach ($kpis as [$key, $label, $color])
                <button type="button" @click="status = '{{ $key }}'" data-testid="kpi-{{ $key }}"
                        :class="status === '{{ $key }}' ? 'ring-2 ring-emerald-700 border-transparent' : 'border-gray-200'"
                        class="text-left min-h-[76px] rounded-2xl border bg-white px-4 py-3">
                    <span class="block text-xs sm:text-sm text-gray-600">{{ $label }}</span>
                    <span class="block mt-1 text-xl sm:text-2xl font-bold {{ $color }}">{{ number_format($counts[$key] ?? 0, 0, ',', '.') }}</span>
                </button>
            @endforeach
        </div>

        {{-- Tìm (lọc ngay khi gõ) + ngân hàng --}}
        <div class="flex flex-wrap items-center gap-2">
            <label for="cp-search" class="sr-only">Tìm thẻ</label>
            <input id="cp-search" type="search" x-model.debounce.150ms="q" autocomplete="off"
                   placeholder="Tìm theo tên thẻ, ngân hàng, tên file…"
                   class="flex-1 min-w-[14rem] min-[900px]:max-w-md h-11 px-3 rounded-xl border border-gray-300 bg-white text-sm" data-testid="card-profiles-search">
            <label for="cp-bank" class="sr-only">Ngân hàng</label>
            <select id="cp-bank" x-model="bank" class="h-11 rounded-xl border border-gray-300 bg-white text-sm text-gray-700 pl-3 pr-8">
                <option value="">Tất cả ngân hàng</option>
                @foreach ($banks as $bank)
                    <option value="{{ $bank }}">{{ $bank }}</option>
                @endforeach
            </select>
            <label for="cp-sort" class="sr-only">Sắp xếp</label>
            <select id="cp-sort" x-model="sort" data-testid="card-profiles-sort" class="h-11 rounded-xl border border-gray-300 bg-white text-sm text-gray-700 pl-3 pr-8">
                <option value="need">Cần xử lý trước</option>
                <option value="oldest">Ban hành lâu nhất</option>
                <option value="newest">Ban hành mới nhất</option>
                <option value="name">Tên thẻ A–Z</option>
            </select>
            <span class="text-sm text-gray-600 whitespace-nowrap" x-text="visible + ' / {{ $rows->count() }} mẫu thẻ'"></span>
        </div>

        <p x-show="visible === 0" x-cloak class="rounded-2xl border border-gray-200 bg-white p-8 text-center text-sm text-gray-600">Không có mẫu thẻ nào khớp bộ lọc.</p>

        {{-- PC: bảng --}}
        <div class="hidden min-[900px]:block rounded-2xl border border-gray-200 bg-white overflow-x-auto" x-show="visible > 0">
            <table class="min-w-full text-sm">
                <thead class="bg-gray-50 text-gray-600 text-left">
                    <tr>
                        <th class="px-4 py-3 font-semibold">Thẻ</th>
                        <th class="px-4 py-3 font-semibold">Trạng thái</th>
                        <th class="px-4 py-3 font-semibold whitespace-nowrap">Luật đang áp</th>
                        <th class="px-4 py-3 font-semibold">Thể lệ hoàn tiền đang áp dụng</th>
                        <th class="px-4 py-3 font-semibold whitespace-nowrap">Ngày ban hành</th>
                        <th class="px-4 py-3 font-semibold whitespace-nowrap">Thẻ người dùng</th>
                        <th class="px-4 py-3"><span class="sr-only">Thao tác</span></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100" x-ref="tbody">
                    @foreach ($rows as $i => $row)
                        <tr x-show="show({{ $i }})" class="align-top" data-testid="card-profile-row" data-status="{{ $row['status'] }}"
                            data-order="{{ $i }}" data-issued="{{ $row['issued_min'] }}" data-name="{{ $row['name'] }}">
                            <td class="px-4 py-3 min-w-[220px]">
                                <span class="block text-xs text-gray-500">{{ $row['bank'] ?? '—' }}</span>
                                <a href="{{ route('admin.credit-card.profiles.show', $row['id']) }}" class="font-semibold text-gray-900 hover:text-emerald-700">{{ $row['name'] }}</a>
                                @if ($row['hidden'])
                                    <span class="ml-1 rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-700 whitespace-nowrap">Đang ẩn</span>
                                @endif
                            </td>
                            <td class="px-4 py-3 max-w-[340px]">
                                <span class="inline-block rounded-full px-2.5 py-0.5 text-xs font-semibold whitespace-nowrap {{ $tones[$row['status']] }}">{{ $row['label'] }}</span>
                                <span class="block mt-1.5 text-[13px] text-gray-600 leading-snug">{{ $row['reason'] }}</span>
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap">
                                <span class="block font-medium">{{ $row['version'] }}</span>
                                <span class="block text-xs text-gray-500">{{ $row['version_note'] }}</span>
                            </td>
                            {{-- Tài liệu đang áp dụng (một hoặc nhiều) và ngày ban hành: mỗi tài liệu một dòng, hai cột thẳng hàng. --}}
                            <td class="px-4 py-3 max-w-[300px]">
                                @forelse ($row['docs'] as $doc)
                                    <div class="min-h-[40px] {{ $loop->first ? '' : 'mt-2' }}">
                                        <span class="block text-gray-800 break-words">{{ $doc['name'] }}</span>
                                        <span class="block text-xs text-gray-500">{{ implode(' · ', array_filter([$doc['type'] === 'Thể lệ hoàn tiền' ? null : $doc['type'], $doc['note']])) }}</span>
                                    </div>
                                @empty
                                    <span class="text-gray-500">Chưa có tài liệu</span>
                                @endforelse
                                @if ($row['doc_extras'] !== '')
                                    <span class="mt-1 block text-xs text-gray-500">Kèm: {{ $row['doc_extras'] }}</span>
                                @endif
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap" data-testid="card-profile-issued">
                                @foreach ($row['docs'] as $doc)
                                    <div class="min-h-[40px] {{ $loop->first ? '' : 'mt-2' }}">
                                        @if ($doc['issued'])
                                            <span class="text-gray-800">{{ $doc['issued'] }}</span>
                                        @elseif ($doc['effective'])
                                            <span class="text-gray-600">hiệu lực {{ $doc['effective'] }}</span>
                                        @else
                                            <span class="text-gray-500">chưa ghi</span>
                                        @endif
                                    </div>
                                @endforeach
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap">
                                @if ($row['cards_total'] > 0)
                                    <span class="font-semibold">{{ $row['cards_match'] }}/{{ $row['cards_total'] }}</span>
                                    <span class="block text-xs text-gray-500">khớp mẫu</span>
                                @else
                                    <span class="text-gray-500">0 thẻ</span>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-right">
                                <a href="{{ route('admin.credit-card.profiles.show', $row['id']) }}"
                                   class="inline-flex items-center h-10 px-3 rounded-xl border border-gray-300 text-gray-700 font-medium hover:bg-gray-50 whitespace-nowrap">Mở hồ sơ</a>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        {{-- Mobile: danh sách thẻ --}}
        <div class="min-[900px]:hidden space-y-3" x-ref="cards">
            @foreach ($rows as $i => $row)
                <a href="{{ route('admin.credit-card.profiles.show', $row['id']) }}" x-show="show({{ $i }})"
                   data-order="{{ $i }}" data-issued="{{ $row['issued_min'] }}" data-name="{{ $row['name'] }}"
                   class="block rounded-2xl border border-gray-200 bg-white p-4 space-y-2">
                    <span class="flex items-start justify-between gap-3">
                        <span class="min-w-0">
                            <span class="block text-xs text-gray-500">{{ $row['bank'] ?? '—' }}</span>
                            <span class="block font-semibold text-gray-900 leading-snug">{{ $row['name'] }}</span>
                        </span>
                        <span class="shrink-0 rounded-full px-2.5 py-0.5 text-xs font-semibold whitespace-nowrap {{ $tones[$row['status']] }}">{{ $row['label'] }}</span>
                    </span>
                    <span class="block text-[13px] text-gray-600 leading-snug">{{ $row['reason'] }}</span>
                    <span class="block border-t border-gray-100 pt-2 space-y-1 text-xs text-gray-600">
                        @foreach ($row['docs'] as $doc)
                            <span class="flex justify-between gap-3">
                                <span class="min-w-0 break-words">{{ $doc['name'] }}</span>
                                <span class="shrink-0 whitespace-nowrap {{ $doc['issued'] ? 'text-gray-800' : 'text-gray-500' }}">{{ $doc['issued'] ? 'Ban hành '.$doc['issued'] : ($doc['effective'] ? 'Hiệu lực '.$doc['effective'] : 'chưa ghi ngày') }}</span>
                            </span>
                        @endforeach
                        <span class="flex flex-wrap gap-x-3 text-gray-500">
                            <span class="whitespace-nowrap">{{ $row['version'] }}</span>
                            <span class="whitespace-nowrap">Thẻ: {{ $row['cards_total'] > 0 ? $row['cards_match'].'/'.$row['cards_total'] : '0' }}</span>
                        </span>
                    </span>
                </a>
            @endforeach
        </div>
    </div>
</x-app-layout>
