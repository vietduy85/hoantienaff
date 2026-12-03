<div class="space-y-8">
    <div class="rounded-2xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-900">
        <p class="font-bold">💡 Hai khoản hoàn tiền độc lập, nhận cả hai</p>
        <p class="mt-1"><strong>Hoàn Tiền AFF</strong> hoàn lại một phần hoa hồng khi bạn mua qua link của HoanTienPro.VN. <strong>Thẻ tín dụng</strong> hoàn tiền theo chính sách của ngân hàng khi bạn thanh toán. Mua hàng online bằng đúng cách, bạn có thể nhận cả hai cho cùng một đơn.</p>
    </div>

    <ol class="space-y-10">
        <x-guide-step n="1" title="Tạo link hoàn tiền cho sản phẩm">
            <p>Copy link sản phẩm trên Shopee, Lazada, TikTok… rồi dán vào ô <strong>Tạo Link Hoàn Tiền</strong> ở trang chủ HoanTienPro.VN và bấm tạo link.</p>
            <x-slot:shot>
                <x-guide-screen url="/dashboard">
                    <p class="text-sm font-extrabold text-gray-900">Tạo Link Hoàn Tiền</p>
                    <div class="rounded-lg border border-gray-300 bg-white px-2 py-1.5 text-gray-400">Dán link sản phẩm vào đây…</div>
                    <x-guide-hl><span class="inline-block rounded-lg bg-emerald-600 px-3 py-1.5 font-bold text-white">Tạo link</span></x-guide-hl>
                </x-guide-screen>
            </x-slot:shot>
        </x-guide-step>

        <x-guide-step n="2" title="Chọn thẻ hoàn tiền tốt nhất cho khoản này">
            <p>Trước khi thanh toán, vào module Thẻ tín dụng, mở <strong>Lựa chọn thẻ</strong> → <strong>Gợi ý thẻ</strong>, chọn danh mục chi tiêu (ví dụ mua sắm online) để biết thẻ nào của bạn hoàn nhiều nhất.</p>
            <x-slot:shot>
                <x-guide-screen url="/thetindung/lua-chon-the">
                    <x-guide-cc-tabs hl="Lựa chọn thẻ" active="Lựa chọn thẻ" />
                    <div class="grid grid-cols-2 gap-1.5 text-center font-semibold">
                        <x-guide-hl class="block"><span class="block rounded-lg bg-emerald-600 py-1.5 text-white">Gợi ý thẻ</span></x-guide-hl>
                        <span class="rounded-lg border border-gray-200 bg-white py-1.5">Tối ưu bộ thẻ</span>
                    </div>
                </x-guide-screen>
            </x-slot:shot>
        </x-guide-step>

        <x-guide-step n="3" title="Mở link đã tạo và thanh toán bằng thẻ đó">
            <p>Mở link hoàn tiền ở bước 1 trong trình duyệt, đặt hàng như bình thường và chọn thanh toán bằng thẻ đã chọn ở bước 2. Đăng nhập đúng tài khoản và <strong>không sửa link</strong>, nếu không đơn có thể không được ghi nhận.</p>
            <p class="text-xs text-gray-500">Thẻ có hoàn hay không còn tùy điều kiện của ngân hàng (loại giao dịch, hạn mức hoàn). Hãy xem chính sách thẻ ở tab <strong>Tra cứu</strong>.</p>
            <x-slot:shot>
                <x-guide-screen url="">
                    <p class="text-sm font-extrabold text-gray-900">Thanh toán</p>
                    <x-guide-hl class="block"><div class="rounded-lg border border-gray-300 bg-white px-2 py-1.5">💳 Thẻ tín dụng/ghi nợ ▾</div></x-guide-hl>
                    <div class="rounded-xl border border-gray-200 bg-white p-2.5">Mở bằng link hoàn tiền của HoanTienPro.VN</div>
                </x-guide-screen>
            </x-slot:shot>
        </x-guide-step>

        <x-guide-step n="4" title="Theo dõi cả hai khoản hoàn tiền">
            <p>Khoản hoàn từ link: xem ở <strong>Tra cứu đơn hàng</strong> và <strong>Ví tiền</strong> trên HoanTienPro.VN, thời gian hoàn có thể từ 1–30 ngày tùy chính sách. Khoản hoàn từ thẻ: nhập giao dịch vào module Thẻ tín dụng để hệ thống tính hoàn tiền theo từng kỳ sao kê.</p>
            <x-slot:shot>
                <x-guide-screen url="/orders">
                    <p class="text-sm font-extrabold text-gray-900">Tra cứu đơn hàng</p>
                    <div class="rounded-xl border border-gray-200 bg-white p-2.5">Đơn Shopee · Đang chờ hoàn<br>Đơn Lazada · Đã hoàn</div>
                    <div class="flex gap-1.5">
                        <x-guide-hl><span class="inline-block rounded-lg bg-white px-3 py-1.5 font-semibold text-gray-700 ring-1 ring-gray-200">Ví tiền</span></x-guide-hl>
                    </div>
                </x-guide-screen>
            </x-slot:shot>
        </x-guide-step>
    </ol>
</div>
