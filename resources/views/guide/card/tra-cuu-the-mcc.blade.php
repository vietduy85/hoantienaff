<div class="space-y-8">
    <div class="rounded-2xl border border-blue-200 bg-blue-50 p-4 text-sm text-blue-900">
        <p class="font-bold">💡 Chỉ tra cứu, không thay đổi dữ liệu</p>
        <p class="mt-1">Tab <strong>Tra cứu</strong> giúp bạn biết thẻ nào đang được hoàn tiền và còn bao nhiêu quota. MCC (Merchant Category Code) là mã 4 chữ số ngân hàng gán cho nơi bạn quẹt thẻ, quyết định giao dịch có được hoàn hay không.</p>
    </div>

    <ol class="space-y-10">
        <x-guide-step n="1" title="Mở tab Tra cứu">
            <p>Bấm <strong>Tra cứu</strong> ở menu. Trang có ba cách tra: <strong>Tra cứu danh mục</strong>, <strong>Tra cứu MCC</strong> và <strong>Tra cứu thẻ</strong>.</p>
            <x-slot:shot>
                <x-guide-screen url="/thetindung/tra-cuu">
                    <x-guide-cc-tabs hl="Tra cứu" active="Tra cứu" />
                    <p class="text-sm font-extrabold text-gray-900">Tra cứu ưu đãi &amp; MCC</p>
                    <div class="grid grid-cols-3 gap-1.5 text-center font-semibold">
                        <span class="rounded-lg bg-emerald-600 py-1.5 text-white">Danh mục</span><span class="rounded-lg border border-gray-200 bg-white py-1.5">MCC</span><span class="rounded-lg border border-gray-200 bg-white py-1.5">Thẻ</span>
                    </div>
                </x-guide-screen>
            </x-slot:shot>
        </x-guide-step>

        <x-guide-step n="2" title="Tra cứu danh mục: thẻ nào hoàn cao?">
            <p>Chọn một danh mục (ví dụ Ăn uống) để xem các thẻ hoàn tiền cho danh mục đó. Hợp khi bạn sắp chi một khoản và muốn chọn thẻ tốt nhất.</p>
            <x-slot:shot>
                <x-guide-screen url="/thetindung/tra-cuu">
                    <x-guide-hl class="block"><div class="rounded-lg border border-gray-300 bg-white px-2 py-1.5">Chọn danh mục ▾</div></x-guide-hl>
                    <div class="rounded-xl border border-gray-200 bg-white p-2.5">Thẻ A · hoàn 5%<br>Thẻ B · hoàn 3%</div>
                </x-guide-screen>
            </x-slot:shot>
        </x-guide-step>

        <x-guide-step n="3" title="Tra cứu MCC: nhập mã 4 chữ số">
            <p>Nhập mã MCC (4 ký tự) để xem mô tả và các chính sách thẻ liên quan. Mã MCC thường có trên tin nhắn giao dịch hoặc hỏi nơi bán.</p>
            <x-slot:shot>
                <x-guide-screen url="/thetindung/tra-cuu/mcc">
                    <p class="font-bold">Nhập mã MCC</p>
                    <x-guide-hl class="block"><div class="rounded-lg border border-gray-300 bg-white px-2 py-1.5">5812</div></x-guide-hl>
                    <div class="rounded-xl border border-gray-200 bg-white p-2.5">5812 · Nhà hàng, quán ăn</div>
                </x-guide-screen>
            </x-slot:shot>
        </x-guide-step>

        <x-guide-step n="4" title="Tra cứu thẻ: xem chính sách chi tiết">
            <p>Gõ tên thẻ vào ô <strong>Tìm theo tên thẻ</strong> rồi chọn để xem tóm tắt chính sách, các bậc hoàn tiền và danh sách MCC được hoàn.</p>
            <x-slot:shot>
                <x-guide-screen url="/thetindung/tra-cuu/chinh-sach">
                    <x-guide-hl class="block"><div class="rounded-lg border border-gray-300 bg-white px-2 py-1.5 text-gray-500">🔎 Tìm theo tên thẻ…</div></x-guide-hl>
                    <div class="rounded-xl border border-gray-200 bg-white p-2.5">VIB Online Plus · Chi tiêu tối thiểu …</div>
                </x-guide-screen>
            </x-slot:shot>
        </x-guide-step>
    </ol>
</div>
