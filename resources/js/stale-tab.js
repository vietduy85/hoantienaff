/**
 * Tab cũ tự tải lại (chỉ người đã đăng nhập — layout in thẻ meta `ui-build`).
 *
 * iOS (Chrome/Safari) giữ tab nhiều ngày và khi mở lại hiện thẳng HTML cũ, kể cả khi server gửi no-store,
 * nên người dùng có thể thấy giao diện cũ (VD giao diện 1 không có Link Facebook) mà F5 cũng không hết.
 * Trang hỏi lại server mã phiên bản hiện tại; khác mã của trang thì tải lại:
 * - khi trang được hiện lại sau khi in ra quá RESTORED_AFTER_S giây (tab khôi phục / back-forward cache);
 * - khi quay lại tab sau khi ẩn quá HIDDEN_AFTER_MS.
 * Không tải lại khi người dùng đang gõ trong ô nhập (trừ ô có `data-stale-ok`, VD ô dán link — luôn được
 * focus lại sau khi tạo link); mỗi mã mới chỉ tải lại 1 lần (tránh vòng lặp).
 */
const RESTORED_AFTER_S = 120;
const HIDDEN_AFTER_MS = 60000;
const RELOADED_KEY = 'ht_ui_build_reloaded';

// Đọc lại thẻ meta mỗi lần: module thẻ chuyển trang không tải lại (turbo-nav.js) nên <head> được thay,
// thẻ cũ không còn đúng mã/giờ của trang đang xem.
const currentMeta = () => document.querySelector('meta[name="ui-build"]') || meta;
const meta = document.querySelector('meta[name="ui-build"]');

function typing() {
    const el = document.activeElement;
    if (!el || el.hasAttribute('data-stale-ok')) return false;
    return ['INPUT', 'TEXTAREA', 'SELECT'].includes(el.tagName) || el.isContentEditable;
}

async function check() {
    if (typing()) return;
    const m = currentMeta();
    try {
        const res = await fetch(m.dataset.url, {
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-UI-Build': m.content },
        });
        if (!res.ok) return;
        const build = (await res.json())?.build;
        if (!build || build === m.content || typing()) return;
        if (sessionStorage.getItem(RELOADED_KEY) === build) return;
        sessionStorage.setItem(RELOADED_KEY, build);
        window.location.reload();
    } catch (e) {}
}

if (meta && meta.dataset.url) {
    window.addEventListener('pageshow', (e) => {
        const rendered = parseInt(currentMeta().dataset.rendered || '0', 10) || 0;
        if (e.persisted || Date.now() / 1000 - rendered > RESTORED_AFTER_S) check();
    });

    let hiddenAt = 0;
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'hidden') {
            hiddenAt = Date.now();
        } else if (hiddenAt && Date.now() - hiddenAt > HIDDEN_AFTER_MS) {
            hiddenAt = 0;
            check();
        }
    });
}
