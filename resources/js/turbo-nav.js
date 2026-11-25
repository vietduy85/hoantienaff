/**
 * Chuyển trang KHÔNG tải lại (Turbo Drive) — CHỈ giữa các trang HTML của module Thẻ tín dụng.
 *
 * Bật khi layout in thẻ meta `cc-fast-nav` (config('credit_card.fast_nav'): off | admin | all).
 * Bấm link ⇒ Turbo lấy HTML trang mới rồi thay <body>; CSS/JS, Alpine và store giữ nguyên nên không
 * phải tải + chạy lại toàn bộ bundle. Rê chuột lên link ⇒ tải trước (Turbo prefetch).
 *
 * Giới hạn có chủ đích:
 * - Link ra ngoài module, API JSON, tải file (xuất Excel, tài liệu) ⇒ để trình duyệt tải bình thường.
 * - Form KHÔNG đi qua Turbo (gửi/redirect như cũ).
 * - Không giữ ảnh chụp trang để quay lại (turbo-cache-control no-cache): ảnh chụp chứa DOM Alpine đã
 *   dựng, dựng lại lên đó sẽ nhân đôi danh sách. Nút Back ⇒ lấy lại trang từ máy chủ.
 *
 * Script viết trong trang chạy lại ở MỖI lần đổi trang ⇒ phải an toàn khi chạy nhiều lần (không gắn
 * sự kiện window/document trùng; component Alpine dọn timer trong destroy()).
 */
import * as Turbo from '@hotwired/turbo';

// Các trang HTML của module (routes/web.php, nhóm `credit-cards.`). Đường khác ⇒ tải lại bình thường.
const MODULE_PAGE = /^\/thetindung(?:\/(?:quan-ly-the|danh-muc(?:\/tu-khoa)?|so-thu-chi|cai-dat(?:\/so-thu-chi)?|bao-cao(?:\/tao|\/\d+(?:\/sua)?)?|so-sanh|tra-cuu|chinh-sach|sao-ke|the\/\d+\/giao-dich))?\/?$/;

function isModulePage(url) {
    try {
        const u = new URL(url, window.location.href);
        return u.origin === window.location.origin && MODULE_PAGE.test(u.pathname);
    } catch (e) {
        return false;
    }
}

Turbo.config.forms.mode = 'off';
// Thanh tiến trình hiện sớm (mặc định 0,5 giây) để bấm là thấy phản hồi ngay.
Turbo.config.drive.progressBarDelay = 120;

// Link ngoài module: trả cú bấm cho trình duyệt (tải trang bình thường), không tải trước.
// Link trong menu module: tô sáng mục vừa bấm ngay, không đợi trang mới về.
document.addEventListener('turbo:click', (event) => {
    if (!isModulePage(event.detail.url)) {
        event.preventDefault();
        return;
    }
    const link = event.target instanceof Element ? event.target.closest('a[href]') : null;
    const nav = link ? link.closest('nav[aria-label="Menu module Thẻ tín dụng"]') : null;
    if (nav) {
        nav.querySelectorAll('[aria-current="page"]').forEach((a) => a.removeAttribute('aria-current'));
        link.setAttribute('aria-current', 'page');
    }
});
document.addEventListener('turbo:before-prefetch', (event) => {
    if (!isModulePage(event.target.href)) event.preventDefault();
});
// Lối khác (VD Turbo.visit, nút Back về trang ngoài module): tải lại hẳn.
document.addEventListener('turbo:before-visit', (event) => {
    if (!isModulePage(event.detail.url)) {
        event.preventDefault();
        window.location.href = event.detail.url;
    }
});

// Request tải trước: thêm header `Purpose: prefetch` để Laravel KHÔNG ghi nó thành "trang trước"
// trong phiên (Request::prefetch()) — nếu không, redirect()->back() sau lỗi nhập liệu có thể quay
// về trang chỉ được rê chuột qua.
document.addEventListener('turbo:before-fetch-request', (event) => {
    const headers = event.detail.fetchOptions.headers;
    if (headers && headers['X-Sec-Purpose'] === 'prefetch') headers['Purpose'] = 'prefetch';
});

// Thống kê lượt xem trang (usage-tracker.js ghi lượt của lần tải đầu): ghi thêm mỗi lần đổi trang.
let visiting = false;
document.addEventListener('turbo:visit', () => { visiting = true; });
document.addEventListener('turbo:load', () => {
    // Trang mới tắt chế độ này (đổi cấu hình) ⇒ từ đây bấm link là tải lại bình thường.
    if (!document.querySelector('meta[name="cc-fast-nav"]')) Turbo.session.drive = false;
    if (!visiting) return;
    visiting = false;
    const view = document.querySelector('meta[name="usage-view"]')?.content;
    if (view && typeof window.htTrack === 'function') window.htTrack(view);
});
