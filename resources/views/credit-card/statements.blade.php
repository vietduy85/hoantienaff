{{--
    Sao kê THỰC TẾ — /thetindung/sao-ke

    Giao diện theo bản thiết kế "Sao kê" (sao-ke.html): KPI tổng hợp · nhắc thanh
    toán · bảng sao kê nhập trực tiếp (PC) / danh sách + form trong dòng (mobile),
    mốc 900px, style ở `resources/css/credit-card-ui.css` (`.st-*`, `.fee-*`).

    ---------------------------------------------------------------------------
    KHÁC "LỊCH SỬ GIAO DỊCH"
    ---------------------------------------------------------------------------
    Giao dịch là thứ user nhập và engine cashback dùng để tính. Sao kê ở đây là con
    số user ĐỌC trên bảng kê của ngân hàng: nó có thể lệch với giao dịch, và việc
    nhập nó KHÔNG được động vào cashback. Trang này không import engine.

    ---------------------------------------------------------------------------
    DANH SÁCH RENDER Ở SERVER, MỘT MARKUP CHO PC & MOBILE
    ---------------------------------------------------------------------------
    `@forelse` in sẵn mọi dòng; Alpine chỉ mở form và làm mới đúng dòng vừa sửa.
    Bảng PC là lưới CSS (`.st-row`), mobile xếp lại bằng `grid-template-areas` —
    KHÔNG lặp dòng cho hai cỡ màn hình, nên mỗi dòng chỉ có một `data-card-id`
    và JavaScript cập nhật đúng một chỗ.

    ---------------------------------------------------------------------------
    "DƯ NỢ" LUÔN LÀ SỐ SERVER TÍNH
    ---------------------------------------------------------------------------
    Ô dư nợ in `closing_balance` server gửi. Gõ số ⇒ lưu ngay (tự lưu khi đổi ô),
    rồi dư nợ được thay bằng số server trả về — trình duyệt không tự trừ hai ô.
    KPI đầu trang chỉ CỘNG các số server đã trả của từng dòng.

    ---------------------------------------------------------------------------
    MỞ TRANG KHÔNG ĐƯỢC GHI
    ---------------------------------------------------------------------------
    Controller dựng danh sách bằng đường đọc. Thẻ chưa có sao kê vẫn hiện một dòng
    kèm kỳ và hạn thanh toán, để thấy "đang nợ kỳ nào" trước khi nhập.

    ---------------------------------------------------------------------------
    NHẮC THANH TOÁN: MỘT KHỐI Ở ĐẦU TRANG
    ---------------------------------------------------------------------------
    Số ngày nhắc + công tắc là thiết lập CHUNG của người dùng
    (`credit_card_user_settings`). Công tắc chỉ tắt nhắc TRƯỚC HẠN; cảnh báo đến
    hạn/quá hạn luôn còn.
--}}
@use('App\Support\CreditCard\CreditCardMoneyFormatter')
@use('App\Support\CreditCard\Decimal')
@php
    $ccUserId = auth()->id() ?? null;
    $ccSuffix = CreditCardMoneyFormatter::suffix($ccUserId);
    $ccUnitHead = $ccSuffix !== '' ? ' ('.$ccSuffix.')' : '';

    // KPI ban đầu (server render) — JS tính lại từ CHÍNH các số server trả về
    // của từng dòng sau mỗi lần lưu. Chỉ cộng, không trừ.
    $kpi = ['due' => '0', 'due_n' => 0, 'paid' => '0', 'paid_n' => 0, 'reward' => '0', 'next' => null, 'next_n' => 0];

    foreach ($rows as $r) {
        $p = $r['payment'];
        $kpi['reward'] = Decimal::add($kpi['reward'], $p['actual_reward']);

        if ($p['is_paid']) {
            $kpi['paid'] = Decimal::add($kpi['paid'], $p['closing_balance']);
            $kpi['paid_n']++;
        } else {
            $kpi['due'] = Decimal::add($kpi['due'], $p['closing_balance']);
            $kpi['due_n']++;

            if ($p['due_date'] !== null && ($kpi['next'] === null || $p['due_date'] < $kpi['next'])) {
                $kpi['next'] = $p['due_date'];
            }
        }
    }

    foreach ($rows as $r) {
        if (! $r['payment']['is_paid'] && $r['payment']['due_date'] === $kpi['next'] && $kpi['next'] !== null) {
            $kpi['next_n']++;
        }
    }

    $ccNextDays = $kpi['next'] === null ? null : (int) \Carbon\CarbonImmutable::parse($today)->diffInDays(\Carbon\CarbonImmutable::parse($kpi['next']), false);
    $ccNextLabel = match (true) {
        $kpi['next'] === null => '—',
        $ccNextDays === 0 => 'Hôm nay',
        $ccNextDays < 0 => 'Quá hạn',
        default => \Carbon\CarbonImmutable::parse($kpi['next'])->format('d/m'),
    };

    // Ghi chú riêng của từng thẻ (chung mọi kỳ). Rỗng ⇒ ''.
    $ccNotes = (object) collect($rows)->mapWithKeys(fn ($r) => [$r['id'] => (string) ($r['note'] ?? '')])->all();

    $ccColors = collect($rows)->mapWithKeys(fn ($r) => [$r['id'] => $r['color'] ?? '#667085'])->all();

    // KPI tab phí — đọc thẳng số server đã tính trong `CreditCardCumulativeSpendService`.
    $feeKpi = ['fee' => '0', 'fee_n' => 0, 'reached' => 0, 'with_threshold' => 0, 'soon' => 0, 'soon_date' => null, 'remaining' => '0'];

    foreach ($feeRows as $f) {
        if ($f['annual_fee'] !== null) {
            $feeKpi['fee'] = Decimal::add($feeKpi['fee'], $f['annual_fee']);
            $feeKpi['fee_n']++;
        }
        if ($f['threshold'] !== null) {
            $feeKpi['with_threshold']++;
        }
        if ($f['reached']) {
            $feeKpi['reached']++;
        } elseif ($f['remaining'] !== null) {
            $feeKpi['remaining'] = Decimal::add($feeKpi['remaining'], $f['remaining']);
        }
        if (in_array($f['next_annual_fee_status'], ['today', 'upcoming'], true) && $f['next_annual_fee_days'] !== null && $f['next_annual_fee_days'] <= 30) {
            $feeKpi['soon']++;
            if ($feeKpi['soon_date'] === null || $f['next_annual_fee_date'] < $feeKpi['soon_date']) {
                $feeKpi['soon_date'] = $f['next_annual_fee_date'];
            }
        }
    }

    // KPI tab hạn mức — chỉ CỘNG số server đã tính trong `CreditCardBalanceService`.
    $limitKpi = ['limit' => '0', 'debt' => '0', 'available' => '0', 'with_limit' => 0, 'no_limit' => 0, 'over' => 0, 'low' => 0];
    foreach ($limitRows as $l) {
        $limitKpi['debt'] = Decimal::add($limitKpi['debt'], $l['debt']);
        if ($l['credit_limit'] === null) {
            $limitKpi['no_limit']++;
            continue;
        }
        $limitKpi['with_limit']++;
        $limitKpi['limit'] = Decimal::add($limitKpi['limit'], $l['credit_limit']);
        $limitKpi['available'] = Decimal::add($limitKpi['available'], $l['available']);
        if ($l['over_limit']) {
            $limitKpi['over']++;
        } elseif ((float) $l['available_percent'] < 20) {
            $limitKpi['low']++;
        }
    }
    $limitKpi['percent'] = Decimal::isPositive($limitKpi['limit']) ? Decimal::percent($limitKpi['available'], $limitKpi['limit']) : null;

    // % khả dụng thấp nhất lên đầu; thẻ chưa khai hạn mức xuống cuối (giữ thứ tự sort cũ).
    $limitRowsSorted = collect($limitRows)->values()
        ->sortBy(fn ($l, $i) => [$l['available_percent'] === null ? 1 : 0, $l['available_percent'] === null ? 0 : (float) $l['available_percent'], $i])
        ->values();

    $ccLimitTone = fn (?string $p): string => match (true) {
        $p === null => 'var(--muted-2)',
        (float) $p < 20 => 'var(--danger)',
        (float) $p <= 50 => 'var(--warn)',
        default => 'var(--ok)',
    };

    $ccExportQuery = request()->query();
    unset($ccExportQuery['tab']);
