<div class="space-y-8">
    <div class="rounded-2xl border border-blue-200 bg-blue-50 p-4 text-sm text-blue-900">
        <p class="font-bold">💡 Sổ thu chi dành cho khoản ngoài thẻ</p>
        <p class="mt-1">Dùng để ghi các khoản thu và chi không đi qua thẻ tín dụng (tiền mặt, chuyển khoản…). Tab này mặc định ẩn, bạn bật khi cần.</p>
    </div>

    <ol class="space-y-10">
        <x-guide-step n="1" title="Bật Sổ thu chi trong Cài đặt">
            <p>Vào <strong>Cài đặt</strong> → <strong>Bật / Tắt Sổ thu chi</strong>, gạt công tắc sang bật. Tắt đi bất cứ lúc nào nếu không dùng nữa.</p>
            <x-slot:shot>
                <x-guide-screen url="/thetindung/cai-dat/so-thu-chi">
                    <p class="text-sm font-extrabold text-gray-900">Bật / Tắt Sổ thu chi</p>
                    <p class="text-gray-500">Hiện hoặc ẩn tab Sổ thu chi</p>
                    <div class="flex items-center justify-between rounded-xl border border-gray-200 bg-white p-2.5">
                        <span class="font-semibold">Bật Sổ thu chi</span>
                        <x-guide-hl><span class="relative inline-block h-5 w-9 rounded-full bg-emerald-500"><span class="absolute right-0.5 top-0.5 h-4 w-4 rounded-full bg-white"></span></span></x-guide-hl>
                    </div>
                </x-guide-screen>
            </x-slot:shot>
        </x-guide-step>

        <x-guide-step n="2" title="Mở tab Sổ thu chi">
            <p>Sau khi bật, tab <strong>Sổ thu chi</strong> xuất hiện ở menu của module. Trên điện thoại, bạn cũng thấy lối tắt ở trang Tổng quan.</p>
            <x-slot:shot>
                <x-guide-screen url="/thetindung/so-thu-chi">
                    <div class="flex gap-1 overflow-hidden">
                        <span class="rounded-full border border-gray-200 bg-white px-2 py-1 font-semibold text-gray-600">Tổng quan</span>
                        <x-guide-hl><span class="inline-block rounded-full bg-emerald-600 px-2 py-1 font-semibold text-white">Sổ thu chi</span></x-guide-hl>
                        <span class="rounded-full border border-gray-200 bg-white px-2 py-1 font-semibold text-gray-600">Sao kê</span>
                    </div>
                </x-guide-screen>
            </x-slot:shot>
        </x-guide-step>

        <x-guide-step n="3" title="Ghi một khoản thu hoặc chi">
            <p>Ở trang <strong>Sổ thu chi</strong>, bấm <strong>Nhập giao dịch</strong>. Form ở đây riêng cho khoản thu/chi, không cần chọn thẻ. Các khoản đã ghi hiện trong danh sách <strong>Các khoản trong tháng</strong>.</p>
            <x-slot:shot>
                <x-guide-screen url="/thetindung/so-thu-chi">
                    <div class="flex items-center justify-between">
                        <p class="text-sm font-extrabold text-gray-900">Sổ thu chi</p>
                        <x-guide-hl><span class="inline-block rounded-lg bg-emerald-600 px-3 py-1.5 font-bold text-white">+ Nhập giao dịch</span></x-guide-hl>
                    </div>
                    <p class="font-bold text-gray-800">Các khoản trong tháng</p>
                    <div class="rounded-xl border border-gray-200 bg-white p-2.5">Lương · +15.000.000đ<br>Tiền điện · −850.000đ</div>
                </x-guide-screen>
            </x-slot:shot>
        </x-guide-step>
    </ol>
</div>
