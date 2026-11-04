{{--
    Màn hình nổi "Nhập giao dịch" của Tổng quan (tách nguyên khối từ index).

    Chỉ là markup: state + handler nằm trong `creditCardOverview()` của trang
    (component Blade kế thừa phạm vi Alpine của phần tử cha).

    Props: $cardOptions, $categoryOptions — shape của `x-credit-card.searchable-select`.
--}}
@props(['cardOptions', 'categoryOptions'])
{{-- ═══ MÀN HÌNH NỔI TOÀN MÀN HÌNH: Nhập giao dịch ═══
     Người dùng đang đứng ở Tổng quan bấm "+ Nhập giao dịch" ⇒ form bung ra
     phủ KÍN viewport, không phải modal hộp giữa màn hình và không nối dài
     bên dưới trang (cả hai cách đó đều làm mất ngữ cảnh hoặc nhét thêm
     khối giữa danh sách thẻ).

     Cấu trúc một hộp duy nhất: header dính đáy trên + vùng cuộn giữa +
     thanh nút dính đáy dưới. `h-[100dvh]` thay vì `h-screen` vì 100vh trên
     trình duyệt điện thoại CAO HƠN khung nhìn thật (thanh địa chỉ thu lại),
     cắt mất nút Lưu; `dvh` bám theo khung nhìn thật. `inset-0` đã giới
     hạn chiều cao rồi, `h-[100dvh]` chỉ để chắc.

     `z-[9999]` vượt `z-50` của header dính và bottom-sheet trong
     `layouts/navigation.blade.php` để trang sau không ló lên trên form.

     Escape đóng, và trong lúc mở thì khoá cuộn trang phía sau.

         CHIẾM TOÀN BỘ VIEWPORT KHẢ DỤNG:
         - `inset-0` + `h-[100dvh]` + `max-h-[100dvh]`. `dvh` là viewport
           ĐỘNG nên bám theo thanh địa chỉ/thanh dưới của Safari đang co hay
           mở; `vh` (cao hơn khung nhìn thật trên iOS) chỉ để LÀM DỰ PHÒNG cho
           Safari cũ chưa biết `dvh` — khai báo sau nên `dvh` thắng.
         - `overscroll-contain`: chặn "scroll chaining", tức không để cuộn
           tới hết vùng form rồi tiếp tục cuộn trang phía sau.
         - `bg-white` đục: không nhìn xuyên được xuống trang dưới. --}}
