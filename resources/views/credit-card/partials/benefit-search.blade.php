{{--
    Tab "Tìm thẻ theo quyền lợi" (Lựa chọn thẻ) — component Alpine RIÊNG `benefitSearch`,
    lồng trong `cardRecommendation` (đọc `tab` của cha để chỉ tải dữ liệu khi mở tab).

    Dữ liệu: JSON `credit-cards.compare.benefits` (CardBenefitSearchService) — mọi mẫu thẻ
    hệ thống + thông số sản phẩm + mức hoàn cao nhất theo danh mục. Lọc/sắp xếp ở trình
    duyệt. Quy ước: giá trị NULL = CHƯA CÓ DỮ LIỆU ⇒ thẻ vào nhóm "chưa đủ dữ liệu",
    KHÔNG bị coi là không đạt.
--}}
<div x-show="tab === 'benefits'" x-cloak class="cs-split"
     x-data="benefitSearch(@js(['endpoint' => route('credit-cards.compare.benefits')]))"
     x-init="$watch('tab', (v) => { if (v === 'benefits') load(); }); if (tab === 'benefits') load();"
     data-testid="compare-benefit-search">

    <div class="panel cs-plan" aria-label="Chọn quyền lợi">
        <div>
            <span class="cs-lbl">Quyền lợi bạn cần (chọn một hoặc nhiều)</span>
            <div class="chips" style="display:flex;flex-wrap:wrap;gap:8px">
                <template x-for="def in defs" :key="def.key">
                    <button type="button" class="chipbtn" :aria-pressed="selected[def.key] ? 'true' : 'false'"
                            @click="toggle(def.key)" x-text="def.icon + ' ' + def.label"></button>
                </template>
            </div>
        </div>

        <div class="cs-opts" style="margin-top:0">
            <label class="cs-lbl" style="margin:0" x-show="selected.fx" x-cloak>Phí ngoại tệ tối đa (%)
                <input type="number" min="0" step="0.1" x-model="limits.fx" placeholder="vd: 2" class="cs-filter" style="width:100%;margin-top:6px">
            </label>
            <label class="cs-lbl" style="margin:0" x-show="selected.lounge" x-cloak>Số lượt phòng chờ tối thiểu / năm
                <input type="number" min="1" step="1" x-model="limits.lounge" placeholder="vd: 4" class="cs-filter" style="width:100%;margin-top:6px">
            </label>
            <label class="cs-lbl" style="margin:0" x-show="selected.annual_fee" x-cloak>Phí thường niên tối đa (đ/năm)
                <input type="number" min="0" step="100000" x-model="limits.annual_fee" placeholder="vd: 600000" class="cs-filter" style="width:100%;margin-top:6px">
            </label>

            <div x-show="selected.cashback" x-cloak>
                <span class="cs-lbl">Danh mục chi tiêu cần hoàn tiền</span>
                <input type="search" x-model="catQuery" placeholder="Tìm danh mục…" class="cs-filter" style="width:100%;margin-bottom:8px">
                <div style="display:flex;flex-wrap:wrap;gap:6px;max-height:220px;overflow-y:auto">
                    <template x-for="cat in visibleCategories()" :key="cat.id">
                        <button type="button" class="chipbtn" style="min-height:34px"
                                :aria-pressed="categoryIds.includes(cat.id) ? 'true' : 'false'"
                                @click="toggleCategory(cat.id)" x-text="cat.name"></button>
                    </template>
                </div>
            </div>

            <label class="cs-lbl" style="margin:0" x-show="sortOptions().length > 1" x-cloak>Sắp xếp theo
                <select x-model="sort" class="f-select" style="height:40px;margin-top:6px;width:100%">
                    <template x-for="opt in sortOptions()" :key="opt.key">
                        <option :value="opt.key" x-text="opt.label"></option>
                    </template>
                </select>
            </label>
        </div>

        <p class="muted" style="margin:0;font-size:12px">
            Số liệu theo biểu phí/trang sản phẩm chính thức của ngân hàng (xem ghi chú từng thẻ).
            Phí ngoại tệ là mức chuẩn, không tính khuyến mãi; lượt phòng chờ chỉ tính lượt miễn phí cố định.
            Bấm vào từng thẻ để xem đủ chi phí, khuyến mãi, thông tin thẻ và tài liệu hồ sơ MCC.
        </p>
    </div>

    <section class="cs-res" aria-label="Kết quả tìm thẻ">
        <div x-show="loading" x-cloak class="panel empty">Đang tải dữ liệu thẻ…</div>
        <p class="cs-err" x-show="error" x-cloak x-text="error"></p>
        <div x-show="! loading && ! error && ! anySelected()" x-cloak class="panel empty" style="border-style:dashed">
            Chọn ít nhất một quyền lợi để tìm thẻ phù hợp.
        </div>

        <template x-if="! loading && data && anySelected()">
            <div class="cs-res">
                <p class="muted" style="margin:0;font-size:13px"
                   x-text="results().matched.length + ' thẻ đáp ứng · ' + results().missing.length + ' thẻ chưa đủ dữ liệu để xét'"></p>
                <p class="cs-err" x-show="selected.cashback && categoryIds.length === 0" x-cloak>Chọn ít nhất một danh mục chi tiêu.</p>

                <div class="panel cs-list" x-show="results().matched.length" data-testid="benefit-results">
                    <template x-for="(card, index) in results().matched" :key="card.template_id">
                        <details class="cs-li">
                            <summary>
                                <span style="flex:1;min-width:0">
                                    <span class="t">
                                        <span x-text="card.name"></span>
                                        <span class="pill pill-good" style="margin-left:4px" x-show="index === 0 && sortKey()">phù hợp nhất</span>
                                        <span class="pill pill-blue" style="margin-left:4px" x-show="card.owned">thẻ của bạn</span>
                                    </span>
                                    <span class="d" x-show="card.bank_name" x-text="card.bank_name"></span>
                                    <span class="d warn" x-show="card.specs && card.specs.availability_note" x-text="'⚠️ ' + (card.specs?.availability_note ?? '')" data-testid="benefit-availability"></span>
                                    <template x-for="(line, i) in factLines(card)" :key="i">
                                        <span class="d" :class="line[0]" x-text="line[1]"></span>
                                    </template>
                                    @include('credit-card.partials.open-card-link', ['tid' => 'card.template_id', 'show' => '! card.owned'])
                                </span>
                                <span class="e" x-show="headline(card)">
                                    <span x-text="headline(card)"></span>
                                    <small x-text="headlineLabel()"></small>
                                </span>
                            </summary>
                            {{-- Chi tiết thẻ: chi phí, khuyến mãi, thông tin thẻ, hồ sơ MCC (ghi chú + tài liệu). --}}
                            <div class="cs-li-body" style="display:grid;gap:12px;font-size:13px" data-testid="benefit-card-detail">
                                <template x-for="group in detailGroups(card)" :key="group.title">
                                    <div>
                                        <p class="muted" style="margin:0 0 4px;font-size:12px;font-weight:600" x-text="group.title"></p>
                                        <div style="display:grid;grid-template-columns:minmax(96px,max-content) 1fr;gap:3px 12px">
                                            <template x-for="(item, i) in group.items" :key="i">
                                                <div style="display:contents">
                                                    <span class="muted" x-text="item[0]"></span>
                                                    <span :style="item[2] ? 'color:var(--warn)' : ''" x-text="item[1]"></span>
                                                </div>
                                            </template>
                                        </div>
                                    </div>
                                </template>

                                <div x-show="card.profile && (card.profile.notes.length || card.profile.documents.length)">
                                    <p class="muted" style="margin:0 0 4px;font-size:12px;font-weight:600">Hồ sơ MCC</p>
                                    <template x-for="(doc, i) in (card.profile?.documents ?? [])" :key="i">
                                        <a :href="doc.url" style="display:flex;align-items:center;gap:6px;min-height:32px;color:var(--info)">
                                            <span aria-hidden="true">📄</span>
                                            <span style="text-decoration:underline;overflow-wrap:anywhere" x-text="doc.name"></span>
                                            <span class="muted" style="font-size:12px;white-space:nowrap" x-text="doc.size"></span>
                                        </a>
                                    </template>
                                    <details x-show="(card.profile?.notes ?? []).length">
                                        <summary class="muted" style="cursor:pointer;min-height:32px;display:flex;align-items:center">Ghi chú hồ sơ (danh mục, MCC loại trừ…)</summary>
                                        <template x-for="(note, i) in (card.profile?.notes ?? [])" :key="i">
                                            <p style="margin:6px 0 0;white-space:pre-line" x-text="note"></p>
                                        </template>
                                    </details>
                                </div>

                                <p class="muted" style="margin:0;font-size:12px" x-show="card.specs && (card.specs.info_source_url || card.specs.info_checked_at)">
                                    <span>Nguồn: </span>
                                    <a x-show="card.specs?.info_source_url" :href="card.specs?.info_source_url" target="_blank" rel="noopener noreferrer"
                                       style="color:var(--info);text-decoration:underline">trang ngân hàng</a>
                                    <span x-show="card.specs?.info_checked_at" x-text="' · tra ngày ' + dateVi(card.specs?.info_checked_at)"></span>
                                </p>
                            </div>
                        </details>
                    </template>
                </div>

                @include('credit-card.partials.open-card-sale-bar', ['names' => 'results().matched.filter((c) => ! c.owned).map((c) => c.name)'])

                <details class="panel cs-more" style="padding:14px 16px" x-show="results().missing.length">
                    <summary x-text="'Chưa đủ dữ liệu để xét (' + results().missing.length + ' thẻ)'"></summary>
                    <ul style="margin:8px 0 0;padding-left:18px;font-size:13px">
                        <template x-for="card in results().missing" :key="card.template_id">
                            <li><span x-text="card.name"></span> — <span class="muted" x-text="'thiếu: ' + card.missing.join(', ')"></span>
                                <span x-show="card.specs && card.specs.availability_note" style="color:var(--warn)" x-text="' · ⚠️ ' + (card.specs?.availability_note ?? '')"></span></li>
                        </template>
                    </ul>
                </details>

                <div class="panel empty" x-show="results().matched.length === 0" x-cloak>
                    Không có thẻ nào đáp ứng đủ các quyền lợi đã chọn. Thử bỏ bớt quyền lợi hoặc nới điều kiện.
                </div>
            </div>
        </template>
    </section>
