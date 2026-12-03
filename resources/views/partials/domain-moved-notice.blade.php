{{-- Bảng thông báo đổi tên miền: chỉ hiện cho user vừa được chuyển từ hoantien.xyz
     (cờ phiên do /chuyen-ten-mien đặt) và chưa bấm OK lần nào (cookie domain_moved_ack). --}}
@if (session(\App\Http\Middleware\RedirectToCanonicalHost::SESSION_FLAG) && ! request()->cookie(\App\Http\Middleware\RedirectToCanonicalHost::ACK_COOKIE))
    <div id="domain-moved-notice" role="dialog" aria-modal="true" aria-labelledby="domain-moved-title"
         style="position:fixed;inset:0;z-index:2147483000;display:flex;align-items:center;justify-content:center;padding:16px;background:rgba(15,23,42,.55);">
        <div style="width:100%;max-width:400px;background:#fff;border-radius:16px;padding:24px 20px 20px;box-shadow:0 20px 50px rgba(0,0,0,.25);text-align:center;font-family:inherit;color:#111827;">
            <div style="font-size:40px;line-height:1;">🎉</div>
            <h2 id="domain-moved-title" style="margin:12px 0 8px;font-size:19px;font-weight:800;">Chúng tôi đã đổi tên miền</h2>
            <p style="margin:0;font-size:15px;line-height:1.55;color:#374151;">
                <strong>HoanTien.xyz</strong> nay là <strong style="color:#079b5b;">HoanTienPro.VN</strong>.
                Tài khoản, ví và đơn hàng của bạn vẫn giữ nguyên.
            </p>
            @php($movedEmail = session(\App\Http\Middleware\RedirectToCanonicalHost::SESSION_EMAIL))
            <div style="margin:14px 0 0;padding:12px;border-radius:12px;background:#fff7ed;border:1px solid #fed7aa;font-size:14px;line-height:1.5;color:#7c2d12;text-align:left;">
                @if ($movedEmail)
                    Bạn đang dùng tài khoản Google <strong data-testid="domain-moved-email" style="white-space:nowrap;">{{ $movedEmail }}</strong>.
                    Khi đăng nhập lại, hãy chọn <strong>đúng email này</strong> để thấy số dư ví và đơn hàng cũ.
                @else
                    Khi đăng nhập Google, hãy chọn <strong>đúng Gmail bạn đã dùng trước đây</strong>. Chọn Gmail khác sẽ tạo tài khoản mới và bạn sẽ không thấy số dư cũ.
                @endif
            </div>
            <p style="margin:10px 0 0;font-size:13.5px;line-height:1.5;color:#6b7280;">
                Lần đầu vào tên miền mới, bạn đăng nhập Google lại một lần. Nếu đã cài app ra màn hình điện thoại, hãy xoá app cũ và cài lại từ hoantienpro.vn.
            </p>
            <button type="button" id="domain-moved-ok"
                    style="margin-top:18px;width:100%;border:0;border-radius:12px;padding:12px 16px;background:#079b5b;color:#fff;font-size:16px;font-weight:700;cursor:pointer;">
                OK, tôi đã hiểu
            </button>
        </div>
    </div>
    <script>
        (function () {
            var box = document.getElementById('domain-moved-notice');
            var ok = document.getElementById('domain-moved-ok');
            if (!box || !ok) return;
            ok.addEventListener('click', function () {
                document.cookie = '{{ \App\Http\Middleware\RedirectToCanonicalHost::ACK_COOKIE }}=1; max-age=31536000; path=/; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : '');
                box.remove();
            });
        })();
    </script>
@endif