<div x-show="formOpen" x-cloak
     class="fixed inset-0 z-[9999] h-[100dvh] max-h-[100dvh] w-full bg-white flex flex-col overscroll-contain"
     style="height: 100vh; height: 100dvh;"
     role="dialog" aria-modal="true" aria-labelledby="tx-overlay-title"
     @keydown.escape.window="if (formOpen) closeForm()">

    {{-- Header: nút quay lại + tên màn hình. Tiêu đề ĐỊNH VỊ GIỮA khung nên nó
         luôn nằm giữa cả trên mobile lẫn desktop, bất kể nút "Quay lại" dài
         bao nhiêu — không cần ô trắng bù bề rộng (ô bù phải ghim px và sẽ
         tràn ở 390px).

         `shrink-0` giữ header KHỎI CUỘN: nó là sibling của vùng cuộn chứ
         không nằm trong đó. Cộng thêm `env(safe-area-inset-top)` để không
         bị dính vào vùng notch / thanh trạng thái trên iPhone. --}}
    <div class="shrink-0 relative flex items-center px-3 sm:px-4 pb-2.5 bg-white border-b border-gray-100"
         style="padding-top: calc(0.625rem + env(safe-area-inset-top, 0px));">
        <button type="button" @click="closeForm()"
                data-testid="close-transaction-overlay"
                class="relative z-10 shrink-0 inline-flex items-center justify-center gap-1 h-11 px-3 rounded-xl border border-gray-200 text-gray-700 text-sm font-semibold active:bg-gray-50 transition-colors">
            <span aria-hidden="true">←</span> Quay lại
        </button>
        <h2 id="tx-overlay-title"
            class="absolute left-1/2 -translate-x-1/2 max-w-[70%] text-center font-bold text-gray-800 text-base sm:text-lg leading-tight">
            Nhập giao dịch
        </h2>
    </div>

    {{-- Form giữ NGUYÊN toàn bộ field + handler cũ; chỉ đổi vỏ bọc.
         5 ô theo thứ tự đọc tự nhiên trên điện thoại: NGÀY → SỐ TIỀN →
         THẺ → DANH MỤC → GHI CHÚ. KHÔNG có ô cashback, policy, tier, cap
         hay chọn kỳ sao kê — những thứ đó hệ thống tự resolve.

         Mobile: 1 cột, mọi input cao `h-12`, nút cao `h-14` để bấm được
         bằng ngón cái; `<select>` native để hệ điều hành mở bảng chọn. --}}
    <form x-show="formOpen" x-cloak @submit.prevent="save('save_and_close')"
          class="flex-1 min-h-0 flex flex-col" novalidate
          data-testid="transaction-form">
        {{-- VÙNG DUY NHẤT CHỊU TRÁCH NHIỆM CUỘN. `flex-1 min-h-0` để nó co
             lại đúng phần còn lại giữa header và footer thay vì đẩy footer
             ra ngoài khung. `overscroll-y-contain` chặn cuộn lan sang trang
             phía sau khi đã cuộn tới đáy. --}}
        <div class="flex-1 min-h-0 overflow-y-auto overscroll-y-contain [-webkit-overflow-scrolling:touch] px-4 sm:px-6 pt-4 pb-8 space-y-4">
            <p class="text-xs text-gray-500">
                Kỳ sao kê, bậc và quy tắc hoàn tiền do hệ thống tự xử lý.
            </p>

            {{-- Lỗi chung (mạng/500). KHÔNG in exception/stack trace ra UI. --}}
            <div x-show="error" x-cloak class="rounded-xl border border-red-200 bg-red-50 px-4 py-3">
                <p class="text-sm text-red-700 break-words" x-text="error"></p>
            </div>

            {{-- Ngày giao dịch: ĐẦU TIÊN vì mọi thứ còn lại (kỳ sao kế, bậc,
                 quota) đều bám theo ngày này.
                 KHÔNG giới hạn: không `min`/`max`, không khoá theo kỳ sao kê,
                 không chặn ngày tương lai. Người dùng chọn BẤT KỲ ngày nào;
                 `StatementPeriodService::resolvePeriodForDate()` tự suy ra
                 kỳ chứa ngày đó (luồng import Excel vốn đã vậy). Mặc định
                 hôm nay chỉ là TIỆN ÍCH, không phải ràng buộc. --}}
            <div class="space-y-1.5">
                <label for="tx-transaction-date" class="block text-sm font-semibold text-gray-700">Ngày giao dịch</label>
                <input id="tx-transaction-date" type="date" required
                       x-model="form.transaction_date"
                       class="w-full h-12 rounded-xl border-gray-300 text-base px-4 shadow-sm focus:border-emerald-500 focus:ring-emerald-500">
                <p class="text-xs text-gray-500">Kỳ sao kê được tự xác định theo ngày đã chọn.</p>
                <p class="text-xs text-red-600" x-show="fieldErrors.transaction_date" x-cloak x-text="fieldErrors.transaction_date"></p>
            </div>

            {{-- Số tiền --}}
            <div class="space-y-1.5">
                <label for="tx-amount" class="block text-sm font-semibold text-gray-700">Số tiền</label>
                <x-credit-card.money-input
                    id="tx-amount"
                    expr="form.amount"
                    example="1555000"
                    required
                    class="w-full h-12 rounded-xl border-gray-300 text-base px-4 shadow-sm focus:border-emerald-500 focus:ring-emerald-500" />
                <p class="text-xs text-red-600" x-show="fieldErrors.amount" x-cloak x-text="fieldErrors.amount"></p>
            </div>

            {{-- Thẻ: chỉ thẻ CÒN DÙNG ĐƯỢC của chính user. Ngày giao dịch độc
                 lập với thẻ nên đổi thẻ KHÔNG cần chỉnh lại ngày. --}}
            <div class="space-y-1.5">
                <label for="tx-card" class="block text-sm font-semibold text-gray-700">Thẻ tín dụng</label>
                <x-credit-card.searchable-select
                    id="tx-card"
                    x-model="form.user_card_id"
                    :options="$cardOptions"
                    placeholder="— Chọn thẻ —"
                    search-placeholder="Tìm theo tên thẻ, ngân hàng, 4 số cuối…"
                    empty-text="Không tìm thấy thẻ nào khớp."
                    class="w-full" />
                <p class="text-xs text-red-600" x-show="fieldErrors.user_card_id" x-cloak x-text="fieldErrors.user_card_id"></p>
            </div>

            {{-- Danh mục: chỉ danh mục hệ thống + danh mục riêng của chính user
                 (server đã lọc `selectableBy()`; form này chỉ hiển thị lại). --}}
            <div class="space-y-1.5">
                <label for="tx-category" class="block text-sm font-semibold text-gray-700">Danh mục</label>
                <x-credit-card.searchable-select
                    id="tx-category"
                    x-model="form.category_id"
                    :options="$categoryOptions"
                    placeholder="— Chọn danh mục —"
                    search-placeholder="Tìm danh mục…"
                    empty-text="Không tìm thấy danh mục nào khớp."
                    class="w-full" />
                <p class="text-xs text-red-600" x-show="fieldErrors.category_id" x-cloak x-text="fieldErrors.category_id"></p>
            </div>

            {{-- Ghi chú: tuỳ chọn, CHỈ để ghi chú. Không dùng để xác định
                 danh mục hay tính cashback. --}}
            <div class="space-y-1.5">
                <label for="tx-note" class="block text-sm font-semibold text-gray-700">
                    Ghi chú <span class="font-normal text-gray-400">(không bắt buộc)</span>
                </label>
                <textarea id="tx-note" rows="2" maxlength="1000" x-model="form.note"
                          placeholder="Ví dụ: cà phê, xăng…"
                          class="w-full rounded-xl border-gray-300 text-base px-4 py-3 shadow-sm focus:border-emerald-500 focus:ring-emerald-500"></textarea>
            </div>
        </div>{{-- /vùng cuộn --}}

        {{-- Thanh hành động dính đáy: nút to, chạm bằng ngón cái, luôn thấy
             dù form dài đến mấy.

             `shrink-0` giữ footer KHỎI CUỘN (nó là sibling của vùng cuộn).
             Cộng `env(safe-area-inset-bottom)` để nút Lưu không bị thanh
             điều hướng dưới của Safari che — trên iPhone phần safe-area là
             khoảng trống hệ thống, đệm vào đó nút nằm cao hơn mép màn
             hình. `env(..., 0px)` để máy không có safe-area thì về 0. --}}
        {{-- Hai lối lưu: "Lưu" giữ ngày + thẻ để nhập tiếp; "Lưu và đóng"
             giữ nguyên luồng cũ. Cả hai đều qua cùng một đường (cảnh báo
             trùng + chống double-submit). --}}
        <div class="shrink-0 px-4 sm:px-6 pt-3 bg-white/95 backdrop-blur border-t border-gray-100"
             style="padding-bottom: calc(0.75rem + env(safe-area-inset-bottom, 0px));">
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                <button type="button"
                        data-testid="save-transaction-button"
                        :disabled="busy"
                        @click="save('save_and_continue')"
                        class="w-full h-14 rounded-2xl bg-emerald-500 hover:bg-emerald-600 active:bg-emerald-700 disabled:bg-emerald-300 disabled:cursor-not-allowed text-white text-base font-bold shadow-sm transition-colors">
                    <span x-show="! busy">Lưu</span>
                    <span x-show="busy" x-cloak>Đang lưu…</span>
                </button>
                <button type="submit"
                        data-testid="save-and-close-button"
                        :disabled="busy"
                        class="w-full h-14 rounded-2xl bg-white border border-emerald-500 text-emerald-600 hover:bg-emerald-50 active:bg-emerald-100 disabled:opacity-60 disabled:cursor-not-allowed text-base font-bold shadow-sm transition-colors">
                    Lưu và đóng
                </button>
            </div>
        </div>
    </form>

    {{-- Cảnh báo TRÙNG: lớp phủ trên chính overlay nhập giao dịch. Chỉ hiện
         khi server trả 409; "Vẫn lưu" gửi lại kèm token đã xác nhận. --}}
    <div x-show="duplicateOpen" x-cloak
         class="absolute inset-0 z-30 bg-black/40 flex items-end sm:items-center justify-center p-4"
         role="dialog" aria-modal="true" aria-labelledby="tx-duplicate-title">
        <div class="w-full sm:max-w-md bg-white rounded-2xl shadow-xl max-h-[80dvh] flex flex-col overflow-hidden">
            <div class="p-4 border-b border-gray-100">
                <h3 id="tx-duplicate-title" class="font-bold text-gray-800">Giao dịch có thể bị trùng</h3>
                <p class="text-xs text-gray-500 mt-1">
                    Đã có giao dịch cùng thẻ, ngày, số tiền và danh mục. Kiểm tra trước khi lưu để tránh ghi trùng.
                </p>
            </div>

            <ul class="flex-1 min-h-0 overflow-y-auto overscroll-contain p-4 space-y-2">
                <template x-for="item in duplicates" :key="item.id">
                    <li class="rounded-xl border border-amber-200 bg-amber-50 px-3 py-2">
                        <p class="text-sm font-semibold text-gray-800" x-text="duplicateSummary(item)"></p>
                        <p class="text-xs text-gray-500 mt-0.5" x-text="item.card_name"></p>
                    </li>
                </template>
            </ul>

            <div class="p-4 border-t border-gray-100 flex flex-col-reverse sm:flex-row sm:justify-end gap-2">
                <button type="button" @click="cancelDuplicate()"
                        class="w-full sm:w-auto inline-flex items-center justify-center h-12 px-4 rounded-xl bg-white border border-gray-200 text-gray-600 text-sm font-semibold">
                    Hủy bỏ
                </button>
                <button type="button" :disabled="busy" @click="confirmDuplicateSave()"
                        class="w-full sm:w-auto inline-flex items-center justify-center h-12 px-4 rounded-xl bg-amber-500 hover:bg-amber-600 disabled:bg-amber-300 disabled:cursor-not-allowed text-white text-sm font-bold">
                    <span x-show="! busy">Vẫn lưu giao dịch</span>
                    <span x-show="busy" x-cloak>Đang lưu…</span>
                </button>
            </div>
        </div>
    </div>
</div>{{-- /màn hình nổi --}}
