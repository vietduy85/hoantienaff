<div class="space-y-8">
    <div class="rounded-2xl border border-blue-200 bg-blue-50 p-4 text-sm text-blue-900">
        <p class="font-bold">💡 Một báo cáo, xem được nhiều kỳ</p>
        <p class="mt-1">Báo cáo chỉ lưu “xem gì” (thẻ nào, danh mục nào). Kỳ thời gian bạn chọn ngay ở trang kết quả, nên không phải tạo lại báo cáo mỗi tháng.</p>
    </div>

    <ol class="space-y-10">
        <x-guide-step n="1" title="Mở tab Báo cáo và bấm “Tạo báo cáo”">
            <p>Bấm <strong>Báo cáo</strong> ở menu để xem các báo cáo đã lưu, rồi bấm <strong>Tạo báo cáo</strong>.</p>
            <x-slot:shot>
                <x-guide-screen url="/thetindung/bao-cao">
                    <x-guide-cc-tabs hl="Báo cáo" active="Báo cáo" />
                    <div class="flex items-center justify-between">
                        <p class="text-sm font-extrabold text-gray-900">Báo cáo đã lưu</p>
                        <x-guide-hl n="2"><span class="inline-block rounded-lg bg-emerald-600 px-3 py-1.5 font-bold text-white">Tạo báo cáo</span></x-guide-hl>
                    </div>
                </x-guide-screen>
            </x-slot:shot>
        </x-guide-step>

        <x-guide-step n="2" title="Đặt tên, chọn kiểu báo cáo và thẻ">
            <p>Điền <strong>Tên báo cáo</strong>, chọn <strong>Báo cáo theo</strong> (thẻ hoặc danh mục) và tick các thẻ muốn đưa vào (có nút <strong>Chọn tất cả</strong>).</p>
            <p>Muốn bỏ một vài danh mục (ví dụ khoản chi không muốn tính), tick chúng ở <strong>Loại trừ các danh mục</strong>. Danh mục bị loại sẽ không nằm trong tổng chi tiêu, hoàn tiền hay tỷ lệ.</p>
            <x-slot:shot>
                <x-guide-screen url="/thetindung/bao-cao/tao">
                    <p class="font-bold">Tên báo cáo *</p>
                    <div class="rounded-lg border border-gray-300 bg-white px-2 py-1.5">Chi tiêu hằng tháng</div>
                    <p class="font-bold">Báo cáo theo *</p>
                    <div class="rounded-lg border border-gray-300 bg-white px-2 py-1.5">Thẻ ▾</div>
                    <div class="flex items-center justify-between"><p class="font-bold">Chọn thẻ</p><x-guide-hl><span class="inline-block rounded-md border border-gray-300 bg-white px-2 py-0.5 font-semibold">Chọn tất cả</span></x-guide-hl></div>
                </x-guide-screen>
            </x-slot:shot>
        </x-guide-step>

        <x-guide-step n="3" title="Lưu và chọn kỳ xem">
            <p>Bấm <strong>Lưu</strong>. Ở trang kết quả, chọn kỳ muốn xem: kỳ hiện tại, 3 hoặc 6 kỳ gần nhất, hoặc một kỳ cụ thể.</p>
            <x-slot:shot>
                <x-guide-screen url="/thetindung/bao-cao">
                    <p class="text-sm font-extrabold text-gray-900">Chi tiêu hằng tháng</p>
                    <x-guide-hl class="block"><div class="grid grid-cols-3 gap-1 rounded-lg border border-gray-200 bg-white p-1 text-center font-semibold"><span class="rounded-md bg-emerald-600 py-1 text-white">Kỳ này</span><span class="py-1">3 kỳ</span><span class="py-1">6 kỳ</span></div></x-guide-hl>
                    <div class="rounded-xl border border-gray-200 bg-white p-2.5">Tổng chi tiêu · Hoàn tiền · Tỷ lệ hoàn</div>
                </x-guide-screen>
            </x-slot:shot>
        </x-guide-step>

        <x-guide-step n="4" title="Xuất Excel">
            <p>Muốn lưu hoặc gửi cho người khác, bấm <strong>Xuất Excel</strong> ở trang kết quả của báo cáo.</p>
            <x-slot:shot>
                <x-guide-screen url="/thetindung/bao-cao">
                    <div class="flex items-center justify-between">
                        <p class="text-sm font-extrabold text-gray-900">Chi tiêu hằng tháng</p>
                        <x-guide-hl><span class="inline-block rounded-lg border border-emerald-600 px-3 py-1.5 font-bold text-emerald-700">Xuất Excel</span></x-guide-hl>
                    </div>
                </x-guide-screen>
            </x-slot:shot>
        </x-guide-step>
    </ol>
</div>
