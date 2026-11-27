{{--
    Một thẻ trong lưới "Tiến độ chi tiêu theo thẻ" — thiết kế v3 (`cardHTML()` của
    the-tin-dung-v3.html): gợi ý hành động · Đã chi | Cashback dự kiến · Cashback theo
    danh mục · Điều kiện của thẻ · Sao kê kỳ trước (1 dòng).

    `$c` là một phần tử của `overviewData.cards` (xem CreditCardOverviewPageService):
    mọi số đã tính sẵn ở server — kể cả câu "Nên làm" (`tip`, bản PHP của logic gợi ý
    trong cardHTML). Các số đổi khi lưu giao dịch có `x-text`/`:style`/`x-html` đọc lại
    từ `ov.cards` sau khi gọi API.

    Mỗi phần bám một ô "Hiển thị" qua `showSection(...)`:
    spent · cb · quota · policy · stmt · time · tip.
--}}
@props(['c'])
@php
    use App\Support\CreditCard\CreditCardMoneyFormatter as Fmt;

    $id = $c['id'];
    $spend = $c['spend'];
    $time = $c['time'];
    $target = $c['target'];
    $cb = $c['cashback'];
    $quotas = $c['quotas'];
    $policyRows = $c['policy_rows'];
    $st = $c['statement'];
    $expired = $c['status'] === 'expired';

    $pct = $target !== null && (float) $target > 0 ? (int) round((float) $spend['spent'] / (float) $target * 100) : 0;
    $reached = $target !== null && (float) $spend['spent'] >= (float) $target;
    $cbPct = $cb['tier_max'] !== null && (float) $cb['tier_max'] > 0
        ? (int) round(min(1, (float) $cb['expected'] / (float) $cb['tier_max']) * 100)
        : 0;

    $nFull = count(array_filter($quotas, fn ($q) => $q['is_exhausted']));
    $nOpen = count($quotas) - $nFull;

    $badgeTone = $expired ? 'gray' : (($time['days_left'] ?? 99) <= 3 ? 'orange' : 'gray');
@endphp

