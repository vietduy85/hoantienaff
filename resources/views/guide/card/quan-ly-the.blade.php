<div class="space-y-8">
    <div class="rounded-2xl border border-blue-200 bg-blue-50 p-4 text-sm text-blue-900">
        <p class="font-bold">💡 Làm một lần, dùng mãi</p>
        <p class="mt-1">Khai báo thẻ giúp hệ thống biết thẻ nào, chính sách hoàn tiền nào và kỳ sao kê bắt đầu từ ngày nào để tính hoàn tiền đúng kỳ. Mất khoảng 1 phút cho mỗi thẻ.</p>
    </div>

    <ol class="space-y-10">
        <x-guide-step n="1" title="Vào Cài đặt → Quản lý thẻ">
            <p>Ở menu của module Thẻ tín dụng, bấm <strong>Cài đặt</strong>, rồi chọn <strong>Quản lý thẻ</strong>.</p>
            <x-slot:shot>
                <x-guide-screen>
                    <x-guide-cc-tabs hl="Cài đặt" n="1" />
                    <div class="rounded-xl border border-gray-200 bg-white p-1">
                        <p class="px-2 py-1 text-gray-400">Cài đặt</p>
                        <p class="px-2 py-1.5"><x-guide-hl n="2"><span class="inline-block rounded-md bg-emerald-50 px-3 py-1 font-semibold text-emerald-700">Quản lý thẻ</span></x-guide-hl></p>
                        <p class="px-2 py-1.5">Đơn vị tiền</p>
                        <p class="px-2 py-1.5">Chính sách hoàn tiền</p>
                        <p class="px-2 py-1.5">Danh mục</p>
                    </div>
                </x-guide-screen>
            </x-slot:shot>
        </x-guide-step>

        <x-guide-step n="2" title="Bấm “Thêm thẻ”">
            <p>Trang <strong>Quản lý thẻ</strong> hiện danh sách thẻ bạn đã khai. Bấm <strong>Thêm thẻ</strong>, form sẽ mở ngay bên dưới danh sách.</p>
            <x-slot:shot>
                <x-guide-screen url="/thetindung/quan-ly-the">
                    <p class="text-sm font-extrabold text-gray-900">Quản lý thẻ</p>
                    <p class="text-gray-500">Thêm, sửa và chọn chính sách hoàn tiền cho từng thẻ</p>
                    <div class="rounded-xl border border-gray-200 bg-white p-2.5">Chưa có thẻ nào. Hãy thêm thẻ đầu tiên của bạn.</div>
                    <div class="pt-1"><x-guide-hl><span class="inline-block rounded-lg bg-emerald-600 px-4 py-2 font-bold text-white">+ Thêm thẻ</span></x-guide-hl></div>
                </x-guide-screen>
            </x-slot:shot>
        </x-guide-step>

        <x-guide-step n="3" title="Chọn thẻ và chính sách hoàn tiền">
            <p>Gõ tên thẻ ở ô <strong>Tìm thẻ tín dụng</strong>, rồi bấm <strong>Chọn chính sách</strong> để chọn đúng chính sách hoàn tiền của thẻ đó. Chính sách quyết định tỷ lệ hoàn, giới hạn và danh mục được hoàn.</p>
            <p>Chưa biết chính sách nào? Chọn <em>Chưa biết / Không chọn</em> và bổ sung sau.</p>
            <x-slot:shot>
                <x-guide-screen url="/thetindung/quan-ly-the">
                    <p class="font-bold text-gray-800">Tìm thẻ tín dụng</p>
                    <div class="rounded-lg border border-gray-300 bg-white px-2.5 py-2 text-gray-500">🔎 Ví dụ: VIB Online Plus…</div>
                    <p class="font-bold text-gray-800">Chọn chính sách</p>
                    <x-guide-hl class="block"><div class="rounded-lg border border-gray-300 bg-white px-2.5 py-2">Chọn chính sách ▾</div></x-guide-hl>
                </x-guide-screen>
            </x-slot:shot>
        </x-guide-step>

        <x-guide-step n="4" title="Khai kỳ sao kê rồi bấm Lưu">
            <p>Điền <strong>Ngày mở chu kỳ</strong> và <strong>Ngày thanh toán sao kê</strong> theo thẻ thật của bạn. Ô <strong>Ngày kết thúc (tự tính)</strong> do hệ thống tính, bạn không cần nhập.</p>
            <p>Có thể khai thêm <strong>Phí thường niên</strong> và <strong>Hạn mức tín dụng</strong>. Cuối cùng bấm <strong>Lưu</strong>.</p>
            <x-slot:shot>
                <x-guide-screen url="/thetindung/quan-ly-the">
                    <div class="grid grid-cols-2 gap-2">
                        <div><p class="font-bold">Ngày mở chu kỳ</p><div class="rounded-lg border border-gray-300 bg-white px-2 py-1.5">05/11/2026</div></div>
                        <div><p class="font-bold text-gray-400">Ngày kết thúc (tự tính)</p><div class="rounded-lg border border-gray-200 bg-gray-100 px-2 py-1.5 text-gray-400">04/12/2026</div></div>
                    </div>
                    <p class="font-bold">Ngày thanh toán sao kê</p>
                    <div class="rounded-lg border border-gray-300 bg-white px-2 py-1.5">25/12/2026</div>
                    <div class="pt-1 text-right"><x-guide-hl><span class="inline-block rounded-lg bg-emerald-600 px-5 py-2 font-bold text-white">Lưu</span></x-guide-hl></div>
                </x-guide-screen>
            </x-slot:shot>
        </x-guide-step>
    </ol>

    <div class="rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
        <p class="font-bold">Lưu ý</p>
        <ul class="mt-1 list-disc space-y-1 pl-5">
            <li>Khai đúng ngày kỳ sao kê để giao dịch rơi đúng kỳ và quota hoàn tiền tính đúng.</li>
            <li>Có thể sửa hoặc đổi thứ tự thẻ bất cứ lúc nào ở trang này.</li>
        </ul>
    </div>
</div>
