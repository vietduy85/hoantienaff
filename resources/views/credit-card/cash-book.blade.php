{{--
    /thetindung/so-thu-chi — Sổ thu chi.

    Ghi các khoản thu và chi KHÔNG qua thẻ (tiền mặt, chuyển khoản) và xem tổng theo tháng.
    Bố cục theo trang Tổng quan (page-head · KPI · hero mobile · nút nổi "Nhập giao dịch" ·
    màn hình nhập toàn màn hình) cho đồng bộ. Tách khỏi giao dịch thẻ: không tính vào chi tiêu /
    hoàn tiền của thẻ.

    Dữ liệu ban đầu do server dựng (`$state`); mỗi thao tác gọi API rồi nhận lại trạng thái của
    tháng đang xem — trang không tự cộng trừ gì.
--}}
<x-credit-card.layout
    title="Sổ thu chi"
    subtitle="Ghi thu chi ngoài thẻ (tiền mặt, chuyển khoản)"
    active="cash-book">

    @php
        $toOptions = fn (array $list): array => array_map(fn (array $c): array => ['id' => $c['id'], 'label' => $c['name'], 'sublabel' => ''], $list);

        $cashState = [
            'data' => $state,
            'categories' => $categories,
            'today' => now(config('app.timezone'))->toDateString(),
            // URL lấy từ `route()` chứ KHÔNG gõ tay trong JS.
            'urls' => [
                'month' => route('credit-cards.api.cash-book.month'),
                'store' => route('credit-cards.api.cash-book.store'),
                'update' => route('credit-cards.api.cash-book.update', ['entry' => '__ID__']),
                'destroy' => route('credit-cards.api.cash-book.destroy', ['entry' => '__ID__']),
                'ai' => route('credit-cards.api.cash-book.ai-extract'),
                'aiAck' => route('credit-cards.api.transactions.ai-cost-ack'),
            ],
            // Nút nhập bằng AI chỉ hiện khi server đã có key AI.
            'ai_enabled' => $aiEnabled,
            'ai_daily' => $aiDaily,
        ];
    @endphp

    <div x-data="cashBook(@js($cashState))" style="display:contents" data-testid="cash-book-page"
         @cc-open-transaction.window="openForm()"
         x-init="(() => { const u = new URL(window.location.href); if (! u.searchParams.has('nhap')) return; u.searchParams.delete('nhap'); history.replaceState(null, '', u.pathname + u.search); $nextTick(() => openForm()); })()">

        {{-- Đầu trang (PC ≥ 900px; mobile dùng hero) --}}
        <div class="page-head">
            <div>
                <h1>Sổ thu chi</h1>
                <p>Ghi thu chi ngoài thẻ (tiền mặt, chuyển khoản) · <span class="num" x-text="monthLabel()"></span></p>
            </div>
            <div class="actions">
                <button type="button" class="btn btn-primary" data-testid="cash-open-form" @click="openForm()">
                    <x-credit-card.icon name="plus" :size="16" />Nhập giao dịch
                </button>
            </div>
        </div>

        {{-- Chọn tháng: hiện ở cả PC và mobile. --}}
        <div class="panel" style="padding:10px 14px;display:flex;align-items:center;justify-content:space-between;gap:8px">
            <button type="button" class="btn" @click="shift(-1)" aria-label="Tháng trước" data-testid="cash-prev-month">‹</button>
            <x-vi-date mode="month" model="month" change="load()" aria-label="Tháng" data-testid="cash-month"
                   class="h-10 w-32 rounded-xl border-gray-300 text-sm font-semibold text-center" />
            <button type="button" class="btn" @click="shift(1)" aria-label="Tháng sau" data-testid="cash-next-month">›</button>
        </div>

        {{-- 3 chỉ số (PC) --}}
        <section class="kpis" aria-label="Chỉ số tháng" data-testid="cash-summary">
            <div class="panel kpi">
                <div class="kpi-head">Thu trong tháng<span class="kpi-icon" style="background:#ECFDF3;color:#067647"><x-credit-card.icon name="gift" :size="16" /></span></div>
                <div class="kpi-value num" data-testid="cash-income" x-text="money(income)">{{ number_format((float) $state['income'], 0, ',', '.') }}</div>
                <div class="kpi-sub">Lương, thưởng, tiền nhận về</div>
            </div>
            <div class="panel kpi">
                <div class="kpi-head">Chi trong tháng<span class="kpi-icon" style="background:#FFF6ED;color:#C4320A"><x-credit-card.icon name="trend" :size="16" /></span></div>
                <div class="kpi-value num" data-testid="cash-expense" x-text="money(expense)">{{ number_format((float) $state['expense'], 0, ',', '.') }}</div>
                <div class="kpi-sub">Không tính chi bằng thẻ</div>
            </div>
            <div class="panel kpi highlight">
                <div class="kpi-head">Còn lại<span class="kpi-icon" style="background:#fff;color:#047857"><x-credit-card.icon name="wallet" :size="16" /></span></div>
                <div class="kpi-value num" data-testid="cash-balance" x-text="money(balance)">{{ number_format((float) $state['balance'], 0, ',', '.') }}</div>
                <div class="kpi-sub">Thu trừ chi trong tháng</div>
            </div>
        </section>

        {{-- Hero (mobile) --}}
        <section class="hero" aria-label="Tổng quan tháng" data-testid="cash-hero">
            <div class="l">Còn lại <span x-text="monthLabel().toLowerCase()"></span></div>
            <div class="v num" x-text="money(balance)"></div>
            <div class="grid">
                <div><small>Thu</small><b class="num" x-text="money(income)"></b></div>
                <div><small>Chi</small><b class="num" x-text="money(expense)"></b></div>
                <div><small>Số khoản</small><b class="num" x-text="entries.length + (truncated ? '+' : '')"></b></div>
            </div>
        </section>

        {{-- Thông báo NGOÀI màn hình nổi: `save()` đóng form rồi mới gán `notice`. --}}
        <div x-show="notice" x-cloak data-testid="cash-notice" class="notice"><p style="margin:0" x-text="notice"></p></div>
        <div x-show="error && ! formOpen" x-cloak class="notice" style="border-color:#FDA29B;background:#FEF3F2;color:#B42318" role="alert"><p style="margin:0" x-text="error"></p></div>

        {{-- Theo danh mục --}}
        <section class="grid grid-cols-1 sm:grid-cols-2 gap-4" x-show="byCategory.expense.length || byCategory.income.length" x-cloak>
            <template x-for="kind in ['expense', 'income']" :key="kind">
                <div class="panel" style="padding:14px 16px" x-show="byCategory[kind].length">
                    <h3 style="margin:0 0 8px;font-size:14px;font-weight:700" x-text="kind === 'expense' ? 'Chi theo danh mục' : 'Thu theo danh mục'"></h3>
                    <ul style="margin:0;padding:0;list-style:none;display:flex;flex-direction:column;gap:6px">
                        <template x-for="row in byCategory[kind]" :key="row.name">
                            <li style="display:flex;justify-content:space-between;gap:8px;font-size:14px">
                                <span x-text="row.name"></span>
                                <b class="num" x-text="money(row.total)"></b>
                            </li>
                        </template>
                    </ul>
                </div>
            </template>
        </section>

        {{-- Danh sách các khoản trong tháng --}}
        <section class="panel" style="padding:0;overflow:hidden" aria-labelledby="cash-list-h">
            <header style="padding:14px 16px;border-bottom:1px solid var(--line)">
                <h2 id="cash-list-h" style="margin:0;font-size:15px;font-weight:700">Các khoản trong tháng <span class="muted" x-text="'(' + entries.length + (truncated ? '+' : '') + ')'"></span></h2>
            </header>
            <p x-show="! entries.length" x-cloak class="muted" style="margin:0;padding:24px 16px;text-align:center">Chưa có khoản nào trong tháng này. Bấm “Nhập giao dịch” để ghi khoản đầu tiên.</p>
            <ul data-testid="cash-list" style="margin:0;padding:0;list-style:none">
                <template x-for="e in entries" :key="e.id">
                    <li style="display:flex;align-items:center;gap:10px;padding:12px 16px;border-top:1px solid var(--line)">
                        <div style="min-width:0;flex:1">
                            <div style="font-weight:600;font-size:14px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"
                                 x-text="e.merchant || e.category_name || (e.type === 'income' ? 'Khoản thu' : 'Khoản chi')"></div>
                            <div class="muted" style="font-size:12px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"
                                 x-text="shortDate(e.entry_date) + ' · ' + (e.category_name || 'Chưa phân loại') + (e.note ? ' · ' + e.note : '')"></div>
                        </div>
                        <b class="num" style="white-space:nowrap" :style="e.type === 'income' ? 'color:#067647' : 'color:#B42318'"
                           x-text="(e.type === 'income' ? '+' : '−') + money(e.amount)"></b>
                        <button type="button" class="btn" style="padding:6px 10px" @click="edit(e)" aria-label="Sửa">Sửa</button>
                        <button type="button" class="btn" style="padding:6px 10px;color:#B42318" @click="remove(e)" aria-label="Xóa">Xóa</button>
                    </li>
                </template>
            </ul>
            <p x-show="truncated" x-cloak class="muted" style="margin:0;padding:12px 16px;font-size:12px;border-top:1px solid var(--line)">Chỉ hiện các khoản mới nhất của tháng; tổng ở trên vẫn tính đủ.</p>
        </section>

        {{-- Nút nổi "Nhập giao dịch" (mobile < 900px; PC dùng nút ở sidebar). --}}
        <button type="button" data-testid="add-cash-entry-button" x-show="! formOpen" @click="openForm()"
                class="btn btn-primary fab h-14">
            <x-credit-card.icon name="plus" :size="18" />Nhập giao dịch
        </button>

        <x-credit-card.cash-book.entry-form :expense-options="$toOptions($categories['expense'])" :income-options="$toOptions($categories['income'])" />
    </div>

    @include('credit-card.partials.cash-book-js')

</x-credit-card.layout>