<li class="panel ccard"
    data-testid="card-row"
    data-card-id="{{ $id }}"
    data-card-name="{{ $c['name'] }}"
    data-card-search="{{ $c['search'] }}"
    data-status="{{ $c['status'] }}"
    x-show="cardMatches($el)"
    :style="{ order: cardOrder({{ $id }}) }">

    <div class="ccard-head" data-testid="card-header">
        <span class="chip-color" style="width:44px;height:30px;background:{{ $c['color'] }}"></span>
        <div style="flex:1;min-width:0">
            <h3 data-testid="card-title">{{ $c['name'] }}</h3>
            <div class="ccard-meta">
                @if ($c['last4'])
                    <span class="num">•••• {{ $c['last4'] }}</span>
                @endif
                @if ($time !== null)
                    <span class="num" data-testid="card-spending-range" x-show="showSection('time')"><x-credit-card.icon name="cal" :size="13" />{{ $time['range_label'] }}</span>
                @endif
            </div>
        </div>
        {{-- Nhãn "còn N ngày" + bên dưới là nút "Lưu ý" cam (bật bằng ô "Lưu ý chính
             sách" trong Hiển thị; tự ẩn khi chính sách của thẻ không có lưu ý). --}}
        <div style="display:flex;flex-direction:column;align-items:flex-end;gap:6px;flex-shrink:0">
            @if ($time !== null)
                <span class="pill pill-{{ $badgeTone }}" data-testid="card-spending-days">{{ $expired ? 'Hết kỳ chi tiêu' : $time['days_label'] }}</span>
            @endif
            <x-credit-card.notice-button card="{{ $id }}" extra="showSection('notice')" />
        </div>
    </div>

    {{-- 1. Gợi ý hành động: ưu tiên điều kiện của thẻ chưa đạt, sau đó danh mục còn
         nhiều cashback nhất (có tính trần cashback của thẻ). --}}
    <div class="cc-tip" data-testid="card-tip"
         x-show="showSection('tip') && cardValue({{ $id }}, 'tip') !== null"
         @if ($c['tip'] === null) style="display:none" @endif>
        <span class="ic"><x-credit-card.icon name="bulb" :size="15" /></span>
        <div style="flex:1;min-width:0"><span class="lead">Nên làm: </span><span x-html="cardValue({{ $id }}, 'tip.html')">{!! $c['tip']['html'] ?? '' !!}</span></div>
        <button type="button" class="x" @click="hideTips()" aria-label="Ẩn gợi ý hành động"><x-credit-card.icon name="x" :size="14" /></button>
    </div>

    {{-- 2. Đã chi (mục tiêu cá nhân) | Cashback dự kiến --}}
    <div class="cc-hero" :class="showSection('spent') && showSection('cb') ? '' : 'one'"
         x-show="showSection('spent') || showSection('cb')">
        <div data-testid="card-spend-row" x-show="showSection('spent')">
            <div class="l">{{ ($c['cashback_cycle']['calendar_month'] ?? false) ? 'Đã chi tháng này' : 'Đã chi kỳ này' }}</div>
            <div class="v" x-text="ccMoneyVnd(cardValue({{ $id }}, 'spend.spent'))"><x-credit-card.money :value="$spend['spent']" /></div>
            @if ($target !== null)
                <div @class(['bar', 'muted' => $expired]) data-testid="card-progress-track">
                    <span class="fill" data-testid="card-progress-bar" style="width: {{ min(100, $pct) }}%"
                          :style="'width:' + Math.min(100, cardPct({{ $id }})) + '%'"></span>
                </div>
                <div class="line">
                    <span>Mục tiêu {{ Fmt::compact($target) }}</span>
                    <span :class="{ 'ok': ! (cardPct({{ $id }}) < 100), 'need': cardPct({{ $id }}) < 100 }" class="{{ $reached ? 'ok' : 'need' }}"
                          data-testid="card-progress-goal-state"
                          x-text="cardGoalLabel({{ $id }})">{{ $reached ? '✓ Đã đạt' : 'Thiếu '.Fmt::compact(max(0, (float) $target - (float) $spend['spent'])) }}</span>
                </div>
            @else
                <div class="bar none"></div>
                <a href="{{ route('credit-cards.manage') }}" data-testid="card-set-target">+ Đặt mục tiêu cá nhân</a>
            @endif
        </div>
        <div data-testid="card-cashback-row" x-show="showSection('cb')">
            <div class="l">Cashback dự kiến</div>
            <div class="v money" x-text="ccMoneyVnd(cardValue({{ $id }}, 'cashback.expected'))"><x-credit-card.money :value="$cb['expected']" /></div>
            @if ($cb['tier_max'] !== null)
                <div class="bar money"><span class="fill" style="width: {{ $cbPct }}%" :style="'width:' + cardCapPct({{ $id }}) + '%'"></span></div>
                <div class="line">
                    <span>Trần {{ Fmt::compact($cb['tier_max']) }}</span>
                    <span class="strong" data-testid="card-cap-left"
                          x-text="Number(cardValue({{ $id }}, 'cashback.cap_left')) > 0 ? 'còn ' + compactMoney(cardValue({{ $id }}, 'cashback.cap_left')) : 'Đã chạm trần'">{{ (float) $cb['cap_left'] > 0 ? 'còn '.Fmt::compact($cb['cap_left']) : 'Đã chạm trần' }}</span>
                </div>
            @else
                <div class="bar none"></div>
                <div class="line"><span>Không giới hạn trần</span></div>
            @endif
        </div>
    </div>
    {{-- Chu kỳ tính hoàn tiền (admin đặt trên chính sách, người dùng chỉ xem). --}}
    @if (isset($c['cashback_cycle']))
        <div class="num" data-testid="card-cashback-cycle" x-show="showSection('spent') || showSection('cb')"
             style="font-size:12px;color:var(--muted);white-space:nowrap;margin-top:-4px">Hoàn tiền {{ mb_strtolower($c['cashback_cycle']['label']) }}</div>
    @endif

    {{-- 3. Cashback theo danh mục --}}
    @if ($quotas !== [])
        <section class="cc-sec2" data-testid="card-quota-section" x-show="showSection('quota')">
            <div class="hd">
                <span class="eyebrow">Cashback theo danh mục</span>
                <span class="side" x-text="quotaSummary({{ $id }})">{{ $nFull ? $nOpen.' còn · '.$nFull.' hết' : count($quotas).' danh mục' }}</span>
            </div>
            {{-- Server render lần đầu; sau khi lưu giao dịch MỌI thứ của dòng (số, "cần chi", thanh,
                 nhãn Còn/Hết quota/Không trần) đọc lại từ `ov.cards` qua các hàm `quota*` nên đổi
                 ngay, không cần tải lại trang. Chữ do hàm JS dựng nên HTML thô không chứa nhãn của
                 trạng thái không áp dụng. --}}
            <ul class="cc-list">
                @foreach ($quotas as $qi => $q)
                    @php $hasNeed = ! $q['is_exhausted'] && $q['room'] !== null; @endphp
                    <li class="qrow" data-testid="card-quota-row">
                        <span style="min-width:0">
                            <span class="n">{{ $q['label'] }}@if ($q['rate'] ?? null) <span class="rate" data-testid="card-quota-rate">{{ $q['rate'] }}</span>@endif</span>
                            <span class="s"><span x-text="quotaSub({{ $id }}, {{ $qi }})">{{ Fmt::compact($q['used']) }}@if ($q['has_max']) / {{ Fmt::compact($q['max']) }}@endif{{ $q['is_exhausted'] ? ' · đã nhận đủ' : '' }}</span><span @if (! $hasNeed) style="display:none" @endif x-show="quotaNeed({{ $id }}, {{ $qi }}) !== ''"> · <b class="need" x-text="quotaNeed({{ $id }}, {{ $qi }})">@if ($hasNeed)cần chi {{ Fmt::compact($q['room']) }}@endif</b></span></span>
                        </span>
                        <span @class(['bar', 'full' => $q['is_exhausted']]) :class="{ full: quotaFull({{ $id }}, {{ $qi }}) }"><span class="fill" style="width: {{ (float) $q['percent'] }}%" :style="'width:' + quotaPct({{ $id }}, {{ $qi }}) + '%'"></span></span>
                        {{-- MỘT phần tử cho cả ba trạng thái: Hết quota (nhãn cam) · Còn X · Không trần (xám). --}}
                        @if ($q['is_exhausted'])
                            <span class="pill pill-orange" data-testid="card-quota-exhausted"
                                  :class="quotaBadgeClass({{ $id }}, {{ $qi }})" x-text="quotaLeft({{ $id }}, {{ $qi }})">Hết quota</span>
                        @elseif ($q['remaining'] !== null)
                            <span class="r" :class="quotaBadgeClass({{ $id }}, {{ $qi }})" x-text="quotaLeft({{ $id }}, {{ $qi }})">Còn {{ Fmt::compact($q['remaining']) }}</span>
                        @else
                            <span class="r none"
                                  :class="quotaBadgeClass({{ $id }}, {{ $qi }})" x-text="quotaLeft({{ $id }}, {{ $qi }})">Không trần</span>
                        @endif
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    {{-- 4. Điều kiện của thẻ (theo chính sách hoàn tiền) --}}
    @if ($policyRows !== [])
        <section class="cc-sec2" data-testid="card-qualification-section" x-show="showSection('policy')">
            <div class="hd"><span class="eyebrow">Điều kiện của thẻ</span><span class="cc-tag">Theo chính sách hoàn tiền</span></div>
            @foreach ($policyRows as $ki => $k)
                {{-- Chưa đạt ⇒ tô nền đỏ nhạt để cảnh báo (chưa đạt điều kiện là hoàn 0đ).
                     Dòng "mốc chi theo danh mục" (kind = threshold) chỉ ảnh hưởng danh mục đó
                     ⇒ không tô đỏ, nhãn cam. --}}
                @php
                    $isThreshold = ($k['kind'] ?? 'condition') === 'threshold';
                    $unmetClass = $isThreshold ? 'pill-warn' : 'pill-red';
                @endphp
                <div @class(['prow', 'unmet' => ! $k['met'] && ! $isThreshold]) data-testid="{{ $isThreshold ? 'card-threshold-row' : 'card-qualification-row' }}"
                     :class="{ 'unmet': {{ $isThreshold ? 'false' : "! cardValue({$id}, 'policy_rows.{$ki}.met')" }} }">
                    <span @class(['ck', 'no' => ! $k['met']]) :class="{ 'no': ! cardValue({{ $id }}, 'policy_rows.{{ $ki }}.met') }"><x-credit-card.icon name="check" :size="12" x-show="cardValue({{ $id }}, 'policy_rows.{{ $ki }}.met')" /></span>
                    <span style="flex:1;min-width:0">
                        <span class="t">{{ $k['label'] }} ≥ {{ Fmt::compact($k['target']) }}</span>
                        <span class="s">{{ $k['sub'] }}<span x-text="ccMoneyVnd(cardValue({{ $id }}, 'policy_rows.{{ $ki }}.spent'))"><x-credit-card.money :value="$k['spent']" /></span></span>
                    </span>
                    <span class="pill {{ $k['met'] ? 'pill-green' : $unmetClass }}"
                          :class="{ 'pill-green': cardValue({{ $id }}, 'policy_rows.{{ $ki }}.met'), '{{ $unmetClass }}': ! cardValue({{ $id }}, 'policy_rows.{{ $ki }}.met') }"
                          data-testid="{{ $k['met'] ? 'card-qualification-met' : 'card-qualification-remaining' }}"
                          x-text="cardValue({{ $id }}, 'policy_rows.{{ $ki }}.pill_label')">{{ $k['pill_label'] }}</span>
                </div>
            @endforeach
        </section>
    @endif

    {{-- 5. Sao kê kỳ trước (1 dòng) — số trên bảng kê ngân hàng nhập ở trang Sao kê. --}}
    @if ($st !== null)
        <div class="cc-stmt1" data-testid="card-statement-section" x-show="showSection('stmt')">
            <div style="min-width:0">
                <div class="a">Sao kê kỳ trước · <span data-testid="card-statement-period">{{ $st['cycle_label'] }}</span></div>
                @if ($st['data_entered'])
                    <div class="b" data-testid="card-statement-values">
                        <b class="num"><x-credit-card.money :value="$st['actual_spend']" /></b>
                        <span style="color:var(--muted)">· hoàn</span>
                        <span class="num" style="color:var(--money);font-weight:600"><x-credit-card.money :value="$st['actual_reward']" /></span>
                    </div>
                @else
                    <div class="b" data-testid="card-statement-empty">
                        <span style="color:var(--muted)">Chưa nhập ·</span>
                        <a href="{{ route('credit-cards.statements') }}">Nhập sao kê</a>
                    </div>
                @endif
            </div>
            @php
                $debt = Fmt::money($st['closing_balance'], auth()->id());
                $dueLabel = $st['due_short'] ?? null;
            @endphp
            <span class="pill {{ $st['is_paid'] ? 'pill-green' : 'pill-orange' }}"
                  data-testid="card-statement-payment-status"
                  title="Dư nợ {{ $debt }}{{ $st['minimum_payment'] !== null ? ' · tối thiểu '.Fmt::money($st['minimum_payment'], auth()->id()) : '' }}{{ $st['due_label'] ? ' · hạn '.$st['due_label'] : '' }}">{{ $st['is_paid'] ? '✓ Đã TT ' : 'Hạn TT ' }}{{ $dueLabel ?? '—' }}</span>
        </div>
    @endif

    <div class="ccard-foot">
        <a href="{{ $c['history_url'] }}" class="btn" data-testid="card-history-link">Xem chi tiết</a>
        @if ($c['can_add_transaction'])
            <button type="button" class="btn btn-primary" data-testid="card-add-transaction" @click="openForm({{ $id }})">+ Giao dịch</button>
        @endif
    </div>
</li>
