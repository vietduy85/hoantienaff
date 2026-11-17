<div class="space-y-8">
    <div class="rounded-2xl border border-blue-200 bg-blue-50 p-4 text-sm text-blue-900">
        <p class="font-bold">💡 Nhập càng đủ, hoàn tiền càng chính xác</p>
        <p class="mt-1">Mỗi giao dịch bạn nhập sẽ được hệ thống tính hoàn tiền theo chính sách của thẻ. Bạn có thể nhập tay, hoặc để AI đọc từ ảnh chụp và giọng nói.</p>
    </div>

    <ol class="space-y-10">
        <x-guide-step n="1" title="Mở màn hình “Nhập giao dịch”">
            <p>Ở <strong>Tổng quan</strong>, bấm nút <strong>+ Nhập giao dịch</strong>. Form bung ra phủ kín màn hình để bạn nhập bằng một tay trên điện thoại.</p>
            <x-slot:shot>
                <x-guide-screen>
                    <x-guide-cc-tabs />
                    <div class="flex items-center justify-between">
                        <p class="text-sm font-extrabold text-gray-900">Tổng quan</p>
                        <x-guide-hl><span class="inline-block rounded-lg bg-emerald-600 px-3 py-1.5 font-bold text-white">+ Nhập giao dịch</span></x-guide-hl>
                    </div>
                    <div class="rounded-xl border border-gray-200 bg-white p-2.5">Cashback dự kiến kỳ này<br><span class="text-base font-extrabold text-emerald-700">0 đ</span></div>
                </x-guide-screen>
            </x-slot:shot>
        </x-guide-step>

        <x-guide-step n="2" title="Chọn cách nhập">
            <p>Bấm <strong>Nhập tay</strong> để tự điền từng ô, hoặc <strong>Nhập nhanh bằng AI</strong> để đọc từ ảnh / giọng nói.</p>
            <p class="text-gray-500">Nút AI chỉ hiện khi hệ thống đã bật tính năng này.</p>
            <x-slot:shot>
                <x-guide-screen>
                    <p class="text-sm font-extrabold text-gray-900">Nhập giao dịch</p>
                    <div class="grid grid-cols-2 gap-2">
                        <x-guide-hl n="1" class="block"><div class="rounded-lg border border-gray-300 bg-white py-2 text-center font-semibold">Nhập tay</div></x-guide-hl>
                        <x-guide-hl n="2" class="block"><div class="rounded-lg border border-gray-300 bg-white py-2 text-center font-semibold">✨ Nhập nhanh bằng AI</div></x-guide-hl>
                    </div>
                </x-guide-screen>
            </x-slot:shot>
        </x-guide-step>

        <x-guide-step n="3" title="Nhập tay: điền các ô rồi Lưu">
            <p>Điền <strong>Ngày giao dịch</strong>, <strong>Chọn thẻ</strong>, <strong>Số tiền (VNĐ)</strong> và <strong>Danh mục</strong>. <strong>Ghi chú</strong> là tuỳ chọn, chỉ để bạn đọc lại. Danh mục càng đúng thì hoàn tiền càng chính xác.</p>
            <p>Nếu giao dịch giống một giao dịch đã nhập, hệ thống sẽ cảnh báo trùng để bạn cân nhắc trước khi lưu.</p>
            <x-slot:shot>
                <x-guide-screen>
                    <div class="grid grid-cols-2 gap-2">
                        <div><p class="font-bold">Ngày giao dịch</p><div class="rounded-lg border border-gray-300 bg-white px-2 py-1.5">17/11/2026</div></div>
                        <div><p class="font-bold">Chọn thẻ</p><div class="rounded-lg border border-gray-300 bg-white px-2 py-1.5">VIB ▾</div></div>
                    </div>
                    <p class="font-bold">Số tiền (VNĐ)</p>
                    <div class="rounded-lg border border-gray-300 bg-white px-2 py-1.5">1.200.000</div>
                    <p class="font-bold">Danh mục</p>
                    <div class="rounded-lg border border-gray-300 bg-white px-2 py-1.5">Mua sắm online ▾</div>
                    <div class="pt-1 text-right"><x-guide-hl><span class="inline-block rounded-lg bg-emerald-600 px-5 py-2 font-bold text-white">Lưu</span></x-guide-hl></div>
                </x-guide-screen>
            </x-slot:shot>
        </x-guide-step>

        <x-guide-step n="4" title="Nhập nhanh bằng AI: tải ảnh hoặc nói">
            <p>Bấm <strong>Tải ảnh</strong> để chọn ảnh chụp tin nhắn biến động số dư, hóa đơn hoặc ảnh sao kê (tải được nhiều ảnh một lần). Bạn cũng có thể đọc giao dịch bằng giọng nói.</p>
            <p>AI sẽ tách thành các dòng giao dịch. Kiểm tra lại thẻ, số tiền, danh mục rồi bấm <strong>Lưu … giao dịch</strong>.</p>
            <x-slot:shot>
                <x-guide-screen>
                    <p class="font-bold text-gray-800">✨ Nhập nhanh bằng AI</p>
                    <x-guide-hl class="block"><div class="rounded-lg border-2 border-dashed border-gray-300 bg-white py-4 text-center font-semibold">📷 Tải ảnh</div></x-guide-hl>
                    <div class="rounded-lg border border-gray-200 bg-white p-2">Highlands 85.000đ · Ăn uống<br>Shopee 640.000đ · Mua sắm online</div>
                    <div class="pt-1 text-right"><x-guide-hl n="1"><span class="inline-block rounded-lg bg-emerald-600 px-4 py-2 font-bold text-white">Lưu 2 giao dịch</span></x-guide-hl></div>
                </x-guide-screen>
            </x-slot:shot>
        </x-guide-step>
    </ol>

    <div class="rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
        <p class="font-bold">Lưu ý</p>
        <ul class="mt-1 list-disc space-y-1 pl-5">
            <li>Số tiền AI đọc được chỉ là gợi ý, hãy luôn kiểm tra trước khi lưu.</li>
            <li>Giao dịch nhập ở đây dùng để tính hoàn tiền. Con số trên bảng kê của ngân hàng nhập riêng ở mục <a class="font-semibold text-blue-700 underline" href="{{ route('guide.show', 'sao-ke-the') }}">Sao kê</a>.</li>
        </ul>
    </div>
</div>
