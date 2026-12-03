{{--
    /thetindung/quan-ly-the — Thêm / Sửa thẻ tín dụng (mobile-first).

    ---------------------------------------------------------------------------
    VÌ SAO MỘT TRANG, KHÔNG TÁCH MÀN HÌNH RIÊNG
    ---------------------------------------------------------------------------
    Người dùng trên điện thoại phải làm việc bằng MỘT tay và thườt phải điền
    ngay sau khi cầm thẻ ra khỏi ví. Form nằm ngay dưới danh sách, mở ra tại
    chỗ nên bấm được bằng ngón cái, không phải điều hướng sang URL khác rồi quay
    lại.

    ---------------------------------------------------------------------------
    VÌ SAO 1 CỘT, KHÔNG 2 CỘT
    ---------------------------------------------------------------------------
    Mọi hàng form là `grid-cols-1`; cặp ngày chỉ tách cột từ `sm` trở lên.
    Trên máy tính thì hẹp hơn chút là đủ — đổi lại không bao giờ phải cuộn
    ngang trên màn 360px.

    ---------------------------------------------------------------------------
    VÌ SAO DÙNG `text-base` TRÊN INPUT
    ---------------------------------------------------------------------------
    iOS tự phóng to chữ khi focus vào input có font-size < 16px, làm trang bị
    nhảy. `text-base` (16px) là mức nhỏ nhất không gây nhảy.

    ---------------------------------------------------------------------------
    VÌ SAO SERVER TÍNH NGÀY KẾT THÚC
    ---------------------------------------------------------------------------
    Ô "Ngày kết thúc" chỉ hiển thị, không gửi lên. Công thức
    `end = start + 1 tháng − 1 ngày` nằm ở `UserCardService::statementPeriodEnd()`
    (nguồn sự thật duy nhất); JS chỉ chạy BẢN SAO để hiện số tức thì khi user
    chọn ngày. Hai bản phải giống nhau — xem `periodEnd()` bên dưới.
--}}
<x-credit-card.layout
    title="Quản lý thẻ"
    subtitle="Thêm, sửa và chọn chính sách hoàn tiền cho từng thẻ"
    active="manage">

    @php
        /*
         * State khởi tạo cho Alpine: danh sách thẻ + ngân hàng + mẫu chính sách.
         *
         * Mọi `id` giữ kiểu SỐ, khớp với JSON API trả về sau khi lưu — xem chú thích
         * bên dưới về lý do so sánh nghiêm ngặt của Alpine.
         */
        $ccFeeSuggestions = app(\App\Services\CreditCard\AnnualFeeSuggestionService::class)->forTemplates($policyTemplates);

        $initialState = [
            // `id` giữ kiểu SỐ: đây cũng là kiểu API trả về sau khi lưu. Nếu một
            // bên ép sang chuỗi thì `form.bank_id === bank.id` (so sánh nghiêm ngặt
            // của Alpine) sẽ hỏng ⇒ ô ngân hàng đã chọn mất viền sau khi lưu.
            'banks' => $banks
                ->map(fn ($bank) => [
                    'id' => (int) $bank->id,
                    'name' => $bank->name,
                    'short_name' => $bank->short_name,
                    // `slug` + `aliases` để ô tìm kiếm tra được cả mã canonical
                    // lẫn mã cũ (ví dụ gõ "scb" ra Sacombank, "stb" cũng ra).
                    'slug' => $bank->slug,
                    'aliases' => array_values((array) $bank->aliases),
                    // Tên thương hiệu / tiếng Anh (Techcombank, Maritime Bank…) để tìm kiểu gì cũng ra.
                    'brand' => \App\Support\CreditCard\BankSearchTerms::brand($bank),
                    'terms' => \App\Support\CreditCard\BankSearchTerms::terms($bank),
                ])
                ->values(),
            'cards' => $userCreditCards
                ->map(fn ($card) => [
                    'id' => (int) $card->id,
                    'name' => $card->name,
                    'bank' => $card->bank === null ? null : ['id' => (int) $card->bank->id, 'name' => $card->bank->name],
                    'statement_period_start' => $card->statement_period_start?->toDateString(),
                    'statement_period_end' => $card->statement_period_end?->toDateString(),
                    'payment_due_day' => $card->payment_due_day,
                    'spending_deadline_day' => $card->spending_deadline_day,
                    // Hạn mức là dữ liệu RIÊNG của thẻ (decimal(16,2)), không lấy từ
                    // ngân hàng/policy/product. Sửa thẻ ⇒ nạp đúng hạn mức hiện tại.
                    'credit_limit' => $card->credit_limit,
                    'desired_spend' => $card->desired_spend,
                    'annual_fee' => $card->annual_fee,
                    'annual_fee_waiver_spend' => $card->annual_fee_waiver_spend,
                    'next_annual_fee_date' => $card->next_annual_fee_date?->toDateString(),
                    'promotion_info' => $card->promotion_info,
                    'note' => $card->note,
                ])
                ->values(),
            'templates' => $policyTemplates
                ->map(fn ($template) => [
                    'id' => $template->id,
                    'name' => $template->name,
                    'is_system' => $template->isSystemScope(),
                    // Ràng buộc áp dụng cho chính sách hệ thống (vd. VIB Max Card
                    // Visa): kèm vào client để UI lọc sẵn theo ngân hàng + tên thẻ
                    // đang nhập. Server vẫn là tầng chặn cuối (PolicyService guard).
                    'applicable_bank_id' => $template->applicable_bank_id,
                    'applicable_product_match' => $template->applicable_product_match,
                    // "Lưu ý" + "Danh mục tuỳ chọn" do admin soạn — hiện ở cuối khối chính sách.
                    'user_notice' => $template->user_notice,
                    'option_hint' => $template->option_hint,
                    // Gợi ý phí thường niên / chi tiêu cần đạt (chính thức → RCGV); null nếu không có.
                    'fee_suggestion' => $ccFeeSuggestions[$template->id] ?? null,
                ])
                ->values(),
            // Danh sách target cho Policy Editor chính thức. Render SẴN từ server
            // (đã lọc theo user ở `CreditCardController::manage()`) thay vì gọi API
            // khi mở form: mở form trên mạng yếu không phải chờ thêm round-trip, và
            // danh sách chỉ có một nguồn — không thể lệch với những gì server validate.
            'ruleCategories' => $ruleCategories,
            'ruleCombos' => $ruleCombos,
            // Mẫu "Điều kiện hoàn tiền đặc biệt" hệ thống đang bật, kèm payload điều
            // kiện để form Thẻ sao chép ngay (không gọi API khi mở form).
            'spendQualificationTemplates' => $spendQualificationTemplates,
            // Chế độ sắp xếp đang xem và endpoint đổi thứ tự. Chỉ `manual` mới cho
            // kéo/di chuyển — ba chế độ kia là XEM TRƯỚC, xem xong thứ tự lưu không
            // bị đụng tới.
            'sort_mode' => $sortMode,
            'reorder_url' => $reorderUrl,
        ];
    @endphp

    <div x-data="creditCardManager(@js($initialState))" x-effect="choiceSyncRules()" class="space-y-4">

        {{-- ═══ SẮP XẾP THẺ ═══
             Cùng partial với Tổng quan và Sao kê để ba màn không lệch nhau. --}}
        @include('credit-card.partials.sort-picker', [
            'sortModes' => $sortModes,
            'sortMode' => $sortMode,
            'sortAction' => $sortAction,
            'sortStorageKey' => $sortStorageKey,
        ])

        {{-- ═══ Danh sách thẻ ═══
             Giao diện "Quản lý thẻ tín dụng": đầu trang + 4 chỉ số + tab trạng thái + tìm kiếm + dòng thẻ.
             Chỉ số lấy từ `CreditCardOverviewService` (cùng nguồn với Tổng quan), không tính lại cashback. --}}
        @php
            $ccArt = [
                'from-violet-700 to-purple-500',
                'from-blue-800 to-sky-500',
                'from-emerald-700 to-teal-500',
                'from-rose-700 to-orange-400',
                'from-slate-800 to-slate-500',
                'from-amber-600 to-yellow-400',
            ];
            $ccActiveCount = $userCreditCards->where('status', \App\Models\CreditCard\UserCard::STATUS_ACTIVE)->count();
            $ccClosedCount = $userCreditCards->count() - $ccActiveCount;
        @endphp
        <section class="space-y-5" data-testid="manage-cards-page">
            {{-- Đầu trang + nút "+ Thêm thẻ".
                 Nút render SẴN ở phía server, nằm NGOÀI mọi nhánh `@if` và không phụ thuộc
                 `cards.length` ⇒ mới vào trang (chưa có thẻ) vẫn thấy nút. `x-show="! form.open"`
                 chỉ ẩn khi form đang mở; cố tình KHÔNG `x-cloak` để không nháy trắng. --}}
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div class="flex min-w-0 items-center gap-3">
                    <span class="hidden h-14 w-14 shrink-0 items-center justify-center rounded-2xl bg-emerald-50 text-emerald-600 ring-1 ring-emerald-100 sm:flex" aria-hidden="true">
                        <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="5" width="20" height="14" rx="2.5"/><path d="M2 10h20 M6 15h4"/></svg>
                    </span>
                    <div class="min-w-0">
                        <h2 class="text-xl font-extrabold leading-tight text-gray-900 sm:text-2xl">Quản lý thẻ tín dụng</h2>
                        <p class="text-sm text-gray-500">Quản lý thẻ, theo dõi hạn mức, kỳ sao kê và tối ưu hoàn tiền.</p>
                    </div>
                </div>

                <button type="button"
                        data-testid="add-card-button"
                        x-show="! form.open"
                        @click="openCreate()"
                        class="inline-flex h-12 w-full shrink-0 items-center justify-center gap-2 rounded-xl bg-emerald-600 px-5 text-base font-bold text-white shadow-sm transition-colors hover:bg-emerald-700 active:bg-emerald-800 sm:w-auto">
                    <span aria-hidden="true" class="text-xl leading-none">+</span> Thêm thẻ
                </button>
            </div>

            @if ($userCreditCards->isEmpty())
                <div class="rounded-2xl border border-dashed border-gray-200 bg-white px-4 py-12 text-center">
                    <p class="mb-2 text-4xl" aria-hidden="true">💳</p>
                    <p class="text-sm font-medium text-gray-600">Chưa có thẻ nào</p>
                    <p class="mt-1 text-xs text-gray-400">Bấm nút “+ Thêm thẻ” để bắt đầu.</p>
                </div>
            @else
                {{-- 4 chỉ số --}}
                <div class="grid grid-cols-2 gap-3 lg:grid-cols-4" data-testid="manage-summary">
                    <div class="rounded-2xl border border-gray-100 bg-white p-4 shadow-sm">
                        <p class="text-xs font-medium text-gray-500 sm:text-sm">Tổng số thẻ</p>
                        <p class="mt-1 text-2xl font-extrabold text-gray-900">{{ (int) ($overviewSummary['total_cards'] ?? $userCreditCards->count()) }}</p>
                    </div>
                    <div class="rounded-2xl border border-gray-100 bg-white p-4 shadow-sm">
                        <p class="text-xs font-medium text-gray-500 sm:text-sm">Tổng hạn mức</p>
                        <p class="mt-1 break-words text-lg font-extrabold text-gray-900 sm:text-2xl"><x-credit-card.money :value="$overviewSummary['total_credit_limit'] ?? '0'" /></p>
                    </div>
                    <div class="rounded-2xl border border-gray-100 bg-white p-4 shadow-sm">
                        <p class="text-xs font-medium text-gray-500 sm:text-sm">Đã chi tiêu kỳ này</p>
                        <p class="mt-1 break-words text-lg font-extrabold text-gray-900 sm:text-2xl"><x-credit-card.money :value="$overviewSummary['total_spend'] ?? '0'" /></p>
                        <p class="mt-0.5 text-[11px] text-gray-400">Theo kỳ sao kê hiện tại của từng thẻ</p>
                    </div>
                    <div class="rounded-2xl border border-emerald-100 bg-emerald-50/60 p-4 shadow-sm">
                        <p class="text-xs font-medium text-emerald-700 sm:text-sm">Hoàn tiền dự kiến</p>
                        <p class="mt-1 break-words text-lg font-extrabold text-emerald-700 sm:text-2xl"><x-credit-card.money :value="$overviewSummary['expected_cashback'] ?? '0'" /></p>
                        <p class="mt-0.5 text-[11px] text-emerald-700/70">Theo kỳ sao kê hiện tại của từng thẻ</p>
                    </div>
                </div>

                {{-- Tab trạng thái + tìm kiếm.
                     Lọc CLIENT-SIDE trên danh sách thẻ server đã sắp — KHÔNG gọi mạng, KHÔNG đổi
                     thứ tự. Tìm khớp tên HOẶC ngân hàng, bỏ dấu (cùng `ccNormalizeSearch` với Tổng
                     quan và Sao kê). --}}
                <div class="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                    <div class="flex gap-2 overflow-x-auto pb-1 [scrollbar-width:none] [&::-webkit-scrollbar]:hidden" role="tablist" aria-label="Lọc theo trạng thái thẻ" data-testid="card-status-tabs">
                        @foreach ([['all', 'Tất cả', $userCreditCards->count()], ['active', 'Đang sử dụng', $ccActiveCount], ['closed', 'Đã đóng', $ccClosedCount]] as [$tabKey, $tabLabel, $tabCount])
                            @continue($tabKey === 'closed' && $tabCount === 0)
                            <button type="button" role="tab" @click="statusFilter = '{{ $tabKey }}'"
                                    :aria-selected="statusFilter === '{{ $tabKey }}'"
                                    :class="statusFilter === '{{ $tabKey }}' ? 'bg-emerald-600 text-white border-emerald-600 shadow-sm' : 'bg-white text-gray-700 border-gray-200 hover:border-gray-300'"
                                    class="inline-flex h-10 shrink-0 items-center gap-1.5 rounded-full border px-4 text-sm font-semibold transition-colors">
                                {{ $tabLabel }} <span class="opacity-80">({{ $tabCount }})</span>
                            </button>
                        @endforeach
                    </div>

                    <label class="relative block lg:w-80">
                        <span class="sr-only">Tìm thẻ tín dụng</span>
                        <span class="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3 text-gray-400">
                            <svg class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                                <path fill-rule="evenodd" d="M9 3.5a5.5 5.5 0 100 11 5.5 5.5 0 000-11zM2 9a7 7 0 1112.452 4.391l3.328 3.329a.75.75 0 11-1.06 1.06l-3.329-3.328A7 7 0 012 9z" clip-rule="evenodd" />
                            </svg>
                        </span>
                        <input type="search"
                               inputmode="search"
                               x-model="cardQuery"
                               data-testid="card-search-input"
                               placeholder="Tìm tên thẻ hoặc ngân hàng..."
                               class="h-11 w-full rounded-xl border border-gray-200 bg-white pl-10 pr-3 text-base text-gray-800 placeholder:text-gray-400 focus:border-emerald-500 focus:ring-emerald-500 sm:text-sm">
                    </label>
                </div>

                {{-- `x-ref="cardList"` là container `ccCardSearchMatchCount` đọc để đếm dòng khớp —
                     phải bọc đúng danh sách dòng thẻ (`data-testid` "card-row"). --}}
                <ul class="space-y-3" x-ref="cardList">
                    @foreach ($userCreditCards as $card)
                        @php
                            $isActive = $card->status === \App\Models\CreditCard\UserCard::STATUS_ACTIVE;
                            // Tên ngân hàng TIẾNG ANH, IN HOA in trên hình thẻ (không logo); dòng chữ dưới tên thẻ giữ tên tiếng Việt.
                            $bankVnName = $card->bank?->name ?? 'Chưa biết ngân hàng';
                            $bankCardName = \App\Support\CreditCard\BankDisplayName::for($card->bank);
                            // Mạng thẻ suy ra từ tên thẻ / tên chính sách; không nhận ra thì không vẽ biểu tượng.
                            $networkHaystack = mb_strtolower(($card->name ?? '').' '.($card->currentPolicy?->name ?? ''));
                            $network = match (true) {
                                str_contains($networkHaystack, 'jcb') => 'jcb',
                                (bool) preg_match('/master\s?card/u', $networkHaystack) => 'mastercard',
                                str_contains($networkHaystack, 'visa') => 'visa',
                                default => null,
                            };
                            $annualFee = $card->annual_fee;
                            $art = $ccArt[crc32((string) ($card->bank?->name ?? $card->id)) % count($ccArt)];
                        @endphp
                        {{-- `data-card-search` server in sẵn = `ccNormalizeSearch(name + ' ' + bank)`,
                             `x-show` đọc chính attribute đó — không tự nối lại trong JS. --}}
                        <li data-testid="card-row"
                            data-status="{{ $isActive ? 'active' : 'closed' }}"
                            data-card-search="{{ mb_strtolower(\Illuminate\Support\Str::ascii(($card->name ?: 'Thẻ tín dụng').' '.($card->bank?->name ?? ''))) }}"
                            x-show="cardMatches($el)"
                            class="rounded-2xl border border-gray-100 bg-white p-4 shadow-sm transition-shadow hover:shadow-md sm:p-5">
                            <div class="grid items-center gap-4 lg:grid-cols-[minmax(0,2.3fr)_minmax(0,2fr)_minmax(0,1.1fr)_auto]">
                                {{-- Hình thẻ minh họa + tên + chính sách hoàn tiền --}}
                                <div class="flex min-w-0 items-center gap-4">
                                    <div class="relative aspect-[1.586/1] w-[136px] shrink-0 overflow-hidden rounded-xl bg-gradient-to-br {{ $art }} p-2.5 text-white shadow-md ring-1 ring-black/10" aria-hidden="true">
                                        {{-- ánh sáng chéo + vòng tròn trang trí --}}
                                        <span class="pointer-events-none absolute inset-0 bg-gradient-to-tr from-white/0 via-white/15 to-white/0"></span>
                                        <span class="pointer-events-none absolute -bottom-6 -right-5 h-20 w-20 rounded-full bg-white/10"></span>

                                        {{-- Tên ngân hàng (tiếng Anh, in hoa) --}}
                                        <div class="relative">
                                            <span class="line-clamp-2 text-[10px] font-extrabold uppercase leading-[1.15] tracking-wider drop-shadow-sm">{{ $bankCardName }}</span>
                                        </div>

                                        {{-- Chip EMV + biểu tượng thanh toán không chạm --}}
                                        <div class="absolute bottom-[34%] left-2.5 flex items-center gap-1.5">
                                            <svg width="30" height="23" viewBox="0 0 30 23" aria-hidden="true">
                                                <defs>
                                                    <linearGradient id="ccChipGold{{ $card->id }}" x1="0" y1="0" x2="1" y2="1">
                                                        <stop offset="0" stop-color="#FDE68A"/><stop offset=".5" stop-color="#F6C453"/><stop offset="1" stop-color="#C98A1B"/>
                                                    </linearGradient>
                                                </defs>
                                                <rect x=".5" y=".5" width="29" height="22" rx="4.5" fill="url(#ccChipGold{{ $card->id }})" stroke="#9A6A12" stroke-opacity=".55"/>
                                                <path d="M10 .8v6.2 M20 .8v6.2 M10 22.2V16 M20 22.2V16 M.8 7.5h8.7 M20.5 7.5h8.7 M.8 15.5h8.7 M20.5 15.5h8.7" stroke="#9A6A12" stroke-opacity=".6" stroke-width=".9" fill="none"/>
                                                <rect x="10" y="7" width="10" height="9" rx="2.5" fill="none" stroke="#9A6A12" stroke-opacity=".6" stroke-width=".9"/>
                                            </svg>
                                            <svg width="12" height="14" viewBox="0 0 12 14" fill="none" stroke="#fff" stroke-opacity=".85" stroke-width="1.3" stroke-linecap="round" aria-hidden="true"><path d="M2 3.5c1.6 2.2 1.6 4.8 0 7 M5 2c2.4 3.2 2.4 7.8 0 11 M8 .8c3.2 4.4 3.2 11.4 0 15.4" transform="translate(.5 -.8) scale(.95)"/></svg>
                                        </div>

                                        {{-- Biểu tượng Visa / Mastercard / JCB ở góc phải dưới như thẻ thật --}}
                                        <div class="absolute bottom-2 right-2.5 flex items-center">
                                            @include('credit-card.partials.network-mark', ['network' => $network])
                                        </div>
                                    </div>
                                    <div class="min-w-0">
                                        <p class="break-words text-base font-bold text-gray-900">{{ $card->name ?: 'Thẻ tín dụng' }}</p>
                                        <p class="mt-0.5 break-words text-xs text-gray-500">{{ $bankVnName }}</p>
                                        <div class="mt-1.5 flex flex-wrap items-center gap-1.5">
                                            <span class="inline-flex items-center rounded-md bg-emerald-50 px-2 py-0.5 text-[11px] font-semibold text-emerald-700">Chính sách hoàn tiền</span>
                                            <span class="inline-flex max-w-full items-center truncate rounded-md px-2 py-0.5 text-[11px] font-semibold {{ $card->currentPolicy ? 'bg-amber-50 text-amber-700' : 'bg-gray-50 text-gray-400' }}">
                                                {{ $card->currentPolicy?->name ?? 'Chưa chọn' }}
                                            </span>
                                            @unless ($isActive)
                                                <span class="inline-flex items-center rounded-md bg-gray-100 px-2 py-0.5 text-[11px] font-semibold text-gray-600">Đã đóng</span>
                                            @endunless
                                        </div>
                                    </div>
                                </div>

                                {{-- Hạn mức / phí thường niên --}}
                                <div class="min-w-0">
                                    <div class="grid grid-cols-2 gap-3 text-xs">
                                        <div class="min-w-0">
                                            <p class="text-gray-400">Hạn mức</p>
                                            <p class="break-words text-sm font-bold text-gray-800">
                                                @if ($card->credit_limit !== null)
                                                    <x-credit-card.money :value="$card->credit_limit" />
                                                @else
                                                    <span class="font-medium text-gray-300">Chưa khai</span>
                                                @endif
                                            </p>
                                        </div>
                                        <div class="min-w-0" data-testid="card-annual-fee">
                                            <p class="text-gray-400">Phí thường niên</p>
                                            <p class="break-words text-sm font-bold text-gray-800">
                                                @if ($annualFee === null)
                                                    <span class="font-medium text-gray-300">Chưa khai</span>
                                                @elseif (\App\Support\CreditCard\Decimal::isPositive((string) $annualFee))
                                                    <x-credit-card.money :value="$annualFee" />
                                                @else
                                                    Miễn phí
                                                @endif
                                            </p>
                                            <p class="mt-0.5 text-[11px] text-gray-400" data-testid="card-next-annual-fee-date">
                                                Tính phí tiếp theo:
                                                @if ($card->next_annual_fee_date)
                                                    <span class="font-semibold text-gray-600">{{ $card->next_annual_fee_date->format('d/m/Y') }}</span>
                                                @else
                                                    <span class="text-gray-300">Chưa khai</span>
                                                @endif
                                            </p>
                                        </div>
                                    </div>
                                </div>

                                {{-- Kỳ sao kê --}}
                                <div class="min-w-0 text-xs">
                                    <p class="text-gray-400">Kỳ sao kê</p>
                                    <p class="mt-0.5 flex items-center gap-1.5 break-words text-sm font-semibold text-gray-800">
                                        @if ($card->statement_period_start)
                                            <svg class="h-4 w-4 shrink-0 text-gray-400" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18 M8 3v4 M16 3v4"/></svg>
                                            {{ $card->statement_period_start->format('d/m') }}–{{ $card->statement_period_end->format('d/m/Y') }}
                                        @else
                                            <span class="font-medium text-gray-300">Chưa khai</span>
                                        @endif
                                    </p>
                                </div>

                                <button type="button"
                                        @click="openEdit({{ $card->id }})"
                                        aria-label="Sửa {{ $card->name ?: 'thẻ' }}"
                                        class="inline-flex h-11 shrink-0 items-center justify-center rounded-xl border border-emerald-200 bg-emerald-50 px-5 text-sm font-semibold text-emerald-700 transition-colors hover:bg-emerald-100 active:bg-emerald-100 lg:justify-self-end">
                                    Sửa
                                </button>
                            </div>

                            {{-- ═══ ĐỔI THỨ TỰ (chỉ ở chế độ `manual`) ═══
                                 Hai nút lên/xuống thay cho kéo-thả: chạm được trên điện thoại, dùng được
                                 bằng bàn phím và không cần thư viện kéo. Ba chế độ còn lại là XEM TRƯỚC
                                 nên ẩn hẳn, không chỉ làm mờ. --}}
                            @if ($sortMode === 'manual')
                                <div class="mt-3 flex items-center gap-2 border-t border-gray-100 pt-3">
                                    <span class="text-xs text-gray-500">Thứ tự</span>

                                    <button type="button"
                                            data-testid="card-move-up-{{ $card->id }}"
                                            @click="moveCard({{ $card->id }}, -1)"
                                            :disabled="reordering || isFirst({{ $card->id }})"
                                            aria-label="Đưa {{ $card->name ?: 'thẻ' }} lên trên"
                                            class="h-9 px-3 rounded-xl bg-gray-50 hover:bg-gray-100 text-gray-700
                                                   text-xs font-semibold disabled:opacity-40">
                                        Lên
                                    </button>

                                    <button type="button"
                                            data-testid="card-move-down-{{ $card->id }}"
                                            @click="moveCard({{ $card->id }}, 1)"
                                            :disabled="reordering || isLast({{ $card->id }})"
                                            aria-label="Đưa {{ $card->name ?: 'thẻ' }} xuống dưới"
                                            class="h-9 px-3 rounded-xl bg-gray-50 hover:bg-gray-100 text-gray-700
                                                   text-xs font-semibold disabled:opacity-40">
                                        Xuống
                                    </button>

                                    {{-- `reordering` là state của Alpine nên phải đọc bằng `x-show`, không phải `@if`. --}}
                                    <span class="text-xs text-gray-400" x-show="reordering" x-cloak>
                                        Đang lưu…
                                    </span>
                                </div>
                            @endif
                        </li>
                    @endforeach

                    {{-- Không có thẻ nào khớp từ khoá / tab trạng thái. --}}
                    <li x-show="(cardQuery.trim() !== '' || statusFilter !== 'all') && cardMatchCount === 0"
                        x-cloak
                        data-testid="card-search-empty"
                        class="rounded-2xl border border-dashed border-gray-200 bg-white px-4 py-8 text-center text-sm text-gray-500">
                        Không tìm thấy thẻ phù hợp
                    </li>
                </ul>
            @endif

            {{-- Thông báo LƯU THÀNH CÔNG nằm NGOÀI màn hình nổi, chỉ hiện khi form đã đóng:
                 `save()` đóng overlay rồi mới gán `notice` cho lần Thêm thẻ. Lần Sửa thẻ thì
                 form vẫn mở nên thông báo hiện bên trong. --}}
            <div x-show="notice && ! form.open" x-cloak data-testid="card-notice"
                 class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3">
                <p class="break-words text-sm text-emerald-700" x-text="notice"></p>
            </div>
        </section>

        {{-- ═══ MÀN HÌNH NỔI TOÀN MÀN HÌNH: Thêm / Sửa thẻ ═══
             Người đang ở Quản lý thẻ bấm "+ Thêm thẻ" ⇒ form bung ra phủ KÍN
             viewport, không phải modal hộp giữa màn hình. Danh sách thẻ dài không
             bị đẩy xuống dưới như form nhúng trong trang.

Cấu trúc một hộp duy nhất: header dính đáy trên + vùng cuộn giữa +
             thanh nút dính đáy dưới. `h-[100dvh]` thay vì `h-screen` vì 100vh trên
             trình duyệt điện thoại CAO HƠN khung nhìn thật (thanh địa chỉ thu lại),
             cắt mất thanh nút. `z-[9999]` vượt `z-50` của header dính và
             bottom-sheet trong `layouts/navigation.blade.php`.

                 BỎ vỏ `bg-white rounded-2xl shadow-sm border` bọc quanh form: overlay
             đã là nền trắng phủ kín, thêm khối bo góc bên trong chỉ tạo ra card
             lồng trong card. Các nhóm field bên trong giữ nguyên đường kẻ/khung
             nhỏ của riêng chúng.

                 CHIẾM TOÀN BỘ VIEWPORT KHẢ DỤNG:
                 - `inset-0` + `h-[100dvh]` + `max-h-[100dvh]`. `dvh` là viewport
                   ĐỘNG nên bám theo thanh địa chỉ/thanh dưới của Safari đang co hay
                   mở; `vh` (cao hơn khung nhìn thật trên iOS) chỉ để LÀM DỰ PHÒNG cho
                   Safari cũ chưa biết `dvh` — khai báo sau nên `dvh` thắng.
                 - `overscroll-contain`: chặn "scroll chaining", tức không để cuộn
                   tới hết vùng form rồi tiếp tục cuộn trang phía sau.
                 - `bg-white` đục: không nhìn xuyên được xuống trang dưới. --}}
        <div x-show="form.open" x-cloak
             class="fixed inset-0 z-[9999] h-[100dvh] max-h-[100dvh] w-full bg-white flex flex-col overscroll-contain"
             style="height: 100vh; height: 100dvh;"
             role="dialog" aria-modal="true" aria-labelledby="cc-overlay-title"
             @keydown.escape.window="if (form.open) closeForm()">

            {{-- Header: nút quay lại + tên màn hình. Tiêu đề ĐỊNH VỊ GIỮA khung nên nó
                 luôn nằm giữa cả trên mobile lẫn desktop, bất kể nút "Quay lại" dài
                 bao nhiêu — không cần ô trắng bù bề rộng (ô bù phải ghim px và sẽ
                 tràn ở 390px).

                 `shrink-0` giữ header KHỎI CUỘN: nó là sibling của vùng cuộn chứ
                 không nằm trong đó. Cộng thêm `env(safe-area-inset-top)` để không
                 bị dính vào vùng notch / thanh trạng thái trên iPhone. --}}
            <div class="shrink-0 relative flex items-center px-3 sm:px-4 pb-2.5 bg-white border-b border-gray-100"
                 style="padding-top: calc(0.625rem + env(safe-area-inset-top, 0px));">
                <button type="button" @click="closeForm()"
                        data-testid="close-card-overlay"
                        class="relative z-10 shrink-0 inline-flex items-center justify-center gap-1 h-11 px-3 rounded-xl border border-gray-200 text-gray-700 text-sm font-semibold active:bg-gray-50 transition-colors">
                    <span aria-hidden="true">←</span> Quay lại
                </button>
                <h3 id="cc-overlay-title"
                    class="absolute left-1/2 -translate-x-1/2 max-w-[70%] text-center font-bold text-gray-800 text-base sm:text-lg leading-tight"
                    x-text="form.id ? 'Sửa thẻ' : 'Thêm thẻ'"></h3>
            </div>

            <form x-show="form.open" x-cloak @submit.prevent="save()" data-testid="card-form"
                  class="flex-1 min-h-0 flex flex-col" novalidate>
                {{-- VÙNG DUY NHẤT CHỊU TRÁCH NHIỆM CUỘN. `flex-1 min-h-0` để nó co
                     lại đúng phần còn lại giữa header và footer thay vì đẩy footer
                     ra ngoài khung. `overscroll-y-contain` chặn cuộn lan sang trang
                     phía sau khi đã cuộn tới đáy. --}}
                <div class="flex-1 min-h-0 overflow-y-auto overscroll-y-contain [-webkit-overflow-scrolling:touch] px-4 sm:px-6 pt-4 pb-8 space-y-5">

                    {{-- Lỗi chung (mạng/500). KHÔNG in exception/stack trace ra UI. --}}
                    <div x-show="error" x-cloak class="rounded-xl border border-red-200 bg-red-50 px-4 py-3">
                        <p class="text-sm text-red-700 break-words" x-text="error"></p>
                    </div>
                    <div x-show="notice && form.open" x-cloak class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3">
                        <p class="text-sm text-emerald-700 break-words" x-text="notice"></p>
                    </div>

                    {{-- Tên thẻ --}}
                    <div class="space-y-1.5">
                        <label for="cc-name" class="block text-sm font-semibold text-gray-700">Tên thẻ</label>
                        <input id="cc-name" type="text" x-model="form.name" required maxlength="150"
                               placeholder="Ví dụ: Thẻ MB chính"
                               class="w-full h-12 rounded-xl border-gray-300 text-base px-4 shadow-sm focus:border-emerald-500 focus:ring-emerald-500">
                        <p class="text-xs text-gray-500">Tên do bạn đặt để dễ nhận ra thẻ này.</p>
                    </div>

                    {{-- Ngân hàng phát hành — SEARCHABLE COMBO BOX --}}
                    {{--
                        Migration 22 mở `credit_card_user_cards.bank_id` thành NULLABLE
                        (FK vẫn giữ: có giá trị thì phải là bank thật). Người dùng được khai
                        thẻ trước khi biết ngân hàng, nên luôn có lựa chọn bỏ trống.

                        Vì sao KHÔNG dùng lưới 43 ô: 43 nút chiếm hết cả màn hình điện
                        thoại, phải cuộn dài và không tìm được nhanh. Combo box lọc theo
                        tên/mã nên một tay cũng xong.

                        "Chưa biết / Không chọn" và "Ngân hàng khác" CÙNG lưu
                        `bank_id = NULL` (mục đích chung: chưa xác định được ngân hàng),
                        và đều KHÔNG tạo bản ghi bank giả. Người dùng sửa thẻ sau sẽ
                        chọn lại được bất cứ lúc nào.
                    --}}
                    <div class="space-y-1.5 relative" @click.outside="closeBankPicker()">
                        <span class="block text-sm font-semibold text-gray-700">
                            Ngân hàng phát hành
                            <span class="font-normal text-gray-400">(không bắt buộc)</span>
                        </span>

                        {{-- Ô đã chọn: mở dropdown, KHÔNG phải <select> để tự kiểm soát
                             chiều cao & ô tìm kiếm trên mobile. --}}
                        <button type="button"
                                id="cc-bank-trigger"
                                data-testid="bank-selector"
                                data-bank-searchable="true"
                                @click="toggleBankPicker()"
                                :aria-expanded="bankPickerOpen ? 'true' : 'false'"
                                aria-haspopup="listbox"
                                class="w-full min-h-12 rounded-xl border border-gray-300 bg-white text-base px-4 py-3 shadow-sm flex items-center justify-between gap-2 text-left focus:border-emerald-500 focus:ring-emerald-500">
                            <span class="truncate" :class="form.bank_id === '' ? 'text-gray-400' : 'text-gray-800'"
                                  x-text="selectedBankLabel"></span>
                            <span class="shrink-0 text-gray-400" aria-hidden="true">
                                <span x-show="! bankPickerOpen">▾</span>
                                <span x-show="bankPickerOpen" x-cloak>▴</span>
                            </span>
                        </button>

                        {{-- Giá trị thật đi vào payload. Ô này KHÔNG render option vì
                             không muốn gửi `bank_id=''` (chuỗi rỗng) — rỗng = chưa chọn. --}}
                        <input type="hidden" name="bank_id" :value="form.bank_id === '' ? '' : form.bank_id">

                        {{-- Dropdown: absolute + z-50 nên không bị container cắt.
                             `max-h` co theo viewport để bàn phím mobile mở vẫn thấy danh sách. --}}
                        <div x-show="bankPickerOpen"
                             x-cloak
                             @keydown.escape.stop="closeBankPicker()"
                             class="absolute z-50 left-0 right-0 mt-1 rounded-xl border border-gray-200 bg-white shadow-lg overflow-hidden">
                            <div class="p-2 border-b border-gray-100">
                                <input type="search"
                                       x-ref="bankSearch"
                                       x-model="bankQuery"
                                       data-testid="bank-search"
                                       placeholder="Gõ tên, mã hoặc tên tiếng Anh: Techcombank, VCB, Á Châu…"
                                       autocomplete="off"
                                       autocapitalize="off"
                                       autocorrect="off"
                                       spellcheck="false"
                                       class="w-full min-h-12 rounded-lg border border-gray-300 text-base px-3 py-2 focus:border-emerald-500 focus:ring-emerald-500">
                            </div>

                            <ul role="listbox" class="max-h-[min(16rem,45vh)] overflow-y-auto overscroll-contain py-1">
                                {{-- "Chưa biết" luôn ở đầu: chạm được ngay bằng một tay. --}}
                                <li role="option" :aria-selected="form.bank_id === '' ? 'true' : 'false'">
                                    <button type="button" @click="pickBank('')"
                                            class="w-full min-h-12 px-4 py-2.5 text-left flex items-center justify-between gap-2"
                                            :class="form.bank_id === '' ? 'bg-emerald-50 text-emerald-700 font-semibold' : 'text-gray-600'">
                                        <span>Chưa biết / Không chọn</span>
                                    </button>
                                </li>

                                {{-- Chỉ dựng danh sách khi ô chọn đang mở (tránh ~260 phần tử ẩn mỗi lần mở trang). --}}
                                <template x-for="bank in (bankPickerOpen ? filteredBanks : [])" :key="bank.id">
                                    <li role="option" :aria-selected="form.bank_id === bank.id ? 'true' : 'false'">
                                        <button type="button" @click="pickBank(bank.id)"
                                                class="w-full min-h-12 px-4 py-2.5 text-left flex items-center justify-between gap-2"
                                                :class="form.bank_id === bank.id
                                                    ? 'bg-emerald-50 text-emerald-700 font-semibold'
                                                    : 'text-gray-700 active:bg-gray-50'">
                                            <span class="min-w-0">
                                                <span class="block truncate" x-text="bank.brand || bank.name"></span>
                                                <span x-show="bank.brand && bank.brand !== bank.name" class="block truncate text-xs font-normal text-gray-500" x-text="bank.name"></span>
                                            </span>
                                            <span class="shrink-0 text-xs text-gray-400" x-text="bank.short_name"></span>
                                        </button>
                                    </li>
                                </template>

                                <li x-show="filteredBanks.length === 0" x-cloak>
                                    <p class="px-4 py-3 text-sm text-gray-400">Không tìm thấy ngân hàng nào khớp.</p>
                                </li>

                                {{-- Lựa chọn CUỐI: thẻ thuộc ngân hàng chưa có trong danh sách.
                                     Lưu `bank_id = NULL`, KHÔNG tạo bank giả. --}}
                                <li role="option" class="border-t border-gray-100 mt-1 pt-1" :aria-selected="form.bank_id === '' ? 'true' : 'false'">
                                    <button type="button" @click="pickBank('')" data-testid="bank-other-option"
                                            class="w-full min-h-12 px-4 py-2.5 text-left text-gray-500">
                                        Ngân hàng khác
                                    </button>
                                </li>
                            </ul>
                        </div>

                        <p class="text-xs text-gray-500">
                            Gõ tên hoặc mã ngân hàng để tìm. Chọn <span class="font-medium">Ngân hàng khác</span>
                            nếu thẻ thuộc ngân hàng chưa có trong danh sách — bạn có thể cập nhật sau.
                        </p>
                    </div>

                    {{-- Kỳ sao kê: chọn ngày bắt đầu ⇒ ngày kết thúc tự tính --}}
                    <fieldset class="space-y-1.5">
                        <legend class="text-sm font-semibold text-gray-700">Kỳ sao kê</legend>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div class="space-y-1.5">
                                <label for="cc-period-start" class="block text-xs text-gray-500">Ngày mở chu kỳ</label>
                                <x-vi-date id="cc-period-start" model="form.statement_period_start" change="onPeriodStartChange()"
                                       class="w-full h-12 rounded-xl border-gray-300 text-base px-4 shadow-sm focus:border-emerald-500 focus:ring-emerald-500" />
                            </div>
                            <div class="space-y-1.5">
                                <span class="block text-xs text-gray-500">Ngày kết thúc (tự tính)</span>
                                {{-- readonly: server mới là nơi quyết định, xem header file. --}}
                                <input type="text" :value="periodEnd" readonly tabindex="-1"
                                       class="w-full h-12 rounded-xl border-gray-200 bg-gray-50 text-base px-4 text-gray-500">
                            </div>
                        </div>
                        <p class="text-xs text-gray-500">
                            Chu kỳ lặp lại hằng tháng theo ngày mở này. Ví dụ mở ngày 7 ⇒ kỳ 07/09 → 06/10, 07/10 → 06/11.
                        </p>
                    </fieldset>

                    {{-- Ngày thanh toán + hạn chót giao dịch --}}
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div class="space-y-1.5">
                            <label for="cc-due-day" class="block text-sm font-semibold text-gray-700">Ngày thanh toán sao kê</label>
                            <input id="cc-due-day" type="number" inputmode="numeric" min="1" max="31" x-model="form.payment_due_day"
                                   class="w-full h-12 rounded-xl border-gray-300 text-base px-4 shadow-sm focus:border-emerald-500 focus:ring-emerald-500">
                            <p class="text-xs text-gray-500">Ngày trong tháng (1–31).</p>
                        </div>
                        <div class="space-y-1.5">
                            <label for="cc-deadline-day" class="block text-sm font-semibold text-gray-700">Hạn chót giao dịch</label>
                            <input id="cc-deadline-day" type="number" inputmode="numeric" min="1" max="31" x-model="form.spending_deadline_day"
                                   class="w-full h-12 rounded-xl border-gray-300 text-base px-4 shadow-sm focus:border-emerald-500 focus:ring-emerald-500">
                            <p class="text-xs text-gray-500">Thời điểm hạn chót chi tiêu để kịp lên giao dịch. Để trống nếu không cần thiết.</p>
                        </div>
                    </div>

                    {{-- ═══ Hạn mức tín dụng ═══
                         Dữ liệu RIÊNG của thẻ: `credit_card_user_cards.credit_limit`
                         (decimal(16,2), NULL = chưa khai). KHÔNG lấy từ ngân hàng,
                         không lấy từ policy, không lấy từ product.

                         Đứng TRƯỚC "Số tiền mong muốn chi tiêu" vì hai ô rất dễ nhầm:
                         hạn mức là con số ngân hàng cho phép, còn mục tiêu chi là
                         con số user tự đặt. --}}
                    <div class="space-y-1.5">
                        <label for="cc-credit-limit" class="block text-sm font-semibold text-gray-700">Hạn mức tín dụng</label>
                        <x-credit-card.money-input
                            id="cc-credit-limit"
                            expr="form.credit_limit"
                            example="50000000"
                            class="w-full h-12 rounded-xl border-gray-300 text-base px-4 shadow-sm focus:border-emerald-500 focus:ring-emerald-500" />
                        <p class="text-xs text-gray-500">
                            Hạn mức ngân hàng cấp cho thẻ này. Để trống nếu chưa biết — hệ thống <strong>không</strong> suy ra từ ngân hàng hay chính sách.
                        </p>
                    </div>

                    {{-- Số tiền mong muốn chi tiêu --}}
                    <div class="space-y-1.5">
                        <label for="cc-desired" class="block text-sm font-semibold text-gray-700">Số tiền mong muốn chi tiêu</label>
                        <x-credit-card.money-input
                            id="cc-desired"
                            expr="form.desired_spend"
                            example="20000000"
                            class="w-full h-12 rounded-xl border-gray-300 text-base px-4 shadow-sm focus:border-emerald-500 focus:ring-emerald-500" />
                        <p class="text-xs text-gray-500">Mục tiêu cá nhân của bạn, khác với hạn mức thẻ.</p>
                    </div>

                    {{-- ═══ Phí thường niên ═══
                         Cấu hình RIÊNG của thẻ (`credit_card_user_cards.annual_fee`,
                         `annual_fee_waiver_spend`, `next_annual_fee_date`). Cả ba ô
                         TUỲ CHỌN — để trống lưu `NULL`, không phải 0. Dữ liệu này để
                         module "Phí thường niên" dùng về sau, hiện CHƯA tính toán gì. --}}
                    <fieldset class="space-y-3 border-t border-gray-100 pt-4">
                        <legend class="text-sm font-semibold text-gray-700">Phí thường niên</legend>
                        <p class="text-xs text-emerald-700 rounded-lg bg-emerald-50 px-3 py-2" x-show="form.fee_hint" x-cloak x-text="form.fee_hint" data-testid="cc-fee-hint"></p>

                        <div class="space-y-1.5">
                            <label for="cc-annual-fee" class="block text-sm font-semibold text-gray-700">Phí thường niên</label>
                            <x-credit-card.money-input
                                id="cc-annual-fee"
                                expr="form.annual_fee"
                                example="500000"
                                class="w-full h-12 rounded-xl border-gray-300 text-base px-4 shadow-sm focus:border-emerald-500 focus:ring-emerald-500" />
                            <p class="text-xs text-gray-500">Phí thường niên hằng năm của thẻ. Ví dụ: 500.000đ/năm. Để trống nếu chưa biết.</p>
                        </div>

                        <div class="space-y-1.5">
                            <label for="cc-annual-fee-waiver-spend" class="block text-sm font-semibold text-gray-700">Chi tiêu cần đạt</label>
                            <x-credit-card.money-input
                                id="cc-annual-fee-waiver-spend"
                                expr="form.annual_fee_waiver_spend"
                                example="60000000"
                                class="w-full h-12 rounded-xl border-gray-300 text-base px-4 shadow-sm focus:border-emerald-500 focus:ring-emerald-500" />
                            <p class="text-xs text-gray-500">Tổng chi tiêu cần đạt để đáp ứng điều kiện miễn phí thường niên. Ví dụ: 60.000.000đ. Để trống nếu chưa biết.</p>
                        </div>

                        <div class="space-y-1.5">
                            <label for="cc-next-annual-fee-date" class="block text-sm font-semibold text-gray-700">Ngày tính phí tiếp theo</label>
                            <x-vi-date id="cc-next-annual-fee-date" model="form.next_annual_fee_date"
                                   class="w-full h-12 rounded-xl border-gray-300 text-base px-4 shadow-sm focus:border-emerald-500 focus:ring-emerald-500" />
                            <p class="text-xs text-gray-500">Ngày dự kiến ngân hàng tính phí thường niên tiếp theo. Để trống nếu chưa biết.</p>
                        </div>
                    </fieldset>

                    {{-- Khuyến mãi --}}
                    <div class="space-y-1.5">
                        <label for="cc-promo" class="block text-sm font-semibold text-gray-700">Thông tin khuyến mãi</label>
                        <textarea id="cc-promo" rows="3" maxlength="2000" x-model="form.promotion_info"
                                  placeholder="Ưu đãi, mã giảm giá, chương trình thưởng của thẻ…"
                                  class="w-full rounded-xl border-gray-300 text-base px-4 py-3 shadow-sm focus:border-emerald-500 focus:ring-emerald-500"></textarea>
                    </div>

                    {{-- Ghi chú --}}
                    <div class="space-y-1.5">
                        <label for="cc-note" class="block text-sm font-semibold text-gray-700">Ghi chú</label>
                        <textarea id="cc-note" rows="2" maxlength="1000" x-model="form.note"
                                  class="w-full rounded-xl border-gray-300 text-base px-4 py-3 shadow-sm focus:border-emerald-500 focus:ring-emerald-500"></textarea>
                    </div>

                    {{-- ═══ Chính sách hoàn tiền ═══
                     Sửa thẻ: mở ra thấy chính sách ĐANG CHẠY ở chế độ chỉ đọc; muốn sửa
                     thì bấm "✏️ Chỉnh sửa", lúc đó mới hiện ô chọn mẫu + ô nhập + Lưu/Huỷ.
                     Thêm thẻ: chưa có gì để "xem" nên vào thẳng chế độ sửa. --}}
                <section class="bg-white rounded-2xl shadow-sm border border-gray-100 p-4 sm:p-5 space-y-4">
                    <div>
                        <h3 class="font-bold text-gray-800 text-base">🎯 Chính sách hoàn tiền</h3>
                        <p class="text-sm text-gray-700 mt-1" data-testid="policy-template-guide">
                            Chọn chính sách hoàn tiền theo <strong>template mẫu</strong> phù hợp cho thẻ của bạn.
                            Template này theo chính sách ngân hàng, <strong>không cần điều chỉnh</strong> nếu không có gì đặc biệt.
                        </p>
                        <p class="text-xs text-gray-500 mt-1">
                            Hệ thống <strong>sao chép</strong> mẫu thành bản riêng cho thẻ này — mẫu gốc
                            không bị thay đổi. Thẻ và chính sách được lưu <strong>cùng một lần</strong>.
                        </p>
                    </div>

                    {{-- ═══ TÓM TẮT ═══
                         Đọc thẳng từ `policyEditor` — cùng state object mà ô nhập bên dưới
                         ghi vào. Không có bản sao riêng để lệch. Hiện ở CẢ HAI chế độ. --}}
                    <template x-if="policyEditor">
                        <div class="rounded-xl border-2 border-emerald-200 bg-emerald-50/60 p-4 space-y-3 min-w-0"
                             data-testid="policy-summary">
                            <div class="flex items-start justify-between gap-2">
                                <div class="min-w-0">
                                    <p class="text-[11px] font-bold uppercase tracking-wide text-emerald-700">Tóm tắt</p>
                                    <p class="text-sm font-bold text-gray-900 break-words" x-text="policyEditor.meta.name"></p>
                                </div>
                                <span class="shrink-0 rounded-full bg-white px-2 py-1 text-[11px] font-semibold text-emerald-700 border border-emerald-200"
                                      x-text="policyEditor.tiers.length + ' bậc'"></span>
                            </div>

                            <p class="text-xs text-gray-600" x-text="policySourceLabel()"></p>

                            <p class="text-xs text-gray-600" x-show="policyEditor.spend_qualification !== null">
                                🚦 Điều kiện hoàn tiền đặc biệt: <span class="font-semibold text-gray-800" x-text="spendQualificationSummary()"></span>
                            </p>
                            <p class="text-xs text-gray-600" x-show="policyEditor.spend_qualification === null">
                                🚦 Điều kiện hoàn tiền đặc biệt: <span class="font-semibold text-gray-800">Không sử dụng</span>
                            </p>
                            {{-- Mốc chi theo danh mục (spend_from của quy tắc) — chỉ áp cho danh mục đó. --}}
                            <template x-for="th in policyEditor.categoryThresholds()" :key="'th' + th.key">
                                <p class="text-xs text-gray-600 break-words" data-testid="policy-summary-threshold">
                                    📍 <span class="font-semibold text-gray-800" x-text="policyEditor.thresholdRuleLabel(th.rule) + ' ' + rulePercent(th.rule)"></span>
                                    <span x-text="policyEditor.thresholdText(th.rule) ? 'áp dụng khi ' + policyEditor.thresholdText(th.rule) : '(chưa nhập mốc)'"></span>
                                </p>
                            </template>

                            <template x-for="(tier, i) in policyEditor.tiers" :key="'t' + i">
                                <div class="rounded-lg bg-white border border-gray-200 p-3 space-y-2">
                                    <div class="min-w-0">
                                        <p class="text-sm font-semibold text-gray-800 break-words" x-text="tier.name || ('Bậc ' + (i + 1))"></p>
                                        <p class="text-[11px] text-gray-500 break-words" x-text="tierRange(tier)"></p>
                                        <p class="text-[11px] text-gray-600 break-words" x-text="tierCapLine(tier)"></p>
                                    </div>

                                    <ul class="space-y-1">
                                        <template x-for="(rule, ri) in enabledRules(tier)" :key="'r' + ri">
                                            <li class="flex items-baseline justify-between gap-2 text-xs">
                                                <span class="min-w-0 break-words text-gray-700" x-text="ruleLabel(rule)"></span>
                                                <span class="shrink-0 text-right">
                                                    <span class="font-semibold text-emerald-700" x-text="rulePercent(rule)"></span>
                                                    <span class="block text-[10px] text-gray-500" x-text="ruleCapLine(rule)"></span>
                                                </span>
                                            </li>
                                        </template>
                                    </ul>
                                </div>
                            </template>
                        </div>
                    </template>

                    {{-- ═══ DANH MỤC TUỲ CHỌN ═══ (Cake, VPBank Flex, Spark…) — admin soạn ở
                         `option_hint` của template. Nhắc người dùng chỉnh lại danh mục theo
                         lựa chọn đã đăng ký với ngân hàng. --}}
                    <div x-show="activeTemplate?.option_hint" x-cloak
                         class="rounded-xl border-2 border-amber-300 bg-amber-50 p-4 space-y-2"
                         data-testid="policy-option-hint">
                        <p class="text-sm font-bold text-amber-800">🎛 Thẻ có danh mục tuỳ chọn — hãy lựa chọn lại</p>
                        <p class="text-xs text-amber-900 whitespace-pre-line" x-text="activeTemplate?.option_hint"></p>
                        <button type="button" @click="openOptionEditor()"
                                class="h-10 px-4 rounded-xl bg-amber-500 hover:bg-amber-600 text-white text-sm font-semibold">
                            Chỉnh danh mục
                        </button>
                    </div>

                    {{-- ═══ CHẾ ĐỘ CHỈ ĐỌC ═══
                         Không khoá bằng `readonly`/`disabled` cứng: bấm nút này sẽ mở khoá
                         ngay, nên state phải quyết định chứ không phải thuộc tính DOM. --}}
                    <div x-show="policyReadonly" class="rounded-xl border border-gray-200 p-4 space-y-3 min-w-0"
                         data-testid="policy-readonly">
                        <p class="text-xs text-gray-600">
                            <span x-show="!policyEditor">Thẻ này chưa có chính sách nào.</span>
                            <span x-show="policyEditor">Đang xem chính sách đang chạy. Bậc, tỷ lệ hoàn và
                                giới hạn đều khoá — bấm nút bên dưới để sửa.</span>
                        </p>
                        <button type="button" @click="startPolicyEdit()" data-testid="policy-edit-toggle"
                                class="w-full h-12 rounded-xl border-2 border-emerald-500 text-base font-bold text-emerald-700 hover:bg-emerald-50">
                            ✏️ Chỉnh sửa
                        </button>
                    </div>

                    {{-- ═══ KHU VỰC CẤU HÌNH ═══
                         Ở đây KHÔNG dựng lại form bậc/rule: partial dưới đây là bản canonical
                         dùng chung với trang quản trị, nên form Thẻ và trang admin không
                         thể lệch nhau về bất biến target, ô cap hay cách gửi payload.

                         `hosted` ⇒ partial không sinh `x-data` và KHÔNG có nút lưu: nút
                         "Lưu thẻ" dính đáy form là nút lưu DUY NHẤT (một transaction
                         ghi cả thẻ lẫn chính sách).

                         Editor LUÔN render — kể cả lúc chỉ đọc — để người dùng thấy toàn
                         bộ cấu hình đang chạy. Chỉ có `policyEditor.viewMode` khoá ô nhập;
                         nó là state của chính editor nên đổi cờ là mọi `:disabled` /
                         `x-show="!viewMode"` trong partial tự theo, không cần render lại.
                         Ô chọn mẫu và nút Huỷ thì chỉ hiện khi đang sửa.

                         Lưu KHÔNG nằm ở đây: nút "Lưu thẻ" dính đáy form là nút lưu DUY
                         NHẤT, gửi thẻ + policy trong cùng một transaction. --}}
                    <div class="space-y-4 min-w-0">
                        {{-- Chọn mẫu, nằm TRONG khu vực chỉnh sửa. Không cần lưu thẻ trước:
                             mọi thứ đi trong payload của nút "Lưu thẻ". --}}
                        <div x-show="!policyReadonly" class="rounded-xl border border-gray-200 p-4 space-y-2 min-w-0">
                            {{-- Combo box có Ô TÌM (cùng kiểu ô chọn ngân hàng): 53+ mẫu thì
                                 <select> thuần quá dài để cuộn. Gõ ký tự nào lọc ngay theo tên
                                 mẫu, ngân hàng, từ khoá sản phẩm — bỏ dấu (`ccNormalizeSearch`). --}}
                            <div class="space-y-1.5 relative" @click.outside="closeTemplatePicker()">
                                <span class="block text-sm font-semibold text-gray-700">Chọn chính sách</span>
                                <button type="button"
                                        id="cc-template"
                                        data-testid="policy-template-select"
                                        @click="toggleTemplatePicker()"
                                        :aria-expanded="templatePickerOpen ? 'true' : 'false'"
                                        aria-haspopup="listbox"
                                        class="w-full min-h-12 rounded-xl border border-gray-300 bg-white text-base px-4 py-3 shadow-sm flex items-center justify-between gap-2 text-left focus:border-emerald-500 focus:ring-emerald-500">
                                    <span class="truncate" :class="policy.template_id ? 'text-gray-800' : 'text-gray-400'"
                                          x-text="selectedTemplateLabel"></span>
                                    <span class="shrink-0 text-gray-400" aria-hidden="true" x-text="templatePickerOpen ? '▴' : '▾'"></span>
                                </button>

                                <div x-show="templatePickerOpen" x-cloak
                                     @keydown.escape.stop="closeTemplatePicker()"
                                     class="absolute z-50 left-0 right-0 mt-1 rounded-xl border border-gray-200 bg-white shadow-lg overflow-hidden">
                                    <div class="p-2 border-b border-gray-100">
                                        <input type="search"
                                               x-ref="templateSearch"
                                               x-model="templateQuery"
                                               data-testid="policy-template-search"
                                               placeholder="Gõ để tìm: Shinhan, VIB, cashback, shopee…"
                                               autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false"
                                               class="w-full min-h-12 rounded-lg border border-gray-300 text-base px-3 py-2 focus:border-emerald-500 focus:ring-emerald-500">
                                    </div>

                                    <ul role="listbox" class="max-h-[min(20rem,50vh)] overflow-y-auto overscroll-contain py-1">
                                        <li role="option">
                                            <button type="button" @click="pickTemplate('')"
                                                    class="w-full min-h-11 px-4 py-2 text-left text-sm"
                                                    :class="!policy.template_id ? 'bg-emerald-50 text-emerald-700 font-semibold' : 'text-gray-500'">
                                                — Không dùng chính sách —
                                            </button>
                                        </li>

                                        <template x-for="group in templateGroups" :key="group.key">
                                            <li>
                                                <p class="px-4 pt-2 pb-1 text-[11px] font-bold uppercase tracking-wide text-gray-400" x-text="group.label"></p>
                                                <ul>
                                                    {{-- Chỉ dựng mục khi ô chọn đang mở (tránh ~250 phần tử ẩn mỗi lần mở trang). --}}
                                                    <template x-for="t in (templatePickerOpen ? group.items : [])" :key="group.key + t.id">
                                                        <li role="option" :aria-selected="String(policy.template_id) === String(t.id) ? 'true' : 'false'">
                                                            <button type="button" @click="pickTemplate(t.id)"
                                                                    class="w-full min-h-11 px-4 py-2 text-left text-sm flex items-center justify-between gap-2"
                                                                    :class="String(policy.template_id) === String(t.id)
                                                                        ? 'bg-emerald-50 text-emerald-700 font-semibold'
                                                                        : 'text-gray-700 active:bg-gray-50 hover:bg-gray-50'">
                                                                <span class="min-w-0 break-words" x-text="(t.is_system ? '🏦 ' : '👤 ') + t.name"></span>
                                                                <span class="shrink-0 text-xs text-gray-400" x-text="templateBankShort(t)"></span>
                                                            </button>
                                                        </li>
                                                    </template>
                                                </ul>
                                            </li>
                                        </template>

                                        <li x-show="templateGroups.length === 0" x-cloak>
                                            <p class="px-4 py-3 text-sm text-gray-400" data-testid="policy-template-empty">Không tìm thấy chính sách nào khớp.</p>
                                        </li>
                                    </ul>
                                </div>
                                <p class="text-xs text-gray-500">
                                    Chọn đúng chính sách theo dòng thẻ của bạn. Nhóm “Gợi ý” là các mẫu khớp ngân hàng và tên thẻ đang nhập.
                                    Chọn mẫu khác sẽ nạp cấu hình của mẫu đó; mẫu gốc không bị đổi.
                                </p>

                                {{-- Mẫu hệ thống có ràng buộc ngân hàng/tên sản phẩm trong khi
                                     thẻ đang nhập không khớp (vd. VIB Max Card Visa). Đổi ngân
                                     hàng/tên sau khi chọn mẫu ⇒ mẫu biến mất khỏi dropdown nhưng
                                     vẫn đang được chọn — phải nói rõ kẻo lưu thẻ khi không ngờ
                                     (server chặn 422, nhưng báo sớm đỡ sốc hơn). --}}
                                <div x-show="selectedTemplateHidden" x-cloak
                                     class="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-800"
                                     data-testid="template-inapplicable-warning">
                                    {{-- `?.`: x-show của khối cha KHÔNG chặn Alpine tính biểu thức con ⇒ khi chưa có mẫu
                                         bị ẩn (null) mà đọc `.name` thì ném lỗi JS ở mỗi lần mở trang. --}}
                                    Chính sách hệ thống “<span x-text="selectedTemplateHidden?.name"></span>” chỉ áp dụng
                                    cho thẻ đúng ngân hàng và đúng tên sản phẩm.
                                    <span x-show="selectedTemplateHidden?.applicable_product_match">
                                        Tên thẻ phải chứa “<span x-text="selectedTemplateHidden?.applicable_product_match"></span>”.
                                    </span>
                                    Thẻ này đang không khớp — nếu lưu, máy chủ sẽ từ chối. Hãy chọn mẫu khác hoặc sửa ngân hàng/tên thẻ.
                                </div>
                            </div>

                            {{-- Danh mục tự chọn (Cake chọn 2, Flex chọn 1, FlexCard 1–3…): chọn ngay ở đây,
                                 không phải sửa quy tắc trong "Chi tiết". Server áp lựa chọn khi "Lưu thẻ". --}}
                            <template x-if="policy.choice">
                                <div class="border-t border-gray-100 pt-3 mt-1 space-y-3" data-testid="policy-choice">
                                    <div class="flex items-baseline justify-between gap-3">
                                        <span class="text-sm font-semibold text-gray-700">Danh mục tự chọn</span>
                                        <span class="text-xs text-gray-500 whitespace-nowrap" x-text="choiceCountLabel()"></span>
                                    </div>

                                    {{-- Chọn đúng N danh mục ⇒ N ô chọn; danh mục đã chọn ở ô này ẩn ở ô kia. --}}
                                    <template x-if="policy.choice.min === policy.choice.max">
                                        <div class="grid gap-3" :class="policy.choice.max > 1 ? 'min-[900px]:grid-cols-2' : ''">
                                            <template x-for="(pick, i) in policy.choice_picks" :key="'slot' + i">
                                                <label class="block space-y-1.5 min-w-0">
                                                    <span class="block text-xs font-medium text-gray-600"
                                                          x-text="policy.choice.max > 1 ? 'Danh mục tự chọn ' + (i + 1) : 'Nhóm hoàn tiền đã đăng ký'"></span>
                                                    <select x-model="policy.choice_picks[i]" :data-testid="'policy-choice-slot-' + i"
                                                            class="w-full min-h-12 rounded-xl border border-gray-300 bg-white text-base px-3 focus:border-emerald-500 focus:ring-emerald-500">
                                                        <option value="">— Chọn danh mục —</option>
                                                        <template x-for="o in choiceSlotOptions(i)" :key="o.key">
                                                            <option :value="o.key" :selected="o.key === policy.choice_picks[i]" x-text="choiceOptionText(o)"></option>
                                                        </template>
                                                    </select>
                                                </label>
                                            </template>
                                        </div>
                                    </template>

                                    {{-- Chọn từ min đến max ⇒ các ô tick dạng viên thuốc. --}}
                                    <template x-if="policy.choice.min !== policy.choice.max">
                                        <div class="flex flex-wrap gap-2">
                                            <template x-for="o in policy.choice.options" :key="o.key">
                                                <label class="min-h-11 inline-flex items-center gap-2 rounded-full border px-3 text-sm cursor-pointer"
                                                       :class="choiceSelected().includes(o.key) ? 'border-emerald-300 bg-emerald-50 text-emerald-800' : 'border-gray-300 text-gray-700'">
                                                    <input type="checkbox" class="rounded text-emerald-600 focus:ring-emerald-500"
                                                           :checked="choiceSelected().includes(o.key)"
                                                           :disabled="!choiceSelected().includes(o.key) && choiceSelected().length >= policy.choice.max"
                                                           @change="choiceToggle(o.key)">
                                                    <span x-text="choiceOptionText(o)"></span>
                                                </label>
                                            </template>
                                        </div>
                                    </template>

                                    <p class="text-xs text-gray-500" x-show="policy.choice.change_rule" x-text="policy.choice.change_rule"></p>

                                    {{-- Đổi lựa chọn trên thẻ đang dùng ⇒ hỏi áp dụng từ kỳ nào ở khối
                                         "Áp dụng chính sách mới từ" chung bên dưới (26/11/2026). --}}

                                    <p class="text-xs text-red-600" x-show="choiceError()" x-text="choiceError()" data-testid="policy-choice-error"></p>
                                </div>
                            </template>
                        </div>

                        {{-- Chế độ chỉ đọc (sửa thẻ, chưa bấm Chỉnh sửa): hiện lựa chọn đang áp dụng. --}}
                        <div x-show="policyReadonly && policy.choice" x-cloak class="rounded-xl border border-gray-200 px-4 py-3 text-sm flex flex-wrap items-baseline gap-x-2 gap-y-1">
                            <span class="font-semibold text-gray-700">Danh mục tự chọn:</span>
                            <span class="text-gray-800" x-text="choiceSummary()"></span>
                        </div>

                        {{-- Chi tiết cấu hình gập lại mặc định: tóm tắt phía trên đã đủ
                             cho đa số người dùng (mẫu theo chính sách ngân hàng). --}}
                        <button type="button" x-show="policyEditor" @click="policyDetailsOpen = !policyDetailsOpen"
                                data-testid="policy-details-toggle"
                                class="w-full h-11 rounded-xl border border-gray-300 text-sm font-semibold text-gray-700 hover:bg-gray-50 flex items-center justify-center gap-1">
                            <span x-text="policyDetailsOpen ? 'Thu gọn chi tiết' : 'Chi tiết'"></span>
                            <span aria-hidden="true" x-text="policyDetailsOpen ? '▴' : '▾'"></span>
                        </button>

                        <template x-if="policyEditor">
                            <div x-show="policyDetailsOpen" class="rounded-xl border border-gray-200 p-4 space-y-4 min-w-0" data-testid="policy-editor">
                                @include('credit-card.partials.policy-editor', [
                                    'hosted' => true,
                                    // Mọi binding của editor trỏ vào `policyEditor.*` trên
                                    // component cha ⇒ tóm tắt và ô nhập dùng CHUNG một state.
                                    'scopePrefix' => 'policyEditor.',
                                    // "Mô tả"/"Trạng thái" thuộc TEMPLATE, policy riêng của
                                    // thẻ không có hai field đó.
                                    'showTemplateMeta' => false,
                                    // "Tên chính sách"/"Ngày bắt đầu" do mẹ quyết định (tên hiện ở
                                    // tóm tắt, ngày lấy theo kỳ sao kê) ⇒ không cho gõ tay.
                                    'showPolicyMeta' => false,
                                    // Vạch Min-Spend thì NGƯỜI DÙNG được gõ: copy từ mẫu
                                    // rồi chỉnh riêng cho thẻ này. Ô này nằm ngoài
                                    // `$showPolicyMeta` nên bật riêng, không mở lại
                                    // "Tên chính sách"/"Ngày bắt đầu".
                                    'showMinSpend' => true,
                                    // Nguồn "Điều kiện hoàn tiền đặc biệt": dropdown mẫu.
                                    'spendQualificationTemplates' => $spendQualificationTemplates,
                                ])
                            </div>
                        </template>

                        {{-- Huỷ chỉ trả lại cấu hình trước khi sửa (client-side, KHÔNG gọi mạng).
                             Việc LƯU là của nút "Lưu thẻ" dính đáy form — thẻ và
                             chính sách đi trong cùng MỘT transaction. --}}
                        {{-- Đổi chính sách (chọn mẫu khác / chọn lại mẫu / sửa con số / đổi danh mục tự chọn)
                             trên thẻ ĐÃ CÓ chính sách ⇒ hỏi áp dụng từ kỳ nào (user chốt 26/11/2026). --}}
                        <fieldset x-show="policyNeedsApplyFrom()" x-cloak class="rounded-xl border border-amber-200 bg-amber-50/60 p-3 space-y-2"
                                  data-testid="policy-apply-from">
                            <legend class="sr-only">Áp dụng chính sách mới từ</legend>
                            <p class="text-sm font-semibold text-gray-800">Áp dụng chính sách mới từ</p>
                            <div class="grid gap-2">
                                <template x-for="opt in [
                                    { v: 'current', t: 'Kỳ hiện tại', d: applyFromDates().start ? 'Kỳ ' + applyFromDates().start + ' – ' + applyFromDates().end + ' tính lại theo chính sách mới; các kỳ trước giữ chính sách cũ' : 'Kỳ đang mở tính lại theo chính sách mới; các kỳ trước giữ chính sách cũ' },
                                    { v: 'next', t: 'Kỳ sau', d: applyFromDates().next ? 'Từ ' + applyFromDates().next + '; kỳ này và các kỳ trước giữ chính sách cũ' : 'Kỳ này và các kỳ trước giữ chính sách cũ' },
                                    { v: 'all', t: 'Tất cả các kỳ (tôi chọn nhầm chính sách)', d: 'Mọi kỳ, kể cả các kỳ trước, tính lại theo chính sách mới' },
                                ]" :key="opt.v">
                                    <label class="min-h-12 flex items-center gap-3 rounded-xl border bg-white px-3 py-2 cursor-pointer"
                                           :class="policy.apply_from === opt.v ? 'border-emerald-300 bg-emerald-50' : 'border-gray-300'">
                                        <input type="radio" name="policy-apply-from" :value="opt.v" x-model="policy.apply_from"
                                               :data-testid="'policy-apply-from-' + opt.v" class="text-emerald-600 focus:ring-emerald-500">
                                        <span class="flex flex-col min-w-0">
                                            <span class="text-sm font-semibold text-gray-800" x-text="opt.t"></span>
                                            <span class="text-xs text-gray-500" x-text="opt.d"></span>
                                        </span>
                                    </label>
                                </template>
                            </div>
                        </fieldset>

                        <div x-show="!policyReadonly && form.id" data-testid="policy-actions">
                            <button type="button" @click="cancelPolicyEdit()"
                                    class="w-full h-12 rounded-xl border border-gray-300 text-base font-semibold text-gray-600">
                                Huỷ chỉnh sửa
                            </button>
                        </div>
                    </div>

                    {{-- ═══ LƯU Ý ═══ (loại trừ MCC, loại trừ danh mục/sàn…) — admin soạn ở
                         `user_notice` của template; hiện ở cuối khối chính sách. --}}
                    <div x-show="activeTemplate?.user_notice" x-cloak
                         class="rounded-xl border border-sky-200 bg-sky-50 p-4 space-y-1"
                         data-testid="policy-user-notice">
                        <p class="text-sm font-bold text-sky-800">📌 Lưu ý</p>
                        <p class="text-xs text-sky-900 whitespace-pre-line break-words" x-text="activeTemplate?.user_notice"></p>
                    </div>

                    {{-- Lịch sử chính sách của thẻ — CHỈ ĐỌC. Luôn hiện khi sửa thẻ
                         (cả chế độ chỉ đọc lẫn chỉnh sửa): người dùng cần thấy thẻ
                         đang chạy chính sách nào và "đổi chính sách" tạo dòng mới
                         như thế nào. Dữ liệu nạp riêng lúc `openEdit`, không phụ
                         thuộc cấu hình đang sửa. --}}
                    <div x-show="form.id" class="rounded-xl border border-gray-200 p-4 space-y-3 min-w-0"
                         data-testid="policy-history">
                        <h3 class="text-sm font-bold text-gray-800">Lịch sử chính sách</h3>

                        <p x-show="policyHistory.length === 0" class="text-xs text-gray-600" data-testid="policy-history-empty">
                            Thẻ chưa có lịch sử chính sách hoàn tiền.
                        </p>

                        <ol x-show="policyHistory.length > 0" class="space-y-2">
                            <template x-for="row in policyHistory" :key="row.policy_id">
                                <li class="rounded-lg bg-gray-50 px-3 py-2 text-sm"
                                    :data-testid="'policy-history-row-' + row.policy_id">
                                    <div class="flex items-start justify-between gap-2">
                                        <div class="min-w-0">
                                            <p class="truncate font-semibold text-gray-800" x-text="row.name"></p>
                                            <p class="text-xs text-gray-500">
                                                <span x-show="row.template_name" x-text="'Mẫu: ' + row.template_name"></span>
                                                <span x-show="row.previous_name" x-text="' · Đổi từ: ' + row.previous_name"></span>
                                            </p>
                                            <p class="text-xs text-gray-500">
                                                <template x-if="row.effective_to && row.effective_from && row.effective_to < row.effective_from">
                                                    <span>Đã được thay thế bằng chính sách sau (không áp dụng cho kỳ nào)</span>
                                                </template>
                                                <template x-if="!(row.effective_to && row.effective_from && row.effective_to < row.effective_from)">
                                                    <span>Hiệu lực <span x-text="row.is_first ? 'từ đầu' : (row.effective_from ?? '—')"></span><span x-show="row.effective_to" x-text="' → ' + row.effective_to"></span></span>
                                                </template>
                                                <span> · Version <span x-text="row.version_no"></span></span>
                                            </p>
                                        </div>
                                        <span x-show="row.is_current"
                                              class="shrink-0 rounded-full bg-emerald-100 px-2 py-0.5 text-[11px] font-bold text-emerald-700">
                                            Đang chạy
                                        </span>
                                    </div>
                                    <p class="mt-1 text-[11px] text-gray-400">
                                        <span x-show="row.recorded_at"
                                              x-text="'Ghi nhận ' + new Date(row.recorded_at).toLocaleString('vi-VN')"></span>
                                    </p>
                                </li>
                            </template>
                        </ol>
                    </div>
                </section>
                </div>{{-- /vùng cuộn --}}

                {{-- Thanh hành động dính đáy: nút lớn, chạm bằng ngón cái, luôn thấy
                     dù form dài đến mấy. Nằm NGOÀI vùng cuộn nên flex đã giữ nó ở
                     đáy; `sticky bottom-0` giữ nguyên cho selector của test.

                     `shrink-0` giữ footer KHỎI CUỘN (nó là sibling của vùng cuộn).
                     Cộng `env(safe-area-inset-bottom)` để nút Lưu không bị thanh
                     điều hướng dưới của Safari che. `env(..., 0px)` để máy không có
                     safe-area thì về 0. --}}
                <div class="sticky bottom-0 shrink-0 px-4 sm:px-6 pt-3 bg-white/95 backdrop-blur border-t border-gray-100"
                     style="padding-bottom: calc(0.75rem + env(safe-area-inset-bottom, 0px));">
                    {{-- "Xoá thẻ" chỉ có khi sửa thẻ đã lưu: ẩn thẻ khỏi tài khoản
                         (soft delete), giao dịch/sao kê vẫn giữ trong DB. Đặt RIÊNG một
                         hàng phía trên, cách xa Huỷ/Lưu (mb-4 + đường kẻ) để tránh bấm nhầm. --}}
                    <div x-show="form.id" class="mb-4 pb-4 border-b border-dashed border-gray-200">
                        <button type="button" @click="hideCard()" :disabled="busy"
                                data-testid="card-hide-button"
                                class="w-full h-12 rounded-2xl border-2 border-rose-500 bg-rose-50 text-base font-bold text-rose-700 hover:bg-rose-100 active:bg-rose-200 disabled:opacity-50 transition-colors inline-flex items-center justify-center gap-2">
                            <span aria-hidden="true">🗑️</span> Xoá thẻ
                        </button>
                    </div>
                    <div class="grid grid-cols-2 gap-2">
                        <button type="button" @click="closeForm()"
                                class="h-14 rounded-2xl border border-gray-300 text-base font-semibold text-gray-600">
                            Huỷ
                        </button>
                        <button type="submit" :disabled="busy"
                                class="h-14 rounded-2xl bg-emerald-500 hover:bg-emerald-600 active:bg-emerald-700 disabled:opacity-50 text-white text-base font-bold transition-colors">
                            Lưu thẻ
                        </button>
                    </div>
                </div>
            </form>
        </div>{{-- /màn hình nổi --}}
    </div>

    @once
        {{-- `ccMoney()` / `ccNumber()` dùng chung với Tổng quan — xem partial. --}}
        @include('credit-card.partials.money-js')
        {{-- `ccNormalizeSearch()` / `ccCardSearchMatchCount()` dùng chung với
             Tổng quan và Sao kê — xem partial. --}}
        @include('credit-card.partials.search-js')

        <script>
            /**
             * Bản sao của `UserCardService::statementPeriodEnd()` cho phần hiển thị
             * tức thì. Server vẫn là nơi quyết định giá trị lưu xuống — hàm này
             * chỉ để ô "Ngày kết thúc" đổi số ngay khi chọn ngày bắt đầu.
             *
             * Công thức: `end = start + 1 tháng − 1 ngày`, neo theo ngày bắt đầu.
             * Ngày bắt đầu rơi vào 29–31 mà tháng sau ngắn hơn thì neo vào NGÀY CUỐI
             * tháng sau, khớp với `addMonthNoOverflow()` + `endOfMonth()` bên PHP:
             *   01/01 → 31/01   15/01 → 14/02   30/01 → 27/02   31/12 → 30/01
             */
            function ccPeriodEnd(start) {
                if (!start) return '';

                const from = new Date(`${start}T00:00:00`);
                if (Number.isNaN(from.getTime())) return '';

                // `getMonth()` là 0-based ⇒ +1 là tháng kế tiếp. Với tháng 12,
                // `new Date(y, 12, 1)` tự lùi sang 01/01 của năm sau — đúng ý định.
                const next = new Date(from.getFullYear(), from.getMonth() + 1, 1);

                // Ngày cuối của tháng kế tiếp: ngày 0 của tháng SAU tháng kế tiếp.
                const lastDay = new Date(next.getFullYear(), next.getMonth() + 1, 0).getDate();
                const anchor = from.getDate() <= lastDay ? from.getDate() : lastDay;

                const end = new Date(next.getFullYear(), next.getMonth(), anchor);
                end.setDate(end.getDate() - 1);

                return localDate(end);
            }

            /**
             * Ngày hôm nay theo GIỜ ĐỊA PHƯƠNG, dạng `YYYY-MM-DD`.
             *
             * KHÔNG dùng `toISOString()`: nó đổi sang UTC nên với giờ VN (UTC+7),
             * từ 00:00–07:00 sẽ trả về HÔM QUA. Ngày sao kê lệch một ngày là sai.
             */
            function localToday() {
                const now = new Date();
                const month = String(now.getMonth() + 1).padStart(2, '0');
                const day = String(now.getDate()).padStart(2, '0');

                return `${now.getFullYear()}-${month}-${day}`;
            }

            /** `Date` → `YYYY-MM-DD` theo giờ địa phương (xem `localToday`). */
            function localDate(date) {
                const month = String(date.getMonth() + 1).padStart(2, '0');
                const day = String(date.getDate()).padStart(2, '0');

                return `${date.getFullYear()}-${month}-${day}`;
            }

            /**
             * Form trống cho thẻ mới / sau khi đóng form.
             *
             * PHẢI là hàm đứng riêng, KHÔNG phải method của object component.
             * `x-data="creditCardManager({...})"` gọi hàm này như một hàm trần nên
             * `this` lúc đó KHÔNG phải component — `this.blankForm()` trong object
             * literal sẽ ném `TypeError` ngay lúc Alpine khởi tạo và làm chết toàn
             * bộ trang (kể cả nút "+ Thêm thẻ"). Xem `categories.blade.php` với
             * `form: { mode: 'create', ... }` — một literal, cũng không cần `this`.
             *
             * `open` phải có mặt: nếu thiếu thì `form.open` là `undefined`, nút
             * "+ Thêm thẻ" (`x-show="! form.open"`) luôn hiện còn form
             * (`x-show="form.open"`) không bao giờ mở. Giống cách `policy` khai.
             */
            function ccBlankCardForm() {
                return {
                    open: false,
                    id: null,
                    name: '',
                    bank_id: '',
                    statement_period_start: '',
                    statement_period_end: '',
                    payment_due_day: 25,
                    spending_deadline_day: '',
                    credit_limit: '',
                    desired_spend: '',
                    annual_fee: '',
                    annual_fee_waiver_spend: '',
                    next_annual_fee_date: '',
                    promotion_info: '',
                    note: '',
                    // Giá trị phí đã TỰ ĐIỀN từ gợi ý (không gửi lên server) — để đổi mẫu
                    // thì thay gợi ý cũ, nhưng không bao giờ ghi đè số user tự nhập.
                    fee_autofill: { annual_fee: null, annual_fee_waiver_spend: null },
                    fee_hint: '',
                };
            }

            /**
             * Trạng thái policy rỗng cho form thêm/sửa thẻ.
             *
             * Ở đây KHÔNG chứa cấu hình bậc/rule: cấu hình nằm trong `policyEditor`
             * (state của Policy Editor chính thức) để tóm tắt và ô nhập dùng chung
             * một nguồn sự thật. Field ở đây chỉ là "người dùng đang chọn/bửa gì".
             *
             * PHẢI là hàm đứng riêng như `ccBlankCardForm()`: `x-data` gọi hàm này
             * như hàm trần nên `this` lúc đó không phải component.
             */
            function ccBlankPolicyDraft() {
                return {
                    template_id: '',
                    // Id version đang chạy trên server (chỉ để hiển thị).
                    current_version_id: null,
                    current_version_no: null,
                    // Template mà chính sách ĐANG CHẠY của thẻ clone từ — để hiện
                    // "Lưu ý"/"Danh mục tuỳ chọn" khi chưa chọn mẫu mới.
                    source_template_id: null,
                    // Danh mục tự chọn: cấu hình của mẫu (null = mẫu không cho chọn), lựa chọn
                    // đang chọn trên form, lựa chọn đang áp dụng khi mở form, và kỳ áp dụng.
                    choice: null,
                    choice_picks: [],
                    choice_original: [],
                    choice_from: 'current',
                    // Đổi chính sách trên thẻ ĐÃ CÓ chính sách: áp từ kỳ hiện tại / kỳ sau /
                    // tất cả các kỳ (`policy.apply_from`). `has_existing` + `baseline` (chữ ký
                    // cấu hình lúc nạp) để biết người dùng có thật sự đổi gì không.
                    apply_from: 'current',
                    has_existing: false,
                    baseline: null,
                };
            }

            /** `Y-m-d` ⇒ `dd/mm/yyyy` cho nhãn "Áp dụng từ". */
            function ccChoiceDate(value) {
                const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(value ?? ''));
                return m ? `${m[3]}/${m[2]}/${m[1]}` : '';
            }

            /**
             * Ô nhập để trống ⇒ KHÔNG GIỚI HẠN ⇒ gửi `null`, không gửi `0`/`''`.
             *
             * Rất dễ sai: `Number('')` là 0, nên trả `''` thành 0 sẽ tạo trần 0 đồ
             * nghĩa "không được hoàn gì". Vì vậy chỉ `null`/`undefined`/chuỗi rỗng mới
             * thành `null`; chuỗi không phải số thì `null` để server báo lỗi.
             */
            function optionalNumber(value) {
                if (value === null || value === undefined || value === '') return null;

                const number = Number(value);

                return Number.isFinite(number) ? number : null;
            }

            /** Số tiền kiểu Việt Nam + tỷ lệ: nguồn duy nhất ở `partials/money-js`. */

            function creditCardManager(state) {                return {
                    banks: state.banks,
                    cards: state.cards,
                    templates: state.templates,
                    // Danh sách target cho Policy Editor, render sẵn từ server.
                    ruleCategories: state.ruleCategories ?? [],
                    ruleCombos: state.ruleCombos ?? [],
                    // Mẫu "Điều kiện hoàn tiền đặc biệt" hệ thống đang bật (kèm payload
                    // điều kiện để user sao chép về thẻ). Rỗng = ẩn dropdown nguồn.
                    spendQualificationTemplates: state.spendQualificationTemplates ?? [],

                    // Chỉ `manual` mới ghi `sort_order`; xem `CreditCardCardSortService`.
                    sortMode: state.sort_mode ?? 'manual',
                    reorderUrl: state.reorder_url ?? '',
                    reordering: false,

                    busy: false,
                    error: '',
                    notice: '',

                    // Ô tìm kiếm thẻ ở Quản lý thẻ. Lọc CLIENT-SIDE trên danh sách server
                    // đã sắp (xem `CreditCardCardSortService`): rỗng ⇒ hiện tất cả, gõ ⇒
                    // khớp tên HOẶC ngân hàng, bỏ dấu, không đổi thứ tự, không gọi mạng.
                    // Cùng convention với Tổng quan (`index.blade.php`) và Sao kê.
                    cardQuery: '',

                    // Tab trạng thái: 'all' | 'active' | 'closed' (đọc `data-status` của dòng thẻ).
                    statusFilter: 'all',

                    /** Dòng thẻ có khớp tab trạng thái + từ khoá không — dùng chung `ccNormalizeSearch`. */
                    cardMatches(el) {
                        if (this.statusFilter !== 'all' && el?.dataset?.status !== this.statusFilter) return false;

                        const keyword = ccNormalizeSearch(this.cardQuery);

                        if (keyword === '') return true;

                        return ccNormalizeSearch(el?.dataset?.cardSearch).includes(keyword);
                    },

                    /** Số dòng thẻ đang khớp từ khoá — để hiện empty state. */
                    get cardMatchCount() {
                        return ccCardSearchMatchCount(this, 'card-row');
                    },

                    isFirst(cardId) {
                        return this.cardsIndex(cardId) === 0;
                    },

                    isLast(cardId) {
                        return this.cardsIndex(cardId) === this.cards.length - 1;
                    },

                    cardsIndex(cardId) {
                        return this.cards.findIndex((card) => card.id === Number(cardId));
                    },

                    /**
                     * Đổi thứ tự một thẻ rồi ghi lại cả danh sách id.
                     *
                     * Gửi THỨ TỰ ĐẦY ĐỦ chứ không gửi "thẻ này lên 1 bậc": server
                     * đánh số lại từ 1, nên gửi cả danh sách mới không sinh ra khoảng
                     * trống. Xong thì tải lại trang để danh sách hiện đúng thứ tự
                     * server vừa lưu, thay vì giữ một bản sắp xếp riêng ở trình duyệt.
                     */
                    async moveCard(cardId, direction) {
                        if (this.sortMode !== 'manual' || this.reordering) return;

                        const from = this.cardsIndex(cardId);
                        const to = from + direction;

                        if (from < 0 || to < 0 || to >= this.cards.length) return;

                        const order = this.cards.map((card) => card.id);

                        order.splice(to, 0, ...order.splice(from, 1));

                        this.reordering = true;
                        this.error = '';
                        this.notice = '';

                        const response = await this.request(this.reorderUrl, {
                            method: 'PATCH',
                            body: JSON.stringify({ order }),
                        });

                        this.reordering = false;

                        if (! response) return;

                        window.location.reload();
                    },

                    // Trạng thái khoá cuộn trang phía sau + vị trí cuộn đã lưu, để
                    // đóng form lại trả nguyên trạng vị trí.
                    scrollLocked: false,
                    savedScrollY: 0,

                    // Combo box ngân hàng: mở/đóng + từ khoá tìm kiếm.
                    bankPickerOpen: false,
                    bankQuery: '',

                    form: ccBlankCardForm(),

                    /**
                     * Cấu hình policy ĐANG SỬA trên máy người dùng — là state của
                     * Policy Editor chính thức (`policyEditorState()` trong partial dùng
                     * chung), KHÔNG phải một bản draft riêng của form thẻ.
                     *
                     * `null` = chưa có cấu hình nào để hiện; object = đang sửa. Cả ô nhập
                     * lẫn tóm tắt đều đọc/ghi CHÍNH object này nên tóm tắt không bao
                     * giờ hiện khác với thứ đang sửa.
                     */
                    policy: ccBlankPolicyDraft(),
                    policyEditor: null,

                    /**
                     * Sửa thẻ: mở ra ở chế độ CHỈ ĐỌC, bấm "✏️ Chỉnh sửa" mới mở khoá.
                     * Thêm thẻ thì không có gì để "chỉ đọc" nên vào thẳng chế độ sửa.
                     *
                     * Cờ này KHÔNG đi vào payload — nó chỉ quyết định UI. Mọi thay đổi
                     * cấu hình đều đọc từ `policyEditor` giống hệt trước đây.
                     */
                    policyEditMode: true,

                    /**
                     * Bản cấu hình cần trả lại nếu người dùng bấm "Huỷ" trong khu vực
                     * chính sách. `null` = chưa vào chế độ sửa lần nào.
                     *
                     * Chụp lại OBJECT ĐANG SỬA, không chụp từ server: nếu không có gì để
                     * sửa thì Huỷ chỉ cần đóng chế độ sửa, không gọi mạng.
                     */
                    policySnapshot: null,

                    /**
                     * Lịch sử chính sách hoàn tiền của thẻ (mới → cũ), nạp khi mở
                     * form sửa thẻ từ `/the/{card}/lich-su-chinh-sach`. CHỈ ĐỌC —
                     * lịch sử là append-only, form không sửa được nó.
                     */
                    policyHistory: [],

                    /**
                     * Thẻ đang có + chưa vào chế độ sửa ⇒ khu vực chính sách ở chế độ
                     * chỉ đọc. Thêm thẻ luôn vào chế độ sửa (chưa có policy để xem).
                     */
                    get policyReadonly() {
                        return Boolean(this.form.id) && !this.policyEditMode;
                    },

                    /**
                     * Phần cấu hình chi tiết (editor bậc/quy tắc) gập lại mặc định — chỉ
                     * hiện tóm tắt; người dùng bấm "Chi tiết" mới xổ ra.
                     */
                    policyDetailsOpen: false,

                    /**
                     * Template đang hiện cho người dùng: mẫu vừa chọn trong dropdown, hoặc
                     * mẫu gốc của chính sách đang chạy. Nguồn của "Lưu ý"/"Danh mục tuỳ chọn".
                     */
                    get activeTemplate() {
                        const id = this.policy.template_id || this.policy.source_template_id;
                        if (!id || !this.policyEditor) return null;

                        return this.templates.find((t) => Number(t.id) === Number(id)) ?? null;
                    },

                    /** "Chỉnh danh mục" ở khối Danh mục tuỳ chọn: mở sửa + xổ chi tiết. */
                    openOptionEditor() {
                        if (this.policyReadonly) this.startPolicyEdit();
                        this.policyDetailsOpen = true;
                    },

                    /**
                     * Mẫu hệ thống KHỚP thẻ đang nhập (đúng ngân hàng + tên chứa từ khoá
                     * sản phẩm) — đưa lên nhóm "Gợi ý" đầu danh sách.
                     */
                    get suggestedTemplates() {
                        return this.templates.filter((t) => t.is_system && t.applicable_bank_id != null && this.templateUsable(t));
                    },

                    /**
                     * TẤT CẢ mẫu hệ thống còn lại (16/11/2026: không ẩn mẫu ngân hàng
                     * khác/tên không khớp nữa — người dùng tự chọn đúng thẻ của mình).
                     */
                    get systemTemplates() {
                        const suggested = new Set(this.suggestedTemplates.map((t) => t.id));

                        return this.templates
                            .filter((t) => t.is_system && !suggested.has(t.id))
                            .sort((a, b) => String(a.name).localeCompare(String(b.name), 'vi'));
                    },

                    get userTemplates() {
                        return this.templates.filter((t) => !t.is_system);
                    },

                    /**
                     * Ngân hàng đã chọn trên thẻ (số, hay `null` khi chưa chọn).
                     * Lọc mẫu theo ĐÚNG ngân hàng này chứ không theo chuỗi tìm.
                     */
                    get applicableBankId() {
                        if (this.form.bank_id === '' || this.form.bank_id === null || this.form.bank_id === undefined) {
                            return null;
                        }

                        return Number(this.form.bank_id);
                    },

                    /**
                     * Từ khoá sản phẩm từ TÊN THẺ đang nhập (vd. "max card visa").
                     */
                    get cardNameKeyword() {
                        return (this.form.name || '').trim().toLowerCase();
                    },

                    /**
                     * Mẫu hệ thống có ràng buộc "chỉ áp dụng cho ngân hàng/tên sản
                     * phẩm X" (vd. VIB Max Card Visa) thì chỉ khả dụng khi thẻ đang
                     * nhập khớp: đúng ngân hàng + tên thẻ chứa từ khoá sản phẩm.
                     * Mẫu không ràng buộc hoặc mẫu riêng của user ⇒ luôn khả dụng.
                     */
                    templateUsable(t) {
                        if (t.applicable_bank_id == null) return true;

                        if (this.applicableBankId === null) return false;
                        if (Number(t.applicable_bank_id) !== this.applicableBankId) return false;

                        if (!t.applicable_product_match) return true;
                        const keyword = String(t.applicable_product_match).trim().toLowerCase();

                        return keyword === '' || this.cardNameKeyword.includes(keyword);
                    },

                    /**
                     * Mẫu ĐANG CHỌN nhưng không còn khớp thẻ đang nhập (đổi ngân
                     * hàng/tên sau khi chọn). Trả mẫu đó để UI cảnh báo — nếu lưu,
                     * server chặn 422; người dùng nên biết sớm thay vì chờ submit.
                     */
                    get selectedTemplateHidden() {
                        // Không còn chặn theo ngân hàng/tên thẻ (16/11/2026) ⇒ mẫu đã
                        // chọn không bao giờ "bị ẩn". Giữ getter cho markup cũ.
                        return null;
                    },

                    // Combo box "Chọn chính sách": mở/đóng + từ khoá tìm.
                    templatePickerOpen: false,
                    templateQuery: '',

                    /** Mã ngân hàng của mẫu (VIB, STB…) — hiện cạnh tên và dùng để tìm. */
                    templateBankShort(t) {
                        if (t.applicable_bank_id == null) return '';
                        const bank = this.banks.find((b) => Number(b.id) === Number(t.applicable_bank_id));

                        return bank ? (bank.short_name || '') : '';
                    },

                    /** Khớp từ khoá (bỏ dấu) theo tên mẫu + ngân hàng + từ khoá sản phẩm. */
                    templateMatchesQuery(t) {
                        const keyword = ccNormalizeSearch(this.templateQuery);
                        if (keyword === '') return true;

                        const bank = this.banks.find((b) => Number(b.id) === Number(t.applicable_bank_id));
                        const haystack = ccNormalizeSearch([
                            t.name, t.applicable_product_match, bank?.name, bank?.short_name, ...(bank?.terms || []),
                        ].filter(Boolean).join(' '));

                        // Như ô ngân hàng: thêm khớp bỏ khoảng trắng ("vp bank" ↔ "VPBank").
                        const compact = keyword.replace(/[^a-z0-9]/g, '');

                        return keyword.split(/\s+/).every((word) => haystack.includes(word))
                            || (compact !== '' && haystack.replace(/[^a-z0-9]/g, '').includes(compact));
                    },

                    /** Nhóm hiển thị trong dropdown, đã lọc theo từ khoá; bỏ nhóm rỗng. */
                    get templateGroups() {
                        return [
                            { key: 'g', label: '🎯 Gợi ý cho thẻ này', items: this.suggestedTemplates },
                            { key: 's', label: '🏦 Tất cả chính sách hệ thống', items: this.systemTemplates },
                            { key: 'u', label: '👤 Mẫu của tôi', items: this.userTemplates },
                        ]
                            .map((group) => ({ ...group, items: group.items.filter((t) => this.templateMatchesQuery(t)) }))
                            .filter((group) => group.items.length > 0);
                    },

                    get selectedTemplateLabel() {
                        if (!this.policy.template_id) return '— Không dùng chính sách —';
                        const t = this.templates.find((x) => Number(x.id) === Number(this.policy.template_id));

                        return t ? (t.is_system ? '🏦 ' : '👤 ') + t.name : 'Đã chọn chính sách';
                    },

                    toggleTemplatePicker() {
                        this.templatePickerOpen = !this.templatePickerOpen;

                        if (this.templatePickerOpen) {
                            // Mở là focus ngay ô tìm để gõ luôn.
                            this.$nextTick(() => this.$refs.templateSearch?.focus());
                        }
                    },

                    closeTemplatePicker() {
                        this.templatePickerOpen = false;
                        this.templateQuery = '';
                    },

                    pickTemplate(id) {
                        this.policy.template_id = id === '' ? '' : String(id);
                        this.closeTemplatePicker();
                        this.fillBankFromTemplate();
                        this.loadDraftFromTemplate();
                        this.applyFeeSuggestion();
                    },

                    /**
                     * Gợi ý phí thường niên + chi tiêu cần đạt theo mẫu vừa chọn (nguồn chính
                     * thức trước, RCGV sau — tính ở `AnnualFeeSuggestionService`). Chỉ điền ô
                     * đang trống hoặc ô đang giữ đúng số đã tự điền trước đó; user sửa thoải mái.
                     */
                    applyFeeSuggestion() {
                        const t = this.templates.find((x) => Number(x.id) === Number(this.policy.template_id));
                        const s = t?.fee_suggestion ?? null;
                        const auto = this.form.fee_autofill ?? { annual_fee: null, annual_fee_waiver_spend: null };
                        const sources = new Set();

                        for (const [field, sourceKey] of [['annual_fee', 'annual_fee_source'], ['annual_fee_waiver_spend', 'waiver_source']]) {
                            const current = String(this.form[field] ?? '');
                            const untouched = current === '' || (auto[field] !== null && Number(current) === Number(auto[field]));
                            if (! untouched) continue;

                            const value = s?.[field] ?? null;
                            this.form[field] = value ?? '';
                            auto[field] = value;
                            if (value !== null) sources.add(s[sourceKey]);
                        }

                        this.form.fee_autofill = auto;
                        this.form.fee_hint = sources.size === 0 ? ''
                            : 'Đã điền sẵn theo ' + [...sources].map((x) => x === 'official' ? 'tài liệu ngân hàng' : 'RCGV (tham khảo)').join(' và ')
                              + ' — bạn có thể sửa nếu thẻ của bạn khác.';
                    },

                    /**
                     * Chọn mẫu hệ thống gắn ngân hàng khi thẻ CHƯA chọn ngân hàng ⇒ tự
                     * điền ngân hàng của mẫu (đỡ một bước, không ghi đè lựa chọn có sẵn).
                     */
                    fillBankFromTemplate() {
                        const t = this.templates.find((x) => Number(x.id) === Number(this.policy.template_id));

                        if (t && t.applicable_bank_id != null && this.applicableBankId === null) {
                            this.form.bank_id = Number(t.applicable_bank_id);
                        }
                    },

                    /**
                     * Dòng giải thích nguồn của bản đang sửa, nói rõ đây là bản sao
                     * hay bản riêng — người dùng cần biết mình đang sửa cái gì trước khi
                     * bấm "Lưu thẻ".
                     */
                    policySourceLabel() {
                        if (this.policy.template_id) {
                            const template = this.templates.find((t) => Number(t.id) === Number(this.policy.template_id));

                            return template
                                ? `Sẽ sao chép từ mẫu ${template.is_system ? 'hệ thống' : 'của bạn'} “${template.name}” — mẫu gốc không bị đổi.`
                                : 'Sẽ sao chép từ mẫu đã chọn.';
                        }

                        if (this.policy.current_version_id) {
                            return `Đang sửa bản riêng của thẻ (version ${this.policy.current_version_no ?? 1}). Lưu sẽ tạo version mới, không ghi đè lịch sử.`;
                        }

                        return 'Cấu hình tự nhập. Lưu sẽ tạo chính sách riêng cho thẻ này.';
                    },

                    /**
                     * Ngày kết thúc hiển thị cho form đang mở.
                     * Cột `statement_period_end` đã lưu sẵn vẫn là giá trị chuẩn khi
                     * sửa thẻ cũ; chỉ khi đổi ngày bắt đầu mới tính lại.
                     */
                    get periodEnd() {
                        return this.form.statement_period_end || ccPeriodEnd(this.form.statement_period_start);
                    },

                    /**
                     * Từ khoá tìm ngân hàng đã lowercase + trim.
                     */
                    get bankKeyword() {
                        return (this.bankQuery || '').trim().toLowerCase();
                    },

                    /**
                     * Ngân hàng khớp từ khoá: theo TÊN, MÃ VIẾT TẮT, slug và alias.
                     *
                     * Không `LIKE` ở server vì đây là lọc tức thì trên tối đa 43 dòng
                     * đã render sẵn — làm trong bộ nhớ nhanh hơn và không round-trip.
                     * Nhờ vậy gõ mã "scb" vẫn ra Sacombank (mã nằm trong `aliases`).
                     */
                    get filteredBanks() {
                        const keyword = ccNormalizeSearch(this.bankKeyword);

                        if (keyword === '') {
                            return this.banks;
                        }

                        // Khớp: mọi từ gõ đều có trong chuỗi tìm, HOẶC chuỗi gõ bỏ khoảng trắng khớp chuỗi tìm
                        // bỏ khoảng trắng ("vp bank" ↔ "VPBank", "techcom" ↔ "Techcombank").
                        // Ngân hàng có MÃ / tên thương hiệu BẮT ĐẦU bằng chuỗi gõ lên trước ("vp" ⇒ VPBank đầu tiên).
                        // Mỗi từ gõ phải là ĐẦU của một từ trong chuỗi tìm ("mb" không khớp giữa "Techcombank").
                        const words = keyword.split(/[^a-z0-9]+/).filter(Boolean);
                        const compact = keyword.replace(/[^a-z0-9]/g, '');

                        return this.banks
                            .map((bank) => {
                                const s = this.bankSearchText(bank);
                                const hit = (words.length > 0 && words.every((w) => s.tokens.some((t) => t.startsWith(w))))
                                    || (compact !== '' && s.compact.includes(compact));

                                return hit ? { bank, rank: compact !== '' && s.heads.some((h) => h.startsWith(compact)) ? 0 : 1 } : null;
                            })
                            .filter(Boolean)
                            .sort((a, b) => a.rank - b.rank)
                            .map((row) => row.bank);
                    },

                    /** Chuỗi tìm (bỏ dấu) của một ngân hàng: tên VN, mã, slug, mã cũ, tên thương hiệu / tiếng Anh. */
                    bankSearchText(bank) {
                        // Cache NGOÀI state Alpine (không ghi vào object reactive trong getter).
                        const cache = window.__ccBankSearch || (window.__ccBankSearch = new Map());
                        if (! cache.has(bank.id)) {
                            const heads = [bank.short_name, bank.slug, ...(bank.aliases || []), ...(bank.terms || [])]
                                .filter(Boolean).map((v) => ccNormalizeSearch(v).replace(/[^a-z0-9]/g, ''));
                            const text = ccNormalizeSearch([bank.name, bank.short_name, bank.slug, ...(bank.aliases || []), ...(bank.terms || [])]
                                .filter(Boolean).join(' | '));
                            cache.set(bank.id, { tokens: text.split(/[^a-z0-9]+/).filter(Boolean), compact: text.replace(/[^a-z0-9|]/g, ''), heads });
                        }

                        return cache.get(bank.id);
                    },

                    /** Tên hiển thị của ngân hàng: "Techcombank – Kỹ Thương"; chưa có tên thương hiệu thì giữ tên VN. */
                    bankDisplayName(bank) {
                        if (! bank) return '';
                        if (! bank.brand || ccNormalizeSearch(bank.brand) === ccNormalizeSearch(bank.name)) return bank.name;

                        return bank.brand + ' – ' + bank.name;
                    },

                    /**
                     * Tên hiển thị trên ô đã chọn. `''` = chưa chọn ngân hàng, dùng
                     * chung cho cả "Chưa biết / Không chọn" lẫn "Ngân hàng khác".
                     */
                    get selectedBankLabel() {
                        if (this.form.bank_id === '' || this.form.bank_id === null) {
                            return 'Chưa biết / Không chọn';
                        }

                        const bank = this.banks.find((b) => b.id === this.form.bank_id);

                        return bank ? this.bankDisplayName(bank) : 'Chưa biết / Không chọn';
                    },

                    toggleBankPicker() {
                        this.bankPickerOpen = !this.bankPickerOpen;

                        if (this.bankPickerOpen) {
                            // Mở là focus ngay ô tìm để gõ được bằng một tay.
                            this.$nextTick(() => this.$refs.bankSearch?.focus());
                        }
                    },

                    closeBankPicker() {
                        this.bankPickerOpen = false;
                        this.bankQuery = '';
                    },

                    /**
                     * Chọn ngân hàng. `null`/`''` nghĩa là chưa chọn — KHÔNG tạo bank giả,
                     * chỉ lưu `bank_id = NULL` (xem `save()` và `UserCardService`).
                     */
                    pickBank(bankId) {
                        const found = this.banks.find((b) => b.id === bankId);

                        this.form.bank_id = found ? found.id : '';
                        this.closeBankPicker();
                    },

                    /**
                     * Khoá cuộn trang PHÍA SAU — cách làm thật sự có tác dụng
                     * trên iPhone Safari.
                     *
                     * Riêng `overflow: hidden` trên `<body>` KHÔNG đủ: Safari vẫn
                     * cuộn trang từ vùng overlay, và khi thả tay còn "bật" (rubber
                     * band) được. Nên mình GHIM body tại chỗ bằng `position: fixed`
                     * và dịch nó lên đúng bằng `-scrollY`, nên:
                     *   - không còn khả năng cuộn trang dưới,
                     *   - và mở lại không làm trang nhảy vị trí cũ.
                     *
                     * `overflow: hidden` trên cả `<html>` và `<body>` để chặn nốt
                     * vùng cuộn ở cấp gốc.
                     */
                    lockPageScroll() {
                        if (this.scrollLocked) return;

                        this.savedScrollY = window.scrollY || window.pageYOffset || 0;

                        const html = document.documentElement;
                        const body = document.body;
                        this.savedHtmlOverflow = html.style.overflow;
                        this.savedBodyOverflow = body.style.overflow;
                        this.savedBodyPosition = body.style.position;
                        this.savedBodyTop = body.style.top;

                        html.style.overflow = 'hidden';
                        body.style.overflow = 'hidden';
                        body.style.position = 'fixed';
                        body.style.top = `-${this.savedScrollY}px`;
                        body.style.left = '0';
                        body.style.right = '0';
                        body.style.width = '100%';

                        this.scrollLocked = true;
                    },

                    /** Mở khoá và TRẢ LẠI ĐÚNG vị trí cuộn trước khi khoá. */
                    unlockPageScroll() {
                        if (!this.scrollLocked) return;

                        const html = document.documentElement;
                        const body = document.body;
                        html.style.overflow = this.savedHtmlOverflow || '';
                        body.style.overflow = this.savedBodyOverflow || '';
                        body.style.position = this.savedBodyPosition || '';
                        body.style.top = this.savedBodyTop || '';
                        body.style.left = '';
                        body.style.right = '';
                        body.style.width = '';

                        this.scrollLocked = false;
                        window.scrollTo(0, this.savedScrollY || 0);
                    },

                    /** Alpine gỡ component (điều hướng client-side) thì nhả khoá,
                     *  không để trang bị "đóng băng" vĩnh viễn. */
                    destroy() {
                        this.unlockPageScroll();
                    },

                    openCreate() {
                        this.error = '';
                        this.notice = '';
                        this.closeBankPicker();
                        // `open: true` mới thực sự mở form — `x-show="form.open"`.
                        this.form = { ...ccBlankCardForm(), open: true };
                        this.policy = ccBlankPolicyDraft();
                        this.policyEditor = null;
                        this.policyEditMode = true;
                        this.policySnapshot = null;
                        this.policyDetailsOpen = false;

                        // Khoá cuộn trang phía sau (xem `lockPageScroll`).
                        this.lockPageScroll();
                    },

                    openEdit(id) {
                        this.error = '';
                        this.notice = '';
                        this.closeBankPicker();

                        const card = this.cards.find((c) => String(c.id) === String(id));
                        if (!card) return;

                        // Khoá cuộn SAU khi đã xác nhận có thẻ, để nhánh `return` sớm
                        // ở trên không khoá cuộn một cách vô ý.
                        this.lockPageScroll();
                        this.policyDetailsOpen = false;

                        this.form = {
                            open: true,
                            id: card.id,
                            name: card.name ?? '',
                            bank_id: card.bank?.id ?? '',
                            statement_period_start: card.statement_period_start ?? '',
                            statement_period_end: card.statement_period_end ?? '',
                            payment_due_day: card.payment_due_day ?? 25,
                            spending_deadline_day: card.spending_deadline_day ?? '',
                            credit_limit: card.credit_limit ?? '',
                            desired_spend: card.desired_spend ?? '',
                            annual_fee: card.annual_fee ?? '',
                            annual_fee_waiver_spend: card.annual_fee_waiver_spend ?? '',
                            next_annual_fee_date: card.next_annual_fee_date ?? '',
                            promotion_info: card.promotion_info ?? '',
                            note: card.note ?? '',
                        };

                        this.policy = ccBlankPolicyDraft();
                        this.policyEditor = null;
                        // Sửa thẻ mở ra ở chế độ CHỈ ĐỌC: thấy policy đang chạy trước,
                        // muốn đổi thì bấm "✏️ Chỉnh sửa".
                        this.policyEditMode = false;
                        this.policySnapshot = null;

                        this.loadPolicy(card);
                        this.loadPolicyHistory(card.id);
                    },

                    closeForm() {
                        this.form = ccBlankCardForm();
                        this.policy = ccBlankPolicyDraft();
                        this.policyEditor = null;
                        this.policyEditMode = true;
                        this.policySnapshot = null;
                        this.policyHistory = [];
                        this.closeBankPicker();
                        this.closeTemplatePicker();
                        this.error = '';
                        this.notice = '';
                        this.unlockPageScroll();
                    },

                    /**
                     * Bấm "✏️ Chỉnh sửa" ⇒ mở khoá ô nhập, trước hết chụp lại cấu hình
                     * đang có để "Huỷ" trả lại được nguyên trạng.
                     */
                    startPolicyEdit() {
                        this.error = '';

                        this.policySnapshot = {
                            // Mẫu đang chọn + version server đang chạy cũng phải trả lại:
                            // đổi mẫu sẽ xoá hai field này, mà payload dựa vào chúng để
                            // biết đang sửa bản riêng hay chọn mẫu mới.
                            template_id: this.policy.template_id,
                            current_version_id: this.policy.current_version_id,
                            current_version_no: this.policy.current_version_no,
                            meta: this.policyEditor ? { ...this.policyEditor.meta } : null,
                            tiers: this.policyEditor
                                ? JSON.parse(JSON.stringify(this.policyEditor.tiers))
                                : [],
                            // Trạng thái "Điều kiện hoàn tiền đặc biệt" cũng phải trả lại
                            // nguyên trạng khi Huỷ (gồm cờ "đã đụng" để payload không gửi
                            // khoá thừa).
                            spend_qualification: this.policyEditor
                                ? JSON.parse(JSON.stringify(this.policyEditor.spend_qualification))
                                : null,
                            qualification_source: this.policyEditor?.qualification_source ?? '',
                            qualification_touched: this.policyEditor?.qualification_touched ?? false,
                            choice: this.policy.choice,
                            choice_picks: [...this.policy.choice_picks],
                            choice_original: [...this.policy.choice_original],
                        };

                        this.policyEditMode = true;

                        if (this.policyEditor) this.policyEditor.viewMode = false;
                    },

                    /**
                     * Huỷ trong khu vực chính sách ⇒ khôi phục cấu hình trước khi sửa và
                     * quay lại chế độ chỉ đọc. KHÔNG đóng form, KHÔNG gọi mạng.
                     *
                     * Set `policyEditMode` TRƯỚC khi mount để editor mount ra ở đúng
                     * chế độ (chỉ đọc).
                     */
                    cancelPolicyEdit() {
                        const snapshot = this.policySnapshot;

                        this.policySnapshot = null;
                        this.policyEditMode = false;

                        if (!snapshot) return;

                        this.policy.template_id = snapshot.template_id;
                        this.policy.current_version_id = snapshot.current_version_id;
                        this.policy.current_version_no = snapshot.current_version_no;
                        this.policy.choice = snapshot.choice ?? null;
                        this.policy.choice_picks = [...(snapshot.choice_picks ?? [])];
                        this.policy.choice_original = [...(snapshot.choice_original ?? [])];
                        this.policy.choice_from = 'current';
                        this.policy.apply_from = 'current';

                        if (snapshot.meta) {
                            this.mountPolicyEditor({
                                name: snapshot.meta.name,
                                description: snapshot.meta.description,
                                effective_from: snapshot.meta.effective_from,
                                status: snapshot.meta.status,
                                tiers: snapshot.tiers,
                            });

                            if (this.policyEditor) {
                                this.policyEditor.spend_qualification = snapshot.spend_qualification ?? null;
                                this.policyEditor.qualification_source = snapshot.qualification_source ?? '';
                                this.policyEditor.qualification_touched = snapshot.qualification_touched ?? false;
                            }
                        } else {
                            this.policyEditor = null;
                        }
                    },

                    /** Ngày bắt đầu đổi ⇒ ngày kết thúc tính lại (bỏ giá trị đã lưu). */
                    onPeriodStartChange() {
                        this.form.statement_period_end = '';
                    },

                    cardBase(cardId) {
                        return `/thetindung/api/the/${cardId}/chinh-sach`;
                    },

                    async request(url, options = {}) {
                        this.busy = true;
                        this.error = '';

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
                                this.error = this.firstError(payload) || `Yêu cầu thất bại (${response.status}).`;
                                return null;
                            }

                            return payload;
                        } catch (e) {
                            this.error = 'Không kết nối được máy chủ. Vui lòng thử lại.';
                            return null;
                        } finally {
                            this.busy = false;
                        }
                    },

                    firstError(payload) {
                        if (payload.message) return payload.message;
                        if (payload.errors) {
                            const first = Object.values(payload.errors)[0];
                            if (Array.isArray(first)) return first[0];
                        }
                        return null;
                    },

                    /**
                     * Sửa/thêm thẻ. `statement_period_end` KHÔNG gửi lên (server tự tính).
                     *
                     * `policy` đi TRONG payload này: server lưu thẻ + bản policy clone
                     * trong cùng một transaction, nên không thể có thẻ mà không có
                     * policy khi người dùng đã chọn.
                     */
                    async save() {
                        this.notice = '';

                        const body = {
                            name: this.form.name,
                            bank_id: this.form.bank_id === '' ? null : this.form.bank_id,
                            statement_period_start: this.form.statement_period_start || null,
                            payment_due_day: this.form.payment_due_day === '' ? null : this.form.payment_due_day,
                            spending_deadline_day: this.form.spending_deadline_day === '' ? null : this.form.spending_deadline_day,
                            credit_limit: this.form.credit_limit === '' ? null : this.form.credit_limit,
                            desired_spend: this.form.desired_spend === '' ? null : this.form.desired_spend,
                            annual_fee: this.form.annual_fee === '' ? null : this.form.annual_fee,
                            annual_fee_waiver_spend: this.form.annual_fee_waiver_spend === '' ? null : this.form.annual_fee_waiver_spend,
                            next_annual_fee_date: this.form.next_annual_fee_date || null,
                            promotion_info: this.form.promotion_info || null,
                            note: this.form.note || null,
                        };

                        const policy = this.policyPayload();

                        if (policy?.choices && this.choiceError()) {
                            this.error = this.choiceError();
                            return;
                        }

                        if (policy) body.policy = policy;

                        const creating = !this.form.id;
                        const url = creating ? '/thetindung/api/the' : `/thetindung/api/the/${this.form.id}`;
                        const method = creating ? 'POST' : 'PATCH';

                        const payload = await this.request(url, { method, body: JSON.stringify(body) });
                        if (!payload) return;

                        const saved = payload.data;
                        this.form.id = saved.id;
                        // Giữ kiểu SỐ để khớp `:value="bank.id"` và so sánh nghiêm
                        // ngặt `form.bank_id === bank.id` (xem phần header). Nếu bỏ chọn
                        // ngân hàng thì phải về `''` để khớp ô "Chưa biết".
                        this.form.bank_id = saved.bank ? saved.bank.id : '';
                        this.form.statement_period_end = saved.statement_period_end ?? '';

                        // Đưa thẻ vừa lưu vào danh sách ngay, không reload trang.
                        this.upsertCard(saved);

                        // Nạp lại policy ĐÃ LƯU từ server để draft khớp DB. Sau khi lưu
                        // không còn sửa tiếp được nữa (sẽ tạo version mới ở lần lưu kế),
                        // nên đóng chế độ sửa lại trước khi nạp.
                        this.policyEditMode = false;
                        this.policySnapshot = null;

                        if (creating) {
                            // THÊM THẺ: đóng màn hình nổi và quay lại đúng trang Quản
                            // lý thẻ. Danh sách đã được `upsertCard` nạp lại nên thẻ vừa
                            // thêm nằm ngay trong trang, không cần reload.
                            //
                            // `closeForm()` xoá `notice`, nên phải gán lại SAU khi đóng.
                            // KHÔNG rút gọn nhánh này: nhánh sửa thẻ bên dưới phải giữ
                            // nguyên hành vi cũ (form mở ở chế độ chỉ đọc để xem policy).
                            this.closeForm();
                            this.notice = 'Đã thêm thẻ cùng chính sách.';
                            return;
                        }

                        await this.loadPolicy(saved);
                        this.notice = 'Đã lưu thẻ cùng chính sách.';
                    },

                    /**
                     * "Xoá thẻ" = ẩn thẻ khỏi tài khoản (soft delete phía server). Danh
                     * sách thẻ do server render nên tải lại trang để mọi khối số liệu
                     * (thứ tự, tổng…) cùng bỏ thẻ này.
                     */
                    async hideCard() {
                        if (!this.form.id) return;

                        const name = this.form.name || 'thẻ này';
                        if (!window.confirm(`Xoá "${name}" khỏi tài khoản?\n\nThẻ sẽ không còn hiện ở các màn hình. Giao dịch và sao kê cũ vẫn được lưu, liên hệ quản trị viên nếu cần khôi phục.`)) {
                            return;
                        }

                        const payload = await this.request(`/thetindung/api/the/${this.form.id}/an`, { method: 'DELETE' });
                        if (!payload) return;

                        this.cards = this.cards.filter((c) => String(c.id) !== String(this.form.id));
                        this.closeForm();
                        window.location.reload();
                    },

                    /**
                     * Phần `policy` gửi kèm lúc lưu, hoặc `null` khi không đụng tới.
                     *
                     * `null` ≠ `{}` rỗng: gửi `{}` sẽ khiến server hiểu là "chủ động
                     * cập nhật policy" và tạo version mới vô ích.
                     *
                     * Cấu hình bậc/rule lấy THẲNG từ `policyEditor.versionConfig()` —
                     * cùng hàm dựng payload mà trang quản trị dùng. Nhờ vậy bất biến
                     * target (combo nhận diện bằng `combo_id`, fallback không mang id),
                     * ô trần "không giới hạn" ⇒ `null`, và các field không có ô nhập
                     * (`spend_from`/`spend_to`/`is_enabled`/`note`) được mang qua đều
                     * chỉ có MỘT nơi định nghĩa.
                     */
                    policyPayload() {
                        const choice = this.choicePayload();

                        if (!this.policy.template_id && !this.policyEditor) return choice;

                        const payload = this.policyEditor
                            ? {
                                name: this.policyEditor.meta.name,
                                ...this.policyEditor.versionConfig(),
                            }
                            : {
                                // Chưa có cấu hình để sửa: chỉ chọn mẫu, server tự clone
                                // nguyên blueprint.
                                effective_from: this.form.statement_period_start || localToday(),
                            };

                        if (this.policy.template_id) {
                            payload.template_id = Number(this.policy.template_id);
                        }

                        // Điều kiện hoàn tiền đặc biệt: form Thẻ chỉ gửi khoá khi người
                        // dùng CHỦ ĐỘNG đụng vào khu điều kiện (`qualification_touched`).
                        // Vắng khoá = tầng clone giữ nguyên bản đang chạy/blueprint.
                        if (this.policyEditor && this.policyEditor.qualification_touched) {
                            payload.spend_qualification = this.policyEditor.spendQualificationPayload();
                        }

                        if (choice) Object.assign(payload, choice);

                        // Đổi chính sách trên thẻ đã có chính sách ⇒ gửi "áp dụng từ"; danh mục tự
                        // chọn đi theo cùng lựa chọn (kỳ sau ⇒ kỳ sau, còn lại ⇒ kỳ hiện tại).
                        if (this.policyNeedsApplyFrom()) {
                            payload.apply_from = this.policy.apply_from;
                            if (payload.choices) payload.choice_from = this.policy.apply_from === 'next' ? 'next' : 'current';
                        }

                        return payload;
                    },

                    // ----- Danh mục tự chọn -------------------------------------------------

                    /** Nạp cấu hình lựa chọn (từ mẫu vừa chọn hoặc từ chính sách đang chạy của thẻ). */
                    setChoice(choice) {
                        const picks = [...(choice?.picks ?? [])];
                        this.policy.choice = choice ?? null;
                        this.policy.choice_original = [...picks];
                        this.policy.choice_from = 'current';
                        this.policy.choice_picks = !choice
                            ? []
                            : (choice.min === choice.max
                                ? Array.from({ length: choice.max }, (_, i) => picks[i] ?? '')
                                : picks);
                    },

                    choiceSelected() {
                        return (this.policy.choice_picks ?? []).filter((key) => key);
                    },

                    /**
                     * Bật/tắt rule của các lựa chọn trong editor theo lựa chọn hiện tại ⇒ tóm tắt
                     * và "Chi tiết" chỉ hiện danh mục đã chọn ngay khi đổi, trước khi lưu.
                     * Chạy qua `x-effect` ở gốc component; server vẫn áp lại khi lưu.
                     */
                    choiceSyncRules() {
                        const map = this.policy.choice?.rule_options;
                        const picked = this.choiceSelected();
                        if (!map || !this.policyEditor) return;
                        for (const tier of this.policyEditor.tiers ?? []) {
                            for (const rule of tier.rules ?? []) {
                                const option = rule.id != null ? map[rule.id] : undefined;
                                if (option !== undefined) rule.is_enabled = picked.includes(option);
                            }
                        }
                    },

                    choiceChanged() {
                        const a = [...this.choiceSelected()].sort().join('|');
                        const b = [...(this.policy.choice_original ?? [])].sort().join('|');
                        return a !== b;
                    },

                    /** Lựa chọn cho ô thứ i: bỏ các lựa chọn đã nằm ở ô khác. */
                    choiceSlotOptions(i) {
                        const others = this.policy.choice_picks.filter((key, j) => j !== i && key);
                        return (this.policy.choice?.options ?? []).filter((o) => !others.includes(o.key));
                    },

                    choiceToggle(key) {
                        const picks = this.policy.choice_picks;
                        const at = picks.indexOf(key);
                        if (at >= 0) picks.splice(at, 1);
                        else if (picks.length < (this.policy.choice?.max ?? 0)) picks.push(key);
                    },

                    choiceOptionText(o) {
                        return [o.label, o.rate, o.detail].filter(Boolean).join(' · ');
                    },

                    choiceCountLabel() {
                        const c = this.policy.choice;
                        if (!c) return '';
                        const total = c.options.length;
                        return c.min === c.max ? `Chọn ${c.max} trong ${total}` : `Chọn ${c.min}–${c.max} trong ${total} · đã chọn ${this.choiceSelected().length}`;
                    },

                    choiceSummary() {
                        const options = this.policy.choice?.options ?? [];
                        const labels = this.choiceSelected().map((key) => options.find((o) => o.key === key)?.label).filter(Boolean);
                        return labels.length ? labels.join(', ') : 'chưa chọn';
                    },

                    choiceError() {
                        const c = this.policy.choice;
                        if (!c) return '';
                        const n = this.choiceSelected().length;
                        if (n >= c.min && n <= c.max) return '';
                        return c.min === c.max ? `Cần chọn đủ ${c.max} danh mục tự chọn.` : `Chọn từ ${c.min} đến ${c.max} danh mục tự chọn.`;
                    },

                    /**
                     * Phần `choices` của payload: chọn mẫu mới ⇒ luôn gửi (áp từ kỳ đang mở); sửa thẻ
                     * đang dùng ⇒ chỉ gửi khi lựa chọn đổi, kèm "áp dụng từ kỳ nào".
                     */
                    choicePayload() {
                        if (!this.policy.choice || this.policyReadonly) return null;
                        const fresh = !!this.policy.template_id;
                        if (!fresh && !this.choiceChanged()) return null;

                        return {
                            choices: this.choiceSelected(),
                            choice_from: fresh ? 'current' : this.policy.choice_from,
                        };
                    },

                    upsertCard(saved) {
                        const index = this.cards.findIndex((c) => String(c.id) === String(saved.id));

                        const entry = { ...saved };
                        if (index >= 0) this.cards.splice(index, 1, entry);
                        else this.cards.push(entry);
                    },

                    /**
                     * Dựng state Policy Editor từ payload của mẫu HOẶC version.
                     *
                     * Gọi `window.policyEditorState()` — CHÍNH hàm của partial dùng
                     * chung — nên form thẻ và trang quản trị hydrate ra CÙNG một hình
                     * dạng state (kể cả `transaction_caps` và các field không có ô
                     * nhập). Trước đây mỗi màn có một hàm `toDraft()` riêng và bản của
                     * form thẻ làm rơi `transaction_caps` mỗi lần lưu lại.
                     */
                    mountPolicyEditor(source) {
                        this.policyEditor = window.policyEditorState(
                            {
                                name: source?.name ?? 'Chính sách của tôi',
                                description: source?.description ?? '',
                                // Mẫu không có ngày riêng ⇒ dùng ngày bắt đầu kỳ sao kê
                                // đang chọn, không chọn thì hôm nay (giống cũ).
                                effective_from: source?.effective_from
                                    || this.form.statement_period_start
                                    || localToday(),
                                status: source?.status ?? 'published',
                                // Vạch Min-Spend của chính policy/version nạp về:
                                // chọn mẫu thì lấy mặc định của mẫu, sửa thẻ thì lấy
                                // giá trị RIÊNG đang áp dụng cho thẻ (không rơi về
                                // System Policy). Cả hai API (`mau-chinh-sach/{id}`
                                // và `cards/{card}/{version}`) đã trả khoá này.
                                min_total_spend: source?.min_total_spend ?? null,
                                tiers: source?.tiers ?? [],
                                // Điều kiện hoàn tiền đặc biệt của version/mẫu nạp về.
                                // Nếu mẫu API chưa trả khoá này thì `source?.spend_qualification`
                                // là `undefined` ⇒ hydrate về null (giống "không dùng"),
                                // vậy nên CHỈ cần kèm khi endpoint thực sự trả.
                                spend_qualification: source?.spend_qualification ?? null,
                            },
                            this.ruleCategories,
                            this.ruleCombos,
                            false,
                            this.spendQualificationTemplates,
                        );

                        // `viewMode` là state của chính editor ⇒ đổi ở đây là mọi
                        // `:disabled` / `x-show="!viewMode"` trong partial tự theo, không
                        // cần render lại. Mở form sửa thẻ ⇒ khoá; đang sửa ⇒ mở khoá.
                        this.policyEditor.viewMode = !this.policyEditMode;
                    },

                    /**
                     * Nạp cấu hình riêng của thẻ thành state editor để sửa.
                     *
                     * Sửa thẻ KHÔNG clone lại từ mẫu: thẻ đang có bao nhiêu cấu hình
                     * thì lấy đúng bấy nhiêu (xem `CardPolicySaveService::applyPolicySelection`).
                     */
                    async loadPolicy(card) {
                        this.policyEditor = null;
                        this.policy.current_version_id = null;
                        this.policy.current_version_no = null;

                        const payload = await this.request(this.cardBase(card.id));
                        if (!payload) return;

                        const currentId = payload.meta?.current_version_id ?? null;
                        if (!currentId) return;

                        this.policy.current_version_id = currentId;

                        const detail = await this.request(`${this.cardBase(card.id)}/${currentId}`);
                        if (!detail?.data) return;

                        this.policy.current_version_no = detail.data.version_no ?? null;
                        this.policy.source_template_id = detail.data.template_id ?? null;
                        this.setChoice(detail.data.choice ?? null);
                        this.mountPolicyEditor(detail.data);
                        this.policy.has_existing = true;
                        this.policy.apply_from = 'current';
                        this.policy.baseline = this.policySignature();
                        // Editor có thể chuẩn hoá state ở tick sau (đồng bộ danh mục tự chọn…) ⇒ chụp lại.
                        this.$nextTick(() => { this.policy.baseline = this.policySignature(); });
                    },

                    /** Chữ ký cấu hình đang sửa (bậc/quy tắc/Min/điều kiện) — so với lúc nạp để biết có đổi. */
                    policySignature() {
                        if (!this.policyEditor) return null;
                        const { effective_from, name, ...config } = this.policyEditor.versionConfig();

                        return JSON.stringify({
                            config,
                            qualification: this.policyEditor.qualification_touched ? this.policyEditor.spendQualificationPayload() : null,
                        });
                    },

                    /**
                     * Thẻ đã có chính sách + đang sửa + (chọn mẫu khác/chọn lại mẫu, hoặc đổi cấu hình)
                     * ⇒ phải hỏi áp dụng từ kỳ nào.
                     */
                    policyNeedsApplyFrom() {
                        if (!this.form.id || !this.policy.has_existing || this.policyReadonly) return false;
                        if (this.policy.template_id) return true;

                        return this.choiceChanged() || this.policySignature() !== this.policy.baseline;
                    },

                    /** Nhãn ngày cho các lựa chọn áp dụng (theo kỳ sao kê đang lưu của thẻ). */
                    applyFromDates() {
                        const start = this.form.statement_period_start || '';
                        const end = this.form.statement_period_end || '';
                        let next = '';
                        const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(end);
                        if (m) {
                            const d = new Date(Date.UTC(Number(m[1]), Number(m[2]) - 1, Number(m[3]) + 1));
                            next = d.toISOString().slice(0, 10);
                        }

                        return { start: ccChoiceDate(start), end: ccChoiceDate(end), next: ccChoiceDate(next) };
                    },

                    /**
                     * Nạp lịch sử chính sách của thẻ (mới → cũ). Lỗi mạng không nên
                     * cản mở form — lịch sử là thông tin phụ, rỗng cũng hiện "chưa
                     * có lịch sử".
                     */
                    async loadPolicyHistory(cardId) {
                        this.policyHistory = [];

                        try {
                            const payload = await this.request(`/thetindung/api/the/${cardId}/lich-su-chinh-sach`);
                            this.policyHistory = payload?.data ?? [];
                        } catch (e) {
                            this.policyHistory = [];
                        }
                    },

                    /**
                     * Chọn mẫu ⇒ nạp blueprint về máy để sửa trước.
                     *
                     * CHƯA gọi API tạo policy. Trước đây bấm "Áp dụng" là ghi ngay
                     * vào DB, nên đóng tab giữa chừng là mất công và dễ để lại thẻ
                     * không có policy. Nay clone xảy ra trong lần bấm "Lưu thẻ".
                     */
                    async loadDraftFromTemplate() {
                        this.policyEditor = null;
                        this.setChoice(null);
                        this.policyDetailsOpen = false;
                        this.policy.current_version_id = null;
                        this.policy.current_version_no = null;

                        if (!this.policy.template_id) {
                            // Bỏ chọn mẫu ⇒ quay lại cấu hình riêng đang có (nếu có).
                            if (this.form.id) this.loadPolicy({ id: this.form.id });
                            return;
                        }

                        const payload = await this.request(`/thetindung/api/mau-chinh-sach/${this.policy.template_id}`);
                        if (!payload) return;

                        this.setChoice(payload.data.choice ?? null);
                        this.mountPolicyEditor(payload.data);
                    },

                    enabledRules(tier) {
                        return (tier.rules ?? []).filter((rule) => rule.is_enabled !== false);
                    },

                    rulePercent(rule) {
                        return `${ccNumber(rule.cashback_percent)}%`;
                    },

                    /** Trần hoàn của bậc — dòng bắt buộc trong tóm tắt. */
                    tierCapLine(tier) {
                        const cap = optionalNumber(tier.max_cashback_per_period);

                        return cap === null
                            ? 'Tổng hoàn tối đa mỗi kỳ: không giới hạn'
                            : `Tổng hoàn tối đa mỗi kỳ: ${ccMoneySuffixJoin(ccMoney(cap))}`;
                    },

                    /** Tóm tắt "Điều kiện hoàn tiền đặc biệt" cho khung Tóm tắt. */
                    spendQualificationSummary() {
                        const conditions = this.policyEditor?.spend_qualification?.conditions ?? [];

                        if (conditions.length === 0) return 'Không sử dụng';

                        const total = conditions.reduce((sum, c) => sum + (Number(c.min_spend) || 0), 0);
                        const label = conditions.length === 1 ? 'điều kiện' : 'điều kiện';

                        return `${conditions.length} ${label} · tổng tối thiểu ${ccMoneySuffixJoin(ccMoney(total))}/kỳ`;
                    },

                    /** Trần chi tiết của một quy tắc; gộp các trần còn lại. */
                    ruleCapLine(rule) {
                        const parts = [];

                        const threshold = this.policyEditor?.thresholdText(rule);
                        if (threshold) parts.push(`khi ${threshold}`);

                        const minTx = optionalNumber(rule.min_transaction_amount);
                        if (minTx !== null && minTx > 0) parts.push(`chỉ GD từ ${ccMoneySuffixJoin(ccMoney(minTx))}`);

                        const perTx = optionalNumber(rule.max_cashback_per_transaction);
                        if (perTx !== null) parts.push(`tối đa ${ccMoneySuffixJoin(ccMoney(perTx))}/giao dịch`);

                        const perPeriod = optionalNumber(rule.max_cashback_per_category_per_period);
                        if (perPeriod !== null) parts.push(`tối đa ${ccMoneySuffixJoin(ccMoney(perPeriod))}/kỳ`);

                        return parts.length > 0 ? parts.join(' · ') : 'không giới hạn';
                    },

                    tierRange(tier) {
                        const min = Number(tier.min_total_spend ?? 0);
                        const max = tier.max_total_spend === null || tier.max_total_spend === undefined
                            ? 'không giới hạn'
                            : ccMoney(Number(tier.max_total_spend));

                        return `Chi tiêu từ ${ccMoney(min)} đến ${ccMoneySuffixJoin(max)}`;
                    },

                    /**
                     * Nhãn target của quy tắc trong tóm tắt.
                     *
                     * State của editor giữ `target_scope` (3 trạng thái) + id, KHÔNG giữ
                     * tên ⇒ nhãn lấy từ chính danh sách của editor. Target đã ẩn hiện
                     * rõ là "đã ẩn" thay vì mất tên, và `id` vẫn còn trong state nên
                     * lưu lại không làm mất cấu hình.
                     */
                    ruleLabel(rule) {
                        if (rule.target_scope === 'other') {
                            return '📦 Danh mục còn lại';
                        }

                        if (rule.target_scope === 'combo') {
                            return `🍱 ${this.policyEditor?.comboLabel(rule.combo_id) ?? 'Combo'}`;
                        }

                        return this.policyEditor?.categoryLabel(rule.category_id) ?? 'Danh mục';
                    },
                };
            }
        </script>
    @endonce
</x-credit-card.layout>
