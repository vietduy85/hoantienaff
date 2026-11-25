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

    {{-- BỐ CỤC GỌN "MỘT MÀN HÌNH" (thiết kế 19/11/2026): AI lên đầu (Nói / Tải ảnh), rồi
         NGÀY + SỐ TIỀN một hàng, THẺ, DANH MỤC + MCC một hàng, GHI CHÚ một dòng, hai nút Lưu
         nằm ngay trong khung — điện thoại 390×844 lẫn PC đều không phải cuộn. Vùng giữa vẫn
         `overflow-y-auto` để màn hình rất thấp (hoặc khi dropdown mở) vẫn cuộn được.
         Giữ NGUYÊN mọi field id / x-model / handler / data-testid cũ. --}}
    <form x-show="formOpen" x-cloak @submit.prevent="save('save_and_close')"
          class="flex-1 min-h-0 flex flex-col bg-gray-50" novalidate
          data-testid="transaction-form">
        <div class="flex-1 min-h-0 overflow-y-auto overscroll-y-contain [-webkit-overflow-scrolling:touch] px-3 sm:px-6 py-3 sm:py-8"
             style="padding-bottom: calc(0.75rem + env(safe-area-inset-bottom, 0px));">
            <div class="mx-auto w-full max-w-2xl bg-white rounded-2xl border border-gray-100 shadow-sm p-3 sm:p-6 space-y-3 sm:space-y-4">

                {{-- Nhập nhanh bằng giọng nói / ảnh. Chỉ hiện khi server có key AI.
                     AI chỉ điền NHÁP: luôn qua màn hình xác nhận rồi mới lưu.
                     Hướng dẫn chi tiết (cách nói, số ảnh, phí AI) gập sau nút ⓘ. --}}
                <div x-show="aiEnabled" x-cloak data-testid="ai-entry" x-data="{ aiHelp: false }"
                     class="rounded-2xl bg-emerald-50 border border-emerald-100 p-2.5 sm:p-3 space-y-2">
                    <div x-show="! aiRecording && ! aiBusy" class="flex items-center gap-2">
                        <button type="button" @click="aiHelp = ! aiHelp" :aria-expanded="aiHelp.toString()"
                                class="min-w-0 flex-1 flex items-center gap-1.5 text-left min-h-11" aria-label="Nhập nhanh bằng AI — xem hướng dẫn">
                            <svg class="shrink-0 w-5 h-5 text-emerald-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 4V2M15 16v-2M8 9h2M20 9h2M17.8 11.8 19 13M17.8 6.2 19 5M3 21l9-9M12.2 6.2 11 5"/></svg>
                            <span class="font-bold text-emerald-800 text-sm sm:text-base leading-tight">Nhập nhanh bằng AI</span>
                        </button>
                        <button type="button" data-testid="ai-voice-button" @click="aiChooseVoice()"
                                class="shrink-0 h-11 px-3 sm:px-5 rounded-xl bg-white border border-emerald-300 text-emerald-700 text-sm font-bold inline-flex items-center justify-center gap-1.5 shadow-sm active:bg-emerald-50">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="2" width="6" height="12" rx="3"/><path d="M5 11a7 7 0 0 0 14 0M12 18v4"/></svg>
                            Nói
                        </button>
                        <label @click="aiGuardImage($event)" class="shrink-0 h-11 px-3 sm:px-5 rounded-xl bg-white border border-emerald-300 text-emerald-700 text-sm font-bold inline-flex items-center justify-center gap-1.5 shadow-sm active:bg-emerald-50 cursor-pointer whitespace-nowrap">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/><circle cx="12" cy="13" r="4"/></svg>
                            Tải ảnh
                            <input type="file" accept="image/*" multiple class="sr-only" data-testid="ai-image-input" @change="aiPickImage($event)">
                        </label>
                    </div>

                    <p x-show="aiHelp && ! aiRecording && ! aiBusy" x-cloak class="text-xs text-gray-600 leading-relaxed">
                        Nói tự do, có thể nhiều giao dịch ở nhiều thẻ, ví dụ: “ăn uống 300 nghìn thẻ VP Cake, siêu thị 1 triệu 2 thẻ Shinhan”.
                        Ngày chọn trước áp cho mọi giao dịch AI đọc được; thẻ chọn trước dùng cho dòng AI không nhận ra thẻ.
                        Tải được tối đa {{ \App\Http\Requests\CreditCard\ExtractTransactionsRequest::MAX_IMAGES }} ảnh một lần. Bạn sẽ xem và sửa lại trước khi lưu.
                        Phí AI (vài đồng mỗi lượt) được trừ vào ví ngay sau mỗi lượt.
                    </p>

                    <div x-show="aiRecording" x-cloak class="space-y-2" data-testid="ai-recording">
                        <p class="text-sm text-red-700 font-semibold">● Đang ghi âm <span x-text="aiClock()"></span> <span class="font-normal text-xs text-gray-500">· im lặng 5 giây là tự gửi</span></p>
                        <div class="grid grid-cols-2 gap-2">
                            <button type="button" @click="aiStopRecording()"
                                    class="h-11 rounded-xl bg-emerald-500 text-white text-sm font-bold active:bg-emerald-600">Dừng và gửi</button>
                            <button type="button" @click="aiCancelRecording()"
                                    class="h-11 rounded-xl bg-white border border-gray-300 text-gray-600 text-sm font-semibold">Hủy</button>
                        </div>
                    </div>

                    <p x-show="aiBusy" x-cloak class="text-sm text-emerald-700 font-semibold py-2">AI đang đọc, vui lòng đợi vài giây…</p>
                    <p x-show="aiError" x-cloak class="text-sm text-red-700" x-text="aiError"></p>
                </div>

                {{-- Lỗi chung (mạng/500). KHÔNG in exception/stack trace ra UI. --}}
                <div x-show="error" x-cloak class="rounded-xl border border-red-200 bg-red-50 px-3 py-2">
                    <p class="text-sm text-red-700 break-words" x-text="error"></p>
                </div>

                {{-- NGÀY + SỐ TIỀN cùng hàng. Ngày vẫn đứng TRƯỚC số tiền (mọi thứ bám theo ngày).
                     KHÔNG giới hạn ngày: không `min`/`max`; `StatementPeriodService::resolvePeriodForDate()`
                     tự suy ra kỳ chứa ngày đó. --}}
                <div class="grid grid-cols-2 gap-3">
                    <div class="min-w-0 space-y-1">
                        <label for="tx-transaction-date" class="flex items-center gap-1.5 text-sm font-semibold text-gray-700">
                            <svg class="shrink-0 w-4 h-4 text-emerald-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg>
                            Ngày giao dịch
                        </label>
                        <x-vi-date id="tx-transaction-date" required
                               model="form.transaction_date"
                               class="w-full h-12 rounded-xl border-gray-300 text-base px-3 shadow-sm focus:border-emerald-500 focus:ring-emerald-500" />
                        <p class="text-xs text-red-600" x-show="fieldErrors.transaction_date" x-cloak x-text="fieldErrors.transaction_date"></p>
                    </div>
                    <div class="min-w-0 space-y-1">
                        <label for="tx-amount" class="flex items-center gap-1.5 text-sm font-semibold text-gray-700">
                            <svg class="shrink-0 w-4 h-4 text-emerald-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><ellipse cx="9" cy="6" rx="6" ry="3"/><path d="M3 6v6c0 1.66 2.69 3 6 3s6-1.34 6-3V6M3 12v6c0 1.66 2.69 3 6 3 1.3 0 2.5-.2 3.5-.6"/><circle cx="18" cy="16" r="4"/></svg>
                            Số tiền
                        </label>
                        <x-credit-card.money-input
                            id="tx-amount"
                            expr="form.amount"
                            example="1555000"
                            required
                            class="w-full h-12 rounded-xl border-gray-300 text-base font-semibold px-3 shadow-sm focus:border-emerald-500 focus:ring-emerald-500" />
                        <p class="text-xs text-red-600" x-show="fieldErrors.amount" x-cloak x-text="fieldErrors.amount"></p>
                    </div>
                </div>

                {{-- Thẻ: chỉ thẻ CÒN DÙNG ĐƯỢC của chính user. Nút "Lưu ý" chính sách của thẻ
                     đang chọn nằm cùng hàng nhãn (tự ẩn khi thẻ không có lưu ý). --}}
                <div class="space-y-1">
                    <div class="flex items-center justify-between gap-2">
                        <label for="tx-card" class="flex items-center gap-1.5 text-sm font-semibold text-gray-700">
                            <svg class="shrink-0 w-4 h-4 text-emerald-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20M6 15h4"/></svg>
                            Thẻ tín dụng
                        </label>
                        <x-credit-card.notice-button card="form.user_card_id" />
                    </div>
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

                {{-- DANH MỤC + MCC cùng hàng. MCC tuỳ chọn: có MCC thì lúc lưu, danh mục được đổi
                     theo bảng ánh xạ MCC của chính sách thẻ (hỏi lại nếu lệch). Giải thích gập sau ⓘ. --}}
                <div class="grid grid-cols-[minmax(0,1.35fr)_minmax(0,1fr)] gap-3" x-data="{ mccHelp: false }">
                    <div class="min-w-0 space-y-1">
                        <label for="tx-category" class="flex items-center gap-1.5 text-sm font-semibold text-gray-700">
                            <svg class="shrink-0 w-4 h-4 text-emerald-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20.6 13.4 13.4 20.6a2 2 0 0 1-2.8 0L3 13V3h10l7.6 7.6a2 2 0 0 1 0 2.8z"/><circle cx="7.5" cy="7.5" r="1.5"/></svg>
                            Danh mục
                        </label>
                        <x-credit-card.searchable-select
                            id="tx-category"
                            x-model="form.category_id"
                            :options="$categoryOptions"
                            placeholder="— Chọn —"
                            search-placeholder="Tìm danh mục…"
                            empty-text="Không tìm thấy danh mục nào khớp."
                            class="w-full" />
                        <p class="text-xs text-red-600" x-show="fieldErrors.category_id" x-cloak x-text="fieldErrors.category_id"></p>
                    </div>
                    <div class="min-w-0 space-y-1">
                        <label for="tx-mcc" class="flex items-center gap-1.5 text-sm font-semibold text-gray-700">
                            <svg class="shrink-0 w-4 h-4 text-emerald-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/></svg>
                            MCC
                        </label>
                        <div class="relative">
                            <input id="tx-mcc" type="text" inputmode="numeric" maxlength="4" pattern="\d{4}"
                                   x-model="form.mcc" data-testid="tx-mcc-input"
                                   placeholder="Tuỳ chọn"
                                   class="w-full h-12 rounded-xl border-gray-300 text-base pl-3 pr-11 shadow-sm focus:border-emerald-500 focus:ring-emerald-500">
                            <button type="button" @click="mccHelp = ! mccHelp" :aria-expanded="mccHelp.toString()" aria-label="MCC là gì?"
                                    class="absolute inset-y-0 right-0 w-11 grid place-items-center text-gray-400 hover:text-emerald-600">
                                <svg class="w-5 h-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4M12 8h.01"/></svg>
                            </button>
                        </div>
                        <p class="text-xs text-red-600" x-show="fieldErrors.mcc" x-cloak x-text="fieldErrors.mcc"></p>
                    </div>
                    <p x-show="mccHelp" x-cloak class="col-span-2 -mt-1 text-xs text-gray-600 bg-gray-50 rounded-lg px-3 py-2">
                        MCC: 4 số trên sao kê/SMS (không bắt buộc). Khi lưu, hệ thống đối chiếu MCC với chính sách của thẻ và hỏi lại nếu MCC lệch danh mục.
                    </p>
                </div>

                {{-- Ghi chú: tuỳ chọn, CHỈ để ghi chú, không dùng để tính cashback. Một dòng. --}}
                <div class="space-y-1">
                    <label for="tx-note" class="flex items-center gap-1.5 text-sm font-semibold text-gray-700">
                        <svg class="shrink-0 w-4 h-4 text-emerald-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h5M14 2v6h6M20 8v3M8 13h5M8 17h3"/><path d="m18.4 14.6 2 2L15 22h-2v-2z"/></svg>
                        Ghi chú <span class="font-normal text-gray-400">(không bắt buộc)</span>
                    </label>
                    <input id="tx-note" type="text" maxlength="1000" x-model="form.note"
                           placeholder="Ví dụ: cà phê, xăng…"
                           class="w-full h-12 rounded-xl border-gray-300 text-base px-3 shadow-sm focus:border-emerald-500 focus:ring-emerald-500">
                </div>

                {{-- Hai lối lưu ngay trong khung: "Lưu và đóng" (viền) | "Lưu" (đặc, giữ ngày + thẻ
                     để nhập tiếp). Cả hai qua cùng một đường (cảnh báo trùng + chống double-submit). --}}
                <div class="grid grid-cols-2 gap-3 pt-1">
                    <button type="submit"
                            data-testid="save-and-close-button"
                            :disabled="busy"
                            class="w-full h-12 sm:h-14 rounded-2xl bg-white border-2 border-emerald-500 text-emerald-700 hover:bg-emerald-50 active:bg-emerald-100 disabled:opacity-60 disabled:cursor-not-allowed text-base font-bold transition-colors">
                        Lưu và đóng
                    </button>
                    <button type="button"
                            data-testid="save-transaction-button"
                            :disabled="busy"
                            @click="save('save_and_continue')"
                            class="w-full h-12 sm:h-14 rounded-2xl bg-emerald-500 hover:bg-emerald-600 active:bg-emerald-700 disabled:bg-emerald-300 disabled:cursor-not-allowed text-white text-base font-bold shadow-sm transition-colors">
                        <span x-show="! busy">Lưu</span>
                        <span x-show="busy" x-cloak>Đang lưu…</span>
                    </button>
                </div>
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

    {{-- Đối chiếu MCC: server trả 409 `mcc_confirm` khi MCC lệch danh mục đã chọn hoặc không
         có trong bảng ánh xạ của thẻ. Chưa lưu gì cho tới khi user chọn một nút (Đồng ý · Giữ danh mục
         bạn chọn — chỉ khi hệ thống sắp đổi danh mục · Nhập MCC khác · Bỏ trống MCC). --}}
    <div x-show="mccConfirmOpen" x-cloak data-testid="mcc-confirm-dialog"
         class="absolute inset-0 z-30 bg-black/40 flex items-end sm:items-center justify-center p-4"
         role="dialog" aria-modal="true" aria-labelledby="tx-mcc-confirm-title">
        <div class="w-full sm:max-w-md bg-white rounded-2xl shadow-xl max-h-[80dvh] flex flex-col overflow-hidden">
            <div class="p-4 space-y-3 overflow-y-auto">
                <h3 id="tx-mcc-confirm-title" class="font-bold text-gray-800"
                    x-text="mccCheck?.status === 'unmapped' ? 'MCC không có trong chính sách của thẻ' : 'Hệ thống sẽ chuyển danh mục'"></h3>
                <p class="text-sm text-gray-600" x-text="mccCheck?.message"></p>
                <div class="rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-sm space-y-1">
                    <p class="flex justify-between gap-3">
                        <span class="text-gray-500 whitespace-nowrap">MCC</span>
                        <span class="font-semibold text-gray-800" x-text="mccCheck?.mcc"></span>
                    </p>
                    <p class="flex justify-between gap-3" x-show="mccCheck?.chosen_category">
                        <span class="text-gray-500 whitespace-nowrap">Bạn chọn</span>
                        <span class="font-semibold text-gray-800 text-right" x-text="mccCheck?.chosen_category?.name"></span>
                    </p>
                    <p class="flex justify-between gap-3" x-show="mccCheck?.status !== 'unmapped' && mccCheck?.target_category">
                        <span class="text-gray-500 whitespace-nowrap">Theo ngân hàng</span>
                        <span class="font-semibold text-emerald-700 text-right" x-text="mccCheck?.target_category?.name"></span>
                    </p>
                </div>
            </div>

            <div class="p-4 border-t border-gray-100 flex flex-col gap-2">
                <button type="button" data-testid="mcc-confirm-accept" :disabled="busy" @click="mccAccept()"
                        class="w-full inline-flex items-center justify-center min-h-12 px-4 py-2 rounded-xl bg-emerald-500 hover:bg-emerald-600 disabled:bg-emerald-300 disabled:cursor-not-allowed text-white text-sm font-bold">
                    <span x-show="! busy" x-text="mccAcceptLabel()"></span>
                    <span x-show="busy" x-cloak>Đang lưu…</span>
                </button>
                <div x-show="mccCanKeep()" class="space-y-1">
                    <button type="button" data-testid="mcc-confirm-keep" :disabled="busy" @click="mccKeepChosen()"
                            class="w-full inline-flex items-center justify-center min-h-12 px-4 py-2 rounded-xl bg-white border border-gray-200 text-gray-700 text-sm font-semibold disabled:opacity-60">
                        <span x-text="'Giữ danh mục bạn chọn “' + (mccCheck?.chosen_category?.name || '') + '”'"></span>
                    </button>
                    <p class="text-xs text-amber-700 px-1">
                        Lưu ý: chương trình đang ước tính cashback theo danh mục – MCC chuẩn của thẻ nên cashback dự kiến có thể khác số ngân hàng trả thực tế.
                    </p>
                </div>
                <div class="grid grid-cols-2 gap-2">
                    <button type="button" data-testid="mcc-confirm-edit" @click="mccEdit()"
                            class="inline-flex items-center justify-center h-12 px-3 rounded-xl bg-white border border-gray-200 text-gray-700 text-sm font-semibold">
                        Nhập MCC khác
                    </button>
                    <button type="button" data-testid="mcc-confirm-clear" :disabled="busy" @click="mccClear()"
                            class="inline-flex items-center justify-center h-12 px-3 rounded-xl bg-white border border-gray-200 text-gray-700 text-sm font-semibold disabled:opacity-60">
                        Bỏ trống MCC
                    </button>
                </div>
            </div>
        </div>
    </div>

    {{-- Cảnh báo phí AI trong ngày đã vượt ngưỡng. Chỉ để người dùng cân nhắc: chọn
         "Tiếp tục" thì không hỏi lại trong ngày (server nhớ theo người dùng + ngày). --}}
    <div x-show="aiWarnOpen" x-cloak data-testid="ai-cost-warning"
         class="absolute inset-0 z-30 bg-black/40 flex items-end sm:items-center justify-center p-4"
         role="dialog" aria-modal="true" aria-labelledby="tx-ai-warn-title">
        <div class="w-full sm:max-w-md bg-white rounded-2xl shadow-xl overflow-hidden">
            <div class="p-4 space-y-2">
                <h3 id="tx-ai-warn-title" class="font-bold text-gray-800">Phí AI hôm nay đã khá nhiều</h3>
                <p class="text-sm text-gray-600">
                    Hôm nay bạn đã dùng AI hết khoảng <strong x-text="aiChargeLabel()"></strong>
                    (ngưỡng nhắc <span x-text="ccMoneyVnd(aiDaily.threshold)"></span>).
                    Phí AI được trừ vào ví ngay sau mỗi lượt. Bạn muốn tiếp tục dùng AI hay nhập tay?
                </p>
                <p class="text-xs text-gray-500">Nếu tiếp tục, hôm nay sẽ không hỏi lại.</p>
            </div>
            <div class="p-4 border-t border-gray-100 flex flex-col-reverse sm:flex-row sm:justify-end gap-2">
                <button type="button" data-testid="ai-warn-cancel" @click="aiWarnCancel()"
                        class="w-full sm:w-auto inline-flex items-center justify-center h-12 px-4 rounded-xl bg-white border border-gray-200 text-gray-600 text-sm font-semibold">Nhập tay</button>
                <button type="button" data-testid="ai-warn-continue" @click="aiWarnContinue()"
                        class="w-full sm:w-auto inline-flex items-center justify-center h-12 px-4 rounded-xl bg-emerald-500 active:bg-emerald-600 text-white text-sm font-bold">Tiếp tục dùng AI</button>
            </div>
        </div>
    </div>

    {{-- Màn hình XÁC NHẬN các giao dịch AI đọc được. Chưa lưu gì cho tới khi bấm
         "Lưu". Dòng thiếu thẻ/danh mục (AI không chắc) để trống cho người dùng chọn. --}}
    <div x-show="aiReviewOpen" x-cloak data-testid="ai-review"
         class="absolute inset-0 z-20 bg-white flex flex-col"
         role="dialog" aria-modal="true" aria-labelledby="tx-ai-title">
        <div class="shrink-0 px-4 pb-3 border-b border-gray-100"
             style="padding-top: calc(0.75rem + env(safe-area-inset-top, 0px));">
            <h3 id="tx-ai-title" class="font-bold text-gray-800">Xác nhận giao dịch AI đọc được</h3>
            <p class="text-xs text-gray-500 mt-1">AI có thể nghe/đọc sai số tiền hoặc tên thẻ. Kiểm tra từng dòng, chọn lại ô còn trống rồi lưu.</p>
            <p x-show="aiAppliedNote" x-cloak class="text-xs text-emerald-700 mt-1" x-text="aiAppliedNote" data-testid="ai-applied-note"></p>
        </div>

        <div class="flex-1 min-h-0 overflow-y-auto overscroll-y-contain px-4 py-3 space-y-3">
            <template x-for="warning in aiWarnings" :key="warning">
                <p class="text-xs text-amber-700 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2" x-text="warning"></p>
            </template>

            <template x-for="(row, index) in aiRows" :key="row.key">
                <div class="rounded-xl border p-3 space-y-2"
                     :class="{ 'border-emerald-300 bg-emerald-50': row.status === 'saved', 'border-amber-300 bg-amber-50': row.status === 'duplicate', 'border-red-300 bg-red-50': row.status === 'error', 'border-gray-200': row.status === 'draft' }"
                     data-testid="ai-row">
                    <div class="flex items-center justify-between">
                        {{-- Giờ phút đọc từ ảnh: khác giờ thì không bị coi là trùng khi lưu. --}}
                        <span class="text-xs font-semibold text-gray-500" x-text="'Giao dịch ' + (index + 1) + (row.time ? ' · ' + row.time : '')"></span>
                        <span x-show="row.status === 'saved' && ! row.skipped" class="text-xs font-bold text-emerald-700">✓ Đã lưu</span>
                        <span x-show="row.status === 'saved' && row.skipped" x-cloak class="text-xs font-bold text-gray-500" data-testid="ai-row-skipped">Đã có · bỏ qua</span>
                        <button type="button" x-show="row.status !== 'saved'" @click="aiRemoveRow(row.key)"
                                class="text-xs font-semibold text-red-600 px-2 py-1">Bỏ dòng</button>
                    </div>

                    <div class="grid grid-cols-2 gap-2">
                        <x-vi-date model="row.transaction_date" disabled="row.status === 'saved'"
                               class="w-full h-11 rounded-lg border-gray-300 text-sm px-3" aria-label="Ngày giao dịch" />
                        {{-- Số đồng nguyên: "295.747" / "295,747" đều là 295.747 đ — bỏ mọi dấu phân cách. --}}
                        <input type="text" inputmode="numeric" x-model="row.amount" :disabled="row.status === 'saved'"
                               @blur="row.amount = String(row.amount ?? '').replace(/\D/g, '')"
                               class="h-11 rounded-lg border-gray-300 text-sm px-3 text-right font-semibold" aria-label="Số tiền (VNĐ)">
                    </div>
                    <p class="text-xs text-gray-500 text-right" x-text="ccMoneyVnd(String(row.amount ?? '').replace(/\D/g, ''))"></p>

                    <select x-model="row.user_card_id" :disabled="row.status === 'saved'"
                            class="w-full h-11 rounded-lg border-gray-300 text-sm px-3"
                            :class="{ 'border-red-400': ! row.user_card_id }" aria-label="Thẻ tín dụng">
                        <option value="">— Chọn thẻ —</option>
                        <template x-for="card in cards" :key="card.id">
                            <option :value="card.id" :selected="String(card.id) === String(row.user_card_id)" x-text="cardLabel(card)"></option>
                        </template>
                    </select>

                    <select x-model="row.category_id" :disabled="row.status === 'saved'"
                            class="w-full h-11 rounded-lg border-gray-300 text-sm px-3"
                            :class="{ 'border-red-400': ! row.category_id }" aria-label="Danh mục">
                        <option value="">— Chọn danh mục —</option>
                        <template x-for="category in categories" :key="category.id">
                            <option :value="category.id" :selected="String(category.id) === String(row.category_id)" x-text="category.name"></option>
                        </template>
                    </select>

                    <p x-show="row.message" x-cloak class="text-xs text-red-700" x-text="row.message"></p>
                    <button type="button" x-show="row.status === 'duplicate'" x-cloak :disabled="aiSaving" @click="aiForceSave(row)"
                            class="w-full h-11 rounded-lg bg-amber-500 text-white text-sm font-bold disabled:bg-amber-300">Vẫn lưu giao dịch này</button>
                </div>
            </template>
        </div>

        <div class="shrink-0 px-4 pt-3 border-t border-gray-100 bg-white"
             style="padding-bottom: calc(0.75rem + env(safe-area-inset-bottom, 0px));">
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                <button type="button" data-testid="ai-save-all" :disabled="aiSaving || aiReadyCount === 0" @click="aiSaveAll()"
                        class="w-full h-14 rounded-2xl bg-emerald-500 active:bg-emerald-700 disabled:bg-emerald-300 disabled:cursor-not-allowed text-white text-base font-bold">
                    <span x-show="! aiSaving" x-text="'Lưu ' + aiReadyCount + ' giao dịch'"></span>
                    <span x-show="aiSaving" x-cloak>Đang lưu…</span>
                </button>
                <button type="button" :disabled="aiSaving" @click="aiCloseReview()"
                        class="w-full h-14 rounded-2xl bg-white border border-gray-300 text-gray-600 text-base font-semibold">Hủy, không lưu</button>
            </div>
        </div>
    </div>
</div>{{-- /màn hình nổi --}}
