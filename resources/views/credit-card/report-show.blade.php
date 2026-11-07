{{--
    Trang KẾT QUẢ báo cáo — /thetindung/bao-cao/{id} (bản thiết kế bao-cao.html).

    Bố cục: cột trái "Báo cáo đã lưu" (x-credit-card.report-shell) · bên phải đầu
    báo cáo (tên, kiểu, kỳ, Sửa/Xoá/Lưu bộ chi tiêu/Xuất Excel) + 3 chỉ số tổng ·
    bảng chi tiết có thanh tỷ trọng · "Xu hướng 6 kỳ".

    ---------------------------------------------------------------------------
    SỐ LÀ SỐ SERVER TÍNH, BLADE CHỈ IN
    ---------------------------------------------------------------------------
    Mọi tổng chi tiêu / cashback do `CreditCardReportService` cộng bằng SQL +
    `Decimal` rồi truyền xuống. Tỷ trọng chỉ là tỷ lệ hiển thị (`Decimal::percent`).

    ---------------------------------------------------------------------------
    CHỌN KỲ Ở ĐÂY, KHÔNG LƯU KỲ VÀO BÁO CÁO
    ---------------------------------------------------------------------------
    Dropdown gửi lại `?period=` và tự submit: kỳ hiện tại của từng thẻ, 3 / 6 kỳ
    gần nhất, hoặc một kỳ tháng. Không có kỳ nào được tạo khi mở trang.

    ---------------------------------------------------------------------------
    BẢNG THEO DANH MỤC: THANH CUỘN RIÊNG, CỘT TÊN DÍNH TRÁI
    ---------------------------------------------------------------------------
    Bảng chéo 4 + 2×N cột nằm trong khung `overflow-x-auto` riêng; cột "Danh mục"
    lấy độ rộng từ MỘT chỗ duy nhất (`<colgroup>`), dính trái khi cuộn.

    ---------------------------------------------------------------------------
    SẮP XẾP CỘT
    ---------------------------------------------------------------------------
    Header "Chi tiêu"/"Cashback"/"Tỷ lệ" (`sortable-header-cell`) gửi `?sort=&dir=`;
    controller chỉ đổi THỨ TỰ dòng — trang xem và file Excel luôn cùng thứ tự.
--}}
@use('App\Support\CreditCard\Decimal')
@use('App\Support\CreditCard\CardColor')
@use('App\Support\CreditCard\CreditCardMoneyFormatter')
@php
    $isByCategory = $data['mode'] === 'by_category';
    $title = $report->name;
    $periodLabel = collect($periodOptions)->firstWhere('key', $periodKey)['label'] ?? '';

    $totalSpend = $isByCategory ? $data['grand']['spend'] : $data['total_spend'];
    $totalCashback = $isByCategory ? $data['grand']['cashback'] : $data['total_cashback'];
    $totalPercent = $isByCategory ? $data['grand']['percent'] : $data['total_percent'];

    // Tỷ trọng chi tiêu của một dòng trên tổng — chỉ là tỷ lệ hiển thị.
    $shareOf = fn (string $spend): ?string => Decimal::isPositive($totalSpend) ? Decimal::percent($spend, $totalSpend) : null;
    $colorOf = $cards->mapWithKeys(fn ($card) => [(int) $card->id => CardColor::for($card)]);

    // Dòng xếp hạng (bản thiết kế): theo thẻ = dòng của bảng; theo danh mục = tổng mỗi danh mục.
    $rankRows = $isByCategory
        ? collect($data['rows'])->sortByDesc(fn ($r) => (float) $r['spend_total'])->values()
        : collect();
    $maxShare = $isByCategory
        ? max(1.0, (float) ($rankRows->max(fn ($r) => (float) $r['spend_total']) ?? 0))
        : max(1.0, (float) (collect($data['rows'])->max(fn ($r) => (float) $r['spend']) ?? 0));

    $trendMax = max(1.0, (float) (collect($trend)->max(fn ($m) => (float) $m['spend']) ?? 0));
    $itemCount = $isByCategory ? count($data['rows']) : count($data['rows']);
@endphp

