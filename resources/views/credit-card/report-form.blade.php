{{--
    Form tạo / sửa báo cáo — bản thiết kế bao-cao.html (khung "Báo cáo đã lưu" bên
    trái, trình soạn báo cáo bên phải). Dùng chung một view cho cả hai chế độ.

    ---------------------------------------------------------------------------
    KHÔNG LIỆT KÊ KỲ Ở ĐÂY
    ---------------------------------------------------------------------------
    Báo cáo lưu "xem gì", không lưu "kỳ nào". Khoảng thời gian (kỳ hiện tại, 3 / 6
    kỳ gần nhất, một kỳ tháng) chọn ở TRANG KẾT QUẢ, để cùng một báo cáo xem được
    nhiều kỳ mà không phải sửa cấu hình.

    ---------------------------------------------------------------------------
    THẺ Ở ĐÂY LÀ "LỌC"
    ---------------------------------------------------------------------------
    Checkbox chọn thẻ nào nằm trong báo cáo. Danh sách thẻ do server gửi xuống đã
    lọc theo chủ sở hữu; giá trị gửi lên còn bị `StoreReportRequest` kiểm lại.
--}}
@use('App\Support\CreditCard\CardColor')
@php
    $isEdit = $report !== null;
    $title = $isEdit ? 'Sửa báo cáo' : 'Tạo báo cáo';
@endphp

