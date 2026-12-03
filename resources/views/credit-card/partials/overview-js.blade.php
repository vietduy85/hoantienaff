    @once
        @include('credit-card.partials.money-js')
        @include('credit-card.partials.search-js')

        <script>
            /**
             * Trạng thái form trống cho ô nhập giao dịch.
             *
             * PHẢI là hàm đứng riêng: `x-data="creditCardOverview({...})"` gọi nó
             * như hàm trần, lúc đó `this` chưa phải component nên không thể dùng
             * `this.blankForm()`.
             *
             * `transaction_date` mặc định HÔM NAY (server đưa xuống qua
             * `state.today`) — trong kỳ sao kê hiện tại theo `statement_day`.
             */
            function ccBlankTransactionForm(today) {
                return {
                    transaction_date: today ?? '',
                    amount: '',
                    user_card_id: '',
                    category_id: '',
                    note: '',
                    mcc: '',
                };
            }

            /**
             * Tham số "mở form nhập ngay" trên URL Tổng quan, rồi XOÁ chúng khỏi thanh địa chỉ
             * (replaceState — không tải lại trang):
             *   `nhap=1` mở form · `the=<id>` chọn sẵn thẻ · `ve=<đường dẫn>` trang quay về khi
             *   form đóng. `ve` chỉ nhận đường dẫn nội bộ module (/thetindung/...), không nhận
             *   URL ngoài hay `//host` (chống open redirect).
             * Để ngoài `creditCardOverview` để component không tự đụng tới `location` lúc tải.
             */
            function ccOpenFormParams() {
                const u = new URL(window.location.href);
                if (!u.searchParams.has('nhap')) return null;

                const cardId = u.searchParams.get('the');
                const back = u.searchParams.get('ve') || '';
                ['nhap', 'the', 've'].forEach((key) => u.searchParams.delete(key));
                history.replaceState(null, '', u.pathname + u.search);

                return {
                    cardId: cardId ? Number(cardId) : null,
                    back: /^\/thetindung\/[^\/\\]/.test(back) ? back : '',
                };
            }

            /** Quay về trang đã mở form (chỉ gọi khi người dùng lưu xong hoặc đóng form). */
            function ccReturnTo(url) {
                window.location.assign(url);
            }

            /**
             * Khoá lưu lựa chọn hiển thị của Tổng quan.
             *
             * Chỉ là TÙY CHỌN HIỂN THỊ: bỏ tick chỉ ẩn phần tương ứng trên mọi thẻ,
             * không đổi dữ liệu, không gọi API, không reload trang. Vì vậy để trong
             * `localStorage` là đủ — không cần cột DB, migration hay endpoint.
             */
            var ccDisplayStorageKey = 'cc-display-v3';

            /**
             * Nhập bằng giọng nói / ảnh — các hàm thuần (không đụng state Alpine).
             *
             * Ghi âm của trình duyệt ra webm/mp4 tuỳ máy, còn Gemini chắc chắn đọc
             * được WAV ⇒ đổi mọi bản ghi sang WAV 16kHz mono (≈ 32KB/giây, 90 giây
             * ≈ 2,9MB). Ảnh thu nhỏ cạnh dài ≤ 2000px + JPEG để tải nhanh trên 4G.
             */
            // Đủ để đọc nhiều giao dịch ở nhiều thẻ trong một lần (WAV 16kHz ≈ 2,9MB < giới hạn 4MB).
            var ccAiMaxRecordSeconds = 90;
            var ccAiMaxImages = {{ \App\Http\Requests\CreditCard\ExtractTransactionsRequest::MAX_IMAGES }};

            // Im lặng liên tục chừng này giây thì tự kết thúc và gửi (nếu chưa ai nói
            // câu nào thì HỦY, không gửi tệp im lặng lên AI vì vẫn tốn tiền).
            var ccAiSilenceSeconds = 5;
            var ccAiVoiceLevel = 0.015; // RMS tối thiểu coi là "đang nói"

            // Đối tượng gốc của trình duyệt (MediaRecorder/stream) phải đứng NGOÀI state
            // Alpine: bị bọc Proxy thì gọi phương thức sẽ lỗi "Illegal invocation".
            var ccAiRecorder = null;
            var ccAiStream = null;
            var ccAiTimer = null;
            var ccAiCancelled = false;
            var ccAiCtx = null;
            var ccAiWatch = null;

            async function ccBlobToWav(blob) {
                const Ctx = window.AudioContext || window.webkitAudioContext;
                const ctx = new Ctx();

                try {
                    const raw = await blob.arrayBuffer();
                    // Dạng callback cho Safari cũ chưa trả Promise.
                    const decoded = await new Promise((resolve, reject) => ctx.decodeAudioData(raw, resolve, reject));
                    const rate = 16000;
                    const offline = new OfflineAudioContext(1, Math.max(1, Math.ceil(decoded.duration * rate)), rate);
                    const source = offline.createBufferSource();

                    source.buffer = decoded;
                    source.connect(offline.destination);
                    source.start();

                    const samples = (await offline.startRendering()).getChannelData(0);
                    const view = new DataView(new ArrayBuffer(44 + samples.length * 2));
                    const text = (offset, value) => [...value].forEach((ch, i) => view.setUint8(offset + i, ch.charCodeAt(0)));

                    text(0, 'RIFF');
                    view.setUint32(4, 36 + samples.length * 2, true);
                    text(8, 'WAVEfmt ');
                    view.setUint32(16, 16, true);
                    view.setUint16(20, 1, true);
                    view.setUint16(22, 1, true);
                    view.setUint32(24, rate, true);
                    view.setUint32(28, rate * 2, true);
                    view.setUint16(32, 2, true);
                    view.setUint16(34, 16, true);
                    text(36, 'data');
                    view.setUint32(40, samples.length * 2, true);

                    samples.forEach((s, i) => {
                        const v = Math.max(-1, Math.min(1, s));
                        view.setInt16(44 + i * 2, v < 0 ? v * 0x8000 : v * 0x7fff, true);
                    });

                    return new Blob([view], { type: 'audio/wav' });
                } finally {
                    ctx.close?.();
                }
            }

            async function ccShrinkImage(file, maxEdge = 2000) {
                const bitmap = await (window.createImageBitmap
                    ? createImageBitmap(file)
                    : new Promise((resolve, reject) => {
                        const img = new Image();
                        img.onload = () => resolve(img);
                        img.onerror = reject;
                        img.src = URL.createObjectURL(file);
                    }));
                const w = bitmap.width || bitmap.naturalWidth;
                const h = bitmap.height || bitmap.naturalHeight;
                const scale = Math.min(1, maxEdge / Math.max(w, h));
                const canvas = document.createElement('canvas');

                canvas.width = Math.max(1, Math.round(w * scale));
                canvas.height = Math.max(1, Math.round(h * scale));
                canvas.getContext('2d').drawImage(bitmap, 0, 0, canvas.width, canvas.height);

                return new Promise((resolve, reject) => canvas.toBlob(
                    (blob) => (blob ? resolve(blob) : reject(new Error('encode'))),
                    'image/jpeg',
                    0.85,
                ));
            }

            /** Số thẻ hiện trước khi bấm "Xem thêm". */
            var ccCardPageSize = 9;

            /**
             * 7 tùy chọn độc lập của thiết kế v3; MẶC ĐỊNH bật hết.
             *
             * Danh sách khoá đóng ở đây để khi đọc từ `localStorage` không tin
             * bừa thuộc tính lạ trong JSON — nếu không, một giá trị rác sẽ tạo ra
             * tên thuộc tính mà markup không dùng đến.
             *
             * Thêm khoá mới chỉ cần thêm ở đây và thêm một checkbox + một khối
             * `x-show="showSection(...)"`: markup cũ đã lưu không có khoá mới thì
             * `ccReadStoredDisplay()` bỏ qua nó, và khoá mới giữ nguyên mặc định
             * bật — không phá vỡ lựa chọn của người dùng đang dùng trang.
             */
            function ccDefaultDisplay() {
                // `notice` (nút "Lưu ý" cam trên thẻ) mặc định TẮT — người dùng bật khi cần.
                return { spent: true, cb: true, quota: true, policy: true, stmt: true, time: true, tip: true, notice: false };
            }

            /**
             * Đọc lựa chọn đã lưu, chỉ nhận đúng 7 khoá boolean ở trên.
             *
             * Trả `null` khi chưa lưu, JSON hỏng, hoặc không còn khoá nào hợp lệ —
             * khi đó dùng mặc định bật hết. Mọi lỗi bị nuốt: `localStorage` có thể
             * bị chặn (chế độ riêng tư, quota đầy) và đó không phải lý do để hỏng
             * cả trang.
             */
            function ccReadStoredDisplay() {
                try {
                    const raw = window.localStorage.getItem(ccDisplayStorageKey);

                    if (!raw) return null;

                    const parsed = JSON.parse(raw);

                    if (!parsed || typeof parsed !== 'object') return null;

                    const defaults = ccDefaultDisplay();
                    const restored = {};

                    for (const key of Object.keys(defaults)) {
                        if (typeof parsed[key] === 'boolean') {
                            restored[key] = parsed[key];
                        }
                    }

                    return Object.keys(restored).length > 0 ? restored : null;
                } catch (e) {
                    return null;
                }
            }

            /**
             * Tổng quan + nhập giao dịch.
             *
             * Controller KHÔNG orchestration gì ở đây: mọi quyết định nghiệp vụ
             * (chọn thẻ, gắn kỳ sao kê, tìm policy → tier → rule, tính cashback,
             * quota) nằm ở server. Form chỉ gửi field và đọc lại số liệu đã được
             * engine tính sẵn — ở đây KHÔNG có công thức cashback nào.
             */
            function creditCardOverview(state) {
                return {
                    summary: { ...(state.summary ?? {}) },
                    cards: state.cards ?? [],
                    card_metrics: state.card_metrics ?? {},
                    categories: state.categories ?? [],
                    today: state.today ?? '',
                    store_url: state.store_url ?? '',
                    summary_url: state.summary_url ?? '',

                    display: ccDefaultDisplay(),

                    // Dữ liệu trình bày của trang (bản thật của `DATA` trong thiết kế),
                    // dựng bởi `CreditCardOverviewPageService`. Server render sẵn từ
                    // đúng mảng này; sau khi lưu giao dịch / đánh dấu đã trả thì gọi
                    // lại `overview_url` và thay cả khối.
                    ov: state.overview ?? { summary: {}, due: { count: 0, items: [] }, tab_counts: {}, cards: [] },
                    overview_url: state.overview_url ?? '',

                    // Ô tìm kiếm thẻ ở Tổng quan. Lọc CLIENT-SIDE trên danh sách
                    // server đã sắp: rỗng ⇒ hiện tất cả, gõ ⇒ khớp tên HOẶC ngân
                    // hàng (bỏ dấu, không phân biệt hoa/thường). Không đổi thứ tự,
                    // không đổi số tổng hợp, không gọi mạng.
                    cardQuery: '',

                    // Tab lọc + "Xem thêm": chỉ ẩn/hiện thẻ đã render, không gọi mạng.
                    cardTab: 'all',
                    cardLimit: ccCardPageSize,
                    // Mobile: hàng "Hiển thị" THU GỌN sẵn, bấm nút mới xổ ra; ô tìm kiếm
                    // luôn hiện. PC luôn hiện cả hai (CSS).
                    displayOpen: false,

                    // "Đánh dấu đã trả" ở khối Sắp đến hạn thanh toán.
                    dueBusy: null,
                    dueError: '',

                    /**
                     * Khôi phục lựa chọn hiển thị đã lưu. `init()` là hook đặc biệt của
                     * Alpine, chạy một lần khi component khởi tạo.
                     */
                    init() {
                        const stored = ccReadStoredDisplay();

                        if (stored) {
                            this.display = { ...this.display, ...stored };
                        }
                    },

                    /** Section có đang được hiển thị không (mặc định: có). */
                    showSection(key) {
                        return this.display?.[key] !== false;
                    },

                    /** Ghi lựa chọn hiển thị để sống sót qua việc chuyển trang. */
                    persistDisplay() {
                        try {
                            window.localStorage.setItem(ccDisplayStorageKey, JSON.stringify(this.display));
                        } catch (e) {
                            // Không lưu được thì chỉ mất lựa chọn sau khi tải lại
                            // trang, vẫn tốt hơn là báo lỗi.
                        }
                    },

                    /**
                     * Dòng thẻ có khớp từ khoá tìm kiếm không.
                     *
                     * Đọc chuỗi tìm kiếm đã CHUẨN HOÁ sẵn ở `data-card-search`
                     * (server in tên + ngân hàng), nên chỉ một phép `includes` —
                     * không tự nối lại tên thẻ trong JS để khỏi lệch với HTML.
                     * Từ khoá rỗng ⇒ luôn khớp (hiện tất cả như trước).
                     */
                    cardMatches(el) {
                        const index = this.filteredCardIds.indexOf(Number(el?.dataset?.cardId));

                        // "Xem thêm": chỉ hiện `cardLimit` thẻ đầu tiên đang khớp.
                        return index !== -1 && index < this.cardLimit;
                    },

                    /**
                     * Vị trí hiển thị của thẻ (CSS `order` trong lưới): tab "Cần chi thêm" và
                     * "Cần thanh toán" có thứ tự riêng do server tính (`tab_rank`); các tab khác
                     * giữ thứ tự sắp xếp của người dùng.
                     */
                    cardOrder(id) {
                        const index = this.filteredCardIds.indexOf(Number(id));

                        return index === -1 ? 0 : index;
                    },

                    /** Bộ lọc chung cho từ khoá + tab, đọc cờ server đã tính trên `ov.cards`. */
                    passesCardFilters(card) {
                        if (this.cardTab !== 'all' && ! card?.tabs?.[this.cardTab]) return false;

                        const keyword = ccNormalizeSearch(this.cardQuery);

                        return keyword === '' || ccNormalizeSearch(card?.search).includes(keyword);
                    },

                    /** Id các thẻ khớp bộ lọc, theo thứ tự hiển thị của tab đang chọn. */
                    get filteredCardIds() {
                        const rankOf = (card) => card?.tab_rank?.[this.cardTab];
                        const cards = (this.ov.cards ?? []).filter((card) => this.passesCardFilters(card));

                        // Sắp ỔN ĐỊNH: bằng hạng thì giữ thứ tự server (thứ tự người dùng chọn).
                        if (cards.some((card) => rankOf(card) !== undefined && rankOf(card) !== null)) {
                            cards.sort((a, b) => (rankOf(a) ?? 0) - (rankOf(b) ?? 0));
                        }

                        return cards.map((card) => card.id);
                    },

                    /** Số thẻ khớp nhưng đang bị ẩn sau "Xem thêm". */
                    get hiddenCardCount() {
                        return Math.max(0, this.filteredCardIds.length - this.cardLimit);
                    },

                    setCardTab(tab) {
                        this.cardTab = tab;
                        this.cardLimit = ccCardPageSize;
                    },

                    /** Số ô "Hiển thị" đang bật (nút "Hiển thị · n/6" trên mobile). */
                    shownCount() {
                        return this.displayKeys().filter((key) => this.showSection(key)).length;
                    },

                    /** Các khoá đang có ô tick trên trang (ô điều kiện đặc biệt có thể vắng). */
                    displayKeys() {
                        const el = document.getElementById('display-opts');

                        return (el?.dataset?.optionKeys ?? '').split(',').filter(Boolean);
                    },

                    showAllSections() {
                        // "Hiện tất cả" bật CẢ ô mặc định tắt (Lưu ý chính sách).
                        this.display = Object.fromEntries(Object.keys(ccDefaultDisplay()).map((key) => [key, true]));
                        this.persistDisplay();
                    },

                    /** Nút ✕ trên khối "Nên làm": tắt lựa chọn "Gợi ý hành động" (như thiết kế v3). */
                    hideTips() {
                        this.display = { ...this.display, tip: false };
                        this.persistDisplay();
                    },

                    /** % đã chi so với mục tiêu cá nhân (làm tròn như thiết kế); 0 khi chưa đặt. */
                    cardPct(id) {
                        const target = Number(this.cardValue(id, 'target'));
                        const spent = Number(this.cardValue(id, 'spend.spent'));

                        return target > 0 ? Math.round(spent / target * 100) : 0;
                    },

                    /** "Thiếu 5,75tr" / "✓ Đã đạt" — cùng định dạng gọn với Fmt::compact. */
                    cardGoalLabel(id) {
                        const short = Number(this.cardValue(id, 'target')) - Number(this.cardValue(id, 'spend.spent'));
                        if (! (short > 0)) return '✓ Đã đạt';
                        const fmt = (n, d) => n.toLocaleString('vi-VN', { minimumFractionDigits: 0, maximumFractionDigits: d });
                        if (short < 1000) return 'Thiếu ' + fmt(Math.round(short), 0) + 'đ';
                        if (short < 1e6) return 'Thiếu ' + fmt(Math.round(short / 1000), 0) + 'K';
                        return 'Thiếu ' + fmt(Math.floor(short / 1e4 + 0.5) / 100, 2) + 'tr';
                    },

                    /** Bản JS của `CreditCardMoneyFormatter::compact()`: "850đ", "54K", "1,25tr". */
                    compactMoney(value) {
                        const amount = Number(value ?? 0);
                        const abs = Math.abs(amount);
                        const fmt = (n, d) => n.toLocaleString('vi-VN', { minimumFractionDigits: 0, maximumFractionDigits: d });

                        if (abs >= 1e6) return fmt(Math.round(amount / 1e4) / 100, 2) + 'tr';
                        if (abs >= 1000) return fmt(Math.round(amount / 1000), 0) + 'K';

                        return fmt(Math.round(amount), 0) + 'đ';
                    },

                    /** Dòng phụ của một quota: "54K / 300K · cần chi 1,2tr" (giống bản server). */
                    quotaSub(id, i) {
                        const q = this.cardValue(id, `quotas.${i}`);
                        if (! q) return '';

                        let text = this.compactMoney(q.used) + (q.has_max ? ' / ' + this.compactMoney(q.max) : '');
                        if (q.is_exhausted) text += ' · đã nhận đủ';

                        return text;
                    },

                    /** "cần chi 1,2tr" khi còn quota và ước tính đạt được; '' khi không. */
                    quotaNeed(id, i) {
                        const q = this.cardValue(id, `quotas.${i}`);

                        return q && ! q.is_exhausted && q.room !== null && q.room !== undefined
                            ? 'cần chi ' + this.compactMoney(q.room) : '';
                    },

                    /** Nhãn cột phải: "Hết quota" · "Còn 120K" · "Không trần" (không có trần riêng). */
                    quotaLeft(id, i) {
                        const q = this.cardValue(id, `quotas.${i}`);

                        if (! q) return '';
                        if (q.is_exhausted) return 'Hết quota';
                        if (q.remaining === null || q.remaining === undefined) return 'Không trần';

                        return 'Còn ' + this.compactMoney(q.remaining);
                    },

                    quotaFull(id, i) {
                        return !! this.cardValue(id, `quotas.${i}.is_exhausted`);
                    },

                    /** Kiểu của nhãn cột phải theo trạng thái hiện tại — đổi ngay khi số liệu đổi. */
                    quotaBadgeClass(id, i) {
                        const q = this.cardValue(id, `quotas.${i}`) ?? {};
                        const exhausted = !! q.is_exhausted;
                        const uncapped = ! exhausted && (q.remaining === null || q.remaining === undefined);

                        return { pill: exhausted, 'pill-orange': exhausted, r: ! exhausted, none: uncapped };
                    },

                    /** % thanh quota (0–100). */
                    quotaPct(id, i) {
                        return Number(this.cardValue(id, `quotas.${i}.percent`) ?? 0);
                    },

                    /** "x còn · y hết" hoặc "n danh mục" ở đầu khối quota. */
                    quotaSummary(id) {
                        const quotas = this.cardValue(id, 'quotas') ?? [];
                        const full = quotas.filter((q) => q.is_exhausted).length;

                        return full ? (quotas.length - full) + ' còn · ' + full + ' hết' : quotas.length + ' danh mục';
                    },

                    /** % cashback dự kiến so với trần của thẻ (0–100). */
                    cardCapPct(id) {
                        const max = Number(this.cardValue(id, 'cashback.tier_max'));
                        const expected = Number(this.cardValue(id, 'cashback.expected'));

                        return max > 0 ? Math.round(Math.min(1, expected / max) * 100) : 0;
                    },

                    /** Thẻ trong `ov.cards` theo id. */
                    cardById(id) {
                        return (this.ov.cards ?? []).find((card) => card.id === Number(id)) ?? null;
                    },

                    /** Đọc một giá trị theo đường dẫn chấm, ví dụ `spend.spent`, `quotas.0.used`. */
                    cardValue(id, path) {
                        return String(path).split('.').reduce(
                            (value, key) => (value == null ? null : value[key]),
                            this.cardById(id),
                        ) ?? null;
                    },

                    /** Lớp màu của thanh tiến độ: hết kỳ → xám, vượt → tím, dưới Min → cam. */
                    progressClass(id, expired) {
                        if (expired) return 'muted';
                        if (this.cardValue(id, 'spend.is_over_goal')) return 'over';
                        if (this.cardValue(id, 'spend.meets_minimum') === false) return 'below-min';

                        return '';
                    },

                    limitUsedLabel() {
                        const label = this.ov.summary?.limit_used_label;

                        return label == null ? 'Chưa khai hạn mức' : 'Đã dùng ' + label + '% hạn mức';
                    },

                    /** Dòng "Sắp đến hạn" còn mở (chưa đánh dấu đã trả). */
                    isDueOpen(cardId) {
                        return (this.ov.due?.items ?? []).some((item) => item.card_id === Number(cardId));
                    },

                    /**
                     * Đánh dấu kỳ vừa kết thúc của thẻ là ĐÃ TRẢ — endpoint theo KỲ
                     * (tạo dòng sao kê 0/0/0 nếu chưa có), rồi tải lại dữ liệu trang.
                     */
                    async markPaid(item) {
                        if (this.dueBusy !== null) return;

                        this.dueBusy = item.card_id;
                        this.dueError = '';

                        try {
                            const saved = await this.request(item.url, {
                                method: 'PATCH',
                                body: JSON.stringify({ payment_status: 'paid', period_start: item.period_start }),
                            });

                            if (!saved) {
                                this.dueError = this.error || 'Không lưu được trạng thái thanh toán. Vui lòng thử lại.';
                                this.error = '';
                                return;
                            }

                            await this.refreshOverview();
                        } finally {
                            this.dueBusy = null;
                        }
                    },

                    /** Số dòng thẻ đang khớp từ khoá — để hiện empty state. Đếm qua
                     *  `ccCardSearchMatchCount` dùng chung với Quản lý thẻ và Sao kê
                     *  (testid dòng `card-row`), bọc `this` để helper gọi `cardMatches`
                     *  của chính component này. */
                    get cardMatchCount() {
                        return ccCardSearchMatchCount(this, 'card-row');
                    },

                    formOpen: false,
                    // Trang cần quay về sau khi form đóng (xem `openFormFromUrl`).
                    returnUrl: '',
                    busy: false,
                    error: '',
                    notice: '',
                    fieldErrors: {},
                    form: ccBlankTransactionForm(state.today),

                    // Cảnh báo trùng + chống double-submit.
                    duplicateOpen: false,
                    duplicates: [],
                    duplicateToken: '',
                    // Popup đối chiếu MCC (server trả 409 `mcc_confirm`). `mccAck` = user đã đồng ý.
                    mccConfirmOpen: false,
                    mccCheck: null,
                    mccAck: false,
                    // `mccKeep` = user bấm "Giữ danh mục bạn chọn" (lưu theo danh mục đã chọn).
                    mccKeep: false,
                    pendingIntent: 'save_and_close',
                    submissionId: '',

                    // Trạng thái khoá cuộn trang phía sau + vị trí cuộn đã lưu, để
                    // đóng overlay lại trả nguyên trạng vị trí.
                    scrollLocked: false,
                    savedScrollY: 0,

                    // Nhập bằng giọng nói / ảnh. AI chỉ cho ra các dòng NHÁP; mỗi
                    // dòng người dùng xác nhận rồi mới lưu qua `store_url` như nhập tay.
                    aiEnabled: !! state.ai_enabled,
                    aiUrl: state.ai_extract_url ?? '',
                    aiBusy: false,
                    aiRecording: false,
                    aiSeconds: 0,
                    aiError: '',
                    aiWarnings: [],
                    aiRows: [],
                    // Phí AI hôm nay + ngưỡng cảnh báo + đã chọn "tiếp tục" hôm nay chưa.
                    aiDaily: {
                        charge: Number(state.ai_daily?.charge ?? 0),
                        threshold: Number(state.ai_daily?.threshold ?? 0),
                        acked: !! state.ai_daily?.acked,
                    },
                    aiCostAckUrl: state.ai_cost_ack_url ?? '',
                    aiWarnOpen: false,
                    aiWarnAction: '',
                    aiAppliedNote: '',
                    aiDefaultCardId: '',
                    aiReviewOpen: false,
                    aiSaving: false,

                    aiClock() {
                        const m = Math.floor(this.aiSeconds / 60);
                        const s = String(this.aiSeconds % 60).padStart(2, '0');

                        return m + ':' + s;
                    },

                    /** Đã vượt ngưỡng phí AI hôm nay và chưa chọn "tiếp tục" ⇒ phải cảnh báo. */
                    aiNeedsWarning() {
                        return this.aiDaily.threshold > 0
                            && this.aiDaily.charge > this.aiDaily.threshold
                            && ! this.aiDaily.acked;
                    },

                    aiChargeLabel() {
                        return ccMoneyVnd(Math.round(this.aiDaily.charge));
                    },

                    aiChooseVoice() {
                        if (this.aiNeedsWarning()) {
                            this.aiWarnAction = 'voice';
                            this.aiWarnOpen = true;
                            return;
                        }

                        this.aiStartRecording();
                    },

                    /** Gắn vào nhãn "Tải ảnh": chặn mở hộp chọn tệp khi cần cảnh báo. */
                    aiGuardImage(event) {
                        if (this.aiNeedsWarning()) {
                            event.preventDefault();
                            this.aiWarnAction = 'image';
                            this.aiWarnOpen = true;
                        }
                    },

                    aiWarnCancel() {
                        this.aiWarnOpen = false;
                        this.aiWarnAction = '';
                    },

                    /**
                     * "Tiếp tục": đánh dấu đã xác nhận NGAY (không đợi mạng) rồi mở micro /
                     * hộp chọn ảnh trong cùng cú bấm — trình duyệt di động chỉ cho mở khi còn
                     * nằm trong thao tác của người dùng. Việc ghi nhớ trên server chạy nền.
                     */
                    aiWarnContinue() {
                        const action = this.aiWarnAction;

                        this.aiDaily.acked = true;
                        this.aiWarnOpen = false;
                        this.aiWarnAction = '';

                        fetch(this.aiCostAckUrl, {
                            method: 'POST',
                            headers: {
                                'Accept': 'application/json',
                                'X-Requested-With': 'XMLHttpRequest',
                                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                            },
                        }).catch(() => {});

                        if (action === 'image') {
                            document.querySelector('[data-testid="ai-image-input"]')?.click();
                        } else {
                            this.aiStartRecording();
                        }
                    },

                    async aiStartRecording() {
                        window.htTrack?.('cc_ai_voice');
                        this.aiError = '';

                        if (! navigator.mediaDevices?.getUserMedia || ! window.MediaRecorder) {
                            this.aiError = 'Trình duyệt này không hỗ trợ ghi âm. Hãy tải ảnh hoặc nhập tay.';
                            return;
                        }

                        // Tạo AudioContext NGAY trong cú bấm (Safari iOS chỉ cho phép lúc này)
                        // để đo âm lượng phát hiện im lặng.
                        try {
                            const Ctx = window.AudioContext || window.webkitAudioContext;
                            ccAiCtx = Ctx ? new Ctx() : null;
                        } catch (e) {
                            ccAiCtx = null;
                        }

                        try {
                            ccAiStream = await navigator.mediaDevices.getUserMedia({ audio: true });
                        } catch (e) {
                            ccAiCtx?.close?.();
                            ccAiCtx = null;
                            this.aiError = 'Không mở được micro. Hãy cho phép dùng micro cho trang này.';
                            return;
                        }

                        const chunks = [];
                        ccAiCancelled = false;
                        ccAiRecorder = new MediaRecorder(ccAiStream);
                        ccAiRecorder.ondataavailable = (event) => { if (event.data.size) chunks.push(event.data); };
                        ccAiRecorder.onstop = async () => {
                            clearInterval(ccAiTimer);
                            clearInterval(ccAiWatch);
                            ccAiCtx?.close?.();
                            ccAiCtx = null;
                            ccAiStream?.getTracks().forEach((track) => track.stop());
                            this.aiRecording = false;

                            if (ccAiCancelled) return;

                            if (this.aiSeconds < 1) {
                                this.aiError = 'Bản ghi quá ngắn. Hãy nói rõ giao dịch rồi bấm Dừng.';
                                return;
                            }

                            this.aiBusy = true;

                            try {
                                const wav = await ccBlobToWav(new Blob(chunks, { type: ccAiRecorder.mimeType }));
                                await this.aiSend(wav, 'ghi-am.wav');
                            } catch (e) {
                                this.aiError = 'Không xử lý được bản ghi âm. Vui lòng thử lại hoặc nhập tay.';
                            } finally {
                                this.aiBusy = false;
                            }
                        };

                        this.aiSeconds = 0;
                        this.aiRecording = true;
                        ccAiRecorder.start();
                        this.aiWatchSilence();
                        ccAiTimer = setInterval(() => {
                            this.aiSeconds += 1;

                            if (this.aiSeconds >= ccAiMaxRecordSeconds) this.aiStopRecording();
                        }, 1000);
                    },

                    /**
                     * Theo dõi âm lượng: im lặng liên tục `ccAiSilenceSeconds` giây thì tự
                     * dừng. Không đo được (trình duyệt cũ, AudioContext bị treo ⇒ mẫu toàn
                     * 0) thì BỎ QUA — người dùng vẫn bấm "Dừng và gửi" như thường, và trần
                     * 90 giây vẫn có hiệu lực.
                     */
                    aiWatchSilence() {
                        if (! ccAiCtx || ! ccAiStream) return;

                        ccAiCtx.resume?.();

                        const analyser = ccAiCtx.createAnalyser();

                        if (typeof analyser.getFloatTimeDomainData !== 'function') return;

                        analyser.fftSize = 1024;
                        ccAiCtx.createMediaStreamSource(ccAiStream).connect(analyser);

                        const samples = new Float32Array(analyser.fftSize);
                        const startedAt = Date.now();
                        let lastVoice = startedAt;
                        let spoke = false;
                        let measurable = false;

                        ccAiWatch = setInterval(() => {
                            analyser.getFloatTimeDomainData(samples);

                            let sum = 0;

                            for (const v of samples) {
                                sum += v * v;
                                if (v !== 0) measurable = true;
                            }

                            const now = Date.now();

                            if (Math.sqrt(sum / samples.length) >= ccAiVoiceLevel) {
                                spoke = true;
                                lastVoice = now;
                            }

                            if (! measurable) {
                                if (now - startedAt >= 2000) clearInterval(ccAiWatch);
                                return;
                            }

                            if (now - lastVoice < ccAiSilenceSeconds * 1000) return;

                            clearInterval(ccAiWatch);

                            if (spoke) {
                                this.aiStopRecording();
                            } else {
                                this.aiCancelRecording();
                                this.aiError = 'Không nghe thấy giọng nói. Bấm Nói rồi đọc giao dịch, ví dụ: “hôm nay, ăn uống, 300 nghìn”.';
                            }
                        }, 200);
                    },

                    aiStopRecording() {
                        if (ccAiRecorder && ccAiRecorder.state !== 'inactive') ccAiRecorder.stop();
                    },

                    aiCancelRecording() {
                        ccAiCancelled = true;
                        this.aiStopRecording();
                    },

                    /** Một hoặc nhiều ảnh ⇒ nén từng ảnh rồi gửi CHUNG một lượt AI. */
                    async aiPickImage(event) {
                        const files = Array.from(event.target.files ?? []);

                        event.target.value = '';

                        if (files.length === 0) return;

                        window.htTrack?.('cc_ai_image');
                        this.aiError = '';

                        if (files.length > ccAiMaxImages) {
                            this.aiError = 'Tối đa ' + ccAiMaxImages + ' ảnh mỗi lần. Hãy chọn bớt ảnh.';
                            return;
                        }

                        this.aiBusy = true;

                        try {
                            const blobs = [];

                            for (const file of files) blobs.push(await ccShrinkImage(file));

                            await this.aiSend(blobs, 'anh.jpg');
                        } catch (e) {
                            this.aiError = files.length > 1
                                ? 'Không đọc được một trong các ảnh. Hãy chọn ảnh JPG/PNG khác.'
                                : 'Không đọc được ảnh này. Hãy chọn ảnh JPG/PNG khác.';
                        } finally {
                            this.aiBusy = false;
                        }
                    },

                    /** Gửi tệp (hoặc mảng ảnh) lên server (server gọi AI) và mở màn hình xác nhận. */
                    async aiSend(blob, name) {
                        const body = new FormData();

                        if (Array.isArray(blob)) {
                            blob.forEach((b, i) => body.append('files[]', b, (i + 1) + '-' + name));
                        } else {
                            body.append('file', blob, name);
                        }

                        let response;
                        let payload = {};

                        try {
                            response = await fetch(this.aiUrl, {
                                method: 'POST',
                                headers: {
                                    'Accept': 'application/json',
                                    'X-Requested-With': 'XMLHttpRequest',
                                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                                },
                                body,
                            });
                            payload = await response.json().catch(() => ({}));
                        } catch (e) {
                            this.aiError = 'Không kết nối được máy chủ. Vui lòng thử lại.';
                            return;
                        }

                        if (! response.ok) {
                            this.aiError = this.firstError(payload) || `Yêu cầu thất bại (${response.status}).`;
                            return;
                        }

                        if (payload.daily) {
                            this.aiDaily = {
                                charge: Number(payload.daily.charge ?? 0),
                                threshold: Number(payload.daily.threshold ?? 0),
                                acked: this.aiDaily.acked || !! payload.daily.acked,
                            };
                        }

                        const only = this.cards.length === 1 ? this.cards[0].id : '';

                        // Ngày người dùng ĐÃ CHỌN trước khi bấm Nói/Tải ảnh (khác giá trị mặc
                        // định lúc mở form) áp cho TẤT CẢ dòng. Thẻ đã chọn chỉ điền vào dòng AI
                        // KHÔNG nhận ra thẻ — một lần nói/ảnh có thể gồm nhiều thẻ, không được
                        // đè thẻ AI đã nghe/đọc được. Mỗi dòng vẫn sửa được ở màn xác nhận.
                        const pickedDate = this.form.transaction_date && this.form.transaction_date !== this.today
                            ? this.form.transaction_date : '';
                        const pickedCard = this.form.user_card_id
                            && String(this.form.user_card_id) !== String(this.aiDefaultCardId)
                            ? this.form.user_card_id : '';
                        const data = payload.data ?? [];
                        const filledCard = pickedCard && data.some((row) => ! row.card_id);
                        const notes = [];

                        if (pickedDate) notes.push('Đã áp dụng ngày ' + this.formatShortDate(pickedDate) + ' bạn chọn cho tất cả giao dịch.');
                        if (filledCard) notes.push('Dòng AI không nhận ra thẻ dùng thẻ ' + (this.cards.find((c) => String(c.id) === String(pickedCard))?.name ?? '') + ' bạn chọn.');

                        this.aiAppliedNote = notes.length > 0 ? notes.join(' ') + ' Sửa từng dòng nếu khác.' : '';

                        const rows = data.map((row) => ({
                            key: this.newSubmissionId(),
                            transaction_date: pickedDate || row.date,
                            // Giờ phút đọc từ ảnh ("14:35") — dùng phân biệt trùng khi lưu.
                            time: row.time ?? '',
                            amount: String(row.amount),
                            user_card_id: row.card_id || pickedCard || only,
                            category_id: row.category_id ?? '',
                            status: 'draft',
                            message: '',
                            dupToken: '',
                        }));

                        this.aiWarnings = payload.warnings ?? [];

                        if (rows.length === 0) {
                            this.aiError = 'AI không tìm thấy giao dịch nào. Hãy thử lại hoặc nhập tay.';
                            return;
                        }

                        this.aiRows = rows;
                        this.aiReviewOpen = true;
                    },

                    aiRemoveRow(key) {
                        this.aiRows = this.aiRows.filter((row) => row.key !== key);

                        if (this.aiRows.length === 0) this.aiCloseReview();
                    },

                    aiCloseReview() {
                        this.aiReviewOpen = false;
                        this.aiRows = [];
                        this.aiWarnings = [];
                        this.aiAppliedNote = '';
                    },

                    aiRowReady(row) {
                        const amount = Number(row.amount);

                        return row.status !== 'saved' && row.status !== 'duplicate'
                            && Number.isFinite(amount) && amount > 0
                            && !! row.transaction_date && !! row.user_card_id && !! row.category_id;
                    },

                    get aiPendingCount() {
                        return this.aiRows.filter((row) => row.status !== 'saved').length;
                    },

                    get aiReadyCount() {
                        return this.aiRows.filter((row) => this.aiRowReady(row)).length;
                    },

                    /**
                     * Lưu từng dòng đã xác nhận qua ĐÚNG endpoint nhập tay: cảnh báo
                     * trùng (409), kỳ sao kê và cashback vẫn do server xử lý. `key` của
                     * dòng là `submission_id` nên bấm lại / mạng chập chờn không tạo trùng.
                     * Dòng nghi trùng KHÔNG tự lưu — người dùng bấm "Vẫn lưu" từng dòng.
                     */
                    async aiSaveAll() {
                        if (this.aiSaving) return;

                        this.aiSaving = true;

                        try {
                            for (const row of this.aiRows) {
                                if (this.aiRowReady(row) && row.status !== 'duplicate') {
                                    await this.aiSaveRow(row, null);
                                }
                            }

                            await this.aiAfterSave();
                        } finally {
                            this.aiSaving = false;
                        }
                    },

                    async aiForceSave(row) {
                        if (this.aiSaving) return;

                        this.aiSaving = true;

                        try {
                            await this.aiSaveRow(row, row.dupToken);
                            await this.aiAfterSave();
                        } finally {
                            this.aiSaving = false;
                        }
                    },

                    async aiSaveRow(row, duplicateAck) {
                        row.message = '';

                        try {
                            const response = await fetch(this.store_url, {
                                method: 'POST',
                                headers: {
                                    'Content-Type': 'application/json',
                                    'Accept': 'application/json',
                                    'X-Requested-With': 'XMLHttpRequest',
                                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                                },
                                body: JSON.stringify({
                                    transaction_date: row.transaction_date,
                                    amount: row.amount,
                                    category_id: row.category_id,
                                    user_card_id: row.user_card_id,
                                    note: null,
                                    duplicate_ack: duplicateAck,
                                    submission_id: row.key,
                                    captured_time: row.time || null,
                                }),
                            });
                            const payload = await response.json().catch(() => ({}));

                            if (response.ok) {
                                row.status = 'saved';
                                // Đã có giao dịch cùng ngày giờ phút + số tiền (nhập từ ảnh trước) ⇒ server bỏ qua.
                                row.skipped = payload.skipped_duplicate === true;
                                if (row.skipped) row.message = 'Đã có giao dịch cùng giờ phút, bỏ qua.';
                            } else if (response.status === 409 && payload.duplicate) {
                                row.status = 'duplicate';
                                row.dupToken = payload.duplicate_token ?? '';
                                row.message = 'Nghi trùng với giao dịch đã có.';
                            } else {
                                row.status = 'error';
                                row.message = this.firstError(payload) || `Lưu thất bại (${response.status}).`;
                            }
                        } catch (e) {
                            row.status = 'error';
                            row.message = 'Không kết nối được máy chủ.';
                        }
                    },

                    async aiAfterSave() {
                        await this.refreshOverview();

                        if (this.aiPendingCount === 0) {
                            const skipped = this.aiRows.filter((row) => row.skipped).length;
                            const saved = this.aiRows.length - skipped;

                            this.aiCloseReview();
                            this.closeForm();
                            this.notice = 'Đã lưu ' + saved + ' giao dịch.'
                                + (skipped > 0 ? ' Bỏ qua ' + skipped + ' giao dịch đã có (cùng giờ phút).' : '');
                        }
                    },

                    /** Nhãn thẻ trong ô chọn: tên + ngân hàng + 4 số cuối. KHÔNG
                     *  bao giờ hiện số thẻ đầy đủ. Ngân hàng giữ ở ô CHỌN (cần để
                     *  phân biệt khi có nhiều thẻ), không lặp lại ở danh sách thẻ. */
                    cardLabel(card) {
                        return [card.name, card.bank, card.last4 ? '•••• ' + card.last4 : null]
                            .filter(Boolean)
                            .join(' · ');
                    },

                    /** Thẻ đang chọn trong form. */
                    selectedCard() {
                        return this.cards.find((card) => String(card.id) === String(this.form.user_card_id)) ?? null;
                    },

                    /**
                     * Ranh giới kỳ sao kê hiện tại (`period_start`/`period_end`) vẫn
                     * được server gửi xuống nhưng CỐT ý KHÔNG dùng để chặn ngày:
                     * ngày giao dịch là dữ liệu độc lập, mọi ngày đều hợp lệ.
                     */

                    /** Số liệu từng thẻ từ server. Khoá JSON là chuỗi. */
                    metricFor(id, key) {
                        return this.card_metrics?.[String(id)]?.[key] ?? null;
                    },

                    quotaFor(id, key) {
                        return this.card_metrics?.[String(id)]?.quota?.[key] ?? null;
                    },

                    /** Các rule ĐÃ TICK quota của thẻ (Phase 2 đã lọc sẵn). */
                    quotaRules(id) {
                        return this.card_metrics?.[String(id)]?.quota?.rules ?? [];
                    },

                    /**
                     * Một ô của rule quota theo THỨ TỰ.
                     *
                     * Tra theo chỉ số thay vì `x-for` để server vẫn render sẵn được
                     * danh sách (không JS vẫn đọc được, và test kiểm tra được HTML).
                     * Danh sách rule của một thẻ không đổi giữa hai lần làm mới cùng
                     * một phiên nên chỉ số vẫn trỏ đúng rule.
                     */
                    quotaRuleValue(id, index, key) {
                        return this.quotaRules(id)[index]?.[key] ?? null;
                    },

                    /**
                     * Một ô của khối điều kiện đặc biệt theo THỨ TỰ
                     * (tra theo chỉ số để server vẫn render sẵn, list không đổi giữa
                     * hai lần làm mới cùng một phiên — giống `quotaRuleValue`).
                     */
                    qualificationConditionValue(id, index, key) {
                        return this.cardValue(id, `special.conditions.${index}.${key}`);
                    },

                    /**
                     * Điều kiện đặc biệt đã ĐẠT chưa — đọc thẳng cờ `met` server đã
                     * tính, KHÔNG so lại số đã format.
                     *
                     * Server và JS dùng CHUNG `spend_qualification.conditions[].met`
                     * nên nhãn trạng thái không thể lệch với hai số actual/min bên
                     * cạnh sau `refreshOverview()`. Thiếu dữ liệu ⇒ trả false, tuyệt
                     * đối KHÔNG tự đánh dấu đạt.
                     */
                    qualificationConditionMet(id, index) {
                        return this.qualificationConditionValue(id, index, 'met') === true;
                    },

                    /**
                     * Nhãn trạng thái một dòng điều kiện, dựng từ cùng nguồn `met`:
                     * "→ ĐÃ ĐẠT ĐIỀU KIỆN" khi đạt, ngược lại "→ Còn thiếu <số>".
                     *
                     * `x-text` thay nội dung server render nên nhãn cập nhật ngay khi
                     * `refreshOverview()` đổi `met` (server KHÔNG re-render nhánh này
                     * sau khi làm mới client-side).
                     */
                    qualificationConditionStatus(id, index) {
                        if (this.qualificationConditionMet(id, index)) {
                            return '→ ĐÃ ĐẠT ĐIỀU KIỆN';
                        }

                        return '→ Còn thiếu ' + ccMoneyVnd(this.qualificationConditionValue(id, index, 'remaining'));
                    },

                    /** Trần CHUNG của bậc đích — mẫu số của dòng "Cashback dự kiến". */
                    tierCashbackMax(id) {
                        return this.quotaFor(id, 'tier_cashback_max');
                    },

                    /**
                     * Bề rộng thanh tiến độ, kẹp [0, 100].
                     *
                     * Vượt mục tiêu vẫn vẽ 100% và đánh dấu bằng đoạn ở cuối thanh —
                     * thanh dài hơn 100% sẽ tràn khung và phá layout trên điện thoại.
                     */
                    progressWidth(id) {
                        const value = Number(this.cardValue(id, 'spend.progress_percent'));

                        return Number.isFinite(value) ? Math.max(0, Math.min(100, value)) : 0;
                    },

                    /** Vị trí vạch đỏ = ngưỡng tối thiểu / mục tiêu, cũng kẹp [0, 100]. */
                    minimumLeft(id) {
                        return this.percentOf(id, 'minimum_percent');
                    },

                    /** Kẹp một tỷ lệ server-sent về [0, 100] cho việc đặt CSS. */
                    percentOf(id, key) {
                        const value = Number(this.metricFor(id, key));

                        if (!Number.isFinite(value)) return 0;

                        return Math.max(0, Math.min(100, value));
                    },

                    /**
                     * Đã vượt mục tiêu chi tiêu chưa?
                     *
                     * Đọc giá trị CHƯA kẹp của server (`progress_percent`), vì thanh chỉ
                     * kẹp ở `percentOf()`. Vượt ngưỡng này thì ưu tiên màu TÍM, bất kể
                     * đã đạt vạch Min hay chưa.
                     */
                    isOverGoal(id) {
                        return Number(this.metricFor(id, 'progress_percent')) > 100;
                    },

                    /**
                     * Đã đạt Vạch-Min-Spend để sang màu xanh chưa?
                     *
                     * Server đã so sẵn (`spent >= min_total_spend`, với
                     * `min_total_spend` đọc từ policy riêng của thẻ); đây chỉ đọc
                     * kết quả. Thẻ không có Vạch-Min-Spend (`has_minimum` = false)
                     * thì `meets_minimum` luôn true → màu xanh bình thường.
                     */
                    meetsMinimumFor(id) {
                        return this.metricFor(id, 'meets_minimum') !== false;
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
                        // Rời trang khi đang ghi âm (chuyển trang không tải lại) ⇒ tắt micro, không gửi AI.
                        this.aiCancelRecording();
                    },

                    /** Mở form ngay khi vào trang nếu URL yêu cầu (xem `ccOpenFormParams`). */
                    openFormFromUrl() {
                        const params = ccOpenFormParams();
                        if (!params) return;

                        this.returnUrl = params.back;

                        if (this.cards.length > 0) {
                            this.$nextTick(() => this.openForm(params.cardId));
                        }
                    },

                    openForm(cardId = null) {
                        window.htTrack?.('cc_tx_form_open');
                        this.error = '';
                        this.notice = '';
                        this.fieldErrors = {};

                        // Mở từ nút "+ Giao dịch" của một thẻ ⇒ chọn sẵn thẻ đó.
                        if (cardId !== null && this.cards.some((card) => String(card.id) === String(cardId))) {
                            this.form.user_card_id = cardId;
                        }

                        // Mặc định chọn thẻ đầu tiên để người dùng chỉ còn nhập
                        // số tiền + danh mục. Ưu tiên thẻ đang sửa gần nhất.
                        if (!this.form.user_card_id && this.cards.length > 0) {
                            this.form.user_card_id = this.cards[0].id;
                        }

                        // Ngày mặc định là hôm nay — TIỆN ÍCH cho người dùng, không
                        // phải ràng buộc: sau đó họ chọn ngày nào cũng được.
                        this.form.transaction_date = this.today;
                        // Thẻ mặc định lúc mở: so với nó để biết người dùng có CHỦ ĐỘNG đổi thẻ.
                        this.aiDefaultCardId = cardId !== null ? '' : this.form.user_card_id;
                        this.formOpen = true;

                        // Mã thao tác chống double-submit cho lần lưu tới. Sinh lại
                        // sau MỖI lần lưu thành công và mỗi lần mở form.
                        this.submissionId = this.newSubmissionId();
                        this.duplicateOpen = false;
                        this.duplicates = [];
                        this.duplicateToken = '';
                        this.mccConfirmOpen = false;
                        this.mccCheck = null;

                        // Khoá cuộn trang phía sau (xem `lockPageScroll`).
                        this.lockPageScroll();
                    },

                    /** Mã thao tác duy nhất — ưu tiên `crypto.randomUUID()`. */
                    newSubmissionId() {
                        try {
                            if (window.crypto && typeof window.crypto.randomUUID === 'function') {
                                return window.crypto.randomUUID();
                            }
                        } catch (e) {
                            // Rơi về chuỗi thời gian bên dưới.
                        }

                        return 'sid-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2);
                    },

                    closeForm() {
                        this.aiCancelRecording();
                        this.aiCloseReview();
                        this.aiWarnOpen = false;
                        this.aiError = '';
                        this.formOpen = false;
                        this.form = ccBlankTransactionForm(this.today);
                        this.fieldErrors = {};
                        this.error = '';
                        this.notice = '';
                        this.duplicateOpen = false;
                        this.duplicates = [];
                        this.duplicateToken = '';
                        this.mccConfirmOpen = false;
                        this.mccCheck = null;
                        this.submissionId = '';
                        this.unlockPageScroll();

                        // Mở từ trang khác kèm `ve` ⇒ xong (lưu hoặc huỷ) thì quay về trang đó.
                        if (this.returnUrl) {
                            const back = this.returnUrl;
                            this.returnUrl = '';
                            ccReturnTo(back);
                        }
                    },

                    /**
                     * Chặn submit khi ô nhập không hợp lệ TRƯỚC khi gọi mạng.
                     *
                     * Ô này ghi CHI TIÊU nên chỉ nhận số dương. Số âm là hoàn tiền
                     * và thuộc luồng khác (import Excel) — form nhập tay không cho
                     * gõ, server cũng chặn (`gt:0` trong `StoreTransactionRequest`).
                     *
                     * Ngày giao dịch CHỈ cần có mặt. KHÔNG so ngày với kỳ sao kê
                     * và không so với hôm nay: người dùng được chọn bất kỳ ngày nào,
                     * server tự suy ra kỳ chứa ngày đó.
                     *
                     * Server vẫn validate lại — kiểm tra ở đây chỉ để báo lỗi nhanh,
                     * không phải để tin cậy.
                     */
                    validate() {
                        const errors = {};
                        const amount = Number(this.form.amount);

                        if (this.form.amount === '' || !Number.isFinite(amount) || amount <= 0) {
                            errors.amount = 'Số tiền phải lớn hơn 0.';
                        }

                        if (!this.form.transaction_date) {
                            errors.transaction_date = 'Vui lòng chọn ngày giao dịch.';
                        }

                        if (!this.form.category_id) {
                            errors.category_id = 'Vui lòng chọn danh mục.';
                        }

                        if (!this.form.user_card_id) {
                            errors.user_card_id = 'Vui lòng chọn thẻ tín dụng.';
                        }

                        this.fieldErrors = errors;

                        return Object.keys(errors).length === 0;
                    },

                    /**
                     * Lưu theo ý định của nút bấm.
                     *
                     * - `save_and_continue`: giữ NGÀY + THẺ, xoá tiền/danh mục/ghi chú
                     *   rồi focus lại ô số tiền để nhập khoản kế tiếp.
                     * - `save_and_close`: đóng overlay và thông báo như trước.
                     *
                     * Cả hai đi qua `sendTransaction()` — nơi xử lý cảnh báo trùng
                     * (server trả 409) và chống double-submit (`submission_id`).
                     */
                    async save(intent) {
                        this.error = '';
                        this.notice = '';
                        this.pendingIntent = intent === 'save_and_continue'
                            ? 'save_and_continue'
                            : 'save_and_close';

                        if (!this.validate()) return;

                        // Mỗi lần bấm Lưu đối chiếu MCC lại từ đầu (user có thể đã sửa MCC/danh mục).
                        this.mccAck = false;
                        this.mccKeep = false;

                        await this.sendTransaction(null);
                    },

                    /** Popup MCC: "Giữ danh mục bạn chọn" ⇒ lưu theo danh mục user chọn, kèm lưu ý. */
                    async mccKeepChosen() {
                        this.mccConfirmOpen = false;
                        this.mccKeep = true;

                        await this.sendTransaction(null);
                    },

                    /** Chỉ hiện "Giữ danh mục bạn chọn" khi hệ thống sắp ĐỔI danh mục user đã chọn. */
                    mccCanKeep() {
                        const check = this.mccCheck || {};

                        return check.status !== 'unmapped' && !!check.chosen_category;
                    },

                    /** Popup MCC: "Đồng ý" ⇒ lưu, danh mục theo chính sách ngân hàng. */
                    async mccAccept() {
                        this.mccConfirmOpen = false;
                        this.mccAck = true;

                        await this.sendTransaction(null);
                    },

                    /** Popup MCC: "Nhập MCC khác" ⇒ quay lại ô MCC, chưa lưu. */
                    mccEdit() {
                        this.mccConfirmOpen = false;
                        this.mccCheck = null;

                        this.$nextTick(() => {
                            const input = document.getElementById('tx-mcc');
                            input?.focus();
                            input?.select();
                        });
                    },

                    /** Popup MCC: "Bỏ trống MCC" ⇒ lưu theo danh mục user đã chọn. */
                    async mccClear() {
                        this.mccConfirmOpen = false;
                        this.mccCheck = null;
                        this.form.mcc = '';

                        await this.sendTransaction(null);
                    },

                    /** Nhãn nút đồng ý theo trường hợp: đổi danh mục hay giữ danh mục. */
                    mccAcceptLabel() {
                        const check = this.mccCheck || {};

                        if (check.status === 'unmapped') {
                            return 'Vẫn lưu với “' + (check.chosen_category?.name || 'danh mục đã chọn') + '”';
                        }

                        return 'Đồng ý chuyển sang “' + (check.target_category?.name || '') + '”';
                    },

                    /**
                     * Gửi giao dịch. `duplicateAck` là token đã xác nhận (null khi
                     * chưa xác nhận). Khoá `busy` chặn double click/Enter hai lần.
                     */
                    async sendTransaction(duplicateAck) {
                        if (this.busy) return;

                        // Khoá nút ngay trong lúc chờ: chặn double click tạo trùng
                        // giao dịch (tiền thật, không phải cái gì bỏ được).
                        this.busy = true;

                        try {
                            const payload = await this.request(this.store_url, {
                                method: 'POST',
                                body: JSON.stringify({
                                    transaction_date: this.form.transaction_date,
                                    amount: this.form.amount,
                                    category_id: this.form.category_id,
                                    user_card_id: this.form.user_card_id,
                                    note: this.form.note || null,
                                    mcc: (this.form.mcc || '').trim() || null,
                                    save_intent: this.pendingIntent,
                                    duplicate_ack: duplicateAck,
                                    mcc_ack: this.mccAck,
                                    mcc_keep: this.mccKeep,
                                    submission_id: this.submissionId || null,
                                }),
                            });

                            // Cảnh báo trùng / đối chiếu MCC: `request()` đã mở popup, chưa lưu.
                            if (payload === 'duplicate' || payload === 'mcc_confirm') return;

                            // Lỗi (mạng/422/500): `request()` đã đặt thông báo.
                            if (!payload) return;

                            this.duplicateOpen = false;
                            this.duplicates = [];
                            this.duplicateToken = '';
                            window.htTrack?.('cc_tx_saved');

                            // Có MCC ⇒ server có thể đã đổi danh mục theo chính sách thẻ: báo ngay.
                            const mccNote = payload?.data?.mcc_warning ? ' ' + payload.data.mcc_warning : '';

                            if (this.pendingIntent === 'save_and_continue') {
                                this.continueAfterSave();
                                this.notice += mccNote;
                                await this.refreshOverview();
                            } else {
                                this.closeForm();
                                this.notice = 'Đã lưu giao dịch.' + mccNote;
                                await this.refreshOverview();
                            }
                        } finally {
                            this.busy = false;
                        }
                    },

                    /** Reset cho khoản kế tiếp nhưng GIỮ ngày + thẻ đang chọn. */
                    continueAfterSave() {
                        this.form = {
                            ...this.form,
                            amount: '',
                            category_id: '',
                            note: '',
                            mcc: '',
                        };
                        this.fieldErrors = {};
                        this.error = '';
                        this.notice = 'Đã lưu giao dịch. Nhập tiếp khoản khác hoặc bấm “Lưu và đóng”.';
                        this.submissionId = this.newSubmissionId();

                        this.$nextTick(() => {
                            document.getElementById('tx-amount')?.focus();
                        });
                    },

                    /** Người dùng chọn "Hủy bỏ" ở cảnh báo trùng. */
                    cancelDuplicate() {
                        this.duplicateOpen = false;
                        this.duplicates = [];
                        this.duplicateToken = '';
                    },

                    /** Người dùng chọn "Vẫn lưu giao dịch": gửi lại kèm token. */
                    async confirmDuplicateSave() {
                        const token = this.duplicateToken;

                        this.duplicateOpen = false;

                        await this.sendTransaction(token);
                    },

                    /** Một dòng mô tả giao dịch nghi trùng cho modal. */
                    duplicateSummary(item) {
                        const parts = [
                            this.formatShortDate(item.transaction_date),
                            ccMoneyVnd(item.amount),
                        ];

                        if (item.category_name) parts.push(item.category_name);

                        return parts.filter(Boolean).join(' · ');
                    },

                    /** '2026-10-07' → '07/10/2026'. Tách chuỗi, KHÔNG qua Date(). */
                    formatShortDate(value) {
                        if (!value) return '';

                        const parts = String(value).split('-');

                        return parts.length === 3 ? `${parts[2]}/${parts[1]}/${parts[0]}` : String(value);
                    },

                    /**
                     * Làm mới số liệu sau khi lưu giao dịch.
                     *
                     * Gọi lại endpoint thẻ ĐANG CÓ (không tạo endpoint thứ hai) và
                     * đọc `meta.summary` + `meta.card_metrics`. Nhờ vậy "Tổng chi
                     * tiêu", "Cashback dự kiến", thanh tiến độ và quota đều là số
                     * do server/engine tính, không phải tổng cộng tay trong trình
                     * duyệt — không thể lệch với lịch sử giao dịch.
                     */
                    async refreshOverview() {
                        // `credit-cards.api.overview` trả CẢ dữ liệu trình bày (`data`) lẫn
                        // `meta.summary` + `meta.card_metrics` (cùng một lần tính ở server) ⇒ một
                        // request thay vì hai request tuần tự (03/12/2026: ~715 → ~370 ms sau mỗi
                        // lần lưu). Thiếu `meta` (server cũ) thì mới gọi thêm endpoint thẻ như trước.
                        const overview = this.overview_url ? await this.request(this.overview_url) : null;
                        const payload = overview?.meta?.summary ? overview : await this.request(this.summary_url);

                        if (payload?.meta?.summary) {
                            this.summary = { ...payload.meta.summary };
                        }

                        if (payload?.meta?.card_metrics) {
                            this.card_metrics = { ...payload.meta.card_metrics };
                        }

                        // Dữ liệu trình bày của trang (KPI, sắp đến hạn, lưới thẻ) —
                        // cùng hàm dựng với HTML, xem `credit-cards.api.overview`.
                        if (overview?.data) {
                            this.ov = overview.data;
                        }
                    },

                    async request(url, options = {}) {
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
                                // 409 + cờ `duplicate` ⇒ cảnh báo trùng: mở modal xác
                                // nhận và trả sentinel để caller biết chưa lưu.
                                if (response.status === 409 && payload.duplicate) {
                                    this.duplicateToken = payload.duplicate_token ?? '';
                                    this.duplicates = Array.isArray(payload.duplicates) ? payload.duplicates : [];
                                    this.duplicateOpen = true;
                                    this.error = '';

                                    return 'duplicate';
                                }

                                // 409 + cờ `mcc_confirm` ⇒ MCC lệch danh mục theo chính sách thẻ:
                                // mở popup cho user chọn Đồng ý / Nhập MCC khác / Bỏ trống MCC.
                                if (response.status === 409 && payload.mcc_confirm) {
                                    this.mccCheck = payload.mcc_check ?? null;
                                    this.mccConfirmOpen = true;
                                    this.error = '';

                                    return 'mcc_confirm';
                                }

                                // 422 ⇒ gắn lỗi đúng ô để người dùng biết sửa chỗ nào, và
                                // KHÔNG in `message` mặc định của Laravel (tiếng Anh).
                                if (payload.errors) {
                                    this.fieldErrors = {
                                        transaction_date: this.firstOf(payload.errors.transaction_date),
                                        amount: this.firstOf(payload.errors.amount),
                                        category_id: this.firstOf(payload.errors.category_id),
                                        user_card_id: this.firstOf(payload.errors.user_card_id),
                                        note: this.firstOf(payload.errors.note),
                                        mcc: this.firstOf(payload.errors.mcc),
                                    };

                                    this.error = 'Vui lòng kiểm tra lại các ô được đánh dấu.';
                                } else {
                                    this.error = this.firstError(payload)
                                        || `Yêu cầu thất bại (${response.status}).`;
                                }

                                return null;
                            }

                            return payload;
                        } catch (e) {
                            // KHÔNG lộ exception/stack trace ra UI.
                            this.error = 'Không kết nối được máy chủ. Vui lòng thử lại.';
                            return null;
                        }
                    },

                    firstOf(list) {
                        return Array.isArray(list) && list.length > 0 ? list[0] : '';
                    },

                    firstError(payload) {
                        if (payload.message) return payload.message;
                        if (payload.errors) {
                            const first = Object.values(payload.errors)[0];
                            if (Array.isArray(first)) return first[0];
                        }
                        return null;
                    },
                };
            }
        </script>
    @endonce
