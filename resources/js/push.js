/**
 * Bật/tắt thông báo đẩy trên thiết bị này — dùng chung cho ô "Thông báo" (menu Avatar) và dải mời
 * bật trong chuông. Cấu hình (khoá VAPID + URL) lấy từ <script id="hx-push-config"> ở layouts/navigation.
 *
 * state: loading | on | off | need-install (iPhone chưa cài app) | denied | unsupported
 */
const SW_URL = '/sw.js?v=2';

function keyBytes(base64) {
    const pad = '='.repeat((4 - (base64.length % 4)) % 4);
    const raw = atob((base64 + pad).replace(/-/g, '+').replace(/_/g, '/'));
    return Uint8Array.from([...raw].map((c) => c.charCodeAt(0)));
}

function csrf() {
    const meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? meta.content : '';
}

function post(url, body, keepalive = false) {
    return fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
        keepalive,
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf(), 'X-Requested-With': 'XMLHttpRequest' },
        body: JSON.stringify(body || {}),
    });
}

function supported() {
    return 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
}

async function registration(wait = 4000) {
    try {
        const reg = await navigator.serviceWorker.getRegistration('/');
        if (reg) return reg;
    } catch (e) { /* bỏ qua */ }
    return Promise.race([navigator.serviceWorker.ready, new Promise((r) => setTimeout(() => r(null), wait))]);
}

export function readPushConfig() {
    const el = document.getElementById('hx-push-config');
    if (!el) return null;
    try { return JSON.parse(el.textContent); } catch (e) { return null; }
}

export default function createPushStore(config) {
    return {
        config,
        state: 'loading',
        busy: false,
        message: '',
        panel: false,
        bannerHidden: false,

        get label() {
            return {
                loading: 'Đang kiểm tra…',
                on: 'Đang bật',
                off: 'Đang tắt',
                'need-install': 'Cần cài app',
                denied: 'Đã chặn',
                unsupported: 'Không hỗ trợ',
            }[this.state] || '';
        },

        async init() {
            try { this.bannerHidden = localStorage.getItem('hx-push-banner-hide') === '1'; } catch (e) { /* bỏ qua */ }
            if (!this.config || !this.config.key) { this.state = 'unsupported'; return; }

            const ios = /iPhone|iPad|iPod/.test(navigator.userAgent);
            const standalone = window.navigator.standalone === true || window.matchMedia('(display-mode: standalone)').matches;
            if (!supported()) { this.state = ios && !standalone ? 'need-install' : 'unsupported'; return; }
            if (Notification.permission === 'denied') { this.state = 'denied'; return; }

            try {
                const reg = await registration();
                const sub = reg ? await reg.pushManager.getSubscription() : null;
                this.state = sub && Notification.permission === 'granted' ? 'on' : 'off';
                // Máy đã bật: gắn lại thiết bị với tài khoản đang đăng nhập (mỗi phiên một lần).
                if (this.state === 'on' && sessionStorage.getItem('hx-push-sync') !== '1') {
                    sessionStorage.setItem('hx-push-sync', '1');
                    post(this.config.subscribe, sub.toJSON()).catch(() => {});
                }
            } catch (e) {
                this.state = 'off';
            }
        },

        async enable() {
            if (this.busy) return;
            if (this.state === 'need-install') { window.location.href = this.config.guide; return; }
            this.busy = true; this.message = '';
            try {
                const permission = await Notification.requestPermission();
                if (permission !== 'granted') {
                    this.state = permission === 'denied' ? 'denied' : 'off';
                    return;
                }
                await navigator.serviceWorker.register(SW_URL, { updateViaCache: 'none' });
                const reg = await navigator.serviceWorker.ready;
                const sub = (await reg.pushManager.getSubscription())
                    || (await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: keyBytes(this.config.key) }));
                const res = await post(this.config.subscribe, sub.toJSON());
                if (!res.ok) throw new Error('lưu thiết bị thất bại (' + res.status + ')');
                this.state = 'on';
                await this.test();
            } catch (e) {
                this.message = 'Không bật được: ' + e.message;
            } finally {
                this.busy = false;
            }
        },

        async disable() {
            if (this.busy) return;
            this.busy = true;
            try {
                const reg = await registration(1500);
                const sub = reg ? await reg.pushManager.getSubscription() : null;
                if (sub) {
                    await post(this.config.unsubscribe, { endpoint: sub.endpoint }).catch(() => {});
                    await sub.unsubscribe();
                }
                this.state = 'off';
                this.message = 'Đã tắt thông báo trên máy này.';
            } catch (e) {
                this.message = 'Không tắt được: ' + e.message;
            } finally {
                this.busy = false;
            }
        },

        async test() {
            try {
                const res = await post(this.config.test);
                const data = res.ok ? await res.json() : {};
                this.message = data.ok ? 'Đã gửi thông báo thử — kiểm tra màn hình.' : 'Gửi thử chưa thành công, thử lại sau ít phút.';
            } catch (e) {
                this.message = 'Gửi thử chưa thành công, thử lại sau ít phút.';
            }
        },

        hideBanner() {
            this.bannerHidden = true;
            try { localStorage.setItem('hx-push-banner-hide', '1'); } catch (e) { /* bỏ qua */ }
        },
    };
}

/**
 * Đăng xuất ⇒ gỡ thiết bị khỏi tài khoản (máy dùng chung không nhận thông báo của người trước).
 * Không bao giờ chặn đăng xuất: tối đa ~1,5 giây rồi vẫn gửi form.
 */
export function forgetPushOnLogout(config) {
    if (!config || !supported()) return;
    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || form.dataset.pushForgotten === '1') return;
        let path = '';
        try { path = new URL(form.action, window.location.href).pathname; } catch (e) { return; }
        if (path !== '/logout') return;

        event.preventDefault();
        form.dataset.pushForgotten = '1';
        const done = () => form.submit();
        const work = (async () => {
            const reg = await registration(800);
            const sub = reg ? await reg.pushManager.getSubscription() : null;
            if (!sub) return;
            await post(config.unsubscribe, { endpoint: sub.endpoint }, true).catch(() => {});
            await sub.unsubscribe().catch(() => {});
        })().catch(() => {});
        Promise.race([work, new Promise((r) => setTimeout(r, 1500))]).then(done, done);
    }, true);
}