<x-credit-card.layout :title="$title" active="reports">

    <x-credit-card.report-shell :saved="$savedReports" :current="$report?->id" :profile-count="$profileCount" :editing="true" :can-create="$cards->isNotEmpty()">
        <section class="panel rp-editor" aria-labelledby="rp-ed-h">
            <h2 id="rp-ed-h">{{ $isEdit ? 'Sửa báo cáo' : 'Tạo báo cáo mới' }}</h2>
            <p class="muted" style="margin:-8px 0 0;font-size:13px">Đặt tên, chọn kiểu báo cáo và thẻ. Khoảng thời gian chọn ở trang kết quả.</p>

            @if ($errors->any())
                <div class="err-box" role="alert" data-testid="report-errors">
                    <p style="margin:0 0 4px;font-weight:600">Vui lòng kiểm tra lại:</p>
                    <ul style="margin:0;padding-left:18px">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <form method="POST" action="{{ $action }}" class="rp-form" data-testid="report-form">
                @csrf
                @if ($method !== 'POST')
                    @method($method)
                @endif

                <label class="rp-field" for="report-name">Tên báo cáo *
                    <input id="report-name"
                           name="name"
                           type="text"
                           maxlength="150"
                           required
                           data-testid="report-name"
                           value="{{ old('name', $report->name ?? '') }}"
                           placeholder="VD: Chi tiêu y tế quý 4">
                </label>

                {{-- Kiểu báo cáo: radio thật (ẩn) trong seg — quyết định cấu trúc bảng kết quả. --}}
                <fieldset class="rp-field" style="max-width:none;border:0;margin:0;padding:0">
                    <legend style="padding:0;margin-bottom:6px">Báo cáo theo *</legend>
                    <div class="seg rp-type" role="radiogroup" aria-label="Báo cáo theo">
                        @foreach ($types as $type)
                            <label class="rp-type-opt">
                                <input type="radio"
                                       name="type"
                                       value="{{ $type['value'] }}"
                                       @checked($selectedType === $type['value'])
                                       data-testid="report-type-{{ $type['value'] }}"
                                       class="sr-only">
                                <span>{{ $type['value'] === 'by_category' ? 'Theo danh mục' : 'Theo thẻ' }}</span>
                            </label>
                        @endforeach
                    </div>
                    <p class="muted" style="margin:6px 0 0;font-size:12px" data-role="type-hint">
                        Theo thẻ: một dòng một thẻ, kèm kỳ sao kê và tổng chi tiêu / cashback. Theo danh mục: một dòng một danh mục, mỗi thẻ hai cột chi tiêu và cashback.
                    </p>
                </fieldset>

                {{-- Thẻ nằm trong báo cáo --}}
                <div style="display:flex;flex-direction:column;gap:8px">
                    <div class="rp-picks-head">
                        <span>Chọn thẻ * <span class="muted" style="font-weight:400">· Đã chọn <b style="color:var(--accent)" data-testid="report-card-count">{{ count($selected) }}</b></span></span>
                        @if ($cards->isNotEmpty())
                            <button type="button" class="linkbtn" data-role="pick-all-cards">Chọn tất cả</button>
                        @endif
                    </div>

                    @if ($cards->isEmpty())
                        <p class="err-box" style="background:var(--subtle);border-color:var(--line);color:var(--muted)"
                           data-testid="report-no-cards">
                            Bạn chưa có thẻ tín dụng nào.
                            <a href="{{ route('credit-cards.manage') }}" class="link">Thêm thẻ</a>
                            trước khi tạo báo cáo.
                        </p>
                    @else
                        <div class="chips" data-role="card-picks">
                            @foreach ($cards as $card)
                                <label class="rp-pick">
                                    <input type="checkbox"
                                           name="card_ids[]"
                                           value="{{ $card->id }}"
                                           @checked(in_array((int) $card->id, $selected, true))
                                           data-testid="report-card-{{ $card->id }}">
                                    <span class="sw" style="background:{{ CardColor::for($card) }}"></span>
                                    <span>{{ $card->name }}<small> · {{ $card->bank?->name ?? 'Không rõ ngân hàng' }}@if ($card->card_number_last4) · •••• {{ $card->card_number_last4 }}@endif</small></span>
                                </label>
                            @endforeach
                        </div>
                    @endif
                </div>

                {{-- Loại trừ danh mục: chỉ áp dụng cho báo cáo theo danh mục --}}
                @if ($categories->isNotEmpty())
                    <div id="report-excluded-section" data-testid="report-excluded-categories">
                        <label class="block text-sm font-medium text-gray-700">
                            Loại trừ các danh mục
                            <span class="font-normal text-gray-400">(bỏ trống = tính trên tất cả danh mục)</span>
                        </label>
                        <p class="mt-1 text-xs text-gray-500">
                            Các danh mục được chọn sẽ không xuất hiện trong báo cáo và không được tính vào
                            tổng chi tiêu, cashback hoặc tỷ lệ.
                        </p>

                        {{-- Chọn/bỏ chọn TẤT CẢ danh mục để loại trừ — điều khiển UI thuần tuý,
                             KHÔNG có `name` nên không được gửi lên server. --}}
                        <label for="exclude-all-categories"
                               class="mt-2 inline-flex items-center gap-2 cursor-pointer select-none">
                            <input type="checkbox"
                                   id="exclude-all-categories"
                                   data-testid="exclude-all-toggle"
                                   aria-label="Chọn tất cả danh mục để loại trừ"
                                   class="h-4 w-4 rounded border-gray-300 text-emerald-600 focus:ring-emerald-500">
                            <span class="text-sm font-medium text-gray-700"
                                  data-testid="exclude-all-label"
                                  data-role="exclude-all-label">
                                Chọn tất cả danh mục để loại trừ
                            </span>
                        </label>

                        <div class="mt-2 flex flex-wrap gap-1.5" data-role="excluded-chips">
                            @foreach ($categories as $category)
                                {{-- `<label>` bao quanh checkbox THẬT; checkbox là nguồn chân lý,
                                     JS chỉ đồng bộ màu chip + nút chọn tất cả từ đó. --}}
                                <label class="inline-flex cursor-pointer select-none" data-role="excluded-chip">
                                    <input type="checkbox"
                                           name="excluded_category_ids[]"
                                           value="{{ $category->id }}"
                                           @checked(in_array((int) $category->id, $selectedExclusions, true))
                                           data-testid="exclude-category-{{ $category->id }}"
                                           class="sr-only">
                                    <span data-role="chip-label"
                                          class="inline-flex items-center px-3 h-9 rounded-full border text-xs font-medium transition-colors
                                                 bg-white text-gray-600 border-gray-200 hover:border-emerald-300">
                                        {{ $category->name }}
                                        @unless ($category->is_active)
                                            <span class="ml-1 text-[10px] opacity-75">(đã ẩn)</span>
                                        @endunless
                                    </span>
                                </label>
                            @endforeach
                        </div>
                    </div>
                @endif

                <div class="rp-foot">
                    <button type="submit"
                            data-testid="report-submit"
                            @disabled($cards->isEmpty())
                            class="btn btn-primary">
                        {{ $isEdit ? 'Lưu thay đổi' : 'Lưu báo cáo' }}
                    </button>
                    <a href="{{ $isEdit ? route('credit-cards.reports.show', ['report' => $report->id]) : route('credit-cards.reports') }}"
                       class="btn">Huỷ</a>
                </div>
            </form>
        </section>
    </x-credit-card.report-shell>

    {{-- Đếm thẻ đã chọn + "Chọn tất cả" cho ô chọn thẻ. --}}
