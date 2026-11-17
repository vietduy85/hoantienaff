{{--
    Popup "Lưu ý" của chính sách hoàn tiền — DÙNG CHUNG cho các trang thẻ tín dụng.

    Nạp sẵn bảng `id thẻ → {title, notice}` của user đang đăng nhập
    (`PolicyNoticeService`) vào `window.ccCardNotices`, kèm hai hàm toàn cục:
      - `ccHasNotice(cardId)`  thẻ có lưu ý không (để ẩn/hiện nút);
      - `ccShowNotice(cardId)` mở popup.
    Nút cam: `<x-credit-card.notice-button card="<biểu thức JS ra id thẻ>" />`.

    z-index 10050: phải NỔI TRÊN form nhập giao dịch toàn màn hình (`z-[9999]`, xem
    transaction-form) — thấp hơn thì popup mở nhưng bị form che (lỗi trên mobile).
--}}
@once
    @php
        $ccNotices = auth()->check()
            ? app(\App\Services\CreditCard\PolicyNoticeService::class)->forUser((int) auth()->id())
            : [];
    @endphp
    <script>
        window.ccCardNotices = @js((object) $ccNotices);

        function ccHasNotice(cardId) {
            return cardId !== null && cardId !== undefined && cardId !== ''
                && Boolean(window.ccCardNotices?.[String(cardId)]);
        }

        function ccShowNotice(cardId) {
            const item = window.ccCardNotices?.[String(cardId)];
            if (!item) return;

            window.dispatchEvent(new CustomEvent('cc-notice', { detail: item }));
        }
    </script>

    <div x-data="{ open: false, title: '', notice: '' }"
         @cc-notice.window="open = true; title = $event.detail.title; notice = $event.detail.notice"
         @keydown.escape.window="open = false"
         x-show="open" x-cloak
         data-testid="policy-notice-modal"
         style="position:fixed;inset:0;z-index:10050;display:flex;align-items:center;justify-content:center;padding:16px;background:rgba(15,23,42,.45)"
         @click.self="open = false"
         role="dialog" aria-modal="true" aria-labelledby="cc-notice-title">
        <div style="width:100%;max-width:520px;max-height:80vh;overflow:auto;background:#fff;border-radius:18px;box-shadow:0 20px 50px rgba(0,0,0,.25);padding:18px 18px 16px">
            <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:12px">
                <div style="min-width:0">
                    <p style="margin:0;font-size:12px;font-weight:800;letter-spacing:.04em;text-transform:uppercase;color:#ea580c">📌 Lưu ý chính sách hoàn tiền</p>
                    <h3 id="cc-notice-title" style="margin:4px 0 0;font-size:15px;font-weight:700;color:#111827;word-break:break-word" x-text="title"></h3>
                </div>
                <button type="button" @click="open = false" aria-label="Đóng"
                        style="flex-shrink:0;width:36px;height:36px;border-radius:10px;border:1px solid #e5e7eb;background:#fff;font-size:18px;line-height:1;color:#6b7280">✕</button>
            </div>
            <p style="margin:12px 0 0;white-space:pre-line;font-size:14px;line-height:1.55;color:#374151;word-break:break-word" x-text="notice"></p>
            <button type="button" @click="open = false"
                    style="margin-top:16px;width:100%;height:44px;border-radius:12px;border:0;background:#f97316;color:#fff;font-size:15px;font-weight:700">
                Đã hiểu
            </button>
        </div>
    </div>
@endonce
