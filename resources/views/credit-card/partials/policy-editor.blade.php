{{--
    Policy Editor CANONICAL — dùng chung cho MỌI màn hình sửa cấu hình hoàn tiền:
      - Admin: Tạo mới / Chỉnh sửa / [Xem] chính sách hệ thống.
      - User:  form Thêm / Sửa thẻ (chính sách riêng của thẻ).

    Đây là partial DUY NHẤT. Không copy sang trang khác: mọi khác biệt về giao diện
    được xử lý bằng props bên dưới, state/payload thì dùng chung `policyEditorState()`.

    ---------------------------------------------------------------------------
    DATA
    ---------------------------------------------------------------------------
      $initial        array  metadata + tiers (server-side, qua presenter)
      $endpoint       string URL JSON cần POST (tạo mới / "Lưu phiên bản mới")
      $updateEndpoint ?string  URL PATCH cập nhật in-place version ("Lưu lại") — chỉ có trên trang
                              Chỉnh sửa; khi có, editor hiện 2 nút Lưu lại / Lưu phiên bản mới
      $submitLabel    string nhãn nút lưu (chỉ dùng trang Tạo mới)
      $categories     list<{id, name}> danh mục editor được phép chọn
      $combos         list<{id, name, category_count}> combo editor được phép chọn.
                      Nạp target đã ẩn hay không là việc của màn hình chủ: Admin
                      nạp cả combo ẩn, còn form Thẻ chỉ nạp combo active — đều OK,
                      vì `categoryLabel()`/`comboLabel()` tự hiện "… đã ẩn" cho id
                      không có trong danh sách, và `id` đó VẪN được giữ trong state
                      (LƯU Ý: re-save rule đang trỏ target ẩn vẫn bị
                      `ValidatesRuleTargets` từ chối — xem note cuối partial).
      $sourceVersionId ?int  phiên bản làm nguồn copy (luồng "Chỉnh sửa version N")
      $viewMode       bool   CHẾ ĐỘ XEM: mọi ô nhập bị khoá, không có nút thêm/xoá/lưu nào.
      $spendQualificationTemplates list|null  Mẫu "Điều kiện hoàn tiền đặc biệt" để user
                              form Thẻ chọn (chỉ hệ thống đang bật, kèm payload điều kiện).
                              Rỗng = ẩn dropdown nguồn (màn quản trị: chính sách tự soạn).
      $showSpendQualification bool  false ⇒ ẩn trọn khối "Điều kiện hoàn tiền đặc biệt"
                              (màn không cần tính năng này cũng không kéo theo chỗ khác).

    ---------------------------------------------------------------------------
    CHẾ ĐỘ HOSTED (form Thẻ)
    ---------------------------------------------------------------------------
      $hosted          bool   true ⇒ editor KHÔNG tự sinh `x-data` và KHÔNG có nút lưu:
                              nút "Lưu thẻ" của form cha gửi đi. Editor chỉ lo phần state.
      $scopePrefix     ?string tên state trên scope CHA (mặc định `policyEditor.` khi hosted).
                              Mọi binding bỏ tiền tố này; biến `x-for` (`tier`, `rule`, `cap`)
                              vẫn là biến cục bộ nên KHÔNG bỏ tiền tố.
      $showTemplateMeta bool   false ⇒ ẩn "Mô tả"/"Trạng thái" (thuộc TEMPLATE, không có
                              trong policy riêng của thẻ).
      $showPolicyMeta   bool   false ⇒ ẩn "Tên chính sách" + "Ngày bắt đầu hiệu lực".
                              Màn chào mừng thẻ dùng policy nên hai ô này chỉ làm rối:
                              tên hiện ở tóm tắt, còn ngày bắt đầu lấy theo kỳ sao kê.
                              Giá trị vẫn nằm trong state nên payload không đổi.
      $showMinSpend     ?bool  null ⇒ theo `$showPolicyMeta`. Form Thẻ truyền `true`:
                              có ô "Chi tiêu tối thiểu để được hoàn tiền" (Vạch Min-Spend)
                              để user chỉnh riêng cho thẻ, nhưng vẫn ẩn "Tên chính sách"/
                              "Ngày bắt đầu". Cùng state `meta.min_total_spend` và cùng
                              payload `versionConfig()` với màn quản trị.
      $redirectUrl     ?string URL quay về sau khi lưu (nút Hủy + fallback khi API trả 200).

    ---------------------------------------------------------------------------
    CẤU TRÚC CANONICAL
    ---------------------------------------------------------------------------
    `tiers[].rules` ở MỌI nơi — presenter xuất `rules`, editor giữ state `tier.rules` và
    payload gửi `rules`. KHÔNG có `tier.categories` (bug cũ rules ↔ categories đã từng
    xoá sạch rule khi lưu). Giới hạn hoàn tiền theo giá trị giao dịch nằm ở
    `tiers[].transaction_caps` (tài sản của BẬC) — KHÔNG còn ở rule.
    Trần hoàn mỗi kỳ nằm ở TỪNG BẬC (`tiers[].max_cashback_per_period`).

    KHÔNG nhập tiền hoàn "bên trái" ở đây: bậc/tỷ lệ/cap là CẤU HÌNH, tiền thật do
    hệ thống tính khi giao dịch vào sổ.

    ---------------------------------------------------------------------------
    TARGET ĐÃ ẨN
    ---------------------------------------------------------------------------
      Rule cũ trỏ category/combo đã bị ẩn vẫn render đủ (nhãn "Danh mục đã ẩn" /
      "Combo đã ẩn") và giữ nguyên `category_id`/`combo_id` trong state — không
      mất dữ liệu khi MỞ form. Nhưng `ValidatesRuleTargets` chỉ chấp nhận target
      đang active, nên LƯU lại policy đó vẫn bị 422. Editor không tự "chữa" bằng
      cách đổi rule sang fallback: làm vậy là âm thầm đổi cấu hình cashback của
      khách. Muốn cho lưu được thì phải nới rule ở tầng nghiệp vụ (grandfather
      target đã tồn tại), không xử lý ở đây.
--}}
@php
    $endpoint = $endpoint ?? '';
    $updateEndpoint = $updateEndpoint ?? null;
    $submitLabel = $submitLabel ?? 'Lưu';
    $categories = $categories ?? [];
    $combos = $combos ?? [];
    $sourceVersionId = $sourceVersionId ?? null;
    $viewMode = $viewMode ?? false;
    $hosted = $hosted ?? false;
    $spendQualificationTemplates = $spendQualificationTemplates ?? [];
    $showSpendQualification = $showSpendQualification ?? true;
    $showTemplateMeta = $showTemplateMeta ?? true;
    $showPolicyMeta = $showPolicyMeta ?? true;
    // Ô "Chi tiêu tối thiểu để được hoàn tiền" (Vạch Min-Spend) tách khỏi
    // `$showPolicyMeta` vì form Thẻ CẦN ô này nhưng KHÔNG cần "Tên chính sách"/
    // "Ngày bắt đầu hiệu lực". Mặc định theo `$showPolicyMeta` ⇒ màn quản trị
    // (cờ không truyền) giữ nguyên hành vi cũ, chỉ form Thẻ bật riêng ô Min.
    $showMinSpend = $showMinSpend ?? $showPolicyMeta;
    $redirectUrl = $redirectUrl ?? null;
    $scopePrefix = $scopePrefix ?? ($hosted ? 'policyEditor.' : '');
    $p = $scopePrefix;
    $initial = $initial ?? [
        'name' => '',
        'description' => '',
        'effective_from' => now()->toDateString(),
        'status' => 'published',
        'tiers' => [],
    ];
@endphp

@if ($hosted)
<div class="space-y-4 sm:space-y-5">
@else
<div x-data="systemPolicyEditor(@js($initial), @js($endpoint), @js($categories), @js($sourceVersionId),
@js($updateEndpoint), @js($viewMode), @js($combos), @js($spendQualificationTemplates))"
     class="space-y-4 sm:space-y-5">
