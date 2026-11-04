{{--
    Trang KẾT QUẢ báo cáo — /thetindung/bao-cao/{id}

    ---------------------------------------------------------------------------
    SỐ LÀ SỐ SERVER TÍNH, BLADE CHỈ IN
    ---------------------------------------------------------------------------
    Mọi tổng chi tiêu / cashback do `CreditCardReportService` cộng bằng SQL +
    `Decimal` (chuỗi/bcmath) rồi truyền xuống. Blade không tự cộng, không gọi
    policy, không suy ra kỳ — nhờ vậy bảng, footer và trang Sao kê luôn cùng một
    con số.

    ---------------------------------------------------------------------------
    CHỌN KỲ Ở ĐÂY, KHÔNG LƯU KỲ VÀO BÁO CÁO
    ---------------------------------------------------------------------------
    Dropdown gửi lại `?period=` và tự submit. Kỳ đặc biệt "kỳ hiện tại" để mỗi thẻ
    tự lấy kỳ đang mở của nó; chọn một tháng thì lấy kỳ có `period_end` đúng tháng
    đó. Không có kỳ nào được tạo khi mở trang.

    ---------------------------------------------------------------------------
    BẢNG THEO DANH MỤC: THANH CUỘN RIÊNG
    ---------------------------------------------------------------------------
    Bảng có 4 + 2×N cột (N = số thẻ) — 4 cột tổng hợp (Danh mục, Tổng chi tiêu,
    Tổng cashback, Tỷ lệ) rồi tới từng cặp cột của mỗi thẻ. Rộng hơn màn hình
    điện thoại nên nằm trong khung `overflow-x-auto` riêng để cuộn ngang mà không
    kéo cả trang, và cột "Danh mục" dính bên trái để vẫn đọc được tên khi cuộn
    tới cột thẻ cuối.

    Cột "Danh mục" lấy độ rộng từ MỘT chỗ duy nhất: `<colgroup>` với cột tên
    `min-w-[180px] sm:min-w-[240px]` (để lại ít nhất ~1.5 từ nếu tên dài, như
    "Đi lại & di chuyển" chỉ xuống dòng 1 lần thay vì bẻ vụn) và các cột còn lại
    `min-w-[110px]` để không bao giờ nén mạnh. Nhờ đặt ở cấp `<col>` nên header
    (rowspan=2), từng dòng và cả hai dòng tổng thẳng cột mà KHÔNG cần lặp class
    trên mỗi ô; các ô tiền/tỷ lệ vẫn `whitespace-nowrap` nên số không dính vào
    nhau hay bị ép bé. Tên danh mục được `break-words` để xuống dòng tại khoảng
    trắng thay vì vỡ từ. Nhãn dòng tổng ("Tổng theo thẻ"/"Tổng tất cả") thêm
    `whitespace-nowrap` để giữ trên một dòng khi khung hẹp.

    ---------------------------------------------------------------------------
    SẮP XẾP CỘT (THEO THẺ LẪN THEO DANH MỤC)
    ---------------------------------------------------------------------------
    Header "Chi tiêu"/"Cashback"/"Tỷ lệ" (x. `sortable-header-cell`) gửi
    `?sort=&dir=`; controller `CreditCardSort::applyRows()` chỉ đổi THỨ TỰ dòng
    trên chính `rows` của service rồi truyền xuống — nên trang xem và file Excel
    xuất ra luôn cùng thứ tự. Nhấn lại cột đang active thì đảo chiều, nhấn cột mới
    mặc định asc; "—" (chi tiêu 0) luôn cuối. Dòng tổng nằm ở `tfoot` nên không
    bao giờ bị đảo.
--}}
@php
    $isByCategory = $data['mode'] === 'by_category';
    $title = $report->name;
@endphp