<script>
    (function () {
        var boxes = Array.prototype.slice.call(document.querySelectorAll('input[name="card_ids[]"]'));
        var counter = document.querySelector('[data-testid="report-card-count"]');
        var all = document.querySelector('[data-role="pick-all-cards"]');

        var sync = function () {
            var n = boxes.filter(function (b) { return b.checked; }).length;
            if (counter) counter.textContent = String(n);
            if (all) all.textContent = n === boxes.length && n > 0 ? 'Bỏ chọn tất cả' : 'Chọn tất cả';
        };

        boxes.forEach(function (b) { b.addEventListener('change', sync); });

        if (all) {
            all.addEventListener('click', function () {
                var wanted = boxes.some(function (b) { return ! b.checked; });
                boxes.forEach(function (b) { b.checked = wanted; });
                sync();
            });
        }

        sync();
    })();
</script>

    {{-- Ẩn/hiện mục loại trừ theo kiểu báo cáo + đồng bộ chip / nút chọn tất cả.

     1. Dùng `hidden` chứ KHÔNG `disabled`: khi chọn "theo thẻ" các checkbox vẫn
        được gửi lên và được lưu, nên đổi qua lại kiểu báo cáo không làm mất lựa
        chọn trước khi lưu.
     2. Trạng thái màu của chip do JS bật/tắt TRỰC TIẾP các class tiện ích
        (`bg-emerald-600 text-white border-emerald-600` / nền trắng).
     3. Nút "Chọn tất cả / Bỏ chọn tất cả" là control UI thuần tuý, không submit. --}}
<script>
    (function () {
        var section = document.getElementById('report-excluded-section');
        if (!section) {
            return;
        }

        // --- Hiện/ẩn theo kiểu báo cáo ---
        var radios = Array.prototype.slice.call(document.querySelectorAll('input[name="type"]'));

        var syncTypeVisibility = function () {
            var checked = document.querySelector('input[name="type"]:checked');
            section.hidden = !checked || checked.value !== 'by_category';
        };

        radios.forEach(function (radio) {
            radio.addEventListener('change', syncTypeVisibility);
        });
        syncTypeVisibility();

        // --- Đồng bộ chip + Chọn tất cả ---
        var inputs = Array.prototype.slice.call(
            section.querySelectorAll('input[name="excluded_category_ids[]"]')
        );
        var selectAll = document.getElementById('exclude-all-categories');
        var selectAllLabel = section.querySelector('[data-testid="exclude-all-label"]');

        var chipFor = function (input) {
            var label = input.closest('label');
            return label ? label.querySelector('[data-role="chip-label"]') : null;
        };

        var CHIP_ON = ['bg-emerald-600', 'text-white', 'border-emerald-600'];
        var CHIP_OFF = ['bg-white', 'text-gray-600', 'border-gray-200'];

        var refreshChip = function (input) {
            var chip = chipFor(input);
            if (!chip) {
                return;
            }
            chip.classList.remove.apply(chip.classList, CHIP_OFF);
            chip.classList.remove.apply(chip.classList, CHIP_ON);
            chip.classList.add.apply(chip.classList, input.checked ? CHIP_ON : CHIP_OFF);
            chip.setAttribute('data-chosen', input.checked ? '1' : '0');
        };

        var refreshSelectAll = function () {
            if (!selectAll) {
                return;
            }

            var total = inputs.length;
            var chosen = inputs.filter(function (input) {
                return input.checked;
            }).length;
            var all = total > 0 && chosen === total;

            selectAll.checked = all;
            selectAll.indeterminate = chosen > 0 && !all;

            if (selectAllLabel) {
                selectAllLabel.textContent = all
                    ? 'Bỏ chọn tất cả danh mục để loại trừ'
                    : 'Chọn tất cả danh mục để loại trừ';
            }
        };

        inputs.forEach(function (input) {
            refreshChip(input);
            input.addEventListener('change', function () {
                refreshChip(input);
                refreshSelectAll();
            });
        });

        if (selectAll) {
            selectAll.addEventListener('change', function () {
                var wanted = selectAll.checked;
                inputs.forEach(function (input) {
                    input.checked = wanted;
                    refreshChip(input);
                });
                refreshSelectAll();
            });
        }

        refreshSelectAll();
    })();
</script>

</x-credit-card.layout>