@endphp
<x-credit-card.layout title="Sao kê" subtitle="Số tiền thực tế trên bảng kê của ngân hàng, theo từng kỳ."
                    active="statements">
    <x-slot name="appbarAction">
        <a href="{{ route('credit-cards.statements.export', $ccExportQuery) }}" class="icon-btn" aria-label="Xuất Excel" data-testid="statements-export-mobile">
            <x-credit-card.icon name="download" :size="20" />
        </a>
    </x-slot>

    @include('credit-card.partials.money-js')
    {{-- `ccNormalizeSearch()` / `ccCardSearchMatchCount()` dùng chung với Tổng quan
         và Quản lý thẻ — xem partial. --}}
    @include('credit-card.partials.search-js')

    {{-- HAI TAB: SAO KÊ / PHÍ THƯỜNG NIÊN & TÍCH LŨY — Alpine client-side, cả hai
         pane render ở server; `x-show` chỉ ẩn/hiện. Tab bar nằm TRONG slot trang,
         không thuộc nav chính `credit-card.partials.tabs`. --}}
    <div x-data="{ ccTab: @js($activeTab) }"
         style="display:flex;flex-direction:column;gap:16px"
         data-testid="statements-tabs">

        <div class="page-head">
            <div>
                <h1>Sao kê</h1>
                <p>Nhập số liệu sao kê, theo dõi dư nợ, hạn thanh toán và phí thường niên của từng thẻ · Tự lưu khi thay đổi</p>
            </div>
            <div class="actions">
                <button type="button" class="btn" disabled title="Tính năng đang phát triển" data-testid="statements-upload-pdf">
                    <x-credit-card.icon name="upload" :size="16" />Tải sao kê PDF <span class="soon">Sắp có</span>
                </button>
                <a class="btn"
                   data-testid="statements-export"
                   href="{{ route('credit-cards.statements.export', $ccExportQuery) }}"
                   :href="ccTab === 'fees' ? @js(route('credit-cards.statements.export', $ccExportQuery + ['tab' => 'fees'])) : @js(route('credit-cards.statements.export', $ccExportQuery))">
                    <x-credit-card.icon name="download" :size="16" />Xuất Excel
                </a>
            </div>
        </div>

        <div class="seg st-seg" role="tablist" aria-label="Nội dung trang Sao kê">
            <button type="button" role="tab"
                    id="statements-tab-statements"
                    aria-controls="statements-panel-statements"
                    data-testid="statements-tab-statements"
                    :aria-selected="ccTab === 'statements' ? 'true' : 'false'"
                    @click="ccTab = 'statements'">
                <x-credit-card.icon name="file" :size="18" />
                <span>Sao kê</span>
            </button>
            <button type="button" role="tab"
                    id="statements-tab-limits"
                    aria-controls="statements-panel-limits"
                    data-testid="statements-tab-limits"
                    :aria-selected="ccTab === 'limits' ? 'true' : 'false'"
                    @click="ccTab = 'limits'">
                <x-credit-card.icon name="card" :size="18" />
                <span>Hạn mức và dư nợ</span>
            </button>
            <button type="button" role="tab"
                    id="statements-tab-fees"
                    aria-controls="statements-panel-fees"
                    data-testid="statements-tab-fees"
                    :aria-selected="ccTab === 'fees' ? 'true' : 'false'"
                    @click="ccTab = 'fees'">
                <x-credit-card.icon name="gift" :size="18" />
                <span>Phí thường niên và chi tiêu tích lũy</span>
            </button>
        </div>

    {{-- ═══════════════════════ TAB 1: SAO KÊ ═══════════════════════ --}}
    <div x-data="creditCardStatements(@js(['urls' => $urls, 'reminderDays' => $reminderDays, 'reminderEnabled' => $reminderEnabled, 'today' => $today, 'notes' => $ccNotes]))"
         id="statements-panel-statements"
         role="tabpanel"
         aria-labelledby="statements-tab-statements"
         x-show="ccTab === 'statements'"
         :class="{ 'notes-off': ! showNotes }"
         style="display:flex;flex-direction:column;gap:16px"
         {{-- `x-ref="cardList"` là container `ccCardSearchMatchCount` đọc để đếm dòng
              khớp — phải bọc đúng các dòng `data-testid="statement-row"`. --}}
         x-ref="cardList">

        {{-- ═══ KPI ═══ Số ban đầu do server cộng; sau mỗi lần lưu JS cộng lại từ
             CHÍNH số server trả cho từng dòng. --}}
        <section class="st-kpis" aria-label="Tổng hợp" data-testid="statements-kpis">
            <div class="panel st-kpi due">
                <div class="l">Cần thanh toán</div>
                <div class="v" x-text="ccMoneyVnd(kpi().due)"><x-credit-card.money :value="$kpi['due']" /></div>
                <div class="s" x-text="kpi().dueCount + ' thẻ chưa trả'">{{ $kpi['due_n'] }} thẻ chưa trả</div>
            </div>
            <div class="panel st-kpi next">
                <div class="l">Hạn gần nhất</div>
                <div class="v" x-text="kpi().nextLabel">{{ $ccNextLabel }}</div>
                <div class="s" x-text="kpi().nextSub">{{ $kpi['next'] === null ? 'Không có khoản chưa trả' : \Carbon\CarbonImmutable::parse($kpi['next'])->format('d/m').' · '.$kpi['next_n'].' thẻ' }}</div>
            </div>
            <div class="panel st-kpi">
                <div class="l">Đã thanh toán</div>
                <div class="v" x-text="ccMoneyVnd(kpi().paid)"><x-credit-card.money :value="$kpi['paid']" /></div>
                <div class="s" x-text="kpi().paidCount + ' thẻ'">{{ $kpi['paid_n'] }} thẻ</div>
            </div>
            <div class="panel st-kpi cb">
                <div class="l">Tổng số tiền hoàn</div>
                <div class="v" x-text="ccMoneyVnd(kpi().reward)"><x-credit-card.money :value="$kpi['reward']" /></div>
                <div class="s">Theo các sao kê đã nhập</div>
            </div>
        </section>

        {{-- ═══ NHẮC THANH TOÁN — THIẾT LẬP CHUNG ═══
             MỘT khối cho cả trang. Không có nút "Lưu": đổi số / bật tắt ⇒ lưu ngay. --}}
        <div class="panel st-remind" data-testid="payment-reminder-setting">
            <span class="ic"><x-credit-card.icon name="bell" :size="18" /></span>
            <div class="txt">
                <div class="t">Nhắc thanh toán</div>
                <div class="d" data-testid="payment-reminder-text"
                     x-text="reminderOn ? ('Nhắc trước hạn ' + (reminderDays ?? '') + ' ngày và đúng ngày hạn · áp dụng cho mọi thẻ') : 'Đang tắt nhắc trước hạn · vẫn cảnh báo khi đến hạn và quá hạn'">
                    @if ($reminderEnabled)
                        Nhắc trước hạn {{ $reminderDays }} ngày và đúng ngày hạn · áp dụng cho mọi thẻ
                    @else
                        Đang tắt nhắc trước hạn · vẫn cảnh báo khi đến hạn và quá hạn
                    @endif
                </div>
            </div>
            <label for="payment-reminder-days">Trước hạn
                <input type="number"
                       inputmode="numeric"
                       id="payment-reminder-days"
                       min="{{ $reminderMin }}"
                       max="{{ $reminderMax }}"
                       step="1"
                       data-testid="payment-reminder-input"
                       data-payment-reminder-days
                       value="{{ $reminderDays }}"
                       @input.debounce.400ms="saveReminder()"
                       @change="saveReminder()"
                       @keydown.enter.prevent="saveReminder()"
                       aria-describedby="payment-reminder-range">
                ngày
            </label>
            <button type="button" class="switch" role="switch"
                    data-testid="payment-reminder-switch"
                    data-reminder-switch
                    aria-checked="{{ $reminderEnabled ? 'true' : 'false' }}"
                    :aria-checked="reminderOn ? 'true' : 'false'"
                    aria-label="Bật nhắc thanh toán trước hạn"
                    @click="toggleReminder()">
                <span class="track"><span class="knob"></span></span>
            </button>
            <p id="payment-reminder-range" class="sr-only">Áp dụng cho tất cả thẻ và mọi kỳ sao kê.</p>
            <p class="stat"
               data-testid="payment-reminder-save-status"
               data-reminder-status-line
               x-text="reminderLabel().label"
               :class="'tone-' + reminderLabel().tone"></p>
        </div>

        <div x-show="error" x-cloak class="err-box">
            <p style="margin:0" x-text="error"></p>
        </div>

        <section class="panel st-list" aria-labelledby="st-h">
            <div class="st-list-head">
                <div class="row1">
                    <h2 id="st-h">Sao kê các thẻ <span>({{ count($rows) }})</span></h2>
                    @if (count($rows) > 0)
                        <div class="st-tabs" role="tablist" aria-label="Lọc trạng thái">
                            <button type="button" class="st-tab" role="tab" data-testid="statements-filter-all"
                                    :aria-selected="stTab === 'all' ? 'true' : 'false'" aria-selected="true"
                                    @click="stTab = 'all'">Tất cả</button>
                            <button type="button" class="st-tab" role="tab" data-testid="statements-filter-due"
                                    :aria-selected="stTab === 'due' ? 'true' : 'false'" aria-selected="false"
                                    @click="stTab = 'due'"
                                    x-text="'Chưa trả (' + kpi().dueCount + ')'">Chưa trả ({{ $kpi['due_n'] }})</button>
                            <button type="button" class="st-tab" role="tab" data-testid="statements-filter-paid"
                                    :aria-selected="stTab === 'paid' ? 'true' : 'false'" aria-selected="false"
                                    @click="stTab = 'paid'">Đã thanh toán</button>
                        </div>
                    @endif
                </div>

                @if (count($rows) > 0)
                    {{-- Lọc CLIENT-SIDE trên danh sách server đã sắp — không gọi mạng,
                         không đổi thứ tự. Khớp tên HOẶC ngân hàng, bỏ dấu. --}}
                    <div class="st-tools">
                        <label class="search">
                            <x-credit-card.icon name="search" :size="16" />
                            <span class="sr-only">Tìm thẻ tín dụng</span>
                            <input type="search"
                                   inputmode="search"
                                   x-model="cardQuery"
                                   data-testid="card-search-input"
                                   placeholder="Tìm tên thẻ hoặc ngân hàng...">
                        </label>
                        <div class="sort">
                            @include('credit-card.partials.sort-picker', [
                                'sortModes' => $sortModes,
                                'sortMode' => $sortMode,
                                'sortAction' => $sortAction,
                                'sortStorageKey' => $sortStorageKey,
                                'sortBare' => true,
                            ])
                        </div>
                        {{-- Ẩn/hiện ghi chú — lựa chọn ghi nhớ trên trình duyệt, không đụng dữ liệu. --}}
                        <button type="button" class="btn st-notes-toggle" data-testid="statements-notes-toggle"
                                :aria-pressed="showNotes ? 'true' : 'false'" aria-pressed="true"
                                @click="toggleNotes()">
                            <span x-text="showNotes ? 'Ẩn ghi chú' : 'Hiện ghi chú'">Ẩn ghi chú</span>
                        </button>
                    </div>
                @endif
            </div>

            <div class="st-scroll">
            <div class="st-grid">
                @if (count($rows) > 0)
                    <div class="st-head" aria-hidden="true">
                        <span>Thẻ</span><span>Kỳ sao kê</span>
                        <span>Tổng sao kê{{ $ccUnitHead }}</span>
                        <span>Số tiền hoàn{{ $ccUnitHead }}</span>
                        <span>Dư nợ</span>
                        <span>Hạn TT</span><span>Trạng thái</span><span></span>
                    </div>
                @endif

            @forelse ($rows as $row)
                @php
                    $statement = $row['statement'];
                    // Trạng thái thanh toán + nhắc: server đã resolve SẴN theo kỳ đang
                    // chọn. Blade chỉ in ra — không tự so sánh ngày ở đây.
                    $payment = $row['payment'];
                    $paymentAlert = $payment['alert'];
                    $rid = (int) $row['id'];
                @endphp

                <div class="st-row"
                     data-testid="statement-row"
                     data-card-id="{{ $rid }}"
                     {{-- `data-card-search` server in sẵn = `ccNormalizeSearch(name + ' ' + bank)`. --}}
                     data-card-search="{{ mb_strtolower(\Illuminate\Support\Str::ascii(($row['name'] ?: 'Thẻ tín dụng').' '.($row['bank'] ?? ''))) }}"
                     x-show="cardMatches($el)"
                     :class="{ 'is-open': openId === {{ $rid }} }">

                    {{-- KỲ ĐANG GHI — theo NGÀY MỞ KỲ. Người dùng chọn kỳ ở dropdown, mọi
                         thao tác ghi của dòng chỉ việc mang theo giá trị này. --}}
                    <input type="hidden" name="period_start" value="{{ $row['period']['period_start'] }}">

                    {{-- ═══ THẺ ═══ Chỉ 4 số cuối: module không lưu số thẻ đầy đủ. --}}
                    <div class="c-card">
                        <span class="chip-color" style="background:{{ $row['color'] ?? '#667085' }}"></span>
                        <div style="min-width:0">
                            <div @class(['n', 'long' => mb_strlen((string) $row['name']) > 26])>{{ $row['name'] }}</div>
                            <div class="h">
                                {{ collect([$row['bank'] ?: null, $row['card_number_last4'] ? '•••• '.$row['card_number_last4'] : null])->filter()->implode(' · ') ?: 'Thẻ tín dụng' }}
                            </div>
                        </div>
                    </div>

                    {{-- ═══ CHỌN KỲ ═══ Đổi kỳ = ĐỔI TRANG (GET `period[<id>]`), dùng được
                         khi không bật JS; hidden giữ lựa chọn của các thẻ khác + sort. --}}
                    <div class="c-period">
                        <form method="GET" action="{{ route('credit-cards.statements') }}"
                              data-testid="statement-period-form-{{ $rid }}">
                            <input type="hidden" name="sort" value="{{ $sortMode }}">
                            @foreach ($rows as $other)
                                @if ((int) $other['id'] !== $rid)
                                    <input type="hidden" name="period[{{ $other['id'] }}]"
                                           value="{{ $other['period']['period_start'] }}">
                                @endif
                            @endforeach
                            <label for="statement-period-{{ $rid }}" class="mlabel">Kỳ sao kê</label>
                            <select id="statement-period-{{ $rid }}"
                                    name="period[{{ $rid }}]"
                                    data-testid="statement-period-select-{{ $rid }}"
                                    aria-label="Kỳ sao kê {{ $row['name'] }}"
                                    onchange="this.form.submit()"
                                    class="f-select">
                                @foreach ($row['periods'] as $option)
                                    <option value="{{ $option['period_start'] }}"
                                            title="{{ $option['start_label'] }} – {{ $option['end_label'] }}"
                                            @selected($option['period_start'] === $row['period']['period_start'])>
                                        {{ mb_substr($option['start_label'], 0, 5) }} &ndash; {{ mb_substr($option['end_label'], 0, 5) }}@if ($option['is_current']) (kỳ hiện tại)@endif
                                    </option>
                                @endforeach
                            </select>
                            <button type="submit" x-show="false" data-testid="statement-period-apply-{{ $rid }}" class="btn" style="margin-top:6px">Xem</button>
                        </form>
                        <p class="sr-only" data-testid="statement-period-label-{{ $rid }}">
                            Kỳ {{ $row['period_bounds']['start_label'] }} &ndash; {{ $row['period_bounds']['end_label'] }}
                        </p>
                    </div>

                    {{-- ═══ SỐ LIỆU ═══ Mặc định chỉ HIỂN THỊ. Bấm "Nhập sao kê"/"Sửa" ⇒ ô
                         nhập hiện ngay tại chỗ, bấm "Lưu" mới gửi (không sửa trực tiếp). --}}
                    <div class="c-spend">
                        <span class="mlabel">Chi tiêu</span>
                        <div class="ro" x-show="openId !== {{ $rid }}" data-testid="statement-spend"><x-credit-card.money :value="$payment['actual_spend']" /></div>
                        @if ($row['editable'])
                            <input id="statement-spend-{{ $rid }}" name="actual_spend"
                                   type="text" inputmode="decimal" autocomplete="off"
                                   class="f-money"
                                   @input="ccMoneyLiveFormat($event.target)"
                                   x-show="openId === {{ $rid }}" x-cloak
                                   value="{{ CreditCardMoneyFormatter::input($statement['actual_spend'] ?? null, $ccUserId) }}"
                                   aria-label="Tổng sao kê {{ $row['name'] }}"
                                   :disabled="busyId === {{ $rid }}"
                                   :class="{ 'is-error': errorId === {{ $rid }} && errors.actual_spend }"
                                   @keydown.enter.prevent="save({{ $rid }}, true)">
                            <span class="ferr" x-show="errorId === {{ $rid }} && errors.actual_spend" x-cloak x-text="errors.actual_spend"></span>
                        @endif
                    </div>

                    <div class="c-reward">
                        <span class="mlabel">Hoàn tiền</span>
                        <div class="ro money" x-show="openId !== {{ $rid }}" data-testid="statement-reward"><x-credit-card.money :value="$payment['actual_reward']" /></div>
                        @if ($row['editable'])
                            <input id="statement-reward-{{ $rid }}" name="actual_reward"
                                   type="text" inputmode="decimal" autocomplete="off"
                                   class="f-money cb"
                                   @input="ccMoneyLiveFormat($event.target)"
                                   x-show="openId === {{ $rid }}" x-cloak
                                   value="{{ CreditCardMoneyFormatter::input($statement['actual_reward'] ?? null, $ccUserId) }}"
                                   aria-label="Số tiền hoàn {{ $row['name'] }}"
                                   :disabled="busyId === {{ $rid }}"
                                   :class="{ 'is-error': errorId === {{ $rid }} && errors.actual_reward }"
                                   @keydown.enter.prevent="save({{ $rid }}, true)">
                            <span class="ferr" x-show="errorId === {{ $rid }} && errors.actual_reward" x-cloak x-text="errors.actual_reward"></span>
                        @endif
                    </div>

                    {{-- ═══ DƯ NỢ ═══ Số server tính (`closing_balance`). `data-statement-id`
                         cho JS biết dòng đã có sao kê hay chưa (POST khi nhập, PATCH khi sửa). --}}
                    <div class="c-debt">
                        <span class="mlabel">Dư nợ</span>
                        <div class="debt"
                             data-testid="statement-closing-balance"
                             data-statement-id="{{ $payment['statement_id'] ?? '' }}"><x-credit-card.money :value="$payment['closing_balance']" /></div>
                    </div>

                    {{-- ═══ HẠN THANH TOÁN ═══ Chỉ hiện SỐ NGÀY (trạng thái đã có ô riêng).
                         Câu đầy đủ + cảnh báo + "đã thanh toán" vẫn render cho trình đọc màn
                         hình (`sr-only`) và luôn do SERVER chốt. --}}
                    @php
                        // Đã trả vẫn cho biết còn mấy ngày tới hạn (hạn đã qua ⇒ để trống).
                        $ccPaidDays = ($payment['is_paid'] && $payment['due_date'] !== null)
                            ? (int) \Carbon\CarbonImmutable::parse($today)->diffInDays(\Carbon\CarbonImmutable::parse($payment['due_date']), false)
                            : null;
                        if ($ccPaidDays !== null && $ccPaidDays < 0) { $ccPaidDays = null; }
                        $ccDue = match (true) {
                            $payment['due_date'] === null => ['—', 'neutral', null],
                            $payment['is_paid'] => [$ccPaidDays === null ? '' : ($ccPaidDays === 0 ? 'Hôm nay' : 'Còn '.$ccPaidDays.' ngày'), 'settled', mb_substr((string) $payment['due_label'], 0, 5)],
                            $payment['days_to_due'] < 0 => ['Quá hạn '.(-$payment['days_to_due']).' ngày', 'danger', mb_substr((string) $payment['due_label'], 0, 5)],
                            $payment['days_to_due'] === 0 => ['Hôm nay', 'danger', mb_substr((string) $payment['due_label'], 0, 5)],
                            default => ['Còn '.$payment['days_to_due'].' ngày', $payment['state'] === 'reminding' ? 'warning' : 'neutral', mb_substr((string) $payment['due_label'], 0, 5)],
                        };
                    @endphp
                    <div class="c-due">
                        <span class="due-days tone-{{ $ccDue[1] }}" data-due-days><span data-due-days-text>{{ $ccDue[0] }}</span></span>
                        <span class="due-date" data-due-date>{{ $ccDue[2] }}</span>

                        @if ($payment['due_line'] !== null)
                            <span class="sr-only" data-payment-due-line>{{ $payment['due_line'] }}</span>
                        @endif

                        <div @class([
                                'sr-only',
                                'hidden' => $paymentAlert === null,
                                'border-red-300 bg-red-50 text-red-800' => $paymentAlert !== null && $paymentAlert['tone'] === 'danger',
                                'border-amber-300 bg-amber-50 text-amber-900' => $paymentAlert !== null && $paymentAlert['tone'] !== 'danger',
                            ])
                             data-testid="payment-alert-{{ $rid }}"
                             data-payment-alert>
                            <p data-payment-alert-title>{{ $paymentAlert['title'] ?? '' }}</p>
                            <p @class(['hidden' => ($paymentAlert['detail'] ?? null) === null])
                               data-payment-alert-detail>{{ $paymentAlert['detail'] ?? '' }}</p>
                        </div>

                        <p @class(['sr-only', 'hidden' => ! $payment['is_paid']])
                           data-testid="payment-paid-{{ $rid }}"
                           data-payment-paid>&#10003; ĐÃ THANH TOÁN</p>
                    </div>

                    {{-- ═══ TRẠNG THÁI THANH TOÁN ═══ MỘT select (hai trạng thái loại trừ
                         nhau). Đổi ⇒ lưu ngay. Kỳ chưa có dòng sao kê vẫn chọn được
                         "Đã thanh toán" — server tự tạo dòng 0/0/0. --}}
                    <div class="c-status"
                         data-testid="payment-controls-{{ $rid }}"
                         data-payment-controls
                         data-payment-state="{{ json_encode($payment) }}">
                        <select id="payment-status-{{ $rid }}"
                                data-payment-status
                                aria-label="Trạng thái thanh toán {{ $row['name'] }}"
                                @change="savePayment({{ $rid }})"
                                @class(['f-status', 'paid' => $payment['is_paid']])>
                            @foreach (\App\Models\CreditCard\CreditCardStatement::PAYMENT_STATUS_LABELS as $value => $label)
                                <option value="{{ $value }}" @selected($payment['status'] === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                        <p class="stat"
                           data-testid="payment-save-status-{{ $rid }}"
                           data-payment-status-line
                           x-text="paymentLabel({{ $rid }}).label"
                           :class="'tone-' + paymentLabel({{ $rid }}).tone"></p>
                    </div>

                    {{-- ═══ THAO TÁC ═══ "Nhập sao kê"/"Sửa" mở ô nhập; khi đang nhập là Lưu/Huỷ. --}}
                    <div class="c-acts">
                        @if (! $row['editable'])
                            <span class="st-locked">Kỳ đã chốt, không sửa được</span>
                        @else
                            {{-- Nhãn theo `statement_exists`: dòng 0/0/0 sinh ra từ "đã trả"
                                 vẫn là dòng thật cần sửa được. --}}
                            <button type="button" class="btn"
                                    data-testid="statement-edit-{{ $rid }}"
                                    x-show="openId !== {{ $rid }}"
                                    @click="openEdit({{ $rid }})"
                                    :disabled="busyId === {{ $rid }}">{{ $payment['statement_exists'] ? 'Sửa' : 'Nhập sao kê' }}</button>
                            <button type="button" class="btn btn-primary" x-show="openId === {{ $rid }}" x-cloak
                                    :disabled="busyId === {{ $rid }}"
                                    @click="save({{ $rid }}, true)">
                                <span x-text="busyId === {{ $rid }} ? 'Đang lưu…' : 'Lưu'">Lưu</span>
                            </button>
                            <button type="button" class="btn" x-show="openId === {{ $rid }}" x-cloak
                                    @click="cancelEdit({{ $rid }})">Huỷ</button>
                        @endif
                    </div>

                    {{-- Dòng nhẹ phân biệt "0 vì chưa nhập" với "0 vì đã nhập". Luôn render
                         + `hidden` để nhập số xong là tắt ngay tại chỗ. --}}
                    <p @class(['st-note', 'hidden' => $payment['statement_data_entered']])
                       data-testid="statement-no-data-{{ $rid }}"
                       data-payment-no-data>Chưa nhập sao kê thực tế cho kỳ này — số tiền ở trên là mặc định 0.</p>

                    {{-- GHI CHÚ CỦA THẺ — chung mọi kỳ (số TK thanh toán, mật khẩu sao kê…).
                         Lưu mã hoá, sửa bằng endpoint riêng; ẩn cả loạt bằng `.notes-off`. --}}
                    <div class="st-usernote" :class="{ 'has-note': !! cardNotes[{{ $rid }}] }"
                         data-testid="card-note-{{ $rid }}">
                        <div class="nv" x-show="noteEditId !== {{ $rid }}">
                            <span class="nt" data-card-note-text
                                  x-text="cardNotes[{{ $rid }}] || 'Chưa có ghi chú cho thẻ này'">{{ $row['note'] ?: 'Chưa có ghi chú cho thẻ này' }}</span>
                            <button type="button" class="linkbtn" data-testid="card-note-edit-{{ $rid }}"
                                    @click="openNote({{ $rid }})"
                                    x-text="cardNotes[{{ $rid }}] ? 'Sửa ghi chú' : '+ Thêm ghi chú'">{{ $row['note'] ? 'Sửa ghi chú' : '+ Thêm ghi chú' }}</button>
                        </div>
                        <div class="ne" x-show="noteEditId === {{ $rid }}" x-cloak>
                            <textarea rows="3" maxlength="500" x-model="noteDraft" :disabled="noteBusy"
                                      data-testid="card-note-input-{{ $rid }}"
                                      aria-label="Ghi chú thẻ {{ $row['name'] }}"
                                      placeholder="VD: TK thanh toán 0123456789 (VCB) · mật khẩu mở sao kê: ddmmyy…"></textarea>
                            <span class="ferr" x-show="noteError" x-cloak x-text="noteError"></span>
                            <div class="na">
                                <span class="cnt" x-text="noteDraft.length + '/500'"></span>
                                <button type="button" class="btn" @click="cancelNote()" :disabled="noteBusy">Huỷ</button>
                                <button type="button" class="btn btn-primary" data-testid="card-note-save-{{ $rid }}"
                                        @click="saveNote({{ $rid }})" :disabled="noteBusy">
                                    <span x-text="noteBusy ? 'Đang lưu…' : 'Lưu'">Lưu</span>
                                </button>
                            </div>
                        </div>
                    </div>

                    @if ($row['editable'])
                        {{-- Chi tiết dòng: thanh toán tối thiểu + ghi chú + xoá + lưu. Mobile còn là nơi
                             hiện hai ô tiền (xem CSS `.is-open`). --}}
                        <div class="c-extra" x-show="openId === {{ $rid }}" x-cloak>
                            <label class="fld" for="statement-minimum-{{ $rid }}">
                                Thanh toán tối thiểu (không bắt buộc)
                                <input id="statement-minimum-{{ $rid }}" name="minimum_payment"
                                       type="text" inputmode="decimal" autocomplete="off"
                                       class="f-money"
                                       @input="ccMoneyLiveFormat($event.target)"
                                       value="{{ ($statement['minimum_payment'] ?? null) === null ? '' : CreditCardMoneyFormatter::input($statement['minimum_payment'], $ccUserId) }}"
                                       :disabled="busyId === {{ $rid }}"
                                       :class="{ 'is-error': errorId === {{ $rid }} && errors.minimum_payment }"
                                       placeholder="Theo sao kê của ngân hàng"
                                       @keydown.enter.prevent="save({{ $rid }}, true)">
                                <span class="ferr" x-show="errorId === {{ $rid }} && errors.minimum_payment" x-cloak x-text="errors.minimum_payment"></span>
                            </label>
                            <p class="hint" style="margin:0">
                                Số tiền còn phải trả sẽ được hệ thống tính và hiển thị ngay sau khi lưu (Dư nợ = Tổng sao kê − Số tiền hoàn).
                            </p>
                            <div class="acts">
                                {{-- "Xoá" LUÔN render, chỉ ẩn khi chưa có dòng — đánh dấu "đã trả"
                                     tạo dòng ngay trong phiên, xem `syncDeleteButton()`. --}}
                                <button type="button"
                                        @class(['btn btn-danger', 'hidden' => ! $payment['statement_exists']])
                                        data-testid="statement-delete-{{ $rid }}"
                                        @click="removeStatement({{ $rid }})"
                                        :disabled="busyId === {{ $rid }}">Xoá sao kê kỳ này</button>
                            </div>
                        </div>
                    @endif
                </div>
            @empty
                <div class="st-empty">
                    <p style="margin:0">Bạn chưa có thẻ tín dụng nào để lấy sao kê.</p>
                    <a href="{{ route('credit-cards.manage') }}" class="btn btn-primary" style="margin-top:12px">Thêm thẻ ở Quản lý thẻ</a>
                </div>
            @endforelse
            </div>
            </div>

            {{-- Không thẻ nào khớp từ khoá / tab trạng thái. --}}
            <div x-show="cardQuery.trim() !== '' && cardMatchCount === 0"
                 x-cloak
                 data-testid="card-search-empty"
                 class="st-empty">
                Không tìm thấy thẻ phù hợp
            </div>
            <div x-show="cardQuery.trim() === '' && stTab !== 'all' && cardMatchCount === 0"
                 x-cloak class="st-empty" data-testid="statements-filter-empty">
                <span x-text="stTab === 'due' ? 'Không có thẻ nào chưa trả.' : 'Chưa có thẻ nào đã thanh toán.'"></span>
            </div>
        </section>
    </div>

    {{-- ═════════════ TAB: HẠN MỨC VÀ DƯ NỢ ═════════════
         Chỉ đọc. Dư nợ tính theo HÔM NAY (kỳ đang chạy + kỳ vừa chốt chưa trả + kỳ cũ
         còn "Chưa trả"), KHÁC ô "Dư nợ" của tab Sao kê vốn là dư nợ của kỳ đang xem.
         Mọi số do `CreditCardBalanceService` tính; view chỉ chọn màu. Dùng lại lưới
         `.fee-row` (cùng vị trí cột c-fee / c-date / c-prog / c-acts). --}}
    <div x-data="{
             limitQuery: '',
             detailId: null,
             cardMatches(el) {
                 const keyword = ccNormalizeSearch(this.limitQuery);
                 return keyword === '' || ccNormalizeSearch(el?.dataset?.cardSearch).includes(keyword);
             },
             get limitMatchCount() { return ccCardSearchMatchCount(this, 'limit-row'); },
         }"
         id="statements-panel-limits"
         role="tabpanel"
         aria-labelledby="statements-tab-limits"
         x-show="ccTab === 'limits'"
         x-cloak
         style="display:flex;flex-direction:column;gap:16px"
         data-testid="limits-panel"
         x-ref="cardList">

        <section class="st-kpis" aria-label="Tổng hợp hạn mức" data-testid="limits-kpis">
            <div class="panel st-kpi">
                <div class="l">Tổng hạn mức</div>
                <div class="v"><x-credit-card.money :value="$limitKpi['limit']" /></div>
                <div class="s">{{ $limitKpi['with_limit'] }} / {{ count($limitRows) }} thẻ đã khai hạn mức</div>
            </div>
            <div class="panel st-kpi due">
                <div class="l">Dư nợ hiện tại</div>
                <div class="v" data-testid="limits-kpi-debt"><x-credit-card.money :value="$limitKpi['debt']" /></div>
                <div class="s">Kỳ đang chạy + các kỳ chưa thanh toán</div>
            </div>
            <div class="panel st-kpi cb">
                <div class="l">Khả dụng</div>
                <div class="v" data-testid="limits-kpi-available"><x-credit-card.money :value="$limitKpi['available']" /></div>
                <div class="s">
                    @if ($limitKpi['percent'] === null)
                        Chưa có thẻ nào khai hạn mức
                    @else
                        Còn {{ \App\Support\CreditCard\CreditCardPercentFormatter::text($limitKpi['percent']) }} tổng hạn mức
                    @endif
                </div>
            </div>
            <div class="panel st-kpi next">
                <div class="l">Cần chú ý</div>
                <div class="v">{{ $limitKpi['over'] + $limitKpi['low'] }} thẻ</div>
                <div class="s">{{ $limitKpi['over'] }} vượt hạn mức · {{ $limitKpi['low'] }} còn dưới 20%</div>
            </div>
        </section>

        <section class="panel st-list" aria-labelledby="limit-h">
            <div class="st-list-head">
                <div class="row1">
                    <h2 id="limit-h">Hạn mức và dư nợ các thẻ <span>({{ count($limitRows) }})</span></h2>
                    <a href="{{ route('credit-cards.manage') }}" class="linkbtn" style="display:inline-flex;align-items:center">Khai hạn mức ở Quản lý thẻ →</a>
                </div>
                @if (count($limitRows) > 0)
                    <div class="st-tools">
                        <label class="search">
                            <x-credit-card.icon name="search" :size="16" />
                            <span class="sr-only">Tìm thẻ tín dụng</span>
                            <input type="search"
                                   inputmode="search"
                                   x-model="limitQuery"
                                   data-testid="limit-search-input"
                                   placeholder="Tìm tên thẻ hoặc ngân hàng...">
                        </label>
                    </div>
                @endif
            </div>

            <div class="st-scroll">
            <div class="st-grid" style="min-width:0">
                @if (count($limitRows) > 0)
                    <div class="fee-head" aria-hidden="true">
                        <span>Thẻ</span><span>Hạn mức</span><span>Dư nợ hiện tại</span>
                        <span>Khả dụng</span><span></span>
                    </div>
                @endif

            @forelse ($limitRowsSorted as $lim)
                @php
                    $lid = (int) $lim['id'];
                    $ccHasLimit = $lim['credit_limit'] !== null;
                    $ccLimitBar = $ccHasLimit ? min(100, max(0, (float) $lim['available_percent'])) : 0;
                @endphp

                <div class="fee-row"
                     data-testid="limit-row"
                     data-card-id="{{ $lid }}"
                     data-card-search="{{ mb_strtolower(\Illuminate\Support\Str::ascii(($lim['name'] ?: 'Thẻ tín dụng').' '.($lim['bank'] ?? ''))) }}"
                     x-show="cardMatches($el)">

                    <div class="c-card">
                        <span class="chip-color" style="background:{{ $ccColors[$lid] ?? '#667085' }}"></span>
                        <div style="min-width:0">
                            <div class="n">{{ $lim['name'] }}</div>
                            <div class="h">
                                {{ collect([$lim['bank'] ?: null, $lim['card_number_last4'] ? '•••• '.$lim['card_number_last4'] : null])->filter()->implode(' · ') ?: 'Thẻ tín dụng' }}
                            </div>
                        </div>
                    </div>

                    <div class="c-fee">
                        <div class="mlabel">Hạn mức</div>
                        <div class="v" data-testid="limit-credit-limit">
                            @if ($ccHasLimit)
                                <x-credit-card.money :value="$lim['credit_limit']" />
                            @else
                                <span class="none">Chưa khai</span>
                            @endif
                        </div>
                    </div>

                    <div class="c-date">
                        <div class="mlabel">Dư nợ hiện tại</div>
                        <div class="v" data-testid="limit-debt"><x-credit-card.money :value="$lim['debt']" /></div>
                        @if ($lim['older_count'] > 0)
                            <div class="fee-days warn">{{ $lim['older_count'] }} kỳ cũ chưa thanh toán</div>
                        @elseif ($lim['has_estimate'])
                            <div class="fee-days muted">Có phần ước tính từ giao dịch</div>
                        @endif
                    </div>

                    <div class="c-prog fee-prog">
                        <div class="cap">Khả dụng / Hạn mức</div>
                        <div class="amt" data-testid="limit-available">
                            @if (! $ccHasLimit)
                                <span class="none" style="font-size:13px">Chưa khai hạn mức</span>
                            @else
                                <span style="color:{{ $ccLimitTone($lim['available_percent']) }}"><x-credit-card.money :value="$lim['available']" /></span><span class="sep">/</span><x-credit-card.money :value="$lim['credit_limit']" />
                            @endif
                        </div>
                        <div class="bar"><span class="fill" style="width: {{ $ccLimitBar }}%; background: {{ $ccLimitTone($lim['available_percent']) }}"></span></div>
                        <div class="line">
                            @if (! $ccHasLimit)
                                <span>Khai hạn mức ở Quản lý thẻ để tính khả dụng</span>
                            @elseif ($lim['over_limit'])
                                <span style="color:var(--danger);font-weight:600">Vượt hạn mức <x-credit-card.money :value="\App\Support\CreditCard\Decimal::subtract($lim['debt'], $lim['credit_limit'])" /></span>
                            @else
                                <span><b data-testid="limit-percent">Còn {{ \App\Support\CreditCard\CreditCardPercentFormatter::text($lim['available_percent']) }}</b></span>
                                <span>Đã dùng <b class="num"><x-credit-card.money :value="$lim['debt']" /></b></span>
                            @endif
                        </div>
                    </div>

                    <div class="c-acts">
                        <button type="button" class="btn"
                                data-testid="limit-detail-{{ $lid }}"
                                @click="detailId = detailId === {{ $lid }} ? null : {{ $lid }}"
                                x-text="detailId === {{ $lid }} ? 'Thu gọn' : 'Chi tiết'">Chi tiết</button>
                    </div>

                    {{-- CHI TIẾT: dư nợ gồm những kỳ nào, lấy số từ đâu. --}}
                    <div class="c-detail" x-show="detailId === {{ $lid }}" x-cloak>
                        <div class="fee-parts" data-testid="limit-parts-{{ $lid }}">
                            @foreach ($lim['parts'] as $part)
                                <div>
                                    <div class="l">
                                        {{ match ($part['kind']) { 'current' => 'Kỳ đang chạy', 'previous' => 'Kỳ vừa chốt', default => 'Kỳ cũ chưa thanh toán' } }}
                                    </div>
                                    <div class="v2"><x-credit-card.money :value="$part['amount']" /></div>
                                    <ul>
                                        <li>Kỳ {{ $part['start_label'] }} – {{ $part['end_label'] }}</li>
                                        <li>
                                            {{ match ($part['source']) {
                                                'paid' => 'Đã thanh toán — không tính vào dư nợ',
                                                'statement' => 'Theo sao kê bạn đã nhập (chi tiêu − hoàn tiền)',
                                                default => 'Ước tính theo giao dịch đã nhập',
                                            } }}
                                        </li>
                                        @if ($part['kind'] !== 'current' && $part['source'] !== 'paid' && $part['due_label'])
                                            <li>Hạn thanh toán {{ $part['due_label'] }}</li>
                                        @endif
                                    </ul>
                                </div>
                            @endforeach
                            @if ($lim['parts'] === [])
                                <div><div class="l">Thẻ chưa có ngày sao kê và chưa có sao kê nào chưa thanh toán.</div></div>
                            @endif
                        </div>
                        <p class="fee-small" style="margin:0;color:var(--muted-2)">
                            Dư nợ là số ước tính theo sao kê và giao dịch bạn đã nhập, không phải số dư thật của ngân hàng.
                            Kỳ đã đánh dấu “Đã thanh toán” ở tab Sao kê không được tính. Kỳ cũ chỉ được tính khi có sao kê
                            đang để “Chưa thanh toán”. Giao dịch “Hoàn tiền” và “Huỷ giao dịch” được trừ khỏi dư nợ.
                        </p>
                    </div>
                </div>
            @empty
                <div class="st-empty">
                    <p style="margin:0">Bạn chưa có thẻ tín dụng nào.</p>
                    <a href="{{ route('credit-cards.manage') }}" class="btn btn-primary" style="margin-top:12px">Thêm thẻ ở Quản lý thẻ</a>
                </div>
            @endforelse
            </div>
            </div>

            <div x-show="limitQuery.trim() !== '' && limitMatchCount === 0"
                 x-cloak
                 data-testid="limit-search-empty"
                 class="st-empty">
                Không tìm thấy thẻ phù hợp
            </div>
        </section>
    </div>

    {{-- ═════════════ TAB 2: PHÍ THƯỜNG NIÊN & CHI TIÊU TÍCH LŨY ═════════════
         Cùng danh sách thẻ + thứ tự sort với tab Sao kê, số liệu khác: cấu hình phí
         thường niên (khai ở Quản lý thẻ) + tiến độ lũy kế tới ngưỡng miễn phí. Mọi
         số do `CreditCardCumulativeSpendService` tính. Ô tìm kiếm riêng (`feeQuery`)
         vì ô của Sao kê gắn cứng `x-model="cardQuery"`. --}}
    <div x-data="creditCardAnnualFees(@js(['url' => $cumulativeSpendUrl]))"
         id="statements-panel-fees"
         role="tabpanel"
         aria-labelledby="statements-tab-fees"
         x-show="ccTab === 'fees'"
         x-cloak
         style="display:flex;flex-direction:column;gap:16px"
         data-testid="fees-panel"
         x-ref="cardList">

        <section class="st-kpis" aria-label="Tổng hợp phí thường niên" data-testid="fees-kpis">
            <div class="panel st-kpi">
                <div class="l">Phí thường niên đã khai</div>
                <div class="v"><x-credit-card.money :value="$feeKpi['fee']" /></div>
                <div class="s">{{ $feeKpi['fee_n'] }} / {{ count($feeRows) }} thẻ có khai phí</div>
            </div>
            <div class="panel st-kpi cb">
                <div class="l">Đã đạt ngưỡng miễn phí</div>
                <div class="v">{{ $feeKpi['reached'] }} / {{ $feeKpi['with_threshold'] }} thẻ</div>
                <div class="s">Theo chi tiêu lũy kế hiện tại</div>
            </div>
            <div class="panel st-kpi next">
                <div class="l">Sắp tính phí (≤ 30 ngày)</div>
                <div class="v">{{ $feeKpi['soon'] }} thẻ</div>
                <div class="s">{{ $feeKpi['soon_date'] === null ? 'Không có thẻ sắp tính phí' : 'Gần nhất '.\Carbon\CarbonImmutable::parse($feeKpi['soon_date'])->format('d/m/Y') }}</div>
            </div>
            <div class="panel st-kpi due">
                <div class="l">Còn thiếu để miễn phí</div>
                <div class="v"><x-credit-card.money :value="$feeKpi['remaining']" /></div>
                <div class="s">Tổng các thẻ chưa đạt ngưỡng</div>
            </div>
        </section>

        <div x-show="error" x-cloak class="err-box">
            <p style="margin:0" x-text="error"></p>
        </div>

        <section class="panel st-list" aria-labelledby="fee-h">
            <div class="st-list-head">
                <div class="row1">
                    <h2 id="fee-h">Phí thường niên các thẻ <span>({{ count($feeRows) }})</span></h2>
                    <a href="{{ route('credit-cards.manage') }}" class="linkbtn" style="display:inline-flex;align-items:center">Khai phí ở Quản lý thẻ →</a>
                </div>
                @if (count($feeRows) > 0)
                    <div class="st-tools">
                        <label class="search">
                            <x-credit-card.icon name="search" :size="16" />
                            <span class="sr-only">Tìm thẻ tín dụng</span>
                            <input type="search"
                                   inputmode="search"
                                   x-model="feeQuery"
                                   data-testid="fee-search-input"
                                   placeholder="Tìm tên thẻ hoặc ngân hàng...">
                        </label>
                    </div>
                @endif
            </div>

            <div class="st-scroll">
            <div class="st-grid" style="min-width:0">
                @if (count($feeRows) > 0)
                    <div class="fee-head" aria-hidden="true">
                        <span>Thẻ</span><span>Phí thường niên</span><span>Ngày tính phí</span>
                        <span>Chi tiêu lũy kế / Ngưỡng miễn phí</span><span></span>
                    </div>
                @endif

            @forelse ($feeRows as $fee)
                @php
                    $fid = (int) $fee['id'];
                    // Nhãn mốc: ngày lấy từ ngày chốt sao kê kỳ trước (server suy).
                    $ccBaselineLabel = $fee['baseline_date_label'] === null
                        ? 'Chi tiêu lũy kế tính đến hết kỳ trước (chưa xác định ngày chốt sao kê kỳ trước)'
                        : 'Chi tiêu lũy kế tính đến hết kỳ trước (đến ngày '.$fee['baseline_date_label'].')';
                    // Nhãn số "đến hết kỳ trước" = ngày chốt kỳ trước HIỆN TẠI (mốc + các kỳ đã chốt sau mốc).
                    // Lưu form cũng đóng dấu đúng ngày này nếu số thay đổi.
                    $ccThroughLabel = $fee['through_previous_label'] === null
                        ? $ccBaselineLabel
                        : 'Chi tiêu lũy kế tính đến hết kỳ trước (đến ngày '.$fee['through_previous_label'].')';

                    // Tiến độ chỉ có nghĩa khi đã có mốc lũy kế VÀ ngưỡng dương. Thanh
                    // kẹp 0–100%; phần trăm chữ vẫn là số thật.
                    $ccHasProgress = $fee['progress_percent'] !== null;
                    $ccPercentText = $ccHasProgress
                        ? \App\Support\CreditCard\CreditCardPercentFormatter::text($fee['progress_percent'])
                        : null;
                    $ccBarWidth = $ccHasProgress ? min(100, max(0, (float) $fee['progress_percent'])) : 0;

                    $ccFeeStatus = $fee['next_annual_fee_status'];
                    $ccFeeDays = $fee['next_annual_fee_days'];
                    $ccFeeDaysClass = match (true) {
                        $ccFeeStatus === 'today' => 'warn',
                        $ccFeeStatus === 'upcoming' && $ccFeeDays !== null && $ccFeeDays <= 30 => 'warn',
                        $ccFeeStatus === 'upcoming' => 'good',
                        default => 'muted',
                    };
                @endphp

                <div class="fee-row"
                     data-testid="fee-row"
                     data-card-id="{{ $fid }}"
                     data-card-search="{{ mb_strtolower(\Illuminate\Support\Str::ascii(($fee['name'] ?: 'Thẻ tín dụng').' '.($fee['bank'] ?? ''))) }}"
                     x-show="feeMatches($el)">

                    <div class="c-card">
                        <span class="chip-color" style="background:{{ $ccColors[$fid] ?? '#667085' }}"></span>
                        <div style="min-width:0">
                            <div class="n">{{ $fee['name'] }}</div>
                            <div class="h">
                                {{ collect([$fee['bank'] ?: null, $fee['card_number_last4'] ? '•••• '.$fee['card_number_last4'] : null])->filter()->implode(' · ') ?: 'Thẻ tín dụng' }}
                            </div>
                        </div>
                    </div>

                    <div class="c-fee">
                        <div class="mlabel">Phí thường niên</div>
                        <div class="v">
                            @if ($fee['annual_fee'] === null)
                                <span class="none">Chưa khai</span>
                            @else
                                <x-credit-card.money :value="$fee['annual_fee']" />
                            @endif
                        </div>
                    </div>

                    <div class="c-date">
                        <div class="mlabel">Ngày tính phí tiếp theo</div>
                        <div class="v">
                            @if ($fee['next_annual_fee_date'] === null)
                                <span class="none">Chưa khai</span>
                            @else
                                {{ \Carbon\CarbonImmutable::parse($fee['next_annual_fee_date'])->format('d/m/Y') }}
                            @endif
                        </div>
                    </div>

                    {{-- TIẾN ĐỘ: tổng chi tiêu lũy kế hiện tại trên ngưỡng. Thiếu mốc hoặc
                         ngưỡng ⇒ nói rõ, KHÔNG vẽ tiến độ giả từ số 0. --}}
                    <div class="c-prog fee-prog">
                        <div class="cap">Chi tiêu lũy kế hiện tại / Chi tiêu cần đạt</div>
                        <div class="amt">
                            @if ($fee['cumulative'] === null)
                                <span class="none" style="font-size:13px">Chưa đủ dữ liệu để tính</span>
                            @else
                                <x-credit-card.money :value="$fee['cumulative']" /><span class="sep">/</span>@if ($fee['threshold'] === null)<span class="none" style="font-size:13px">Chưa khai ngưỡng</span>@else<x-credit-card.money :value="$fee['threshold']" />@endif
                            @endif
                        </div>
                        <div @class(['bar', 'reached' => $fee['reached']])><span class="fill" style="width: {{ $ccBarWidth }}%"></span></div>
                        <div class="line">
                            @if (! $ccHasProgress)
                                <span>Chưa đủ dữ liệu để tính tiến độ</span>
                            @elseif ($fee['reached'])
                                <span class="ok">Đã đạt ngưỡng chi tiêu</span>
                                <span class="num">{{ $ccPercentText }}</span>
                            @else
                                <span><b>Đạt {{ $ccPercentText }}</b></span>
                                <span>Còn <b class="num"><x-credit-card.money :value="$fee['remaining']" /></b></span>
                            @endif
                        </div>
                        {{-- Số ngày tới kỳ tính phí — NGAY DƯỚI dòng tiến độ. Trạng thái +
                             số ngày server đã tính; chỉ chọn màu nhấn. --}}
                        <div class="fee-days {{ $ccFeeDaysClass }}">
                            @if ($ccFeeStatus === 'upcoming')
                                Còn {{ $ccFeeDays }} ngày đến kỳ tính phí thường niên
                            @elseif ($ccFeeStatus === 'today')
                                Đến hạn tính phí thường niên hôm nay
                            @elseif ($ccFeeStatus === 'past')
                                Đã qua ngày tính phí thường niên
                            @else
                                Chưa khai báo ngày tính phí thường niên
                            @endif
                        </div>
                    </div>

                    <div class="c-acts">
                        <button type="button" class="btn"
                                data-testid="fee-detail-{{ $fid }}"
                                @click="detailId = detailId === {{ $fid }} ? null : {{ $fid }}"
                                x-text="detailId === {{ $fid }} ? 'Thu gọn' : 'Chi tiết'">Chi tiết</button>
                    </div>

                    {{-- CHI TIẾT cấu thành con số lũy kế + cập nhật mốc. --}}
                    <div class="c-detail" x-show="detailId === {{ $fid }} || openId === {{ $fid }}" x-cloak>
                        <div class="fee-parts">
                            @if (! empty($fee['closed_periods']))
                                <div data-testid="fee-closed-periods-{{ $fid }}">
                                    <div class="l">Các kỳ đã chốt sau mốc (đã cộng vào lũy kế)</div>
                                    <div class="v2"><x-credit-card.money :value="$fee['closed_spend']" /></div>
                                    <ul>
                                        @foreach ($fee['closed_periods'] as $closed)
                                            <li>
                                                Kỳ {{ $closed['start_label'] }} – {{ $closed['end_label'] }}:
                                                <x-credit-card.money :value="$closed['amount']" />
                                                ({{ $closed['source'] === 'statement' ? 'theo sao kê' : 'theo giao dịch đã nhập' }})
                                            </li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endif
                            <div>
                                <div class="l">Chi tiêu kỳ hiện tại</div>
                                <div class="v2"><x-credit-card.money :value="$fee['period_spend']" /></div>
                                <ul><li>Kỳ {{ $fee['period']['start_label'] }} – {{ $fee['period']['end_label'] }}</li></ul>
                            </div>
                            <div data-testid="fee-threshold-{{ $fid }}">
                                <div class="l">Chi tiêu cần đạt</div>
                                <div class="v2">
                                    @if ($fee['threshold'] === null)
                                        <span class="none" style="font-weight:400">Chưa khai</span>
                                    @else
                                        <x-credit-card.money :value="$fee['threshold']" />
                                    @endif
                                </div>
                                @if ($fee['threshold_source'] === 'system')
                                    <ul><li>Mặc định theo thông tin hệ thống từ ngân hàng</li></ul>
                                @elseif ($fee['threshold_source'] === 'user')
                                    <ul><li>Bạn đã tự chỉnh{{ $fee['threshold_system'] !== null ? ' (hệ thống: '.\App\Support\CreditCard\CreditCardMoneyFormatter::input($fee['threshold_system'], $ccUserId).')' : '' }}</li></ul>
                                @endif
                            </div>
                            <div data-testid="fee-through-previous-{{ $fid }}">
                                <div class="l">{{ $ccThroughLabel }}</div>
                                <div class="v2">
                                    @if ($fee['baseline'] === null)
                                        <span class="none" style="font-weight:400">Chưa đặt</span>
                                    @else
                                        <x-credit-card.money :value="$fee['through_previous']" />
                                    @endif
                                </div>
                                {{-- Mốc khai từ kỳ cũ: nói rõ đã cộng các kỳ chốt sau đó, tránh hiểu nhầm "chỉ tính tới ngày cũ". --}}
                                @if ($fee['baseline'] !== null && ! empty($fee['closed_periods']))
                                    <ul>
                                        <li>Gồm số bạn khai{{ $fee['baseline_date_label'] ? ' (đến '.$fee['baseline_date_label'].')' : '' }}: <x-credit-card.money :value="$fee['baseline']" /></li>
                                        @foreach ($fee['closed_periods'] as $closed)
                                            <li>+ kỳ {{ $closed['start_label'] }} – {{ $closed['end_label'] }}: <x-credit-card.money :value="$closed['amount']" /></li>
                                        @endforeach
                                    </ul>
                                @endif
                                {{-- Nút cập nhật đặt NGAY CẠNH số liệu mốc; mỗi thẻ một nút. --}}
                                <button type="button" class="btn btn-soft"
                                        data-testid="fee-edit-{{ $fid }}"
                                        @click="openEdit({{ $fid }})"
                                        :disabled="busyId === {{ $fid }}">
                                    Cập nhật chi tiêu lũy kế
                                </button>
                            </div>
                        </div>

                        @if ($fee['note'] !== null && $fee['note'] !== '')
                            <p class="fee-small" style="margin:0;white-space:pre-line">{{ $fee['note'] }}</p>
                        @endif

                        <p class="fee-small" style="margin:0;color:var(--muted-2)">
                            Tiến độ chỉ dựa trên số bạn tự khai và chi tiêu trong kỳ hiện tại. Việc miễn phí thường niên còn
                            tuỳ chính sách ngân hàng (loại trừ một số loại giao dịch), nên con số này chỉ để tham khảo.
                        </p>

                        <form class="fee-form" x-show="openId === {{ $fid }}" x-cloak
                              @submit.prevent="save({{ $fid }})" novalidate>
                            <label for="fee-baseline-{{ $fid }}">
                                {{ $ccThroughLabel }} *
                                <input id="fee-baseline-{{ $fid }}" name="cumulative_spend_baseline"
                                       type="text" inputmode="decimal" autocomplete="off"
                                       class="f-money"
                                       @input="ccMoneyLiveFormat($event.target)"
                                       value="{{ CreditCardMoneyFormatter::input($fee['through_previous'], $ccUserId) }}"
                                       :disabled="busyId === {{ $fid }}"
                                       :class="{ 'is-error': errors.cumulative_spend_baseline }">
                                <span class="ferr" style="text-align:left" x-show="errors.cumulative_spend_baseline" x-cloak
                                      x-text="errors.cumulative_spend_baseline"></span>
                            </label>
                            <label for="fee-threshold-input-{{ $fid }}">
                                Chi tiêu cần đạt
                                <input id="fee-threshold-input-{{ $fid }}" name="annual_fee_waiver_spend"
                                       type="text" inputmode="decimal" autocomplete="off"
                                       class="f-money"
                                       @input="ccMoneyLiveFormat($event.target)"
                                       value="{{ CreditCardMoneyFormatter::input($fee['threshold_own'], $ccUserId) }}"
                                       placeholder="{{ $fee['threshold_system'] !== null ? 'Mặc định: '.CreditCardMoneyFormatter::input($fee['threshold_system'], $ccUserId) : 'Chưa có mặc định' }}"
                                       :disabled="busyId === {{ $fid }}"
                                       :class="{ 'is-error': errors.annual_fee_waiver_spend }">
                                <span class="ferr" style="text-align:left" x-show="errors.annual_fee_waiver_spend" x-cloak
                                      x-text="errors.annual_fee_waiver_spend"></span>
                            </label>
                            <label for="fee-note-{{ $fid }}">
                                Ghi chú (tuỳ chọn)
                                <textarea id="fee-note-{{ $fid }}" name="cumulative_spend_note" rows="1"
                                          :disabled="busyId === {{ $fid }}">{{ $fee['note'] }}</textarea>
                            </label>
                            <p class="fee-small" style="margin:0;flex-basis:100%">
                                Ngày chốt sao kê do hệ thống tự xác định theo kỳ trước. Số lũy kế bạn khai đã bao gồm kỳ
                                sao kê vừa chốt; hệ thống chỉ cộng thêm các kỳ sao kê sau đó. Nếu bạn chỉ sửa “Chi tiêu cần
                                đạt” hoặc ghi chú (giữ nguyên số lũy kế) thì mốc và ngày chốt được giữ nguyên. Để trống
                                “Chi tiêu cần đạt” để dùng mặc định theo thông tin hệ thống từ ngân hàng.
                            </p>
                            <div class="acts">
                                <button type="button" class="btn" @click="closeEdit({{ $fid }})">Huỷ</button>
                                <button type="submit" class="btn btn-primary" :disabled="busyId === {{ $fid }}">
                                    <span x-text="busyId === {{ $fid }} ? 'Đang lưu…' : 'Lưu'">Lưu</span>
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            @empty
                <div class="st-empty">
                    <p style="margin:0">Bạn chưa có thẻ tín dụng nào để theo dõi phí thường niên.</p>
                    <a href="{{ route('credit-cards.manage') }}" class="btn btn-primary" style="margin-top:12px">Thêm thẻ ở Quản lý thẻ</a>
                </div>
            @endforelse
            </div>
            </div>

            <div x-show="feeQuery.trim() !== '' && feeMatchCount === 0"
                 x-cloak
                 data-testid="fee-search-empty"
                 class="st-empty">
                Không tìm thấy thẻ phù hợp
            </div>
        </section>
    </div>
    </div>
