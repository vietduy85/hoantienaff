{{--
    /thetindung/so-sanh — "Lựa chọn thẻ" (bản thiết kế nen-quet.html, giữ tên
    "Lựa chọn thẻ" và ĐẦY ĐỦ chức năng hiện có).

    Hai chế độ trong CÙNG một state Alpine `cardRecommendation`:
      - "Gợi ý thẻ" (`tab = 'need'`): một khoản chi (số tiền + danh mục) → JSON
        `credit-cards.compare.recommend`, server mô phỏng trên engine cashback và trả
        "Thẻ của tôi" + "Thẻ trên thị trường" (template hệ thống do quản trị cấu hình).
        Tự tính lại khi đổi danh mục / số tiền.
      - "Tối ưu thẻ" (`tab = 'optimize'`): chi tiêu theo DANH MỤC/tháng (nhiều dòng),
        phạm vi + tiêu chí → JSON `credit-cards.compare.optimize`
        (`PortfolioOptimizerService`) trả tối đa 3 phương án phân bổ thực khác.

    Cả hai CHỈ ĐỌC — không tạo kỳ sao kê, không ghi snapshot. Bộ chi tiêu (dùng chung
    với Báo cáo) lưu qua API theo tài khoản (`credit-cards.api.spending-profiles.*`).
--}}
<x-credit-card.layout
    title="Lựa chọn thẻ"
    subtitle="Nhập nhu cầu chi tiêu để biết thẻ nào hoàn tiền nhiều nhất"
    active="compare">

    @php
        $scopes = \App\Services\CreditCard\Optimizer\OptimizerScope::labels();
        $criteria = \App\Services\CreditCard\Optimizer\OptimizationCriterion::labels();

        // Chip danh mục nhanh: bộ cố định của controller (tên ngắn + icon).
        $ccQuick = collect($quickCategories)->values();
    @endphp

    <div x-data="cardRecommendation(@js([
            'endpoint' => route('credit-cards.compare.recommend'),
            'optimizeEndpoint' => route('credit-cards.compare.optimize'),
            'scopes' => $scopes,
            'criteria' => $criteria,
            'profiles' => $spendingProfiles,
            'reports' => $categoryReports,
            'profilesEndpoint' => route('credit-cards.api.spending-profiles.store'),
            'reportSpendingEndpoint' => route('credit-cards.api.reports.spending', ['report' => '__ID__']),
            'initialTab' => $initialTab,
            'initialProfileId' => $initialProfileId,
            'initialCategoryId' => $initialCategoryId,
            'mccOptions' => $mccOptions,
            'cardColors' => $cardColors,
            'palette' => $palette,
            'openCard' => $openCard ?? null,
            'optimizeCategoryIds' => collect($optimizeCategories)->pluck('id')->all(),
        ]))"
         style="display:flex;flex-direction:column;gap:16px">

        <div class="page-head">
            <div>
                <h1>Lựa chọn thẻ</h1>
                <p>Gợi ý thẻ cho một khoản chi, hoặc tối ưu cả tháng chi tiêu trên nhiều danh mục</p>
            </div>
        </div>

        {{-- ===== Chế độ ===== --}}
        <div class="seg cs-modes" role="tablist" aria-label="Chức năng">
            <button type="button" role="tab" data-testid="compare-mode-need"
                    :aria-selected="tab === 'need' ? 'true' : 'false'"
                    @click="setTab('need')">
                <span><b>Gợi ý thẻ · Nhu cầu chi tiêu</b><small>Một khoản chi · thẻ của tôi &amp; thị trường</small></span>
            </button>
            <button type="button" role="tab" data-testid="compare-mode-optimize"
                    :aria-selected="tab === 'optimize' ? 'true' : 'false'"
                    @click="setTab('optimize')">
                <span><b>Tối ưu bộ thẻ</b><small>Nhiều danh mục · phương án cả tháng</small></span>
            </button>
            <button type="button" role="tab" data-testid="compare-mode-benefits"
                    :aria-selected="tab === 'benefits' ? 'true' : 'false'"
                    @click="setTab('benefits')">
                <span><b>Tìm thẻ theo quyền lợi</b><small>Phí ngoại tệ · phòng chờ · phí · hoàn tiền</small></span>
            </button>
        </div>

        {{-- ================= CHẾ ĐỘ 1 — GỢI Ý THẺ ================= --}}
        <div x-show="tab === 'need'" x-cloak class="cs-split">

            <form class="panel cs-inp" @submit.prevent="run()" aria-label="Khoản sắp chi">
                {{-- Chọn theo mã MCC: danh mục do MCC quyết định (mặc định admin gán, hoặc
                     để trống = chỉ tính mức cơ bản) — ô danh mục bị khoá; rồi áp danh sách MCC
                     loại trừ / nhóm ưu đãi của từng thẻ. --}}
                <div data-testid="compare-mcc">
                    <label class="cs-split-tick" style="margin-top:0">
                        <input type="checkbox" x-model="need.useMcc" data-testid="compare-use-mcc">
                        <span><b>Chọn theo mã MCC</b> thay cho danh mục</span>
                    </label>
                    <div x-show="need.useMcc" x-cloak style="margin-top:8px">
                        <label for="rc-mcc" class="sr-only">Mã MCC</label>
                        <x-credit-card.searchable-select
                            id="rc-mcc"
                            x-model="need.mcc"
                            :options="$mccOptions"
                            placeholder="— Chọn mã MCC —"
                            search-placeholder="Gõ mã MCC hoặc loại cửa hàng (vd 5411, siêu thị)…"
                            empty-text="Không tìm thấy mã MCC nào khớp."
                            class="w-full" />
                        <p class="muted" style="margin:4px 0 0;font-size:12px">
                            MCC in trên hoá đơn hoặc tra ở mục Tra cứu. Danh mục tự lấy theo MCC; MCC chưa có danh mục thì
                            mỗi thẻ chỉ tính mức cơ bản.
                        </p>
                        <p class="cs-err" x-show="fieldErrors.mcc" x-cloak x-text="fieldErrors.mcc"></p>
                    </div>
                </div>

                <div :inert="need.useMcc" :aria-disabled="need.useMcc ? 'true' : 'false'"
                     :style="need.useMcc ? 'opacity:.45;filter:grayscale(1);pointer-events:none' : ''"
                     data-testid="compare-category-block">
                    <span class="cs-lbl">Danh mục chi tiêu<span x-show="need.useMcc" x-cloak class="muted" style="font-weight:400"> · theo MCC</span></span>
                    {{-- Lưới 3 cột × 2 hàng, mọi ô cùng kích thước; icon trên, tên dưới. --}}
                    <div class="chips" data-testid="compare-quick-categories"
                         style="display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:8px">
                        @foreach ($ccQuick as $category)
                            <button type="button" class="chipbtn"
                                    style="flex-direction:column;justify-content:center;gap:2px;min-height:60px;padding:6px 4px;border-radius:12px;white-space:normal;text-align:center;line-height:1.2"
                                    :aria-pressed="String(need.category_id) === '{{ $category['id'] }}' ? 'true' : 'false'"
                                    @click="pickCategory({{ $category['id'] }})"><span aria-hidden="true" style="font-size:20px;line-height:1">{{ $category['icon'] }}</span> <span>{{ $category['label'] }}</span></button>
                        @endforeach
                    </div>
                    <div style="margin-top:10px">
                        <label for="rc-category" class="sr-only">Danh mục chi tiêu khác</label>
                        <x-credit-card.searchable-select
                            id="rc-category"
                            x-model="need.category_id"
                            :options="$categories"
                            placeholder="— Danh mục khác —"
                            search-placeholder="Tìm danh mục…"
                            empty-text="Không tìm thấy danh mục nào khớp."
                            class="w-full" />
                    </div>
                    <p class="cs-err" x-show="fieldErrors.category_id && ! need.useMcc" x-cloak x-text="fieldErrors.category_id"></p>
                </div>

                <div>
                    <label for="rc-amount" class="cs-lbl">Số tiền dự kiến</label>
                    <div class="cs-amount">
                        <x-credit-card.money-input
                            id="rc-amount"
                            expr="need.amount"
                            example="1555000"
                            class="w-full" />
                    </div>
                    <div class="cs-presets">
                        <template x-for="v in [500000, 1000000, 2000000, 5000000]" :key="v">
                            <button type="button" class="chipbtn" :aria-pressed="Number(need.amount) === v ? 'true' : 'false'"
                                    @click="need.amount = v" x-text="ccShort(v)"></button>
                        </template>
                    </div>
                    <label class="cs-split-tick">
                        <input type="checkbox" x-model="need.splittable">
                        <span>Có thể chia nhỏ số tiền cho nhiều thẻ</span>
                    </label>
                    <label class="cs-split-tick" data-testid="compare-include-fee">
                        <input type="checkbox" x-model="need.include_fee">
                        <span>Tính phí thường niên (quy về tháng)</span>
                    </label>
                    <p class="cs-err" x-show="fieldErrors.amount" x-cloak x-text="fieldErrors.amount"></p>
                </div>

                <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
                    <button type="submit" class="btn btn-primary" style="height:44px" :disabled="loading">
                        <span x-show="! loading">Gợi ý thẻ</span>
                        <span x-show="loading" x-cloak>Đang tính…</span>
                    </button>
                    <span class="muted" style="font-size:12px">Tự tính lại khi đổi danh mục hoặc số tiền · chỉ mô phỏng, không thay đổi dữ liệu.</span>
                </div>

                <p class="cs-err" x-show="error" x-cloak x-text="error"></p>
            </form>

            <section class="cs-res" aria-label="Kết quả gợi ý">
                <div class="seg" role="tablist" aria-label="Nguồn thẻ">
                    <button type="button" role="tab" :aria-selected="src === 'mine' ? 'true' : 'false'" @click="src = 'mine'">💳 Thẻ của tôi</button>
                    <button type="button" role="tab" :aria-selected="src === 'market' ? 'true' : 'false'" @click="src = 'market'">🏦 Thẻ trên thị trường</button>
                </div>

                <div x-show="! result && ! loading" x-cloak class="panel empty" style="border-style:dashed">
                    Chọn danh mục và số tiền để xem thẻ nên quẹt.
                </div>
                <div x-show="loading" x-cloak class="panel empty">Đang tính…</div>

                <template x-if="result">
                    <div class="cs-res">
                        <p class="muted" style="margin:0;font-size:13px">
                            Với
                            <b style="color:var(--ink)" x-text="ccMoneyVnd(result.scenario.amount)"></b>
                            ở danh mục
                            <b style="color:var(--ink)" x-text="result.scenario.category_name ?? '—'"></b><template x-if="result.scenario.mcc"><span>,
                            MCC <b style="color:var(--ink)" x-text="result.scenario.mcc"></b></span></template>:
                        </p>

                        {{-- --- Thẻ của tôi --- --}}
                        <div x-show="src === 'mine'" class="cs-res">
                            {{-- Gợi ý chia nhỏ số tiền cho nhiều thẻ (khi bật dấu tick). --}}
                            <template x-if="result.split_plan">
                                <div class="cs-split" data-testid="compare-split-plan">
                                    <p class="k" x-text="result.split_plan.worthwhile ? 'Nên chia nhỏ' : 'Chia nhỏ'"></p>
                                    <p class="d" x-text="result.split_plan.message"></p>
                                    <template x-for="part in result.split_plan.parts" :key="part.card_id">
                                        <div class="part">
                                            <span class="chip-color" :style="'background:' + colorOfCard(part.card_id)"></span>
                                            <span class="who">
                                                <b x-text="part.card_name"></b>
                                                <small x-text="[part.bank_name, part.tier_label].filter(Boolean).join(' · ')"></small>
                                                <small class="warn" style="display:block;color:var(--warn)" x-show="part.qualification_notice" x-cloak x-text="'⚠ ' + part.qualification_notice"></small>
                                            </span>
                                            <span class="amt">
                                                <b x-text="ccMoneyVnd(part.amount)"></b>
                                                <small x-text="'+' + ccMoneyVnd(part.cashback) + ' · ' + ccNumber(part.rate) + '%'"></small>
                                            </span>
                                        </div>
                                    </template>
                                    <p class="d" x-show="result.split_plan.worthwhile">
                                        Tổng hoàn
                                        <b x-text="ccMoneyVnd(result.split_plan.total_cashback)"></b>
                                        (một thẻ tốt nhất:
                                        <span x-text="ccMoneyVnd(result.split_plan.best_single_cashback)"></span>).
                                    </p>
                                    <p class="d warn" x-show="result.split_plan.worthwhile && Number(result.split_plan.leftover) !== 0"
                                       x-text="'Còn ' + ccMoneyVnd(result.split_plan.leftover) + ' chưa có thẻ nào hoàn tiền — chi bằng thẻ tuỳ ý.'"></p>
                                </div>
                            </template>

                            {{-- Thẻ tốt nhất (khung nổi bật). --}}
                            <template x-if="bestMine()">
                                <div class="cs-best" data-testid="compare-best-card">
                                    <div class="head">
                                        <span class="chip-color" :style="'background:' + colorOfCard(bestMine().card_id)"></span>
                                        <div style="flex:1;min-width:0">
                                            <div class="k">Nên quẹt</div>
                                            <div class="n" x-text="bestMine().card_name"></div>
                                            <div class="h" x-text="[bestMine().bank_name, bestMine().tier_label].filter(Boolean).join(' · ')"></div>
                                            <x-credit-card.notice-button card="bestMine().card_id" style="margin-top:6px" />
                                        </div>
                                        <div class="earn"><small>Cashback</small><b x-text="'+' + ccMoneyVnd(bestMine().cashback)"></b></div>
                                    </div>
                                    <div class="facts">
                                        <div>Tỷ lệ<b x-text="ccNumber(bestMine().rate) + '%'"></b></div>
                                        <div>Nên chi tối đa<b x-text="bestMine().max_spend && bestMine().max_spend.amount ? ccShort(bestMine().max_spend.amount) : '—'"></b></div>
                                        <div>Hoàn trên khoản này<b x-text="bestMine().cashback_percent ? ccNumber(bestMine().cashback_percent) + '%' : '—'"></b></div>
                                    </div>
                                    <p class="muted" style="margin:6px 0 0;font-size:12px" x-show="bestMine().annual_fee" x-cloak
                                       x-text="feeLabel(bestMine().annual_fee, bestMine().net_cashback)"></p>
                                    <ul class="notes">
                                        <template x-for="(n, i) in notesFor(bestMine())" :key="i">
                                            <li :class="'n-' + n[0]" x-text="n[1]"></li>
                                        </template>
                                    </ul>
                                </div>
                            </template>
                            <div class="panel empty" style="border-style:dashed" x-show="! bestMine()" x-cloak>
                                Chưa có thẻ nào của bạn hoàn ngay cho khoản này. Xem tab “Thẻ trên thị trường”.
                            </div>

                            <p class="muted" style="margin:0;font-size:12px"
                               x-show="! (result.my_cards.length && result.my_cards[0].low_rate_regime)">
                                Tiền hoàn thực tế tính theo quota còn lại của thẻ. Chỉ hiển thị bậc có tỷ lệ từ
                                2% trở lên; bậc chưa đạt được ghi rõ là tiềm năng, không phải khoản chắc chắn.
                            </p>
                            <p class="muted" style="margin:0;font-size:12px"
                               x-show="result.my_cards.length && result.my_cards[0].low_rate_regime"
                               x-cloak>
                                Không có bậc nào đạt trên 2% cho danh mục này. Danh sách chuyển sang chế độ tối ưu
                                mốc chi tiêu: hiển thị cả thẻ tỷ lệ thấp và ưu tiên thẻ mà khoản chi này được tính
                                vào mốc, giúp tiến gần bậc kế tiếp.
                            </p>
                            <p class="muted" style="margin:0" x-show="result.my_cards.length === 0" x-cloak>
                                Bạn chưa có thẻ nào đang dùng.
                            </p>

                            <div class="panel cs-list" x-show="result.my_cards.length" data-testid="compare-my-cards">
                                <template x-for="(row, index) in result.my_cards" :key="row.card_id">
                                    <details class="cs-li" :open="false">
                                        <summary>
                                            <span class="chip-color" :style="'background:' + colorOfCard(row.card_id)"></span>
                                            <span style="flex:1;min-width:0">
                                                <span class="t">
                                                    <span x-text="row.card_name"></span>
                                                    <template x-if="index === 0 && row.eligible && Number(row.cashback) > 0">
                                                        <span class="pill pill-good" style="margin-left:4px">tốt nhất</span>
                                                    </template>
                                                    <template x-if="row.needs_spend">
                                                        <span class="pill pill-blue" style="margin-left:4px">giúp đạt mốc chi tiêu</span>
                                                    </template>
                                                </span>
                                                <span class="d" x-text="[row.bank_name, row.tier_label].filter(Boolean).join(' · ')"></span>
                                                {{-- Lưu ý chính sách của thẻ (bấm không làm xổ/gập dòng). --}}
                                                <span class="d"><x-credit-card.notice-button card="row.card_id" /></span>
                                                <span class="d warn" x-show="! row.eligible" x-text="ccReasonLabel(row.reason)"></span>
                                                <span class="d warn" x-show="row.mcc_verdict === 'outside'" x-cloak
                                                      x-text="'⚠ MCC ' + result.scenario.mcc + ' ngoài nhóm ưu đãi của thẻ — chỉ hưởng mức cơ bản.'"></span>
                                                <span class="d warn" x-show="row.min_spend_notice" x-text="row.min_spend_notice"></span>
                                                <span class="d warn" x-show="row.qualification_notice" x-cloak x-text="'⚠ ' + row.qualification_notice" data-testid="my-card-qualification-notice"></span>
                                                <span class="d warn" x-show="row.eligible && row.caps_applied.length"
                                                      x-text="'Đã chạm giới hạn: ' + ccCapsLabel(row.caps_applied)"></span>
                                            </span>
                                            <span class="e">
                                                <span :class="Number(row.cashback) > 0 ? '' : 'zero'" x-text="(Number(row.cashback) > 0 ? '+' : '') + ccMoneyVnd(row.cashback)"></span>
                                                <small x-show="Number(row.cashback) > 0" x-text="ccNumber(row.rate) + '% trên chi tiêu'"></small>
                                                <small x-show="row.annual_fee" x-cloak x-text="feeLabel(row.annual_fee, row.net_cashback)"></small>
                                                <span class="pill pill-warn" x-show="! row.eligible">Không nên</span>
                                            </span>
                                        </summary>
                                        <div class="cs-li-body">
                                            {{-- "Nên chi tối đa" + cảnh báo vượt mức. --}}
                                            <div class="cs-max"
                                                 x-show="row.eligible && row.max_spend && row.max_spend.amount"
                                                 x-cloak>
                                                <p class="k">Nên chi tối đa</p>
                                                <p class="v" x-text="ccMoneyVnd(row.max_spend.amount)"></p>
                                                <p class="s" x-show="row.cashback_percent"
                                                   x-text="'để nhận ' + ccNumber(row.cashback_percent) + '% hoàn tiền cho khoản này'"></p>
                                                <template x-if="row.max_spend && Number(row.max_spend.over_limit) > 0">
                                                    <p class="w" x-text="'Cảnh báo: ' + ccMoneyVnd(row.max_spend.over_limit) + ' vượt mức sẽ không được hoàn.'"></p>
                                                </template>
                                            </div>
                                            <p class="d warn"
                                               x-show="row.eligible && row.max_spend && row.max_spend.reason === 'quota_exhausted'"
                                               x-cloak
                                               x-text="row.max_spend.message"></p>
                                            <p class="d"
                                               x-show="row.eligible && row.max_spend && row.max_spend.amount === null && row.max_spend.reason !== 'quota_exhausted' && row.max_spend.message"
                                               x-cloak
                                               x-text="row.max_spend.message"></p>
                                            <p class="d info"
                                               x-show="row.spend_goal && row.spend_goal.status === 'short'"
                                               x-cloak
                                               x-text="row.spend_goal.message"></p>
                                            <p class="d"
                                               x-show="row.spend_goal && row.spend_goal.status === 'not_counted'"
                                               x-cloak
                                               x-text="row.spend_goal.message"></p>

                                            @include('credit-card.partials.compare-tiers')
                                        </div>
                                    </details>
                                </template>
                            </div>
                            <p class="muted" style="margin:0;font-size:12px">Cashback là ước tính theo chính sách đã cài; ngân hàng ghi nhận theo MCC thực tế của giao dịch.</p>
                        </div>

                        {{-- --- Thẻ trên thị trường (template hệ thống — nguồn quản trị) --- --}}
                        <div x-show="src === 'market'" x-cloak class="cs-res">
                            <p class="muted" style="margin:0;font-size:12px">
                                Tiền hoàn tính độc lập cho từng bậc theo khoản chi bạn nhập; chỉ hiển thị bậc có tỷ lệ
                                từ 2% trở lên. Hạn mức hiển thị là giới hạn theo chính sách của thẻ — không phải quota
                                còn lại của bạn. Bậc chưa đạt được ghi rõ là tiềm năng.
                            </p>

                            <div class="panel empty" x-show="result.market_cards.length === 0" x-cloak>
                                Không có thẻ nào trong danh mục mẫu hoàn tiền cho nhu cầu này.
                            </div>

                            <div class="panel cs-list" x-show="result.market_cards.length" data-testid="compare-market-cards">
                                <template x-for="(row, index) in result.market_cards" :key="row.template_id">
                                    <details class="cs-li">
                                        <summary>
                                            <span class="chip-color" :style="'background:' + colorOfTemplate(row.template_id)"></span>
                                            <span style="flex:1;min-width:0">
                                                <span class="t">
                                                    <span x-text="row.name"></span>
                                                    <template x-if="index === 0">
                                                        <span class="pill pill-good" style="margin-left:4px">tỷ lệ cao nhất</span>
                                                    </template>
                                                </span>
                                                <span class="d" x-show="row.tier_label">
                                                    <span x-text="row.tier_label"></span>
                                                    <span x-show="row.applies" style="color:var(--ok);font-weight:600"> · bậc đang áp dụng</span>
                                                </span>
                                                <span class="d warn" x-show="row.mcc_verdict === 'outside'" x-cloak
                                                      x-text="'⚠ MCC ' + result.scenario.mcc + ' ngoài nhóm ưu đãi — chỉ hưởng mức cơ bản.'"></span>
                                                @include('credit-card.partials.open-card-link', ['tid' => 'row.template_id'])
                                            </span>
                                            <span class="e">
                                                <span x-text="'+' + ccMoneyVnd(row.cashback)"></span>
                                                <small x-text="ccNumber(row.rate) + '% trên chi tiêu'"></small>
                                                <small x-show="row.annual_fee" x-cloak x-text="feeLabel(row.annual_fee, row.net_cashback)"></small>
                                            </span>
                                        </summary>
                                        <div class="cs-li-body">
                                            @include('credit-card.partials.compare-tiers')
                                            <p class="d" x-show="row.assumption" x-text="row.assumption"></p>
                                            <p class="d warn" x-show="row.qualification_notice" x-text="row.qualification_notice"></p>
                                            <p class="d warn" x-show="row.choice_hint" x-cloak x-text="row.choice_hint" data-testid="market-choice-hint"></p>
                                        </div>
                                    </details>
                                </template>
                                <div class="cs-foot-note" x-show="result.market_cards.length">
                                    So với thẻ tốt nhất bạn đang có:
                                    <b style="color:var(--ink)" x-text="marketGapLabel()"></b>
                                </div>
                            </div>
                            @include('credit-card.partials.open-card-sale-bar', ['names' => 'result.market_cards.map((r) => r.name)'])
                        </div>
                    </div>
                </template>
            </section>
        </div>{{-- /tab need --}}

        {{-- ================= CHẾ ĐỘ 2 — TỐI ƯU THẺ ================= --}}
        <div x-show="tab === 'optimize'" x-cloak class="cs-split">

            <form class="panel cs-plan" @submit.prevent="optimizeRun()" aria-label="Chi tiêu dự kiến">

                {{-- Bộ chi tiêu đã lưu (lưu theo tài khoản, dùng chung với Báo cáo). --}}
                <div class="cs-load" data-testid="spending-load-panel">
                    <label for="opt-profile" class="cs-lbl" style="margin:0">Dùng bộ chi tiêu đã lưu</label>
                    <div style="display:flex;gap:8px">
                        <select id="opt-profile" x-model="load.profileId" data-testid="spending-profile-select"
                                @change="if (load.profileId) loadProfile()"
                                class="f-select" style="flex:1;min-width:0;height:44px">
                            <option value="">Tự nhập</option>
                            <template x-for="p in profiles" :key="p.id">
                                <option :value="String(p.id)" x-text="p.name + ' · ' + ccMoneyVnd(p.total)"></option>
                            </template>
                        </select>
                        <button type="button" @click="loadProfile()" :disabled="! load.profileId" class="btn" style="height:44px">Tải</button>
                        <button type="button" @click="deleteProfile()" x-show="load.profileId" x-cloak title="Xoá bộ đã chọn"
                                class="btn btn-danger" style="height:44px">Xoá</button>
                    </div>
                    <p class="muted" style="margin:0;font-size:12px" x-show="! profiles.length">Chưa có bộ nào — lưu từ trang Báo cáo hoặc bằng nút “Lưu” bên dưới.</p>

                    <details class="cs-more">
                        <summary>Tải từ báo cáo theo danh mục</summary>
                        <div style="display:flex;flex-wrap:wrap;gap:8px;margin-top:8px">
                            <label for="opt-report" class="sr-only">Báo cáo</label>
                            <select id="opt-report" x-model="load.reportId" @change="load.period = 'current'" data-testid="spending-report-select"
                                    class="f-select" style="flex:1 1 160px;min-width:0">
                                <option value="">— Chọn báo cáo —</option>
                                <template x-for="r in reports" :key="r.id">
                                    <option :value="String(r.id)" x-text="r.name"></option>
                                </template>
                            </select>
                            <select x-model="load.period" x-show="load.reportId" x-cloak aria-label="Kỳ sao kê"
                                    class="f-select" style="flex:1 1 160px;min-width:0">
                                <template x-for="o in selectedReportPeriods()" :key="o.key">
                                    <option :value="o.key" x-text="o.label"></option>
                                </template>
                            </select>
                            <button type="button" @click="loadReport()" :disabled="! load.reportId || loadBusy" class="btn">
                                Tải từ báo cáo
                            </button>
                        </div>
                        <p class="muted" style="margin:6px 0 0;font-size:12px" x-show="! reports.length">
                            Chưa có báo cáo kiểu “Chi tiêu theo danh mục” —
                            <a href="{{ route('credit-cards.reports.create') }}" class="link">tạo báo cáo</a>.
                        </p>
                    </details>
                </div>

                <div class="cs-plan-head">
                    <label for="opt-filter" style="font-size:13px;font-weight:600">Số tiền dự kiến theo danh mục (tháng)</label>
                    <input id="opt-filter" type="text" x-model="budget.filter" placeholder="Lọc danh mục…" class="cs-filter">
                </div>
                <p class="muted" style="margin:-4px 0 0;font-size:12px" x-text="coveredText()"></p>

                <ul class="cs-rows">
                    @foreach ($optimizeCategories as $category)
                        <li class="row"
                            x-show="! budget.filter || String(@js($category['label'])).toLowerCase().includes(budget.filter.toLowerCase())">
                            <span class="nm">
                                <span>{!! $category['label'] !!}</span>
                                <small x-text="'Danh mục ' + @js($category['sublabel'])"></small>
                            </span>
                            <span class="money-in">
                                {{-- `expr` là thuộc tính Blade component ⇒ chỉ `{{ }}` mới được biên
                                     dịch; id danh mục là số nguyên nên nội suy trực tiếp là an toàn. --}}
                                <x-credit-card.money-input
                                    expr="budget.amounts[{{ $category['id'] }}]"
                                    placeholder="0"
                                    class="w-full" />
                            </span>
                        </li>
                    @endforeach
                </ul>

                <div class="cs-total"><span class="muted">Tổng chi dự kiến</span><b class="num" x-text="ccMoneyVnd(planTotal())"></b></div>

                {{-- Lưu bộ chi tiêu theo tài khoản. --}}
                <div class="cs-save">
                    <label for="opt-save-name" class="cs-lbl" style="margin:0">Tên bộ chi tiêu</label>
                    <input id="opt-save-name" type="text" maxlength="150" x-model="save.name" placeholder="Ví dụ: Chi tiêu tháng 10/2026" class="cs-filter" style="width:100%">
                    <div style="display:flex;flex-wrap:wrap;gap:8px">
                        <button type="button" @click="saveProfile(false)" x-show="currentProfileId" x-cloak :disabled="loadBusy" class="btn">
                            Lưu đè bộ đang dùng
                        </button>
                        <button type="button" @click="saveProfile(true)" :disabled="loadBusy" class="btn btn-soft">
                            Lưu thành bộ mới
                        </button>
                    </div>
                    <p style="margin:0;font-size:12px" x-show="loadMessage" x-cloak
                       :style="loadError ? 'color:var(--danger)' : 'color:var(--accent-ink)'" x-text="loadMessage"></p>
                </div>

                {{-- Tuỳ chọn tối ưu (đầy đủ chức năng của engine). --}}
                <details class="cs-more" data-testid="optimize-options">
                    <summary>Tuỳ chọn tối ưu · phạm vi, tiêu chí, số thẻ</summary>
                    <div class="cs-opts">
                        <div>
                            <span class="cs-lbl">Phạm vi thẻ</span>
                            <template x-for="(label, key) in scopes" :key="key">
                                <label class="cs-radio">
                                    <input type="radio" name="optimize-scope" :value="key" x-model="budget.scope">
                                    <span>
                                        <b x-text="label.split(':')[0]"></b>
                                        <template x-if="label.includes(':')">
                                            <span class="muted" x-text="': ' + label.split(':').slice(1).join(':')"></span>
                                        </template>
                                    </span>
                                </label>
                            </template>
                        </div>
                        <label for="opt-criterion" class="cs-lbl" style="margin:0">Tiêu chí tối ưu
                            <select id="opt-criterion" x-model="budget.criterion" class="f-select" style="height:44px;margin-top:6px">
                                <template x-for="(label, key) in criteria" :key="key">
                                    <option :value="key" x-text="label"></option>
                                </template>
                            </select>
                        </label>
                        <label for="opt-max-copies" class="cs-lbl" style="margin:0">Số thẻ tối đa cho mỗi loại thẻ
                            <input id="opt-max-copies" type="number" min="1" max="{{ \App\Services\CreditCard\Optimizer\PortfolioOptimizerService::MAX_COPIES_LIMIT }}"
                                   x-model.number="budget.max_copies" class="cs-filter" style="width:100%;margin-top:6px">
                            <span class="muted" style="display:block;font-weight:400;font-size:12px;margin-top:4px">
                                Cho phép dùng tối đa bao nhiêu thẻ cùng một sản phẩm trong cùng phương án
                                (1 = mỗi loại thẻ dùng một lần). Hệ thống chỉ dùng thêm bản khi thật sự tăng hoàn tiền.
                            </span>
                        </label>
                        <label for="opt-max-desired-cards" class="cs-lbl" style="margin:0">Số thẻ tối đa mong muốn
                            <input id="opt-max-desired-cards" type="number" min="1"
                                   max="{{ \App\Services\CreditCard\Optimizer\PortfolioOptimizerService::MAX_DESIRED_CARDS_LIMIT }}"
                                   x-model.number="budget.max_desired_cards"
                                   title="Giới hạn tổng số thẻ khác nhau được sử dụng trong một phương án tối ưu. Không phải số thẻ được hiển thị."
                                   class="cs-filter" style="width:100%;margin-top:6px">
                            <span class="muted" style="display:block;font-weight:400;font-size:12px;margin-top:4px"
                                  title="Giới hạn tổng số thẻ khác nhau được sử dụng trong một phương án tối ưu. Không phải số thẻ được hiển thị.">
                                Tổng số thẻ KHÁC NHAU tối đa được dùng trong một phương án (ví dụ 3, 5, 8, 10).
                                Độc lập với “số thẻ tối đa cho mỗi loại thẻ”. Giới hạn này được áp ngay trong
                                quá trình tối ưu, không phải cắt bớt sau khi tính.
                            </span>
                        </label>
                        <label class="cs-split-tick" style="margin:0" data-testid="optimize-include-fee">
                            <input type="checkbox" x-model="budget.include_fee">
                            <span>
                                Tính phí thường niên (quy về tháng)
                                <span class="muted" style="display:block;font-weight:400;font-size:12px">
                                    Trừ phí năm/12 của mỗi thẻ trong phương án (miễn nếu chi tiêu tháng × 12 đạt mức miễn phí)
                                    rồi xếp hạng theo hoàn tiền ròng.
                                </span>
                            </span>
                        </label>
                    </div>
                </details>

                <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
                    <button type="submit" class="btn btn-primary" style="height:44px" :disabled="optimizeLoading">
                        <span x-show="! optimizeLoading">Tối ưu bộ thẻ</span>
                        <span x-show="optimizeLoading" x-cloak>Đang tối ưu…</span>
                    </button>
                    <span class="muted" style="font-size:12px">Chỉ mô phỏng — không mở thẻ, không ghi dữ liệu.</span>
                </div>

                <p class="cs-err" x-show="optimizeError" x-cloak x-text="optimizeError"></p>
                <p class="cs-err" x-show="optimizeFieldErrors.amounts" x-cloak x-text="optimizeFieldErrors.amounts"></p>
            </form>

            <section class="cs-res" aria-label="Phương án tối ưu">
                <div x-show="! optimizeResult && ! optimizeLoading" x-cloak class="panel empty" style="border-style:dashed">
                    Nhập chi tiêu theo danh mục rồi bấm “Tối ưu bộ thẻ”.
                </div>
                <div x-show="optimizeLoading" x-cloak class="panel empty">Đang tối ưu…</div>

            <template x-if="optimizeResult">
                <div class="cs-res">
                    {{-- Tổng quan phương án đề xuất (bản thiết kế: khung tóm tắt). --}}
                    <div class="cs-sum" x-show="optimizeResult.plans.length" data-testid="optimize-summary">
                        <div>
                            <small>Cashback tối đa với phương án đề xuất</small>
                            <div class="big" x-text="ccMoneyVnd(proposed().total_cashback)"></div>
                            <small x-text="'Tỷ lệ hoàn ' + ccNumber(proposed().total_rate) + '% · ' + (proposed().cards_count ?? 0) + ' thẻ'"></small>
                            <small style="display:block" x-show="proposed().net_cashback !== null && proposed().net_cashback !== undefined" x-cloak
                                   x-text="'Phí thường niên −' + ccMoneyVnd(proposed().annual_fee_total) + '/tháng · ròng ' + ccMoneyVnd(proposed().net_cashback)"></small>
                        </div>
                        <div style="text-align:right">
                            <small>Chi tiêu chưa phân bổ</small>
                            <div style="font-size:18px;font-weight:700"
                                 x-text="Number(proposed().unallocated_total) > 0 ? ccMoneyVnd(proposed().unallocated_total) : '0 đ'"></div>
                        </div>
                    </div>

                    <div class="panel" style="padding:14px 16px">
                        <p style="margin:0;font-size:13px;color:var(--muted)">
                            Tổng chi
                            <b style="color:var(--ink)" x-text="ccMoneyVnd(optimizeResult.total_input_number)"></b>
                            · tiêu chí
                            <b style="color:var(--ink)" x-text="optimizeResult.criterion_label"></b>.
                        </p>
                        <p class="muted" style="margin:4px 0 0;font-size:12px" x-show="optimizeResult.plan_count === 0">
                            Không tìm được phương án nào khả thi với dữ liệu hiện tại.
                        </p>
                        <p class="muted" style="margin:4px 0 0;font-size:12px" x-show="optimizeResult.plan_count === 1">
                            Chỉ tìm được một phương án phân bổ khác biệt với dữ liệu hiện tại.
                        </p>
                        <p class="muted" style="margin:4px 0 0;font-size:12px" x-show="optimizeResult.plan_count > 1"
                           x-text="optimizeResult.plans.length + ' / ' + optimizeResult.max_plans + ' phương án khác nhau được hiển thị.'"></p>
                        <p class="muted" style="margin:4px 0 0;font-size:12px;color:var(--muted-2)">
                            Các phương án được coi là trùng (gộp lại) khi phân bổ danh mục↔thẻ giống hệt nhau, kể cả tỷ lệ chia tiền.
                        </p>
                        <p class="muted" style="margin:4px 0 0;font-size:12px" x-show="optimizeResult.max_desired_cards">
                            Giới hạn số thẻ mong muốn:
                            <b x-text="optimizeResult.max_desired_cards + ' thẻ/phương án'"></b>.
                        </p>
                        <p class="muted" style="margin:4px 0 0;font-size:12px" x-show="optimizeResult.computation_time_label">
                            Thời gian tính toán (máy chủ):
                            <b x-text="optimizeResult.computation_time_label"></b>.
                        </p>
                        <p style="margin:4px 0 0;font-size:12px;color:var(--warn)" x-show="optimizeResult.timed_out">
                            Thuật toán đã chạm ngân sách thời gian cho phép nên dừng an toàn. Kết quả bên dưới là
                            phương án tốt nhất đã được tính và kiểm chứng đầy đủ (không có phân bổ dở dang).
                        </p>
                    </div>

                    {{-- Tóm tắt nhu cầu chi tiêu tháng --}}
                    <details class="panel cs-more" style="padding:14px 16px" x-show="optimizeResult.categories.length">
                        <summary>Tóm tắt nhu cầu chi tiêu tháng · <span x-text="optimizeResult.categories.length + ' danh mục có chi tiêu.'"></span></summary>
                        <dl style="margin:8px 0 0">
                            <template x-for="cat in optimizeResult.categories" :key="cat.id">
                                <div class="cs-kv">
                                    <dt x-text="cat.name"></dt>
                                    <dd class="num" x-text="ccMoneyVnd(cat.amount)"></dd>
                                </div>
                            </template>
                        </dl>
                        <div class="cs-kv" style="border-top:1px solid var(--line-2);margin-top:4px;padding-top:6px;font-weight:600">
                            <span>Tổng chi tiêu dự kiến</span>
                            <span class="num" x-text="ccMoneyVnd(optimizeResult.total_input_number)"></span>
                        </div>
                    </details>

                    <template x-for="plan in optimizeResult.plans" :key="plan.rank">
                        <section class="panel cs-plancard p-5 space-y-3"
                                 :class="plan.rank === 1 ? 'border-emerald-300 bg-emerald-50/40' : 'border-gray-100'">
                            <div class="flex items-start justify-between gap-3">
                                <div>
                                    <p class="font-semibold text-gray-800 text-sm">
                                        Phương án <span x-text="plan.rank"></span>
                                        <span class="text-xs font-medium text-gray-500" x-text="'· ' + plan.cards_count + ' thẻ'"></span>
                                        <span class="text-xs font-medium text-gray-500"
                                              x-show="plan.max_desired_cards"
                                              x-text="'/' + plan.max_desired_cards + ' thẻ tối đa'"></span>
                                        <span class="text-xs font-medium text-gray-500"
                                              x-show="plan.distinct_products < plan.cards_count"
                                              x-text="'· ' + plan.distinct_products + ' loại thẻ'"></span>
                                    </p>
                                    <p class="text-xs text-amber-700 mt-0.5"
                                       x-show="plan.card_limit_reached">
                                        Đã chạm giới hạn số thẻ mong muốn — một phần chi tiêu có thể được giữ lại chưa phân bổ.
                                    </p>
                                    <p class="text-xs text-gray-500 mt-0.5">
                                        Phân bổ các danh mục vào bộ thẻ; một danh mục có thể chia cho nhiều thẻ.
                                    </p>
                                </div>
                                <div class="text-right shrink-0">
                                    <p class="font-extrabold text-emerald-700" x-text="ccMoneyVnd(plan.total_cashback)"></p>
                                    <p class="text-xs text-gray-500" x-text="'hoàn ' + ccNumber(plan.total_rate) + '% tổng chi'"></p>
                                    <template x-if="plan.net_cashback !== null && plan.net_cashback !== undefined">
                                        <div>
                                            <p class="text-xs text-red-600" x-text="'phí −' + ccMoneyVnd(plan.annual_fee_total) + '/tháng'"></p>
                                            <p class="text-xs font-bold text-gray-800" x-text="'ròng ' + ccMoneyVnd(plan.net_cashback)"></p>
                                            <p class="text-xs text-amber-700" x-show="plan.annual_fee_unknown > 0"
                                               x-text="plan.annual_fee_unknown + ' thẻ chưa có dữ liệu phí'"></p>
                                        </div>
                                    </template>
                                </div>
                            </div>

                            <ul class="space-y-2">
                                <template x-for="card in plan.cards" :key="card.key">
                                    <li class="rounded-xl border border-gray-100 bg-white p-3 sm:p-4">
                                        <div class="flex items-start justify-between gap-3">
                                            <div class="min-w-0">
                                                <p class="font-medium text-gray-800 text-sm truncate">
                                                    <span x-text="card.name"></span>
                                                    <span class="ms-1 text-xs font-semibold"
                                                          :class="card.is_owned ? 'text-sky-700' : 'text-violet-700'"
                                                          x-text="card.is_owned ? '(thẻ của bạn)' : '(thẻ mới)'"></span>
                                                </p>
                                                <p class="text-xs text-gray-500 truncate">
                                                    <span x-show="card.bank_name" x-text="card.bank_name"></span>
                                                    <span x-show="card.tier_label" x-text="(card.bank_name ? ' · ' : '') + card.tier_label"></span>
                                                </p>
                                                @include('credit-card.partials.open-card-link', ['tid' => 'card.template_id', 'show' => '! card.is_owned'])
                                            </div>
                                            <div class="text-right shrink-0">
                                                <p class="font-bold text-emerald-700 tabular-nums" x-text="ccMoneyVnd(card.total_cashback)"></p>
                                                <p class="text-xs text-gray-500" x-text="'hoàn ' + ccNumber(card.rate) + '%'"></p>
                                                <p class="text-xs text-gray-500">
                                                    phân bổ
                                                    <span class="tabular-nums" x-text="ccMoneyVnd(card.allocated_total)"></span>
                                                </p>
                                                <p class="text-xs" x-show="card.annual_fee" x-cloak
                                                   :class="card.annual_fee && card.annual_fee.known ? 'text-gray-500' : 'text-amber-700'"
                                                   x-text="feeLabel(card.annual_fee)"></p>
                                            </div>
                                        </div>

                                        {{-- Điều kiện hoàn tiền: liệt kê TỪNG điều kiện (tier + đặc biệt)
                                             ngay dưới tên/thẻ, trước danh sách danh mục phân bổ. --}}
                                        {{-- Thẻ không có điều kiện nào: chỉ ghi gọn "Không có". --}}
                                        <p class="mt-2 text-xs text-gray-500"
                                           x-show="card.spending_condition && card.spending_condition.conditions && card.spending_condition.conditions.length && card.spending_condition.conditions.every(c => c.status === 'none')">
                                            Điều kiện hoàn tiền: <span class="font-medium text-gray-700">Không có</span>
                                        </p>

                                        <div class="mt-2 rounded-lg border border-gray-100 bg-gray-50/60 p-2"
                                             x-show="card.spending_condition && card.spending_condition.conditions && card.spending_condition.conditions.some(c => c.status !== 'none')">
                                            <p class="text-[11px] font-semibold uppercase tracking-wide text-gray-500">Điều kiện hoàn tiền</p>

                                            <ul class="mt-1 space-y-1">
                                                <template x-for="(cond, cidx) in (card.spending_condition ? card.spending_condition.conditions : [])" :key="'cond-' + card.key + '-' + cidx">
                                                    <li class="text-xs rounded border px-2 py-1.5"
                                                        :class="{
                                                            'bg-emerald-50 border-emerald-200': cond.status === 'met',
                                                            'bg-red-50 border-red-200': cond.status === 'not_met',
                                                            'bg-white border-gray-200': cond.status === 'none'
                                                        }">
                                                        <div class="flex items-start justify-between gap-2">
                                                            <span class="text-gray-700 font-medium" x-text="cond.label"></span>
                                                            <span class="shrink-0 rounded px-1.5 py-0.5 text-[11px] font-semibold"
                                                                  :class="{
                                                                      'bg-emerald-100 text-emerald-800': cond.status === 'met',
                                                                      'bg-red-100 text-red-700': cond.status === 'not_met',
                                                                      'bg-gray-100 text-gray-500': cond.status === 'none'
                                                                  }"
                                                                  x-text="cond.status_label"></span>
                                                        </div>

                                                        <dl class="mt-1 grid grid-cols-2 gap-x-3 gap-y-0.5 tabular-nums">
                                                            <div class="flex justify-between" x-show="Number(cond.required) > 0">
                                                                <dt class="text-gray-500">Tối thiểu</dt>
                                                                <dd class="text-gray-700" x-text="ccMoneyVnd(cond.required)"></dd>
                                                            </div>
                                                            <div class="flex justify-between">
                                                                <dt class="text-gray-500">Chi đủ điều kiện</dt>
                                                                <dd class="text-gray-700" x-text="ccMoneyVnd(cond.actual)"></dd>
                                                            </div>
                                                            <div class="flex justify-between" x-show="Number(cond.shortfall) > 0">
                                                                <dt class="text-gray-500">Còn thiếu</dt>
                                                                <dd class="text-red-700 font-semibold" x-text="ccMoneyVnd(cond.shortfall)"></dd>
                                                            </div>
                                                            <div class="flex justify-between" x-show="cond.activates_tier">
                                                                <dt class="text-gray-500">Kích hoạt</dt>
                                                                <dd class="text-gray-700" x-text="cond.activates_tier"></dd>
                                                            </div>
                                                        </dl>

                                                        <p class="mt-1 text-[11px] leading-snug text-gray-500"
                                                           x-show="cond.note"
                                                           x-text="cond.note"></p>
                                                    </li>
                                                </template>
                                            </ul>

                                            <p class="mt-1 text-[11px] text-gray-500"
                                               x-show="card.spending_condition.next_tier_label"
                                               x-text="'Bậc kế tiếp: ' + card.spending_condition.next_tier_label + (card.spending_condition.next_tier_min ? ' — từ ' + ccMoneyVnd(card.spending_condition.next_tier_min) : '')"></p>
                                        </div>

                                        <ul class="mt-2 space-y-1 border-t border-gray-100 pt-2">
                                            <template x-for="cat in card.categories" :key="cat.category_id">
                                                <li class="flex items-baseline justify-between gap-3 text-xs">
                                                    <span class="text-gray-600 truncate">
                                                        <span x-text="cat.category_name"></span>
                                                        <span class="text-gray-400" x-show="! cat.eligible"> · chưa xác định quyền lợi</span>
                                                    </span>
                                                    <span class="shrink-0 text-right">
                                                        <span class="tabular-nums text-gray-700" x-text="ccMoneyVnd(cat.amount)"></span>
                                                        <span class="ms-1 tabular-nums"
                                                              :class="Number(cat.cashback) > 0 ? 'font-semibold text-emerald-700' : 'text-gray-400'"
                                                              x-text="(Number(cat.cashback) > 0 ? '+' : '') + ccMoneyVnd(cat.cashback)"></span>
                                                    </span>
                                                </li>
                                            </template>
                                        </ul>

                                        <p class="text-xs text-gray-400 mt-2" x-show="card.scenario_reason" x-text="ccReasonLabel(card.scenario_reason)"></p>
                                        <p class="text-xs text-amber-700 mt-1" x-show="card.qualification_notice" x-text="card.qualification_notice"></p>
                                        <p class="text-xs text-amber-700 mt-1"
                                           x-show="card.depends_on_splitting"
                                           x-text="'Ưu đãi giả định chia khoản chi thành ' + card.simulated_transactions + ' giao dịch để dùng trần hoàn tiền theo giao dịch.'"></p>
                                        <p class="text-xs text-amber-700 mt-1"
                                           x-show="card.depends_on_online"
                                           x-text="'Có phần chi tiêu giả định thanh toán trực tuyến; tổng chi không đổi.'"></p>
                                        <p class="text-xs text-gray-400 mt-1" x-show="card.market_assumption" x-text="card.market_assumption"></p>
                                    </li>
                                </template>
                            </ul>

                            @include('credit-card.partials.open-card-sale-bar', ['names' => 'plan.cards.filter((c) => ! c.is_owned).map((c) => c.name)'])

                            {{-- Bảng phân bổ theo danh mục --}}
                            <div x-show="plan.category_breakdown && plan.category_breakdown.length"
                                 class="rounded-xl border border-gray-100 overflow-hidden">
                                <p class="px-3 sm:px-4 py-2 text-xs font-semibold uppercase tracking-wide text-gray-500 bg-gray-50">
                                    Phân bổ theo danh mục
                                </p>
                                <div class="overflow-x-auto">
                                    <table class="min-w-full text-xs">
                                        <thead>
                                            <tr class="text-left text-gray-500 border-b border-gray-100">
                                                <th class="px-3 py-2 font-medium">Danh mục</th>
                                                <th class="px-3 py-2 font-medium text-right">Ngân sách</th>
                                                <th class="px-3 py-2 font-medium">Phân bổ vào thẻ</th>
                                                <th class="px-3 py-2 font-medium text-right">Tiền hoàn</th>
                                                <th class="px-3 py-2 font-medium text-right">Chưa phân bổ</th>
                                            </tr>
                                        </thead>
                                        <tbody class="divide-y divide-gray-100">
                                            <template x-for="row in plan.category_breakdown" :key="row.category_id">
                                                <tr>
                                                    <td class="px-3 py-2 text-gray-700 align-top" x-text="row.category_name"></td>
                                                    <td class="px-3 py-2 text-right tabular-nums text-gray-700 align-top" x-text="ccMoneyVnd(row.budget)"></td>
                                                    <td class="px-3 py-2 align-top">
                                                        <ul class="space-y-0.5">
                                                            <template x-for="(split, si) in row.splits" :key="si">
                                                                <li class="flex items-baseline justify-between gap-2">
                                                                    <span class="text-gray-600 truncate" x-text="split.card_name"></span>
                                                                    <span class="tabular-nums text-gray-700 shrink-0" x-text="ccMoneyVnd(split.amount)"></span>
                                                                </li>
                                                            </template>
                                                            <li x-show="row.splits.length === 0" class="text-gray-400">Không gán cho thẻ nào</li>
                                                        </ul>
                                                    </td>
                                                    <td class="px-3 py-2 text-right tabular-nums align-top"
                                                        :class="Number(row.cashback) > 0 ? 'font-semibold text-emerald-700' : 'text-gray-400'"
                                                        x-text="ccMoneyVnd(row.cashback)"></td>
                                                    <td class="px-3 py-2 text-right tabular-nums align-top"
                                                        :class="Number(row.unallocated) > 0 ? 'text-amber-700 font-medium' : 'text-gray-400'"
                                                        x-text="Number(row.unallocated) > 0 ? ccMoneyVnd(row.unallocated) : '—'"></td>
                                                </tr>
                                            </template>
                                        </tbody>
                                    </table>
                                </div>
                            </div>

                            {{-- Chi tiêu hoàn thấp / Chưa phân bổ --}}
                            <div x-show="plan.low_rate_spend && (plan.low_rate_spend.activation.length || plan.low_rate_spend.unallocated.length)"
                                 class="rounded-xl border border-amber-100 bg-amber-50/40 p-3 sm:p-4 space-y-3">
                                <p class="text-xs font-semibold uppercase tracking-wide text-amber-700">Chi tiêu hoàn thấp / Chưa phân bổ</p>

                                <div x-show="plan.low_rate_spend.activation.length">
                                    <p class="text-xs font-medium text-gray-600">Dùng để kích hoạt ưu đãi (chưa sinh hoàn trực tiếp)</p>
                                    <ul class="mt-1 space-y-1">
                                        <template x-for="(row, i) in plan.low_rate_spend.activation" :key="i">
                                            <li class="text-xs text-gray-600 flex items-baseline justify-between gap-3">
                                                <span class="truncate">
                                                    <span x-text="row.category_name"></span>
                                                    <span class="text-gray-400"> → </span>
                                                    <span x-text="row.card_name"></span>
                                                    <span class="text-gray-400" x-show="row.condition" x-text="' · điều kiện: ' + row.condition"></span>
                                                    <span class="text-amber-700" x-show="! row.met" x-text="' · còn thiếu ' + ccMoneyVnd(row.shortfall)"></span>
                                                </span>
                                                <span class="tabular-nums text-gray-700 shrink-0" x-text="ccMoneyVnd(row.amount)"></span>
                                            </li>
                                        </template>
                                    </ul>
                                </div>

                                <div x-show="plan.low_rate_spend.unallocated.length">
                                    <p class="text-xs font-medium text-gray-600">Chưa phân bổ (giữ lại, không tính hoàn)</p>
                                    <ul class="mt-1 space-y-1">
                                        <template x-for="(row, i) in plan.low_rate_spend.unallocated" :key="i">
                                            <li class="text-xs text-gray-600 flex items-baseline justify-between gap-3">
                                                <span class="truncate">
                                                    <span x-text="row.category_name"></span>
                                                    <span class="text-gray-400" x-text="' · ' + row.reason"></span>
                                                </span>
                                                <span class="tabular-nums text-amber-700 font-medium shrink-0" x-text="ccMoneyVnd(row.amount)"></span>
                                            </li>
                                        </template>
                                    </ul>
                                </div>
                            </div>

                            {{-- Điều kiện chi tiêu và trạng thái kích hoạt từng thẻ --}}
                            <div x-show="plan.cards && plan.cards.length"
                                 class="rounded-xl border border-gray-100 overflow-hidden">
                                <p class="px-3 sm:px-4 py-2 text-xs font-semibold uppercase tracking-wide text-gray-500 bg-gray-50">
                                    Điều kiện chi tiêu và trạng thái kích hoạt
                                </p>
                                <div class="overflow-x-auto">
                                    <table class="min-w-full text-xs">
                                        <thead>
                                            <tr class="text-left text-gray-500 border-b border-gray-100">
                                                <th class="px-3 py-2 font-medium">Thẻ</th>
                                                <th class="px-3 py-2 font-medium text-right">Chi tiêu tối thiểu</th>
                                                <th class="px-3 py-2 font-medium text-right">Chi giả lập</th>
                                                <th class="px-3 py-2 font-medium text-right">Đủ điều kiện</th>
                                                <th class="px-3 py-2 font-medium text-right">Còn thiếu</th>
                                                <th class="px-3 py-2 font-medium">Trạng thái</th>
                                                <th class="px-3 py-2 font-medium text-right">Hoàn dự kiến</th>
                                            </tr>
                                        </thead>
                                        <tbody class="divide-y divide-gray-100">
                                            <template x-for="card in plan.cards" :key="'cond-' + card.key">
                                                <tr x-show="card.spending_condition">
                                                    <td class="px-3 py-2 align-top">
                                                        <span class="text-gray-700" x-text="card.spending_condition.card_name"></span>
                                                        <span class="block text-gray-400" x-show="card.spending_condition.tier_label" x-text="card.spending_condition.tier_label"></span>
                                                    </td>
                                                    <td class="px-3 py-2 text-right tabular-nums text-gray-700 align-top"
                                                        x-text="card.spending_condition.required_min_spend ? ccMoneyVnd(card.spending_condition.required_min_spend) : '—'"></td>
                                                    <td class="px-3 py-2 text-right tabular-nums text-gray-700 align-top" x-text="ccMoneyVnd(card.spending_condition.allocated_total)"></td>
                                                    <td class="px-3 py-2 text-right tabular-nums text-gray-700 align-top" x-text="ccMoneyVnd(card.spending_condition.eligible_total)"></td>
                                                    <td class="px-3 py-2 text-right tabular-nums align-top"
                                                        :class="Number(card.spending_condition.shortfall) > 0 ? 'text-amber-700 font-medium' : 'text-gray-400'"
                                                        x-text="Number(card.spending_condition.shortfall) > 0 ? ccMoneyVnd(card.spending_condition.shortfall) : '—'"></td>
                                                    <td class="px-3 py-2 align-top">
                                                        <span class="font-medium"
                                                              :class="card.spending_condition.status === 'met' ? 'text-emerald-700' : (card.spending_condition.status === 'not_met' ? 'text-amber-700' : 'text-gray-400')"
                                                              x-text="card.spending_condition.status_label"></span>
                                                    </td>
                                                    <td class="px-3 py-2 text-right tabular-nums text-emerald-700 align-top" x-text="ccMoneyVnd(card.spending_condition.expected_cashback)"></td>
                                                </tr>
                                            </template>
                                        </tbody>
                                    </table>
                                </div>
                                <ul class="px-3 sm:px-4 py-2 space-y-0.5 border-t border-gray-100">
                                    <template x-for="(card, ci) in plan.cards" :key="'condnote-' + ci">
                                        <template x-for="(note, ni) in (card.spending_condition ? card.spending_condition.notes : [])" :key="'n-' + ci + '-' + ni">
                                            <li class="text-xs text-gray-500">
                                                <span class="font-medium text-gray-600" x-text="card.spending_condition.card_name + ': '"></span>
                                                <span x-text="note"></span>
                                            </li>
                                        </template>
                                    </template>
                                </ul>
                            </div>

                            {{-- Chi tiết TỪNG điều kiện chi tiêu (đỏ/xanh theo từng điều kiện) --}}
                            <div x-show="plan.cards && plan.cards.some(c => c.spending_condition && c.spending_condition.conditions && c.spending_condition.conditions.length)"
                                 class="rounded-xl border border-gray-100 overflow-hidden">
                                <p class="px-3 sm:px-4 py-2 text-xs font-semibold uppercase tracking-wide text-gray-500 bg-gray-50">
                                    Chi tiết từng điều kiện chi tiêu
                                </p>
                                <div class="divide-y divide-gray-100">
                                    <template x-for="card in plan.cards" :key="'conddetail-' + card.key">
                                        <div x-show="card.spending_condition && card.spending_condition.conditions.length"
                                             class="px-3 sm:px-4 py-2">
                                            <p class="text-xs font-medium text-gray-700" x-text="card.spending_condition.card_name"></p>
                                            <ul class="mt-1 space-y-1">
                                                <template x-for="(cond, ci) in card.spending_condition.conditions" :key="'c-' + card.key + '-' + ci">
                                                    <li class="flex items-baseline justify-between gap-3 text-xs">
                                                        <span class="flex items-baseline gap-2 min-w-0">
                                                            <span class="inline-block h-2 w-2 rounded-full shrink-0"
                                                                  :class="cond.met ? 'bg-emerald-500' : 'bg-rose-500'"></span>
                                                            <span class="truncate text-gray-600" x-text="cond.label"></span>
                                                        </span>
                                                        <span class="tabular-nums shrink-0"
                                                              :class="cond.met ? 'text-emerald-700' : 'text-rose-600 font-medium'">
                                                            <span x-text="'cần ' + ccMoneyVnd(cond.required)"></span>
                                                            <span x-show="! cond.met" x-text="' · còn thiếu ' + ccMoneyVnd(cond.shortfall)"></span>
                                                            <span x-show="cond.met" x-text="' · đạt (' + ccMoneyVnd(cond.actual) + ')'"></span>
                                                        </span>
                                                    </li>
                                                </template>
                                            </ul>
                                        </div>
                                    </template>
                                </div>
                            </div>

                            {{-- Thẻ bị loại vì chưa đạt điều kiện hoàn tiền đặc biệt --}}
                            <div x-show="plan.excluded_candidates && plan.excluded_candidates.length"
                                 class="rounded-xl border border-rose-100 bg-rose-50/40 overflow-hidden">
                                <p class="px-3 sm:px-4 py-2 text-xs font-semibold uppercase tracking-wide text-rose-700">
                                    Thẻ bị loại vì chưa đạt điều kiện
                                </p>
                                <div class="divide-y divide-rose-100">
                                    <template x-for="(row, i) in plan.excluded_candidates" :key="'excl-' + i">
                                        <div class="px-3 sm:px-4 py-2">
                                            <p class="text-xs font-medium text-gray-700">
                                                <span x-text="row.card_name"></span>
                                                <span class="text-rose-600" x-text="' · ' + row.status_label"></span>
                                            </p>
                                            <ul class="mt-1 space-y-0.5">
                                                <template x-for="(cond, ci) in row.conditions" :key="'ec-' + i + '-' + ci">
                                                    <li class="flex items-baseline justify-between gap-3 text-xs">
                                                        <span class="flex items-baseline gap-2 min-w-0">
                                                            <span class="inline-block h-2 w-2 rounded-full bg-rose-500 shrink-0"></span>
                                                            <span class="truncate text-gray-600" x-text="cond.label"></span>
                                                        </span>
                                                        <span class="tabular-nums text-rose-600 font-medium shrink-0"
                                                              x-text="'cần ' + ccMoneyVnd(cond.required) + ' · còn thiếu ' + ccMoneyVnd(cond.shortfall)"></span>
                                                    </li>
                                                </template>
                                            </ul>
                                        </div>
                                    </template>
                                </div>
                            </div>

                            {{-- Nhật ký lựa chọn thẻ và phân bổ (thu gọn) --}}
                            <div x-show="plan.audit && plan.audit.length" x-data="{ open: false }"
                                 class="rounded-xl border border-gray-100 overflow-hidden">
                                <button type="button" @click="open = !open"
                                        class="w-full px-3 sm:px-4 py-2 flex items-center justify-between text-left bg-gray-50">
                                    <span class="text-xs font-semibold uppercase tracking-wide text-gray-500">
                                        Nhật ký lựa chọn thẻ và phân bổ
                                        <span class="ml-1 font-normal normal-case text-gray-400" x-text="'(' + plan.audit.length + ' bước)'"></span>
                                    </span>
                                    <span class="text-xs text-gray-400" x-text="open ? 'Thu gọn ▲' : 'Mở rộng ▼'"></span>
                                </button>
                                <ol x-show="open" class="px-3 sm:px-4 py-2 space-y-1 list-decimal list-inside">
                                    <template x-for="(entry, ei) in plan.audit" :key="'audit-' + ei">
                                        <li class="text-xs text-gray-600">
                                            <span :class="{
                                                    'text-gray-700 font-medium': entry.type === 'final',
                                                    'text-rose-600': entry.type === 'reject_category' || entry.type === 'condition_unmet',
                                                    'text-amber-700': entry.type === 'tier_fill' || entry.type === 'unallocated',
                                                    'text-emerald-700': entry.type === 'seed',
                                                }"
                                                  x-text="entry.message"></span>
                                        </li>
                                    </template>
                                </ol>
                            </div>
                        </section>
                    </template>

                    {{-- ===== Tab 2 — Tổng kết và đánh giá phương án ===== --}}
                    <div class="panel p-5 space-y-4"
                         x-show="optimizeResult.plans.length">
                        <p class="text-sm font-semibold text-gray-800">Tổng kết và đánh giá phương án</p>

                        <div class="grid gap-4 sm:grid-cols-2">
                            {{-- A. Nhu cầu ban đầu --}}
                            <div class="rounded-xl border border-gray-100 p-3 sm:p-4">
                                <p class="text-xs font-semibold uppercase tracking-wide text-gray-500">Nhu cầu ban đầu</p>
                                <p class="mt-2 text-sm text-gray-600">
                                    Tổng chi tiêu:
                                    <span class="font-semibold text-gray-800 tabular-nums" x-text="ccMoneyVnd(optimizeResult.total_input_number)"></span>
                                </p>
                                <p class="text-sm text-gray-600"
                                   x-text="optimizeResult.categories.length + ' danh mục có chi tiêu.'"></p>
                                <ul class="mt-2 space-y-0.5">
                                    <template x-for="cat in optimizeResult.categories" :key="cat.id">
                                        <li class="flex items-baseline justify-between gap-3 text-xs">
                                            <span class="text-gray-500 truncate" x-text="cat.name"></span>
                                            <span class="text-gray-700 tabular-nums shrink-0" x-text="ccMoneyVnd(cat.amount)"></span>
                                        </li>
                                    </template>
                                </ul>
                            </div>

                            {{-- B. Phương án đề xuất --}}
                            <div class="rounded-xl border border-gray-100 p-3 sm:p-4">
                                <p class="text-xs font-semibold uppercase tracking-wide text-gray-500">
                                    Phương án đề xuất
                                    <span x-text="proposed().rank ? '(phương án ' + proposed().rank + ')' : ''"></span>
                                </p>
                                <dl class="mt-2 space-y-1 text-sm text-gray-600">
                                    <div class="flex items-center justify-between gap-3">
                                        <dt>Số thẻ</dt>
                                        <dd class="font-medium text-gray-800" x-text="(proposed().cards_count ?? 0) + ' thẻ'"></dd>
                                    </div>
                                    <div class="flex items-center justify-between gap-3">
                                        <dt>Tổng tiền phân bổ</dt>
                                        <dd class="font-medium text-gray-800 tabular-nums" x-text="ccMoneyVnd(proposed().total_allocated)"></dd>
                                    </div>
                                    <div class="flex items-center justify-between gap-3">
                                        <dt>Tổng tiền hoàn dự kiến</dt>
                                        <dd class="font-semibold text-emerald-700 tabular-nums" x-text="ccMoneyVnd(proposed().total_cashback)"></dd>
                                    </div>
                                    <div class="flex items-center justify-between gap-3">
                                        <dt>Tỷ lệ hoàn hiệu dụng</dt>
                                        <dd class="font-medium text-gray-800" x-text="ccNumber(proposed().total_rate) + '%'"></dd>
                                    </div>
                                    <div class="flex items-center justify-between gap-3">
                                        <dt>Thẻ đang sở hữu được dùng</dt>
                                        <dd class="font-medium text-gray-800" x-text="(proposed().owned_cards ?? 0) + ' thẻ'"></dd>
                                    </div>
                                    <div class="flex items-center justify-between gap-3">
                                        <dt>Thẻ mới cần cân nhắc mở</dt>
                                        <dd class="font-medium text-gray-800" x-text="(proposed().new_cards ?? 0) + ' thẻ'"></dd>
                                    </div>
                                    <div class="flex items-center justify-between gap-3">
                                        <dt>Chi tiêu chưa chắc chắn quyền lợi</dt>
                                        <dd class="font-medium text-gray-800 tabular-nums"
                                            x-text="Number(proposed().uncertain_total) > 0 ? ccMoneyVnd(proposed().uncertain_total) : 'Không có'"></dd>
                                    </div>
                                    <div class="flex items-center justify-between gap-3">
                                        <dt>Chi tiêu chưa phân bổ</dt>
                                        <dd class="font-medium text-gray-800 tabular-nums"
                                            x-text="Number(proposed().unallocated_total) > 0 ? ccMoneyVnd(proposed().unallocated_total) : 'Không có'"></dd>
                                    </div>
                                </dl>
                            </div>
                        </div>

                        {{-- C. Mục tiêu và mức độ đạt mục tiêu --}}
                        <div class="rounded-xl border border-gray-100 p-3 sm:p-4">
                            <p class="text-xs font-semibold uppercase tracking-wide text-gray-500">Mục tiêu và mức độ đạt mục tiêu</p>
                            <p class="mt-2 text-sm text-gray-600">
                                Mục tiêu đã chọn:
                                <span class="font-medium text-gray-800" x-text="optimizeResult.criterion_label"></span>
                            </p>
                            <p class="text-sm text-gray-600">
                                Phương án đề xuất là phương án tốt nhất trong các phương án tìm được theo đúng tiêu chí này (kết quả của thuật toán tìm kiếm, không phải tối ưu toàn cục).
                            </p>
                            <ul class="mt-2 space-y-1">
                                <template x-for="(line, i) in assessmentLines()" :key="i">
                                    <li class="text-sm text-gray-700" x-text="'• ' + line"></li>
                                </template>
                            </ul>
                        </div>
                    </div>

                    <div class="panel p-5 space-y-1"
                         x-show="optimizeResult.notes.length">
                        <p class="text-sm font-semibold text-gray-800">Lưu ý</p>
                        <template x-for="(note, i) in optimizeResult.notes" :key="i">
                            <p class="text-xs text-gray-500" x-text="'• ' + note"></p>
                        </template>
                    </div>
                </div>
            </template>
            </section>
        </div>{{-- /tab optimize --}}

        {{-- ================= CHẾ ĐỘ 3 — TÌM THẺ THEO QUYỀN LỢI ================= --}}
        @include('credit-card.partials.benefit-search')

        @include('credit-card.partials.open-card-sale-modal')
    </div>

    @once
        @include('credit-card.partials.money-js')

        <script>
            /**
             * Nhãn tiếng Việt cho lý do không hoàn tiền — cùng tập mã mà
             * `Transaction::REASON_*` / `CashbackCalculator` phát ra.
             */
            function ccReasonLabel(reason) {
                const labels = {
                    no_policy_version: 'Thẻ chưa gắn chính sách hoàn tiền hiệu lực.',
                    no_matching_tier: 'Chưa đạt bậc hoàn tiền nào của chính sách.',
                    qualification_not_met: 'Chưa đạt điều kiện hoàn tiền đặc biệt của kỳ.',
                    below_minimum_spend: 'Chưa đạt mức chi tiêu tối thiểu của chính sách.',
                    no_category_rule: 'Chính sách không hoàn tiền cho danh mục này.',
                    below_min_transaction_amount: 'Giao dịch dưới mức tối thiểu của quy tắc.',
                    mcc_excluded: 'Chi tiêu không tính doanh số — không được hoàn tiền.',
                    no_cashback_category: 'Chi tiêu không hoàn tiền (vẫn tính vào doanh số).',
                    no_category: 'Giao dịch chưa có danh mục.',
                };

                return labels[reason] ?? (reason ?? '');
            }

            /** Nhãn loại cap đã chạm (engine phát ra mã `*_transaction`…). */
            function ccCapsLabel(caps) {
                const labels = {
                    per_transaction: 'giới hạn mỗi giao dịch',
                    per_category: 'giới hạn mỗi danh mục',
                    per_period_total: 'giới hạn cả kỳ',
                };

                return (caps ?? []).map((cap) => labels[cap] ?? cap).join(', ');
            }

            /**
             * Nhãn trạng thái đủ điều kiện của một bậc. Bậc chưa đạt kèm số tiền còn
             * thiếu và luôn được nêu là TIỀM NĂNG, không phải khoản chắc chắn nhận.
             */
            function ccTierStatusLabel(status, shortfall) {
                if (status === 'applied') {
                    return 'Đang áp dụng cho khoản chi này.';
                }

                if (status === 'not_met') {
                    return Number(shortfall) > 0
                        ? 'Chưa đạt điều kiện — còn thiếu ' + ccMoneyVnd(shortfall) + ' chi tiêu nữa.'
                        : 'Chưa đạt điều kiện của bậc này.';
                }

                if (status === 'passed') {
                    return 'Khoản chi này đã vượt mốc của bậc.';
                }

                return 'Không xác định đủ điều kiện cho bậc này.';
            }

            /** Hạn mức chính sách của một bậc (loại + số tiền) để hiển thị. */
            function ccCapDetailsLabel(caps) {
                return (caps ?? [])
                    .map((cap) => ccCapsLabel([cap.type]) + ': ' + ccMoneyVnd(cap.limit))
                    .join(', ');
            }

            /**
             * State trang "Lựa chọn thẻ" — CHỈ giữ nhu cầu + kết quả, mọi phép
             * tính tiền nằm ở server (`CardRecommendationService`).
             *
             * `need` là object để component con (`money-input`, `searchable-select`)
             * ghi ngược vào đúng thuộc tính của state cha.
             */
            function cardRecommendation(config) {
                return {
                    endpoint: config.endpoint,
                    optimizeEndpoint: config.optimizeEndpoint,
                    scopes: config.scopes,
                    criteria: config.criteria,
                    tab: 'need',
                    need: { amount: '', category_id: '', useMcc: false, mcc: '', splittable: false, include_fee: false },
                    /** mcc ⇒ danh mục mặc định (admin gán ở "Mã MCC & danh mục"). */
                    mccDefaults: Object.fromEntries((config.mccOptions ?? []).map((o) => [o.id, o.default_category_id])),
                    loading: false,
                    error: '',
                    fieldErrors: { amount: '', category_id: '', mcc: '' },
                    result: null,
                    budget: { scope: 'compare', criterion: 'balance', amounts: {}, filter: '', max_copies: 1, max_desired_cards: {{ \App\Services\CreditCard\Optimizer\PortfolioOptimizerService::MAX_DESIRED_CARDS_LIMIT }}, include_fee: false },
                    optimizeLoading: false,
                    optimizeError: '',
                    optimizeFieldErrors: {},
                    optimizeResult: null,
                    profiles: config.profiles ?? [],
                    reports: config.reports ?? [],
                    load: { profileId: '', reportId: '', period: 'current' },
                    save: { name: '' },
                    currentProfileId: null,
                    loadBusy: false,
                    loadMessage: '',
                    loadError: false,
                    /** Nguồn danh sách kết quả "Gợi ý thẻ": `mine` | `market`. */
                    src: 'mine',
                    runTimer: null,
                    cardColors: config.cardColors ?? {},
                    palette: config.palette ?? ['#667085'],
                    onHashChange: null,
                    /** Nút mở thẻ (chỉ người được phép thấy — xem CardOpeningInfoService); null ⇒ ẩn hết. */
                    openCard: config.openCard ?? null,
                    sale: { open: false, choices: [], picked: '', copied: false },

                    /** Link "Mở thẻ online" của mẫu thẻ (rỗng ⇒ thẻ không có / admin tắt). */
                    onlineUrl(templateId) {
                        return (templateId && this.openCard?.online?.[templateId]) || '';
                    },

                    /** Mở popup Liên hệ Sale; `names` = các thẻ đang được đề xuất để khách chọn. */
                    openSale(names) {
                        if (!this.openCard?.sale) return;
                        this.sale.choices = [...new Set((names ?? []).filter(Boolean))];
                        this.sale.picked = this.sale.choices[0] ?? '';
                        this.sale.copied = false;
                        this.sale.open = true;
                    },

                    saleMessage() {
                        return this.sale.picked
                            ? 'Tôi muốn mở thẻ ' + this.sale.picked + ', nhờ bạn tư vấn giúp.'
                            : 'Tôi cần tư vấn mở thẻ tín dụng.';
                    },

                    /** Zalo không cho điền sẵn tin nhắn qua link ⇒ chép sẵn câu để khách dán. */
                    copySaleMessage() {
                        try {
                            navigator.clipboard?.writeText(this.saleMessage()).then(() => { this.sale.copied = true; }).catch(() => {});
                        } catch (e) {}
                    },

                    destroy() {
                        if (this.onHashChange) window.removeEventListener('hashchange', this.onHashChange);
                        clearTimeout(this.runTimer);
                    },

                    init() {
                        if (config.initialTab === 'optimize' || window.location.hash === '#toi-uu') {
                            this.tab = 'optimize';
                        }

                        if (config.initialTab === 'benefits' || window.location.hash === '#quyen-loi') {
                            this.tab = 'benefits';
                        }

                        if (config.initialCategoryId) {
                            this.need.category_id = String(config.initialCategoryId);
                        }

                        // Bản thiết kế: kết quả tự tính lại khi đổi danh mục / số tiền.
                        this.$watch('need.amount', () => this.autoRun());
                        this.$watch('need.category_id', () => this.autoRun());
                        // Chế độ MCC: danh mục = danh mục mặc định của MCC (trống nếu chưa gán),
                        // ô danh mục bị khoá. Tắt chế độ ⇒ bỏ MCC, mở lại ô danh mục.
                        this.$watch('need.useMcc', (on) => {
                            if (! on) {
                                this.need.mcc = '';
                            }

                            this.need.category_id = '';
                            this.result = null;
                            this.autoRun();
                        });
                        this.$watch('need.mcc', (mcc) => {
                            const categoryId = mcc ? this.mccDefaults[mcc] : null;

                            this.need.category_id = categoryId ? String(categoryId) : '';
                            this.autoRun();
                        });
                        this.$watch('need.splittable', () => this.autoRun());
                        this.$watch('need.include_fee', () => this.autoRun());

                        // Giữ tham chiếu để destroy() gỡ (chuyển trang không tải lại ⇒ không để sót listener cũ).
                        this.onHashChange = () => {
                            this.tab = { '#toi-uu': 'optimize', '#quyen-loi': 'benefits' }[window.location.hash] ?? 'need';
                        };
                        window.addEventListener('hashchange', this.onHashChange);

                        if (config.initialProfileId && this.profiles.some((p) => p.id === config.initialProfileId)) {
                            this.load.profileId = String(config.initialProfileId);
                            this.loadProfile();
                        }
                    },

                    /** Đổi chế độ + giữ `#toi-uu` trên URL (link từ Báo cáo mở thẳng tab Tối ưu). */
                    setTab(next) {
                        this.tab = next;
                        const hash = { optimize: '#toi-uu', benefits: '#quyen-loi' }[next];
                        history.replaceState(null, '', hash ?? window.location.pathname + window.location.search);
                    },

                    pickCategory(id) {
                        if (this.need.useMcc) return;

                        this.need.category_id = String(id);
                    },

                    /** Gọi lại gợi ý sau khoảng lặng khi đủ số tiền + danh mục. */
                    autoRun() {
                        clearTimeout(this.runTimer);

                        if (! (Number(this.need.amount) > 0) || ! this.hasTarget()) {
                            return;
                        }

                        this.runTimer = setTimeout(() => this.run(), 450);
                    },

                    /** Đủ "đích" để gợi ý: chế độ MCC cần MCC (server tự lấy danh mục), còn lại cần danh mục. */
                    hasTarget() {
                        return this.need.useMcc
                            ? (this.need.mcc !== '' && this.need.mcc !== null)
                            : (this.need.category_id !== '' && this.need.category_id !== null);
                    },

                    /** Số tiền dạng gọn (500K, 1,5tr) cho nút chọn nhanh / ô tóm tắt. */
                    ccShort(value) {
                        const n = Number(value ?? 0);

                        if (n >= 1e6) return (n / 1e6).toLocaleString('vi-VN', { maximumFractionDigits: 2 }) + 'tr';
                        if (n >= 1e3) return Math.round(n / 1e3) + 'K';

                        return Math.round(n) + 'đ';
                    },

                    /**
                     * Nhãn phí thường niên quy về tháng (chỉ có khi Admin bật "Tính phí thường niên").
                     * `fee` = object `annual_fee` từ server; `net` = hoàn ròng (tuỳ chọn).
                     */
                    feeLabel(fee, net = null) {
                        if (! fee) {
                            return '';
                        }

                        let text;

                        if (! fee.known) {
                            text = 'Phí thường niên: chưa có dữ liệu';
                        } else if (fee.waived) {
                            text = 'Phí ' + ccMoneyVnd(fee.monthly_fee_full) + '/tháng — được miễn (đủ chi tiêu ' + this.ccShort(fee.waiver_spend) + '/năm)';
                        } else {
                            text = 'Phí −' + ccMoneyVnd(fee.monthly_fee) + '/tháng (' + ccMoneyVnd(fee.annual_fee) + '/năm)';
                        }

                        return net === null ? text : text + ' · ròng ' + ccMoneyVnd(net);
                    },

                    /** Thẻ của tôi tốt nhất cho khoản chi (server đã xếp hạng). */
                    bestMine() {
                        const first = this.result?.my_cards?.[0];

                        return first && first.eligible && Number(first.cashback) > 0 ? first : null;
                    },

                    /** Ghi chú cho khung "Nên quẹt" — câu chữ đều do server trả. */
                    notesFor(row) {
                        const notes = [];

                        if (! row) return notes;
                        if (row.caps_applied?.length) notes.push(['warn', 'Đã chạm giới hạn: ' + ccCapsLabel(row.caps_applied)]);
                        if (row.max_spend && Number(row.max_spend.over_limit) > 0) notes.push(['warn', 'Cảnh báo: ' + ccMoneyVnd(row.max_spend.over_limit) + ' vượt mức sẽ không được hoàn.']);
                        if (row.max_spend?.reason === 'quota_exhausted' && row.max_spend.message) notes.push(['warn', row.max_spend.message]);
                        if (row.spend_goal?.status === 'short') notes.push(['info', row.spend_goal.message]);
                        if (row.spend_goal?.status === 'not_counted') notes.push(['info', row.spend_goal.message]);
                        if (row.needs_spend) notes.push(['good', 'Giúp thẻ đạt mốc chi tiêu của kỳ']);
                        if (row.mcc_verdict === 'outside') notes.push(['warn', '⚠ MCC ' + this.result?.scenario?.mcc + ' ngoài nhóm ưu đãi của thẻ — chỉ hưởng mức cơ bản.']);

                        return notes;
                    },

                    colorOfCard(id) {
                        return this.cardColors[id] ?? '#667085';
                    },

                    colorOfTemplate(id) {
                        return this.palette[Number(id) % this.palette.length] ?? '#667085';
                    },

                    /** Thẻ thị trường tốt nhất hơn/kém thẻ tốt nhất đang có bao nhiêu. */
                    marketGapLabel() {
                        const market = Number(this.result?.market_cards?.[0]?.cashback ?? 0);
                        const mine = Number(this.bestMine()?.cashback ?? 0);
                        const gap = market - mine;

                        return gap > 0.5 ? 'nhiều hơn ' + ccMoneyVnd(gap) : 'thẻ của bạn đang tốt hơn hoặc bằng';
                    },

                    /** Tổng chi dự kiến của bảng nhập Tối ưu. */
                    planTotal() {
                        return Object.values(this.budget.amounts).reduce((sum, v) => sum + Number(v ?? 0), 0);
                    },

                    selectedReportPeriods() {
                        return this.reports.find((r) => String(r.id) === this.load.reportId)?.periods ?? [];
                    },

                    /** Ghi đè toàn bộ ô số tiền bằng bộ mới (danh mục không có trong bộ về trống). */
                    applyAmounts(amounts) {
                        const next = {};
                        // Bộ chi tiêu / báo cáo có thể chứa danh mục đã ẩn khỏi bảng Tối ưu
                        // (Lương, Phí, Hoàn tiền…) ⇒ bỏ qua để không âm thầm gửi đi.
                        const allowed = new Set((config.optimizeCategoryIds ?? []).map(String));

                        for (const [categoryId, amount] of Object.entries(amounts ?? {})) {
                            if (Number(amount) > 0 && (! allowed.size || allowed.has(String(categoryId)))) {
                                next[categoryId] = Number(amount);
                            }
                        }

                        this.budget.amounts = next;
                        this.optimizeResult = null;

                        return Object.keys(next).length;
                    },

                    flash(message, isError = false) {
                        this.loadMessage = message;
                        this.loadError = isError;
                    },

                    loadProfile() {
                        const profile = this.profiles.find((p) => String(p.id) === this.load.profileId);

                        if (! profile) {
                            return;
                        }

                        const count = this.applyAmounts(profile.amounts);
                        this.currentProfileId = profile.id;
                        this.save.name = profile.name;
                        this.flash('Đã tải “' + profile.name + '”: ' + count + ' danh mục · ' + ccMoneyVnd(profile.total) + '.');
                    },

                    async loadReport() {
                        if (! this.load.reportId) {
                            return;
                        }

                        this.loadBusy = true;

                        try {
                            const url = new URL(config.reportSpendingEndpoint.replace('__ID__', this.load.reportId), window.location.origin);
                            url.searchParams.set('period', this.load.period || 'current');

                            const response = await fetch(url.toString(), {
                                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                            });
                            const payload = await response.json().catch(() => ({}));

                            if (! response.ok) {
                                this.flash('Không tải được chi tiêu từ báo cáo.', true);

                                return;
                            }

                            const count = this.applyAmounts(payload.data.amounts);
                            const periodLabel = this.selectedReportPeriods().find((o) => o.key === payload.data.period)?.label ?? '';
                            this.currentProfileId = null;
                            this.save.name = (payload.data.name + ' – ' + periodLabel).slice(0, 150);

                            this.flash(count === 0
                                ? 'Kỳ này chưa có chi tiêu theo danh mục nào.'
                                : 'Đã tải ' + count + ' danh mục · ' + ccMoneyVnd(payload.data.total) + ' từ báo cáo. Sửa số nếu cần rồi bấm “Lưu thành bộ mới”.', count === 0);
                        } catch (e) {
                            this.flash('Không kết nối được máy chủ. Vui lòng thử lại.', true);
                        } finally {
                            this.loadBusy = false;
                        }
                    },

                    async saveProfile(asNew) {
                        const amounts = {};

                        for (const [categoryId, amount] of Object.entries(this.budget.amounts)) {
                            const value = Math.round(Number(amount ?? 0));

                            if (value > 0) {
                                amounts[categoryId] = value;
                            }
                        }

                        if (Object.keys(amounts).length === 0) {
                            this.flash('Nhập số tiền cho ít nhất một danh mục trước khi lưu.', true);

                            return;
                        }

                        if (! this.save.name.trim()) {
                            this.flash('Đặt tên cho bộ chi tiêu trước khi lưu.', true);

                            return;
                        }

                        const updating = ! asNew && this.currentProfileId;
                        this.loadBusy = true;

                        try {
                            const response = await fetch(updating ? config.profilesEndpoint + '/' + this.currentProfileId : config.profilesEndpoint, {
                                method: updating ? 'PATCH' : 'POST',
                                headers: {
                                    'Accept': 'application/json',
                                    'Content-Type': 'application/json',
                                    'X-Requested-With': 'XMLHttpRequest',
                                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                                },
                                body: JSON.stringify({ name: this.save.name.trim(), amounts }),
                            });
                            const payload = await response.json().catch(() => ({}));

                            if (! response.ok) {
                                this.flash(this.firstOf(payload?.errors?.name) || this.firstOf(payload?.errors?.amounts) || 'Không lưu được bộ chi tiêu.', true);

                                return;
                            }

                            const saved = payload.data;
                            this.profiles = [saved, ...this.profiles.filter((p) => p.id !== saved.id)];
                            this.currentProfileId = saved.id;
                            this.load.profileId = String(saved.id);
                            this.flash((updating ? 'Đã lưu đè “' : 'Đã lưu bộ mới “') + saved.name + '”.');
                        } catch (e) {
                            this.flash('Không kết nối được máy chủ. Vui lòng thử lại.', true);
                        } finally {
                            this.loadBusy = false;
                        }
                    },

                    async deleteProfile() {
                        const profile = this.profiles.find((p) => String(p.id) === this.load.profileId);

                        if (! profile || ! window.confirm('Xoá bộ chi tiêu “' + profile.name + '”?')) {
                            return;
                        }

                        try {
                            const response = await fetch(config.profilesEndpoint + '/' + profile.id, {
                                method: 'DELETE',
                                headers: {
                                    'Accept': 'application/json',
                                    'X-Requested-With': 'XMLHttpRequest',
                                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                                },
                            });

                            if (! response.ok) {
                                this.flash('Không xoá được bộ chi tiêu.', true);

                                return;
                            }

                            this.profiles = this.profiles.filter((p) => p.id !== profile.id);
                            this.load.profileId = '';

                            if (this.currentProfileId === profile.id) {
                                this.currentProfileId = null;
                            }

                            this.flash('Đã xoá “' + profile.name + '”.');
                        } catch (e) {
                            this.flash('Không kết nối được máy chủ. Vui lòng thử lại.', true);
                        }
                    },

                    async run() {
                        this.error = '';
                        this.fieldErrors = { amount: '', category_id: '', mcc: '' };

                        if (! (Number(this.need.amount) > 0)) {
                            this.fieldErrors.amount = 'Vui lòng nhập số tiền lớn hơn 0.';

                            return;
                        }

                        if (! this.hasTarget()) {
                            if (this.need.useMcc) {
                                this.fieldErrors.mcc = 'Vui lòng chọn mã MCC.';
                            } else {
                                this.fieldErrors.category_id = 'Vui lòng chọn danh mục chi tiêu.';
                            }

                            return;
                        }

                        this.loading = true;

                        try {
                            const url = new URL(this.endpoint, window.location.origin);
                            url.searchParams.set('amount', this.need.amount);

                            // Chế độ MCC chỉ gửi MCC — danh mục do server quyết định theo MCC.
                            if (this.need.useMcc) {
                                url.searchParams.set('mcc', this.need.mcc);
                            } else {
                                url.searchParams.set('category_id', this.need.category_id);
                            }

                            if (this.need.splittable) {
                                url.searchParams.set('splittable', '1');
                            }

                            if (this.need.include_fee) {
                                url.searchParams.set('include_annual_fee', '1');
                            }

                            const response = await fetch(url.toString(), {
                                headers: {
                                    'Accept': 'application/json',
                                    'X-Requested-With': 'XMLHttpRequest',
                                },
                            });

                            const payload = await response.json().catch(() => ({}));

                            if (! response.ok) {
                                if (payload?.errors) {
                                    this.fieldErrors = {
                                        amount: this.firstOf(payload.errors.amount),
                                        category_id: this.firstOf(payload.errors.category_id),
                                        mcc: this.firstOf(payload.errors.mcc),
                                    };
                                    this.error = 'Vui lòng kiểm tra lại các ô được đánh dấu.';
                                } else {
                                    this.error = 'Không tính được đề xuất. Vui lòng thử lại.';
                                }

                                return;
                            }

                            this.result = payload.data;
                        } catch (e) {
                            this.error = 'Không kết nối được máy chủ. Vui lòng thử lại.';
                        } finally {
                            this.loading = false;
                        }
                    },

                    /** Số danh mục đang nhập + tổng chi (dạng chuỗi ngắn). */
                    coveredText() {
                        let count = 0;
                        let total = 0;

                        for (const [categoryId, amount] of Object.entries(this.budget.amounts)) {
                            const value = Number(amount ?? 0);

                            if (value > 0) {
                                count++;
                                total += value;
                            }
                        }

                        if (count === 0) {
                            return 'Chưa có danh mục nào nhập số tiền.';
                        }

                        return count + ' danh mục · tổng ' + ccMoneyVnd(total);
                    },

                    /**
                     * Chạy tối ưu: gửi scope + criterion + amounts (chỉ giữ danh mục
                     * có số tiền > 0) lên `credit-cards.compare.optimize`.
                     */
                    async optimizeRun() {
                        this.optimizeError = '';
                        this.optimizeFieldErrors = {};

                        const amounts = {};

                        for (const [categoryId, amount] of Object.entries(this.budget.amounts)) {
                            const value = Number(amount ?? 0);

                            if (value > 0) {
                                amounts[categoryId] = value;
                            }
                        }

                        if (Object.keys(amounts).length === 0) {
                            this.optimizeFieldErrors = { amounts: 'Vui lòng nhập số tiền cho ít nhất một danh mục.' };

                            return;
                        }

                        this.optimizeLoading = true;

                        try {
                            const url = new URL(this.optimizeEndpoint, window.location.origin);
                            url.searchParams.set('scope', this.budget.scope);
                            url.searchParams.set('criterion', this.budget.criterion);
                            url.searchParams.set('max_copies_per_card', String(this.budget.max_copies || 1));

                            const maxDesiredCards = Number(this.budget.max_desired_cards);
                            url.searchParams.set('max_desired_cards', String(maxDesiredCards > 0 ? maxDesiredCards : {{ \App\Services\CreditCard\Optimizer\PortfolioOptimizerService::MAX_DESIRED_CARDS_LIMIT }}));

                            if (this.budget.include_fee) {
                                url.searchParams.set('include_annual_fee', '1');
                            }

                            for (const [categoryId, amount] of Object.entries(amounts)) {
                                url.searchParams.set('amounts[' + categoryId + ']', String(amount));
                            }

                            const response = await fetch(url.toString(), {
                                headers: {
                                    'Accept': 'application/json',
                                    'X-Requested-With': 'XMLHttpRequest',
                                },
                            });

                            const payload = await response.json().catch(() => ({}));

                            if (! response.ok) {
                                this.optimizeError = payload?.errors
                                    ? (this.firstOf(payload.errors.amounts) || 'Vui lòng kiểm tra lại thông tin.')
                                    : 'Không tối ưu được. Vui lòng thử lại.';
                                this.optimizeFieldErrors = payload?.errors ?? {};

                                return;
                            }

                            this.optimizeResult = payload.data;
                        } catch (e) {
                            this.optimizeError = 'Không kết nối được máy chủ. Vui lòng thử lại.';
                        } finally {
                            this.optimizeLoading = false;
                        }
                    },

                    firstOf(list) {
                        return Array.isArray(list) && list.length ? list[0] : '';
                    },

                    /** Phương án đang được đề xuất (hạng 1) — object rỗng khi chưa có. */
                    proposed() {
                        return (this.optimizeResult?.plans?.[0]) ?? {};
                    },

                    /** Mức hoàn cao nhất trong TẤT CẢ phương án tìm được (server trả về). */
                    bestCashback() {
                        return Number(this.optimizeResult?.best_cashback ?? 0);
                    },

                    /**
                     * Phương án dùng ÍT THẺ HƠN phương án đề xuất, nếu có trong tập
                     * đã trả về — dùng để nêu đánh đổi "ít thẻ hơn, hoàn thấp hơn".
                     */
                    fewerCardsAlternative() {
                        const plans = this.optimizeResult?.plans ?? [];
                        const chosen = plans[0];

                        if (! chosen) {
                            return null;
                        }

                        let result = null;

                        for (const plan of plans) {
                            if (plan.cards_count < chosen.cards_count
                                && (! result || plan.cards_count < result.cards_count)) {
                                result = plan;
                            }
                        }

                        return result;
                    },

                    /**
                     * Các kết luận ĐỊNH TÍNH (có giải thích, dựa trên số liệu thật đã
                     * trả về) — KHÔNG bịa điểm số phần trăm mục tiêu.
                     */
                    assessmentLines() {
                        const chosen = this.proposed();

                        if (! chosen.cards_count) {
                            return ['Chưa có phương án để đánh giá.'];
                        }

                        const lines = [];
                        const chosenCashback = Number(chosen.total_cashback);
                        const best = this.bestCashback();
                        const gap = best - chosenCashback;

                        if (gap > 0.5) {
                            lines.push('Tiền hoàn thấp hơn ' + ccMoneyVnd(gap) + ' so với phương án hoàn tối đa trong các phương án tìm được.');
                        } else {
                            lines.push('Đạt mức hoàn tiền cao nhất trong các phương án tìm được.');
                        }

                        const fewer = this.fewerCardsAlternative();

                        if (fewer) {
                            const diff = Number(fewer.total_cashback) - chosenCashback;

                            lines.push(diff < -0.5
                                ? 'Có phương án dùng ít hơn (' + fewer.cards_count + ' so với ' + chosen.cards_count + ' thẻ) nhưng tiền hoàn thấp hơn ' + ccMoneyVnd(Math.abs(diff)) + '.'
                                : 'Có phương án dùng ít hơn (' + fewer.cards_count + ' thẻ) với tiền hoàn không thấp hơn.');
                        } else if (chosen.cards_count <= 1) {
                            lines.push('Phương án đã dùng ít thẻ nhất có thể trong các phương án tìm được.');
                        } else {
                            lines.push('Không tìm được phương án dùng ít thẻ hơn so với phương án đề xuất.');
                        }

                        if (Number(chosen.new_cards) > 0) {
                            lines.push('Chưa đủ dữ liệu để xác nhận điều kiện ưu đãi của ' + chosen.new_cards + ' thẻ mới cần cân nhắc mở.');
                        }

                        return lines;
                    },
                };
            }
        </script>
    @endonce

    {{-- Popup "Lưu ý" chính sách hoàn tiền (nút cam cạnh mỗi thẻ được gợi ý). --}}
    <x-credit-card.notice-modal />

</x-credit-card.layout>
