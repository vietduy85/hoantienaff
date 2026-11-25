{{--
    Hồ sơ thẻ — chi tiết một mẫu thẻ (CardProfileAdminController@show, 22/11/2026).
    4 tab (link ?tab=): Tổng quan · Hoàn tiền (luật ↔ thể lệ) · MCC · Tài liệu.
    Lưu thông số / lưu ý dùng route cũ `profile-notes.*`; sửa dòng MCC dùng form `mcc.edit`.
--}}
@use('App\Models\CreditCard\PolicyMccProfileDocument', 'Doc')
@use('App\Services\CreditCard\CardProfileAuditService', 'Audit')
<x-app-layout>
    @php
        $tones = [
            'lech' => 'bg-[#FEF3F2] text-[#B42318]', 'xem' => 'bg-[#F4F3FF] text-[#5925DC]', 'cu' => 'bg-[#FFFAEB] text-[#B54708]', 'thieu' => 'bg-[#EFF8FF] text-[#175CD3]',
            'du' => 'bg-[#ECFDF3] text-[#067647]', 'none' => 'bg-[#F2F4F7] text-[#344054]',
        ];
        $resultTone = [
            Audit::MATCH => ['Khớp', 'bg-[#ECFDF3] text-[#067647]'],
            Audit::MISMATCH => ['Lệch', 'bg-[#FEF3F2] text-[#B42318]'],
            Audit::REVIEW => ['Cần xem', 'bg-[#F4F3FF] text-[#5925DC]'],
            Audit::UNCHECKED => ['Không đối chiếu', 'bg-[#F2F4F7] text-[#344054]'],
        ];
        $docTone = [Doc::STATUS_ACTIVE => 'bg-[#ECFDF3] text-[#067647]', Doc::STATUS_SUPERSEDED => 'bg-[#FFFAEB] text-[#B54708]', Doc::STATUS_REFERENCE => 'bg-[#F2F4F7] text-[#344054]'];
        $s = $gapRow['specs'] ?? [];
        $money = fn ($v) => $v === null ? 'chưa rõ' : ((float) $v == 0.0 ? 'Miễn phí' : number_format((float) $v, 0, ',', '.').' đ');
        $yesNo = fn ($v) => $v === null ? 'chưa rõ' : ($v ? 'Có' : 'Không');
        $dateVi = fn ($v) => $v ? \Carbon\CarbonImmutable::parse($v)->format('d/m/Y') : null;
        $blueprint = $audit['blueprint'];
        $mismatch = collect($audit['compare'])->where('result', Audit::MISMATCH)->count();
        $tabs = [
            'overview' => ['Tổng quan', null],
            'cashback' => ['Hoàn tiền', $mismatch ?: null],
            'mcc' => ['MCC', null],
            'docs' => ['Tài liệu', $audit['documents']->count() ?: null],
        ];
        $input = 'w-full h-11 rounded-xl border border-gray-300 px-3 text-sm text-gray-900 focus:border-emerald-600 focus:ring-emerald-600';
        $area = 'w-full rounded-xl border border-gray-300 px-3 py-2 text-sm text-gray-900 focus:border-emerald-600 focus:ring-emerald-600';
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
        $specsOpen = (int) old('_specs_template', 0) === (int) $template->id && $errors->any();
    @endphp

    <x-slot name="header">
        <div class="space-y-2">
            <p class="text-sm text-gray-500"><a href="{{ route('admin.credit-card.profiles.index') }}" class="text-gray-600 hover:text-emerald-700">Hồ sơ thẻ</a> / {{ $template->name }}</p>
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="min-w-0">
                    <p class="text-sm text-gray-500">{{ $template->applicableBank?->short_name ?? '—' }}</p>
                    <div class="flex flex-wrap items-center gap-2">
                        <h2 class="font-bold text-lg min-[900px]:text-[26px] text-gray-900 leading-tight tracking-tight">{{ $template->name }}</h2>
                        <span class="rounded-full px-2.5 py-0.5 text-xs font-semibold whitespace-nowrap {{ $tones[$row['status']] }}" data-testid="card-profile-status">{{ $row['label'] }}</span>
                        @if (! $template->is_active)
                            <span class="rounded-full bg-gray-100 px-2.5 py-0.5 text-xs text-gray-700 whitespace-nowrap">Đang ẩn</span>
                        @endif
                    </div>
                    <p class="mt-1 text-sm text-gray-600">
                        {{ $row['cards_total'] > 0 ? $row['cards_total'].' thẻ người dùng · '.$row['cards_match'].' khớp mẫu' : 'Chưa có thẻ người dùng' }}
                        @if ($profile) · hồ sơ cập nhật {{ $profile->updated_at?->format('d/m/Y') }} @endif
                    </p>
                </div>
                @if ($canManage)
                    <div class="flex flex-wrap gap-2">
                        @if ($profile)
                            <a href="{{ route('admin.credit-card.mcc.edit', $profile->id) }}" class="inline-flex items-center h-11 px-4 rounded-xl border border-gray-300 bg-white text-sm font-medium text-gray-700 hover:bg-gray-50 whitespace-nowrap">Sửa hồ sơ MCC</a>
                        @else
                            <a href="{{ route('admin.credit-card.mcc.create', ['template_id' => $template->id]) }}" class="inline-flex items-center h-11 px-4 rounded-xl border border-gray-300 bg-white text-sm font-medium text-gray-700 hover:bg-gray-50 whitespace-nowrap">Tạo hồ sơ MCC</a>
                        @endif
                        <a href="{{ route('admin.credit-card-policies.show', $template) }}" class="inline-flex items-center h-11 px-4 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-sm font-semibold text-white whitespace-nowrap">Sửa luật hoàn tiền</a>
                    </div>
                @endif
            </div>
        </div>
    </x-slot>

    <div class="py-6 px-4 max-w-[1200px] mx-auto space-y-4 pb-[170px] min-[900px]:pb-10" data-testid="card-profile">
        @if (session('status'))
            <div class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800" role="status">{{ session('status') }}</div>
        @endif

        <nav aria-label="Nội dung hồ sơ" class="flex gap-1 overflow-x-auto border-b border-gray-200 -mx-4 px-4 min-[900px]:mx-0 min-[900px]:px-0">
            @foreach ($tabs as $key => [$label, $badge])
                <a href="{{ route('admin.credit-card.profiles.show', ['template' => $template->id, 'tab' => $key]) }}"
                   @if ($tab === $key) aria-current="page" @endif
                   class="shrink-0 inline-flex items-center h-11 px-4 -mb-px border-b-2 text-sm whitespace-nowrap {{ $tab === $key ? 'border-emerald-700 text-emerald-800 font-semibold' : 'border-transparent text-gray-600 hover:text-gray-900' }}">
                    {{ $label }}
                    @if ($badge)
                        <span class="ml-2 rounded-full px-2 text-xs {{ $key === 'cashback' ? 'bg-[#FEF3F2] text-[#B42318]' : 'bg-gray-100 text-gray-700' }}">{{ $badge }}</span>
                    @endif
                </a>
            @endforeach
        </nav>

        {{-- ====================== Tổng quan ====================== --}}
        @if ($tab === 'overview')
            <div class="grid grid-cols-1 min-[900px]:grid-cols-2 gap-4">
                <section class="rounded-2xl border border-gray-200 bg-white p-5 space-y-3">
                    <h3 class="text-base font-semibold">Thông số thẻ</h3>
                    @if (! empty($s['availability_note']))
                        <p class="rounded-xl bg-[#FFFAEB] px-3 py-2 text-sm text-[#B54708]">{{ $s['availability_note'] }}</p>
                    @endif
                    <dl class="grid grid-cols-[150px,1fr] min-[900px]:grid-cols-[180px,1fr] gap-x-4 gap-y-2 text-sm" data-testid="card-profile-specs">
                        <dt class="text-gray-600">Phí thường niên</dt>
                        <dd>
                            <span class="whitespace-nowrap">{{ $money($s['annual_fee'] ?? null) }}{{ ($s['annual_fee'] ?? 0) > 0 ? '/năm' : '' }}</span>
                            @if (($s['annual_fee_source'] ?? null) === 'rcgv') <span class="text-[#B54708]">· số RCGV</span> @endif
                        </dd>
                        <dt class="text-gray-600">Phí thẻ phụ</dt>
                        <dd class="whitespace-nowrap">{{ $profile?->annual_fee_supplementary !== null ? $money($profile->annual_fee_supplementary).'/năm' : 'chưa rõ' }}</dd>
                        <dt class="text-gray-600">Miễn phí khi chi</dt>
                        <dd>{{ ! empty($s['waiver_spend']) ? $money($s['waiver_spend']).'/năm' : 'chưa rõ' }}</dd>
                        <dt class="text-gray-600">Phí ngoại tệ</dt>
                        <dd>{{ ($s['foreign_fee_percent'] ?? null) === null ? 'chưa rõ' : rtrim(rtrim(number_format($s['foreign_fee_percent'], 2, ',', ''), '0'), ',').'%' }}</dd>
                        <dt class="text-gray-600">Phòng chờ</dt>
                        <dd>{{ ($s['lounge_visits_per_year'] ?? null) === null ? 'chưa rõ' : (($s['lounge_visits_per_year'] ?? 0) > 0 ? $s['lounge_visits_per_year'].' lượt/năm' : 'Không có') }}</dd>
                        <dt class="text-gray-600">Mở online · sang ngang</dt>
                        <dd>{{ $yesNo($s['online_application'] ?? null) }} · {{ $yesNo($s['card_to_card_issuance'] ?? null) }}</dd>
                        <dt class="text-gray-600">Khuyến mãi mở thẻ</dt>
                        <dd class="leading-relaxed">
                            {{ $s['welcome_offer'] ?? 'chưa có' }}
                            @if (! empty($s['welcome_offer_until']))
                                <span class="whitespace-nowrap {{ ($s['welcome_offer_active'] ?? true) ? 'text-gray-500' : 'text-[#B42318]' }}">(đến {{ $dateVi($s['welcome_offer_until']) }})</span>
                            @endif
                        </dd>
                        <dt class="text-gray-600">Chu kỳ hoàn tiền</dt>
                        <dd>{{ $template->cashback_cycle === \App\Models\CreditCard\PolicyTemplate::CYCLE_CALENDAR_MONTH ? 'Tháng dương lịch' : 'Kỳ sao kê' }}</dd>
                        <dt class="text-gray-600">Nguồn</dt>
                        <dd class="min-w-0 break-words">
                            @if (! empty($s['info_source_url']))
                                <a href="{{ $s['info_source_url'] }}" target="_blank" rel="noopener noreferrer" class="text-emerald-700 underline">{{ \Illuminate\Support\Str::limit(parse_url($s['info_source_url'], PHP_URL_HOST) ?: $s['info_source_url'], 40) }}</a>
                            @else
                                <span class="text-gray-500">chưa có link</span>
                            @endif
                            @if (! empty($s['info_checked_at'])) <span class="text-gray-500 whitespace-nowrap">· tra {{ $dateVi($s['info_checked_at']) }}</span> @endif
                        </dd>
                    </dl>

                    @if ($canManage && $target['mode'] !== 'none')
                        <details class="rounded-xl border border-gray-200 px-3 py-2" @if ($specsOpen) open @endif data-testid="card-profile-specs-form">
                            <summary class="cursor-pointer min-h-[40px] flex items-center text-sm font-semibold text-emerald-700">Sửa thông số</summary>
                            <form method="POST" action="{{ route('admin.credit-card.profile-notes.specs', $template) }}" class="mt-2 space-y-3">
                                @csrf
                                @method('PATCH')
                                <input type="hidden" name="_specs_template" value="{{ $template->id }}">
                                <p class="text-xs text-gray-500">
                                    @if ($target['mode'] === 'tier')
                                        Hồ sơ MCC dùng chung nhiều hạng thẻ: các ô dưới đây là giá trị <b>riêng của hạng này</b>; ô trống dùng giá trị chung (ghi mờ).
                                    @else
                                        Ô để trống = chưa rõ (không tự hiểu là 0). Phí thu theo tháng/quý thì nhập số đã quy ra năm.
                                    @endif
                                </p>
                                @if ($specsOpen)
                                    <ul class="rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700 list-disc pl-6">
                                        @foreach ($errors->all() as $error) <li>{{ $error }}</li> @endforeach
                                    </ul>
                                @endif
                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                    @foreach ($specFields as [$field, $label, $type, $extra, $wide])
                                        @continue($field === 'annual_fee_supplementary' && $target['mode'] === 'tier')
                                        @php
                                            $value = $specsOpen ? (string) old($field, '') : ($target['values'][$field] ?? '');
                                            $common = $target['mode'] === 'tier' ? ($target['common'][$field] ?? '') : '';
                                            $id = 'spec-'.$field;
                                        @endphp
                                        <div @class(['sm:col-span-2' => $wide])>
                                            <label for="{{ $id }}" class="block text-xs font-medium text-gray-600 mb-1">{{ $label }}</label>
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
                                            @elseif ($type === 'date')
                                                {{-- Nhập dd/mm/yyyy (server đổi sang Y-m-d — App\Support\ViDateInput). --}}
                                                <input id="{{ $id }}" type="text" name="{{ $field }}" value="{{ \App\Support\ViDateInput::display($value) }}"
                                                       inputmode="numeric" maxlength="10" autocomplete="off" pattern="\d{1,2}/\d{1,2}/\d{4}" title="Nhập theo dạng dd/mm/yyyy"
                                                       placeholder="{{ $common !== '' ? 'Chung: '.\App\Support\ViDateInput::display($common) : 'dd/mm/yyyy' }}"
                                                       class="{{ $input }}">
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
                                    <button type="submit" class="h-11 px-4 bg-emerald-700 hover:bg-emerald-800 text-white text-sm font-semibold rounded-xl">Lưu thông số</button>
                                </div>
                            </form>
                        </details>
                    @elseif ($canManage)
                        <p class="rounded-xl bg-gray-50 px-3 py-2 text-sm text-gray-600">Chưa có hồ sơ MCC nên chưa nhập được thông số — bấm "Tạo hồ sơ MCC" trước.</p>
                    @endif
                </section>

                <div class="space-y-4">
                    <section class="rounded-2xl border border-gray-200 bg-white p-5 space-y-3">
                        <h3 class="text-base font-semibold">Cần xử lý</h3>
                        @if ($mismatch > 0)
                            <a href="{{ route('admin.credit-card.profiles.show', ['template' => $template->id, 'tab' => 'cashback']) }}" class="block rounded-xl bg-[#FEF3F2] px-3 py-2 text-sm text-[#B42318]">Luật lệch hồ sơ ở {{ $mismatch }} dòng — xem tab Hoàn tiền.</a>
                        @endif
                        @if ($audit['stale_source'])
                            <p class="rounded-xl bg-[#FFFAEB] px-3 py-2 text-sm text-[#B54708]">Tài liệu nguồn đã cũ — cập nhật ở tab Tài liệu.</p>
                        @endif
                        @if ($audit['documents']->isNotEmpty() && ! $audit['active_document'])
                            <p class="rounded-xl bg-[#FFFAEB] px-3 py-2 text-sm text-[#B54708]">Chưa đánh dấu tài liệu nào "Đang áp dụng".</p>
                        @endif
                        @if ($row['gaps'] !== [])
                            <p class="text-sm text-gray-600">Còn thiếu</p>
                            <ul class="flex flex-wrap gap-1.5" data-testid="card-profile-gaps">
                                @foreach ($row['gaps'] as $gap)
                                    <li class="rounded-full bg-[#EFF8FF] px-2.5 py-1 text-xs font-semibold text-[#175CD3]">{{ $gap }}</li>
                                @endforeach
                            </ul>
                        @elseif ($mismatch === 0 && ! $audit['stale_source'])
                            <p class="text-sm text-gray-600">Không có mục nào cần xử lý.</p>
                        @endif
                        @if (($gapRow['hints'] ?? []) !== [])
                            <details class="rounded-xl bg-gray-50 px-3 py-2 text-sm">
                                <summary class="cursor-pointer min-h-[28px] font-medium text-gray-700">Ghi chú hồ sơ có nhắc ({{ count($gapRow['hints']) }})</summary>
                                <ul class="mt-1.5 list-disc pl-5 space-y-1 text-gray-600">
                                    @foreach ($gapRow['hints'] as $hint) <li>{{ $hint }}</li> @endforeach
                                </ul>
                            </details>
                        @endif
                    </section>

                    @if ($canManage)
                        <form method="POST" action="{{ route('admin.credit-card.profile-notes.update', $template) }}" class="rounded-2xl border border-gray-200 bg-white p-5 space-y-2">
                            @csrf
                            @method('PATCH')
                            <label for="todo" class="block text-base font-semibold">Lưu ý của quản trị</label>
                            <textarea id="todo" name="profile_todo" rows="{{ max(3, min(10, substr_count((string) $template->profile_todo, "\n") + 2)) }}" maxlength="5000"
                                      placeholder="Ghi các thông tin cần tìm thêm, mỗi ý một dòng…" class="{{ $area }}">{{ $template->profile_todo }}</textarea>
                            <div class="flex justify-end">
                                <button type="submit" class="h-11 px-4 bg-emerald-700 hover:bg-emerald-800 text-white text-sm font-semibold rounded-xl">Lưu lưu ý</button>
                            </div>
                        </form>
                    @elseif (trim((string) $template->profile_todo) !== '')
                        <section class="rounded-2xl border border-gray-200 bg-white p-5">
                            <h3 class="text-base font-semibold mb-1">Lưu ý của quản trị</h3>
                            <p class="whitespace-pre-line text-sm text-gray-700">{{ $template->profile_todo }}</p>
                        </section>
                    @endif
                </div>

                @if ($profile?->note)
                    <details class="min-[900px]:col-span-2 rounded-2xl border border-gray-200 bg-white px-5 py-3">
                        <summary class="cursor-pointer min-h-[28px] font-semibold">Ghi chú hồ sơ</summary>
                        <p class="mt-2 whitespace-pre-line text-sm text-gray-600 leading-relaxed">{{ $profile->note }}</p>
                    </details>
                @endif
            </div>
        @endif

        {{-- ====================== Hoàn tiền ====================== --}}
        @if ($tab === 'cashback')
            <section class="rounded-2xl border border-gray-200 bg-white overflow-hidden" data-testid="card-profile-compare">
                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-gray-200 px-5 py-4">
                    <div>
                        <h3 class="text-base font-semibold">Luật đang áp so với hồ sơ</h3>
                        <p class="mt-1 text-sm text-gray-600">
                            {{ $row['version'] }}{{ $row['version_note'] !== '' ? ' · '.$row['version_note'] : '' }}
                            · căn cứ:
                            @if ($audit['source_document'])
                                {{ $audit['source_document']->original_name }}
                                @if ($audit['source_document']->effective_from) (hiệu lực {{ $dateVi($audit['source_document']->effective_from) }}) @endif
                            @else
                                <span class="text-[#B54708]">chưa gắn tài liệu</span> (gắn ở tab Tài liệu)
                            @endif
                        </p>
                    </div>
                    <span class="rounded-full px-2.5 py-0.5 text-xs font-semibold whitespace-nowrap {{ $mismatch ? 'bg-[#FEF3F2] text-[#B42318]' : 'bg-[#ECFDF3] text-[#067647]' }}">{{ $mismatch ? $mismatch.' dòng lệch' : 'Không có dòng lệch' }}</span>
                </div>

                @if ($audit['compare'] === [])
                    <p class="px-5 py-8 text-center text-sm text-gray-600">{{ $profile ? 'Hồ sơ chưa có dòng "được hoàn" nào.' : 'Chưa có hồ sơ MCC để đối chiếu.' }}</p>
                @else
                    <div class="hidden min-[900px]:block">
                        <table class="min-w-full text-sm">
                            <thead class="bg-gray-50 text-left text-gray-600">
                                <tr>
                                    <th class="px-5 py-3 font-semibold">Danh mục · MCC</th>
                                    <th class="px-5 py-3 font-semibold">Thể lệ (hồ sơ)</th>
                                    <th class="px-5 py-3 font-semibold">Luật đang áp</th>
                                    <th class="px-5 py-3 font-semibold">Kết quả</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                @foreach ($audit['compare'] as $c)
                                    <tr class="align-top" data-result="{{ $c['result'] }}">
                                        <td class="px-5 py-3"><span class="block font-semibold">{{ $c['category'] }}</span><span class="block text-xs text-gray-500">{{ $c['mcc'] }}</span></td>
                                        <td class="px-5 py-3 leading-relaxed">{{ $c['doc'] }}</td>
                                        <td class="px-5 py-3 leading-relaxed">{{ $c['rule'] }}</td>
                                        <td class="px-5 py-3 max-w-[260px]">
                                            <span class="rounded-full px-2.5 py-0.5 text-xs font-semibold whitespace-nowrap {{ $resultTone[$c['result']][1] }}">{{ $resultTone[$c['result']][0] }}</span>
                                            @if ($c['note'] !== '') <span class="mt-1.5 block text-xs text-gray-600 leading-snug">{{ $c['note'] }}</span> @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="min-[900px]:hidden divide-y divide-gray-100">
                        @foreach ($audit['compare'] as $c)
                            <div class="px-4 py-3 space-y-2">
                                <div class="flex items-start justify-between gap-3">
                                    <div class="min-w-0"><p class="font-semibold">{{ $c['category'] }}</p><p class="text-xs text-gray-500">{{ $c['mcc'] }}</p></div>
                                    <span class="shrink-0 rounded-full px-2.5 py-0.5 text-xs font-semibold whitespace-nowrap {{ $resultTone[$c['result']][1] }}">{{ $resultTone[$c['result']][0] }}</span>
                                </div>
                                <dl class="grid grid-cols-[64px,1fr] gap-x-3 gap-y-1 text-[13px]">
                                    <dt class="text-gray-600">Thể lệ</dt><dd>{{ $c['doc'] }}</dd>
                                    <dt class="text-gray-600">Luật</dt><dd>{{ $c['rule'] }}</dd>
                                </dl>
                                @if ($c['note'] !== '') <p class="text-xs text-gray-600">{{ $c['note'] }}</p> @endif
                            </div>
                        @endforeach
                    </div>
                @endif
                <p class="border-t border-gray-200 px-5 py-3 text-xs text-gray-600">Mức có điều kiện ngoài khả năng mô phỏng (theo kênh, merchant, ưu đãi có thời hạn…) ghi ở "Lưu ý của quản trị".</p>
            </section>
        @endif

        {{-- ====================== MCC ====================== --}}
        @if ($tab === 'mcc')
            @if (! $profile)
                <p class="rounded-2xl border border-gray-200 bg-white p-8 text-center text-sm text-gray-600">Chưa có hồ sơ MCC.</p>
            @else
                <p class="text-sm text-gray-600">Hồ sơ: <span class="font-medium text-gray-900">{{ $profile->name }}</span></p>
                <div class="grid grid-cols-1 min-[900px]:grid-cols-2 gap-4">
                    @foreach ([['MCC được hoàn', $profile->includedRows, 'border-[#ABEFC6] bg-[#ECFDF3] text-[#067647]'], ['Loại trừ', $profile->excludedRows, 'border-rose-200 bg-rose-50 text-rose-700']] as [$title, $rowsOfType, $chip])
                        <section class="rounded-2xl border border-gray-200 bg-white p-5 space-y-3">
                            <h3 class="text-base font-semibold">{{ $title }} <span class="font-normal text-gray-500">· {{ $rowsOfType->count() }} dòng</span></h3>
                            @forelse ($rowsOfType as $mrow)
                                <div class="border-t border-gray-100 pt-3 space-y-1.5">
                                    <p class="font-medium">{{ $mrow->category_name ?: '—' }}</p>
                                    @if ($mrow->description) <p class="text-xs text-gray-600">{{ $mrow->description }}</p> @endif
                                    <div class="flex flex-wrap gap-1.5">
                                        @forelse ($mrow->codes as $code)
                                            <span class="rounded-md border px-2 py-0.5 font-mono text-xs {{ $chip }}" title="{{ $code->mccCode?->description_vi }}">{{ $code->mcc }}</span>
                                        @empty
                                            <span class="text-xs text-gray-500">Không theo mã MCC.</span>
                                        @endforelse
                                    </div>
                                    @if ($mrow->note) <p class="text-xs text-gray-500">{{ $mrow->note }}</p> @endif
                                </div>
                            @empty
                                <p class="text-sm text-gray-500">Không có dòng nào.</p>
                            @endforelse
                        </section>
                    @endforeach
                </div>
            @endif
        @endif

        {{-- ====================== Tài liệu ====================== --}}
        @if ($tab === 'docs')
            @if ($errors->any())
                <ul class="rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700 list-disc pl-6">
                    @foreach ($errors->all() as $error) <li>{{ $error }}</li> @endforeach
                </ul>
            @endif

            <section class="rounded-2xl border border-gray-200 bg-white overflow-hidden" data-testid="card-profile-documents">
                @if ($audit['documents']->isEmpty())
                    <p class="px-5 py-8 text-center text-sm text-gray-600">Chưa có tài liệu nào.</p>
                @else
                    <div class="hidden min-[900px]:grid grid-cols-[minmax(0,2.2fr)_minmax(0,1fr)_minmax(0,1fr)_minmax(0,1.2fr)_minmax(0,1fr)_minmax(0,1fr)] gap-3 bg-gray-50 px-5 py-3 text-sm font-semibold text-gray-600">
                        <span>Tài liệu</span><span>Loại</span><span>Ngày ban hành</span><span>Hiệu lực</span><span>Trạng thái</span><span>Căn cứ cho</span>
                    </div>
                    @foreach ($audit['documents'] as $doc)
                        @php $basis = $blueprints->firstWhere('source_document_id', $doc->id); @endphp
                        <div class="border-t border-gray-100 px-5 py-3 text-sm" data-testid="card-profile-document">
                            <div class="grid grid-cols-1 min-[900px]:grid-cols-[minmax(0,2.2fr)_minmax(0,1fr)_minmax(0,1fr)_minmax(0,1.2fr)_minmax(0,1fr)_minmax(0,1fr)] gap-x-3 gap-y-1 items-start">
                                <div class="min-w-0">
                                    <a href="{{ route('admin.credit-card.mcc.documents.download', [$doc->policy_mcc_profile_id, $doc->id]) }}" class="font-semibold text-gray-900 hover:text-emerald-700 break-words">{{ $doc->original_name }}</a>
                                    <span class="block text-xs text-gray-500">{{ $doc->humanSize() }} · tải lên {{ $doc->created_at?->format('d/m/Y') }}@if ($doc->source_url) · <a href="{{ $doc->source_url }}" target="_blank" rel="noopener noreferrer" class="text-emerald-700 underline">link gốc</a>@endif</span>
                                </div>
                                <span><span class="min-[900px]:hidden text-gray-500">Loại: </span>{{ $doc->typeLabel() }}</span>
                                <span class="whitespace-nowrap"><span class="min-[900px]:hidden text-gray-500">Ban hành: </span>{{ $dateVi($doc->issued_at) ?? '—' }}</span>
                                <span class="whitespace-nowrap"><span class="min-[900px]:hidden text-gray-500">Hiệu lực: </span>{{ $doc->effective_from ? 'từ '.$dateVi($doc->effective_from) : '—' }}{{ $doc->effective_to ? ' đến '.$dateVi($doc->effective_to) : '' }}</span>
                                <span><span class="rounded-full px-2.5 py-0.5 text-xs font-semibold whitespace-nowrap {{ $docTone[$doc->doc_status] ?? 'bg-gray-100 text-gray-700' }}">{{ $doc->statusLabel() }}</span></span>
                                <span class="whitespace-nowrap"><span class="min-[900px]:hidden text-gray-500">Căn cứ: </span>{{ $basis ? 'Luật phiên bản '.$basis->version_no : '—' }}</span>
                            </div>

                            @if ($canManage)
                                <details class="mt-2" @if ((int) old('_document') === (int) $doc->id) open @endif>
                                    <summary class="cursor-pointer inline-flex items-center min-h-[40px] text-sm font-semibold text-emerald-700">Sửa / xoá</summary>
                                    <form method="POST" action="{{ route('admin.credit-card.profiles.documents.update', [$template->id, $doc->id]) }}" enctype="multipart/form-data" class="mt-2 grid grid-cols-1 sm:grid-cols-2 min-[900px]:grid-cols-4 gap-3">
                                        @csrf
                                        @method('PATCH')
                                        <input type="hidden" name="_document" value="{{ $doc->id }}">
                                        <div class="sm:col-span-2">
                                            <label for="d{{ $doc->id }}-name" class="block text-xs font-medium text-gray-600 mb-1">Tên tài liệu</label>
                                            <input id="d{{ $doc->id }}-name" type="text" name="original_name" required maxlength="255"
                                                   value="{{ (int) old('_document') === (int) $doc->id ? old('original_name', $doc->original_name) : $doc->original_name }}" class="{{ $input }}">
                                        </div>
                                        <div class="sm:col-span-2">
                                            <label for="d{{ $doc->id }}-file" class="block text-xs font-medium text-gray-600 mb-1">Thay file (để trống nếu giữ file hiện tại)</label>
                                            <input id="d{{ $doc->id }}-file" type="file" name="document" accept=".pdf,.xlsx,.xls,.png,.jpg,.jpeg,.webp"
                                                   class="block w-full text-sm file:mr-3 file:h-11 file:rounded-xl file:border-0 file:bg-gray-100 file:px-4 file:text-sm file:font-medium">
                                        </div>
                                        @include('admin.card-profiles.partials.document-meta', ['doc' => $doc, 'prefix' => 'd'.$doc->id])
                                        <div>
                                            <label for="d{{ $doc->id }}-basis" class="block text-xs font-medium text-gray-600 mb-1">Căn cứ cho phiên bản luật</label>
                                            <select id="d{{ $doc->id }}-basis" name="basis_for" class="{{ $input }}">
                                                <option value="">— Không gắn —</option>
                                                @foreach ($blueprints as $bp)
                                                    <option value="{{ $bp->id }}" @selected($basis?->id === $bp->id)>Phiên bản {{ $bp->version_no }} (từ {{ $dateVi($bp->effective_from) }})</option>
                                                @endforeach
                                            </select>
                                        </div>
                                        <div class="sm:col-span-2 min-[900px]:col-span-4 flex flex-wrap items-center justify-between gap-3">
                                            <label class="inline-flex items-center gap-2 min-h-[44px] text-sm text-gray-700">
                                                <input type="checkbox" name="replace_active" value="1" class="rounded border-gray-300 text-emerald-700"> Thay thế các tài liệu cùng loại đang áp dụng
                                            </label>
                                            <div class="flex items-center gap-2">
                                                <button type="submit" form="del-doc-{{ $doc->id }}" class="h-11 px-4 border border-red-200 text-[#B42318] hover:bg-red-50 text-sm font-semibold rounded-xl">Xoá tài liệu</button>
                                                <button type="submit" class="h-11 px-4 bg-emerald-700 hover:bg-emerald-800 text-white text-sm font-semibold rounded-xl">Lưu thay đổi</button>
                                            </div>
                                        </div>
                                    </form>
                                    <form id="del-doc-{{ $doc->id }}" method="POST" action="{{ route('admin.credit-card.profiles.documents.destroy', [$template->id, $doc->id]) }}"
                                          onsubmit="return confirm(@js('Xoá hẳn tài liệu "'.$doc->original_name.'"? File sẽ bị xoá khỏi máy chủ'.($basis ? ' và luật phiên bản '.$basis->version_no.' sẽ không còn ghi căn cứ' : '').'.'))">
                                        @csrf
                                        @method('DELETE')
                                    </form>
                                </details>
                            @endif
                        </div>
                    @endforeach
                @endif
            </section>

            @if ($canManage && $profile)
                <form method="POST" action="{{ route('admin.credit-card.profiles.documents.store', $template->id) }}" enctype="multipart/form-data"
                      class="rounded-2xl border border-gray-200 bg-white p-5 space-y-3" data-testid="card-profile-upload">
                    @csrf
                    <h3 class="text-base font-semibold">Thêm tài liệu</h3>
                    <div class="grid grid-cols-1 sm:grid-cols-2 min-[900px]:grid-cols-4 gap-3">
                        <div class="sm:col-span-2">
                            <label for="new-document" class="block text-xs font-medium text-gray-600 mb-1">File PDF, Excel hoặc ảnh chụp trang web (tối đa 10 MB)</label>
                            <input id="new-document" type="file" name="document" required accept=".pdf,.xlsx,.xls,.png,.jpg,.jpeg,.webp"
                                   class="block w-full text-sm file:mr-3 file:h-11 file:rounded-xl file:border-0 file:bg-gray-100 file:px-4 file:text-sm file:font-medium">
                        </div>
                        @include('admin.card-profiles.partials.document-meta', ['doc' => null, 'prefix' => 'new'])
                    </div>
                    <div class="flex flex-wrap gap-x-6 gap-y-2">
                        <label class="inline-flex items-center gap-2 min-h-[44px] text-sm text-gray-700">
                            <input type="checkbox" name="replace_active" value="1" @checked(old('replace_active', true)) class="rounded border-gray-300 text-emerald-700"> Thay thế các tài liệu cùng loại đang áp dụng (chuyển sang "Đã thay thế") — bỏ tick nếu thẻ dùng nhiều tài liệu cùng lúc
                        </label>
                        @if ($blueprint)
                            <label class="inline-flex items-center gap-2 min-h-[44px] text-sm text-gray-700">
                                <input type="checkbox" name="link_current" value="1" @checked(old('link_current')) class="rounded border-gray-300 text-emerald-700"> Gắn làm căn cứ cho luật phiên bản {{ $blueprint->version_no }}
                            </label>
                        @endif
                    </div>
                    <div class="flex justify-end">
                        <button type="submit" class="h-11 px-4 bg-emerald-700 hover:bg-emerald-800 text-white text-sm font-semibold rounded-xl">Tải lên</button>
                    </div>
                </form>
            @elseif ($canManage)
                <p class="rounded-xl bg-gray-50 px-3 py-2 text-sm text-gray-600">Tạo hồ sơ MCC trước để đính kèm tài liệu.</p>
            @endif
        @endif
    </div>
</x-app-layout>