</div>

@once
    <script>
        /**
         * Tab "Tìm thẻ theo quyền lợi". Mỗi quyền lợi cho từng thẻ trả về một trạng thái:
         * 'match' | 'fail' | 'missing' (chưa có dữ liệu). Thẻ có 'fail' bị loại; có
         * 'missing' (không 'fail') vào nhóm chưa đủ dữ liệu.
         */
        function benefitSearch(config) {
            const pct = (v) => ccNumber(v) + '%';

            return {
                endpoint: config.endpoint,
                loading: false,
                loaded: false,
                error: '',
                data: null,
                selected: { fx: false, lounge: false, annual_fee: false, welcome: false, online: false, transfer: false, cashback: false },
                limits: { fx: '', lounge: '', annual_fee: '' },
                categoryIds: [],
                catQuery: '',
                sort: '',
                defs: [
                    { key: 'fx', icon: '💱', label: 'Phí ngoại tệ thấp', missing: 'phí ngoại tệ' },
                    { key: 'lounge', icon: '🛋️', label: 'Lượt phòng chờ', missing: 'lượt phòng chờ' },
                    { key: 'annual_fee', icon: '💳', label: 'Phí thường niên thấp', missing: 'phí thường niên' },
                    { key: 'welcome', icon: '🎁', label: 'Khuyến mãi mở thẻ', missing: 'khuyến mãi mở thẻ' },
                    { key: 'online', icon: '📱', label: 'Mở thẻ online', missing: 'mở online' },
                    { key: 'transfer', icon: '🔁', label: 'Mở thẻ sang ngang', missing: 'mở sang ngang' },
                    { key: 'cashback', icon: '🛒', label: 'Hoàn tiền theo danh mục', missing: 'hoàn tiền' },
                ],

                async load() {
                    if (this.loaded || this.loading) return;
                    this.loading = true;
                    this.error = '';

                    try {
                        const response = await fetch(this.endpoint, { headers: { 'Accept': 'application/json' } });
                        if (! response.ok) throw new Error('HTTP ' + response.status);
                        this.data = (await response.json()).data;
                        this.loaded = true;
                    } catch (e) {
                        this.error = 'Không tải được dữ liệu thẻ. Vui lòng thử lại.';
                    } finally {
                        this.loading = false;
                    }
                },

                toggle(key) {
                    this.selected[key] = ! this.selected[key];
                    if (! this.sortOptions().some((o) => o.key === this.sort)) {
                        this.sort = this.sortOptions()[0]?.key ?? '';
                    }
                },

                toggleCategory(id) {
                    this.categoryIds = this.categoryIds.includes(id)
                        ? this.categoryIds.filter((x) => x !== id)
                        : [...this.categoryIds, id];
                },

                anySelected() {
                    return Object.values(this.selected).some(Boolean);
                },

                visibleCategories() {
                    const q = this.catQuery.trim().toLowerCase();
                    const all = this.data?.categories ?? [];
                    return q === '' ? all : all.filter((c) => c.name.toLowerCase().includes(q) || this.categoryIds.includes(c.id));
                },

                categoryName(id) {
                    return (this.data?.categories ?? []).find((c) => c.id === id)?.name ?? ('#' + id);
                },

                /** Mức hoàn của thẻ cho danh mục: ưu đãi riêng, không có thì mức "các danh mục còn lại". */
                cashbackOf(card, categoryId) {
                    const own = card.cashback?.[categoryId];
                    if (own) return { ...own, general: false };
                    return card.other_cashback ? { ...card.other_cashback, general: true } : null;
                },

                averageCashback(card) {
                    if (this.categoryIds.length === 0) return null;
                    const rates = this.categoryIds.map((id) => this.cashbackOf(card, id)?.percent ?? 0);
                    return rates.reduce((a, b) => a + b, 0) / rates.length;
                },

                status(card, key) {
                    const s = card.specs ?? {};
                    const num = (v) => v === null || v === undefined || v === '' ? null : Number(v);

                    switch (key) {
                        case 'fx': {
                            if (s.foreign_fee_percent === null || s.foreign_fee_percent === undefined) return 'missing';
                            const max = num(this.limits.fx);
                            return max === null || s.foreign_fee_percent <= max ? 'match' : 'fail';
                        }
                        case 'lounge': {
                            if (s.lounge_visits_per_year === null || s.lounge_visits_per_year === undefined) return 'missing';
                            const min = num(this.limits.lounge) ?? 1;
                            return s.lounge_visits_per_year >= min ? 'match' : 'fail';
                        }
                        case 'annual_fee': {
                            if (s.annual_fee === null || s.annual_fee === undefined) return 'missing';
                            const max = num(this.limits.annual_fee);
                            return max === null || s.annual_fee <= max ? 'match' : 'fail';
                        }
                        case 'welcome':
                            return s.welcome_offer_active ? 'match' : 'fail';
                        case 'online':
                            return s.online_application === null || s.online_application === undefined ? 'missing' : (s.online_application ? 'match' : 'fail');
                        case 'transfer':
                            return s.card_to_card_issuance === null || s.card_to_card_issuance === undefined ? 'missing' : (s.card_to_card_issuance ? 'match' : 'fail');
                        case 'cashback':
                            if (this.categoryIds.length === 0) return 'fail';
                            return this.categoryIds.every((id) => (this.cashbackOf(card, id)?.percent ?? 0) > 0) ? 'match' : 'fail';
                    }

                    return 'match';
                },

                sortOptions() {
                    const opts = [];
                    if (this.selected.fx) opts.push({ key: 'fx', label: 'Phí ngoại tệ thấp nhất' });
                    if (this.selected.lounge) opts.push({ key: 'lounge', label: 'Nhiều lượt phòng chờ nhất' });
                    if (this.selected.annual_fee) opts.push({ key: 'annual_fee', label: 'Phí thường niên thấp nhất' });
                    if (this.selected.cashback) opts.push({ key: 'cashback', label: 'Hoàn tiền cao nhất (trung bình danh mục đã chọn)' });
                    return opts;
                },

                sortKey() {
                    return this.sortOptions().some((o) => o.key === this.sort) ? this.sort : (this.sortOptions()[0]?.key ?? '');
                },

                sortValue(card, key) {
                    const s = card.specs ?? {};
                    switch (key) {
                        case 'fx': return s.foreign_fee_percent;
                        case 'lounge': return -s.lounge_visits_per_year;
                        case 'annual_fee': return s.annual_fee;
                        case 'cashback': return -(this.averageCashback(card) ?? 0);
                    }
                    return 0;
                },

                results() {
                    const keys = Object.keys(this.selected).filter((k) => this.selected[k]);
                    const matched = [];
                    const missing = [];

                    for (const card of this.data?.cards ?? []) {
                        const statuses = keys.map((k) => [k, this.status(card, k)]);
                        if (statuses.some(([, st]) => st === 'fail')) continue;

                        const lacking = statuses.filter(([, st]) => st === 'missing').map(([k]) => this.defs.find((d) => d.key === k).missing);
                        (lacking.length ? missing : matched).push(lacking.length ? { ...card, missing: lacking } : card);
                    }

                    const key = this.sortKey();
                    matched.sort((a, b) => {
                        if (key) {
                            const diff = this.sortValue(a, key) - this.sortValue(b, key);
                            if (diff !== 0) return diff;
                        }
                        return (b.owned ? 1 : 0) - (a.owned ? 1 : 0) || a.name.localeCompare(b.name, 'vi');
                    });

                    return { matched, missing };
                },

                headline(card) {
                    const s = card.specs ?? {};
                    switch (this.sortKey()) {
                        case 'fx': return pct(s.foreign_fee_percent);
                        case 'lounge': return s.lounge_visits_per_year + ' lượt';
                        case 'annual_fee': return s.annual_fee === 0 ? 'Miễn phí' : ccMoneyVnd(s.annual_fee);
                        case 'cashback': return pct(Math.round(this.averageCashback(card) * 100) / 100);
                    }
                    return '';
                },

                headlineLabel() {
                    return { fx: 'phí ngoại tệ', lounge: 'phòng chờ/năm', annual_fee: 'phí/năm', cashback: 'hoàn TB' }[this.sortKey()] ?? '';
                },

                feeText(s) {
                    if (s.annual_fee === null || s.annual_fee === undefined) return 'Phí thường niên: chưa có dữ liệu';
                    let text = 'Phí thường niên ' + ccMoneyVnd(s.annual_fee) + '/năm';
                    if (s.annual_fee_cycle_months !== 12) {
                        text += ' (thu ' + ccMoneyVnd(s.annual_fee_per_cycle) + ' mỗi ' + (s.annual_fee_cycle_months === 1 ? 'tháng' : s.annual_fee_cycle_months + ' tháng') + ')';
                    }
                    if (s.waiver_spend) text += ' · miễn khi chi ' + ccMoneyVnd(s.waiver_spend) + '/năm';
                    if (s.annual_fee_source === 'rcgv') text += ' · nguồn RCGV';
                    return text;
                },

                /** Dòng thông tin theo các quyền lợi đang chọn: [class, text]. */
                factLines(card) {
                    const s = card.specs ?? {};
                    const lines = [];

                    if (this.selected.fx) lines.push(['info', '💱 Phí ngoại tệ ' + pct(s.foreign_fee_percent)]);
                    if (this.selected.lounge) lines.push(['info', '🛋️ ' + s.lounge_visits_per_year + ' lượt phòng chờ miễn phí/năm']);
                    if (this.selected.annual_fee) lines.push(['', '💳 ' + this.feeText(s)]);
                    if (this.selected.welcome) {
                        lines.push(['info', '🎁 ' + s.welcome_offer + (s.welcome_offer_until ? ' (đến ' + s.welcome_offer_until.split('-').reverse().join('/') + ')' : '')]);
                    }
                    if (this.selected.online) lines.push(['', '📱 Mở thẻ online được']);
                    if (this.selected.transfer) lines.push(['', '🔁 Mở thẻ sang ngang được']);
                    if (this.selected.cashback) {
                        for (const id of this.categoryIds) {
                            const cb = this.cashbackOf(card, id);
                            if (! cb) continue;
                            let text = '🛒 ' + this.categoryName(id) + ': ' + pct(cb.percent) + (cb.general ? ' (mức chung các danh mục còn lại)' : '');
                            if (cb.tier_min_spend > 0) text += ' · bậc "' + cb.tier_name + '" chi từ ' + ccMoneyVnd(cb.tier_min_spend) + '/kỳ';
                            if (cb.category_cap) text += ' · trần ' + ccMoneyVnd(cb.category_cap) + '/kỳ';
                            lines.push([cb.general ? 'warn' : '', text]);
                        }
                    }

                    return lines;
                },

                dateVi(iso) {
                    return iso ? String(iso).slice(0, 10).split('-').reverse().join('/') : '';
                },

                /**
                 * Chi tiết thẻ khi mở rộng dòng: nhóm → [nhãn, giá trị, cảnh báo?].
                 * NULL hiển thị "chưa rõ" — không bao giờ hiểu là 0/không có.
                 */
                detailGroups(card) {
                    const s = card.specs ?? {};
                    const none = (v) => v === null || v === undefined;
                    const yes = (v) => none(v) ? 'chưa rõ' : (v ? 'có' : 'không');
                    const money = (v) => Number(v) === 0 ? 'Miễn phí' : ccMoneyVnd(v);

                    let fee = 'chưa rõ';
                    if (! none(s.annual_fee)) {
                        fee = money(s.annual_fee) + (Number(s.annual_fee) === 0 ? '' : '/năm');
                        if (s.annual_fee_cycle_months !== 12 && Number(s.annual_fee) > 0) {
                            fee += ' (thu ' + ccMoneyVnd(s.annual_fee_per_cycle) + ' mỗi ' + (s.annual_fee_cycle_months === 1 ? 'tháng' : s.annual_fee_cycle_months + ' tháng') + ')';
                        }
                        if (s.annual_fee_source === 'rcgv') fee += ' · số tham khảo RCGV';
                    }

                    const costs = [['Phí thường niên', fee]];
                    if (s.waiver_spend) costs.push(['Miễn phí khi', 'chi tiêu từ ' + ccMoneyVnd(s.waiver_spend) + '/năm']);
                    if (! none(s.supplementary_fee)) costs.push(['Thẻ phụ', money(s.supplementary_fee) + (Number(s.supplementary_fee) === 0 ? '' : '/năm')]);
                    costs.push(['Phí ngoại tệ', none(s.foreign_fee_percent) ? 'chưa rõ' : pct(s.foreign_fee_percent)]);

                    let offer = 'Chưa có thông tin';
                    let expired = false;
                    if (s.welcome_offer) {
                        offer = s.welcome_offer + (s.welcome_offer_until ? ' (đến ' + this.dateVi(s.welcome_offer_until) + ')' : '');
                        if (! s.welcome_offer_active) { offer += ' — đã hết hạn'; expired = true; }
                    }

                    const info = [];
                    if (s.availability_note) info.push(['Phát hành', s.availability_note, true]);
                    info.push(
                        ['Phòng chờ', none(s.lounge_visits_per_year) ? 'chưa rõ' : s.lounge_visits_per_year + ' lượt miễn phí/năm'],
                        ['Mở online', yes(s.online_application)],
                        ['Sang ngang', yes(s.card_to_card_issuance)],
                    );
                    if (s.note) info.push(['Ghi chú', s.note]);

                    return [
                        { title: 'Chi phí', items: costs },
                        { title: 'Khuyến mãi mở thẻ', items: [['Ưu đãi', offer, expired]] },
                        { title: 'Thông tin thẻ', items: info },
                    ];
                },
            };
        }
    </script>
@endonce
