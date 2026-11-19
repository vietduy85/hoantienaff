{{--
    /thetindung/tra-cuu — "Tra cứu".

    Hai chế độ (tab):
      1. Tra cứu thẻ   — chọn chính sách hoàn tiền đang có trong hệ thống rồi xem
         tóm tắt + danh sách MCC đã mapping với chính sách đó.
      2. Tra cứu MCC   — nhập mã 4 ký tự để xem mô tả và các chính sách liên quan.
      3. Tra cứu danh mục — chọn một danh mục (gom từ HỒ SƠ MCC) rồi xem các thẻ
         hoàn tiền cho danh mục đó (CHỈ dòng included).

    CHỈ ĐỌC: mọi dữ liệu đến từ `CardPolicyLookupService`; trang không tạo kỳ sao
    kê, không ghi snapshot, không đụng engine cashback của "Lựa chọn thẻ".

    Danh sách chính sách render SẴN (server) để mở form nhanh trên mạng yếu —
    đúng ưu tiên mobile; chi tiết tải qua JSON cùng origin.
--}}
<x-credit-card.layout
    title="Tra cứu"
    subtitle="Tra cứu chính sách hoàn tiền và mã MCC (Merchant Category Code)"
    active="lookup">

    @php
        // Gợi ý nhanh dưới thanh chế độ (bản thiết kế): lấy từ chính dữ liệu tra cứu.
        $ccHintCategories = collect($categoryOptions)->take(5)->values();
        $ccHintPolicies = collect($policyTemplates)->take(4)->values();
        $ccHintMcc = [['5812', 'Nhà hàng'], ['5411', 'Siêu thị'], ['8062', 'Bệnh viện'], ['5912', 'Nhà thuốc'], ['8220', 'Đại học']];

        // Chỉ để TRANG TRÍ ô gợi ý danh mục trên mobile: chọn icon theo từ khoá trong tên danh mục
        // (không khớp thì dùng icon thẻ). Không ảnh hưởng dữ liệu tra cứu.
        $ccTileIcons = [
            'fork' => 'M7 3v8 M4 3v5a3 3 0 0 0 3 3 M10 3v5a3 3 0 0 1-3 3 M7 11v10 M17 3c-2 2-3 5-3 8h3v10',
            'cart' => 'M3 4h2l2.4 11h10.2l2-8H6.2 M9 20h.01 M17 20h.01',
            'heart' => 'M12 20s-7-4.4-7-10a4 4 0 0 1 7-2.6A4 4 0 0 1 19 10c0 5.6-7 10-7 10z M12 9v5 M9.5 11.5h5',
            'lotus' => 'M12 20c-3 0-6-2-6-6 2 0 4 .8 6 3 2-2.2 4-3 6-3 0 4-3 6-6 6z M12 17c-2-2-2-6 0-10 2 4 2 8 0 10z',
            'cap' => 'M2 9l10-5 10 5-10 5z M6 11.5V16c0 1.5 3 3 6 3s6-1.5 6-3v-4.5 M22 9v6',
            'card' => 'M3 5h18a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2z M1 10h22',
        ];
        $ccTileIconFor = function (string $label) use ($ccTileIcons): string {
            $l = mb_strtolower($label);
            return match (true) {
                str_contains($l, 'ăn') || str_contains($l, 'nhà hàng') || str_contains($l, 'cafe') => 'fork',
                str_contains($l, 'siêu thị') || str_contains($l, 'mua sắm') || str_contains($l, 'online') => 'cart',
                str_contains($l, 'y tế') || str_contains($l, 'sức khỏe') || str_contains($l, 'bệnh') => 'heart',
                str_contains($l, 'sắc đẹp') || str_contains($l, 'chăm sóc') || str_contains($l, 'làm đẹp') => 'lotus',
                str_contains($l, 'giáo dục') || str_contains($l, 'học') => 'cap',
                default => 'card',
            };
        };
        $ccSvg = fn (string $path, int $size = 22) => '<svg width="'.$size.'" height="'.$size.'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="'.$path.'"/></svg>';
    @endphp

    <div x-data="cardLookup(@js(['policyEndpoint' => route('credit-cards.lookup.policy'), 'mccEndpoint' => route('credit-cards.lookup.mcc'), 'merchantEndpoint' => route('credit-cards.lookup.merchant'), 'categoryEndpoint' => route('credit-cards.lookup.category')]))"
         class="space-y-4 sm:space-y-5 lk-page">

        <div class="page-head">
            <div>
                <h1>Tra cứu ưu đãi &amp; MCC</h1>
                <p>Tra theo danh mục, mã MCC hoặc thẻ để biết thẻ nào đang được hoàn tiền và còn bao nhiêu quota</p>
            </div>
        </div>

        {{-- Banner đầu trang: CHỈ hiện trên mobile (< 900px), trang trí. --}}
        <section class="lk-hero" aria-hidden="true">
            <div class="lk-hero-t">
                <h2>Tra cứu thẻ tín dụng</h2>
                <p>Tìm tỷ lệ hoàn tiền, điều kiện, phí và ưu đãi theo nhu cầu chi tiêu</p>
            </div>
            <svg class="lk-hero-art" width="150" height="112" viewBox="0 0 150 112" fill="none">
                <rect x="40" y="10" width="92" height="60" rx="9" fill="#166534" transform="rotate(-8 86 40)"/>
                <rect x="30" y="26" width="92" height="60" rx="9" fill="#16A34A" transform="rotate(5 76 56)"/>
                <rect x="40" y="42" width="22" height="16" rx="3.5" fill="#FDE68A" transform="rotate(5 51 50)"/>
                <path d="M70 44q5 4 0 10 M76 41q8 7 0 16" stroke="#fff" stroke-opacity=".85" stroke-width="2" stroke-linecap="round" transform="rotate(5 73 50)"/>
                <g transform="rotate(-14 22 66)"><rect x="4" y="52" width="38" height="26" rx="6" fill="#F59E0B"/><text x="23" y="71" text-anchor="middle" font-family="Arial,sans-serif" font-size="16" font-weight="800" fill="#fff">%</text></g>
                <circle cx="112" cy="76" r="20" fill="#fff" fill-opacity=".6" stroke="#475569" stroke-width="5"/>
                <path d="M127 91l16 16" stroke="#1F2937" stroke-width="8" stroke-linecap="round"/>
            </svg>
        </section>

        {{-- ===== Chuyển chế độ + gợi ý nhanh ===== --}}
        <section class="panel lk-search" aria-label="Tìm kiếm">
            <div class="seg lk-modes" role="tablist" aria-label="Chế độ tra cứu">
                <button type="button"
                        role="tab"
                        data-testid="cc-lookup-tab-category"
                        @click="tab = 'category'"
                        :aria-selected="tab === 'category' ? 'true' : 'false'"
                        class="flex-1 inline-flex items-center justify-center gap-1.5 px-3 h-11 rounded-xl text-sm font-semibold transition-colors">
                    <span aria-hidden="true" class="lk-emoji">🗂️</span>
                    <span class="lk-tab-ic">{!! $ccSvg('M3 3h7v7H3z M14 3h7v7h-7z M14 14h7v7h-7z M3 14h7v7H3z', 28) !!}</span>
                    <span class="lk-full">Tra cứu danh mục</span><span class="lk-short">Theo danh mục</span>
                </button>
                <button type="button"
                        role="tab"
                        data-testid="cc-lookup-tab-mcc"
                        @click="tab = 'mcc'"
                        :aria-selected="tab === 'mcc' ? 'true' : 'false'"
                        class="flex-1 inline-flex items-center justify-center gap-1.5 px-3 h-11 rounded-xl text-sm font-semibold transition-colors">
                    <span aria-hidden="true" class="lk-emoji">🔢</span>
                    <span class="lk-tab-ic">{!! $ccSvg('M5 3h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2z M7.5 15v-6l-1.5 1 M11 15h3a1.5 1.5 0 0 0 0-3 1.5 1.5 0 0 0 0-3h-3 M17 9h1.5v6', 28) !!}</span>
                    <span class="lk-full">Tra cứu MCC</span><span class="lk-short">Tra cứu MCC</span>
                </button>
                <button type="button"
                        role="tab"
                        data-testid="cc-lookup-tab-policy"
                        @click="tab = 'policy'"
                        :aria-selected="tab === 'policy' ? 'true' : 'false'"
                        class="flex-1 inline-flex items-center justify-center gap-1.5 px-3 h-11 rounded-xl text-sm font-semibold transition-colors">
                    <span aria-hidden="true" class="lk-emoji">💳</span>
                    <span class="lk-tab-ic">{!! $ccSvg($ccTileIcons['card'], 28) !!}</span>
                    <span class="lk-full">Tra cứu thẻ</span><span class="lk-short">Tra cứu thẻ</span>
                </button>
            </div>

            <div class="lk-hints" data-testid="cc-lookup-hints" :class="{ 'lk-hide-m': tab === 'policy' }">
                <span class="lk-hint-head"><span class="lk-hint-d">Gợi ý:</span><span class="lk-hint-m"><span aria-hidden="true">🔥</span> Nhu cầu chi tiêu phổ biến</span></span>
                <template x-if="tab === 'category'">
                    <span style="display:contents">
                        @foreach ($ccHintCategories as $hint)
                            <button type="button" class="chipbtn lk-tile" data-tone="{{ $loop->index % 5 }}" :aria-pressed="String(categoryKey) === @js((string) $hint['id']) ? 'true' : 'false'"
                                    @click="categoryKey = @js((string) $hint['id']); runCategory()"><span class="lk-tile-ic">{!! $ccSvg($ccTileIcons[$ccTileIconFor((string) $hint['label'])], 30) !!}</span><span class="lk-tile-t">{{ $hint['label'] }}</span></button>
                        @endforeach
                    </span>
                </template>
                <template x-if="tab === 'mcc'">
                    <span style="display:contents">
                        @foreach ($ccHintMcc as [$code, $label])
                            <button type="button" class="chipbtn" :aria-pressed="mccCode === '{{ $code }}' ? 'true' : 'false'"
                                    @click="mccCode = '{{ $code }}'; runMcc()">{{ $code }}<span class="lk-mcc-label">&nbsp;· {{ $label }}</span></button>
                        @endforeach
                    </span>
                </template>
                <template x-if="tab === 'policy'">
                    <span style="display:contents">
                        @foreach ($ccHintPolicies as $hint)
                            <button type="button" class="chipbtn" :aria-pressed="String(policyId) === '{{ $hint['id'] }}' ? 'true' : 'false'"
                                    @click="policyId = '{{ $hint['id'] }}'">{{ $hint['label'] }}</button>
                        @endforeach
                    </span>
                </template>
            </div>
        </section>

        {{-- ================================================================= --}}
        {{-- TAB 1 — TRA CỨU THẺ =====}}
        {{-- ================================================================= --}}
        <section x-show="tab === 'policy'" class="space-y-4 sm:space-y-5">
            <form class="bg-white rounded-2xl shadow-sm border border-gray-100 p-5 space-y-4"
                  @submit.prevent="runPolicy()">
                <div>
                    <h3 class="font-semibold text-gray-800 text-sm lk-form-h"><span class="lk-h-ic">{!! $ccSvg($ccTileIcons['card'], 26) !!}</span><span class="lk-full">Chọn thẻ</span><span class="lk-short">Tìm theo thẻ</span></h3>
                </div>

                <div class="space-y-1.5">
                    <x-credit-card.searchable-select
                        id="cc-lookup-policy"
                        testid="cc-lookup-policy-select"
                        x-model="policyId"
                        :options="$policyTemplates"
                        placeholder="— Chọn thẻ —"
                        search-placeholder="Tìm theo tên thẻ…"
                        empty-text="Không tìm thấy thẻ nào khớp." />
                    <p class="text-xs text-gray-500" x-show="{{ count($policyTemplates) === 0 ? 'true' : 'false' }}" x-cloak>
                        Chưa có thẻ nào trong hệ thống.
                    </p>
                    <p class="text-xs text-red-600" x-show="policyError" x-cloak x-text="policyError"></p>
                </div>

                {{-- Chọn thẻ là tra luôn (xem `init()` → `$watch('policyId')`), không cần nút "Xem thẻ". --}}
                <div class="flex items-center gap-3" data-testid="cc-lookup-policy-status">
                    <p class="text-xs text-emerald-700 font-medium" x-show="policyLoading" x-cloak>Đang tải thông tin thẻ…</p>
                    <p class="text-xs text-gray-500 lk-note" x-show="! policyLoading">Chọn thẻ là xem ngay — chỉ tra cứu, không thay đổi dữ liệu.</p>
                </div>
            </form>

            <p class="text-sm text-red-600" x-show="policyFetchError" x-cloak x-text="policyFetchError"></p>

            {{-- Kết quả tóm tắt chính sách --}}
            <template x-if="policyResult">
                <div data-testid="cc-lookup-policy-result" class="space-y-4 sm:space-y-5">
                    <section class="bg-white rounded-2xl shadow-sm border border-gray-100 p-5 space-y-3">
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <h3 class="font-bold text-gray-800 text-base" x-text="policyResult.policy.name"></h3>
                                <p class="text-xs text-gray-500 mt-0.5" x-show="policyResult.policy.description" x-text="policyResult.policy.description"></p>
                            </div>
                            <span class="shrink-0 rounded-full px-2.5 py-0.5 text-[11px] font-semibold"
                                  :class="policyResult.policy.scope === 'system' ? 'bg-gray-100 text-gray-600' : 'bg-blue-50 text-blue-700'"
                                  x-text="policyResult.policy.scope === 'system' ? 'Hệ thống' : 'Của tôi'"></span>
                        </div>

                        <template x-if="! policyResult.policy.has_blueprint">
                            <p class="text-sm text-amber-700 rounded-xl bg-amber-50 border border-amber-200 p-3">
                                Chính sách này chưa có cấu hình bậc hoàn tiền trong hệ thống.
                            </p>
                        </template>

                        <template x-if="policyResult.policy.has_blueprint">
                            <div class="space-y-3">
                                <dl class="grid grid-cols-2 gap-3">
                                    <div class="rounded-xl bg-gray-50 p-3">
                                        <dt class="text-[11px] font-semibold uppercase tracking-wide text-gray-400">Chi tiêu tối thiểu</dt>
                                        <dd class="text-sm font-semibold text-gray-800 mt-0.5" x-text="ccMoneyVnd(policyResult.policy.min_total_spend)"></dd>
                                    </div>
                                    <div class="rounded-xl bg-gray-50 p-3">
                                        <dt class="text-[11px] font-semibold uppercase tracking-wide text-gray-400">Trần hoàn tiền mỗi kỳ</dt>
                                        <dd class="text-sm font-semibold text-gray-800 mt-0.5"
                                            x-text="policyResult.policy.max_cashback_total_per_period ? ccMoneyVnd(policyResult.policy.max_cashback_total_per_period) : 'Không giới hạn'"></dd>
                                    </div>
                                </dl>
                                <p class="text-xs text-gray-500" x-show="policyResult.policy.note" x-text="policyResult.policy.note"></p>

                                <div class="space-y-3">
                                    <template x-for="(tier, ti) in policyResult.policy.tiers" :key="ti">
                                        <div class="rounded-xl border border-gray-100 overflow-hidden">
                                            <div class="bg-gray-50 px-4 py-2.5 flex items-center justify-between gap-2">
                                                <span class="text-sm font-semibold text-gray-800" x-text="tier.name"></span>
                                                <span class="text-xs text-gray-500" x-text="ccTierRange(tier.min_total_spend, tier.max_total_spend)"></span>
                                            </div>
                                            <ul class="divide-y divide-gray-50">
                                                <template x-for="(rule, ri) in tier.rules" :key="ri">
                                                    <li class="px-4 py-2.5 flex items-start justify-between gap-3">
                                                        <div class="min-w-0">
                                                            <p class="text-sm text-gray-800" x-text="rule.name"></p>
                                                            <p class="text-[11px] text-gray-500 mt-0.5" x-show="rule.category_note || rule.note" x-text="rule.note"></p>
                                                        </div>
                                                        <div class="text-right shrink-0">
                                                            <p class="text-sm font-semibold text-emerald-700" x-text="ccNumber(rule.cashback_percent) + '%'"></p>
                                                            <p class="text-[11px] text-gray-400"
                                                               x-show="rule.max_cashback_per_transaction || rule.max_cashback_per_category_per_period"
                                                               x-text="ccRuleCaps(rule)"></p>
                                                        </div>
                                                    </li>
                                                </template>
                                            </ul>
                                        </div>
                                    </template>
                                </div>
                            </div>
                        </template>
                    </section>

                    {{-- Hồ sơ MCC admin nhập (module "Quản lý MCC").
                         Cỡ chữ trong khu vực này dùng class lõi Tailwind đã có trong build:
                         tiêu đề section `text-lg` (18px), tên hồ sơ `text-base` (16px),
                         tiêu đề nhóm & nội dung `text-sm` (14px). KHÔNG dùng giá trị
                         arbitrary (text-[17px]...) vì chưa có trong CSS đã build. --}}
                    <section class="bg-white rounded-2xl shadow-sm border border-gray-100 p-5 space-y-3">
                        <h4 class="font-semibold text-gray-800 text-lg leading-snug">
                            Hồ sơ MCC chính sách
                            <span class="ml-1 font-medium text-gray-400" x-text="'(' + ((policyResult.mcc_profiles || []).length) + ')'"></span>
                        </h4>

                        <p class="text-sm text-gray-500 leading-relaxed" x-show="!((policyResult.mcc_profiles || []).length)" x-cloak>
                            Chưa có dữ liệu MCC cho chính sách này.
                        </p>

                        <p class="text-sm text-gray-400 leading-relaxed"
                           x-show="(policyResult.mcc_profiles || []).length && ccTotalDocuments(policyResult.mcc_profiles || []) === 0"
                           x-cloak>
                            Chưa có tài liệu tham khảo.
                        </p>

                        <ul class="space-y-3">
                            <template x-for="profile in (policyResult.mcc_profiles || [])" :key="profile.id">
                                <li class="rounded-xl border border-gray-100 p-3 sm:p-4 space-y-3">
                                    <p class="font-medium text-gray-800 text-base leading-snug" x-text="profile.name"></p>
                                    <p class="text-sm text-gray-500 leading-relaxed" x-show="profile.note" x-text="profile.note"></p>

                                    {{-- Phí thường niên: LUÔN hiển thị với mọi hồ sơ. Trường chưa có
                                         dữ liệu (NULL) hiển thị "Chưa cập nhật" — KHÔNG hiển thị 0 đ và
                                         không suy đoán. Mỗi hồ sơ chỉ đọc dữ liệu phí CỦA CHÍNH NÓ. --}}
                                    <div>
                                        <p class="text-sm font-semibold text-gray-600 mb-1">Phí thường niên</p>
                                        <ul class="text-sm leading-relaxed text-gray-600 space-y-1">
                                            <li>
                                                Thẻ chính:
                                                <span x-show="ccProfileFeeValue(profile.annual_fee_primary)" class="font-semibold text-gray-800" x-text="ccMoneyVnd(profile.annual_fee_primary) + '/năm'"></span>
                                                <span x-show="!ccProfileFeeValue(profile.annual_fee_primary)" class="italic text-gray-400">Chưa cập nhật</span>
                                            </li>
                                            <li>
                                                Thẻ phụ:
                                                <span x-show="ccProfileFeeValue(profile.annual_fee_supplementary)" class="font-semibold text-gray-800" x-text="ccMoneyVnd(profile.annual_fee_supplementary) + '/năm'"></span>
                                                <span x-show="!ccProfileFeeValue(profile.annual_fee_supplementary)" class="italic text-gray-400">Chưa cập nhật</span>
                                            </li>
                                            <li>
                                                Chi tiêu trong năm để được hoàn/miễn phí:
                                                <span x-show="ccProfileFeeValue(profile.annual_spend_for_annual_fee_waiver)" class="font-semibold text-gray-800" x-text="ccMoneyVnd(profile.annual_spend_for_annual_fee_waiver) + '/năm'"></span>
                                                <span x-show="!ccProfileFeeValue(profile.annual_spend_for_annual_fee_waiver)" class="italic text-gray-400">Chưa cập nhật</span>
                                            </li>
                                        </ul>
                                        <p class="mt-1 text-sm leading-relaxed text-gray-400" x-show="ccProfileHasFees(profile)">Theo tài liệu ngân hàng; điều kiện miễn phí có thể kèm điều kiện khác.</p>
                                    </div>

                                    <div x-show="(profile.included || []).length">
                                        <p class="text-sm font-semibold text-emerald-700 mb-1">MCC được hoàn tiền</p>
                                        <template x-for="(row, ri) in (profile.included || [])" :key="'in' + ri">
                                            <div class="text-sm leading-relaxed text-gray-600">
                                                <span class="font-medium text-gray-700" x-show="row.category_name" x-text="row.category_name + ': '"></span>
                                                <span class="font-mono text-emerald-700" x-show="(row.codes || []).length" x-text="(row.codes || []).join(', ')"></span>
                                                <span class="italic text-gray-400" x-show="!(row.codes || []).length" x-cloak>Chưa có thông tin mã MCC</span>
                                                <span class="block text-gray-400" x-show="row.description || row.note" x-text="row.description || row.note"></span>
                                            </div>
                                        </template>
                                    </div>

                                    <div x-show="(profile.excluded || []).length">
                                        <p class="text-sm font-semibold text-rose-700 mb-1">MCC loại trừ</p>
                                        <template x-for="(row, ri) in (profile.excluded || [])" :key="'ex' + ri">
                                            <div class="text-sm leading-relaxed text-gray-600">
                                                <span class="font-medium text-gray-700" x-show="row.category_name" x-text="row.category_name + ': '"></span>
                                                <span class="font-mono text-rose-700" x-show="(row.codes || []).length" x-text="(row.codes || []).join(', ')"></span>
                                                <span class="italic text-gray-400" x-show="!(row.codes || []).length" x-cloak>Chưa có thông tin mã MCC</span>
                                                <span class="block text-gray-400" x-show="row.description || row.note" x-text="row.description || row.note"></span>
                                            </div>
                                        </template>
                                    </div>

                                    <div x-show="(profile.documents || []).length">
                                        <p class="text-sm font-semibold text-gray-500 mb-1">Tài liệu tham khảo</p>
                                        <ul class="space-y-1.5">
                                            <template x-for="doc in (profile.documents || [])" :key="doc.id">
                                                <li class="flex items-center justify-between gap-2 rounded-lg border border-gray-100 bg-gray-50 px-3 py-2">
                                                    <div class="min-w-0">
                                                        <p class="truncate text-sm text-gray-700" x-text="doc.name"></p>
                                                        <p class="text-sm text-gray-400" x-text="doc.human_size"></p>
                                                    </div>
                                                    <a :href="doc.url"
                                                       rel="noreferrer"
                                                       class="shrink-0 text-sm font-medium text-emerald-700 hover:text-emerald-800">Tải xuống</a>
                                                </li>
                                            </template>
                                        </ul>
                                    </div>
                                </li>
                            </template>
                        </ul>
                    </section>
                </div>
            </template>
        </section>

        {{-- ===== Tra cứu MCC ===== --}}
        <section x-show="tab === 'mcc'" x-cloak class="space-y-4 sm:space-y-5">
            {{-- Tìm MCC theo tên cửa hàng (bảng merchant ↔ MCC, dữ liệu tham khảo). --}}
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-5 space-y-3" data-testid="cc-lookup-merchant">
                <label for="cc-lookup-merchant" class="block text-sm font-semibold text-gray-700">Tìm theo tên cửa hàng</label>
                <input id="cc-lookup-merchant"
                       data-testid="cc-lookup-merchant-input"
                       type="search"
                       autocomplete="off"
                       maxlength="100"
                       x-model="merchantQuery"
                       @input.debounce.300ms="runMerchant()"
                       placeholder="Ví dụ: Highlands, Bách Hóa Xanh, Circle K"
                       class="w-full min-h-11 rounded-xl border-gray-300 text-base px-3 shadow-sm focus:border-emerald-500 focus:ring-emerald-500">
                <p class="text-sm text-gray-500" x-show="merchantQuery.length >= 2 && merchantDone && ! merchantResults.length" x-cloak>
                    Chưa có cửa hàng này trong dữ liệu. Thử tên ngắn hơn hoặc nhập mã MCC bên dưới.
                </p>
                <ul class="space-y-2" x-show="merchantResults.length" x-cloak>
                    <template x-for="m in merchantResults" :key="m.name">
                        <li class="rounded-xl border border-gray-100 p-3">
                            <p class="text-sm font-semibold text-gray-800" x-text="m.name"></p>
                            <ul class="mt-1.5 space-y-1.5">
                                <template x-for="c in m.mccs" :key="c.mcc">
                                    <li>
                                        <button type="button" class="chipbtn" @click="mccCode = c.mcc; runMcc()">
                                            <span class="font-mono" x-text="c.mcc"></span><span class="lk-mcc-label" x-show="c.description" x-text="' · ' + c.description"></span>
                                        </button>
                                        <p class="mt-0.5 text-xs text-gray-600" x-show="c.note" x-text="c.note"></p>
                                    </li>
                                </template>
                            </ul>
                        </li>
                    </template>
                </ul>
                <p class="text-[11px] text-gray-400">Dữ liệu tham khảo (nguồn RCGV). Cùng một cửa hàng có thể ra MCC khác nhau tuỳ máy POS, cổng thanh toán hoặc ví điện tử — kiểm tra lại trên sao kê.</p>
            </div>

            <form class="bg-white rounded-2xl shadow-sm border border-gray-100 p-5 space-y-4"
                  @submit.prevent="runMcc()">
                <div>
                    <label for="cc-lookup-mcc" class="block text-sm font-semibold text-gray-700">Mã MCC (4 chữ số)</label>
                    <div class="mt-1.5 flex items-stretch gap-2">
                        <input id="cc-lookup-mcc"
                               data-testid="cc-lookup-mcc-input"
                               type="text"
                               inputmode="numeric"
                               autocomplete="off"
                               maxlength="4"
                               x-model="mccCode"
                               @input="mccCode = String(mccCode).replace(/\D/g, '').slice(0, 4)"
                               placeholder="Ví dụ: 5411"
                               class="flex-1 min-h-11 rounded-xl border-gray-300 font-mono text-base px-3 tracking-widest shadow-sm focus:border-emerald-500 focus:ring-emerald-500">
                        <button type="button"
                                data-testid="cc-lookup-mcc-submit"
                                @click="runMcc()"
                                :disabled="mccLoading"
                                class="lk-submit inline-flex items-center gap-2 px-4 rounded-xl bg-emerald-600 text-white text-sm font-semibold shadow-sm hover:bg-emerald-700 disabled:opacity-60 disabled:cursor-not-allowed">
                            <span x-show="! mccLoading">Tra cứu</span>
                            <span x-show="mccLoading" x-cloak>Đang tra…</span>
                        </button>
                    </div>
                    <p class="text-xs text-red-600 mt-1" x-show="mccError" x-cloak x-text="mccError"></p>
                </div>
            </form>

            <p class="text-sm text-red-600" x-show="mccFetchError" x-cloak x-text="mccFetchError"></p>

            <template x-if="mccResult">
                <div data-testid="cc-lookup-mcc-result" class="space-y-4 sm:space-y-5">
                    <section class="bg-white rounded-2xl shadow-sm border border-gray-100 p-5 space-y-3">
                        <div class="flex items-start justify-between gap-3">
                            <h3 class="font-bold text-gray-800 text-lg font-mono tracking-widest" x-text="mccResult.code"></h3>
                            <span class="rounded-full px-2.5 py-0.5 text-[11px] font-semibold"
                                  :class="mccResult.known ? 'bg-emerald-50 text-emerald-700' : 'bg-rose-50 text-rose-700'"
                                  x-text="mccResult.known ? 'Có trong dữ liệu' : 'Không có trong dữ liệu'"></span>
                        </div>

                        <template x-if="mccResult.master">
                            <div class="space-y-1.5">
                                <p class="text-sm text-gray-800" x-show="mccResult.master.description_vi" x-text="mccResult.master.description_vi"></p>
                                <p class="text-sm text-gray-500" x-show="mccResult.master.description_en" x-text="mccResult.master.description_en"></p>
                                <p class="text-[11px] text-gray-400"
                                   x-show="mccResult.master.source"
                                   x-text="'Nguồn: ' + mccResult.master.source + ' · ' + ccVerificationLabel(mccResult.master.verification_status)"></p>
                            </div>
                        </template>

                        <p class="text-sm text-amber-700 rounded-xl bg-amber-50 border border-amber-200 p-3" x-show="! mccResult.known" x-cloak>
                            Không tìm thấy MCC này trong dữ liệu hệ thống.
                        </p>

                        <p class="text-xs text-amber-700" x-show="mccResult.note" x-cloak x-text="mccResult.note"></p>

                        <div class="space-y-1.5" x-show="(mccResult.merchants || []).length" x-cloak data-testid="cc-lookup-mcc-merchants">
                            <p class="text-xs font-semibold text-gray-600">Cửa hàng thường gặp mã này</p>
                            {{-- Cửa hàng có ghi chú (biết rõ trường hợp) hiện riêng từng dòng; còn lại gộp một dòng. --}}
                            <ul class="space-y-1">
                                <template x-for="m in (mccResult.merchants || []).filter((x) => x.note)" :key="m.name">
                                    <li class="text-sm text-gray-700"><span class="font-semibold" x-text="m.name"></span>: <span class="text-gray-600" x-text="m.note"></span></li>
                                </template>
                            </ul>
                            <p class="text-sm text-gray-700" x-show="(mccResult.merchants || []).some((x) => ! x.note)"
                               x-text="(mccResult.merchants || []).filter((x) => ! x.note).map((x) => x.name).join(', ')"></p>
                            <p class="text-[11px] text-gray-400">Tham khảo — MCC có thể khác theo POS/cổng thanh toán.</p>
                        </div>
                    </section>

                    <section class="bg-white rounded-2xl shadow-sm border border-gray-100 p-5 space-y-3">
                        <h4 class="font-semibold text-gray-800 text-sm">
                            Các thẻ hoàn tiền
                            <span class="ml-1 font-medium text-gray-400" x-text="'(' + mccResult.matches.length + ')'"></span>
                        </h4>

                        <p class="text-sm text-gray-500" x-show="mccResult.matches.length === 0" x-cloak>
                            Không có chính sách nào quy định hoàn tiền cho MCC này trong dữ liệu đã nhập.
                        </p>

                        <ul class="space-y-2">
                            @include('credit-card.partials.mcc-match', ['matches' => 'mccResult.matches', 'codesLabel' => 'Mã trong nhóm'])
                        </ul>
                    </section>
                </div>
            </template>
        </section>

        {{-- ===== Tra cứu danh mục ===== --}}
        <section x-show="tab === 'category'" x-cloak class="space-y-4 sm:space-y-5">
            <form class="bg-white rounded-2xl shadow-sm border border-gray-100 p-5 space-y-4"
                  @submit.prevent="runCategory()">
                <div>
                    <h3 class="font-semibold text-gray-800 text-sm lk-form-h"><span class="lk-h-ic">{!! $ccSvg('M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18z M12 16.5a4.5 4.5 0 1 0 0-9 4.5 4.5 0 0 0 0 9z M12 13a1 1 0 1 0 0-2 1 1 0 0 0 0 2z', 26) !!}</span><span class="lk-full">Chọn danh mục</span><span class="lk-short">Tìm theo danh mục</span></h3>
                </div>

                <div class="space-y-1.5">
                    <x-credit-card.searchable-select
                        id="cc-lookup-category"
                        testid="cc-lookup-category-select"
                        x-model="categoryKey"
                        :options="$categoryOptions"
                        placeholder="— Chọn danh mục —"
                        search-placeholder="Tìm theo tên danh mục…"
                        empty-text="Không tìm thấy danh mục nào khớp." />
                    <p class="text-xs text-gray-500" x-show="{{ count($categoryOptions) === 0 ? 'true' : 'false' }}" x-cloak>
                        Chưa có danh mục nào trong dữ liệu MCC.
                    </p>
                    <p class="text-xs text-red-600" x-show="categoryError" x-cloak x-text="categoryError"></p>
                </div>

                <div class="flex items-center gap-3">
                    <button type="button"
                            data-testid="cc-lookup-category-submit"
                            @click="runCategory()"
                            :disabled="categoryLoading"
                            class="lk-submit lk-submit-full inline-flex items-center gap-2 px-4 h-11 rounded-xl bg-emerald-600 text-white text-sm font-semibold shadow-sm hover:bg-emerald-700 disabled:opacity-60 disabled:cursor-not-allowed">
                        <span class="lk-submit-ic">{!! $ccSvg('M11 4a7 7 0 1 0 0 14a7 7 0 1 0 0-14z M21 21l-4.35-4.35', 22) !!}</span>
                        <span x-show="! categoryLoading">Tra cứu</span>
                        <span x-show="categoryLoading" x-cloak>Đang tra…</span>
                    </button>
                    <p class="text-xs text-gray-500 lk-note">Chỉ tra cứu — không thay đổi dữ liệu.</p>
                </div>
            </form>

            <p class="text-sm text-red-600" x-show="categoryFetchError" x-cloak x-text="categoryFetchError"></p>

            <template x-if="categoryResult">
                <section data-testid="cc-lookup-category-result" class="bg-white rounded-2xl shadow-sm border border-gray-100 p-5 space-y-3">
                    <h4 class="font-semibold text-gray-800 text-sm">
                        Các thẻ hoàn tiền
                        <span class="ml-1 font-medium text-gray-400" x-text="'(' + categoryResult.matches.length + ')'"></span>
                    </h4>

                    <p class="text-sm text-gray-500" x-show="categoryResult.matches.length === 0" x-cloak>
                        Chưa có chính sách nào quy định hoàn tiền cho danh mục này trong dữ liệu đã nhập.
                    </p>

                    <ul class="space-y-2">
                        @include('credit-card.partials.mcc-match', ['matches' => 'categoryResult.matches', 'codesLabel' => 'Mã MCC liên quan'])
                    </ul>
                </section>
            </template>
        </section>

        {{-- ===== Chính sách hoàn tiền các thẻ CỦA TÔI (bản thiết kế) =====
             Quota còn lại kỳ này, trần/kỳ, chi tiêu tối thiểu, điều kiện đặc biệt, kỳ —
             số do server tính (cùng nguồn trang Tổng quan), Blade chỉ in. --}}
        <section class="panel" style="overflow:hidden" aria-labelledby="lk-pol-h" data-testid="cc-lookup-my-policies">
            <div class="lk-pol-head">
                <h2 id="lk-pol-h">Chính sách hoàn tiền các thẻ</h2>
                <button type="button" class="btn" style="font-size:13px" disabled title="Tính năng đang phát triển">
                    So sánh thẻ <span class="soon">Sắp có</span>
                </button>
            </div>

            @if (count($myCards) === 0)
                <div class="empty">
                    Bạn chưa thêm thẻ nào. <a href="{{ route('credit-cards.manage') }}" class="link" style="font-weight:600">Thêm thẻ ở Quản lý thẻ</a>
                </div>
            @else
                <div class="lk-pol-wrap">
                    <table class="data-table lk-pol">
                        <thead>
                            <tr>
                                <th scope="col">Thẻ</th>
                                <th scope="col">Danh mục hoàn · còn lại kỳ này</th>
                                <th scope="col" class="right">Trần / kỳ</th>
                                <th scope="col" class="right">Chi tiêu tối thiểu</th>
                                <th scope="col">Điều kiện đặc biệt</th>
                                <th scope="col">Kỳ chi tiêu</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($myCards as $card)
                                <tr>
                                    <td>
                                        <div class="nm">
                                            <span class="chip-color" style="background:{{ $card['color'] }}"></span>
                                            <div style="min-width:0">
                                                <div style="font-weight:600;font-size:14px">{{ $card['name'] }}</div>
                                                @if ($card['last4'])<div class="muted">•••• {{ $card['last4'] }}</div>@endif
                                            </div>
                                        </div>
                                    </td>
                                    <td>@include('credit-card.partials.lookup-quota-tags', ['quotas' => $card['quotas']])</td>
                                    <td class="right nowrap" style="font-weight:600">
                                        {{ $card['cashback']['tier_max'] === null ? 'Không giới hạn' : \App\Support\CreditCard\CreditCardMoneyFormatter::compact($card['cashback']['tier_max']) }}
                                    </td>
                                    <td class="right nowrap">
                                        {{ $card['spend']['has_minimum'] ? \App\Support\CreditCard\CreditCardMoneyFormatter::compact($card['spend']['minimum_spend']) : '—' }}
                                    </td>
                                    <td>@include('credit-card.partials.lookup-special', ['special' => $card['special']])</td>
                                    <td class="nowrap">{{ $card['time']['range_label'] ?? '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <div class="lk-pol-m">
                    @foreach ($myCards as $card)
                        <details>
                            <summary>
                                <span class="chip-color" style="background:{{ $card['color'] }}"></span>
                                <span style="flex:1;min-width:0">
                                    <span style="display:block;font-weight:600">{{ $card['name'] }}</span>
                                    <span class="muted" style="display:block;font-size:12px;white-space:nowrap">
                                        Trần {{ $card['cashback']['tier_max'] === null ? 'không giới hạn' : \App\Support\CreditCard\CreditCardMoneyFormatter::compact($card['cashback']['tier_max']) }}
                                    </span>
                                </span>
                                <x-credit-card.icon name="chev" :size="16" />
                            </summary>
                            <div class="body">
                                @include('credit-card.partials.lookup-quota-tags', ['quotas' => $card['quotas']])
                                <dl>
                                    <dt>Tối thiểu</dt><dd>{{ $card['spend']['has_minimum'] ? \App\Support\CreditCard\CreditCardMoneyFormatter::compact($card['spend']['minimum_spend']) : '—' }}</dd>
                                    <dt>Đặc biệt</dt><dd>@include('credit-card.partials.lookup-special', ['special' => $card['special']])</dd>
                                    <dt>Kỳ</dt><dd>{{ $card['time']['range_label'] ?? '—' }}</dd>
                                </dl>
                            </div>
                        </details>
                    @endforeach
                </div>
            @endif
        </section>

        <div class="panel lk-watch">
            <span class="ic"><x-credit-card.icon name="star" :size="18" /></span>
            <div style="flex:1;min-width:0">
                <div style="font-size:14px;font-weight:600">Theo dõi thay đổi chính sách <span class="soon">Sắp có</span></div>
                <div class="muted" style="font-size:12px">Báo khi ngân hàng đổi tỷ lệ, trần hoặc danh mục hoàn của thẻ bạn đang dùng</div>
            </div>
            <button type="button" class="switch" aria-checked="false" aria-label="Theo dõi thay đổi chính sách (sắp có)" disabled>
                <span class="track"><span class="knob"></span></span>
            </button>
        </div>

    </div>

    @once
        @include('credit-card.partials.money-js')

        <script>
            /** Khoảng chi tiêu của một bậc: "dưới X" / "X – Y" / "từ X trở lên". */
            function ccTierRange(min, max) {
                const from = Number(min ?? 0);

                if (max === null || max === undefined) {
                    return 'từ ' + ccMoneyVnd(from) + ' trở lên';
                }

                if (from === 0) {
                    return 'dưới ' + ccMoneyVnd(max);
                }

                return ccMoneyVnd(from) + ' – ' + ccMoneyVnd(max);
            }

            /** Hạn mức của một quy tắc hoàn tiền (mỗi giao dịch / mỗi danh mục). */
            function ccRuleCaps(rule) {
                const caps = [];

                if (rule.max_cashback_per_transaction) {
                    caps.push('tối đa ' + ccMoneyVnd(rule.max_cashback_per_transaction) + '/giao dịch');
                }

                if (rule.max_cashback_per_category_per_period) {
                    caps.push('tối đa ' + ccMoneyVnd(rule.max_cashback_per_category_per_period) + '/kỳ');
                }

                return caps.join(' · ');
            }

            /**
             * Tỷ lệ hoàn tiền hiển thị của một bậc: ưu tiên nhãn nguyên văn của
             * tài liệu ("tới 20%"), rồi tới tỷ lệ số (15% / 0,5%). Không suy diễn.
             */
            function ccBenefitRate(tier) {
                if (! tier) return '—';

                if (tier.rate_label) return tier.rate_label;

                if (tier.cashback_percent !== null && tier.cashback_percent !== undefined && tier.cashback_percent !== '') {
                    return ccNumber(tier.cashback_percent) + '%';
                }

                return '—';
            }

            /**
             * Trần hoàn tiền của một bậc: dữ liệu trích tài liệu (`cap_amount` +
             * `cap_unit` + `cap_period`) nếu có, ngược lại dùng hạn mức blueprint.
             */
            function ccBenefitCap(tier) {
                if (tier?.cap_amount) {
                    const isPoints = String(tier.cap_unit || '').toLowerCase() === 'điểm';
                    const amount = isPoints ? ccMoney(tier.cap_amount) + ' điểm' : ccMoneyVnd(tier.cap_amount);
                    const period = tier.cap_period ? '/' + tier.cap_period : '';

                    return 'tối đa ' + amount + period;
                }

                return ccRuleCaps(tier);
            }

            /**
             * Các bậc hoàn tiền CHÍNH THỨC của một kết quả (bỏ qua ưu đãi bổ sung).
             * Kết quả blueprint cũ không có `official_tiers` ⇒ dùng toàn bộ `tiers`.
             */
            function ccOfficialTiers(cashback) {
                if (! cashback) return [];

                if (Array.isArray(cashback.official_tiers)) return cashback.official_tiers;

                return cashback.tiers || [];
            }

            /** Các bậc ƯU ĐÃI BỔ SUNG (không tính vào cashback chính thức). */
            function ccBonusTiers(cashback) {
                if (! cashback) return [];

                return cashback.bonus_tiers || [];
            }

            /** Lớp màu cho khối tóm tắt hoàn tiền theo trạng thái dữ liệu blueprint. */
            function ccCashbackBoxClass(cashback) {
                const status = cashback?.status;

                if (status === 'available') {
                    return 'border-emerald-100 bg-emerald-50/40';
                }

                if (status === 'excluded') {
                    return 'border-rose-100 bg-rose-50/40';
                }

                return 'border-amber-100 bg-amber-50/40';
            }

            /** Tổng số tài liệu tham khảo của mọi hồ sơ MCC trong kết quả. */
            function ccTotalDocuments(profiles) {
                return (profiles || []).reduce(
                    (total, profile) => total + ((profile.documents || []).length || 0),
                    0
                );
            }

            /** Giá trị phí thường niên hợp lệ (khác null/rỗng). NULL = chưa có dữ liệu. */
            function ccProfileFeeValue(value) {
                return value !== null && value !== undefined && value !== '';
            }

            /** Hồ sơ có ít nhất một thông tin phí thường niên để hiển thị. */
            function ccProfileHasFees(profile) {
                if (!profile) {
                    return false;
                }

                return ccProfileFeeValue(profile.annual_fee_primary)
                    || ccProfileFeeValue(profile.annual_fee_supplementary)
                    || ccProfileFeeValue(profile.annual_spend_for_annual_fee_waiver);
            }

            /** Nhãn trạng thái xác minh của mapping/MCC. */
            function ccVerificationLabel(status) {
                const labels = {
                    verified: 'Đã xác minh',
                    unverified: 'Chưa xác minh',
                    needs_review: 'Cần kiểm tra',
                };

                return labels[status] ?? 'Chưa xác minh';
            }

            /** Lớp màu cho nhãn quan hệ MCC ↔ chính sách. */
            function ccRelationClass(relation) {
                const classes = {
                    direct: 'bg-emerald-50 text-emerald-700',
                    group: 'bg-sky-50 text-sky-700',
                    broad: 'bg-indigo-50 text-indigo-700',
                    broad_except: 'bg-indigo-50 text-indigo-700',
                    excluded: 'bg-rose-50 text-rose-700',
                    unverified: 'bg-amber-50 text-amber-700',
                };

                return classes[relation] ?? 'bg-gray-100 text-gray-600';
            }

            /**
             * State trang "Tra cứu" — CHỈ giữ lựa chọn và kết quả; mọi truy vấn
             * nằm ở server (`CardPolicyLookupService`).
             */
            function cardLookup(config) {
                return {
                    tab: 'category',
                    policyEndpoint: config.policyEndpoint,
                    mccEndpoint: config.mccEndpoint,
                    categoryEndpoint: config.categoryEndpoint,

                    policyId: '',
                    policyLoading: false,
                    policyError: '',
                    policyFetchError: '',
                    policyResult: null,

                    merchantEndpoint: config.merchantEndpoint,
                    merchantQuery: '',
                    merchantResults: [],
                    merchantDone: false,
                    merchantSeq: 0,

                    mccCode: '',
                    mccLoading: false,
                    mccError: '',
                    mccFetchError: '',
                    mccResult: null,

                    categoryKey: '',
                    categoryLoading: false,
                    categoryError: '',
                    categoryFetchError: '',
                    categoryResult: null,

                    // Chọn thẻ (ô chọn hoặc chip gợi ý) là tra luôn — không cần bấm "Xem thẻ".
                    init() {
                        this.$watch('policyId', (value) => {
                            if (value !== '' && value !== null) this.runPolicy();
                        });
                    },

                    async runPolicy() {
                        this.policyError = '';
                        this.policyFetchError = '';

                        if (this.policyId === '' || this.policyId === null) {
                            this.policyError = 'Vui lòng chọn thẻ cần tra cứu.';

                            return;
                        }

                        const requestedId = String(this.policyId);
                        this.policyLoading = true;

                        try {
                            const url = new URL(this.policyEndpoint, window.location.origin);
                            url.searchParams.set('template_id', requestedId);

                            const payload = await this.request(url, 'policyFetchError');

                            // Đổi thẻ khi đang tải ⇒ bỏ kết quả cũ, chỉ hiện thẻ chọn sau cùng.
                            if (payload === null || requestedId !== String(this.policyId)) return;

                            this.policyResult = payload.data;
                        } finally {
                            if (requestedId === String(this.policyId)) this.policyLoading = false;
                        }
                    },

                    async runMerchant() {
                        const q = String(this.merchantQuery || '').trim();
                        this.merchantDone = false;

                        if (q.length < 2) {
                            this.merchantResults = [];

                            return;
                        }

                        // Chỉ nhận kết quả của lần gõ cuối (bỏ phản hồi đến muộn).
                        const seq = ++this.merchantSeq;
                        const url = new URL(this.merchantEndpoint, window.location.origin);
                        url.searchParams.set('q', q);

                        try {
                            const res = await fetch(url, {headers: {'Accept': 'application/json'}});
                            if (! res.ok || seq !== this.merchantSeq) return;
                            this.merchantResults = (await res.json()).data || [];
                            this.merchantDone = true;
                        } catch (e) {
                            if (seq === this.merchantSeq) this.merchantResults = [];
                        }
                    },

                    async runMcc() {
                        this.mccError = '';
                        this.mccFetchError = '';

                        if (! /^\d{4}$/.test(this.mccCode)) {
                            this.mccError = 'Mã MCC phải gồm đúng 4 chữ số.';

                            return;
                        }

                        this.mccLoading = true;

                        try {
                            const url = new URL(this.mccEndpoint, window.location.origin);
                            url.searchParams.set('mcc', this.mccCode);

                            const payload = await this.request(url, 'mccFetchError');

                            if (payload === null) return;

                            this.mccResult = payload.data;
                        } finally {
                            this.mccLoading = false;
                        }
                    },

                    async runCategory() {
                        this.categoryError = '';
                        this.categoryFetchError = '';

                        if (this.categoryKey === '' || this.categoryKey === null) {
                            this.categoryError = 'Vui lòng chọn danh mục cần tra cứu.';

                            return;
                        }

                        this.categoryLoading = true;

                        try {
                            const url = new URL(this.categoryEndpoint, window.location.origin);
                            url.searchParams.set('category', this.categoryKey);

                            const payload = await this.request(url, 'categoryFetchError');

                            if (payload === null) return;

                            this.categoryResult = payload.data;
                        } finally {
                            this.categoryLoading = false;
                        }
                    },

                    /**
                     * Gọi JSON; trả payload khi OK, ngược lại ghi lỗi vào ô chỉ
                     * định rồi trả null (không ném để state luôn nhất quán).
                     */
                    async request(url, errorKey) {
                        try {
                            const response = await fetch(url.toString(), {
                                headers: {
                                    'Accept': 'application/json',
                                    'X-Requested-With': 'XMLHttpRequest',
                                },
                            });

                            const payload = await response.json().catch(() => ({}));

                            if (! response.ok) {
                                this[errorKey] = this.firstError(payload) || 'Không tra cứu được. Vui lòng thử lại.';

                                return null;
                            }

                            return payload;
                        } catch (e) {
                            this[errorKey] = 'Không kết nối được máy chủ. Vui lòng thử lại.';

                            return null;
                        }
                    },

                    firstError(payload) {
                        if (payload?.errors) {
                            const first = Object.values(payload.errors)[0];

                            if (Array.isArray(first)) return first[0];
                        }

                        return payload?.message ?? '';
                    },
                };
            }
        </script>
    @endonce
</x-credit-card.layout>