<x-credit-card.layout :title="$title" active="reports">
    <x-slot name="appbarAction">
        <a href="{{ route('credit-cards.reports.create') }}" class="icon-btn" aria-label="Tạo báo cáo"
           style="background:var(--accent);border-color:var(--accent);color:#fff">
            <x-credit-card.icon name="plus" :size="20" />
        </a>
    </x-slot>

    <x-credit-card.report-shell :saved="$savedReports" :current="$report->id" :profile-count="$profileCount">
    <div class="rp-viewer" x-data="{ saveSet: @js((bool) old('name')) }">

        @if (session('error'))
            <div class="err-box" role="alert" data-testid="report-export-error">{{ session('error') }}</div>
        @endif

        @if ($errors->any())
            <div class="err-box" role="alert">
                <ul style="margin:0;padding-left:18px">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        {{-- ═══ ĐẦU BÁO CÁO ═══ --}}
        <section class="panel rp-vhead" aria-labelledby="report-title">
            <div class="top">
                <div style="min-width:0">
                    <h2 id="report-title" data-testid="report-title">{{ $report->name }}</h2>
                    <div class="meta">
                        <span class="pill pill-blue" data-testid="report-type-label">{{ $report->typeLabel() }}</span>
                        <span>{{ $periodLabel }} · {{ $cards->count() }} thẻ{{ $isByCategory ? ' · '.$itemCount.' danh mục' : '' }}</span>
                    </div>
                </div>
                <div class="vacts">
                    <a href="{{ route('credit-cards.reports.edit', ['report' => $report->id]) }}"
                       data-testid="report-edit-link" class="btn">Sửa</a>
                    <form method="POST" action="{{ route('credit-cards.reports.destroy', ['report' => $report->id]) }}"
                          onsubmit="return confirm(@js('Xoá báo cáo “'.$report->name.'”?'));" style="display:contents">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="btn btn-danger" data-testid="report-delete">Xoá</button>
                    </form>
                    @if ($isByCategory && $cards->isNotEmpty())
                        <button type="button" class="btn" data-testid="report-save-set" @click="saveSet = ! saveSet">Lưu bộ chi tiêu</button>
                    @endif
                    @if ($cards->isNotEmpty())
                        <a href="{{ route('credit-cards.reports.export', ['report' => $report->id, 'period' => $periodKey] + ($sortKey ? ['sort' => $sortKey, 'dir' => $sortDir] : [])) }}"
                           data-testid="report-export-link"
                           onclick="this.classList.add('is-busy'); this.lastChild.textContent = 'Đang tạo…';"
                           class="btn btn-primary">
                            <x-credit-card.icon name="download" :size="16" /><span>Xuất Excel</span>
                        </a>
                    @endif
                </div>
            </div>

            @if ($saved = session('spending_profile_saved'))
                <div class="rp-toast" role="status" data-testid="spending-profile-saved">
                    <x-credit-card.icon name="check" :size="16" />
                    <span>Đã lưu bộ chi tiêu <b>“{{ $saved['name'] }}”</b></span>
                    <a href="{{ route('credit-cards.compare', ['tab' => 'optimize', 'profile' => $saved['id']]) }}" class="link" style="font-weight:600;white-space:nowrap">Dùng ở Tối ưu bộ thẻ →</a>
                </div>
            @endif

            @if ($cards->isNotEmpty())
                <form method="GET"
                      action="{{ route('credit-cards.reports.show', ['report' => $report->id]) }}"
                      data-testid="period-selector"
                      class="rp-period">
                    <label for="report-period">Khoảng thời gian</label>
                    <select id="report-period"
                            name="period"
                            data-testid="period-select"
                            onchange="this.form.submit()"
                            class="f-select">
                        @foreach ($periodOptions as $option)
                            <option value="{{ $option['key'] }}" @selected($periodKey === $option['key'])>
                                {{ $option['label'] }}
                            </option>
                        @endforeach
                    </select>
                    <noscript><button type="submit" class="btn">Xem</button></noscript>
                    @if ($sortKey)
                        <input type="hidden" name="sort" value="{{ $sortKey }}">
                        <input type="hidden" name="dir" value="{{ $sortDir }}">
                    @endif
                </form>

                <div class="rp-vk">
                    <div><div class="l">Tổng chi tiêu</div><div class="v"><x-credit-card.money :value="$totalSpend" /></div></div>
                    <div><div class="l">Cashback</div><div class="v money"><x-credit-card.money :value="$totalCashback" /></div></div>
                    <div><div class="l">Tỷ lệ hoàn</div><div class="v"><x-credit-card.percent :value="$totalPercent" /></div></div>
                </div>
            @endif
        </section>

        @if ($cards->isEmpty())
            <div class="panel empty" data-testid="report-no-cards">
                <p style="margin:0;font-size:16px;font-weight:600;color:var(--ink)">Báo cáo chưa có thẻ nào</p>
                <p style="margin:6px 0 0">Báo cáo này không còn thẻ hợp lệ. Sửa báo cáo để chọn lại thẻ.</p>
                <a href="{{ route('credit-cards.reports.edit', ['report' => $report->id]) }}" class="btn btn-primary" style="margin-top:14px">Sửa báo cáo</a>
            </div>

        @elseif (! $isByCategory)
            {{-- ═══ BÁO CÁO A — CHI TIÊU THEO THẺ ═══ --}}
            <section class="panel" style="overflow:hidden" data-testid="report-by-card">
                <div class="rp-tbl-head"><h3>Chi tiết theo thẻ</h3><span>{{ count($data['rows']) }} thẻ</span></div>

                <div class="table-wrap-x">
                    <table class="data-table rp-rep">
                        <thead>
                            <tr>
                                <th scope="col" class="rk">#</th>
                                <th data-testid="by-card-col-card" scope="col">Thẻ</th>
                                @include('credit-card.partials.sortable-header-cell', ['label' => 'Chi tiêu', 'key' => 'spend', 'prefix' => 'by-card', 'right' => true])
                                <th scope="col" class="hide-m" style="width:190px">Tỷ trọng</th>
                                @include('credit-card.partials.sortable-header-cell', ['label' => 'Cashback', 'key' => 'cashback', 'prefix' => 'by-card', 'right' => true])
                                @include('credit-card.partials.sortable-header-cell', ['label' => 'Tỷ lệ', 'key' => 'percent', 'prefix' => 'by-card', 'right' => true])
                                <th data-testid="by-card-col-period" scope="col" class="hide-m" style="white-space:nowrap">Kỳ sao kê</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($data['rows'] as $i => $row)
                                @php $share = $shareOf($row['spend']); @endphp
                                <tr data-testid="by-card-row-{{ $row['card_id'] }}">
                                    <td class="rk">{{ $i + 1 }}</td>
                                    <td>
                                        <div class="nm">
                                            <span class="chip-color" style="background:{{ $colorOf[$row['card_id']] ?? '#667085' }}"></span>
                                            <span style="min-width:0">
                                                <b>{{ $row['name'] }}</b>
                                                <small>
                                                    {{ $row['bank'] ?? 'Không rõ ngân hàng' }}@if ($row['last4']) · •••• {{ $row['last4'] }}@endif
                                                </small>
                                            </span>
                                        </div>
                                    </td>
                                    <td class="right num nowrap" style="font-weight:600"
                                        data-testid="by-card-spend-{{ $row['card_id'] }}"><x-credit-card.money :value="$row['spend']" /></td>
                                    <td class="hide-m">
                                        <div class="rp-share"><div class="bar"><span class="fill" style="width:{{ round(((float) $row['spend']) / $maxShare * 100) }}%"></span></div><em>{{ \App\Support\CreditCard\CreditCardPercentFormatter::text($share) }}</em></div>
                                    </td>
                                    <td class="right num nowrap money" style="font-weight:700"
                                        data-testid="by-card-cashback-{{ $row['card_id'] }}"><x-credit-card.money :value="$row['cashback']" /></td>
                                    <td class="right nowrap"
                                        data-testid="by-card-percent-{{ $row['card_id'] }}"><x-credit-card.percent :value="$row['percent']" /></td>
                                    <td class="hide-m" style="color:var(--muted);font-size:13px;white-space:nowrap">
                                        @if ($row['has_period'])
                                            <span data-testid="by-card-period-{{ $row['card_id'] }}">{{ $row['period_label'] }}</span>
                                            @unless ($row['has_record'])
                                                <small style="display:block;font-size:11px;color:var(--muted-2)">Chưa có bản ghi kỳ · 0 đồng</small>
                                            @endunless
                                        @else
                                            <span style="color:var(--muted-2)">Kỳ này không nằm trong khoảng của thẻ</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot>
                            <tr>
                                <td class="rk"></td>
                                <td>Tổng tất cả thẻ đã chọn</td>
                                <td class="right nowrap" data-testid="by-card-total-spend"><x-credit-card.money :value="$data['total_spend']" /></td>
                                <td class="hide-m" style="font-size:12px;color:var(--muted)">100%</td>
                                <td class="right nowrap money" data-testid="by-card-total-cashback"><x-credit-card.money :value="$data['total_cashback']" /></td>
                                <td class="right nowrap" data-testid="by-card-total-percent"><x-credit-card.percent :value="$data['total_percent']" /></td>
                                <td class="hide-m"></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </section>

        @else
            {{-- ═══ TỶ TRỌNG THEO DANH MỤC (bản thiết kế) ═══ --}}
            @if ($rankRows->isNotEmpty())
                <section class="panel" style="overflow:hidden" data-testid="report-category-share">
                    <div class="rp-tbl-head"><h3>Tỷ trọng theo danh mục</h3><span>{{ $rankRows->count() }} danh mục</span></div>
                    <ol class="rp-ranks">
                        @foreach ($rankRows as $i => $row)
                            <li>
                                <span class="rk">{{ $i + 1 }}</span>
                                <span class="dot" @if ($row['is_uncategorized']) style="background:#98A2B3" @endif></span>
                                <span class="nm">{{ $row['name'] }}</span>
                                <span class="rp-share"><span class="bar"><span class="fill" style="width:{{ round(((float) $row['spend_total']) / $maxShare * 100) }}%"></span></span><em>{{ \App\Support\CreditCard\CreditCardPercentFormatter::text($shareOf($row['spend_total'])) }}</em></span>
                                <span class="amt num"><x-credit-card.money :value="$row['spend_total']" /></span>
                                <span class="cb num"><x-credit-card.money :value="$row['cashback_total']" /></span>
                            </li>
                        @endforeach
                    </ol>
                </section>
            @endif

            {{-- ═══ BÁO CÁO B — CHI TIÊU THEO DANH MỤC × THẺ ═══ --}}
            <div class="panel" style="overflow:hidden"
                 data-testid="report-by-category">
                <div class="rp-tbl-head" style="flex-wrap:wrap">
                    <div style="min-width:0">
                        <h3>Chi tiêu theo danh mục</h3>
                        <p style="margin:2px 0 0;font-size:12px;color:var(--muted)">
                            Mỗi danh mục một dòng, mỗi thẻ hai cột chi tiêu / cashback. Dòng "Chưa phân loại" gom giao dịch không gắn danh mục.
                        </p>
                        @if (($excludedCategoryNames ?? collect())->isNotEmpty())
                            <p style="margin:4px 0 0;font-size:12px;color:var(--warn)" data-testid="report-excluded-summary">
                                Đã loại trừ:
                                <span style="font-weight:600">{{ $excludedCategoryNames->implode(', ') }}</span>
                                — các danh mục này không được tính vào bất kỳ tổng nào bên dưới.
                            </p>
                        @endif
                    </div>
                </div>

                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <colgroup>
                            <col class="min-w-[180px] sm:min-w-[240px]">
                            <col span="{{ 3 + count($data['columns']) * 2 }}" class="min-w-[110px]">
                        </colgroup>
                        <thead>
                            {{-- Hàng 1: 3 cột tổng hợp + tên thẻ (mỗi thẻ trải 2 cột) --}}
                            <tr class="text-left text-xs uppercase tracking-wide text-gray-500 border-b border-gray-100 bg-gray-50">
                                <th rowspan="2" data-testid="category-col-name"
                                    class="sticky left-0 z-10 bg-white px-4 sm:px-5 py-2.5 font-semibold text-left align-bottom whitespace-nowrap">
                                    Danh mục
                                </th>
                                @include('credit-card.partials.sortable-header-cell', ['label' => 'Tổng chi tiêu', 'key' => 'spend', 'prefix' => 'category', 'right' => true, 'tight' => true, 'rowspan' => 2])
                                @include('credit-card.partials.sortable-header-cell', ['label' => 'Tổng cashback', 'key' => 'cashback', 'prefix' => 'category', 'right' => true, 'tight' => true, 'rowspan' => 2])
                                @include('credit-card.partials.sortable-header-cell', ['label' => 'Tỷ lệ', 'key' => 'percent', 'prefix' => 'category', 'right' => true, 'tight' => true, 'rowspan' => 2])
                                @foreach ($data['columns'] as $column)
                                    <th colspan="2" data-testid="category-card-col-{{ $column['card_id'] }}"
                                        class="px-3 py-2 font-semibold text-center border-l border-gray-100 min-w-[180px]">
                                        <span class="block text-gray-700 normal-case">{{ $column['name'] }}</span>
                                        <span class="block text-[10px] font-normal normal-case text-gray-400">
                                            {{ $column['bank'] ?? 'Không rõ ngân hàng' }}@if ($column['last4']) · •••• {{ $column['last4'] }}@endif
                                        </span>
                                        @php $cardPeriod = $data['periods'][$column['card_id']] ?? null; @endphp
                                        @if ($cardPeriod && $cardPeriod['label'])
                                            <span class="block text-[10px] font-normal normal-case text-gray-400">{{ $cardPeriod['label'] }}</span>
                                        @endif
                                    </th>
                                @endforeach
                            </tr>
                            {{-- Hàng 2: nhãn con của từng thẻ --}}
                            <tr class="text-[10px] uppercase tracking-wide text-gray-400 border-b border-gray-100">
                                @foreach ($data['columns'] as $column)
                                    <th class="px-3 py-1.5 font-medium text-right border-l border-gray-100">Chi tiêu</th>
                                    <th class="px-3 py-1.5 font-medium text-right">Cashback</th>
                                @endforeach
                            </tr>
                        </thead>

                        <tbody class="divide-y divide-gray-50">
                            @forelse ($data['rows'] as $row)
                                @php $rowKey = $row['category_id'] ?? 'uncategorized'; @endphp
                                <tr data-testid="category-row-{{ $rowKey }}"
                                    class="{{ $row['is_uncategorized'] ? 'bg-gray-50/60' : '' }}">
