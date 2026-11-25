import './bootstrap';
import './usage-tracker';
import './stale-tab';

import Alpine from 'alpinejs';
import TomSelect from 'tom-select';
import { detectInAppBrowser, detectOS, openInChrome, copyText } from './in-app-browser';
import viDate from './vi-date';
import createPushStore, { readPushConfig, forgetPushOnLogout } from './push';

window.Alpine = Alpine;
window.TomSelect = TomSelect;

// Ô ngày luôn hiện dd/mm/yyyy (xem components/vi-date.blade.php).
Alpine.data('viDate', viDate);

// "Cài ứng dụng" (PWA): Android/PC Chrome ⇒ gọi hộp cài của trình duyệt (sự kiện giữ ở components/pwa-meta);
// iPhone, trình duyệt không hỗ trợ, hoặc đang mở trong Zalo/Facebook… ⇒ mở hộp hướng dẫn (layouts/partials/pwa-install).
const pwaStandalone = window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
Alpine.store('pwa', {
    prompt: window.__pwaPrompt || null,
    installed: pwaStandalone,
    guide: false,
    os: detectOS(),
    inApp: detectInAppBrowser(),
    copied: false,
    async install() {
        if (this.prompt && !this.inApp) {
            const event = this.prompt;
            this.prompt = null; // mỗi sự kiện chỉ gọi được một lần
            try {
                await event.prompt();
                const choice = await event.userChoice;
                if (choice && choice.outcome === 'accepted') this.installed = true;
            } catch (e) {
                this.guide = true;
            }
            return;
        }
        this.guide = true;
    },
    openInChrome() {
        openInChrome(window.location.href);
    },
    copyLink() {
        copyText(window.location.href).then(() => { this.copied = true; }).catch(() => {});
    },
});
// Thông báo đẩy trên thiết bị (ô "Thông báo" trong menu Avatar + dải trong chuông) — xem ./push.js.
const pushConfig = readPushConfig();
Alpine.store('push', createPushStore(pushConfig));
forgetPushOnLogout(pushConfig);

window.addEventListener('pwa-prompt-ready', () => { Alpine.store('pwa').prompt = window.__pwaPrompt; });
window.addEventListener('appinstalled', () => {
    Alpine.store('pwa').installed = true;
    Alpine.store('pwa').prompt = null;
});

Alpine.start();

// Module Thẻ tín dụng: chuyển trang không tải lại (chỉ khi layout bật — xem resources/js/turbo-nav.js).
if (document.querySelector('meta[name="cc-fast-nav"]')) {
    import('./turbo-nav').catch(() => {});
}

if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => {
        // PWA tat (A/B test): khong register SW moi, chi unregister SW cu tren origin nay.
        if (window.__PWA_ENABLED === false) {
            navigator.serviceWorker.getRegistrations()
                .then((registrations) => {
                    registrations.forEach((registration) => {
                        const scope = registration.scope || '';
                        if (scope.indexOf(window.location.origin) === 0) {
                            registration.unregister().catch(() => {});
                        }
                    });
                })
                .catch(() => {});
            return;
        }

        // PWA bat: register nhu binh thuong.
        // ?v=: đổi URL để vượt bản sw.js cũ Cloudflare đã cache; updateViaCache 'none' để luôn lấy bản mới.
        navigator.serviceWorker.register('/sw.js?v=2', { updateViaCache: 'none' }).catch(() => {});
    });
}
