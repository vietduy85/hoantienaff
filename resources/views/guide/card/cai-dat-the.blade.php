<div class="space-y-8">
    <div class="rounded-2xl border border-blue-200 bg-blue-50 p-4 text-sm text-blue-900">
        <p class="font-bold">💡 Mọi thiết lập nằm trong nhóm “Cài đặt”</p>
        <p class="mt-1">Gồm: <strong>Quản lý thẻ</strong>, <strong>Đơn vị tiền</strong>, <strong>Chính sách hoàn tiền</strong>, <strong>Danh mục</strong> và <strong>Bật / Tắt Sổ thu chi</strong>. Cách thêm thẻ xem ở bài <a class="font-semibold text-blue-700 underline" href="{{ route('guide.show', 'quan-ly-the') }}">Thêm và quản lý thẻ</a>.</p>
    </div>

    <ol class="space-y-10">
        <x-guide-step n="1" title="Mở menu Cài đặt">
            <p>Trên máy tính, nhóm <strong>Cài đặt</strong> luôn hiện sẵn ở thanh bên. Trên điện thoại, bấm <strong>Cài đặt</strong> ở dải menu để xổ các mục.</p>
            <x-slot:shot>
                <x-guide-screen>
                    <x-guide-cc-tabs hl="Cài đặt" />
                    <div class="rounded-xl border border-gray-200 bg-white p-1">
                        <p class="px-2 py-1.5">Quản lý thẻ</p><p class="px-2 py-1.5">Đơn vị tiền</p><p class="px-2 py-1.5">Chính sách hoàn tiền</p><p class="px-2 py-1.5">Danh mục</p><p class="px-2 py-1.5">Bật / Tắt Sổ thu chi</p>
                    </div>
                </x-guide-screen>
            </x-slot:shot>
        </x-guide-step>

        <x-guide-step n="2" title="Đơn vị tiền">
            <p>Chọn cách hiển thị số tiền cho toàn module, có thể đổi <strong>Ký tự đại diện</strong>. Sau đó bấm <strong>Lưu</strong>.</p>
            <p class="text-gray-500">Dữ liệu vẫn lưu theo VND; đây chỉ là cách đọc số trên màn hình.</p>
            <x-slot:shot>
                <x-guide-screen url="/thetindung/cai-dat">
                    <p class="font-bold">Đơn vị hiển thị</p>
                    <x-guide-hl n="1" class="block"><div class="rounded-lg border border-gray-300 bg-white px-2 py-1.5">● Đồng &nbsp; ○ Nghìn đồng</div></x-guide-hl>
                    <div class="pt-1 text-right"><x-guide-hl n="2"><span class="inline-block rounded-lg bg-emerald-600 px-5 py-2 font-bold text-white">Lưu</span></x-guide-hl></div>
                </x-guide-screen>
            </x-slot:shot>
        </x-guide-step>

        <x-guide-step n="3" title="Danh mục chi tiêu của riêng bạn">
            <p>Danh mục hệ thống chỉ xem được. Muốn nhóm chi tiêu theo cách riêng, bấm <strong>+ Thêm danh mục</strong> ở phần <strong>Danh mục của tôi</strong>. Có thể gom nhiều danh mục thành <strong>combo</strong> để áp hoàn tiền cho cả nhóm.</p>
            <x-slot:shot>
                <x-guide-screen url="/thetindung/danh-muc">
                    <p class="font-bold text-gray-600">🏦 DANH MỤC HỆ THỐNG</p>
                    <div class="rounded-lg border border-gray-200 bg-white px-2 py-1.5">Ăn uống · Mua sắm online · …</div>
                    <p class="font-bold text-gray-600">👤 DANH MỤC CỦA TÔI</p>
                    <x-guide-hl><span class="inline-block rounded-lg bg-emerald-600 px-3 py-1.5 font-bold text-white">+ Thêm danh mục</span></x-guide-hl>
                </x-guide-screen>
            </x-slot:shot>
        </x-guide-step>

        <x-guide-step n="4" title="Chính sách hoàn tiền">
            <p>Mục <strong>Chính sách hoàn tiền</strong> là nơi xem và cấu hình chính sách hoàn tiền của thẻ (tỷ lệ, giới hạn, ngưỡng). Số tiền hoàn thật vẫn do hệ thống tự tính, bạn không nhập tay. Chính sách của thẻ bạn đang dùng được chọn khi <a class="font-semibold text-blue-700 underline" href="{{ route('guide.show', 'quan-ly-the') }}">thêm hoặc sửa thẻ</a>.</p>
            <x-slot:shot>
                <x-guide-screen url="/thetindung/chinh-sach">
                    <x-guide-hl class="block"><div class="rounded-xl border border-gray-200 bg-white p-2.5"><p class="font-bold text-gray-900">Chính sách hoàn tiền</p><p class="text-gray-500">Tỷ lệ hoàn · Giới hạn · Ngưỡng chi tiêu</p></div></x-guide-hl>
                </x-guide-screen>
            </x-slot:shot>
        </x-guide-step>
    </ol>
</div>