<x-credit-card.layout :title="$title" active="reports">

    <div class="space-y-4 sm:space-y-5">

        <div class="flex flex-wrap items-center justify-between gap-2">
            <a href="{{ route('credit-cards.reports') }}"
               class="text-sm text-gray-500 hover:text-gray-700">← Danh sách báo cáo</a>
            <div class="flex items-center gap-2">
                @if ($cards->isNotEmpty())
                    <a href="{{ route('credit-cards.reports.export', ['report' => $report->id, 'period' => $periodKey] + ($sortKey ? ['sort' => $sortKey, 'dir' => $sortDir] : [])) }}"
                       data-testid="report-export-link"
                       onclick="this.classList.add('pointer-events-none','opacity-60'); this.textContent='Đang tạo…';"
                       class="rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-1.5 text-xs font-semibold text-emerald-700 hover:bg-emerald-100">
                        Xuất Excel
                    </a>
                @endif
                <a href="{{ route('credit-cards.reports.edit', ['report' => $report->id]) }}"
                   data-testid="report-edit-link"
                   class="rounded-lg border border-gray-200 bg-white px-3 py-1.5 text-xs font-semibold text-gray-700 hover:bg-gray-50">
                    Sửa báo cáo
                </a>
            </div>
        </div>

        @if (session('error'))
            <div class="rounded-2xl bg-rose-50 border border-rose-200 p-4 text-sm text-rose-700" role="alert"
                 data-testid="report-export-error">
                {{ session('error') }}
            </div>
        @endif

        @if ($errors->any())
            <div class="rounded-2xl bg-rose-50 border border-rose-200 p-4 text-sm text-rose-700" role="alert">
                <ul class="list-disc list-inside space-y-0.5">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        {{-- Đầu trang: tên + kiểu + chọn kỳ --}}
        <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-4 sm:p-5">
            <div class="flex flex-wrap items-start justify-between gap-x-4 gap-y-3">
                <div class="min-w-0">
                    <h3 class="font-bold text-gray-800 text-base break-words" data-testid="report-title">{{ $report->name }}</h3>
                    <span class="inline-block mt-1.5 rounded-full bg-blue-50 px-2.5 py-0.5 text-[11px] font-semibold text-blue-700"
                          data-testid="report-type-label">
                        {{ $report->typeLabel() }}
                    </span>
                </div>

                @if ($cards->isNotEmpty())
                    <form method="GET"
                          action="{{ route('credit-cards.reports.show', ['report' => $report->id]) }}"
                          data-testid="period-selector"
                          class="shrink-0">
                        <label for="report-period" class="block text-xs font-medium text-gray-500 mb-1">Kỳ sao kê</label>
                        <div class="flex items-center gap-2">
                            <select id="report-period"
                                    name="period"
                                    data-testid="period-select"
                                    onchange="this.form.submit()"
                                    class="rounded-xl border-gray-300 text-sm shadow-sm focus:border-emerald-500 focus:ring-emerald-500">
                                @foreach ($periodOptions as $option)
                                    <option value="{{ $option['key'] }}" @selected($periodKey === $option['key'])>
                                        {{ $option['label'] }}
                                    </option>
                                @endforeach
                            </select>
                            <noscript>
                                <button type="submit"
                                        class="rounded-xl bg-emerald-600 px-3 py-2 text-xs font-semibold text-white">
                                    Xem
                                </button>
                            </noscript>
                        </div>
                        @if ($sortKey)
                            <input type="hidden" name="sort" value="{{ $sortKey }}">
                            <input type="hidden" name="dir" value="{{ $sortDir }}">
                        @endif
                    </form>
                @endif
            </div>
        </div>

        @if ($cards->isEmpty())
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-6 sm:p-8 text-center"
                 data-testid="report-no-cards">
                <p class="text-3xl sm:text-4xl leading-none" aria-hidden="true">💳</p>
                <h3 class="font-bold text-gray-800 text-lg mt-3">Báo cáo chưa có thẻ nào</h3>
                <p class="text-sm text-gray-500 mt-1.5">Báo cáo này không còn thẻ hợp lệ. Sửa báo cáo để chọn lại thẻ.</p>
                <a href="{{ route('credit-cards.reports.edit', ['report' => $report->id]) }}"
                   class="inline-block mt-4 rounded-xl bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-700">
                    Sửa báo cáo
                </a>
            </div>

        @elseif (! $isByCategory)
            {{-- ═══ BÁO CÁO A — CHI TIÊU THEO THẺ ═══ --}}
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden"
                 data-testid="report-by-card">
                <div class="px-4 sm:px-5 py-3.5 border-b border-gray-100">
                    <h3 class="font-semibold text-gray-800 text-sm">Chi tiêu theo thẻ</h3>
                </div>

                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="text-left text-xs uppercase tracking-wide text-gray-500 border-b border-gray-100">
                                <th data-testid="by-card-col-card" class="px-4 sm:px-5 py-2.5 font-semibold">Thẻ</th>
                                @include('credit-card.partials.sortable-header-cell', ['label' => 'Chi tiêu', 'key' => 'spend', 'prefix' => 'by-card', 'right' => true])
                                @include('credit-card.partials.sortable-header-cell', ['label' => 'Cashback', 'key' => 'cashback', 'prefix' => 'by-card', 'right' => true])
                                @include('credit-card.partials.sortable-header-cell', ['label' => 'Tỷ lệ', 'key' => 'percent', 'prefix' => 'by-card', 'right' => true])
                                <th data-testid="by-card-col-period" class="px-4 sm:px-5 py-2.5 font-semibold whitespace-nowrap">Kỳ sao kê</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-50">
                            @foreach ($data['rows'] as $row)
                                <tr data-testid="by-card-row-{{ $row['card_id'] }}">
                                    <td class="px-4 sm:px-5 py-3">
                                        <p class="font-medium text-gray-800">{{ $row['name'] }}</p>
                                        <p class="text-[11px] text-gray-400">
                                            {{ $row['bank'] ?? 'Không rõ ngân hàng' }}
                                            @if ($row['last4'])
                                                · •••• {{ $row['last4'] }}
                                            @endif
                                        </p>
                                    </td>
                                    <td class="px-4 sm:px-5 py-3 text-right font-semibold text-gray-800 whitespace-nowrap"
                                        data-testid="by-card-spend-{{ $row['card_id'] }}">
                                        <x-credit-card.money :value="$row['spend']" />
                                    </td>
                                    <td class="px-4 sm:px-5 py-3 text-right font-semibold text-emerald-600 whitespace-nowrap"
                                        data-testid="by-card-cashback-{{ $row['card_id'] }}">
                                        <x-credit-card.money :value="$row['cashback']" />
                                    </td>
                                    <td class="px-4 sm:px-5 py-3 text-right font-medium text-gray-600 whitespace-nowrap"
                                        data-testid="by-card-percent-{{ $row['card_id'] }}">
                                        <x-credit-card.percent :value="$row['percent']" />
                                    </td>
                                    <td class="px-4 sm:px-5 py-3 text-gray-600 whitespace-nowrap">
                                        @if ($row['has_period'])
                                            <span data-testid="by-card-period-{{ $row['card_id'] }}">{{ $row['period_label'] }}</span>
                                            @unless ($row['has_record'])
                                                <span class="block text-[11px] text-gray-400">Chưa có bản ghi kỳ · 0 đồng</span>
                                            @endunless
                                        @else
                                            <span class="text-gray-400">Kỳ này không nằm trong khoảng của thẻ</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot>
                            <tr class="border-t border-gray-200 bg-gray-50 font-bold text-gray-800">
                                <td class="px-4 sm:px-5 py-3">Tổng tất cả thẻ đã chọn</td>
                                <td class="px-4 sm:px-5 py-3 text-right whitespace-nowrap" data-testid="by-card-total-spend">
                                    <x-credit-card.money :value="$data['total_spend']" />
                                </td>
                                <td class="px-4 sm:px-5 py-3 text-right text-emerald-700 whitespace-nowrap" data-testid="by-card-total-cashback">
                                    <x-credit-card.money :value="$data['total_cashback']" />
                                </td>
                                <td class="px-4 sm:px-5 py-3 text-right whitespace-nowrap" data-testid="by-card-total-percent">
                                    <x-credit-card.percent :value="$data['total_percent']" />
                                </td>
                                <td></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>

        @else
            {{-- ═══ BÁO CÁO B — CHI TIÊU THEO DANH MỤC ═══ --}}
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden"
                 data-testid="report-by-category">
                <div class="px-4 sm:px-5 py-3.5 border-b border-gray-100">
                    <h3 class="font-semibold text-gray-800 text-sm">Chi tiêu theo danh mục</h3>
                    <p class="text-[11px] text-gray-500 mt-1">
                        Mỗi danh mục một dòng, mỗi thẻ hai cột chi tiêu / cashback. Dòng "Chưa phân loại" gom giao dịch không gắn danh mục.
                    </p>
                    @if (($excludedCategoryNames ?? collect())->isNotEmpty())
                        <p class="mt-1.5 text-[11px] text-amber-700" data-testid="report-excluded-summary">
                            Đã loại trừ:
                            <span class="font-medium">{{ $excludedCategoryNames->implode(', ') }}</span>
                            — các danh mục này không được tính vào bất kỳ tổng nào bên dưới.
                        </p>
                    @endif
                </div>

                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <colgroup>
                            <col class="min-w-[180px] sm:min-w-[240px]">
                            <col span="{{ 3 + count($data['columns']) * 2 }}" class="min-w-[110px]">
                        </colgroup>
                        <thead>
                            {{-- Hàng 1: 3 cột tổng hợp + tên thẻ (mỗi thẻ trải 2 cột) --}}
                            <tr class="text-left text-xs uppercase tracking-wide text-gray-500 border-b border-gray-100">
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

                {{-- Tổng gộp in riêng, không phụ thuộc cuộn ngang để luôn nhìn thấy --}}
                <div class="flex flex-wrap items-center gap-x-6 gap-y-1 px-4 sm:px-5 py-3.5 border-t border-gray-100 bg-gray-50">
                    <p class="text-sm text-gray-600">
                        Tổng chi tiêu:
                        <span class="font-bold text-gray-900" data-testid="grand-spend"><x-credit-card.money :value="$data['grand']['spend']" /></span>
                    </p>
                    <p class="text-sm text-gray-600">
                        Tổng cashback:
                        <span class="font-bold text-emerald-700" data-testid="grand-cashback"><x-credit-card.money :value="$data['grand']['cashback']" /></span>
                    </p>
                    <p class="text-sm text-gray-600">
                        Tỷ lệ Cashback/Chi tiêu:
                        <span class="font-bold text-gray-900" data-testid="grand-percent"><x-credit-card.percent :value="$data['grand']['percent']" /></span>
                    </p>
                </div>
            </div>

            {{-- Lưu chi tiêu theo danh mục của kỳ đang xem thành bộ có tên → tải lại ở "Tối ưu bộ thẻ". --}}
            @php
                $periodLabel = collect($periodOptions)->firstWhere('key', $periodKey)['label'] ?? '';
                $defaultProfileName = \Illuminate\Support\Str::limit($report->name.' – '.$periodLabel, 150, '');
            @endphp
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-4 sm:p-5" data-testid="spending-profile-panel">
                @if ($saved = session('spending_profile_saved'))
                    <div class="mb-3 rounded-xl bg-emerald-50 border border-emerald-200 px-3 py-2 text-sm text-emerald-800"
                         data-testid="spending-profile-saved">
                        Đã lưu bộ chi tiêu <span class="font-semibold">“{{ $saved['name'] }}”</span>.
                        <a href="{{ route('credit-cards.compare', ['tab' => 'optimize', 'profile' => $saved['id']]) }}"
                           class="font-semibold underline">Dùng ở Tối ưu bộ thẻ →</a>
                    </div>
                @endif
                <form method="POST"
                      action="{{ route('credit-cards.reports.spending-profile', ['report' => $report->id]) }}"
                      class="flex flex-wrap items-end gap-3">
                    @csrf
                    <input type="hidden" name="period" value="{{ $periodKey }}">
                    <div class="min-w-0 flex-1 basis-64">
                        <label for="spending-profile-name" class="block text-sm font-semibold text-gray-700">Lưu chi tiêu theo danh mục</label>
                        <p class="text-xs text-gray-500 mt-0.5 mb-1.5">
                            Chốt số chi tiêu từng danh mục của kỳ đang xem (bỏ dòng “Chưa phân loại”) để tải lại ở
                            Tối ưu bộ thẻ, khỏi nhập tay.
                        </p>
                        <input id="spending-profile-name" name="name" type="text" maxlength="150" required
                               value="{{ old('name', $defaultProfileName) }}"
                               data-testid="spending-profile-name"
                               class="w-full h-10 rounded-xl border-gray-300 text-sm px-3 shadow-sm focus:border-emerald-500 focus:ring-emerald-500">
                    </div>
                    <button type="submit" data-testid="spending-profile-save"
                            class="h-10 rounded-xl bg-emerald-600 px-4 text-sm font-semibold text-white hover:bg-emerald-700">
                        Lưu bộ chi tiêu
                    </button>
                </form>
            </div>
        @endif
    </div>

</x-credit-card.layout>
