<x-app-layout>
    {{--
        "Quản trị → Merchant → MCC" (thiết kế lại 19/11/2026 theo mockup).
        PC (≥ 900px): bảng có sắp xếp cột. Mobile (< 900px): danh sách thẻ, nút cao ≥ 44px,
        nút "+" nổi, chừa khoảng trống cuối trang. Màu chỉ dùng cho trạng thái.
        Mỗi dòng: xem ⇒ bấm "Sửa" để sửa tên/MCC; sửa ghi chú trực tiếp ⇒ nút đổi thành "Lưu".
    --}}
    @php
        $canManage = auth()->user()?->can('credit-cards.manage');
        $sourceLabels = ['admin' => 'Admin thêm', 'rcgv-faq' => 'RCGV hỏi đáp', 'rcgv.vn' => 'RCGV trang MCC'];
        $view = $filters['view'];
        $isTrashed = $view === 'trashed';
        $pendingNew = \App\Models\CreditCard\MccMerchant::REVIEW_PENDING_NEW;
        $sortUrl = fn (string $col) => request()->fullUrlWithQuery([
            'sort' => $col,
            'dir' => $filters['sort'] === $col && $filters['dir'] === 'asc' ? 'desc' : 'asc',
            'page' => null,
        ]);
        $sortIcon = fn (string $col) => $filters['sort'] === $col ? ($filters['dir'] === 'asc' ? '▲' : '▼') : '↕';
        $tabUrl = fn (?string $v) => route('admin.credit-card.mcc-merchants.index', array_filter([
            'view' => $v, 'q' => $filters['q'] ?: null, 'source' => $filters['source'] ?: null,
        ]));
        $num = fn ($n) => number_format((int) $n, 0, ',', '.');

        // Phân trang: 1 … (cur-1) cur (cur+1) … last
        $cur = $rows->currentPage();
        $last = $rows->lastPage();
        $pageList = collect([1, $cur - 1, $cur, $cur + 1, $last])->filter(fn ($p) => $p >= 1 && $p <= $last)->unique()->sort()->values();
    @endphp

    <div class="mm-page bg-[#F3F5F7] min-h-screen">
        <div class="max-w-[1400px] mx-auto px-4 min-[900px]:px-6 py-5 min-[900px]:py-7 space-y-4 pb-[170px] min-[900px]:pb-10">

            {{-- ═══ Tiêu đề + hành động ═══ --}}
            <div class="flex flex-col min-[900px]:flex-row min-[900px]:items-center gap-3 min-[900px]:gap-6">
                <div class="flex items-start gap-3 min-w-0 flex-1">
                    <span class="shrink-0 grid place-items-center w-11 h-11 min-[900px]:w-12 min-[900px]:h-12 rounded-xl bg-[#ECFDF3] text-[#047857]">
                        <svg class="w-6 h-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 9l1.5-5h15L21 9"/><path d="M3 9h18v2a3 3 0 0 1-6 0 3 3 0 0 1-6 0 3 3 0 0 1-6 0z"/><path d="M5 13v7h14v-7"/><path d="M10 20v-4h4v4"/></svg>
                    </span>
                    <div class="min-w-0">
                        <h1 class="text-lg min-[900px]:text-[26px] font-bold text-[#101828] leading-tight">Merchant → MCC</h1>
                        <p class="mt-1 text-[13px] text-[#475467] leading-snug">
                            Cửa hàng nào ra mã MCC nào, trong trường hợp nào. User tra hai chiều ở “Tra cứu MCC”:
                            gõ tên cửa hàng hoặc mã MCC. Dòng admin thêm/sửa không bị đồng bộ RCGV ghi đè.
                        </p>
                    </div>
                </div>

                @if ($canManage)
                    <div class="hidden min-[900px]:flex items-center gap-2 shrink-0">
                        @include('admin.mcc-merchants.partials.sync-menu')
                        <button type="button" onclick="mmOpenAdd()"
                                class="inline-flex items-center gap-2 h-11 px-4 rounded-xl bg-[#047857] hover:bg-[#065F46] text-white text-sm font-semibold whitespace-nowrap">
                            <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
                            Thêm cửa hàng – MCC
                        </button>
                    </div>
                @endif
            </div>

            {{-- ═══ Thông báo ═══ --}}
            @if (session('status'))
                <div class="rounded-xl border border-[#ABEFC6] bg-[#ECFDF3] px-4 py-3 text-sm text-[#067647]">{{ session('status') }}</div>
            @endif
            @if ($errors->any())
                <div class="rounded-xl border border-[#FECDCA] bg-[#FEF3F2] px-4 py-3 text-sm text-[#B42318]">
                    @foreach ($errors->all() as $message)<p>{{ $message }}</p>@endforeach
                </div>
            @endif
            @if ($stats['pending'] > 0 && $view !== 'pending')
                <a href="{{ $tabUrl('pending') }}" data-testid="mm-pending-banner"
                   class="flex items-center gap-3 rounded-xl border border-[#FEDF89] bg-[#FFFAEB] px-4 py-3 text-sm text-[#B54708] hover:bg-[#FEF0C7]">
                    <svg class="w-5 h-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 8a6 6 0 1 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.7 21a2 2 0 0 1-3.4 0"/></svg>
                    <span>Có <strong>{{ $stats['pending'] }}</strong> thay đổi từ RCGV đang <strong>chờ duyệt</strong> (liên quan cặp bạn đã thêm/sửa). Bấm để duyệt.</span>
                </a>
            @endif

            {{-- ═══ 4 thẻ thống kê ═══ --}}
            <div class="grid grid-cols-2 min-[900px]:grid-cols-4 gap-3">
                @foreach ([
                    ['Cặp cửa hàng – MCC', $stats['total'], $stats['new_pairs'], 'bg-[#ECFDF3] text-[#047857]', '<path d="M3 9l1.5-5h15L21 9"/><path d="M3 9h18v2a3 3 0 0 1-6 0 3 3 0 0 1-6 0 3 3 0 0 1-6 0z"/><path d="M5 13v7h14v-7"/>'],
                    ['Cửa hàng', $stats['merchants'], $stats['new_merchants'], 'bg-[#EFF8FF] text-[#175CD3]', '<path d="M20.6 13.4l-7.2 7.2a2 2 0 0 1-2.8 0L2 12V2h10l8.6 8.6a2 2 0 0 1 0 2.8z"/><circle cx="7" cy="7" r="1.5"/>'],
                    ['Có ghi chú', $stats['with_note'], null, 'bg-[#F4F3FF] text-[#5925DC]', '<path d="M4 9h16M4 15h16M10 3L8 21M16 3l-2 18"/>'],
                    ['Đã xoá', $stats['trashed'], null, 'bg-[#FEF3F2] text-[#B42318]', '<path d="M10.3 3.9L1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/><path d="M12 9v4M12 17h.01"/>'],
                ] as [$label, $value, $delta, $tone, $icon])
                    <div class="min-w-0 rounded-2xl border border-[#EAECF0] bg-white p-3.5 min-[900px]:p-4 flex items-center gap-3">
                        <span class="shrink-0 grid place-items-center w-10 h-10 min-[900px]:w-12 min-[900px]:h-12 rounded-xl {{ $tone }}">
                            <svg class="w-5 h-5 min-[900px]:w-6 min-[900px]:h-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">{!! $icon !!}</svg>
                        </span>
                        <div class="min-w-0 flex-1">
                            <p class="text-xs text-[#475467] truncate">{{ $label }}</p>
                            <p class="text-xl min-[900px]:text-2xl font-bold text-[#101828] leading-tight">{{ $num($value) }}</p>
                        </div>
                        @if ($delta)
                            <span class="hidden min-[900px]:inline-flex shrink-0 items-center gap-1 rounded-full bg-[#ECFDF3] px-2 py-0.5 text-xs font-semibold text-[#067647] whitespace-nowrap"
                                  title="Thêm mới trong 7 ngày qua">↑ +{{ $num($delta) }}</span>
                        @endif
                    </div>
                @endforeach
            </div>

            {{-- ═══ Tìm kiếm + lọc ═══ --}}
            <form method="GET" action="{{ route('admin.credit-card.mcc-merchants.index') }}"
                  class="rounded-2xl border border-[#EAECF0] bg-white p-4 grid gap-3 min-[900px]:grid-cols-[minmax(0,1fr)_260px_auto] min-[900px]:items-end">
                @if ($view !== 'active')<input type="hidden" name="view" value="{{ $view }}">@endif
                <input type="hidden" name="sort" value="{{ $filters['sort'] }}">
                <input type="hidden" name="dir" value="{{ $filters['dir'] }}">
                <input type="hidden" name="per_page" value="{{ $filters['per_page'] }}">
                <div class="min-w-0">
                    <label class="block text-xs font-medium text-[#344054] mb-1.5 truncate" for="mm-q">Tìm cửa hàng hoặc mã MCC (4 số)</label>
                    <div class="relative">
                        <svg class="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-[#667085]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/></svg>
                        <input id="mm-q" type="search" name="q" value="{{ $filters['q'] }}" placeholder="VD: shopee, bach hoa, 5411…"
                               class="w-full h-11 pl-9 rounded-xl border-[#D0D5DD] text-sm focus:border-[#047857] focus:ring-[#047857]">
                    </div>
                </div>
                <div class="min-w-0">
                    <label class="block text-xs font-medium text-[#344054] mb-1.5" for="mm-source">Lọc trạng thái</label>
                    <select id="mm-source" name="source" class="w-full h-11 rounded-xl border-[#D0D5DD] text-sm focus:border-[#047857] focus:ring-[#047857]">
                        <option value="">Tất cả</option>
                        <option value="note" @selected($filters['source'] === 'note')>Có ghi chú</option>
                        <option value="no-note" @selected($filters['source'] === 'no-note')>Chưa có ghi chú</option>
                        @foreach ($sourceLabels as $value => $label)
                            <option value="{{ $value }}" @selected($filters['source'] === $value)>Nguồn: {{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="flex gap-2">
                    <button type="submit" class="flex-1 min-[900px]:flex-none inline-flex items-center justify-center gap-2 h-11 px-5 rounded-xl bg-[#047857] hover:bg-[#065F46] text-white text-sm font-semibold whitespace-nowrap">
                        <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 3H2l8 9.5V19l4 2v-8.5z"/></svg>
                        Lọc
                    </button>
                    <a href="{{ route('admin.credit-card.mcc-merchants.index', $view === 'active' ? [] : ['view' => $view]) }}"
                       class="flex-1 min-[900px]:flex-none inline-flex items-center justify-center gap-2 h-11 px-4 rounded-xl border border-[#D0D5DD] bg-white hover:bg-[#F9FAFB] text-[#344054] text-sm font-medium whitespace-nowrap">
                        <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5"/></svg>
                        Xoá lọc
                    </a>
                </div>
            </form>

            {{-- ═══ Tab trạng thái (cuộn ngang trên mobile) ═══ --}}
            <div class="flex items-center gap-2 overflow-x-auto -mx-4 px-4 min-[900px]:mx-0 min-[900px]:px-0 pb-1">
                @foreach ([
                    [null, 'Đang dùng', $stats['active'], 'M20 6L9 17l-5-5'],
                    ['pending', 'Chờ duyệt', $stats['pending'], 'M12 6v6l4 2 M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20z'],
                    ['trashed', 'Đã xoá', $stats['trashed'], 'M3 6h18 M8 6V4h8v2 M19 6l-1 14H6L5 6'],
                ] as [$v, $label, $count, $path])
                    @php($active = $view === ($v ?? 'active'))
                    <a href="{{ $tabUrl($v) }}"
                       class="shrink-0 inline-flex items-center gap-2 h-11 px-4 rounded-full text-sm font-medium whitespace-nowrap border
                              {{ $active ? 'bg-[#047857] border-[#047857] text-white' : ($v === 'pending' && $count > 0 ? 'bg-[#FFFAEB] border-[#FEDF89] text-[#B54708]' : 'bg-white border-[#D0D5DD] text-[#344054] hover:bg-[#F9FAFB]') }}">
                        <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="{{ $path }}"/></svg>
                        {{ $label }} ({{ $num($count) }})
                    </a>
                @endforeach
                @if ($canManage)
                    <div class="shrink-0 min-[900px]:hidden">@include('admin.mcc-merchants.partials.sync-menu')</div>
                @endif
            </div>

            {{-- ═══ Thêm cửa hàng – MCC (kèm hướng dẫn) ═══ --}}
            @if ($canManage && ! $isTrashed)
                <details id="mm-new" class="group rounded-2xl border border-[#ABEFC6] bg-[#ECFDF3]" @if ($errors->any() && old('_form') === 'new') open @endif>
                    <summary class="flex items-center gap-2 cursor-pointer list-none px-4 h-12 text-sm font-semibold text-[#065F46] select-none">
                        <svg class="w-4 h-4 transition-transform group-open:rotate-180" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 9l6 6 6-6"/></svg>
                        Hướng dẫn: Thêm cửa hàng – MCC
                    </summary>
                    <div class="px-4 pb-4 space-y-3">
                        <ul class="text-[13px] text-[#344054] list-disc pl-5 space-y-0.5">
                            <li>Mỗi dòng là <strong>một cặp</strong> cửa hàng – mã MCC. Cửa hàng ra nhiều mã thì thêm nhiều dòng (dùng nút <strong>Duplicate</strong> cho nhanh).</li>
                            <li><strong>Ghi chú</strong> trả lời “trường hợp nào ra mã này” — vd “Thanh toán thẻ trên app Shopee”, “Qua ví ShopeePay ra mã ví”.</li>
                            <li>Tên không phân biệt dấu/khoảng trắng: “Grab Food” và “GrabFood” là một.</li>
                        </ul>
                        <form method="POST" action="{{ route('admin.credit-card.mcc-merchants.store') }}"
                              class="grid gap-3 min-[900px]:grid-cols-[minmax(0,1.2fr)_140px_minmax(0,2fr)_auto] min-[900px]:items-end rounded-xl bg-white border border-[#EAECF0] p-3">
                            @csrf
                            <input type="hidden" name="_form" value="new">
                            <div>
                                <label class="block text-xs font-medium text-[#344054] mb-1.5" for="new-name">Cửa hàng</label>
                                <input id="new-name" name="name" maxlength="150" required placeholder="VD: Shopee"
                                       value="{{ old('_form') === 'new' ? old('name') : '' }}"
                                       class="w-full h-11 rounded-xl border-[#D0D5DD] text-sm focus:border-[#047857] focus:ring-[#047857]">
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-[#344054] mb-1.5" for="new-mcc">MCC</label>
                                <input id="new-mcc" name="mcc" inputmode="numeric" maxlength="4" required placeholder="7278"
                                       value="{{ old('_form') === 'new' ? old('mcc') : '' }}"
                                       class="w-full h-11 rounded-xl border-[#D0D5DD] text-sm font-mono tracking-wider focus:border-[#047857] focus:ring-[#047857]">
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-[#344054] mb-1.5" for="new-note">Ghi chú — trường hợp nào ra mã này</label>
                                <textarea id="new-note" name="note" rows="1" maxlength="1000" placeholder="VD: Thanh toán thẻ trên app Shopee"
                                          class="w-full min-h-11 rounded-xl border-[#D0D5DD] text-sm focus:border-[#047857] focus:ring-[#047857]">{{ old('_form') === 'new' ? old('note') : '' }}</textarea>
                            </div>
                            <button type="submit" class="h-11 px-5 rounded-xl bg-[#047857] hover:bg-[#065F46] text-white text-sm font-semibold whitespace-nowrap">Thêm</button>
                        </form>
                    </div>
                </details>
            @endif

            {{-- ═══ PC: bảng ═══ --}}
            <div class="hidden min-[900px]:block rounded-2xl border border-[#EAECF0] bg-white overflow-hidden">
                <table class="w-full text-sm" data-testid="mcc-merchants-table">
                    <thead class="bg-[#F9FAFB] text-[#475467] text-xs">
                        <tr class="border-b border-[#EAECF0]">
                            <th class="w-12 px-4 py-3 text-left font-semibold">#</th>
                            <th class="px-3 py-3 text-left font-semibold w-[22%]">
                                <a href="{{ $sortUrl('name') }}" class="inline-flex items-center gap-1 hover:text-[#047857] whitespace-nowrap" data-testid="mm-sort-name">
                                    Cửa hàng <span class="{{ $filters['sort'] === 'name' ? 'text-[#047857]' : 'text-[#98A2B3]' }}">{{ $sortIcon('name') }}</span>
                                </a>
                            </th>
                            <th class="px-3 py-3 text-left font-semibold w-[18%]">
                                <a href="{{ $sortUrl('mcc') }}" class="inline-flex items-center gap-1 hover:text-[#047857] whitespace-nowrap" data-testid="mm-sort-mcc">
                                    MCC <span class="{{ $filters['sort'] === 'mcc' ? 'text-[#047857]' : 'text-[#98A2B3]' }}">{{ $sortIcon('mcc') }}</span>
                                </a>
                            </th>
                            <th class="px-3 py-3 text-left font-semibold">Ghi chú (trường hợp)</th>
                            <th class="px-3 py-3 text-left font-semibold w-[11%]">Nguồn</th>
                            @if ($canManage)<th class="px-4 py-3 text-center font-semibold w-[1%] whitespace-nowrap">Thao tác</th>@endif
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-[#EAECF0]">
                        @forelse ($rows as $i => $row)
                            @php($rowState = ['name' => $row->name, 'mcc' => $row->mcc, 'note' => (string) $row->note, 'desc' => $descriptions[$row->mcc] ?? null, 'edited' => (bool) $row->edited_by_admin])
                            <tr class="align-top hover:bg-[#FCFCFD]" data-testid="mcc-merchant-row" x-data="mmRow(@js($rowState))">
                                <td class="px-4 py-4 text-[#667085] tabular-nums">{{ $rows->firstItem() + $i }}</td>
                                <td class="px-3 py-4">
                                    @if ($canManage && ! $isTrashed)
                                        <form id="mm-{{ $row->id }}" method="POST" action="{{ route('admin.credit-card.mcc-merchants.update', $row) }}">@csrf @method('PATCH')</form>
                                        <p x-show="! edit" class="font-semibold text-[#101828] break-words" x-text="name">{{ $row->name }}</p>
                                        <input x-show="edit" x-cloak form="mm-{{ $row->id }}" name="name" x-model="name" maxlength="150" required
                                               @keydown.enter.prevent="save('mm-{{ $row->id }}')"
                                               class="w-full h-10 rounded-lg border-[#D0D5DD] text-sm focus:border-[#047857] focus:ring-[#047857]">
                                    @else
                                        <p class="font-semibold text-[#101828] break-words">{{ $row->name }}</p>
                                    @endif
                                </td>
                                <td class="px-3 py-4">
                                    @if ($canManage && ! $isTrashed)
                                        <span x-show="! edit" class="inline-block rounded-md border border-[#D0D5DD] bg-white px-2 py-0.5 font-mono font-semibold text-[#101828]" x-text="mcc">{{ $row->mcc }}</span>
                                        <input x-show="edit" x-cloak form="mm-{{ $row->id }}" name="mcc" x-model="mcc" inputmode="numeric" maxlength="4" required
                                               @keydown.enter.prevent="save('mm-{{ $row->id }}')"
                                               class="w-24 h-10 rounded-lg border-[#D0D5DD] text-sm font-mono tracking-wider focus:border-[#047857] focus:ring-[#047857]">
                                    @else
                                        <span class="inline-block rounded-md border border-[#D0D5DD] bg-white px-2 py-0.5 font-mono font-semibold text-[#101828]">{{ $row->mcc }}</span>
                                    @endif
                                    <p class="mt-1.5 text-xs text-[#475467] leading-snug" x-text="desc || 'Chưa có trong bảng mã MCC'">{{ $descriptions[$row->mcc] ?? 'Chưa có trong bảng mã MCC' }}</p>
                                </td>
                                <td class="px-3 py-4">
                                    @if ($canManage && ! $isTrashed)
                                        <textarea form="mm-{{ $row->id }}" name="note" maxlength="1000" x-model="note" @input="dirty = true"
                                                  placeholder="Trường hợp nào ra mã này?" rows="{{ mb_strlen((string) $row->note) > 70 ? 3 : 2 }}"
                                                  :class="note.trim() === '' ? 'border-[#FEDF89] bg-[#FFFAEB]' : 'border-[#D0D5DD] bg-white'"
                                                  class="w-full rounded-lg text-sm leading-snug focus:border-[#047857] focus:ring-[#047857]">{{ $row->note }}</textarea>
                                        @include('admin.mcc-merchants.partials.save-status')
                                    @else
                                        <p class="text-[#344054] leading-snug">{{ $row->note ?: '—' }}</p>
                                    @endif
                                    @include('admin.mcc-merchants.partials.pending', ['row' => $row])
                                </td>
                                <td class="px-3 py-4 text-xs">
                                    @include('admin.mcc-merchants.partials.source', ['row' => $row])
                                </td>
                                @if ($canManage)
                                    <td class="px-4 py-4">
                                        @include('admin.mcc-merchants.partials.actions', ['row' => $row, 'formId' => 'mm-'.$row->id])
                                    </td>
                                @endif
                            </tr>
                        @empty
                            <tr><td colspan="6" class="px-4 py-12 text-center text-[#667085]">Không có cặp nào khớp bộ lọc.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            {{-- ═══ Mobile: danh sách thẻ ═══ --}}
            <div class="min-[900px]:hidden space-y-3 min-w-0" data-testid="mcc-merchants-cards">
                <div class="flex items-center gap-2 text-xs text-[#475467]">
                    <span>Sắp xếp:</span>
                    <a href="{{ $sortUrl('name') }}" class="inline-flex items-center gap-1 h-9 px-3 rounded-full border {{ $filters['sort'] === 'name' ? 'border-[#047857] text-[#047857] bg-[#ECFDF3]' : 'border-[#D0D5DD] text-[#344054] bg-white' }}">Cửa hàng {{ $sortIcon('name') }}</a>
                    <a href="{{ $sortUrl('mcc') }}" class="inline-flex items-center gap-1 h-9 px-3 rounded-full border {{ $filters['sort'] === 'mcc' ? 'border-[#047857] text-[#047857] bg-[#ECFDF3]' : 'border-[#D0D5DD] text-[#344054] bg-white' }}">MCC {{ $sortIcon('mcc') }}</a>
                </div>
                @forelse ($rows as $row)
                    @php($rowState = ['name' => $row->name, 'mcc' => $row->mcc, 'note' => (string) $row->note, 'desc' => $descriptions[$row->mcc] ?? null, 'edited' => (bool) $row->edited_by_admin])
                    <div class="min-w-0 rounded-2xl border border-[#EAECF0] bg-white p-4 space-y-3" x-data="mmRow(@js($rowState))">
                        @if ($canManage && ! $isTrashed)
                            {{-- Form ẩn (các ô gắn bằng `form=`) — `hidden` để không tạo khoảng trống đầu thẻ. --}}
                            <form id="mmm-{{ $row->id }}" class="hidden" method="POST" action="{{ route('admin.credit-card.mcc-merchants.update', $row) }}">@csrf @method('PATCH')</form>
                        @endif
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0 flex-1">
                                <p x-show="! edit" class="font-semibold text-[#101828] break-words" x-text="name">{{ $row->name }}</p>
                                @if ($canManage && ! $isTrashed)
                                    <input x-show="edit" x-cloak form="mmm-{{ $row->id }}" name="name" x-model="name" maxlength="150" required
                                           class="w-full h-11 rounded-xl border-[#D0D5DD] text-sm">
                                @endif
                                <p class="mt-1 text-xs text-[#475467] leading-snug" x-text="desc || 'Chưa có trong bảng mã MCC'">{{ $descriptions[$row->mcc] ?? 'Chưa có trong bảng mã MCC' }}</p>
                            </div>
                            <span x-show="! edit" class="shrink-0 rounded-md border border-[#D0D5DD] px-2 py-0.5 font-mono font-semibold text-[#101828]" x-text="mcc">{{ $row->mcc }}</span>
                            @if ($canManage && ! $isTrashed)
                                <input x-show="edit" x-cloak form="mmm-{{ $row->id }}" name="mcc" x-model="mcc" inputmode="numeric" maxlength="4" required
                                       class="shrink-0 w-24 h-11 rounded-xl border-[#D0D5DD] text-sm font-mono">
                            @endif
                        </div>
                        @if ($canManage && ! $isTrashed)
                            <textarea form="mmm-{{ $row->id }}" name="note" rows="2" maxlength="1000" x-model="note" @input="dirty = true" placeholder="Trường hợp nào ra mã này?"
                                      :class="note.trim() === '' ? 'border-[#FEDF89] bg-[#FFFAEB]' : 'border-[#D0D5DD] bg-white'"
                                      class="w-full rounded-xl text-sm leading-snug">{{ $row->note }}</textarea>
                            @include('admin.mcc-merchants.partials.save-status')
                        @else
                            <p class="text-sm text-[#344054] leading-snug">{{ $row->note ?: '—' }}</p>
                        @endif
                        @include('admin.mcc-merchants.partials.pending', ['row' => $row])
                        {{-- Nguồn một dòng riêng, nút thao tác một hàng bên dưới (không đè nhau ở 390px). --}}
                        <div class="border-t border-[#EAECF0] pt-3 space-y-2.5">
                            <div class="text-xs min-w-0">@include('admin.mcc-merchants.partials.source', ['row' => $row])</div>
                            @if ($canManage)
                                @include('admin.mcc-merchants.partials.actions', ['row' => $row, 'formId' => 'mmm-'.$row->id, 'mobile' => true])
                            @endif
                        </div>
                    </div>
                @empty
                    <div class="rounded-2xl border border-[#EAECF0] bg-white px-4 py-10 text-center text-sm text-[#667085]">Không có cặp nào khớp bộ lọc.</div>
                @endforelse
            </div>

            {{-- ═══ Chân bảng: tổng + số dòng/trang + phân trang ═══ --}}
            @if ($rows->total() > 0)
                <div class="flex flex-col min-[900px]:flex-row min-[900px]:items-center justify-between gap-3 text-sm text-[#475467]">
                    <p class="whitespace-nowrap">Hiển thị {{ $num($rows->firstItem()) }} – {{ $num($rows->lastItem()) }} trên {{ $num($rows->total()) }} kết quả</p>
                    <div class="flex items-center gap-3 flex-wrap">
                        <form method="GET" action="{{ route('admin.credit-card.mcc-merchants.index') }}" class="flex items-center gap-2">
                            @foreach (request()->except(['per_page', 'page']) as $k => $v)
                                @if (is_string($v))<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endif
                            @endforeach
                            <label for="mm-per-page" class="whitespace-nowrap">Số dòng/trang</label>
                            <select id="mm-per-page" name="per_page" onchange="this.form.submit()"
                                    class="h-10 rounded-lg border-[#D0D5DD] text-sm pr-8">
                                @foreach ([20, 50, 100] as $n)
                                    <option value="{{ $n }}" @selected($filters['per_page'] === $n)>{{ $n }}</option>
                                @endforeach
                            </select>
                        </form>
                        @if ($last > 1)
                            <nav class="flex items-center gap-1" aria-label="Phân trang">
                                @php($btn = 'inline-grid place-items-center min-w-10 h-10 px-2 rounded-lg border text-sm tabular-nums')
                                @if ($cur > 1)
                                    <a href="{{ $rows->url($cur - 1) }}" class="{{ $btn }} border-[#D0D5DD] bg-white hover:bg-[#F9FAFB]" aria-label="Trang trước">‹</a>
                                @endif
                                @php($prev = 0)
                                @foreach ($pageList as $p)
                                    @if ($p - $prev > 1)<span class="px-1 text-[#98A2B3]">…</span>@endif
                                    <a href="{{ $rows->url($p) }}" @if ($p === $cur) aria-current="page" @endif
                                       class="{{ $btn }} {{ $p === $cur ? 'border-[#047857] bg-[#047857] text-white font-semibold' : 'border-[#D0D5DD] bg-white text-[#344054] hover:bg-[#F9FAFB]' }}">{{ $p }}</a>
                                    @php($prev = $p)
                                @endforeach
                                @if ($cur < $last)
                                    <a href="{{ $rows->url($cur + 1) }}" class="{{ $btn }} border-[#D0D5DD] bg-white hover:bg-[#F9FAFB]" aria-label="Trang sau">›</a>
                                @endif
                            </nav>
                        @endif
                    </div>
                </div>
            @endif
        </div>

        {{-- Mobile: nút "+" nổi (hành động chính), nằm trên thanh điều hướng dưới. --}}
        @if ($canManage && ! $isTrashed)
            <button type="button" onclick="mmOpenAdd()" aria-label="Thêm cửa hàng – MCC"
                    class="min-[900px]:hidden fixed right-4 bottom-24 z-30 grid place-items-center w-14 h-14 rounded-full bg-[#047857] text-white shadow-lg shadow-emerald-900/20">
                <svg class="w-6 h-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
            </button>
        @endif
    </div>

    <script>
        /**
         * Trạng thái một dòng merchant ↔ MCC. Lưu bằng fetch (PATCH, Accept JSON) ⇒ chỉ cập nhật
         * dòng này, không tải lại trang. Lỗi kiểm tra (422) hiện ngay dưới ô ghi chú.
         */
        function mmRow(state) {
            return {
                ...state,
                edit: false,
                dirty: false,
                saving: false,
                saved: false,
                error: '',
                async save(formId) {
                    const form = document.getElementById(formId);
                    if (! form || this.saving) return;
                    this.saving = true;
                    this.error = '';
                    this.saved = false;
                    try {
                        const res = await fetch(form.action, {
                            method: 'POST',
                            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                            body: new FormData(form),
                        });
                        const data = await res.json().catch(() => ({}));
                        if (! res.ok) {
                            this.error = data.errors ? Object.values(data.errors).flat()[0]
                                : (res.status === 419 ? 'Phiên đăng nhập đã hết hạn, hãy tải lại trang.' : (data.message || 'Không lưu được (lỗi ' + res.status + ').'));
                            return;
                        }
                        const row = data.row || {};
                        this.name = row.name ?? this.name;
                        this.mcc = row.mcc ?? this.mcc;
                        this.note = row.note ?? '';
                        this.desc = row.description ?? null;
                        this.edited = true;
                        this.edit = false;
                        this.dirty = false;
                        this.saved = true;
                        setTimeout(() => { this.saved = false; }, 2500);
                    } catch (e) {
                        this.error = 'Mất kết nối, chưa lưu được. Thử lại.';
                    } finally {
                        this.saving = false;
                    }
                },
            };
        }
    </script>

    @if ($canManage)
        <script>
            // Mở khung "Thêm" và cuộn tới. Duplicate = mở khung, điền sẵn tên + ghi chú, để trống MCC.
            function mmOpenAdd(name, note) {
                const box = document.getElementById('mm-new');
                if (! box) return;
                if (name !== undefined) {
                    document.getElementById('new-name').value = name || '';
                    document.getElementById('new-note').value = note || '';
                    document.getElementById('new-mcc').value = '';
                }
                box.open = true;
                box.scrollIntoView({ behavior: 'smooth', block: 'start' });
                setTimeout(() => document.getElementById(name !== undefined ? 'new-mcc' : 'new-name').focus(), 300);
            }
        </script>
    @endif
</x-app-layout>
