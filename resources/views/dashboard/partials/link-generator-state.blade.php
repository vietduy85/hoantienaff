{
        url: '',
        loading: false,
        // Nền tảng có Reels trong kho để comment link hoàn tiền (trống = ẩn nút).
        reelPlatforms: @js($reelPlatforms),
        reelBusy: '',
        reelMsg: '',
        reelOk: false,
        reelCopied: '',
        // Reels chọn sẵn cho từng nền tảng (giao diện 2): { facebook: {id, url} | null }, reelPosted: đã comment xong.
        reelPreview: {},
        reelPreviewKey: '',
        reelEstimates: {},
        reelPosted: {},
        error: '',
        requestId: null,
        result: null,
        copied: false,
        fastMode: false,
        pollTimer: null,
        // Đã có link, đang chờ thông tin sản phẩm / tiền hoàn ước tính (chạy nền).
        enriching: false,
        // Hết thời gian chờ mà vẫn chưa có thông tin sản phẩm: hiện nút Tải lại thay vì để trống mãi.
        pollGaveUp: false,
        lastSubmittedUrl: '',
        autoGenerateTimer: null,
        _csrfToken: '',
        pageInstanceId: '{{ $page_instance_id ?? '' }}',
        t2FlowId: '',

        init() {
            try {
                this.pageInstanceId = '{{ $page_instance_id ?? '' }}';
                window.__t2Forensic = window.__t2Forensic || { page_instance_id: this.pageInstanceId, events: [] };
                this.fs('page_init', { meta_present: !!document.querySelector('meta[name=&quot;csrf-token&quot;]') });
                this.bindResumeProbe();
            } catch (e) {}
        },

        fs(event, extra) {
            try {
                const rec = { t: Date.now(), ts: new Date().toISOString(), ev: event, page_instance_id: this.pageInstanceId, t2_flow_id: this.t2FlowId || null, ...(extra || {}) };
                window.__t2Forensic = window.__t2Forensic || { events: [] };
                window.__t2Forensic.events.push(rec);
                if (window.__t2Forensic.events.length > 500) window.__t2Forensic.events.shift();
                if (window.console && window.console.debug) window.console.debug('[F]', event, rec);
            } catch (e) {}
        },

        fsFp(value) {
            try {
                if (window.crypto && window.crypto.subtle && value) {
                    window.crypto.subtle.digest('SHA-256', new TextEncoder().encode(String(value))).then((buf) => {
                        const hex = Array.from(new Uint8Array(buf)).map((b) => b.toString(16).padStart(2, '0')).join('').slice(0, 10);
                        window.__t2Forensic = window.__t2Forensic || { events: [] };
                        window.__t2Forensic.events.push({ t: Date.now(), ev: 'token_fp', page_instance_id: this.pageInstanceId, t2_flow_id: this.t2FlowId || null, fp: hex });
                    }).catch(() => {});
                }
            } catch (e) {}
        },

        // Lấy link http(s) đầu tiên trong chuỗi người dùng dán. Link chia sẻ từ app Shopee
        // thường kèm chữ (VD: 'Xem sản phẩm này https://vn.shp.ee/abc') — nếu gửi nguyên chuỗi
        // thì bị từ chối, còn auto-tạo link thì im lặng bỏ qua (người dùng phải bấm lại).
        extractUrl(text) {
            const m = String(text || '').match(/https?:\/\/[^\s]+/i);
            return m ? m[0].replace(/[)\]},.;]+$/, '') : '';
        },

        // Tự tạo link sau khi dán. Chỉ bỏ qua khi link này VỪA tạo xong và đang hiện kết quả;
        // trước đây mọi link trùng link lần trước đều bị bỏ qua nên dán lại sau khi lỗi hoặc
        // xoá ô nhập sẽ không làm gì cho tới khi bấm nút.
        onUrlInput() {
            clearTimeout(this.autoGenerateTimer);
            this.autoGenerateTimer = setTimeout(() => {
                if (this.loading) return;
                const found = this.extractUrl(this.url);
                if (!found) {
                    if (!this.url.trim()) this.lastSubmittedUrl = '';
                    return;
                }
                if (found === this.lastSubmittedUrl && this.result && !this.error) return;
                this.submit();
            }, 300);
        },

        submit() {
            if (this.loading) return;
            const found = this.extractUrl(this.url);
            if (!found) {
                this.fs('submit_no_url', { raw_len: String(this.url || '').trim().length });
                this.error = String(this.url || '').trim()
                    ? 'Link không hợp lệ. Vui lòng dán link sản phẩm bắt đầu bằng https://'
                    : 'Vui lòng dán link sản phẩm vào ô bên trên.';
                return;
            }
            this.url = found;
            this._netTry = 0;
            this.t2FlowId = 'T2-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 8);
            this.fs('submit_start', { url_char_len: found.length });
            this.lastSubmittedUrl = found;
            this.loading = true;
            this.error = '';
            this.result = null;
            this.reelMsg = '';
            this.stopPolling();
            this.post();
        },

        csrfToken() {
            return this._csrfToken || '{{ csrf_token() }}';
        },

        // Single-flight CSRF refresh: nếu nhiều request đồng thời cùng gặp 419
        // thì CHỈ 1 GET /csrf-token được chạy, các request khác chờ cùng promise.
        async ensureFreshCsrf(force = false) {
            if (window.__csrfPromise) {
                return window.__csrfPromise;
            }

            window.__csrfPromise = (async () => {
                this.fs('refresh_csrf_start', { force });
                try {
                    const res = await fetch('{{ route('csrf-token') }}', {
                        method: 'GET',
                        credentials: 'same-origin',
                        cache: 'no-store',
                        headers: {
                            'Accept': 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                            // Server ghi nhận trang cũ / mới (App\Support\StalePages).
                            'X-UI-Build': document.querySelector('meta[name=ui-build]')?.content || '',
                        }
                    });
                    this.fs('refresh_csrf_response', { status: res.status, ok: res.ok, force });
                    if (!res.ok) {
                        throw new Error('CSRF refresh HTTP ' + res.status);
                    }
                    const data = await res.json();
                    const token = data && data.token;
                    if (!token) {
                        throw new Error('CSRF refresh invalid payload');
                    }
                    // Cập nhật token vào ĐÚNG state mà submit flow dùng (X-CSRF-TOKEN).
                    this._csrfToken = token;
                    this.fs('refresh_csrf_token_found', { new_token_len: token.length, force });
                    this.fsFp(token);
                    return token;
                } catch (e) {
                    this.fs('refresh_csrf_exception', { name: (e && e.name) || 'Error', msg: (e && e.message) ? String(e.message).slice(0, 200) : '' });
                    throw e;
                } finally {
                    window.__csrfPromise = null;
                }
            })();

            return window.__csrfPromise;
        },

        // Revalidate CSRF khi tab resume (visibility/focus), throttle hợp lý.
        // KHÔNG phải cơ chế recovery duy nhất: POST → 419 recovery vẫn tự hoạt động.
        bindResumeProbe() {
            try {
                let last = 0;
                const throttleMs = 10000;
                const probe = () => {
                    const now = Date.now();
                    if (now - last < throttleMs) return;
                    if (document.visibilityState !== 'visible') return;
                    last = now;
                    this.ensureFreshCsrf(true).catch(() => {});
                    // Timer bị hệ điều hành đóng băng khi tab ở nền: nếu link đã hiện mà còn thiếu
                    // thông tin sản phẩm thì chạy lại vòng hỏi ngay khi người dùng quay về.
                    if (this.requestId && this.result && this.result.affiliate_url && !this.result.product_name && !this.result.fast_mode && this.result.platform !== 'ShopeeFood') {
                        this.retryProduct();
                    }
                };
                document.addEventListener('visibilitychange', () => {
                    if (document.visibilityState === 'visible') probe();
                });
                window.addEventListener('focus', probe);
                window.addEventListener('pageshow', probe);
            } catch (e) {}
        },

        getErrorMessage(data) {
            if (!data || typeof data !== 'object') return '';

            if (data.errors) {
                const vals = Array.isArray(data.errors) ? data.errors : Object.values(data.errors);
                const first = Array.isArray(vals[0]) ? vals[0][0] : vals[0];
                if (typeof first === 'string' && first.trim()) return first.trim();
            }

            if (typeof data.message === 'string' && data.message.trim()) return data.message.trim();
            if (typeof data.error === 'string' && data.error.trim()) return data.error.trim();
            return '';
        },

        async post(retry = true) {
            let response;
            this.fs('post_start', { retry });
            try {
                response = await fetch('{{ route('link-requests.store') }}', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': this.csrfToken(),
                        'X-Forensic-Page-Id': this.pageInstanceId,
                        'X-Forensic-T2-Flow-Id': this.t2FlowId,
                        // Server so với bản hiện tại; trang cũ bị từ chối (App\Http\Middleware\RejectStalePage).
                        'X-UI-Build': document.querySelector('meta[name=ui-build]')?.content || ''
                    },
                    body: JSON.stringify({ original_url: this.url.trim(), fast_mode: this.fastMode ? 1 : 0 })
                });
            } catch (e) {
                this.fs('post_network_error', { name: (e && e.name) || 'Error', msg: (e && e.message) ? String(e.message).slice(0, 200) : '', net_try: this._netTry || 0 });
                // Safari iPhone: ngay sau khi quay lại từ app khác, fetch đầu tiên thường lỗi
                // (Load failed) dù CHƯA gửi gì tới máy chủ — kết nối cũ đã bị hệ điều hành đóng.
                // Tự thử lại tối đa 2 lần trên kết nối mới thay vì bắt người dùng bấm lại.
                this._netTry = (this._netTry || 0) + 1;
                if (this._netTry <= 2) {
                    await new Promise((resolve) => setTimeout(resolve, this._netTry === 1 ? 400 : 900));
                    return this.post(retry);
                }
                this.error = 'Không thể kết nối máy chủ. Vui lòng kiểm tra mạng rồi bấm lại.';
                this.loading = false;
                return;
            }
            this._netTry = 0;

            this.fs('post_response', { status: response.status, ok: response.ok, retry });

            // Trang đã có phiên bản mới (giao diện / bản build đổi khi tab đang mở): tải lại, không coi là hết phiên.
            if (response.headers.get('X-Stale-Page') === '1') {
                this.error = 'Trang đã có phiên bản mới, đang tải lại… Vui lòng dán lại link.';
                setTimeout(() => window.location.reload(), 800);
                return;
            }

            // 419 lần đầu: refresh CSRF bằng /csrf-token rồi retry đúng 1 lần (không redirect/reload).
            if (response.status === 419 && retry) {
                this.fs('post_419', { retry });
                try {
                    // ensureFreshCsrf(true) luôn thực hiện GET /csrf-token (chia sẻ single-flight nếu đang chạy).
                    await this.ensureFreshCsrf(true);
                } catch (e) {
                    // Refresh thất bại (HTTP !ok / payload rỗng / network) => không retry mù.
                    this.fs('refresh_fail_after_419', { name: (e && e.name) || 'Error' });
                    this.showSessionExpired();
                    return;
                }
                this.fs('retry_post_start', {});
                await this.post(false);
                return;
            }

            // Còn 401/419 sau khi đã retry => session thật sự không còn hợp lệ.
            if (response.status === 401 || response.status === 419) {
                this.fs('post_401_or_419', { status: response.status, retry });
                this.showSessionExpired();
                return;
            }

            try {
                const data = await response.json();
                if (!data.success) {
                    this.fs('post_business_error', { status: response.status });
                    this.error = this.getErrorMessage(data) || 'Lỗi không xác định';
                    this.loading = false;
                    return;
                }
                this.fs('post_success', { status: response.status });
                this.requestId = data.request_id;
                // Chế độ nhanh: server đã trả affiliate_url HOÀN CHỈNH (status completed),
                // không cần chờ ProductData => KHÔNG polling, KHÔNG tự mở Shopee.
                // Chỉ hiện card xác nhận đã tạo link + 2 action (Sao chép / Add giỏ-Mua hàng).
                // Shopee chỉ mở khi USER BẤM nút.
                if (data.fast_mode) {
                    this.fs('post_fast_mode_card', { request_id: this.requestId });
                    this.result = { ...data };
                    this.loading = false;
                    this.copied = false;
                    this.$nextTick(() => {
                        this.$refs.urlInput.focus();
                        this.$refs.urlInput.select();
                    });
                    return;
                }
                if (data.affiliate_url) {
                    this.result = { ...data };
                    this.loading = false;
                    this.$nextTick(() => {
                        this.$refs.urlInput.focus();
                        this.$refs.urlInput.select();
                    });
                    // Link đã dùng được; chỉ polling tiếp nếu còn thiếu thông tin sản phẩm.
                    if (data.product_name) {
                        return;
                    }
                }
                this.startPolling();
            } catch (e) {
                this.fs('post_json_error', { name: (e && e.name) || 'Error', msg: (e && e.message) ? String(e.message).slice(0, 200) : '' });
                this.error = 'Không thể kết nối máy chủ';
                this.loading = false;
            }
        },

        showSessionExpired() {
            this.fs('show_session_expired_start', {});
            this.error = 'Phiên đăng nhập đã hết hạn. Vui lòng đăng nhập lại.';
            this.loading = false;
            setTimeout(() => {
                window.location.href = '{{ route('login') }}';
            }, 1200);
        },

        stopPolling() {
            this.enriching = false;
            if (this.pollTimer) {
                clearTimeout(this.pollTimer);
                this.pollTimer = null;
            }
            this._pollStartTime = null;
        },

        startPolling() {
            this.stopPolling();
            this.enriching = true;
            this.pollGaveUp = false;
            this._pollStartTime = Date.now();

            const poll = () => {
                const elapsed = (Date.now() - this._pollStartTime) / 1000;
                let delay;
                if (elapsed < 3) delay = 300;
                else if (elapsed < 8) delay = 800;
                else delay = 2000;

                // no-store + tham số thời gian: chắc chắn mỗi lần hỏi là một request mới tới máy chủ,
                // không bị trình duyệt / proxy trả lại bản cũ (bản đầu tiên luôn chưa có sản phẩm).
                fetch('/api/link-request/' + this.requestId + '?_=' + Date.now(), {
                    cache: 'no-store',
                    credentials: 'same-origin',
                    headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
                })
                .then(r => r.json())
                .then(data => {
                    this._errorCount = 0;
                    // Thông tin sản phẩm và affiliate link là 2 việc độc lập: có link là hiển thị
                    // ngay; thiếu thông tin sản phẩm chỉ làm trống phần ước tính, không báo lỗi.
                    if (data.affiliate_url && data.status !== 'failed' && data.status !== 'rejected') {
                        const firstShow = !this.result;
                        this.result = this.result ? Object.assign(this.result, data) : { ...data };
                        if (firstShow) {
                            this.loading = false;
                            this.$nextTick(() => {
                                this.$refs.urlInput.focus();
                                this.$refs.urlInput.select();
                            });
                        }
                        if (data.product_name) {
                            this.stopPolling();
                            return;
                        }
                        // Chưa có sản phẩm: chờ tới 60 giây (trước đây bỏ cuộc sau 15 giây và để trống mãi).
                        if (elapsed >= 60) {
                            this.stopPolling();
                            this.pollGaveUp = true;
                            return;
                        }
                    } else if (data.status === 'failed' || data.status === 'rejected') {
                        this.stopPolling();
                        this.error = 'Không thể tạo affiliate link. Vui lòng thử lại sau.';
                        this.loading = false;
                        return;
                    } else if (elapsed >= 30) {
                        this.stopPolling();
                        this.error = 'Tạo link quá lâu. Vui lòng thử lại.';
                        this.loading = false;
                        return;
                    }
                    this.pollTimer = setTimeout(poll, delay);
                })
                .catch(() => {
                    this._errorCount = (this._errorCount || 0) + 1;
                    const backoff = Math.min(delay * Math.pow(2, this._errorCount), 5000);
                    this.pollTimer = setTimeout(poll, backoff);
                });
            };

            poll();
        },

        // Nút Tải lại thông tin khi đã hết thời gian chờ mà chưa có thông tin sản phẩm.
        retryProduct() {
            if (!this.requestId) return;
            this.fs('retry_product', { request_id: this.requestId });
            this.startPolling();
        },

        // Gọi API comment link hoàn tiền lên Reels (idempotent theo link + nền tảng: gọi lại trả Reels cũ).
        async reelRequest(platform, opts = {}) {
            const send = () => fetch('{{ url('/link-requests') }}/' + this.requestId + '/reel-comment', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': this.csrfToken(),
                },
                body: JSON.stringify(opts.reelId ? { platform, reel_id: opts.reelId } : { platform }),
                keepalive: !!opts.keepalive,
            });
            let res = await send();
            if (res.status === 419) {
                await this.ensureFreshCsrf(true);
                res = await send();
            }
            const data = await res.json().catch(() => ({}));
            this.reelOk = !!data.ok;
            // Chế độ hàng chờ trả ok kèm message rỗng: không hiện gì thêm.
            this.reelMsg = data.ok ? (data.message || '') : data.message || (res.status === 429 ? 'Bạn thao tác quá nhanh, vui lòng thử lại sau ít phút.' : 'Không thể comment lên Reels lúc này.');
            return data;
        },

        // Hỏi máy chủ Reels sẽ dùng cho link này (chỉ đọc, chưa comment) để bấm là mở/chép được ngay.
        async loadReelPreviews() {
            const id = this.requestId;
            for (const p of this.reelPlatforms) {
                let value = null;
                let estimate = null;
                try {
                    const res = await fetch('{{ url('/link-requests') }}/' + id + '/reel-preview?platform=' + encodeURIComponent(p), {
                        credentials: 'same-origin',
                        cache: 'no-store',
                        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    });
                    const data = await res.json().catch(() => ({}));
                    if (data && data.ok && data.reel_url) value = { id: data.reel_id, url: data.reel_url };
                    if (data && Number(data.estimate) > 0) estimate = Number(data.estimate);
                } catch (e) {}
                if (this.requestId !== id) return;
                this.reelPreview = { ...this.reelPreview, [p]: value };
                this.reelEstimates = { ...this.reelEstimates, [p]: estimate };
            }
        },

        // Đã có Reels chọn sẵn: mở/chép NGAY trong lượt bấm, việc comment chạy nền (keepalive để vẫn gửi được
        // khi trình duyệt chuyển sang app Facebook/Instagram). Chưa có: quay về luồng chờ API (commentOnReel).
        reelQuick(platform, mode = 'open') {
            const pre = this.reelPreview[platform];
            if (!pre || !pre.url) return this.commentOnReel(platform, mode);
            this.reelMsg = '';
            if (!this.reelPosted[platform]) {
                // Đánh dấu ĐANG gửi ngay lập tức để bấm liên tiếp (Sao chép rồi Mua ngay) không gửi trùng.
                const mark = (v) => { this.reelPosted = { ...this.reelPosted, [platform]: v }; };
                mark('sending');
                this.reelRequest(platform, { reelId: pre.id, keepalive: true })
                    .then((data) => {
                        if (data && data.ok) {
                            mark(true);
                            this.reelMsg = '';
                        } else {
                            mark(false);
                        }
                    })
                    .catch(() => { mark(false); this.reelOk = false; this.reelMsg = 'Không thể kết nối máy chủ.'; });
            }
            if (mode === 'copy') {
                (navigator.clipboard ? navigator.clipboard.writeText(pre.url) : Promise.reject(new Error('no_clipboard'))).then(() => {
                    this.reelCopied = platform;
                    setTimeout(() => { if (this.reelCopied === platform) this.reelCopied = ''; }, 2000);
                }).catch(() => { this.reelOk = false; this.reelMsg = 'Không thể sao chép, vui lòng thử lại.'; });
                return;
            }
            this.openAffiliateLink(pre.url);
        },

        // Comment link hoàn tiền lên Reels của Page/IG HoanTien rồi:
        //  - mode 'open': mở Reels đó (tab mới được mở NGAY lúc bấm vì trình duyệt chặn popup mở sau await);
        //  - mode 'copy': sao chép link Reels vào clipboard.
        async commentOnReel(platform, mode = 'open') {
            if (!this.requestId || this.reelBusy) return;
            this.reelBusy = platform;
            this.reelMsg = '';
            this.reelCopied = '';
            const tab = mode === 'open' ? window.open('', '_blank') : null;
            try {
                if (mode === 'copy') {
                    const urlPromise = this.reelRequest(platform).then((data) => {
                        if (!(data.ok && data.reel_url)) throw new Error('no_reel');
                        return data.reel_url;
                    });
                    // ClipboardItem nhận Promise để vẫn tính là thao tác của người dùng (Safari iPhone).
                    if (window.ClipboardItem && navigator.clipboard && navigator.clipboard.write) {
                        await navigator.clipboard.write([new ClipboardItem({ 'text/plain': urlPromise.then((u) => new Blob([u], { type: 'text/plain' })) })]);
                    } else {
                        await navigator.clipboard.writeText(await urlPromise);
                    }
                    this.reelCopied = platform;
                    setTimeout(() => { if (this.reelCopied === platform) this.reelCopied = ''; }, 2000);
                    return;
                }
                const data = await this.reelRequest(platform);
                if (tab) {
                    if (data.ok && data.reel_url) {
                        tab.opener = null;
                        tab.location.href = data.reel_url;
                    } else {
                        tab.close();
                    }
                }
            } catch (e) {
                if (tab) tab.close();
                if (e && e.message === 'no_reel') return; // reelMsg đã có lý do từ máy chủ
                // reelOk còn true nghĩa là API đã xong mà việc sao chép thất bại; ngược lại là mất kết nối.
                this.reelMsg = this.reelOk ? 'Không thể sao chép, vui lòng thử lại.' : 'Không thể kết nối máy chủ.';
                this.reelOk = false;
            } finally {
                this.reelBusy = '';
            }
        },

        copyLink() {
            if (!this.result?.affiliate_url) return;
            navigator.clipboard.writeText(this.result.affiliate_url);
            this.copied = true;
            setTimeout(() => this.copied = false, 2000);
        },

        // DUY NHẤT một implementation của việc mở affiliate link trong tab mới.
        // CHỈ gọi khi USER chủ động bấm nút Add giỏ / Mua ngay — qua onAddToCartClick().
        // Fast Mode KHÔNG tự mở Shopee: sau khi tạo link xong chỉ hiện card xác nhận.
        // Giữ nguyên đúng semantics của thẻ a target=_blank rel=noopener noreferrer:
        // không URL transformation, không tracking/sub_id, không deep-link, không mobile logic.
        openAffiliateLink(url) {
            if (!url) return;
            const a = document.createElement('a');
            a.href = url;
            a.target = '_blank';
            a.rel = 'noopener noreferrer';
            a.style.display = 'none';
            document.body.appendChild(a);
            a.click();
            a.remove();
        },

        // Click thường (chuột trái) -> đi qua openAffiliateLink() chung.
        // Giữ nguyên hành vi native cho ctrl/cmd/shift/alt-click và middle-click
        // (mở tab mới, mở cửa sổ, sao chép địa chỉ link, mở menu ngữ cảnh).
        onAddToCartClick(e) {
            if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button !== 0) return;
            e.preventDefault();
            this.openAffiliateLink(this.result?.affiliate_url);
        }
}