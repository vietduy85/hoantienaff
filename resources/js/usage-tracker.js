/**
 * Thống kê truy cập (chỉ người đã đăng nhập — layout in thẻ meta `usage-track`).
 *
 * - Bấm phần tử có `data-track="<khoá>"`, dán vào phần tử có `data-track-paste="<khoá>"`,
 *   hoặc gọi `window.htTrack('<khoá>')` từ code.
 * - Gom sự kiện, gửi MỘT request sau ~10 giây hoặc khi rời / ẩn trang (fetch keepalive),
 *   để thao tác của người dùng không phải chờ mạng và server ít request.
 * - Khoá hợp lệ khai báo ở App\Support\UsageEvents; server bỏ qua khoá lạ.
 * Lỗi mạng / hết phiên: bỏ qua lặng lẽ (chỉ là số liệu thống kê).
 */
const FLUSH_DELAY_MS = 10000;
const MAX_BATCH = 50;

const endpoint = document.querySelector('meta[name="usage-track"]')?.content;
let queue = [];
let timer = null;

function flush() {
    clearTimeout(timer);
    timer = null;
    if (!endpoint || queue.length === 0) return;

    const events = queue.splice(0, MAX_BATCH);
    const token = document.querySelector('meta[name="csrf-token"]')?.content || '';
    try {
        fetch(endpoint, {
            method: 'POST',
            keepalive: true,
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': token,
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify({ events }),
        }).catch(() => {});
    } catch (e) {}

    if (queue.length > 0) flush();
}

function track(name) {
    if (!endpoint || typeof name !== 'string' || name === '') return;
    queue.push(name);
    if (queue.length >= MAX_BATCH) flush();
    else if (!timer) timer = setTimeout(flush, FLUSH_DELAY_MS);
}

window.htTrack = track;

if (endpoint) {
    document.addEventListener('click', (e) => {
        const el = e.target instanceof Element ? e.target.closest('[data-track]') : null;
        if (el) track(el.getAttribute('data-track'));
    }, true);

    document.addEventListener('paste', (e) => {
        const el = e.target instanceof Element ? e.target.closest('[data-track-paste]') : null;
        if (el) track(el.getAttribute('data-track-paste'));
    }, true);

    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'hidden') flush();
    });
    window.addEventListener('pagehide', flush);

    // Lượt mở website: mỗi tài khoản trên một trình duyệt tối đa 1 lần/ngày (theo giờ máy người dùng).
    try {
        const user = document.querySelector('meta[name="usage-track"]')?.dataset.user || '';
        const stamp = new Date().toLocaleDateString('sv') + ':' + user;
        if (localStorage.getItem('ht_usage_visit') !== stamp) {
            localStorage.setItem('ht_usage_visit', stamp);
            track('visit');
        }
    } catch (e) {}

    const view = document.querySelector('meta[name="usage-view"]')?.content;
    if (view) track(view);
}
