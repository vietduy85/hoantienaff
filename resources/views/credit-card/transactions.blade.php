{{--
    Lịch sử giao dịch của MỘT thẻ — /thetindung/the/{userCard}/giao-dich

    ---------------------------------------------------------------------------
    PHẠM VI
    ---------------------------------------------------------------------------
    Trang này chỉ ĐỌC và SỬA. Thêm giao dịch nằm ở Tổng quan (form nhập tay ngay
    trên trang) để không phải rời trang tổng quan khi ghi một khoản chi.

    Sửa gọi API `credit-cards.api.transactions.update` — tức
    `UpdateTransactionRequest` + `CreditCardTransactionService::update()`: đổi ngày
    qua kỳ sẽ gắn lại kỳ sao kê và tính lại cashback. Trang KHÔNG tự tính
    cashback; cột "Hoàn tiền" đọc snapshot engine đã ghi.

    ---------------------------------------------------------------------------
    CHỈ SỬA ĐƯỢC 4 Ô
    ---------------------------------------------------------------------------
    Ngày · Số tiền · Danh mục · Ghi chú. KHÔNG cho đổi thẻ (thuộc form khác) và
    KHÔNG cho đổi `statement_period_id` — kỳ do ngày quyết định, không chọn tay.

    Giao dịch trong kỳ ĐÃ CHỐT hiện khoá sửa: `TransactionPolicy` chặn ở server,
    UI khoá để lý do rõ ràng chứ không phải để chặn.
--}}
<x-credit-card.layout
    title="Sao kê giao dịch"
    :subtitle="'Lịch sử giao dịch của thẻ này'"
    :context="$card->name ?: 'Thẻ tín dụng'"
    :appbar="true"
    active="index">

    {{-- Mobile: nút lọc trên thanh tiêu đề (PC có nút "Bộ lọc" ở page-head). --}}
    <x-slot name="appbarAction">
        <button type="button" class="icon-btn" aria-label="Bộ lọc" data-testid="tx-filter-toggle-mobile"
                onclick="window.dispatchEvent(new CustomEvent('cc-tx-filter'))">
            <x-credit-card.icon name="filter" :size="20" />
        </button>
    </x-slot>

    @php
        // URL gọi API lấy từ `route()` ở controller, KHÔNG gõ tay trong JS.
        // Mỗi dòng có sẵn URL update của riêng nó nên JS không phải nối chuỗi.
        $historyState = [
            'rows' => $rows,
            // Số dòng tổng (chưa phân trang) — xoá một dòng thì trừ ngay trên
            // header, không cần tải lại trang.
            'total' => (int) $total,
            'update_urls' => collect($rows)->mapWithKeys(fn (array $row): array => [
                $row['id'] => route('credit-cards.api.transactions.update', ['transaction' => $row['id']]),
            ])->all(),
            'delete_urls' => collect($rows)->mapWithKeys(fn (array $row): array => [
                $row['id'] => route('credit-cards.api.transactions.destroy', ['transaction' => $row['id']]),
            ])->all(),
            'categories' => $categories,
        ];

        // Dữ liệu cho ô chọn TÌM KIẾM ĐƯỢC của form sửa (chỉ danh mục — KHÔNG có
        // chọn thẻ, xem "CHỈ SỬA ĐƯỢC 4 Ô").
        $categoryOptions = collect($categories)->map(fn (array $category): array => [
            'id' => $category['id'],
            'label' => $category['name'],
            'sublabel' => $category['scope'] === 'user' ? 'Của tôi' : 'Hệ thống',
        ])->values()->all();

        // Query string giữ nguyên khi đổi trang.
        $queryFor = fn (int $target): string => request()->fullUrlWithQuery(['page' => $target]);
    @endphp

    @php
        $periodLabel = fn ($period): string => $period->period_start?->format('d/m').'–'.$period->period_end?->format('d/m/y');
        $hasExtraFilter = isset($filters['category_id']) || isset($filters['keyword']);
    @endphp

    {{-- Toàn bộ điều khiển (kỳ · danh mục · từ khoá · sắp xếp) nằm trong MỘT form GET:
         chạy không cần JS, URL chia sẻ/bookmark được; đổi kỳ hoặc sắp xếp thì gửi luôn. --}}
    {{-- MỘT scope Alpine cho cả trang: bộ đếm ở khối tổng kết trừ ngay khi xoá một dòng. --}}
    @php
        // Nhập giao dịch cho thẻ này = form nhập của Tổng quan, chọn sẵn thẻ, xong quay lại đây.
        $addUrl = $card->isUsable()
            ? route('credit-cards.index', ['nhap' => 1, 'the' => $card->id, 've' => request()->getRequestUri()])
            : route('credit-cards.index', ['nhap' => 1]);
    @endphp
    {{-- Nút "Nhập giao dịch" ở sidebar PC phát `cc-open-transaction` (layout coi trang này là Tổng
         quan) — trang không có form nên chuyển sang form nhập của Tổng quan. --}}
    <div x-data="creditCardHistory(@js($historyState))" class="tx-page"
         @cc-open-transaction.window="window.location.href = @js($addUrl)">
    <form method="GET" action="{{ route('credit-cards.transactions', ['userCard' => $card->id]) }}"
          class="tx-form" data-testid="tx-filter-form"
          x-data="{ filterOpen: @js($hasExtraFilter) }" @cc-tx-filter.window="filterOpen = ! filterOpen">

        <div class="page-head">
            <div>
                <h1>Sao kê giao dịch</h1>
                {{-- Tên thẻ do user đặt + 4 số cuối để phân biệt; tuyệt đối không hiện số thẻ đầy đủ. --}}
                <p>
                    {{ $card->name ?: 'Thẻ tín dụng' }}@if ($card->card_number_last4) · •••• {{ $card->card_number_last4 }}@endif
                    · <span x-text="total + ' giao dịch'">{{ $total }} giao dịch</span>
                    · Ngày chốt bảng kê: hàng {{ $card->statement_day }}
                </p>
            </div>
            <div class="actions">
                <a href="{{ route('credit-cards.manage') }}" class="btn">Sửa thẻ</a>
                <button type="button" class="btn" @click="filterOpen = ! filterOpen" :aria-expanded="filterOpen ? 'true' : 'false'" data-testid="tx-filter-toggle">
                    <x-credit-card.icon name="filter" :size="16" />Bộ lọc
                </button>
            </div>
        </div>

        {{-- ═══ Tổng kết: kỳ đang xem · tổng chi · số giao dịch · hoàn tiền · chờ đạt mục tiêu ═══ --}}
        <section class="tx-sum" data-testid="tx-summary">
            <div class="tx-sum-top">
                <label class="tx-period">
                    <x-credit-card.icon name="cal" :size="20" />
                    <select name="period_id" aria-label="Lọc theo kỳ sao kê" onchange="this.form.submit()">
                        <option value="">Tất cả kỳ</option>
                        @foreach ($periods as $period)
                            <option value="{{ $period->id }}" @selected((int) ($filters['period_id'] ?? 0) === (int) $period->id)>
                                {{ $periodLabel($period) }}@if ($period->isFinalized()) (đã chốt)@endif
                            </option>
                        @endforeach
                    </select>
                    <x-credit-card.icon name="chev" :size="16" />
                </label>
                <div class="tx-total">
                    <small>Tổng chi tiêu</small>
                    <b class="num"><x-credit-card.money :value="$summary['spend']" /></b>
                </div>
            </div>
            <div class="tx-stats">
                <div>
                    <span class="cat-ic tone-green"><x-credit-card.icon name="cart" :size="20" /></span>
                    {{-- Đếm gộp trong MỘT phần tử: server render "N giao dịch" liền mạch,
                         Alpine (bên dưới) ghi đè khi xoá dòng. --}}
                    <span class="tx"><small>Giao dịch</small><b class="num" x-text="total">{{ $total }}</b></span>
                </div>
                <div>
                    <span class="cat-ic tone-amber"><x-credit-card.icon name="coins" :size="20" /></span>
                    {{-- Kỳ hiện tại: theo mục tiêu và coi như đạt đủ điều kiện (cùng số Tổng quan). --}}
                    <span class="tx"><small>Hoàn tiền dự kiến</small><b class="num money"><x-credit-card.money :value="$summary['cashback']" /></b></span>
                </div>
                <div>
                    <span class="cat-ic tone-violet"><x-credit-card.icon name="target" :size="20" /></span>
                    <span class="tx"><small>Đạt mục tiêu</small>
                        <b @class(['num', 'money' => $goals['total'] > 0 && $goals['met'] === $goals['total'], 'warn' => $goals['met'] < $goals['total']]) data-testid="tx-goals-count">{{ $goals['total'] > 0 ? $goals['met'].'/'.$goals['total'] : '—' }}</b></span>
                </div>
            </div>

            {{-- Từng mục tiêu của KỲ ĐANG CHỌN (kỳ hiện tại nếu không chọn kỳ đã qua): mong muốn chi tiêu (người dùng đặt) · chi tiêu tối
                 thiểu · điều kiện đặc biệt (chính sách thẻ). Đã đạt ✓ xanh, còn thiếu ghi số thiếu. --}}
            <ul class="tx-goals" data-testid="tx-goals">
                @forelse ($goals['items'] as $goal)
                    <li @class(['ok' => $goal['met']])>
                        <span class="mk" aria-hidden="true"><x-credit-card.icon :name="$goal['met'] ? 'check' : 'x'" :size="14" /></span>
                        <span class="lb">{{ $goal['label'] }}</span>
                        <span class="vl num"><x-credit-card.money :value="$goal['spent']" /> / <x-credit-card.money :value="$goal['target']" /></span>
                        <span @class(['pill', 'pill-good' => $goal['met'], 'pill-red' => ! $goal['met']])>
                            @if ($goal['met']) Đã đạt @else Thiếu <x-credit-card.money :value="$goal['short']" /> @endif
                        </span>
                    </li>
                @empty
                    <li class="none">Thẻ chưa có mục tiêu nào — đặt mức mong muốn chi tiêu ở <a class="link" href="{{ route('credit-cards.manage') }}">Quản lý thẻ</a>.</li>
                @endforelse
                @php $goalsAsOf = $goals['as_of'] ?? null; @endphp
                <li class="note" data-testid="tx-cashback-cycle">@if ($goalsAsOf !== null)@if ($card->usesCalendarMonthCashback())Thẻ hoàn tiền theo tháng dương lịch: mục tiêu và điều kiện tính trên chi tiêu tháng {{ $goalsAsOf->format('m/Y') }}.@else Mục tiêu và điều kiện của kỳ {{ $periodLabel($periods->firstWhere('id', (int) $filters['period_id'])) }} đang xem.@endif Hoàn tiền là số đã ghi nhận của kỳ này.@elseif ($card->usesCalendarMonthCashback())Thẻ hoàn tiền theo tháng dương lịch ({{ now()->startOfMonth()->format('d/m') }} – {{ now()->endOfMonth()->format('d/m') }}): mục tiêu và hoàn tiền dự kiến tính trên chi tiêu của tháng này.@else Mục tiêu của kỳ hiện tại (hoàn tiền theo kỳ sao kê).@endif Hoàn tiền dự kiến tính theo mức mong muốn chi tiêu và coi như đạt đủ các điều kiện.</li>
            </ul>
        </section>

        {{-- Bộ lọc phụ: danh mục + từ khoá. Thu gọn mặc định, mở bằng nút lọc; đang lọc thì mở sẵn. --}}
        <section class="panel tx-filter" x-show="filterOpen" @if (! $hasExtraFilter) x-cloak @endif data-testid="tx-filter-panel">
            <select name="category_id" aria-label="Lọc theo danh mục">
                <option value="">Tất cả danh mục</option>
                @foreach ($categories as $category)
                    <option value="{{ $category['id'] }}" @selected((int) ($filters['category_id'] ?? 0) === $category['id'])>
                        {{ $category['name'] }}
                    </option>
                @endforeach
            </select>
            <input type="search" name="keyword" value="{{ $filters['keyword'] ?? '' }}"
                   placeholder="Tìm ghi chú, cửa hàng…" aria-label="Tìm theo ghi chú">
            <div class="tx-filter-acts">
                <button type="submit" class="btn btn-primary">Lọc</button>
                @if ($hasExtraFilter)
                    <a class="btn" href="{{ route('credit-cards.transactions', array_filter(['userCard' => $card->id, 'period_id' => $filters['period_id'] ?? null, 'sort' => $sort === 'newest' ? null : $sort])) }}">Bỏ lọc</a>
                @endif
            </div>
        </section>

        <div class="tx-list-head">
            <h2>Danh sách giao dịch</h2>
            <label class="tx-sort">
                <x-credit-card.icon name="sort" :size="18" />
                <select name="sort" aria-label="Sắp xếp" onchange="this.form.submit()" data-testid="tx-sort">
                    @foreach ($sorts as $key => $label)
                        <option value="{{ $key }}" @selected($sort === $key)>{{ $label }}</option>
                    @endforeach
                </select>
                <x-credit-card.icon name="chev" :size="16" />
            </label>
        </div>
    </form>

    {{-- Tìm nhanh theo danh mục/ghi chú (lọc NGAY trên các dòng đang hiện, không tải lại trang;
         nằm ngoài form GET nên Enter không gửi form) + nhập giao dịch cho chính thẻ này: mở form
         nhập của Tổng quan với thẻ chọn sẵn, lưu/đóng xong quay lại đúng trang này (`ve`). --}}
    <div class="tx-tools">
        <label class="tx-search">
            <x-credit-card.icon name="search" :size="18" />
            <input type="search" placeholder="Tìm danh mục, ghi chú…" aria-label="Tìm theo danh mục"
                   autocomplete="off" data-testid="tx-search"
                   x-model="q" @keyup="q = $event.target.value" @compositionend="q = $event.target.value">
        </label>
        @if ($card->isUsable())
            <a href="{{ $addUrl }}"
               class="btn btn-primary tx-add" data-testid="tx-add-transaction">
                <x-credit-card.icon name="plus" :size="18" />Giao dịch
            </a>
        @endif
    </div>

    {{-- ═══ Danh sách giao dịch ═══
         Mỗi giao dịch là MỘT hàng: icon danh mục · tên danh mục (+ ghi chú, hoàn tiền) ·
         ngày · số tiền · sửa/xoá. Mobile: ngày xuống dưới tên danh mục để không bóp chữ. --}}
    <div class="tx-list">
            <div x-show="error" x-cloak class="rounded-xl border border-red-200 bg-red-50 px-4 py-3">
                <p class="text-sm text-red-700 break-words" x-text="error"></p>
            </div>

            @forelse ($rows as $row)
                @php $isEstimate = ($row['estimated_cashback'] ?? null) !== null; @endphp
                <div @class(['tx-row', 'is-pending' => $isEstimate, 'is-locked' => ! $row['editable']])
                     data-testid="transaction-row"
                     data-transaction-id="{{ $row['id'] }}"
                     x-show="rowMatches({{ $row['id'] }})">
                    <div class="tx-line">
                        <x-credit-card.category-icon :name="$row['category_name'] ?? null" class="tx-ic" />
                        {{-- Cột trái: danh mục (1 dòng, cắt "…") · ngày · ghi chú (nếu có). --}}
                        <div class="tx-main">
                            <p class="tx-cat" data-field="category" title="{{ $row['category_name'] ?? '' }}"
                               @if (($row['category_name'] ?? null) === null) hidden @endif>{{ $row['category_name'] ?? '' }}</p>
                            <p class="tx-date">
                                <x-credit-card.icon name="cal" :size="15" />
                                <span data-field="date">{{ \Illuminate\Support\Carbon::parse($row['transaction_date'])->format('d/m/Y') }}</span>
                            </p>
                            {{-- Ghi chú: CHỈ hiện khi có nội dung — `renderRow()` cập nhật sau khi lưu. --}}
                            @if ($row['note'] !== null && trim($row['note']) !== '')
                                <p class="tx-note" data-field="note">{{ $row['note'] }}</p>
                            @else
                                <p class="tx-note" data-field="note" hidden></p>
                            @endif
                            {{-- ⚠ MCC làm mất/giảm cashback: giải thích vì sao thấp hơn dự kiến. --}}
                            @if (($row['mcc_warning'] ?? null) !== null)
                                <p class="tx-note" data-testid="transaction-mcc-warning" style="color:#b45309">
                                    <span aria-hidden="true">⚠</span> {{ $row['mcc_warning'] }}
                                </p>
                            @endif
                            @if (($row['ineligible_notice'] ?? null) !== null)
                                <p class="tx-note" data-testid="transaction-ineligible-notice" style="color:#b45309">
                                    <span aria-hidden="true">⚠</span> {{ $row['ineligible_notice'] }}
                                </p>
                            @endif
                        </div>
                        {{-- Cột tiền: số tiền giao dịch, dưới là tiền hoàn ("+…" xanh; "≈ …" cam khi mới là
                             ước tính vì chưa đạt chi tối thiểu). Nhãn chữ đầy đủ nằm trong `.sr-only` cho
                             trình đọc màn hình. KHÔNG nối " đ" sau `x-credit-card.money` (hậu tố có sẵn).
                             Rỗng + hidden khi chưa có cashback: giữ phần tử để `renderRow()` hiện/ẩn sau khi lưu. --}}
                        <div class="tx-money">
                            <p class="tx-amt num" data-field="amount" data-testid="transaction-amount">
                                <x-credit-card.money :value="$row['amount']" />
                            </p>
                            <p class="tx-cb num" data-field="cashback"
                               @if ($isEstimate) title="Dự kiến khi đạt đủ mục tiêu" @endif
                               @if ($isEstimate ? ($row['estimated_cashback'] ?? null) === null : $row['cashback_amount'] === null) hidden @endif>
                                @if ($isEstimate && ($row['estimated_cashback'] ?? null) !== null)
                                    <span class="sr-only">Ước tính nếu đạt mục tiêu </span><x-credit-card.money :value="$row['estimated_cashback']" />
                                @elseif (! $isEstimate && $row['cashback_amount'] !== null)
                                    <span class="sr-only">Hoàn tiền </span><x-credit-card.money :value="$row['cashback_amount']" />
                                @endif
                            </p>
                        </div>
                        @if (! $row['editable'])
                            <div class="tx-acts" title="Kỳ đã chốt bảng kê — không sửa được.">
                                <span class="tx-btn locked"><x-credit-card.icon name="lock" :size="18" /></span>
                                <span class="sr-only">Kỳ đã chốt bảng kê — không sửa được.</span>
                            </div>
                        @else
                            {{-- Sửa mở form ngay trong hàng; xoá hỏi lại trước khi gọi vì là tiền thật. --}}
                            <div class="tx-acts">
                                <button type="button" class="tx-btn" aria-label="Sửa giao dịch"
                                        data-testid="edit-transaction"
                                        @click="openEdit({{ $row['id'] }})">
                                    <x-credit-card.icon name="pencil" :size="20" />
                                </button>
                                <button type="button" class="tx-btn danger" aria-label="Xoá giao dịch"
                                        data-testid="delete-transaction"
                                        @click="removeTransaction({{ $row['id'] }})"
                                        :disabled="busyId === {{ $row['id'] }}">
                                    <x-credit-card.icon name="trash" :size="20" />
                                </button>
                            </div>
                        @endif
                    </div>

                    {{-- Form sửa 4 ô, mở tại chỗ trong dòng. Không dùng <form> + POST
                         thật vì Alpine đã giữ state; gửi PATCH JSON cho khớp với
                         API và để gắn lỗi 422 đúng ô. --}}
                    <form x-show="editingId === {{ $row['id'] }}" x-cloak @submit.prevent="save({{ $row['id'] }})"
                          class="tx-edit space-y-3 rounded-xl bg-gray-50 p-4 border border-gray-100" novalidate>
                        <p class="text-sm font-bold text-gray-800">Sửa giao dịch</p>

                        <div class="space-y-1.5">
                            <label class="block text-xs font-semibold text-gray-600">Ngày giao dịch</label>
                            <x-vi-date model="form.transaction_date" aria-label="Ngày giao dịch"
                                   class="w-full h-12 rounded-xl border-gray-300 text-base px-4 shadow-sm focus:border-emerald-500 focus:ring-emerald-500" />
                            <p class="text-xs text-red-600" x-show="errors.transaction_date" x-cloak x-text="errors.transaction_date"></p>
                        </div>

                        <div class="space-y-1.5">
                            <label class="block text-xs font-semibold text-gray-600">Số tiền</label>
                            <x-credit-card.money-input expr="form.amount"
                                class="w-full h-12 rounded-xl border-gray-300 text-base px-4 shadow-sm focus:border-emerald-500 focus:ring-emerald-500" />
                            <p class="text-xs text-red-600" x-show="errors.amount" x-cloak x-text="errors.amount"></p>
                        </div>

                        <div class="space-y-1.5">
                            <label class="block text-xs font-semibold text-gray-600">Danh mục</label>
                            <x-credit-card.searchable-select
                                x-model="form.category_id"
                                :options="$categoryOptions"
                                placeholder="— Chọn danh mục —"
                                search-placeholder="Tìm danh mục…"
                                empty-text="Không tìm thấy danh mục nào khớp."
                                class="w-full" />
                            <p class="text-xs text-red-600" x-show="errors.category_id" x-cloak x-text="errors.category_id"></p>
                        </div>

                        <div class="space-y-1.5">
                            <label class="block text-xs font-semibold text-gray-600">Ghi chú</label>
                            <textarea rows="2" maxlength="1000" x-model="form.note"
                                      class="w-full rounded-xl border-gray-300 text-base px-4 py-3 shadow-sm focus:border-emerald-500 focus:ring-emerald-500"></textarea>
                        </div>

                        <div class="flex items-center gap-2 pt-1">
                            <button type="submit" :disabled="busyId === {{ $row['id'] }}"
                                    class="inline-flex items-center justify-center h-12 px-4 rounded-xl bg-emerald-500 hover:bg-emerald-600 disabled:bg-emerald-300 disabled:cursor-not-allowed text-white text-sm font-bold transition-colors">
                                <span x-show="busyId !== {{ $row['id'] }}">Lưu</span>
                                <span x-show="busyId === {{ $row['id'] }}" x-cloak>Đang lưu…</span>
                            </button>
                            <button type="button" @click="closeEdit()"
                                    class="inline-flex items-center justify-center h-12 px-4 rounded-xl bg-white border border-gray-200 text-gray-600 text-sm font-semibold">
                                Huỷ
                            </button>
                        </div>
                    </form>
                </div>
            @if ($loop->last)
                <div class="panel empty" style="border-style:dashed" x-show="q.trim() !== '' && matchCount === 0" x-cloak data-testid="tx-search-empty">
                    Không có giao dịch nào khớp “<span x-text="q.trim()"></span>” trong trang này.
                </div>
            @endif
            @empty
                <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-8 text-center space-y-3">
                    <p class="text-sm text-gray-500">
                        @if ($total === 0 && empty($filters))
                            Thẻ này chưa có giao dịch nào.
                        @elseif (array_keys($filters) === ['period_id'])
                            Chưa có giao dịch nào trong kỳ đang xem.
                        @else
                            Không có giao dịch nào khớp bộ lọc.
                        @endif
                    </p>
                    @if ($total === 0 && empty($filters))
                        <a href="{{ route('credit-cards.index') }}"
                           class="inline-flex items-center justify-center h-11 px-4 rounded-xl bg-gray-100 text-gray-700 text-sm font-semibold">
                            Nhập giao dịch ở Tổng quan
                        </a>
                    @endif
                </div>
            @endforelse

            {{-- Phân trang tối giản: nút Trước/Sau giữ nguyên bộ lọc. Danh sách
                 giao dịch người dùng hay xem ngắt quãng, không cần bộ phân trang
                 đầy đủ trên một trang. --}}
            @if ($lastPage > 1)
                <nav aria-label="Phân trang giao dịch"
                     class="flex items-center justify-between gap-3 bg-white rounded-2xl shadow-sm border border-gray-100 p-3">
                    @if ($page > 1)
                        <a href="{{ $queryFor($page - 1) }}"
                           class="inline-flex items-center justify-center h-11 px-4 rounded-xl bg-gray-50 hover:bg-gray-100 text-gray-700 text-sm font-semibold">
                            Trước
                        </a>
                    @else
                        <span class="inline-flex items-center justify-center h-11 px-4 rounded-xl bg-gray-50 text-gray-300 text-sm font-semibold">Trước</span>
                    @endif

                    <span class="text-xs text-gray-500">Trang {{ $page }}/{{ $lastPage }}</span>

                    @if ($page < $lastPage)
                        <a href="{{ $queryFor($page + 1) }}"
                           class="inline-flex items-center justify-center h-11 px-4 rounded-xl bg-gray-50 hover:bg-gray-100 text-gray-700 text-sm font-semibold">
                            Sau
                        </a>
                    @else
                        <span class="inline-flex items-center justify-center h-11 px-4 rounded-xl bg-gray-50 text-gray-300 text-sm font-semibold">Sau</span>
                    @endif
                </nav>
            @endif
        </div>
    </div>

    @once
        @include('credit-card.partials.money-js')

        <script>
            /**
             * Lịch sử giao dịch: sửa nhanh + xoá.
             *
             * Dữ liệu dòng và URL API đã có sẵn từ server, nên mở form sửa KHÔNG
             * cần gọi mạng — quan trọng trên mạng yếu.
             *
             * KHÔNG có công thức cashback ở đây: sau khi lưu, server tính lại và ghi
             * snapshot. Danh sách dòng là HTML render sẵn từ Blade (không x-for) nên
             * state Alpine KHÔNG tự đổi DOM — mọi thay đổi sau khi lưu/xoá phải đi
             * qua `renderRow()` (ghi lại text của đúng dòng) hoặc gỡ node (xoá),
             * kèm trừ `total` ở header. TUYỆT ĐỐI không `location.reload()`.
             */
            function creditCardHistory(state) {
                return {
                    rows: state.rows ?? [],
                    total: state.total ?? 0,
                    update_urls: state.update_urls ?? {},
                    delete_urls: state.delete_urls ?? {},
                    categories: state.categories ?? [],

                    // Ô tìm nhanh: lọc HIỂN THỊ các dòng của trang đang xem theo danh mục/ghi chú.
                    q: '',

                    /** Bỏ dấu + chữ thường để gõ "sieu thi" vẫn khớp "Siêu thị". */
                    normalize(value) {
                        return String(value ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '')
                            .replace(/đ/g, 'd').replace(/Đ/g, 'D').toLowerCase().trim();
                    },

                    rowMatches(id) {
                        const needle = this.normalize(this.q);
                        if (needle === '') return true;

                        const row = this.row(id);
                        if (!row) return false;

                        return this.normalize(`${row.category_name ?? ''} ${row.note ?? ''}`).includes(needle);
                    },

                    get matchCount() {
                        return this.rows.filter((row) => this.rowMatches(row.id)).length;
                    },

                    editingId: null,
                    busyId: null,
                    error: '',
                    errors: {},
                    form: { transaction_date: '', amount: '', category_id: '', note: '' },

                    row(id) {
                        return this.rows.find((row) => row.id === Number(id)) ?? null;
                    },

                    /** '2026-10-07' → '07/10/2026'. Tách chuỗi, KHÔNG qua Date() (lệch múi giờ). */
                    formatDate(value) {
                        if (!value) return '';

                        const parts = String(value).split('-');

                        return parts.length === 3 ? `${parts[2]}/${parts[1]}/${parts[0]}` : String(value);
                    },

                    /**
                     * Ghi số server trả về vào đúng phần tử của dòng trong DOM.
                     *
                     * Rows là HTML tĩnh của Blade nên `rows.splice()` không đổi màn
                     * hình; hàm này là chỗ DUY NHẤT cập nhật hiển thị sau khi lưu.
                     * Text đặt bằng `textContent` (note/category đã escape sẵn
                     * server-side, không nối HTML).
                     */
                    renderRow(id) {
                        const row = this.row(id);
                        const node = document.querySelector(`[data-transaction-id="${Number(id)}"]`);

                        if (!row || !node) return;

                        const setText = (field, text) => {
                            const el = node.querySelector(`[data-field="${field}"]`);
                            if (el) el.textContent = text;
                        };

                        const toggle = (field, show) => {
                            const el = node.querySelector(`[data-field="${field}"]`);
                            if (el) el.hidden = !show;
                        };

                        setText('date', this.formatDate(row.transaction_date));

                        const categoryName = row.category_name ?? '';
                        toggle('category', categoryName !== '');
                        setText('category', categoryName);

                        const note = String(row.note ?? '');
                        toggle('note', note.trim() !== '');
                        setText('note', note);

                        // Chưa đạt chi tối thiểu: snapshot = 0 nên hiện số DỰ BÁO (nếu có), không in "Hoàn tiền 0".
                        const isEstimate = row.estimated_cashback !== null && row.estimated_cashback !== undefined;
                        const cashback = isEstimate ? row.estimated_cashback : row.cashback_amount;
                        const hasCashback = cashback !== null && cashback !== undefined;
                        toggle('cashback', hasCashback);
                        // Cùng cấu trúc với Blade: nhãn chữ trong `.sr-only` (chỉ trình đọc
                        // màn hình) + số tiền; "+" / "≈" do CSS thêm theo trạng thái dòng.
                        const cashbackEl = node.querySelector('[data-field="cashback"]');
                        if (cashbackEl) {
                            const label = document.createElement('span');
                            label.className = 'sr-only';
                            label.textContent = isEstimate ? 'Ước tính nếu đạt mục tiêu ' : 'Hoàn tiền ';
                            cashbackEl.replaceChildren(...(hasCashback ? [label, ccMoneyVnd(cashback)] : []));
                        }
                        node.classList.toggle('is-pending', isEstimate);

                        setText('amount', ccMoneyVnd(row.amount));
                    },

                    openEdit(id) {
                        const row = this.row(id);

                        if (!row || !row.editable) return;

                        this.error = '';
                        this.errors = {};
                        this.editingId = Number(id);
                        this.form = {
                            transaction_date: row.transaction_date ?? '',
                            amount: row.amount ?? '',
                            category_id: row.category_id ?? '',
                            note: row.note ?? '',
                        };
                    },

                    closeEdit() {
                        this.editingId = null;
                        this.errors = {};
                        this.error = '';
                    },

                    /**
                     * Chặn trước khi gọi mạng. Sửa tay vẫn nhận số dương như thêm
                     * mới (hoàn tiền thuộc luồng import); server chặn lại ở
                     * `UpdateTransactionRequest` với `gt:0`.
                     */
                    validate() {
                        const errors = {};
                        const amount = Number(this.form.amount);

                        if (this.form.amount === '' || !Number.isFinite(amount) || amount <= 0) {
                            errors.amount = 'Số tiền phải lớn hơn 0.';
                        }

                        if (!this.form.transaction_date) {
                            errors.transaction_date = 'Vui lòng chọn ngày giao dịch.';
                        }

                        this.errors = errors;

                        return Object.keys(errors).length === 0;
                    },

                    async save(id) {
                        this.error = '';

                        if (!this.validate()) return;

                        this.busyId = Number(id);

                        try {
                            const payload = await this.request(this.update_urls[id], {
                                method: 'PATCH',
                                body: JSON.stringify({
                                    transaction_date: this.form.transaction_date,
                                    amount: this.form.amount,
                                    category_id: this.form.category_id,
                                    note: this.form.note || null,
                                }),
                            });

                            if (!payload) return;

                            // Thay đúng dòng vừa sửa bằng số server trả về, nhưng
                            // GIỮ shape của dòng lịch sử (tiền là chuỗi) — payload
                            // API đã có đủ `category_id`/`category_name`/`editable`
                            // nên row vẫn mở lại được form sau khi lưu.
                            const index = this.rows.findIndex((row) => row.id === Number(id));
                            const data = payload.data ?? {};

                            if (index !== -1) {
                                this.rows.splice(index, 1, {
                                    ...this.rows[index],
                                    ...data,
                                    amount: String(data.amount ?? this.rows[index].amount),
                                    // Dự báo cũ tính theo số tiền cũ: bỏ đến khi tải lại trang.
                                    estimated_cashback: null,
                                    cashback_amount: data.cashback_amount === null || data.cashback_amount === undefined
                                        ? null
                                        : String(data.cashback_amount),
                                });

                                // DOM là HTML tĩnh của Blade: ghi lại số liệu của
                                // dòng ngay (ngày/tiền/danh mục/ghi chú/hoàn tiền).
                                this.renderRow(id);
                            }

                            this.editingId = null;
                        } finally {
                            this.busyId = null;
                        }
                    },

                    // KHÔNG đặt tên `destroy`: Alpine tự gọi `destroy()` khi gỡ component
                    // (rời trang qua Turbo) ⇒ hiện hộp "Xoá giao dịch này?" lúc bấm quay lại.
                    async removeTransaction(id) {
                        this.error = '';

                        if (! Number.isInteger(Number(id)) || ! this.delete_urls[id]) return;

                        // Xoá mất tiền, hỏi lại một lần là đủ — không dùng prompt
                        // tự dựng vì trên điện thoại `confirm()` gốc chặn luồng.
                        if (!window.confirm('Xoá giao dịch này? Số tiền và hoàn tiền sẽ được tính lại.')) {
                            return;
                        }

                        this.busyId = Number(id);

                        try {
                            const payload = await this.request(this.delete_urls[id], { method: 'DELETE' });

                            if (!payload) return;

                            this.rows = this.rows.filter((row) => row.id !== Number(id));

                            // Row là HTML tĩnh của Blade — state đổi chưa đủ: gỡ
                            // luôn node và trừ số ở header để UI khớp ngay (không
                            // reload trang).
                            document.querySelector(`[data-transaction-id="${Number(id)}"]`)?.remove();

                            this.total = Math.max(0, Number(this.total) - 1);

                            if (this.editingId === Number(id)) {
                                this.editingId = null;
                            }
                        } finally {
                            this.busyId = null;
                        }
                    },

                    async request(url, options = {}) {
                        try {
                            const response = await fetch(url, {
                                headers: {
                                    'Content-Type': 'application/json',
                                    'Accept': 'application/json',
                                    'X-Requested-With': 'XMLHttpRequest',
                                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                                },
                                ...options,
                            });

                            const payload = await response.json().catch(() => ({}));

                            if (!response.ok) {
                                if (payload.errors) {
                                    this.errors = {
                                        transaction_date: this.firstOf(payload.errors.transaction_date),
                                        amount: this.firstOf(payload.errors.amount),
                                        category_id: this.firstOf(payload.errors.category_id),
                                        note: this.firstOf(payload.errors.note),
                                    };

                                    this.error = 'Vui lòng kiểm tra lại các ô được đánh dấu.';
                                } else {
                                    // 403 = kỳ đã chốt; nói rõ thay vì "lỗi 403".
                                    this.error = response.status === 403
                                        ? 'Giao dịch thuộc kỳ đã chốt nên không sửa được.'
                                        : (this.firstError(payload) || `Yêu cầu thất bại (${response.status}).`);
                                }

                                return null;
                            }

                            return payload;
                        } catch (e) {
                            this.error = 'Không kết nối được máy chủ. Vui lòng thử lại.';
                            return null;
                        }
                    },

                    firstOf(list) {
                        return Array.isArray(list) && list.length > 0 ? list[0] : '';
                    },

                    firstError(payload) {
                        if (payload.message) return payload.message;

                        if (payload.errors) {
                            const first = Object.values(payload.errors)[0];
                            if (Array.isArray(first)) return first[0];
                        }

                        return null;
                    },
                };
            }
        </script>
    @endonce

</x-credit-card.layout>