</x-credit-card.layout>

@once
    <script>
        /**
         * Sao kê thực tế — nhập / sửa / xoá trên API.
         *
         * Thứ tự thẻ, kỳ sao kê, quyền sở hữu và số "dư nợ" đều do server trả về.
         * Trình duyệt chỉ gửi các ô người dùng thực sự nhập, rồi đọc lại đúng số
         * server đã ghi. KPI đầu trang chỉ CỘNG các số server đã trả của từng dòng.
         */
        function creditCardStatements(state) {
            return {
                urls: state.urls ?? {},
                today: state.today ?? '',

                /** id thẻ đang mở chi tiết/form; `null` = không dòng nào mở. */
                openId: null,
                /** id thẻ đang gọi API, để khoá ô cho đúng dòng đang bận. */
                busyId: null,
                /** Dòng có lỗi 422 gần nhất — để tô đỏ đúng ô của đúng dòng. */
                errorId: null,
                /** Dòng có thay đổi trong lúc đang lưu dòng khác — lưu tiếp sau đó. */
                pendingSave: {},
                error: '',
                errors: {},

                /** Lọc trạng thái: `all` | `due` | `paid`. */
                stTab: 'all',

                /** Hiện ghi chú của từng dòng (mặc định hiện; lựa chọn ẩn được nhớ ở localStorage). */
                showNotes: true,

                /** Ghi chú riêng của từng THẺ (chung mọi kỳ), khoá theo id thẻ. */
                cardNotes: state.notes ?? {},
                noteEditId: null,
                noteDraft: '',
                noteBusy: false,
                noteError: '',

                // Ô tìm kiếm thẻ ở Sao kê. Lọc CLIENT-SIDE trên danh sách thẻ server
                // đã sắp: rỗng ⇒ hiện tất cả, gõ ⇒ khớp tên HOẶC ngân hàng, bỏ dấu.
                cardQuery: '',

                /**
                 * Dòng thẻ có hiện không: khớp từ khoá (dùng chung `ccNormalizeSearch`)
                 * VÀ khớp tab trạng thái đang chọn.
                 */
                cardMatches(el) {
                    if (! this.statusMatches(el?.dataset?.cardId)) return false;

                    const keyword = ccNormalizeSearch(this.cardQuery);

                    if (keyword === '') return true;

                    return ccNormalizeSearch(el?.dataset?.cardSearch).includes(keyword);
                },

                /** Số dòng thẻ đang khớp từ khoá — để hiện empty state. */
                get cardMatchCount() {
                    return ccCardSearchMatchCount(this, 'statement-row');
                },

                /**
                 * Trạng thái thanh toán SERVER đã trả gần nhất, khoá theo id thẻ —
                 * mốc để kéo UI về khi lưu hỏng, và là nguồn của KPI + tab lọc.
                 */
                lastPayment: {},
                paymentSave: {},
                paymentTimers: {},
                paymentQueued: {},

                reminderDays: state.reminderDays ?? null,
                reminderOn: state.reminderEnabled !== false,
                reminderSave: { state: 'idle', message: '' },
                reminderTimer: null,

                init() {
                    try {
                        this.showNotes = localStorage.getItem('cc-statement-notes-hidden') !== '1';
                    } catch (e) {
                        // Không đọc được lựa chọn đã nhớ ⇒ giữ mặc định (hiện).
                    }

                    this.$watch('openId', (id) => {
                        if (id === null) { this.errors = {}; this.errorId = null; }
                    });

                    const reminder = document.querySelector('[data-payment-reminder-days]');

                    if (reminder) {
                        this.reminderDays = Number(reminder.value);
                    }

                    for (const node of document.querySelectorAll('[data-payment-state]')) {
                        const cardId = node.closest('[data-card-id]')?.dataset.cardId;

                        if (! cardId) continue;

                        try {
                            this.lastPayment[cardId] = JSON.parse(node.dataset.paymentState);
                        } catch (e) {
                            // JSON hỏng không được làm hỏng cả trang.
                        }
                    }
                },

                /** Dòng đã thanh toán chưa — theo payload server gần nhất. */
                isPaid(cardId) {
                    return !! this.lastPayment[cardId]?.is_paid;
                },

                statusMatches(cardId) {
                    if (this.stTab === 'all' || cardId === undefined) return true;

                    return this.stTab === 'paid' ? this.isPaid(cardId) : ! this.isPaid(cardId);
                },

                /**
                 * KPI tổng hợp. Chỉ CỘNG `closing_balance` / `actual_reward` mà server
                 * đã tính cho từng dòng — không có phép tính tiền nào khác ở đây.
                 */
                kpi() {
                    const out = { due: 0, dueCount: 0, paid: 0, paidCount: 0, reward: 0, nextLabel: '—', nextSub: 'Không có khoản chưa trả' };
                    let next = null;

                    for (const p of Object.values(this.lastPayment)) {
                        out.reward += Number(p.actual_reward ?? 0);

                        if (p.is_paid) {
                            out.paid += Number(p.closing_balance ?? 0);
                            out.paidCount += 1;
                            continue;
                        }

                        out.due += Number(p.closing_balance ?? 0);
                        out.dueCount += 1;

                        if (p.due_date && (next === null || p.due_date < next)) next = p.due_date;
                    }

                    if (next !== null) {
                        const same = Object.values(this.lastPayment).filter((p) => ! p.is_paid && p.due_date === next).length;
                        const days = this.daysUntil(next);
                        const short = next.slice(8, 10) + '/' + next.slice(5, 7);

                        out.nextLabel = days === 0 ? 'Hôm nay' : (days < 0 ? 'Quá hạn' : short);
                        out.nextSub = short + ' · ' + same + ' thẻ';
                    }

                    return out;
                },

                /** Số ngày từ hôm nay (ngày server) tới một ngày ISO. */
                daysUntil(iso) {
                    const toUtc = (s) => Date.UTC(Number(s.slice(0, 4)), Number(s.slice(5, 7)) - 1, Number(s.slice(8, 10)));

                    return Math.round((toUtc(iso) - toUtc(this.today)) / 86400000);
                },

                openEdit(cardId) {
                    this.error = '';
                    this.errors = {};
                    this.errorId = null;
                    this.openId = this.openId === cardId ? null : cardId;
                },

                closeEdit(cardId) {
                    if (this.busyId === cardId) return;
                    if (this.openId === cardId) this.openId = null;
                },

                /** Huỷ nhập: trả các ô về đúng số server đang giữ rồi đóng. */
                cancelEdit(cardId) {
                    if (this.busyId === cardId) return;

                    const row = this.rowOf(cardId);
                    const p = this.lastPayment[cardId] ?? {};
                    const reset = (name, value) => {
                        const input = row?.querySelector(`[name="${name}"]`);

                        if (input) input.value = value === null || value === undefined ? '' : ccMoneyToDisplay(value);
                    };

                    if (p.statement_data_entered) {
                        reset('actual_spend', p.actual_spend);
                        reset('actual_reward', p.actual_reward);
                    } else {
                        reset('actual_spend', null);
                        reset('actual_reward', null);
                    }

                    reset('minimum_payment', p.minimum_payment ?? null);

                    this.closeEdit(cardId);
                },

                /** Nhãn "số ngày tới hạn" — dựng từ trạng thái SERVER đã chốt, không so ngày ở trình duyệt. */
                dueDaysOf(payment) {
                    const short = String(payment.due_label ?? '').slice(0, 5);

                    if (! payment.due_date) return ['—', 'neutral', ''];
                    if (payment.is_paid) {
                        const left = this.daysUntil(payment.due_date);

                        return [left < 0 ? '' : (left === 0 ? 'Hôm nay' : 'Còn ' + left + ' ngày'), 'settled', short];
                    }
                    if (payment.state === 'overdue') return ['Quá hạn ' + Math.abs(Number(payment.days_to_due)) + ' ngày', 'danger', short];
                    if (payment.state === 'due_today') return ['Hôm nay', 'danger', short];

                    return ['Còn ' + payment.days_to_due + ' ngày', payment.state === 'reminding' ? 'warning' : 'neutral', short];
                },

                rowOf(cardId) {
                    return document.querySelector(`.st-row[data-card-id="${cardId}"]`);
                },

                /**
                 * Giá trị các ô của một dòng. Ô tiền để trống ⇒ 0: bảng tự lưu khi đổi
                 * MỘT ô, nên ô còn lại chưa gõ nghĩa là "không có".
                 */
                formOf(cardId) {
                    const root = this.rowOf(cardId);

                    if (! root) return null;

                    const money = (name) => {
                        const raw = (root.querySelector(`[name="${name}"]`)?.value ?? '').trim();

                        return raw === '' ? '0' : ccMoneyParseInput(raw);
                    };

                    const minimum = (root.querySelector('[name="minimum_payment"]')?.value ?? '').trim();

                    return {
                        actual_spend: money('actual_spend'),
                        actual_reward: money('actual_reward'),
                        // Bỏ trống ⇒ null (chưa nhập), không gửi 0.
                        minimum_payment: minimum === '' ? null : ccMoneyParseInput(minimum),
                        period_start: root.querySelector('[name="period_start"]')?.value ?? '',
                    };
                },

                /** Có dòng sao kê chưa — quyết định POST (nhập) hay PATCH (sửa). */
                statementUrl(cardId) {
                    const cell = this.rowOf(cardId)?.querySelector('[data-testid="statement-closing-balance"]');

                    const id = cell?.dataset.statementId;

                    if (! id) {
                        return { url: this.bind(this.urls.store, cardId), method: 'POST' };
                    }

                    return {
                        url: this.bind(this.urls.update, Number(id)),
                        method: 'PATCH',
                    };
                },

                /**
                 * Lưu số liệu của một dòng. Gọi khi đổi ô (tự lưu) hoặc bấm "Lưu"
                 * (`close = true` ⇒ đóng chi tiết). Đang bận ⇒ ghi nhớ rồi lưu tiếp.
                 */
                async save(cardId, close = false) {
                    if (this.busyId !== null) {
                        this.pendingSave[cardId] = this.pendingSave[cardId] || close;

                        return;
                    }

                    const payload = this.formOf(cardId);

                    if (payload === null) return;

                    this.busyId = cardId;
                    this.error = '';
                    this.errors = {};
                    this.errorId = null;

                    const { url, method } = this.statementUrl(cardId);

                    const result = await this.request(url, {
                        method,
                        body: JSON.stringify(payload),
                    });

                    this.busyId = null;

                    if (result) {
                        // Ghi đè đúng dòng vừa sửa bằng số server trả về.
                        this.applyStatement(cardId, result.data, result.payment);

                        if (close) this.openId = null;
                    } else {
                        this.errorId = cardId;
                        // Lỗi ở ô "thanh toán tối thiểu" nằm trong chi tiết — mở ra cho thấy.
                        if (this.errors.minimum_payment) this.openId = cardId;
                    }

                    const queued = Object.keys(this.pendingSave)[0];

                    if (queued !== undefined) {
                        const again = this.pendingSave[queued];
                        delete this.pendingSave[queued];
                        await this.save(Number(queued), again);
                    }
                },

                // KHÔNG đặt tên `destroy`: Alpine tự gọi `destroy()` khi gỡ component (rời trang qua Turbo).
                async removeStatement(cardId) {
                    if (this.busyId !== null) return;

                    const cell = this.rowOf(cardId)?.querySelector('[data-testid="statement-closing-balance"]');
                    const statementId = cell?.dataset.statementId;

                    if (! statementId) return;

                    if (! window.confirm('Xoá sao kê của kỳ này?')) return;

                    this.busyId = cardId;
                    this.error = '';

                    const result = await this.request(this.bind(this.urls.destroy, Number(statementId)), {
                        method: 'DELETE',
                    });

                    this.busyId = null;

                    if (! result) return;

                    this.applyStatement(cardId, null, result.payment);
                    this.openId = null;
                },

                /**
                 * Cập nhật số hiển thị của đúng một dòng.
                 *
                 * `statement === null` = dòng CHƯA có sao kê: dọn luôn
                 * `data-statement-id`, ô nhập, nhãn nút và nút xoá.
                 */
                applyStatement(cardId, statement, payment) {
                    const row = this.rowOf(cardId);

                    if (! row) return;

                    const set = (testId, text) => {
                        const node = row.querySelector(`[data-testid="${testId}"]`);

                        if (node) node.textContent = text;
                    };

                    const closing = row.querySelector('[data-testid="statement-closing-balance"]');

                    if (statement === null) {
                        set('statement-spend', ccMoneyVnd(0));
                        set('statement-reward', ccMoneyVnd(0));

                        if (closing) {
                            closing.dataset.statementId = '';
                            closing.textContent = ccMoneyVnd(0);
                        }

                        for (const name of ['actual_spend', 'actual_reward', 'minimum_payment']) {
                            const input = row.querySelector(`[name="${name}"]`);

                            if (input) input.value = '';
                        }

                        const edit = row.querySelector('[data-testid^="statement-edit-"]');

                        if (edit) edit.textContent = 'Nhập sao kê';

                        this.syncDeleteButton(row, false);

                        this.errors = {};

                        if (payment) this.applyPayment(cardId, payment);

                        return;
                    }

                    if (closing) {
                        closing.dataset.statementId = String(statement.id ?? '');
                    }

                    set('statement-spend', ccMoneyVnd(statement.actual_spend));
                    set('statement-reward', ccMoneyVnd(statement.actual_reward));
                    set('statement-closing-balance', ccMoneyVnd(statement.closing_balance));

                    // Ô nhập hiển thị lại đúng số server đã ghi.
                    const fill = (name, value) => {
                        const input = row.querySelector(`[name="${name}"]`);

                        if (input && document.activeElement !== input) input.value = value === null || value === undefined ? '' : ccMoneyToDisplay(value);
                    };

                    fill('actual_spend', statement.actual_spend);
                    fill('actual_reward', statement.actual_reward);
                    fill('minimum_payment', statement.minimum_payment);

                    if (payment) {
                        this.applyPayment(cardId, payment);
                    } else if (this.lastPayment[cardId]) {
                        // PATCH theo dòng không gửi kèm payload trạng thái: cập nhật
                        // mốc KPI bằng chính số server vừa trả.
                        this.lastPayment[cardId] = {
                            ...this.lastPayment[cardId],
                            closing_balance: statement.closing_balance,
                            actual_reward: statement.actual_reward,
                            statement_id: statement.id,
                            statement_exists: true,
                        };
                    }
                },

                /** Mở ô sửa ghi chú của một thẻ (đóng ô đang sửa của thẻ khác). */
                openNote(cardId) {
                    if (this.noteBusy) return;

                    this.noteError = '';
                    this.noteDraft = this.cardNotes[cardId] ?? '';
                    this.noteEditId = cardId;
                },

                cancelNote() {
                    if (this.noteBusy) return;

                    this.noteEditId = null;
                    this.noteError = '';
                },

                /** Lưu ghi chú của thẻ — endpoint riêng, KHÔNG liên quan số liệu sao kê. */
                async saveNote(cardId) {
                    if (this.noteBusy) return;

                    this.noteBusy = true;
                    this.noteError = '';

                    const result = await this.request(this.bind(this.urls.cardNote, cardId), {
                        method: 'PATCH',
                        body: JSON.stringify({ note: this.noteDraft }),
                    });

                    this.noteBusy = false;

                    if (! result) {
                        this.noteError = this.errors.note || this.error || 'Không lưu được ghi chú, thử lại.';

                        return;
                    }

                    this.cardNotes[cardId] = result.data.note ?? '';
                    this.noteEditId = null;
                    this.error = '';
                },

                /** Ẩn/hiện toàn bộ ghi chú — nhớ trên trình duyệt này. */
                toggleNotes() {
                    this.showNotes = ! this.showNotes;

                    try {
                        localStorage.setItem('cc-statement-notes-hidden', this.showNotes ? '0' : '1');
                    } catch (e) {
                        // Chế độ riêng tư chặn localStorage: vẫn ẩn/hiện được trong phiên này.
                    }
                },

                /** Nhãn + màu của dòng "đang lưu / đã lưu / lỗi" cho một thẻ. */
                paymentLabel(cardId) {
                    const entry = this.paymentSave[cardId];

                    if (! entry) return { label: '', tone: 'idle' };
                    if (entry.state === 'saving') return { label: 'Đang lưu…', tone: 'busy' };
                    if (entry.state === 'saved') return { label: 'Đã lưu', tone: 'ok' };
                    if (entry.state === 'error') {
                        return { label: entry.message || 'Không thể lưu, thử lại.', tone: 'error' };
                    }

                    return { label: '', tone: 'idle' };
                },

                /**
                 * Trạng thái thanh toán của một dòng, đọc từ DOM. CHỈ có
                 * `payment_status` (+ kỳ đang chọn): số ngày nhắc là thiết lập chung.
                 */
                paymentPayload(cardId) {
                    const row = this.rowOf(cardId);

                    if (! row) return null;

                    return {
                        payment_status: row.querySelector('[data-payment-status]')?.value ?? 'unpaid',
                        period_start: row.querySelector('[name="period_start"]')?.value ?? '',
                    };
                },

                /**
                 * Đích để đánh dấu trạng thái thanh toán. Có dòng sao kê ⇒ PATCH theo
                 * dòng. CHƯA có ⇒ PATCH theo KỲ, server tự tạo dòng `0/0/0`.
                 */
                paymentUrl(cardId) {
                    const row = this.rowOf(cardId);

                    if (! row) return null;

                    const payload = this.paymentPayload(cardId);
                    const id = row.querySelector('[data-testid="statement-closing-balance"]')?.dataset.statementId;

                    if (! payload) return null;

                    if (id) {
                        return {
                            url: this.bind(this.urls.payment, Number(id)),
                            body: { payment_status: payload.payment_status },
                        };
                    }

                    if (! payload.period_start) return null;

                    return {
                        url: this.bind(this.urls.paymentPeriod, Number(cardId)),
                        body: {
                            payment_status: payload.payment_status,
                            period_start: payload.period_start,
                        },
                    };
                },

                /** Nút nhanh trên mobile: đảo trạng thái rồi lưu như đổi select. */
                flipPaid(cardId) {
                    const select = this.rowOf(cardId)?.querySelector('[data-payment-status]');

                    if (! select) return;

                    select.value = this.isPaid(cardId) ? 'unpaid' : 'paid';
                    this.savePayment(cardId);
                },

                /**
                 * Lưu trạng thái thanh toán — KHÔNG có nút "Lưu". Kỳ CHƯA có dòng sao
                 * kê mà vẫn "Chưa thanh toán" thì KHÔNG gửi (không tạo dòng rác).
                 */
                async savePayment(cardId) {
                    if (this.paymentTimers[cardId]) {
                        clearTimeout(this.paymentTimers[cardId]);
                        delete this.paymentTimers[cardId];
                    }

                    const payload = this.paymentPayload(cardId);
                    const target = this.paymentUrl(cardId);

                    if (! payload || ! target) return;

                    if (! this.lastPayment[cardId]?.statement_exists
                        && payload.payment_status === 'unpaid') {
                        return;
                    }

                    // Đang có request bay: chụp lại ý định mới nhất rồi đợi.
                    if (this.paymentSave[cardId]?.state === 'saving') {
                        this.paymentQueued[cardId] = target;

                        return;
                    }

                    await this.sendPayment(cardId, target);

                    const queued = this.paymentQueued[cardId];

                    if (! queued) return;

                    delete this.paymentQueued[cardId];

                    await this.sendPayment(cardId, queued);
                },

                /** Gửi một payload đã chụp rồi cập nhật UI theo số server trả về. */
                async sendPayment(cardId, target) {
                    this.paymentSave[cardId] = { state: 'saving', message: '' };

                    const result = await this.request(target.url, {
                        method: 'PATCH',
                        body: JSON.stringify(target.body),
                    });

                    if (! result) {
                        const message = this.error || 'Không thể lưu, thử lại.';

                        this.paymentSave[cardId] = { state: 'error', message };

                        // Kéo control về đúng thứ server đang giữ.
                        this.applyPayment(cardId, this.lastPayment[cardId]);

                        return;
                    }

                    this.applyPayment(cardId, result.payment);
                    this.paymentSave[cardId] = { state: 'saved', message: '' };

                    clearTimeout(this.paymentTimers[cardId]);
                    this.paymentTimers[cardId] = setTimeout(() => {
                        if (this.paymentSave[cardId]?.state === 'saved') {
                            this.paymentSave[cardId] = { state: 'idle', message: '' };
                        }
                    }, 2000);
                },

                /**
                 * Nút "Xoá" chỉ có nghĩa khi đã có dòng sao kê. Node LUÔN render
                 * (ẩn bằng `hidden`) để giữ `@click` khi dòng được tạo trong phiên.
                 */
                syncDeleteButton(row, exists) {
                    row.querySelector('[data-testid^="statement-delete-"]')
                        ?.classList.toggle('hidden', ! exists);
                },

                /**
                 * Ghi trạng thái thanh toán của đúng một dòng theo giá trị SERVER vừa
                 * trả. Không tự tính lại cảnh báo ở trình duyệt.
                 */
                applyPayment(cardId, payment) {
                    const row = this.rowOf(cardId);

                    if (! row || ! payment) return;

                    this.lastPayment[cardId] = payment;

                    const status = row.querySelector('[data-payment-status]');

                    if (status) {
                        status.value = payment.status ?? 'unpaid';
                        status.classList.toggle('paid', !! payment.is_paid);
                    }

                    const closing = row.querySelector('[data-testid="statement-closing-balance"]');

                    if (closing) {
                        closing.dataset.statementId = payment.statement_id == null
                            ? ''
                            : String(payment.statement_id);
                    }

                    const noData = row.querySelector('[data-payment-no-data]');

                    if (noData) noData.classList.toggle('hidden', !! payment.statement_data_entered);

                    const edit = row.querySelector('[data-testid^="statement-edit-"]');

                    if (edit) edit.textContent = payment.statement_exists ? 'Sửa' : 'Nhập sao kê';

                    this.syncDeleteButton(row, payment.statement_exists);

                    // DÒNG HẠN — chữ và màu lấy thẳng từ server, dựng lại MỌI node.
                    row.querySelectorAll('[data-payment-due-line]').forEach((dueLine) => {
                        dueLine.textContent = payment.due_line ?? '';

                        dueLine.classList.toggle('tone-danger', payment.due_tone === 'danger');
                        dueLine.classList.toggle('tone-warning', payment.due_tone === 'warning');
                        dueLine.classList.toggle('tone-settled', payment.due_tone === 'settled');
                        dueLine.classList.toggle('tone-neutral', payment.due_tone === 'neutral');
                    });

                    const days = row.querySelector('[data-due-days]');

                    if (days) {
                        const [text, tone, short] = this.dueDaysOf(payment);

                        days.querySelector('[data-due-days-text]').textContent = text;
                        days.className = 'due-days tone-' + tone;

                        const dateNode = row.querySelector('[data-due-date]');

                        if (dateNode) dateNode.textContent = short;
                    }

                    const alert = row.querySelector('[data-payment-alert]');

                    if (alert) {
                        const tone = payment.alert?.tone;

                        alert.classList.toggle('hidden', ! payment.alert);
                        alert.classList.toggle('border-red-300', tone === 'danger');
                        alert.classList.toggle('bg-red-50', tone === 'danger');
                        alert.classList.toggle('text-red-800', tone === 'danger');
                        alert.classList.toggle('border-amber-300', tone !== 'danger');
                        alert.classList.toggle('bg-amber-50', tone !== 'danger');
                        alert.classList.toggle('text-amber-900', tone !== 'danger');

                        const title = alert.querySelector('[data-payment-alert-title]');
                        const detail = alert.querySelector('[data-payment-alert-detail]');

                        if (title) title.textContent = payment.alert?.title ?? '';

                        if (detail) {
                            detail.textContent = payment.alert?.detail ?? '';
                            detail.classList.toggle('hidden', ! payment.alert?.detail);
                        }
                    }

                    const paid = row.querySelector('[data-payment-paid]');

                    if (paid) paid.classList.toggle('hidden', ! payment.is_paid);
                },

                /** Nhãn + màu của dòng "đang lưu / đã lưu / lỗi" cho khối nhắc chung. */
                reminderLabel() {
                    if (this.reminderSave.state === 'busy') return { label: 'Đang lưu…', tone: 'busy' };
                    if (this.reminderSave.state === 'saved') return { label: 'Đã lưu', tone: 'ok' };
                    if (this.reminderSave.state === 'error') {
                        return {
                            label: this.reminderSave.message || 'Không thể lưu, thử lại.',
                            tone: 'error',
                        };
                    }

                    return { label: '', tone: 'idle' };
                },

                reminderInput() {
                    const input = document.querySelector('[data-payment-reminder-days]');

                    return input ? input.value : '';
                },

                /** Kéo khối nhắc về đúng thiết lập server đang giữ. */
                applyReminder(days, enabled) {
                    this.reminderDays = days;

                    if (enabled !== undefined) this.reminderOn = enabled !== false;

                    const input = document.querySelector('[data-payment-reminder-days]');

                    if (input) input.value = String(days);
                },

                toggleReminder() {
                    this.reminderOn = ! this.reminderOn;
                    this.saveReminder(true);
                },

                /**
                 * Lưu số ngày nhắc + công tắc — KHÔNG có nút "Lưu". Cảnh báo từng dòng
                 * đổi theo thiết lập này nên trang phải tải lại mới thấy; không vẽ lại
                 * cảnh báo ở trình duyệt.
                 */
                async saveReminder(force = false) {
                    const raw = this.reminderInput();

                    if (raw === '' && ! force) return;

                    const days = raw === '' ? (this.reminderDays ?? 1) : Number(raw);

                    if (! Number.isInteger(days)) return;

                    this.reminderSave = { state: 'busy', message: '' };

                    const result = await this.request(this.urls.reminder, {
                        method: 'PATCH',
                        body: JSON.stringify({ payment_reminder_days: days, payment_reminder_enabled: this.reminderOn }),
                    });

                    clearTimeout(this.reminderTimer);

                    if (! result) {
                        this.reminderSave = {
                            state: 'error',
                            message: this.error || 'Không thể lưu, thử lại.',
                        };

                        this.applyReminder(this.reminderDays ?? 1, force ? ! this.reminderOn : undefined);

                        return;
                    }

                    this.applyReminder(result.data.payment_reminder_days, result.data.payment_reminder_enabled);
                    this.reminderSave = { state: 'saved', message: '' };

                    this.reminderTimer = setTimeout(() => {
                        if (this.reminderSave.state === 'saved') {
                            this.reminderSave = { state: 'idle', message: '' };
                        }
                    }, 2000);
                },

                /** URL mẫu có `0` giữ chỗ; chỉ thay đúng số 0 đó. */
                bind(template, id) {
                    return String(template ?? '').replace(/\/0(?=\/|$)/, '/' + id);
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

                        if (! response.ok) {
                            // 422 ⇒ gắn lỗi đúng ô, KHÔNG in `message` mặc định (tiếng Anh).
                            if (payload.errors) {
                                this.errors = {
                                    actual_spend: this.firstOf(payload.errors.actual_spend),
                                    actual_reward: this.firstOf(payload.errors.actual_reward),
                                    minimum_payment: this.firstOf(payload.errors.minimum_payment),
                                    note: this.firstOf(payload.errors.note),
                                };

                                this.error = 'Vui lòng kiểm tra lại các ô được đánh dấu.';
                            } else {
                                this.error = this.firstError(payload)
                                    || `Yêu cầu thất bại (${response.status}).`;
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

@once
    <script>
        /**
         * Tab "Phí thường niên và chi tiêu tích lũy" — nhập MỐC chi tiêu lũy kế kỳ
         * trước trên API. Sau khi PATCH thành công, tải lại trang kèm `?tab=fees` để
         * mọi số (lũy kế, %, còn thiếu) đều là số SERVER vừa tính.
         */
        function creditCardAnnualFees(state) {
            return {
                urlTemplate: state.url ?? '',
                feeQuery: '',
                openId: null,
                /** Dòng đang mở phần "Chi tiết". */
                detailId: null,
                busyId: null,
                error: '',
                errors: {},

                feeMatches(el) {
                    const keyword = ccNormalizeSearch(this.feeQuery);

                    if (keyword === '') return true;

                    return ccNormalizeSearch(el?.dataset?.cardSearch).includes(keyword);
                },

                get feeMatchCount() {
                    return ccCardSearchMatchCount(this, 'fee-row');
                },

                openEdit(cardId) {
                    this.error = '';
                    this.errors = {};
                    this.openId = this.openId === cardId ? null : cardId;
                    if (this.openId !== null) this.detailId = cardId;
                },

                closeEdit(cardId) {
                    if (this.busyId === cardId) return;
                    if (this.openId === cardId) this.openId = null;
                },

                /** URL mẫu có `0` giữ chỗ; chỉ thay đúng số 0 đó. */
                bind(template, id) {
                    return String(template ?? '').replace(/\/0(?=\/|$)/, '/' + id);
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

                        if (! response.ok) {
                            if (payload.errors) {
                                this.errors = {
                                    cumulative_spend_baseline: this.firstOf(payload.errors.cumulative_spend_baseline),
                                    cumulative_spend_note: this.firstOf(payload.errors.cumulative_spend_note),
                                    annual_fee_waiver_spend: this.firstOf(payload.errors.annual_fee_waiver_spend),
                                };
                                this.error = 'Vui lòng kiểm tra lại các ô được đánh dấu.';
                            } else {
                                this.error = this.firstError(payload)
                                    || `Yêu cầu thất bại (${response.status}).`;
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

                async save(cardId) {
                    if (this.busyId !== null) return;

                    // Giới hạn vào dòng TAB PHÍ: `data-card-id` cũng có trên dòng sao kê.
                    const row = document.querySelector(`[data-testid="fee-row"][data-card-id="${cardId}"]`);
                    if (! row) return;

                    const input = row.querySelector('[name="cumulative_spend_baseline"]');
                    const noteInput = row.querySelector('[name="cumulative_spend_note"]');
                    const thresholdInput = row.querySelector('[name="annual_fee_waiver_spend"]');

                    // Ô nhập tiền là ĐƠN VỊ HIỂN THỊ của user; đổi về VND trước khi gửi.
                    const baseline = ccMoneyParseInput(input?.value ?? '');
                    const threshold = ccMoneyParseInput(thresholdInput?.value ?? '');

                    // KHÔNG gửi ngày mốc: server tự suy từ ngày chốt sao kê kỳ trước.
                    // Chi tiêu cần đạt để trống ⇒ gửi rỗng ⇒ server dùng lại mặc định hệ thống.
                    const body = {
                        cumulative_spend_baseline: baseline === '' ? '' : baseline,
                        cumulative_spend_note: noteInput?.value ?? '',
                        annual_fee_waiver_spend: threshold === '' ? '' : threshold,
                    };

                    this.busyId = cardId;
                    this.error = '';
                    this.errors = {};

                    const result = await this.request(this.bind(this.urlTemplate, cardId), {
                        method: 'PATCH',
                        body: JSON.stringify(body),
                    });

                    this.busyId = null;

                    if (! result) return;

                    const next = new URL(window.location.href);
                    next.searchParams.set('tab', 'fees');
                    window.location.assign(next.toString());
                },
            };
        }
    </script>
@endonce