<td class="sticky left-0 z-10 {{ $row['is_uncategorized'] ? 'bg-gray-50' : 'bg-white' }} px-4 sm:px-5 py-3">
                                            <span class="font-medium text-gray-800 break-words">{{ $row['name'] }}</span>
                                        </td>
                                    <td class="px-3 py-3 text-right font-semibold text-gray-800 whitespace-nowrap border-l border-gray-100"
                                        data-testid="category-row-{{ $rowKey }}-spend-total">
                                        <x-credit-card.money :value="$row['spend_total']" />
                                    </td>
                                    <td class="px-3 py-3 text-right font-semibold text-emerald-600 whitespace-nowrap"
                                        data-testid="category-row-{{ $rowKey }}-cashback-total">
                                        <x-credit-card.money :value="$row['cashback_total']" />
                                    </td>
                                    <td class="px-3 py-3 text-right font-medium text-gray-600 whitespace-nowrap"
                                        data-testid="category-row-{{ $rowKey }}-percent">
                                        <x-credit-card.percent :value="$row['percent']" />
                                    </td>
                                    @foreach ($data['columns'] as $column)
                                        @php
                                            $cell = $row['cells'][$column['card_id']] ?? ['spend' => '0.00', 'cashback' => '0.00'];
                                        @endphp
                                        <td class="px-3 py-3 text-right text-gray-700 whitespace-nowrap border-l border-gray-100"
                                            data-testid="cell-{{ $column['card_id'] }}-{{ $rowKey }}-spend">
                                            <x-credit-card.money :value="$cell['spend']" />
                                        </td>
                                        <td class="px-3 py-3 text-right text-emerald-600 whitespace-nowrap"
                                            data-testid="cell-{{ $column['card_id'] }}-{{ $rowKey }}-cashback">
                                            <x-credit-card.money :value="$cell['cashback']" />
                                        </td>
                                    @endforeach
                                </tr>
                            @empty
                                <tr>
                                    <td class="px-4 sm:px-5 py-6 text-sm text-gray-500"
                                        colspan="{{ 4 + count($data['columns']) * 2 }}"
                                        data-testid="category-empty">
                                        @if ($data['had_data'] ?? false)
                                            Không có danh mục phù hợp với bộ lọc loại trừ.
                                        @else
                                            Kỳ này chưa có giao dịch nào.
                                        @endif
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>

                        <tfoot>
                            {{-- Tổng theo cột (mỗi thẻ) — cộng cả dòng "Chưa phân loại" --}}
                            <tr class="border-t border-gray-200 bg-gray-50 font-semibold text-gray-800">
                                <td class="sticky left-0 z-10 bg-gray-50 px-4 sm:px-5 py-3 whitespace-nowrap">Tổng theo thẻ</td>
                                <td class="px-3 py-3 text-right whitespace-nowrap border-l border-gray-100" data-testid="card-total-spend">
                                    <x-credit-card.money :value="$data['grand']['spend']" />
                                </td>
                                <td class="px-3 py-3 text-right text-emerald-700 whitespace-nowrap" data-testid="card-total-cashback">
                                    <x-credit-card.money :value="$data['grand']['cashback']" />
                                </td>
                                <td class="px-3 py-3 text-right whitespace-nowrap" data-testid="card-total-percent">
                                    <x-credit-card.percent :value="$data['grand']['percent']" />
                                </td>
                                @foreach ($data['columns'] as $column)
                                    @php $t = $data['card_totals'][$column['card_id']] ?? ['spend' => '0.00', 'cashback' => '0.00']; @endphp
                                    <td class="px-3 py-3 text-right whitespace-nowrap border-l border-gray-100"
                                        data-testid="card-total-{{ $column['card_id'] }}-spend">
                                        <x-credit-card.money :value="$t['spend']" />
                                    </td>
                                    <td class="px-3 py-3 text-right text-emerald-700 whitespace-nowrap"
                                        data-testid="card-total-{{ $column['card_id'] }}-cashback">
                                        <x-credit-card.money :value="$t['cashback']" />
                                    </td>
                                @endforeach
                            </tr>
                            {{-- Tổng tất cả: gộp mọi thẻ và mọi danh mục --}}
                            <tr class="bg-gray-100 font-bold text-gray-900">
                                <td class="sticky left-0 z-10 bg-gray-100 px-4 sm:px-5 py-3 whitespace-nowrap">Tổng tất cả</td>
                                <td class="px-3 py-3 text-right whitespace-nowrap border-l border-gray-100" data-testid="grand-row-spend">
                                    <x-credit-card.money :value="$data['grand']['spend']" />
                                </td>
                                <td class="px-3 py-3 text-right text-emerald-700 whitespace-nowrap" data-testid="grand-row-cashback">
                                    <x-credit-card.money :value="$data['grand']['cashback']" />
                                </td>
                                <td class="px-3 py-3 text-right whitespace-nowrap" data-testid="grand-row-percent">
                                    <x-credit-card.percent :value="$data['grand']['percent']" />
                                </td>
                                @foreach ($data['columns'] as $column)
                                    @php $t = $data['card_totals'][$column['card_id']] ?? ['spend' => '0.00', 'cashback' => '0.00']; @endphp
                                    <td class="px-3 py-3 text-right whitespace-nowrap border-l border-gray-100"
                                        data-testid="grand-card-{{ $column['card_id'] }}-spend">
                                        <x-credit-card.money :value="$t['spend']" />
                                    </td>
                                    <td class="px-3 py-3 text-right text-emerald-700 whitespace-nowrap"
                                        data-testid="grand-card-{{ $column['card_id'] }}-cashback">
                                        <x-credit-card.money :value="$t['cashback']" />
                                    </td>
                                @endforeach
                            </tr>
                        </tfoot>
                    </table>
                </div>

                {{-- Tổng gộp in riêng, không phụ thuộc cuộn ngang --}}
                <div class="rp-grand">
                    <span>Tổng chi tiêu: <b data-testid="grand-spend"><x-credit-card.money :value="$data['grand']['spend']" /></b></span>
                    <span>Tổng cashback: <b class="money" data-testid="grand-cashback"><x-credit-card.money :value="$data['grand']['cashback']" /></b></span>
                    <span>Tỷ lệ hoàn: <b data-testid="grand-percent"><x-credit-card.percent :value="$data['grand']['percent']" /></b></span>
                </div>
            </div>

            {{-- Lưu chi tiêu theo danh mục của kỳ đang xem thành BỘ CHI TIÊU (lưu theo tài
                 khoản) → dùng lại ở Lựa chọn thẻ › Tối ưu bộ thẻ. Khoảng nhiều kỳ được
                 quy về trung bình một kỳ. --}}
            @php
                $defaultProfileName = \Illuminate\Support\Str::limit($report->name.' – '.$periodLabel, 150, '');
            @endphp
            <div class="panel rp-setform" data-testid="spending-profile-panel" x-show="saveSet" x-cloak>
                <form method="POST"
                      action="{{ route('credit-cards.reports.spending-profile', ['report' => $report->id]) }}"
                      class="rp-setform-in">
                    @csrf
                    <input type="hidden" name="period" value="{{ $periodKey }}">
                    <div style="flex:1 1 260px;min-width:0">
                        <label for="spending-profile-name" style="display:block;font-size:13px;font-weight:600">Lưu chi tiêu theo danh mục</label>
                        <p style="margin:2px 0 6px;font-size:12px;color:var(--muted)">
                            Chốt số chi tiêu từng danh mục của kỳ đang xem (bỏ dòng “Chưa phân loại”{{ \App\Services\CreditCard\CreditCardReportService::periodCount($periodKey) > 1 ? ', quy về trung bình một kỳ' : '' }}) để tải lại ở
                            Tối ưu bộ thẻ, khỏi nhập tay.
                        </p>
                        <input id="spending-profile-name" name="name" type="text" maxlength="150" required
                               value="{{ old('name', $defaultProfileName) }}"
                               data-testid="spending-profile-name"
                               class="f-money" style="text-align:left">
                    </div>
                    <button type="submit" data-testid="spending-profile-save" class="btn btn-primary" style="height:40px">
                        Lưu bộ chi tiêu
                    </button>
                </form>
            </div>
        @endif

        {{-- ═══ XU HƯỚNG 6 KỲ ═══ Tổng của từng kỳ tháng (cũ → mới), cùng phép tính bảng trên. --}}
        @if ($cards->isNotEmpty() && count($trend) > 0)
            <section class="panel rp-chart" aria-labelledby="rp-chart-h" data-testid="report-trend">
                <h3 id="rp-chart-h">Xu hướng {{ count($trend) }} kỳ gần nhất</h3>
                <div class="rp-bars" role="img"
                     aria-label="Chi tiêu theo kỳ: {{ collect($trend)->map(fn ($m) => $m['label'].' '.CreditCardMoneyFormatter::compact($m['spend']))->implode(', ') }}"
                     style="grid-template-columns:repeat({{ count($trend) }},minmax(0,1fr))">
                    @foreach ($trend as $m)
                        @php $on = $periodKey === $m['key']; @endphp
                        <div class="col">
                            <small>{{ CreditCardMoneyFormatter::compact($m['spend']) }}</small>
                            <div @class(['b', 'on' => $on || ($periodKey === 'current' && $loop->last) || (isset(\App\Services\CreditCard\CreditCardReportService::RANGE_PERIODS[$periodKey]) && $loop->remaining < \App\Services\CreditCard\CreditCardReportService::periodCount($periodKey))])
                                 style="height:{{ max(2, round(((float) $m['spend']) / $trendMax * 150)) }}px"></div>
                            <span class="lb">{{ $m['label'] }}</span>
                            <span class="cbv">+{{ CreditCardMoneyFormatter::compact($m['cashback']) }}</span>
                        </div>
                    @endforeach
                </div>
            </section>
        @endif
    </div>
    </x-credit-card.report-shell>
</x-credit-card.layout>