@endif

    <div x-show="{{ $p }}error" class="rounded-2xl bg-rose-50 border border-rose-200 p-4 text-sm text-rose-700"
         role="alert" x-text="{{ $p }}error"></div>

    {{-- Metadata chính sách. Ẩn trọn khối khi màn cha không cần ô nào. --}}
    @if ($showPolicyMeta || $showTemplateMeta || $showMinSpend)
    <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-4 sm:p-5 space-y-3">
        <h3 class="font-semibold text-gray-800 text-sm">Thông tin chính sách</h3>

        <div class="grid gap-3 sm:grid-cols-2">
            @if ($showPolicyMeta)
            <div class="sm:col-span-2">
                <label class="block text-sm font-medium text-gray-700" for="cc-sp-name">Tên chính sách</label>
                <input id="cc-sp-name" type="text" x-model="{{ $p }}meta.name" maxlength="150" required :disabled="{{ $p }}viewMode"
                       placeholder="Ví dụ: MB JCB Ultimate"
                       class="mt-1 block w-full rounded-xl border-gray-300 text-sm shadow-sm focus:border-emerald-500 focus:ring-emerald-500 disabled:bg-gray-50 disabled:text-gray-500">
            </div>
            @endif
            @if ($showTemplateMeta)
            <div class="sm:col-span-2">
                <label class="block text-sm font-medium text-gray-700" for="cc-sp-desc">Mô tả</label>
                <textarea id="cc-sp-desc" x-model="{{ $p }}meta.description" rows="2" maxlength="1000" :disabled="{{ $p }}viewMode"
                          class="mt-1 block w-full rounded-xl border-gray-300 text-sm shadow-sm focus:border-emerald-500 focus:ring-emerald-500 disabled:bg-gray-50 disabled:text-gray-500"></textarea>
            </div>
            @endif
            @if ($showPolicyMeta)
            <div>
                <label class="block text-sm font-medium text-gray-700" for="cc-sp-from">Ngày bắt đầu hiệu lực</label>
                <div class="mt-1">
                    <x-vi-date id="cc-sp-from" :model="$p.'meta.effective_from'" :disabled="$p.'viewMode'"
                           class="block w-full rounded-xl border-gray-300 text-sm shadow-sm focus:border-emerald-500 focus:ring-emerald-500 disabled:bg-gray-50 disabled:text-gray-500" />
                </div>
            </div>
            @endif
            @if ($showTemplateMeta)
            <div>
                <label class="block text-sm font-medium text-gray-700" for="cc-sp-status">Trạng thái</label>
                <select id="cc-sp-status" x-model="{{ $p }}meta.status" :disabled="{{ $p }}viewMode"
                        class="mt-1 block w-full rounded-xl border-gray-300 text-sm shadow-sm focus:border-emerald-500 focus:ring-emerald-500 disabled:bg-gray-50 disabled:text-gray-500">
                    <option value="draft">Nháp</option>
                    <option value="published">Đang sử dụng</option>
                    <option value="archived">Lưu trữ</option>
                </select>
            </div>
            @endif
            @if ($showMinSpend)
            <div class="sm:col-span-2">
                <label class="block text-sm font-medium text-gray-700" for="cc-sp-min">Chi tiêu tối thiểu để được hoàn tiền</label>
                <div class="relative mt-1">
                    <x-credit-card.money-input id="cc-sp-min" expr="{{ $p }}meta.min_total_spend"
                        disabled-expr="{{ $p }}viewMode" data-testid="min-total-spend"
                        class="block w-full rounded-xl border-gray-300 text-sm shadow-sm focus:border-emerald-500 focus:ring-emerald-500 disabled:bg-gray-50 disabled:text-gray-500" />
                </div>
                <p class="mt-1 text-xs text-gray-500">
                    {{-- Form Thẻ (hosted) chỉnh riêng được nên câu gợi ý nói rõ điều đó;
                         màn quản trị giữ nguyên câu cũ. --}}
                    @if ($hosted)
                        Vạch Min-Spend của thẻ. Bạn có thể điều chỉnh riêng cho thẻ này.
                    @else
                        Chỉ dùng để đánh dấu vạch Min trên thanh chi tiêu.
                    @endif
                </p>
            </div>
            @endif
        </div>
    </div>
    @endif

    {{-- Bậc chi tiêu & quy tắc --}}
    <div class="space-y-4 sm:space-y-5">
        <div class="flex items-center justify-between">
            <h3 class="font-semibold text-gray-800 text-sm">Bậc chi tiêu & quy tắc hoàn tiền</h3>
            <button type="button" @click="{{ $p }}addTier()" x-show="!{{ $p }}viewMode"
                    class="rounded-lg bg-white px-3 py-1.5 text-xs font-semibold text-emerald-700 border border-emerald-200 hover:bg-emerald-50">
                + Thêm bậc chi tiêu
            </button>
        </div>

        <p class="text-xs text-gray-500">
            Bậc dùng ngưỡng TỔNG chi tiêu cả kỳ (retrospective) — không có chế độ tính
            dồn từng giao dịch. Đây là <strong>cấu hình</strong>; số tiền hoàn thực tế do
            hệ thống tính khi giao dịch vào sổ.
        </p>

        <template x-for="(tier, ti) in {{ $p }}tiers" :key="ti">
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-4 sm:p-5 space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h4 class="font-semibold text-gray-800 text-sm">Bậc chi tiêu <span x-text="ti + 1"></span></h4>
                    <button type="button" @click="{{ $p }}removeTier(ti)" x-show="!{{ $p }}viewMode"
                            class="rounded-lg bg-white px-2.5 py-1 text-xs font-semibold text-rose-600 border border-rose-200 hover:bg-rose-50">
                        Xoá bậc
                    </button>
                </div>

                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <div class="min-w-0">
                        <label class="block text-sm font-medium text-gray-700" :for="`cc-t${ti}-name`">Tên bậc</label>
                        <input :id="`cc-t${ti}-name`" type="text" x-model="tier.name" maxlength="150" :disabled="{{ $p }}viewMode"
                               placeholder="Ví dụ: Chi tiêu cơ bản"
                               class="mt-1 block w-full rounded-xl border-gray-300 text-sm shadow-sm focus:border-emerald-500 focus:ring-emerald-500 disabled:bg-gray-50 disabled:text-gray-500">
                    </div>
                    <div class="min-w-0">
                        <label class="block text-sm font-medium text-gray-700" :for="`cc-t${ti}-min`">Tổng chi tiêu tối thiểu</label>
                        <x-credit-card.money-input id-expr="`cc-t${ti}-min`" expr="tier.min_total_spend"
                            disabled-expr="{{ $p }}viewMode"
                            class="mt-1 block w-full rounded-xl border-gray-300 text-sm shadow-sm focus:border-emerald-500 focus:ring-emerald-500 disabled:bg-gray-50 disabled:text-gray-500" />
                        <p class="mt-1 text-xs text-gray-500">Mức chi tiêu tối thiểu để đạt bậc này.</p>
                    </div>
                    <div class="min-w-0">
                        <label class="block text-sm font-medium text-gray-700" :for="`cc-t${ti}-max`">Tổng chi tiêu tối đa</label>
                        <x-credit-card.money-input id-expr="`cc-t${ti}-max`" expr="tier.max_total_spend"
                            disabled-expr="{{ $p }}viewMode"
                            class="mt-1 block w-full rounded-xl border-gray-300 text-sm shadow-sm focus:border-emerald-500 focus:ring-emerald-500 disabled:bg-gray-50 disabled:text-gray-500" />
                        <p class="mt-1 text-xs text-gray-500">Mức chi tiêu cao nhất thuộc bậc này. Để trống nếu không giới hạn.</p>
                    </div>
                    <div class="min-w-0">
                        <label class="block text-sm font-medium text-gray-700" :for="`cc-t${ti}-cap`">Hoàn tiền tối đa của bậc / kỳ</label>
                        <x-credit-card.money-input id-expr="`cc-t${ti}-cap`" expr="tier.max_cashback_per_period"
                            disabled-expr="{{ $p }}viewMode"
                            class="mt-1 block w-full rounded-xl border-gray-300 text-sm shadow-sm focus:border-emerald-500 focus:ring-emerald-500 disabled:bg-gray-50 disabled:text-gray-500" />
                        <p class="mt-1 text-xs text-gray-500">Tổng số tiền hoàn tối đa của bậc này trong một kỳ. Để trống nếu không giới hạn.</p>
                    </div>
                </div>

                <label class="flex items-start gap-2 text-sm">
                    <input type="checkbox" x-model="tier.use_transaction_caps" :disabled="{{ $p }}viewMode"
                           @change="{{ $p }}onTransactionCapsToggle(tier)"
                           class="mt-0.5 rounded border-gray-300 text-emerald-600 focus:ring-emerald-500 disabled:bg-gray-50">
                    <span>
                        <span class="font-medium text-gray-700">Giới hạn hoàn tiền theo giá trị giao dịch</span>
                        <span class="block text-xs text-gray-500">Bật để giới hạn hoàn tiền MỖI GIAO DỊCH trong bậc này theo
                        giá trị giao dịch. Khi giao dịch khớp một khoảng, cap của khoảng đó
                        <strong>thay thế</strong> “Hoàn tối đa / giao dịch” của mọi quy tắc trong bậc.</span>
                    </span>
                </label>

                <template x-if="tier.use_transaction_caps">
                    <div class="rounded-xl border border-emerald-100 bg-emerald-50/40 p-3 space-y-2">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <p class="text-xs font-semibold text-emerald-700">Điều kiện theo giá trị giao dịch</p>
                            <button type="button" @click="{{ $p }}addTransactionCap(tier)" x-show="!{{ $p }}viewMode"
                                    class="rounded-lg bg-white px-2.5 py-1 text-xs font-semibold text-emerald-700 border border-emerald-200 hover:bg-emerald-50">
                                + Thêm khoảng
                            </button>
                        </div>

                        <template x-for="(cap, ci) in tier.transaction_caps" :key="ci">
                            <div class="grid gap-2 grid-cols-1 sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_minmax(0,1fr)_auto] sm:items-end">
                                <div class="min-w-0">
                                    <label class="block text-xs font-medium text-gray-600" :for="`cc-t${ti}-tc${ci}-min`">Từ</label>
                                    <x-credit-card.money-input id-expr="`cc-t${ti}-tc${ci}-min`" expr="cap.min_transaction_amount"
                                        disabled-expr="{{ $p }}viewMode"
                                        class="mt-1 block w-full rounded-xl border-gray-300 text-sm shadow-sm focus:border-emerald-500 focus:ring-emerald-500 disabled:bg-gray-50 disabled:text-gray-500" />
                                </div>
                                <div class="min-w-0">
                                    <label class="block text-xs font-medium text-gray-600" :for="`cc-t${ti}-tc${ci}-max`">Đến</label>
                                    <x-credit-card.money-input id-expr="`cc-t${ti}-tc${ci}-max`" expr="cap.max_transaction_amount"
                                        disabled-expr="{{ $p }}viewMode" placeholder="Không giới hạn"
                                        class="mt-1 block w-full rounded-xl border-gray-300 text-sm shadow-sm focus:border-emerald-500 focus:ring-emerald-500 disabled:bg-gray-50 disabled:text-gray-500" />
                                </div>
                                <div class="min-w-0">
                                    <label class="block text-xs font-medium text-gray-600" :for="`cc-t${ti}-tc${ci}-cap`">Hoàn tối đa / giao dịch</label>
                                    <x-credit-card.money-input id-expr="`cc-t${ti}-tc${ci}-cap`" expr="cap.max_cashback_per_transaction"
                                        disabled-expr="{{ $p }}viewMode"
                                        class="mt-1 block w-full rounded-xl border-gray-300 text-sm shadow-sm focus:border-emerald-500 focus:ring-emerald-500 disabled:bg-gray-50 disabled:text-gray-500" />
                                </div>
                                <button type="button" @click="{{ $p }}removeTransactionCap(tier, ci)" x-show="!{{ $p }}viewMode"
                                        class="rounded-lg bg-white px-2.5 py-1.5 text-xs font-semibold text-rose-600 border border-rose-200 hover:bg-rose-50 sm:mb-0.5">
                                    Xoá
                                </button>
                            </div>
                        </template>

                        <p class="text-xs text-gray-500">
                            Áp dụng cho <strong>mọi quy tắc</strong> trong bậc. Giá trị giao dịch <strong>từ “Từ” đến “Đến”</strong>
                            (bao gồm cả hai đầu) sẽ nhận tối đa mức hoàn của khoảng đó. Để trống “Đến” nghĩa là không giới hạn trên.
                            Các khoảng trong cùng một bậc <strong>không được chồng lấn hoặc trùng nhau</strong>.
                        </p>
                    </div>
                </template>

                <div class="space-y-3">
                    <template x-for="(rule, ri) in tier.rules" :key="ri">
                        {{-- Form Thẻ: rule đang tắt (danh mục tự chọn chưa chọn) không hiện; vẫn nằm trong state/payload. --}}
                        <div class="rounded-xl border border-gray-100 bg-gray-50/50 p-3 sm:p-4 space-y-3"
                             @if ($hosted) x-show="rule.is_enabled !== false" @endif>
                            <div class="flex items-center justify-between gap-2">
                                <p class="text-xs font-semibold text-gray-500 uppercase tracking-wide">
                                    Quy tắc <span x-text="ri + 1"></span>
                                    <span x-show="rule.target_scope === 'other'"
                                          class="ml-1 rounded bg-sky-100 px-1.5 py-0.5 text-[10px] font-semibold text-sky-700 normal-case">
                                        📦 Các danh mục còn lại
                                    </span>
                                    <span x-show="rule.target_scope === 'combo'"
                                          class="ml-1 rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-semibold text-amber-700 normal-case">
                                        🍱 <span x-text="{{ $p }}comboLabel(rule.combo_id)"></span>
                                    </span>
                                </p>
                                <button type="button" @click="{{ $p }}removeRule(tier, ri)" x-show="!{{ $p }}viewMode"
                                        class="rounded-lg bg-white px-2.5 py-1 text-xs font-semibold text-rose-600 border border-rose-200 hover:bg-rose-50">
                                    Xoá
                                </button>
                            </div>

                            <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                                {{-- "Phạm vi danh mục" = 3 TRẠNG THÁI target của rule.
                                     Ưu tiên: danh mục cụ thể > combo > danh mục còn lại. --}}
                                <div class="min-w-0">
                                    <label class="block text-sm font-medium text-gray-700" :for="`cc-r${ti}-${ri}-scope`">Phạm vi danh mục</label>
                                    <select :id="`cc-r${ti}-${ri}-scope`" x-model="rule.target_scope" @change="{{ $p }}onTargetScopeChange(tier, rule)" :disabled="{{ $p }}viewMode"
                                            class="mt-1 block w-full min-h-[44px] rounded-xl border-gray-300 text-sm shadow-sm focus:border-emerald-500 focus:ring-emerald-500 disabled:bg-gray-50 disabled:text-gray-500">
                                        <option value="category">Danh mục cụ thể</option>
                                        <option value="combo">🍱 Combo danh mục</option>
                                        <option value="other">📦 Danh mục còn lại</option>
                                    </select>
                                </div>
                                <div class="min-w-0" x-show="rule.target_scope === 'category'">
                                    <label class="block text-sm font-medium text-gray-700" :for="`cc-r${ti}-${ri}-cat`">Danh mục</label>
                                    <select :id="`cc-r${ti}-${ri}-cat`" x-model="rule.category_id" :disabled="{{ $p }}viewMode"
                                            x-init="$nextTick(() => { $el.value = rule.category_id ?? ''; })"
                                            class="mt-1 block w-full min-h-[44px] rounded-xl border-gray-300 text-sm shadow-sm focus:border-emerald-500 focus:ring-emerald-500 disabled:bg-gray-50 disabled:text-gray-500">
                                        <option value="">— Chọn danh mục —</option>
                                        <template x-for="cat in {{ $p }}categories" :key="cat.id">
                                            <option :value="cat.id" x-text="cat.name"></option>
                                        </template>
                                    </select>
                                </div>
                                <div class="min-w-0" x-show="rule.target_scope === 'combo'" x-cloak>
                                    <label class="block text-sm font-medium text-gray-700" :for="`cc-r${ti}-${ri}-combo`">Combo</label>
                                    <select :id="`cc-r${ti}-${ri}-combo`" x-model="rule.combo_id" :disabled="{{ $p }}viewMode"
                                            x-init="$nextTick(() => { $el.value = rule.combo_id ?? ''; })"
                                            class="mt-1 block w-full min-h-[44px] rounded-xl border-gray-300 text-sm shadow-sm focus:border-emerald-500 focus:ring-emerald-500 disabled:bg-gray-50 disabled:text-gray-500">
                                        <option value="">— Chọn combo —</option>
                                        <template x-for="combo in {{ $p }}combos" :key="combo.id">
                                            <option :value="combo.id"
                                                    x-text="combo.name + ' (' + combo.category_count + ' danh mục)'"></option>
                                        </template>
                                    </select>
                                    <p class="mt-1 text-xs text-gray-500">
                                        Một quy tắc trỏ tới combo sẽ tính hoàn trên <strong>tổng</strong> chi tiêu của
                                        mọi danh mục trong combo. Danh mục có quy tắc riêng sẽ thắng (ưu tiên
                                        danh mục &gt; combo &gt; mặc định).
                                    </p>
                                </div>
                                <div class="min-w-0 sm:col-span-1" x-show="rule.target_scope === 'other'">
                                    <label class="block text-sm font-medium text-gray-700">&nbsp;</label>
                                    <p class="mt-1 text-xs text-gray-500 leading-relaxed">
                                        Quy tắc mặc định áp cho mọi danh mục chưa có quy tắc cụ thể
                                        trong bậc này. Mỗi bậc chỉ có <strong>một</strong> quy tắc này.
                                    </p>
                                </div>
                                <div class="min-w-0">
                                    <label class="block text-sm font-medium text-gray-700" :for="`cc-r${ti}-${ri}-pct`">Hoàn tiền (%)</label>
                                    <input :id="`cc-r${ti}-${ri}-pct`" type="number" min="0" max="100" step="0.001" x-model="rule.cashback_percent" :disabled="{{ $p }}viewMode"
                                           class="mt-1 block w-full rounded-xl border-gray-300 text-sm shadow-sm focus:border-emerald-500 focus:ring-emerald-500 disabled:bg-gray-50 disabled:text-gray-500">
                                </div>
                                <div class="min-w-0">
                                    <label class="block text-sm font-medium text-gray-700" :for="`cc-r${ti}-${ri}-min-tx`">Giao dịch tối thiểu</label>
                                    <x-credit-card.money-input id-expr="`cc-r${ti}-${ri}-min-tx`" expr="rule.min_transaction_amount"
                                        disabled-expr="{{ $p }}viewMode"
                                        class="mt-1 block w-full rounded-xl border-gray-300 text-sm shadow-sm focus:border-emerald-500 focus:ring-emerald-500 disabled:bg-gray-50 disabled:text-gray-500" />
                                    <p class="mt-1 text-xs text-gray-500">Chỉ hoàn cho giao dịch từ số tiền này. Để trống = mọi giao dịch.</p>
                                </div>
                                <div class="min-w-0">
                                    <label class="block text-sm font-medium text-gray-700" :for="`cc-r${ti}-${ri}-cap-tx`">Hoàn tối đa / giao dịch</label>
                                    <x-credit-card.money-input id-expr="`cc-r${ti}-${ri}-cap-tx`" expr="rule.max_cashback_per_transaction"
                                        disabled-expr="{{ $p }}viewMode"
                                        class="mt-1 block w-full rounded-xl border-gray-300 text-sm shadow-sm focus:border-emerald-500 focus:ring-emerald-500 disabled:bg-gray-50 disabled:text-gray-500" />
                                    <p class="mt-1 text-xs text-gray-500">Số tiền hoàn cao nhất cho một giao dịch.</p>
                                </div>
                                <div class="min-w-0">
                                    <label class="block text-sm font-medium text-gray-700" :for="`cc-r${ti}-${ri}-cap-cat`">Hoàn tối đa / danh mục</label>
                                    <x-credit-card.money-input id-expr="`cc-r${ti}-${ri}-cap-cat`" expr="rule.max_cashback_per_category_per_period"
                                        disabled-expr="{{ $p }}viewMode"
                                        class="mt-1 block w-full rounded-xl border-gray-300 text-sm shadow-sm focus:border-emerald-500 focus:ring-emerald-500 disabled:bg-gray-50 disabled:text-gray-500" />
                                    <p class="mt-1 text-xs text-gray-500">Tổng số tiền hoàn cao nhất của danh mục trong một kỳ sao kê.</p>
                                </div>
                            </div>

                            <label class="flex items-start gap-2 text-sm">
                                <input type="checkbox" x-model="rule.counts_toward_tier_cap" :disabled="{{ $p }}viewMode"
                                       class="mt-0.5 rounded border-gray-300 text-emerald-600 focus:ring-emerald-500 disabled:bg-gray-50">
                                <span>
                                    <span class="font-medium text-gray-700">Tính vào giới hạn hoàn tiền của bậc</span>
                                    <span class="block text-xs text-gray-500">Bật nếu hoàn tiền của quy tắc này tiêu tốn trần
                                    “Hoàn tiền tối đa của bậc / kỳ”.</span>
                                </span>
                            </label>

                            {{-- "Tính hạn mức chi tiêu còn lại" — KHÁC hẳn cờ trên:
                                 - cờ trên là cấu hình ENGINE (cap bậc), engine đọc;
                                 - cờ này là cấu hình QUOTA, chỉ dùng để báo "còn chi
                                   thêm được bao nhiêu" ở Tổng quan.
                                 Fallback không có mục tiêu chi tiêu cụ thể nên ẩn, và
                                 state ép false để không bao giờ gửi tick lên fallback. --}}
                            <template x-if="rule.target_scope !== 'other'">
                                <label class="flex items-start gap-2 text-sm rounded-xl bg-white/70 p-2.5 border border-gray-100">
                                    <input type="checkbox" x-model="rule.is_quota_category" :disabled="{{ $p }}viewMode"
                                           class="mt-0.5 h-5 w-5 shrink-0 rounded border-gray-300 text-emerald-600 focus:ring-emerald-500 disabled:bg-gray-50">
                                    <span class="min-w-0">
                                        <span class="font-medium text-gray-700">Tính hạn mức chi tiêu còn lại</span>
                                        <span class="block text-xs text-gray-500">Dùng danh mục này để tính số tiền bạn còn có thể chi thêm
                                        để nhận tối đa hoàn tiền.</span>
                                    </span>
                                </label>
                            </template>
                        </div>
                    </template>

                    <div x-show="tier.rules.length === 0"
                         class="rounded-xl bg-white border border-dashed border-gray-300 p-4 text-center text-xs text-gray-400">
                        Bậc này chưa có quy tắc nào.
                    </div>
                </div>

                <button type="button" @click="{{ $p }}addRule(tier)" x-show="!{{ $p }}viewMode"
                        class="rounded-lg bg-white px-3 py-1.5 text-xs font-semibold text-emerald-700 border border-emerald-200 hover:bg-emerald-50">
                    + Thêm quy tắc cashback
                </button>

                <p class="text-xs text-gray-500">
                    “Tính hạn mức chi tiêu còn lại” tick được ở <strong>nhiều bậc</strong>: mỗi thẻ hiện hạn mức theo các
                    quy tắc được tick của bậc ứng với mục tiêu chi tiêu (hoặc chi tiêu thực tế) của thẻ.
                </p>
            </div>
        </template>

        <div x-show="{{ $p }}tiers.length === 0"
             class="rounded-2xl bg-gray-50 border border-dashed border-gray-300 p-4 text-sm text-gray-500">
            Chưa có bậc chi tiêu nào. Bấm "+ Thêm bậc chi tiêu" để bắt đầu.
        </div>
    </div>

    {{-- ═══ ĐIỀU KIỆN HOÀN TIỀN ĐẶC BIỆT ═══
         Hiểu đúng cụm này: đây KHÔNG phải "điều kiện để tính hoàn" thông thường
         (bậc/rulee đã làm việc đó), mà là GATE cả kỳ sao kê: thẻ phải đạt TẤT CẢ
         các điều kiện (AND) đo trên CHI TIÊU THỰC TẾ của kỳ thì kỳ đó mới được
         hoàn tiền — chưa đạt là mọi giao dịch kỳ bị đánh REASON_QUALIFICATION_NOT_MET.

         - Trang quản trị: chính sách tự soạn bộ điều kiện (danh mục system).
         - Form Thẻ (hosted): là DROPDOWN chọn mẫu hệ thống đang bật ("Không sử dụng"
           / mẫu), chọn mẫu xong thì làm việc trên BẢN CLONE đang sửa (mẫu gốc không
           đổi); sửa thoải mái rồi payload gửi cả bộ điều kiện hoàn chỉnh.

         Payload (chung quy ước khoá): màn quản trị LUÔN gửi `spend_qualification`
         (null = không có); form Thẻ chỉ gửi khi người dùng chủ động đụng vào
         (`qualification_touched`) — vắng khoá = tầng clone giữ nguyên bản đang chạy. --}}
    @if ($showSpendQualification)
    <div class="bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden">
        <header class="px-4 sm:px-5 py-3.5 border-b border-gray-100">
            <h3 class="font-semibold text-gray-800 text-sm">Điều kiện hoàn tiền đặc biệt</h3>
            <p class="text-xs text-gray-500 mt-0.5">
                Điều kiện chung gộp bằng <b>AND</b>. Để được hoàn tiền, chi tiêu <b>thực tế</b> của kỳ sao kê
                phải đạt đủ các điều kiện này (không phải tiền hoàn, không phải hạn mức).
                <span x-show="{{ $p }}categoryThresholds().length > 0">Mốc chi tiêu theo danh mục (bên dưới) chỉ áp cho từng danh mục.</span>
            </p>
        </header>

        @if (count($spendQualificationTemplates) > 0)
        <div class="px-4 sm:px-5 py-3 border-b border-gray-100" x-show="!{{ $p }}viewMode">
            <label class="block text-sm font-medium text-gray-700" for="cc-sq-source">Nguồn</label>
            <select id="cc-sq-source" x-model="{{ $p }}qualification_source"
                    @change="{{ $p }}pickQualificationSource()"
                    :disabled="{{ $p }}viewMode"
                    data-testid="spend-qualification-source"
                    class="mt-1 block w-full min-h-[44px] rounded-xl border-gray-300 text-sm shadow-sm focus:border-emerald-500 focus:ring-emerald-500 disabled:bg-gray-50 disabled:text-gray-500">
                <option value="">Không sử dụng</option>
                <template x-for="t in {{ $p }}spendQualificationTemplates" :key="t.id">
                    <option :value="t.id" x-text="t.name"></option>
                </template>
                <option value="existing" x-show="{{ $p }}hasExistingSpendQualification"
                        x-cloak>Giữ nguyên điều kiện đang có</option>
            </select>
            <p class="mt-1 text-xs text-gray-500">
                Chọn mẫu sẽ <b>sao chép điều kiện</b> vào chính sách thẻ để bạn chỉnh riêng; mẫu gốc không đổi.
            </p>
        </div>
        @endif

        <template x-if="{{ $p }}spend_qualification == null">
            <div class="px-4 sm:px-5 py-6 text-center">
                <p class="text-sm text-gray-500"
                   x-text="{{ $p }}categoryThresholds().length > 0 ? 'Không có điều kiện chung cho cả kỳ.' : 'Không sử dụng điều kiện hoàn tiền đặc biệt.'"></p>
            </div>
        </template>

        <template x-if="{{ $p }}spend_qualification != null">
            <div>
                <ul class="divide-y divide-gray-100">
                    <template x-for="(sqCondition, sqi) in {{ $p }}spend_qualification.conditions" :key="sqi">
                        <li class="px-4 sm:px-5 py-4 space-y-3">
                            <div class="flex items-center justify-between gap-3">
                                <div class="flex items-center gap-2 min-w-0">
                                    <span class="shrink-0 inline-flex items-center justify-center w-7 h-7 rounded-full bg-purple-50 text-purple-700 text-xs font-semibold"
                                          x-text="sqi + 1"></span>
                                    <span class="text-xs text-gray-400" x-text="sqCondition.type === 'other'
                                        ? 'Lĩnh vực khác (tổng cả kỳ trừ danh mục loại)' : 'Danh mục cụ thể'"></span>
                                </div>
                                <button type="button" @click="{{ $p }}removeSpendCondition(sqi)" x-show="!{{ $p }}viewMode"
                                        class="shrink-0 inline-flex items-center justify-center w-11 h-11 rounded-lg text-gray-400 hover:bg-rose-50 hover:text-rose-600"
                                        aria-label="Xoá điều kiện đặc biệt">
                                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/>
                                    </svg>
                                </button>
                            </div>

                            <template x-if="sqCondition.type === 'category'">
                                <div>
                                    <label class="block text-sm font-medium text-gray-700">Danh mục</label>
                                    <select x-model="sqCondition.category_id" :disabled="{{ $p }}viewMode"
                                            class="mt-1 block w-full min-h-[44px] rounded-xl border-gray-300 text-sm shadow-sm focus:border-emerald-500 focus:ring-emerald-500 disabled:bg-gray-50 disabled:text-gray-500">
                                        <option value="">— Chọn danh mục —</option>
                                        <template x-for="cat in {{ $p }}spendCategories" :key="cat.id">
                                            <option :value="cat.id" x-text="cat.name"></option>
                                        </template>
                                    </select>
                                </div>
                            </template>

                            <template x-if="sqCondition.type === 'other'">
                                <div>
                                    <label class="block text-sm font-medium text-gray-700">
                                        Loại trừ danh mục <span class="font-normal text-gray-400">(bỏ trống = tính trên tổng chi tiêu cả kỳ)</span>
                                    </label>
                                    <div class="mt-1 flex flex-wrap gap-1.5">
                                        <template x-for="cat in {{ $p }}spendCategories" :key="cat.id">
                                            <button type="button" :disabled="{{ $p }}viewMode"
                                                    @click="{{ $p }}toggleSpendExcluded(sqCondition, cat.id)"
                                                    :class="sqCondition.excluded_category_ids.includes(cat.id)
                                                        ? 'bg-purple-600 text-white border-purple-600'
                                                        : 'bg-white text-gray-600 border-gray-200 hover:border-purple-300'"
                                                    class="inline-flex items-center px-3 h-9 rounded-full border text-xs font-medium transition-colors disabled:opacity-40"
                                                    x-text="cat.name"></button>
                                        </template>
                                    </div>
                                </div>
                            </template>

                            <div>
                                <label class="block text-sm font-medium text-gray-700">
                                    Chi tiêu tối thiểu trong kỳ <span class="text-rose-500">*</span>
                                </label>
                                <div class="relative mt-1">
                                    <x-credit-card.money-input expr="sqCondition.min_spend"
                                        disabled-expr="{{ $p }}viewMode"
                                        class="block w-full rounded-xl border-gray-300 text-sm shadow-sm focus:border-emerald-500 focus:ring-emerald-500 disabled:bg-gray-50 disabled:text-gray-500" />
                                </div>
                            </div>
                        </li>
                    </template>
                </ul>

                <div class="px-4 sm:px-5 py-3 border-t border-gray-100 flex flex-wrap gap-2" x-show="!{{ $p }}viewMode">
                    <button type="button" @click="{{ $p }}addSpendCategory()"
                            class="inline-flex items-center justify-center h-11 px-3.5 rounded-xl border border-dashed border-purple-300 text-purple-700 text-xs font-semibold hover:bg-purple-50">
                        ＋ Thêm điều kiện danh mục
                    </button>
                    <button type="button" @click="{{ $p }}addSpendOther()" :disabled="{{ $p }}hasSpendOther"
                            class="inline-flex items-center justify-center h-11 px-3.5 rounded-xl border border-dashed border-purple-300 text-purple-700 text-xs font-semibold hover:bg-purple-50 disabled:opacity-40 disabled:cursor-not-allowed">
                        ＋ Thêm "Lĩnh vực khác"
                    </button>
                </div>
            </div>
        </template>

        {{-- ═══ MỐC CHI TIÊU THEO DANH MỤC ═══ (26/11/2026)
             Hiện `spend_from`/`spend_to` của từng quy tắc (vd. MB JCB Platinum: Shopee 10% khi
             chi Shopee từ 2tr). KHÔNG phải gate AND: mốc chỉ quyết định quy tắc của chính danh
             mục đó. Ô nhập ghi thẳng vào quy tắc ⇒ payload/engine không đổi. --}}
        <div class="border-t border-gray-100" data-testid="category-thresholds"
             x-show="{{ $p }}categoryThresholds().length > 0 || (!{{ $p }}viewMode && {{ $p }}thresholdCandidates().length > 0)">
            <div class="px-4 sm:px-5 pt-4 pb-1">
                <h4 class="text-sm font-semibold text-gray-800">Mốc chi tiêu theo danh mục</h4>
                <p class="text-xs text-gray-500 mt-0.5">
                    Mỗi mốc chỉ quyết định mức hoàn của chính danh mục đó (đo trên tổng chi danh mục trong kỳ);
                    các danh mục khác <b>không</b> bị ảnh hưởng.
                </p>
            </div>

            <ul class="divide-y divide-gray-100">
                <template x-for="th in {{ $p }}categoryThresholds()" :key="th.key">
                    <li class="px-4 sm:px-5 py-3 space-y-3">
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <p class="text-sm font-medium text-gray-800 break-words">
                                    <span x-text="{{ $p }}thresholdRuleLabel(th.rule)"></span>
                                    <span class="whitespace-nowrap font-semibold text-emerald-700"
                                          x-text="'hoàn ' + ({{ $p }}num(th.rule.cashback_percent) ?? 0) + '%'"></span>
                                    <span class="whitespace-nowrap text-xs font-normal text-gray-400" x-show="{{ $p }}tiers.length > 1"
                                          x-text="'· ' + (th.tier.name || ('Bậc ' + (th.ti + 1)))"></span>
                                </p>
                                <p class="mt-0.5 text-xs text-gray-600 break-words"
                                   x-text="{{ $p }}thresholdText(th.rule) ? 'Áp dụng khi ' + {{ $p }}thresholdText(th.rule) + '.' : 'Nhập mốc chi tiêu bên dưới.'"></p>
                            </div>
                            <button type="button" @click="{{ $p }}removeCategoryThreshold(th.rule)" x-show="!{{ $p }}viewMode"
                                    class="shrink-0 inline-flex items-center justify-center w-11 h-11 rounded-lg text-gray-400 hover:bg-rose-50 hover:text-rose-600"
                                    aria-label="Bỏ mốc chi tiêu của danh mục">
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/>
                                </svg>
                            </button>
                        </div>
                        <div class="grid gap-3 sm:grid-cols-2" x-show="!{{ $p }}viewMode">
                            <div class="min-w-0">
                                <label class="block text-sm font-medium text-gray-700">Chi danh mục trong kỳ từ</label>
                                <x-credit-card.money-input expr="th.rule.spend_from"
                                    disabled-expr="{{ $p }}viewMode"
                                    class="mt-1 block w-full rounded-xl border-gray-300 text-sm shadow-sm focus:border-emerald-500 focus:ring-emerald-500 disabled:bg-gray-50 disabled:text-gray-500" />
                            </div>
                            <div class="min-w-0">
                                <label class="block text-sm font-medium text-gray-700">Đến dưới <span class="font-normal text-gray-400">(trống = không giới hạn)</span></label>
                                <x-credit-card.money-input expr="th.rule.spend_to" placeholder="Không giới hạn"
                                    disabled-expr="{{ $p }}viewMode"
                                    class="mt-1 block w-full rounded-xl border-gray-300 text-sm shadow-sm focus:border-emerald-500 focus:ring-emerald-500 disabled:bg-gray-50 disabled:text-gray-500" />
                            </div>
                        </div>
                    </li>
                </template>
            </ul>

            <div class="px-4 sm:px-5 py-3 border-t border-gray-100 flex flex-col gap-2 sm:flex-row sm:items-center"
                 x-show="!{{ $p }}viewMode && {{ $p }}thresholdCandidates().length > 0">
                <select x-model="{{ $p }}thresholdPick" aria-label="Chọn quy tắc để thêm mốc chi tiêu"
                        class="block w-full sm:max-w-xs min-h-[44px] rounded-xl border-gray-300 text-sm shadow-sm focus:border-emerald-500 focus:ring-emerald-500">
                    <option value="">— Chọn quy tắc —</option>
                    <template x-for="c in {{ $p }}thresholdCandidates()" :key="c.key">
                        <option :value="c.key" x-text="c.label"></option>
                    </template>
                </select>
                <button type="button" @click="{{ $p }}addCategoryThreshold()" :disabled="{{ $p }}thresholdPick === ''"
                        class="inline-flex items-center justify-center h-11 px-3.5 rounded-xl border border-dashed border-emerald-300 text-emerald-700 text-xs font-semibold hover:bg-emerald-50 disabled:opacity-40 disabled:cursor-not-allowed">
                    ＋ Thêm mốc chi tiêu theo danh mục
                </button>
            </div>
        </div>
    </div>
    @endif

    {{-- Hành động. Ở chế độ HOSTED (form thẻ) KHÔNG có: nút "Lưu thẻ" của form
         cha là nút lưu duy nhất, tránh hai nút cùng ghi một chính sách. --}}
    @if (! $viewMode && ! $hosted)
    <template x-if="updateEndpoint">
        <div class="flex flex-col gap-2 sm:flex-row">
            <button type="button" @click="{{ $p }}submit('current')" :disabled="{{ $p }}busy"
                    class="rounded-xl bg-emerald-600 px-4 py-2.5 min-h-[44px] text-sm font-semibold text-white hover:bg-emerald-700 disabled:opacity-50 w-full sm:w-auto">
                Lưu lại
            </button>
            <button type="button" @click="{{ $p }}submit('new')" :disabled="{{ $p }}busy"
                    class="rounded-xl bg-white px-4 py-2.5 min-h-[44px] text-sm font-semibold text-gray-700 border border-gray-300 hover:bg-gray-50 w-full sm:w-auto">
                Lưu phiên bản mới
            </button>
            <a href="{{ $redirectUrl ?? route('admin.credit-card-policies.index') }}"
               class="rounded-xl bg-white px-4 py-2.5 min-h-[44px] text-sm font-semibold text-gray-700 border border-gray-300 hover:bg-gray-50 text-center w-full sm:w-auto">
                Hủy
            </a>
        </div>
    </template>
    <template x-if="!updateEndpoint">
        <div class="flex flex-col gap-2 sm:flex-row">
            <button type="button" @click="{{ $p }}submit('new')" :disabled="{{ $p }}busy"
                    class="rounded-xl bg-emerald-600 px-4 py-2.5 min-h-[44px] text-sm font-semibold text-white hover:bg-emerald-700 disabled:opacity-50 w-full sm:w-auto">
                {{ $submitLabel }}
            </button>
            <a href="{{ $redirectUrl ?? route('admin.credit-card-policies.index') }}"
               class="rounded-xl bg-white px-4 py-2.5 min-h-[44px] text-sm font-semibold text-gray-700 border border-gray-300 hover:bg-gray-50 text-center w-full sm:w-auto">
                Hủy
            </a>
        </div>
    </template>
    @endif
