<div class="space-y-8">
    <div class="rounded-2xl border border-blue-200 bg-blue-50 p-4 text-sm text-blue-900">
        <p class="font-bold">💡 Sao kê khác với giao dịch</p>
        <p class="mt-1"><strong>Giao dịch</strong> là thứ bạn nhập để hệ thống tính hoàn tiền. <strong>Sao kê</strong> là con số bạn đọc trên bảng kê của ngân hàng (dư nợ, hạn thanh toán). Nhập sao kê <strong>không làm thay đổi</strong> số tiền hoàn.</p>
    </div>

    <ol class="space-y-10">
        <x-guide-step n="1" title="Mở tab Sao kê">
            <p>Bấm <strong>Sao kê</strong> ở menu. Đầu trang là các số tổng hợp và phần nhắc thanh toán; bên dưới là danh sách sao kê của từng thẻ, kể cả thẻ chưa có sao kê (vẫn hiện kỳ và hạn thanh toán để bạn biết đang nợ kỳ nào).</p>
            <x-slot:shot>
                <x-guide-screen url="/thetindung/sao-ke">
                    <x-guide-cc-tabs hl="Sao kê" active="Sao kê" />
                    <p class="text-sm font-extrabold text-gray-900">Sao kê</p>
                    <div class="rounded-xl border border-gray-200 bg-white p-2.5">VIB Online Plus · Kỳ 05/11 – 04/12<br><span class="text-gray-500">Hạn thanh toán 25/12</span></div>
                </x-guide-screen>
            </x-slot:shot>
        </x-guide-step>

        <x-guide-step n="2" title="Nhập dư nợ theo bảng kê ngân hàng">
            <p>Ở dòng của thẻ, bấm <strong>Nhập sao kê</strong> và gõ số dư nợ đúng như trên bảng kê. Số liệu được lưu ngay khi bạn đổi sang ô khác, không cần bấm thêm nút.</p>
            <p>Ô <strong>dư nợ</strong> luôn là con số hệ thống tính lại và trả về, nên nếu bạn thấy khác với số vừa gõ, hãy kiểm tra lại các ô đã nhập của kỳ đó.</p>
            <x-slot:shot>
                <x-guide-screen url="/thetindung/sao-ke">
                    <div class="rounded-xl border border-gray-200 bg-white p-2.5 space-y-2">
                        <p class="font-bold text-gray-900">VIB Online Plus</p>
                        <p class="text-gray-500">Kỳ 05/11 – 04/12</p>
                        <x-guide-hl><span class="inline-block rounded-lg border border-emerald-600 px-3 py-1.5 font-bold text-emerald-700">Nhập sao kê</span></x-guide-hl>
                    </div>
                </x-guide-screen>
            </x-slot:shot>
        </x-guide-step>

        <x-guide-step n="3" title="Bật nhắc thanh toán">
            <p>Khối <strong>nhắc thanh toán</strong> ở đầu trang có số ngày nhắc trước hạn và một công tắc. Công tắc chỉ tắt nhắc <em>trước</em> hạn; cảnh báo khi đã đến hạn hoặc quá hạn vẫn hiện để bạn không quên.</p>
            <x-slot:shot>
                <x-guide-screen url="/thetindung/sao-ke">
                    <div class="flex items-center justify-between rounded-xl border border-gray-200 bg-white p-2.5">
                        <div><p class="font-bold text-gray-900">Nhắc thanh toán</p><p class="text-gray-500">Nhắc trước hạn 3 ngày</p></div>
                        <x-guide-hl><span class="relative inline-block h-5 w-9 rounded-full bg-emerald-500"><span class="absolute right-0.5 top-0.5 h-4 w-4 rounded-full bg-white"></span></span></x-guide-hl>
                    </div>
                </x-guide-screen>
            </x-slot:shot>
        </x-guide-step>

        <x-guide-step n="4" title="Theo dõi phí thường niên">
            <p>Cuối trang là mục <strong>Phí thường niên các thẻ</strong>, hiện phí đã khai và ngày tính phí tiếp theo. Khai phí ở <a class="font-semibold text-blue-700 underline" href="{{ route('guide.show', 'quan-ly-the') }}">Quản lý thẻ</a>.</p>
            <x-slot:shot>
                <x-guide-screen url="/thetindung/sao-ke">
                    <x-guide-hl class="block"><div class="rounded-xl border border-gray-200 bg-white p-2.5"><p class="font-bold text-gray-900">Phí thường niên các thẻ</p><p class="text-gray-500">VIB Online Plus · 500.000đ · tính tiếp 05/03/2027</p></div></x-guide-hl>
                </x-guide-screen>
            </x-slot:shot>
        </x-guide-step>
    </ol>
</div>
