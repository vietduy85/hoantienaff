    @once
        @include('credit-card.partials.money-js')

        <script>
            /**
             * Sổ thu chi — nhập bằng giọng nói / ảnh: hàm thuần (không đụng state Alpine).
             * Cùng cách làm với Tổng quan (`overview-js`): ghi âm → WAV 16kHz mono, ảnh thu nhỏ ≤ 2000px.
             * Đối tượng gốc của trình duyệt (MediaRecorder/stream) để NGOÀI state Alpine, vì bị bọc
             * Proxy thì gọi phương thức sẽ lỗi "Illegal invocation".
             */
            var cbAiMaxRecordSeconds = 90;
            var cbAiMaxImages = {{ \App\Http\Requests\CreditCard\ExtractTransactionsRequest::MAX_IMAGES }};
            var cbAiSilenceSeconds = 5;
            var cbAiVoiceLevel = 0.015; // RMS tối thiểu coi là "đang nói"

            var cbAiRecorder = null;
            var cbAiStream = null;
            var cbAiTimer = null;
            var cbAiCancelled = false;
            var cbAiCtx = null;
            var cbAiWatch = null;

            async function cbBlobToWav(blob) {
                const Ctx = window.AudioContext || window.webkitAudioContext;
                const ctx = new Ctx();

                try {
                    const raw = await blob.arrayBuffer();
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

            async function cbShrinkImage(file, maxEdge = 2000) {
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

            function cbBlankForm(today, type = 'expense') {
                return { type, entry_date: today ?? '', amount: '', category_id: '', merchant: '', note: '' };
            }

            /**
             * Sổ thu chi: khoản thu/chi KHÔNG qua thẻ. Mọi con số do server tính (SUM trong DB);
             * trang chỉ trình bày và gửi/nhận qua API, mỗi thao tác nhận lại trạng thái của tháng đang xem.
             */
            function cashBook(state) {
                return {
                    categories: state.categories ?? { expense: [], income: [] },
                    urls: state.urls ?? {},
                    today: state.today ?? '',

                    month: state.data.month,
                    income: state.data.income,
                    expense: state.data.expense,
                    balance: state.data.balance,
                    byCategory: state.data.by_category,
                    entries: state.data.entries,
                    truncated: !! state.data.truncated,

                    formOpen: false,
                    editingId: null,
                    form: cbBlankForm(state.today),
                    fieldErrors: {},
                    busy: false,
                    error: '',
                    notice: '',
                    pendingIntent: 'save_and_close',
                    scrollLocked: false,
                    savedScrollY: 0,

                    // Nhập bằng giọng nói / ảnh: AI chỉ cho ra dòng NHÁP; mỗi dòng người dùng xác nhận rồi mới lưu.
                    aiEnabled: !! state.ai_enabled,
                    aiBusy: false,
                    aiRecording: false,
                    aiSeconds: 0,
                    aiError: '',
                    aiWarnings: [],
                    aiRows: [],
                    aiDaily: {
                        charge: Number(state.ai_daily?.charge ?? 0),
                        threshold: Number(state.ai_daily?.threshold ?? 0),
                        acked: !! state.ai_daily?.acked,
                    },
                    aiWarnOpen: false,
                    aiWarnAction: '',
                    aiAppliedNote: '',
                    aiReviewOpen: false,
                    aiSaving: false,

                    money(value) { return ccMoneyVnd(value); },

                    monthLabel() {
                        const [y, m] = this.month.split('-');

                        return 'Tháng ' + Number(m) + '/' + y;
                    },

                    shortDate(value) {
                        const p = String(value ?? '').split('-');

                        return p.length === 3 ? p[2] + '/' + p[1] + '/' + p[0] : String(value ?? '');
                    },

                    apply(data) {
                        this.month = data.month;
                        this.income = data.income;
                        this.expense = data.expense;
                        this.balance = data.balance;
                        this.byCategory = data.by_category;
                        this.entries = data.entries;
                        this.truncated = !! data.truncated;
                    },

                    firstError(payload) {
                        if (payload.message) return payload.message;
                        if (payload.errors) {
                            const first = Object.values(payload.errors)[0];
                            if (Array.isArray(first)) return first[0];
                        }

                        return null;
                    },

                    async call(url, method, body) {
                        try {
                            const response = await fetch(url, {
                                method,
                                headers: {
                                    'Content-Type': 'application/json',
                                    'Accept': 'application/json',
                                    'X-Requested-With': 'XMLHttpRequest',
                                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                                },
                                body: body ? JSON.stringify(body) : undefined,
                            });
                            const payload = await response.json().catch(() => ({}));

                            if (! response.ok) {
                                this.error = this.firstError(payload) || `Yêu cầu thất bại (${response.status}).`;

                                return null;
                            }

                            this.apply(payload.data);

                            return payload.data;
                        } catch (e) {
                            this.error = 'Không kết nối được máy chủ. Vui lòng thử lại.';

                            return null;
                        }
                    },

                    async load() {
                        this.error = '';
                        this.notice = '';

                        return this.call(this.urls.month + '?month=' + encodeURIComponent(this.month), 'GET');
                    },

                    shift(delta) {
                        const [y, m] = this.month.split('-').map(Number);
                        const d = new Date(y, m - 1 + delta, 1);
                        this.month = d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0');

                        return this.load();
                    },

                    // ── Form ────────────────────────────────────────────────

                    lockPageScroll() {
                        if (this.scrollLocked) return;

                        this.savedScrollY = window.scrollY || window.pageYOffset || 0;

                        const html = document.documentElement;
                        const body = document.body;
                        this.savedStyles = [html.style.overflow, body.style.overflow, body.style.position, body.style.top];

                        html.style.overflow = 'hidden';
                        body.style.overflow = 'hidden';
                        body.style.position = 'fixed';
                        body.style.top = `-${this.savedScrollY}px`;
                        body.style.left = '0';
                        body.style.right = '0';
                        body.style.width = '100%';
                        this.scrollLocked = true;
                    },

                    unlockPageScroll() {
                        if (! this.scrollLocked) return;

                        const html = document.documentElement;
                        const body = document.body;
                        const [h, o, p, t] = this.savedStyles ?? ['', '', '', ''];

                        html.style.overflow = h || '';
                        body.style.overflow = o || '';
                        body.style.position = p || '';
                        body.style.top = t || '';
                        body.style.left = '';
                        body.style.right = '';
                        body.style.width = '';
                        this.scrollLocked = false;
                        window.scrollTo(0, this.savedScrollY || 0);
                    },

                    // Rời trang khi đang ghi âm (chuyển trang không tải lại) ⇒ tắt micro, không gửi AI.
                    destroy() { this.unlockPageScroll(); this.aiCancelRecording(); },

                    openForm() {
                        this.error = '';
                        this.notice = '';
                        this.fieldErrors = {};
                        this.editingId = null;
                        this.form = cbBlankForm(this.today, this.form.type);
                        this.formOpen = true;
                        this.lockPageScroll();
                    },

                    closeForm() {
                        this.aiCancelRecording();
                        this.aiCloseReview();
                        this.aiWarnOpen = false;
                        this.aiError = '';
                        this.formOpen = false;
                        this.editingId = null;
                        this.form = cbBlankForm(this.today, this.form.type);
                        this.fieldErrors = {};
                        this.error = '';
                        this.unlockPageScroll();
                    },

                    setType(type) {
                        if (this.form.type !== type) {
                            this.form.type = type;
                            this.form.category_id = '';
                        }
                    },

                    edit(entry) {
                        this.error = '';
                        this.notice = '';
                        this.fieldErrors = {};
                        this.editingId = entry.id;
                        this.form = {
                            type: entry.type,
                            entry_date: entry.entry_date,
                            amount: String(entry.amount).replace(/\.00$/, ''),
                            category_id: entry.category_id === null ? '' : String(entry.category_id),
                            merchant: entry.merchant ?? '',
                            note: entry.note ?? '',
                        };
                        this.formOpen = true;
                        this.lockPageScroll();
                    },

                    validate() {
                        const errors = {};
                        const amount = Number(this.form.amount);

                        if (this.form.amount === '' || ! Number.isFinite(amount) || amount <= 0) errors.amount = 'Số tiền phải lớn hơn 0.';
                        if (! this.form.entry_date) errors.entry_date = 'Vui lòng chọn ngày.';

                        this.fieldErrors = errors;

                        return Object.keys(errors).length === 0;
                    },

                    payloadFor(f) {
                        return {
                            type: f.type,
                            amount: String(f.amount),
                            entry_date: f.entry_date,
                            category_id: f.category_id === '' || f.category_id == null ? null : Number(f.category_id),
                            merchant: f.merchant || null,
                            note: f.note || null,
                            month: this.month,
                        };
                    },

                    /**
                     * `save_and_continue`: giữ loại + ngày, xóa tiền/danh mục/nơi chi/ghi chú để nhập khoản kế.
                     * `save_and_close`: đóng form. Đang sửa thì luôn đóng sau khi lưu.
                     */
                    async save(intent) {
                        this.error = '';
                        this.notice = '';
                        this.pendingIntent = intent === 'save_and_continue' && ! this.editingId ? 'save_and_continue' : 'save_and_close';

                        if (! this.validate() || this.busy) return;

                        this.busy = true;

                        try {
                            const editing = this.editingId;
                            const url = editing ? this.urls.update.replace('__ID__', editing) : this.urls.store;
                            const data = await this.call(url, editing ? 'PATCH' : 'POST', this.payloadFor(this.form));

                            if (! data) return;

                            if (this.pendingIntent === 'save_and_continue') {
                                this.form = { ...this.form, amount: '', category_id: '', merchant: '', note: '' };
                                this.notice = 'Đã lưu. Nhập tiếp khoản khác hoặc bấm “Lưu và đóng”.';
                                this.$nextTick(() => document.getElementById('cb-amount')?.focus());
                            } else {
                                this.closeForm();
                                this.notice = editing ? 'Đã lưu thay đổi.' : 'Đã lưu khoản thu chi.';
                            }
                        } finally {
                            this.busy = false;
                        }
                    },

                    async remove(entry) {
                        if (! window.confirm('Xóa khoản này?')) return;

                        this.error = '';
                        this.notice = '';

                        if (await this.call(this.urls.destroy.replace('__ID__', entry.id), 'DELETE', { month: this.month })) {
                            this.notice = 'Đã xóa.';
                        }
                    },

                    // ── Nhập bằng giọng nói / ảnh ───────────────────────────

                    aiClock() {
                        const m = Math.floor(this.aiSeconds / 60);
                        const s = String(this.aiSeconds % 60).padStart(2, '0');

                        return m + ':' + s;
                    },

                    aiNeedsWarning() {
                        return this.aiDaily.threshold > 0 && this.aiDaily.charge > this.aiDaily.threshold && ! this.aiDaily.acked;
                    },

                    aiChargeLabel() { return ccMoneyVnd(Math.round(this.aiDaily.charge)); },

                    aiChooseVoice() {
                        if (this.aiNeedsWarning()) {
                            this.aiWarnAction = 'voice';
                            this.aiWarnOpen = true;

                            return;
                        }

                        this.aiStartRecording();
                    },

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

                    /** "Tiếp tục": nhớ ngay (server nhớ nền) rồi mở micro / hộp chọn ảnh trong cùng cú bấm. */
                    aiWarnContinue() {
                        const action = this.aiWarnAction;

                        this.aiDaily.acked = true;
                        this.aiWarnOpen = false;
                        this.aiWarnAction = '';

                        fetch(this.urls.aiAck, {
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
                        this.aiError = '';

                        if (! navigator.mediaDevices?.getUserMedia || ! window.MediaRecorder) {
                            this.aiError = 'Trình duyệt này không hỗ trợ ghi âm. Hãy tải ảnh hoặc nhập tay.';
                            return;
                        }

                        // Tạo AudioContext NGAY trong cú bấm (Safari iOS chỉ cho phép lúc này) để đo âm lượng.
                        try {
                            const Ctx = window.AudioContext || window.webkitAudioContext;
                            cbAiCtx = Ctx ? new Ctx() : null;
                        } catch (e) {
                            cbAiCtx = null;
                        }

                        try {
                            cbAiStream = await navigator.mediaDevices.getUserMedia({ audio: true });
                        } catch (e) {
                            cbAiCtx?.close?.();
                            cbAiCtx = null;
                            this.aiError = 'Không mở được micro. Hãy cho phép dùng micro cho trang này.';
                            return;
                        }

                        const chunks = [];
                        cbAiCancelled = false;
                        cbAiRecorder = new MediaRecorder(cbAiStream);
                        cbAiRecorder.ondataavailable = (event) => { if (event.data.size) chunks.push(event.data); };
                        cbAiRecorder.onstop = async () => {
                            clearInterval(cbAiTimer);
                            clearInterval(cbAiWatch);
                            cbAiCtx?.close?.();
                            cbAiCtx = null;
                            cbAiStream?.getTracks().forEach((track) => track.stop());
                            this.aiRecording = false;

                            if (cbAiCancelled) return;

                            if (this.aiSeconds < 1) {
                                this.aiError = 'Bản ghi quá ngắn. Hãy nói rõ khoản thu chi rồi bấm Dừng.';
                                return;
                            }

                            this.aiBusy = true;

                            try {
                                const wav = await cbBlobToWav(new Blob(chunks, { type: cbAiRecorder.mimeType }));
                                await this.aiSend(wav, 'ghi-am.wav');
                            } catch (e) {
                                this.aiError = 'Không xử lý được bản ghi âm. Vui lòng thử lại hoặc nhập tay.';
                            } finally {
                                this.aiBusy = false;
                            }
                        };

                        this.aiSeconds = 0;
                        this.aiRecording = true;
                        cbAiRecorder.start();
                        this.aiWatchSilence();
                        cbAiTimer = setInterval(() => {
                            this.aiSeconds += 1;

                            if (this.aiSeconds >= cbAiMaxRecordSeconds) this.aiStopRecording();
                        }, 1000);
                    },

                    /**
                     * Im lặng liên tục `cbAiSilenceSeconds` giây thì tự dừng. Chưa ai nói câu nào thì HỦY
                     * (không gửi tệp im lặng lên AI vì vẫn tốn tiền). Không đo được thì bỏ qua: vẫn bấm
                     * "Dừng và gửi" và trần 90 giây vẫn có hiệu lực.
                     */
                    aiWatchSilence() {
                        if (! cbAiCtx || ! cbAiStream) return;

                        cbAiCtx.resume?.();

                        const analyser = cbAiCtx.createAnalyser();

                        if (typeof analyser.getFloatTimeDomainData !== 'function') return;

                        analyser.fftSize = 1024;
                        cbAiCtx.createMediaStreamSource(cbAiStream).connect(analyser);

                        const samples = new Float32Array(analyser.fftSize);
                        const startedAt = Date.now();
                        let lastVoice = startedAt;
                        let spoke = false;
                        let measurable = false;

                        cbAiWatch = setInterval(() => {
                            analyser.getFloatTimeDomainData(samples);

                            let sum = 0;

                            for (const v of samples) {
                                sum += v * v;
                                if (v !== 0) measurable = true;
                            }

                            const now = Date.now();

                            if (Math.sqrt(sum / samples.length) >= cbAiVoiceLevel) {
                                spoke = true;
                                lastVoice = now;
                            }

                            if (! measurable) {
                                if (now - startedAt >= 2000) clearInterval(cbAiWatch);
                                return;
                            }

                            if (now - lastVoice < cbAiSilenceSeconds * 1000) return;

                            clearInterval(cbAiWatch);

                            if (spoke) {
                                this.aiStopRecording();
                            } else {
                                this.aiCancelRecording();
                                this.aiError = 'Không nghe thấy giọng nói. Bấm Nói rồi đọc khoản thu chi, ví dụ: “hôm nay, ăn trưa 50 nghìn”.';
                            }
                        }, 200);
                    },

                    aiStopRecording() {
                        if (cbAiRecorder && cbAiRecorder.state !== 'inactive') cbAiRecorder.stop();
                    },

                    aiCancelRecording() {
                        cbAiCancelled = true;
                        this.aiStopRecording();
                    },

                    /** Một hoặc nhiều ảnh ⇒ nén từng ảnh rồi gửi CHUNG một lượt AI. */
                    async aiPickImage(event) {
                        const files = Array.from(event.target.files ?? []);

                        event.target.value = '';

                        if (files.length === 0) return;

                        this.aiError = '';

                        if (files.length > cbAiMaxImages) {
                            this.aiError = 'Tối đa ' + cbAiMaxImages + ' ảnh mỗi lần. Hãy chọn bớt ảnh.';
                            return;
                        }

                        this.aiBusy = true;

                        try {
                            const blobs = [];

                            for (const file of files) blobs.push(await cbShrinkImage(file));

                            await this.aiSend(blobs, 'anh.jpg');
                        } catch (e) {
                            this.aiError = files.length > 1
                                ? 'Không đọc được một trong các ảnh. Hãy chọn ảnh JPG/PNG khác.'
                                : 'Không đọc được ảnh này. Hãy chọn ảnh JPG/PNG khác.';
                        } finally {
                            this.aiBusy = false;
                        }
                    },

                    newKey() {
                        return 'ai-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2);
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
                            response = await fetch(this.urls.ai, {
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

                        // Ngày người dùng ĐÃ CHỌN trước khi bấm Nói/Tải ảnh (khác hôm nay) áp cho TẤT CẢ dòng.
                        const pickedDate = this.form.entry_date && this.form.entry_date !== this.today ? this.form.entry_date : '';

                        this.aiAppliedNote = pickedDate
                            ? 'Đã áp dụng ngày ' + this.shortDate(pickedDate) + ' bạn chọn cho tất cả khoản. Sửa từng dòng nếu khác.'
                            : '';

                        const rows = (payload.data ?? []).map((row) => ({
                            key: this.newKey(),
                            type: row.type ?? '',
                            entry_date: pickedDate || row.date,
                            amount: String(row.amount),
                            category_id: row.category_id ?? '',
                            merchant: row.merchant ?? '',
                            status: 'draft',
                            message: '',
                        }));

                        this.aiWarnings = payload.warnings ?? [];

                        if (rows.length === 0) {
                            this.aiError = 'AI không tìm thấy khoản thu chi nào. Hãy thử lại hoặc nhập tay.';
                            return;
                        }

                        this.aiRows = rows;
                        this.aiReviewOpen = true;
                    },

                    /** Đổi loại của một dòng thì bỏ danh mục đã chọn (danh mục thu và chi khác nhau). */
                    aiSetRowType(row, type) {
                        if (row.type !== type) {
                            row.type = type;
                            row.category_id = '';
                        }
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

                    /** Sẵn sàng lưu: đủ loại, ngày, số tiền > 0. Danh mục có thể để trống (hiện "Chưa phân loại"). */
                    aiRowReady(row) {
                        const amount = Number(row.amount);

                        return row.status !== 'saved' && Number.isFinite(amount) && amount > 0
                            && !! row.entry_date && !! row.type;
                    },

                    get aiPendingCount() {
                        return this.aiRows.filter((row) => row.status !== 'saved').length;
                    },

                    get aiReadyCount() {
                        return this.aiRows.filter((row) => this.aiRowReady(row)).length;
                    },

                    /** Lưu từng dòng đã xác nhận qua ĐÚNG endpoint nhập tay; dòng lỗi giữ lại kèm lý do. */
                    async aiSaveAll() {
                        if (this.aiSaving) return;

                        this.aiSaving = true;

                        try {
                            for (const row of this.aiRows) {
                                if (this.aiRowReady(row)) await this.aiSaveRow(row);
                            }

                            if (this.aiPendingCount === 0) {
                                const saved = this.aiRows.length;

                                this.aiCloseReview();
                                this.closeForm();
                                this.notice = 'Đã lưu ' + saved + ' khoản thu chi.';
                            }
                        } finally {
                            this.aiSaving = false;
                        }
                    },

                    async aiSaveRow(row) {
                        row.message = '';

                        try {
                            const response = await fetch(this.urls.store, {
                                method: 'POST',
                                headers: {
                                    'Content-Type': 'application/json',
                                    'Accept': 'application/json',
                                    'X-Requested-With': 'XMLHttpRequest',
                                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                                },
                                body: JSON.stringify(this.payloadFor(row)),
                            });
                            const payload = await response.json().catch(() => ({}));

                            if (response.ok) {
                                row.status = 'saved';
                                this.apply(payload.data);
                            } else {
                                row.status = 'error';
                                row.message = this.firstError(payload) || `Lưu thất bại (${response.status}).`;
                            }
                        } catch (e) {
                            row.status = 'error';
                            row.message = 'Không kết nối được máy chủ.';
                        }
                    },
                };
            }
        </script>
    @endonce