</div>

@push('scripts')
@once
    @include('credit-card.partials.money-js')
@endonce
<script>
    /**
     * Suy "Phạm vi danh mục" (giá trị của select) từ dữ liệu rule server trả về.
     * Presenter xuất `scope_type` + `target_type`; rule cũ chỉ có `category_id` thì
     * suy tiếp từ `combo_id` để không mất nhãn.
     *
     * BẤT BIẾN TARGET: rule COMBO vẫn mang `scope_type = category` (xem
     * `ValidatesRuleTargets`), nên combo KHÔNG nhận diện được qua `scope_type` —
     * phải nhìn `combo_id`. `scope_type` chỉ phân biệt "còn lại" với "có điều kiện".
     */
    function ruleTargetScope(rule) {
        if ((rule.scope_type ?? 'category') === 'other') {
            return 'other';
        }

        const kind = rule.target_type ?? ((rule.combo_id ?? null) !== null ? 'combo' : 'category');

        return kind === 'combo' ? 'combo' : 'category';
    }

    /**
     * Chuẩn hoá điều kiện hoàn tiền đặc biệt từ presenter (version/blueprint/mẫu)
     * về hình dạng state của editor. `null` nếu không có điều kiện.
     */
    function ccNormalizeSpendQualification(value) {
        if (!value || !Array.isArray(value.conditions)) return null;

        return {
            conditions: value.conditions.map((condition) => ({
                type: condition.type,
                category_id: condition.category_id ?? null,
                min_spend: condition.min_spend ?? '',
                note: condition.note ?? null,
                excluded_category_ids: Array.isArray(condition.excluded_category_ids)
                    ? condition.excluded_category_ids.map(Number)
                    : [],
            })),
            source_template_id: value.source_template_id ?? null,
            // Tên/ghi chú của bộ điều kiện: không có ô nhập nhưng phải mang theo khi lưu,
            // server ghi đè cả hai (vắng = xoá).
            name: value.name ?? null,
            note: value.note ?? null,
        };
    }

    /**
     * STATE + PAYLOAD CỦA POLICY EDITOR — nguồn sự thật DUY NHẤT cho mọi màn hình.
     *
     * Tách riêng khỏi `systemPolicyEditor()` vì form Thẻ cần đúng phần này mà KHÔNG
     * có nút lưu/endpoint riêng: nó gọi thẳng `policyEditorState()` để dựng state
     * ngay trong component cha, rồi render lại CHÍNH partial này ở chế độ hosted.
     * Nhờ vậy không tồn tại hai bộ chuyển đổi payload — sửa bug ở đây là sửa cả hai
     * nơi.
     *
     * @param initial    array  metadata + tiers từ presenter
     * @param categories array  danh mục user được chọn
     * @param combos     array  combo user được chọn (kèm `category_count`)
     * @param viewMode   bool   khoá toàn bộ ô nhập
     * @param spendQualificationTemplates array  mẫu điều kiện hệ thống (form Thẻ)
     */
    window.policyEditorState = function (initial, categories, combos, viewMode, spendQualificationTemplates) {
        const spendQualificationTpl = spendQualificationTemplates ?? [];

        const initialQualification = ccNormalizeSpendQualification(initial.spend_qualification ?? null);

        const initialQualificationSource = (function () {
            if (!initialQualification) return '';
            if (initialQualification.conditions.length === 0) return '';

            const sourceId = initialQualification.source_template_id;
            if (sourceId !== null && spendQualificationTpl.some((t) => Number(t.id) === Number(sourceId))) {
                return String(sourceId);
            }

            return 'existing';
        })();

        return {
            viewMode: viewMode ?? false,
            meta: {
                name: initial.name ?? '',
                description: initial.description ?? '',
                effective_from: initial.effective_from ?? '',
                status: initial.status ?? 'published',
                // Vạch Min của VERSION (khác `tiers[].min_total_spend` là ngưỡng bậc).
                // `null` = MÀN CHA KHÔNG QUẢN LÝ field này (form Thẻ gọi
                // `policyEditorState()` mà không truyền key) ⇒ `versionConfig()` KHÔNG
                // gửi khoá, nên form Thẻ giữ nguyên hành vi cũ. Màn có ô nhập (trang
                // quản trị) luôn hydrate từ `initial.min_total_spend` nên không rơi
                // vào nhánh này. Ô trống khi đã mở editor ⇒ `''` ⇒ `num()` ra null.
                min_total_spend: initial.min_total_spend ?? null,
            },
            // Cấu trúc canonical `tiers[].rules` được giữ NGUYÊN từ presenter vet qua editor.
            // Giữ cả `id` của tier/rule để "Lưu lại" (PATCH) cập nhật in-place đúng dòng.
            tiers: Array.isArray(initial.tiers)
                ? JSON.parse(JSON.stringify(initial.tiers)).map((tier) => {
                    const tierCaps = Array.isArray(tier.transaction_caps) ? tier.transaction_caps : [];

                    return {
                        id: tier.id ?? null,
                        name: tier.name ?? '',
                        sort_order: tier.sort_order ?? 0,
                        min_total_spend: tier.min_total_spend ?? 0,
                        max_total_spend: tier.max_total_spend ?? '',
                        max_cashback_per_period: tier.max_cashback_per_period ?? '',
                        use_transaction_caps: tierCaps.length > 0,
                        transaction_caps: tierCaps.map((cap) => ({
                            min_transaction_amount: cap.min_transaction_amount ?? 0,
                            max_transaction_amount: cap.max_transaction_amount ?? '',
                            max_cashback_per_transaction: cap.max_cashback_per_transaction ?? '',
                        })),
                        rules: (tier.rules ?? []).map((rule) => ({
                            id: rule.id ?? null,
                            // "Phạm vi danh mục" gộp cả 3 trạng thái target nên là nguồn
                            // sự thật duy nhất: presenter xuất `scope_type` + `target_type`,
                            // rule cũ chỉ có `category_id` vẫn mặc định "Danh mục cụ thể".
                            target_scope: ruleTargetScope(rule),
                            counts_toward_tier_cap: rule.scope_type === 'other'
                                ? (rule.counts_toward_tier_cap ?? false)
                                : (rule.counts_toward_tier_cap ?? true),
                            is_quota_category: rule.is_quota_category === true,
                            category_id: rule.category_id ?? '',
                            combo_id: rule.combo_id ?? '',
                            name: rule.name ?? null,
                            // Không có ô nhập cho các cờ dưới đây trong UI, nhưng BẮT BUỘC
                            // phải mang qua payload: lưu thẻ tạo version MỚI bằng
                            // `replaceChildren()` (xoá rồi tạo lại dòng), nên thiếu chúng
                            // là mất cấu hình cũ. Mang theo ⇒ mở lại vẫn y nguyên.
                            spend_from: rule.spend_from ?? 0,
                            spend_to: rule.spend_to ?? '',
                            // Chỉ dùng cho UI: rule đang hiện trong "Mốc chi tiêu theo danh mục"
                            // (giữ hiện cả khi đang gõ dở về 0). Không gửi lên server.
                            ui_threshold: Number(rule.spend_from ?? 0) > 0
                                || (rule.spend_to !== null && rule.spend_to !== undefined && rule.spend_to !== ''),
                            is_enabled: rule.is_enabled !== false,
                            note: rule.note ?? null,
                            cashback_percent: rule.cashback_percent ?? 0,
                            max_cashback_per_transaction: rule.max_cashback_per_transaction ?? '',
                            max_cashback_per_category_per_period: rule.max_cashback_per_category_per_period ?? '',
                            min_transaction_amount: rule.min_transaction_amount ?? '',
                        })),
                    };
                })
                : [],
            categories: categories ?? [],
            combos: combos ?? [],
            busy: false,
            error: '',

            // ── Điều kiện hoàn tiền đặc biệt ──────────────────────────────────
            // Danh mục người dùng được chọn để làm điều kiện (user form: `selectableBy`,
            // admin: system active đã quy về danh mục user).
            spendCategories: categories ?? [],
            // Mẫu hệ thống đang bật (form Thẻ hiển thị dropdown nguồn; admin rỗng).
            spendQualificationTemplates: spendQualificationTpl,
            // `null` = KHÔNG sử dụng. Nếu có: `{ conditions: [...], source_template_id }`.
            // Đây là bộ điều kiện HOÀN CHỈNH sẽ gửi đi (không phải "id mẫu").
            spend_qualification: initialQualification,
            // Giá trị dropdown "Nguồn": '' | 'existing' | id-mẫu.
            qualification_source: initialQualificationSource,
            // Form Thẻ chỉ gửi khoá `spend_qualification` khi người dùng CHỦ ĐỘNG đụng vào
            // (đổi nguồn, thêm/sửa/xoá điều kiện). Vắng khoá = giữ nguyên bản đang chạy.
            qualification_touched: false,

            get hasExistingSpendQualification() {
                return this.spend_qualification !== null;
            },

            get hasSpendOther() {
                return (this.spend_qualification?.conditions ?? []).some((condition) => condition.type === 'other');
            },

            addTier() {
                this.tiers.push({
                    id: null,
                    name: '',
                    sort_order: this.tiers.length + 1,
                    min_total_spend: 0,
                    max_total_spend: '',
                    max_cashback_per_period: '',
                    use_transaction_caps: false,
                    transaction_caps: [],
                    rules: [],
                });
            },

            removeTier(idx) {
                this.tiers.splice(idx, 1);
            },

            addRule(tier) {
                tier.rules.push({
                    id: null,
                    target_scope: 'category',
                    counts_toward_tier_cap: true,
                    is_quota_category: false,
                    category_id: '',
                    combo_id: '',
                    name: null,
                    spend_from: 0,
                    spend_to: '',
                    is_enabled: true,
                    note: null,
                    cashback_percent: 0,
                    max_cashback_per_transaction: '',
                    max_cashback_per_category_per_period: '',
                    min_transaction_amount: '',
                });
            },

            addTransactionCap(tier) {
                tier.transaction_caps.push({
                    min_transaction_amount: 0,
                    max_transaction_amount: '',
                    max_cashback_per_transaction: '',
                });
            },

            removeTransactionCap(tier, idx) {
                tier.transaction_caps.splice(idx, 1);
            },

            onTransactionCapsToggle(tier) {
                if (tier.use_transaction_caps && tier.transaction_caps.length === 0) {
                    tier.transaction_caps.push({
                        min_transaction_amount: 0,
                        max_transaction_amount: '',
                        max_cashback_per_transaction: '',
                    });
                } else if (!tier.use_transaction_caps) {
                    tier.transaction_caps = [];
                }
            },

            removeRule(tier, idx) {
                const rule = tier.rules[idx];

                if (rule && rule.target_scope === 'other') {
                    this.error = "Quy tắc '📦 Danh mục còn lại' là quy tắc mặc định của mỗi bậc và không thể xóa.";
                    return;
                }

                tier.rules.splice(idx, 1);
            },

            // Đổi "Phạm vi danh mục" giữa 3 trạng thái: danh mục cụ thể | combo | còn lại.
            // Mỗi lần đổi chỉ giữ lại target của trạng thái mới để payload KHÔNG BAO GIỜ
            // mang cả `category_id` lẫn `combo_id` (server 422 khi loại trừ lẫn nhau).
            onTargetScopeChange(tier, rule) {
                if (rule.target_scope === 'other') {
                    if (tier.rules.some((other) => other !== rule && other.target_scope === 'other')) {
                        this.error = "Chỉ được có một quy tắc '📦 Danh mục còn lại' trong mỗi bậc.";
                        rule.target_scope = 'category';
                        return;
                    }

                    rule.counts_toward_tier_cap = false;
                    // Fallback không phải một danh mục cụ thể ⇒ không có hạn mức nào
                    // để tính. Ép false để payload không bao giờ mang cờ lên fallback.
                    rule.is_quota_category = false;
                    // Fallback không mang target: service ép null cả hai, editor gửi
                    // null luôn để payload không mang id mồ côi.
                    rule.category_id = '';
                    rule.combo_id = '';
                    return;
                }

                if (rule.target_scope === 'combo') {
                    rule.category_id = '';
                } else {
                    rule.combo_id = '';
                }
            },

            // Combo đã ẩn vẫn có trong danh sách để không mất nhãn rule cũ.
            comboLabel(comboId) {
                if (comboId === null || comboId === '') {
                    return 'Combo';
                }

                const found = this.combos.find((combo) => String(combo.id) === String(comboId));

                return found ? found.name : 'Combo đã ẩn';
            },

            // Nhãn danh mục cho TÓM TẮT của form Thẻ. Danh mục ẩn không nằm trong
            // danh sách chọn được nên phải nói rõ thay vì hiện tên rỗng.
            categoryLabel(categoryId) {
                if (categoryId === null || categoryId === '') {
                    return 'Danh mục';
                }

                const found = this.categories.find((category) => String(category.id) === String(categoryId));

                return found ? found.name : 'Danh mục đã ẩn';
            },

            num(value) {
                if (value === '' || value === null || value === undefined) return null;
                return Number(value);
            },

            // Id target: ô chưa chọn ⇒ null (KHÔNG phải NaN từ Number('')), để server
            // báo đúng lỗi "Vui lòng chọn..." thay vì lỗi kiểu dữ liệu.
            targetId(value) {
                if (value === '' || value === null || value === undefined) return null;
                const parsed = Number(value);

                return Number.isFinite(parsed) ? parsed : null;
            },

            // ══ MỐC CHI TIÊU THEO DANH MỤC ══
            // Là `spend_from`/`spend_to` của TỪNG quy tắc (engine đo trên tổng chi của chính
            // danh mục/combo đó trong kỳ). KHÁC điều kiện đặc biệt: không chặn danh mục khác.
            // Chỉ là cách hiển thị/nhập, số liệu vẫn nằm trong quy tắc như trước.

            thresholdRuleLabel(rule) {
                return rule.target_scope === 'combo' ? this.comboLabel(rule.combo_id) : this.categoryLabel(rule.category_id);
            },

            /** Câu mô tả mốc của một quy tắc, hoặc null nếu quy tắc không có mốc. */
            thresholdText(rule) {
                if (!rule || rule.target_scope === 'other') return null;

                const from = this.num(rule.spend_from) ?? 0;
                const to = this.num(rule.spend_to);
                if (from <= 0 && to === null) return null;

                const money = (value) => ccMoneyVnd(value);
                const range = from > 0 && to !== null
                    ? `từ ${money(from)} đến dưới ${money(to)}`
                    : (from > 0 ? `từ ${money(from)}` : `dưới ${money(to)}`);
                const what = rule.target_scope === 'combo'
                    ? `tổng chi các danh mục trong combo ${this.thresholdRuleLabel(rule)}`
                    : `chi ${this.thresholdRuleLabel(rule)}`;

                return `${what} trong kỳ ${range}`;
            },

            // Hàm thường, KHÔNG dùng getter: `systemPolicyEditor()` spread state này nên
            // getter sẽ bị chốt giá trị lúc khởi tạo.
            /** Các quy tắc đang có mốc (hoặc vừa được thêm mốc), theo thứ tự bậc → quy tắc. */
            categoryThresholds() {
                const items = [];
                this.tiers.forEach((tier, ti) => {
                    (tier.rules ?? []).forEach((rule, ri) => {
                        if (rule.target_scope === 'other' || rule.is_enabled === false) return;
                        if (!rule.ui_threshold && this.thresholdText(rule) === null) return;
                        items.push({ key: `${ti}-${ri}`, ti, tier, rule });
                    });
                });

                return items;
            },

            /** Quy tắc có thể thêm mốc: danh mục/combo đã chọn, chưa có mốc. */
            thresholdCandidates() {
                const items = [];
                this.tiers.forEach((tier, ti) => {
                    (tier.rules ?? []).forEach((rule, ri) => {
                        if (rule.target_scope === 'other' || rule.is_enabled === false || rule.ui_threshold) return;
                        if (this.thresholdText(rule) !== null) return;
                        const target = rule.target_scope === 'combo' ? rule.combo_id : rule.category_id;
                        if (target === '' || target === null || target === undefined) return;
                        items.push({ key: `${ti}-${ri}`, rule, label: this.thresholdOptionLabel(tier, ti, rule) });
                    });
                });

                return items;
            },

            thresholdOptionLabel(tier, ti, rule) {
                const prefix = this.tiers.length > 1 ? `${tier.name || 'Bậc ' + (ti + 1)} · ` : '';

                return `${prefix}${this.thresholdRuleLabel(rule)} ${this.num(rule.cashback_percent) ?? 0}%`;
            },

            thresholdPick: '',

            addCategoryThreshold() {
                const found = this.thresholdCandidates().find((item) => item.key === this.thresholdPick);
                if (!found) return;
                found.rule.ui_threshold = true;
                this.thresholdPick = '';
            },

            removeCategoryThreshold(rule) {
                rule.spend_from = 0;
                rule.spend_to = '';
                rule.ui_threshold = false;
            },

            // ══ ĐIỀU KIỆN HOÀN TIỀN ĐẶC BIỆT ══

            // Đổi nguồn trong dropdown: '' (không dùng) | 'existing' (giữ nguyên) | id mẫu.
            pickQualificationSource() {
                this.qualification_touched = true;

                if (this.qualification_source === '') {
                    this.spend_qualification = null;
                    return;
                }

                if (this.qualification_source === 'existing') {
                    return;
                }

                const template = this.spendQualificationTemplates.find((t) => String(t.id) === String(this.qualification_source));

                if (!template) {
                    this.spend_qualification = null;
                    return;
                }

                // Sao chép TẬN GỐC (deep close) điều kiện mẫu vào state — gốc không đổi.
                this.spend_qualification = ccNormalizeSpendQualification(template.spend_qualification) || { conditions: [] };
                if (this.spend_qualification) {
                    this.spend_qualification.source_template_id = Number(template.id);
                }
            },

            addSpendCategory() {
                if (!this.spend_qualification) {
                    this.spend_qualification = { conditions: [], source_template_id: null };
                }

                const used = this.spend_qualification.conditions
                    .filter((condition) => condition.type === 'category')
                    .map((condition) => Number(condition.category_id));
                const free = this.spendCategories.find((category) => !used.includes(Number(category.id)));

                if (!free) {
                    this.error = 'Đã dùng hết danh mục để làm điều kiện hoàn tiền đặc biệt.';
                    return;
                }

                this.spend_qualification.conditions.push({
                    type: 'category',
                    category_id: free.id,
                    min_spend: '',
                    note: null,
                    excluded_category_ids: [],
                });
                this.qualification_touched = true;
            },

            addSpendOther() {
                if (this.hasSpendOther) return;

                if (!this.spend_qualification) {
                    this.spend_qualification = { conditions: [], source_template_id: null };
                }

                this.spend_qualification.conditions.push({
                    type: 'other',
                    category_id: null,
                    min_spend: '',
                    note: null,
                    excluded_category_ids: [],
                });
                this.qualification_touched = true;
            },

            removeSpendCondition(index) {
                if (!this.spend_qualification) {
                    return;
                }

                this.spend_qualification.conditions.splice(index, 1);

                if (this.spend_qualification.conditions.length === 0) {
                    this.spend_qualification = null;
                    this.qualification_source = '';
                }

                this.qualification_touched = true;
            },

            toggleSpendExcluded(condition, categoryId) {
                categoryId = Number(categoryId);
                const index = (condition.excluded_category_ids ?? []).indexOf(categoryId);

                if (index === -1) {
                    condition.excluded_category_ids.push(categoryId);
                } else {
                    condition.excluded_category_ids.splice(index, 1);
                }

                this.qualification_touched = true;
            },

            /**
             * Payload `spend_qualification` sẵn sàng gửi đi: `null` (không có điều
             * kiện) hoặc mảng điều kiện chuẩn hoá kèm `source_template_id` (nếu có).
             * Màn quản trị LUÔN gửi kết quả hàm này (khoá mang giá trị null khi không
             * có điều kiện) để "gỡ bỏ" mang nghĩa chủ động; form Thẻ chỉ gửi khi
             * `qualification_touched`.
             */
            spendQualificationPayload() {
                if (this.spend_qualification === null) {
                    return null;
                }

                const conditions = (this.spend_qualification.conditions ?? [])
                    .map((condition) => ({
                        type: condition.type,
                        category_id: condition.type === 'category' ? this.targetId(condition.category_id) : null,
                        min_spend: this.num(condition.min_spend),
                        note: condition.note || null,
                        excluded_category_ids: condition.type === 'other'
                            ? (condition.excluded_category_ids ?? []).map(Number)
                            : [],
                    }))
                    .filter((condition) => condition.type === 'other' || condition.category_id !== null);

                const payload = { conditions };
                if (this.spend_qualification.name) payload.name = this.spend_qualification.name;
                if (this.spend_qualification.note) payload.note = this.spend_qualification.note;

                const sourceId = this.spend_qualification.source_template_id ?? null;
                if (sourceId !== null && sourceId !== '' && sourceId !== undefined) {
                    payload.source_template_id = Number(sourceId);
                }

                return payload;
            },

            // Cấu hình thuộc VERSION — thân của "Lưu lại" (PATCH versions.update) và
            // cũng là phần `tiers` mà form Thẻ gửi kèm. Một hàm, hai nơi dùng.
            versionConfig() {
                const config = {
                    effective_from: this.meta.effective_from,
                    tiers: this.tiers.map((tier, ti) => ({
                        id: tier.id ?? null,
                        name: tier.name === '' ? ('Bậc ' + (ti + 1)) : tier.name,
                        sort_order: ti + 1,
                        min_total_spend: this.num(tier.min_total_spend),
                        max_total_spend: this.num(tier.max_total_spend),
                        max_cashback_per_period: this.num(tier.max_cashback_per_period),
                        transaction_caps: tier.use_transaction_caps
                            ? (tier.transaction_caps ?? []).map((cap) => ({
                                min_transaction_amount: this.num(cap.min_transaction_amount),
                                max_transaction_amount: this.num(cap.max_transaction_amount),
                                max_cashback_per_transaction: this.num(cap.max_cashback_per_transaction),
                            }))
                            : [],
                        rules: (tier.rules ?? []).map((rule, ri) => {
                            // "Phạm vi danh mục" quyết định trạng thái payload: fallback
                            // (`scope_type=other`) ⇒ cả hai target null; còn lại chỉ MỘT
                            // trong category_id / combo_id được gửi.
                            const kind = rule.target_scope ?? 'category';
                            const isFallback = kind === 'other';
                            const useCombo = kind === 'combo';

                            return {
                                id: rule.id ?? null,
                                scope_type: isFallback ? 'other' : 'category',
                                counts_toward_tier_cap: rule.counts_toward_tier_cap ?? (isFallback ? false : true),
                                // Fallback không bao giờ tính hạn mức — gửi false để
                                // service không phải chặn một payload vô hại.
                                is_quota_category: !isFallback && rule.is_quota_category === true,
                                category_id: isFallback || useCombo ? null : this.targetId(rule.category_id),
                                combo_id: isFallback || ! useCombo ? null : this.targetId(rule.combo_id),
                                name: rule.name ?? null,
                                // Cờ không có ô nhập vẫn phải đi kèm — xem giải thích ở state.
                                spend_from: this.num(rule.spend_from) ?? 0,
                                spend_to: this.num(rule.spend_to),
                                is_enabled: rule.is_enabled !== false,
                                note: rule.note ?? null,
                                cashback_percent: this.num(rule.cashback_percent),
                                max_cashback_per_transaction: this.num(rule.max_cashback_per_transaction),
                                max_cashback_per_category_per_period: this.num(rule.max_cashback_per_category_per_period),
                                min_transaction_amount: this.num(rule.min_transaction_amount),
                                sort_order: ri + 1,
                            };
                        }),
                    })),
                };

                // Vạch-Min-Spend đi kèm CẢ "Lưu lại" lẫn "Lưu phiên bản mới" vì cả hai
                // đều lấy chung `versionConfig()`. Chỉ gửi khi màn cha thực sự có ô nhập
                // (`meta.min_total_spend !== null`); form Thẻ không có ô này nên hành vi
                // của form Thẻ giữ nguyên — không gửi khoá ⇒ không đụng dữ liệu.
                if (this.meta.min_total_spend !== null) {
                    config.min_total_spend = this.num(this.meta.min_total_spend);
                }

                return config;
            },
        };
    };

    /**
     * Editor System Policy: state chung + vỏ giao tiếp với API (nút lưu, redirect).
     * Form Thẻ KHÔNG dùng lớp này — nó dùng `policyEditorState()` và tự lưu.
     */
    window.systemPolicyEditor = function (initial, endpoint, categories, sourceVersionId, updateEndpoint, viewMode, combos, spendQualificationTemplates) {
        return {
            ...window.policyEditorState(initial, categories, combos, viewMode, spendQualificationTemplates),
            endpoint: endpoint ?? '',
            sourceVersionId: sourceVersionId ?? null,
            updateEndpoint: updateEndpoint ?? null,

            // Metadata template (vỏ ngoài). Gửi kèm cho CẢ "Lưu lại" lẫn "Lưu phiên
            // bản mới" để tên/mô tả/trạng thái đã nhập không bị mất khi bấm Lưu lại.
            templateMeta() {
                return {
                    name: this.meta.name,
                    description: this.meta.description === '' ? null : this.meta.description,
                    status: this.meta.status,
                };
            },

            // Payload cho "Lưu lại" (PATCH versions.update): cấu hình version + metadata
            // template. KHÔNG có `source_version_id` vì không tạo version mới.
            // Màn quản trị LUÔN gửi `spend_qualification` (null = gỡ bỏ) vì ô điều kiện
            // luôn hiển thị ⇒ khoá vắng có nghĩa "không quản lý" — không đúng ở đây.
            currentPayload() {
                return {
                    ...this.versionConfig(),
                    spend_qualification: this.spendQualificationPayload(),
                    ...this.templateMeta(),
                };
            },

            // Payload đầy đủ cho "Lưu phiên bản mới" / tạo mới: metadata template +
            // cấu hình version. Nguồn copy để và giữ id NGHĨA LÀ SỬA; bấm nút này luôn
            // TẠO phiên bản kế tiếp, không được lẫn với "Lưu lại".
            payload() {
                const payload = {
                    ...this.versionConfig(),
                    spend_qualification: this.spendQualificationPayload(),
                    ...this.templateMeta(),
                };

                if (this.sourceVersionId !== null) {
                    payload.source_version_id = this.sourceVersionId;
                }

                return payload;
            },

            async submit(mode) {
                if (this.tiers.length === 0) {
                    this.error = 'Chính sách phải có ít nhất một bậc chi tiêu.';
                    return;
                }

                const isCurrent = mode === 'current';
                const url = isCurrent ? this.updateEndpoint : this.endpoint;

                if (!url) {
                    this.error = 'Không có đích lưu cho hành động này.';
                    return;
                }

                this.busy = true;
                this.error = '';

                try {
                    const response = await fetch(url, {
                        method: isCurrent ? 'PATCH' : 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                        },
                        body: JSON.stringify(isCurrent ? this.currentPayload() : this.payload()),
                    });

                    const data = await response.json().catch(() => ({}));

                    if (!response.ok) {
                        this.error = data.message
                            || (data.errors ? Object.values(data.errors)[0][0] : `Yêu cầu thất bại (${response.status}).`);
                        this.busy = false;
                        return;
                    }

                    // API có thể trả `redirect` (vd: clone → trang sửa chính sách MỚI);
                    // không có thì quay về danh sách như trước.
                    window.location.href = data?.redirect || @js($redirectUrl ?? route('admin.credit-card-policies.index'));
                } catch (e) {
                    this.error = 'Không kết nối được máy chủ. Vui lòng thử lại.';
                    this.busy = false;
                }
            },
        };
    };

    // Turbo Drive chạy lại script này MỖI lần vào trang, còn `alpine:init` chỉ phát MỘT lần
    // (lần tải đầu). Gắn listener mỗi lần ⇒ listener không bao giờ chạy/gỡ và giữ cả DOM trang
    // cũ trong bộ nhớ (rò ~12.000 node mỗi lần mở Quản lý thẻ, đo 03/12/2026).
    if (window.Alpine) {
        window.Alpine.data('systemPolicyEditor', window.systemPolicyEditor);
    } else {
        document.addEventListener('alpine:init', () => {
            window.Alpine.data('systemPolicyEditor', window.systemPolicyEditor);
        }, { once: true });
    }
</script>
@endpush
