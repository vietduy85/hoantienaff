<div class="space-y-8">
    <div class="rounded-2xl border border-blue-200 bg-blue-50 p-4 text-sm text-blue-900">
        <p class="font-bold">💡 Hai cách chọn thẻ</p>
        <p class="mt-1"><strong>Gợi ý thẻ</strong>: cho một khoản chi cụ thể. <strong>Tối ưu bộ thẻ</strong>: cho cả tháng chi tiêu trên nhiều danh mục. Cả hai chỉ để tham khảo, <strong>không ghi</strong> giao dịch hay sao kê nào vào tài khoản của bạn.</p>
    </div>

    <ol class="space-y-10">
        <x-guide-step n="1" title="Mở tab “Lựa chọn thẻ”">
            <p>Bấm <strong>Lựa chọn thẻ</strong> ở menu. Trang có hai chế độ ở đầu: <strong>Gợi ý thẻ</strong> và <strong>Tối ưu bộ thẻ</strong>.</p>
            <x-slot:shot>
                <x-guide-screen url="/thetindung/so-sanh">
                    <x-guide-cc-tabs hl="Lựa chọn thẻ" active="Lựa chọn thẻ" />
                    <p class="text-sm font-extrabold text-gray-900">Lựa chọn thẻ</p>
                    <p class="text-gray-500">Nhập nhu cầu chi tiêu để biết thẻ nào hoàn tiền nhiều nhất</p>
                </x-guide-screen>
            </x-slot:shot>
        </x-guide-step>

        <x-guide-step n="2" title="Gợi ý thẻ: nhập một khoản chi">
            <p>Ở chế độ <strong>Gợi ý thẻ</strong>, chọn <strong>Danh mục chi tiêu</strong> và nhập số tiền. Kết quả tự tính lại mỗi khi bạn đổi danh mục hoặc số tiền.</p>
            <p>Bạn sẽ thấy hai nhóm: <strong>Thẻ của tôi</strong> và <strong>Thẻ trên thị trường</strong>, để so sánh thẻ đang có với thẻ mới đáng mở.</p>
            <x-slot:shot>
                <x-guide-screen url="/thetindung/so-sanh">
                    <div class="grid grid-cols-2 gap-1.5 text-center font-semibold">
                        <x-guide-hl n="1" class="block"><div class="rounded-lg bg-emerald-600 py-2 text-white">Gợi ý thẻ</div></x-guide-hl>
                        <div class="rounded-lg border border-gray-200 bg-white py-2">Tối ưu bộ thẻ</div>
                    </div>
                    <p class="font-bold">Danh mục chi tiêu</p>
                    <x-guide-hl n="2" class="block"><div class="rounded-lg border border-gray-300 bg-white px-2 py-1.5">Mua sắm online ▾</div></x-guide-hl>
                    <div class="rounded-xl border border-gray-200 bg-white p-2.5">Thẻ của tôi · Thẻ trên thị trường</div>
                </x-guide-screen>
            </x-slot:shot>
        </x-guide-step>

        <x-guide-step n="3" title="Tối ưu bộ thẻ: nhập chi tiêu cả tháng">
            <p>Bấm <strong>Tối ưu bộ thẻ</strong>, nhập chi tiêu theo từng <strong>danh mục</strong> trong một tháng (thêm nhiều dòng). Hệ thống đề xuất tối đa 3 phương án phân bổ chi tiêu giữa các thẻ để hoàn tiền cao nhất.</p>
            <x-slot:shot>
                <x-guide-screen url="/thetindung/so-sanh">
                    <div class="grid grid-cols-2 gap-1.5 text-center font-semibold">
                        <div class="rounded-lg border border-gray-200 bg-white py-2">Gợi ý thẻ</div>
                        <x-guide-hl class="block"><div class="rounded-lg bg-emerald-600 py-2 text-white">Tối ưu bộ thẻ</div></x-guide-hl>
                    </div>
                    <div class="rounded-xl border border-gray-200 bg-white p-2.5 space-y-1">
                        <p>Ăn uống · 3.000.000đ</p><p>Mua sắm online · 5.000.000đ</p><p>Di chuyển · 1.000.000đ</p>
                    </div>
                </x-guide-screen>
            </x-slot:shot>
        </x-guide-step>

        <x-guide-step n="4" title="Lưu bộ chi tiêu để dùng lại">
            <p>Bộ chi tiêu có thể lưu theo tài khoản và dùng chung với <a class="font-semibold text-blue-700 underline" href="{{ route('guide.show', 'bao-cao-chi-tieu') }}">Báo cáo</a>, nên bạn không phải nhập lại.</p>
            <x-slot:shot>
                <x-guide-screen url="/thetindung/so-sanh">
                    <x-guide-hl class="block"><div class="rounded-lg border border-emerald-600 py-2 text-center font-bold text-emerald-700">Lưu thành bộ mới</div></x-guide-hl>
                </x-guide-screen>
            </x-slot:shot>
        </x-guide-step>
    </ol>
</div>
