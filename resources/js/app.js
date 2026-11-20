import './bootstrap';
import './usage-tracker';
import './stale-tab';

import Alpine from 'alpinejs';
import TomSelect from 'tom-select';
import { detectInAppBrowser, detectOS, openInChrome, copyText } from './in-app-browser';

window.Alpine = Alpine;
window.TomSelect = TomSelect;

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
window.addEventListener('pwa-prompt-ready', () => { Alpine.store('pwa').prompt = window.__pwaPrompt; });
window.addEventListener('appinstalled', () => {
    Alpine.store('pwa').installed = true;
    Alpine.store('pwa').prompt = null;
});

Alpine.start();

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
