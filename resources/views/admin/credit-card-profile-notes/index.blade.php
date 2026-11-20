{{--
    Lưu ý hồ sơ — App\Http\Controllers\Admin\CreditCard\ProfileNoteAdminController.
    Mỗi mẫu thẻ hệ thống một thẻ: "Còn thiếu" (kiểm tra tự động), "Ghi chú hồ sơ có nhắc"
    (câu trích từ ghi chú) và ô "Lưu ý" admin tự sửa. PC: lưới 2 cột; mobile: 1 cột.
--}}
<x-app-layout>
    <x-slot name="header">
        <h2 class="font-bold text-2xl text-gray-800 leading-tight tracking-tight">Lưu ý hồ sơ</h2>
    </x-slot>

    @php
        $fmt = fn ($n) => number_format((int) $n, 0, ',', '.');
        $keep = array_filter(['q' => $search !== '' ? $search : null, 'all' => $showAll ? 1 : null]);
        $money = fn ($v) => $v === null ? 'chưa rõ' : ((float) $v == 0.0 ? 'Miễn phí' : number_format((float) $v, 0, ',', '.').'đ');
        $yesNo = fn ($v) => $v === null ? 'chưa rõ' : ($v ? 'có' : 'không');
        $dateVi = fn ($v) => $v ? \Carbon\CarbonImmutable::parse($v)->format('d/m/Y') : null;
        $specsTemplate = (int) old('_specs_template', 0);
        $input = 'w-full h-11 rounded-xl border border-gray-300 px-3 text-sm text-gray-900 focus:border-emerald-500 focus:ring-emerald-500';
        $area = 'w-full rounded-xl border border-gray-300 px-3 py-2 text-sm text-gray-900 focus:border-emerald-500 focus:ring-emerald-500';
        // [tên trường, nhãn, kiểu, thuộc tính thêm, chiếm cả hàng?]
        $specFields = [
            ['annual_fee', 'Phí thường niên (đ/năm, đã quy năm)', 'number', 'min=0 step=1000', false],
            ['annual_fee_cycle_months', 'Chu kỳ thu phí', 'cycle', '', false],
            ['annual_fee_supplementary', 'Phí thẻ phụ (đ/năm)', 'number', 'min=0 step=1000', false],
            ['annual_spend_for_annual_fee_waiver', 'Chi tiêu để miễn phí (đ/năm)', 'number', 'min=0 step=1000000', false],
            ['foreign_fee_percent', 'Phí giao dịch ngoại tệ (%)', 'number', 'min=0 max=100 step=0.01', false],
            ['lounge_visits_per_year', 'Lượt phòng chờ miễn phí cố định/năm', 'number', 'min=0 max=999 step=1', false],
            ['online_application', 'Mở thẻ online', 'tri', '', false],
            ['card_to_card_issuance', 'Mở thẻ sang ngang', 'tri', '', false],
            ['welcome_offer', 'Khuyến mãi mở thẻ', 'area', 'maxlength=500', true],
            ['welcome_offer_until', 'Khuyến mãi hết hạn ngày', 'date', '', false],
            ['availability_note', 'Tình trạng phát hành (để trống nếu vẫn mở mới bình thường)', 'area', 'maxlength=500', true],
            ['annual_fee_note', 'Ghi chú phí & quyền lợi (hiện cho user)', 'area', 'maxlength=500', true],
            ['info_source_url', 'Link nguồn chính thức', 'url', 'maxlength=500', false],
            ['info_checked_at', 'Ngày tra cứu', 'date', '', false],
        ];
    @endphp

    <div class="py-6 px-4 max-w-[1400px] mx-auto space-y-4 pb-40" data-testid="profile-notes">
        <p class="text-sm text-gray-600 max-w-3xl">
            Thông tin còn thiếu của từng mẫu thẻ hệ thống. Mục <b>Còn thiếu</b> do hệ thống tự kiểm tra (ô đang trống),
            mục <b>Ghi chú hồ sơ có nhắc</b> trích từ ghi chú của hồ sơ MCC / mô tả mẫu. Ô <b>Lưu ý</b> bạn tự ghi và sửa.
        </p>

        <div class="grid grid-cols-3 gap-3">
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-3 sm:p-4">
                <p class="text-xs sm:text-sm text-gray-500">Mẫu thẻ</p>
                <p class="text-xl sm:text-2xl font-bold text-gray-900 tracking-tight" data-testid="profile-notes-total">{{ $fmt($summary['templates']) }}</p>
            </div>
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-3 sm:p-4">
                <p class="text-xs sm:text-sm text-gray-500">Còn thiếu thông tin</p>
                <p class="text-xl sm:text-2xl font-bold text-amber-700 tracking-tight" data-testid="profile-notes-missing">{{ $fmt($summary['missing']) }}</p>
            </div>
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-3 sm:p-4">
                <p class="text-xs sm:text-sm text-gray-500">Có lưu ý</p>
                <p class="text-xl sm:text-2xl font-bold text-gray-900 tracking-tight">{{ $fmt($summary['todos']) }}</p>
            </div>
        </div>

        <form method="GET" action="{{ route('admin.credit-card.profile-notes.index') }}" class="flex flex-wrap items-center gap-2">
            <input type="text" name="q" value="{{ $search }}" placeholder="Tìm theo tên thẻ, ngân hàng..."
                   class="flex-1 min-w-[12rem] sm:max-w-xs h-11 px-3 rounded-xl border border-gray-300 bg-white text-sm">
            <label class="inline-flex items-center gap-2 h-11 px-3 rounded-xl border border-gray-300 bg-white text-sm text-gray-700 cursor-pointer">
                <input type="checkbox" name="all" value="1" @checked($showAll) onchange="this.form.submit()" class="rounded border-gray-300 text-emerald-600">
                Hiện cả thẻ đã đủ
            </label>
            <button type="submit" class="h-11 px-4 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-semibold rounded-xl">Tìm</button>
            @if ($search !== '')
                <a href="{{ route('admin.credit-card.profile-notes.index', array_filter(['all' => $showAll ? 1 : null])) }}" class="h-11 px-4 inline-flex items-center bg-gray-200 hover:bg-gray-300 text-gray-700 text-sm font-medium rounded-xl">Xoá lọc</a>
            @endif
        </form>

        @if (session('status'))
            <div class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800" role="status">{{ session('status') }}</div>
        @endif

        @if ($rows->isEmpty())
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-8 text-center text-sm text-gray-500">
                {{ $search !== '' ? 'Không có mẫu thẻ nào khớp "'.$search.'".' : 'Không có mẫu thẻ nào còn thiếu thông tin.' }}
            </div>
        @else
            <div class="grid grid-cols-1 lg:grid-cols-2 gap-3">
                @foreach ($rows as $row)
                    @php $template = $row['template']; @endphp
                    <section id="template-{{ $template->id }}" class="bg-white rounded-2xl shadow-sm border border-gray-100 p-4 flex flex-col gap-3 scroll-mt-24"
                             data-testid="profile-note" data-template-id="{{ $template->id }}">
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                @if ($template->applicableBank)
                                    <p class="text-xs text-gray-500">{{ $template->applicableBank->short_name }}</p>
                                @endif
                                <a href="{{ route('admin.credit-card-policies.show', $template) }}" class="font-semibold text-gray-900 hover:text-emerald-700">{{ $template->name }}</a>
                            </div>
                            @if (! $template->is_active)
                                <span class="shrink-0 rounded-full bg-gray-100 px-2.5 py-0.5 text-xs font-medium text-gray-700 whitespace-nowrap">Đang ẩn</span>
                            @endif
                        </div>

                        @php
                            $s = $row['specs'] ?? [];
                            $target = $targets[$template->id] ?? ['mode' => 'none', 'values' => [], 'common' => []];
                        @endphp

                        @if (! empty($s['availability_note']))
                            <p class="rounded-xl bg-amber-50 px-3 py-2 text-sm text-amber-900" data-testid="profile-note-availability">⚠️ {{ $s['availability_note'] }}</p>
                        @endif

                        {{-- Thông số hiện có (đúng như user thấy ở tab "Tìm thẻ theo quyền lợi"). --}}
                        <dl class="grid grid-cols-[auto,1fr] gap-x-3 gap-y-1 text-sm" data-testid="profile-note-specs">
                            <dt class="text-gray-500">Phí thường niên</dt>
                            <dd class="text-gray-900">
                                {{ $money($s['annual_fee'] ?? null) }}{{ ($s['annual_fee'] ?? 0) > 0 ? '/năm' : '' }}
                                @if (($s['annual_fee'] ?? 0) > 0 && ($s['annual_fee_cycle_months'] ?? 12) !== 12)
                                    <span class="text-gray-500">(thu {{ $money($s['annual_fee_per_cycle']) }} mỗi {{ $s['annual_fee_cycle_months'] === 1 ? 'tháng' : $s['annual_fee_cycle_months'].' tháng' }})</span>
                                @endif
                                @if (($s['annual_fee_source'] ?? null) === 'rcgv')
                                    <span class="text-amber-700">· số RCGV</span>
                                @endif
                                @if (! empty($s['waiver_spend']))
                                    <span class="text-gray-500">· miễn khi chi {{ $money($s['waiver_spend']) }}/năm</span>
                                @endif
                            </dd>
                            <dt class="text-gray-500">Phí ngoại tệ</dt>
                            <dd class="text-gray-900">{{ ($s['foreign_fee_percent'] ?? null) === null ? 'chưa rõ' : rtrim(rtrim(number_format($s['foreign_fee_percent'], 2, ',', ''), '0'), ',').'%' }}</dd>
                            <dt class="text-gray-500">Phòng chờ</dt>
                            <dd class="text-gray-900">{{ ($s['lounge_visits_per_year'] ?? null) === null ? 'chưa rõ' : $s['lounge_visits_per_year'].' lượt/năm' }}</dd>
                            <dt class="text-gray-500">Online · Sang ngang</dt>
                            <dd class="text-gray-900">{{ $yesNo($s['online_application'] ?? null) }} · {{ $yesNo($s['card_to_card_issuance'] ?? null) }}</dd>
                            <dt class="text-gray-500">Khuyến mãi</dt>
                            <dd class="text-gray-900">
                                {{ $s['welcome_offer'] ?? 'chưa có' }}
                                @if (! empty($s['welcome_offer_until']))
                                    <span @class(['text-gray-500' => $s['welcome_offer_active'], 'text-red-600' => ! $s['welcome_offer_active']])>(đến {{ $dateVi($s['welcome_offer_until']) }})</span>
                                @endif
                            </dd>
                            @if (! empty($s['info_source_url']) || ! empty($s['info_checked_at']))
                                <dt class="text-gray-500">Nguồn</dt>
                                <dd class="min-w-0 break-words">
                                    @if (! empty($s['info_source_url']))
                                        <a href="{{ $s['info_source_url'] }}" target="_blank" rel="noopener noreferrer" class="text-emerald-700 underline">{{ \Illuminate\Support\Str::limit(parse_url($s['info_source_url'], PHP_URL_HOST) ?: $s['info_source_url'], 40) }}</a>
                                    @endif
                                    @if (! empty($s['info_checked_at']))
                                        <span class="text-gray-500">· tra {{ $dateVi($s['info_checked_at']) }}</span>
                                    @endif
                                </dd>
                            @endif
                        </dl>

                        @if ($row['gaps'] !== [])
                            <div>
                                <p class="text-xs font-medium text-gray-500 mb-1.5">Còn thiếu</p>
                                <ul class="flex flex-wrap gap-1.5" data-testid="profile-note-gaps">
                                    @foreach ($row['gaps'] as $gap)
                                        <li class="rounded-full bg-amber-50 px-2.5 py-1 text-xs font-medium text-amber-800">{{ $gap }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif

                        @if ($row['hints'] !== [])
                            <details class="rounded-xl bg-gray-50 px-3 py-2 text-sm">
                                <summary class="cursor-pointer text-gray-700 font-medium min-h-[28px]">Ghi chú hồ sơ có nhắc ({{ count($row['hints']) }})</summary>
                                <ul class="mt-1.5 list-disc pl-5 space-y-1 text-gray-600" data-testid="profile-note-hints">
                                    @foreach ($row['hints'] as $hint)
                                        <li>{{ $hint }}</li>
                                    @endforeach
                                </ul>
                            </details>
                        @endif

                        @if ($canManage && $target['mode'] === 'none')
                            <p class="rounded-xl bg-gray-50 px-3 py-2 text-sm text-gray-600">Chưa có hồ sơ MCC nên chưa nhập được thông số thẻ — tạo hồ sơ ở Quản lý MCC trước.</p>
                        @elseif ($canManage)
                            @php $isOld = $specsTemplate === (int) $template->id; @endphp
                            <details class="rounded-xl border border-gray-200 px-3 py-2" @if ($isOld && $errors->any()) open @endif data-testid="profile-note-specs-form">
                                <summary class="cursor-pointer min-h-[36px] flex items-center text-sm font-semibold text-emerald-700">Cập nhật thông số thẻ</summary>
                                <form method="POST" action="{{ route('admin.credit-card.profile-notes.specs', $template) }}" class="mt-2 space-y-3">
                                    @csrf
                                    @method('PATCH')
                                    <input type="hidden" name="_specs_template" value="{{ $template->id }}">
                                    @foreach ($keep as $name => $value)
                                        <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                                    @endforeach

                                    @if ($target['mode'] === 'tier')
                                        <p class="text-xs text-gray-500">Hồ sơ MCC dùng chung nhiều hạng thẻ: các ô dưới đây là giá trị <b>riêng của hạng này</b>. Ô để trống sẽ dùng giá trị chung (ghi mờ trong ô).</p>
                                    @else
                                        <p class="text-xs text-gray-500">Ô để trống = chưa rõ (không tự hiểu là 0). Phí thu theo tháng/quý thì nhập số đã quy ra năm.</p>
                                    @endif

                                    @if ($isOld && $errors->any())
                                        <ul class="rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700 list-disc pl-6">
                                            @foreach ($errors->all() as $error)
                                                <li>{{ $error }}</li>
                                            @endforeach
                                        </ul>
                                    @endif

                                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                        @foreach ($specFields as [$field, $label, $type, $extra, $wide])
                                            @continue($field === 'annual_fee_supplementary' && $target['mode'] === 'tier')
                                            @php
                                                $value = $isOld ? (string) old($field, '') : ($target['values'][$field] ?? '');
                                                $common = $target['mode'] === 'tier' ? ($target['common'][$field] ?? '') : '';
                                                $id = 'spec-'.$template->id.'-'.$field;
                                            @endphp
                                            <div @class(['sm:col-span-2' => $wide])>
                                                <label for="{{ $id }}" class="block text-xs font-medium text-gray-500 mb-1">{{ $label }}</label>
                                                @if ($type === 'cycle')
                                                    <select id="{{ $id }}" name="{{ $field }}" class="{{ $input }}">
                                                        @if ($target['mode'] === 'tier')
                                                            <option value="" @selected($value === '')>Dùng chung ({{ $common !== '' ? $common : 12 }} tháng)</option>
                                                        @endif
                                                        @foreach ([12 => 'Mỗi năm', 6 => 'Mỗi 6 tháng', 3 => 'Mỗi 3 tháng (quý)', 1 => 'Mỗi tháng'] as $months => $text)
                                                            <option value="{{ $months }}" @selected($value === (string) $months || ($value === '' && $target['mode'] !== 'tier' && $months === 12))>{{ $text }}</option>
                                                        @endforeach
                                                    </select>
                                                @elseif ($type === 'tri')
                                                    <select id="{{ $id }}" name="{{ $field }}" class="{{ $input }}">
                                                        <option value="" @selected($value === '')>{{ $target['mode'] === 'tier' ? 'Dùng chung ('.($common === '' ? 'chưa rõ' : ($common === '1' ? 'có' : 'không')).')' : 'Chưa rõ' }}</option>
                                                        <option value="1" @selected($value === '1')>Có</option>
                                                        <option value="0" @selected($value === '0')>Không</option>
                                                    </select>
                                                @elseif ($type === 'area')
                                                    <textarea id="{{ $id }}" name="{{ $field }}" rows="2" {!! $extra !!} placeholder="{{ $common !== '' ? 'Chung: '.$common : '' }}" class="{{ $area }}">{{ $value }}</textarea>
                                                @else
                                                    <input id="{{ $id }}" type="{{ $type }}" name="{{ $field }}" value="{{ $value }}" {!! $extra !!}
                                                           @if ($type === 'number') inputmode="decimal" @endif
                                                           placeholder="{{ $common !== '' ? 'Chung: '.$common : ($field === 'annual_fee' && ($s['annual_fee_source'] ?? null) === 'rcgv' ? 'RCGV: '.(int) $s['annual_fee'] : '') }}"
                                                           class="{{ $input }}">
                                                @endif
                                            </div>
                                        @endforeach
                                    </div>
                                    <div class="flex justify-end">
                                        <button type="submit" class="h-11 px-4 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-semibold rounded-xl">Lưu thông số</button>
                                    </div>
                                </form>
                            </details>
                        @endif

                        @if ($canManage)
                            <form method="POST" action="{{ route('admin.credit-card.profile-notes.update', $template) }}" class="mt-auto space-y-2">
                                @csrf
                                @method('PATCH')
                                @foreach ($keep as $name => $value)
                                    <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                                @endforeach
                                <label class="block text-xs font-medium text-gray-500" for="todo-{{ $template->id }}">Lưu ý</label>
                                <textarea id="todo-{{ $template->id }}" name="profile_todo" rows="{{ max(3, min(10, substr_count((string) $row['todo'], "\n") + 2)) }}" maxlength="5000"
                                          placeholder="Ghi các thông tin cần tìm thêm, mỗi ý một dòng…"
                                          class="w-full rounded-xl border border-gray-300 px-3 py-2 text-sm text-gray-900 focus:border-emerald-500 focus:ring-emerald-500">{{ $row['todo'] }}</textarea>
                                <div class="flex justify-end">
                                    <button type="submit" class="h-11 px-4 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-semibold rounded-xl">Lưu lưu ý</button>
                                </div>
                            </form>
                        @elseif (trim((string) $row['todo']) !== '')
                            <div class="mt-auto">
                                <p class="text-xs font-medium text-gray-500 mb-1">Lưu ý</p>
                                <p class="whitespace-pre-line text-sm text-gray-700">{{ $row['todo'] }}</p>
                            </div>
                        @endif
                    </section>
                @endforeach
            </div>
        @endif
    </div>
</x-app-layout>
