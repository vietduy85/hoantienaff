{{--
    Màn hình nổi "Nhập thu chi" của Sổ thu chi — cùng kiểu với form "Nhập giao dịch" của Tổng quan
    (toàn màn hình, header + vùng cuộn + thanh nút dính đáy), khác ở chỗ:
      - có chọn THU / CHI ở đầu form;
      - KHÔNG có ô thẻ;
      - danh mục theo loại (chi / thu).
    Vẫn có nhập nhanh bằng giọng nói / ảnh: AI chỉ điền NHÁP, luôn qua màn hình xác nhận.

    Chỉ là markup: state + handler nằm trong `cashBook()` (cash-book-js).
    Props: $expenseOptions, $incomeOptions — shape của `x-credit-card.searchable-select`.
--}}
@props(['expenseOptions', 'incomeOptions'])
<div x-show="formOpen" x-cloak
     class="fixed inset-0 z-[9999] h-[100dvh] max-h-[100dvh] w-full bg-white flex flex-col overscroll-contain"
     style="height: 100vh; height: 100dvh;"
     role="dialog" aria-modal="true" aria-labelledby="cb-overlay-title"
     @keydown.escape.window="if (formOpen) closeForm()">

    <div class="shrink-0 relative flex items-center px-3 sm:px-4 pb-2.5 bg-white border-b border-gray-100"
         style="padding-top: calc(0.625rem + env(safe-area-inset-top, 0px));">
        <button type="button" @click="closeForm()"
                data-testid="close-cash-overlay"
                class="relative z-10 shrink-0 inline-flex items-center justify-center gap-1 h-11 px-3 rounded-xl border border-gray-200 text-gray-700 text-sm font-semibold active:bg-gray-50 transition-colors">
            <span aria-hidden="true">←</span> Quay lại
        </button>
        <h2 id="cb-overlay-title"
            class="absolute left-1/2 -translate-x-1/2 max-w-[70%] text-center font-bold text-gray-800 text-base sm:text-lg leading-tight"
            x-text="editingId ? 'Sửa khoản thu chi' : 'Nhập thu chi'">Nhập thu chi</h2>
    </div>

    <form x-show="formOpen" x-cloak @submit.prevent="save('save_and_close')"
          class="flex-1 min-h-0 flex flex-col" novalidate
          data-testid="cash-form">
        <div class="flex-1 min-h-0 overflow-y-auto overscroll-y-contain [-webkit-overflow-scrolling:touch] px-4 sm:px-6 pt-4 pb-8 space-y-4">
            <p class="text-xs text-gray-500">Chỉ ghi thu chi ngoài thẻ (tiền mặt, chuyển khoản). Chi bằng thẻ tín dụng nhập ở Tổng quan.</p>

            <div x-show="error" x-cloak class="rounded-xl border border-red-200 bg-red-50 px-4 py-3">
                <p class="text-sm text-red-700 break-words" x-text="error"></p>
            </div>

            {{-- Loại: THU hay CHI. Đổi loại thì bỏ danh mục đã chọn (danh mục thu và chi khác nhau). --}}
            <div class="space-y-1.5">
                <span class="block text-sm font-semibold text-gray-700" id="cb-type-label">Loại</span>
                <div class="grid grid-cols-2 gap-2" role="radiogroup" aria-labelledby="cb-type-label">
                    <button type="button" role="radio" :aria-checked="form.type === 'expense'" @click="setType('expense')" data-testid="cash-type-expense"
                            :class="form.type === 'expense' ? 'bg-rose-500 text-white' : 'bg-gray-100 text-gray-700'"
                            class="h-12 rounded-xl text-base font-bold transition-colors">Chi</button>
                    <button type="button" role="radio" :aria-checked="form.type === 'income'" @click="setType('income')" data-testid="cash-type-income"
                            :class="form.type === 'income' ? 'bg-emerald-500 text-white' : 'bg-gray-100 text-gray-700'"
                            class="h-12 rounded-xl text-base font-bold transition-colors">Thu</button>
                </div>
            </div>

            <div class="space-y-1.5">
                <label for="cb-entry-date" class="block text-sm font-semibold text-gray-700">Ngày</label>
                <x-vi-date id="cb-entry-date" required model="form.entry_date" data-testid="cash-date"
                       class="w-full h-12 rounded-xl border-gray-300 text-base px-4 shadow-sm focus:border-emerald-500 focus:ring-emerald-500" />
                <p class="text-xs text-red-600" x-show="fieldErrors.entry_date" x-cloak x-text="fieldErrors.entry_date"></p>
            </div>

            <div class="space-y-1.5">
                <label for="cb-amount" class="block text-sm font-semibold text-gray-700">Số tiền</label>
                <x-credit-card.money-input
                    id="cb-amount"
                    expr="form.amount"
                    example="1555000"
                    required
                    data-testid="cash-amount"
                    class="w-full h-12 rounded-xl border-gray-300 text-base px-4 shadow-sm focus:border-emerald-500 focus:ring-emerald-500" />
                <p class="text-xs text-red-600" x-show="fieldErrors.amount" x-cloak x-text="fieldErrors.amount"></p>
            </div>

            {{-- Nhập nhanh bằng giọng nói / ảnh. Chỉ hiện khi server có key AI và không đang sửa một khoản. --}}
            <div x-show="aiEnabled && ! editingId" x-cloak data-testid="ai-entry"
                 class="rounded-2xl border border-emerald-200 bg-emerald-50/60 p-3 space-y-2">
                <p class="text-sm font-semibold text-emerald-800">Nhập nhanh bằng AI</p>

                <div x-show="! aiRecording && ! aiBusy" class="grid grid-cols-2 gap-2">
                    <button type="button" data-testid="ai-voice-button" @click="aiChooseVoice()"
                            class="h-12 rounded-xl bg-white border border-emerald-300 text-emerald-700 text-sm font-bold inline-flex items-center justify-center gap-2 active:bg-emerald-50">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="2" width="6" height="12" rx="3"/><path d="M5 11a7 7 0 0 0 14 0M12 18v4"/></svg>
                        Nói
                    </button>
                    <label @click="aiGuardImage($event)" class="h-12 rounded-xl bg-white border border-emerald-300 text-emerald-700 text-sm font-bold inline-flex items-center justify-center gap-2 active:bg-emerald-50 cursor-pointer">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/><circle cx="12" cy="13" r="4"/></svg>
                        Tải ảnh
                        <input type="file" accept="image/*" multiple class="sr-only" data-testid="ai-image-input" @change="aiPickImage($event)">
                    </label>
                </div>

                <div x-show="aiRecording" x-cloak class="space-y-2" data-testid="ai-recording">
                    <p class="text-sm text-red-700 font-semibold">● Đang ghi âm <span x-text="aiClock()"></span></p>
                    <p class="text-xs text-gray-500">Im lặng 5 giây là tự dừng và gửi.</p>
                    <div class="grid grid-cols-2 gap-2">
                        <button type="button" @click="aiStopRecording()"
                                class="h-12 rounded-xl bg-emerald-500 text-white text-sm font-bold active:bg-emerald-600">Dừng và gửi</button>
                        <button type="button" @click="aiCancelRecording()"
                                class="h-12 rounded-xl bg-white border border-gray-300 text-gray-600 text-sm font-semibold">Hủy</button>
                    </div>
                </div>

                <p x-show="aiBusy" x-cloak class="text-sm text-emerald-700 font-semibold">AI đang đọc, vui lòng đợi vài giây…</p>
                <p x-show="! aiRecording && ! aiBusy" class="text-xs text-gray-500">
                    Chọn trước <strong>ngày</strong> ở trên nếu muốn áp cho tất cả khoản AI đọc được (vẫn sửa được từng dòng).
                    Nói tự do, ví dụ: “hôm nay, ăn trưa 50 nghìn, nhận lương 15 triệu”. Có thể nói nhiều khoản một lần, hoặc tải một lúc nhiều ảnh sao kê / thông báo ngân hàng (tối đa {{ \App\Http\Requests\CreditCard\ExtractTransactionsRequest::MAX_IMAGES }} ảnh). Bạn sẽ xem và sửa lại trước khi lưu.
                    Phí AI (vài đồng mỗi lượt) được trừ vào ví ngay sau mỗi lượt và hiện trong lịch sử giao dịch của ví.
                </p>
                <p x-show="aiError" x-cloak class="text-sm text-red-700" x-text="aiError"></p>
            </div>

            {{-- Danh mục theo loại: hai ô cùng gắn `form.category_id`; chỉ ô của loại đang chọn hiện. --}}
            <div class="space-y-1.5">
                <label for="cb-category-expense" class="block text-sm font-semibold text-gray-700">Danh mục</label>
                <div x-show="form.type === 'expense'">
                    <x-credit-card.searchable-select
                        id="cb-category-expense"
                        x-model="form.category_id"
                        :options="$expenseOptions"
                        placeholder="— Chọn danh mục chi —"
                        search-placeholder="Tìm danh mục…"
                        empty-text="Không tìm thấy danh mục nào khớp."
                        class="w-full" />
                </div>
                <div x-show="form.type === 'income'" x-cloak>
                    <x-credit-card.searchable-select
                        id="cb-category-income"
                        x-model="form.category_id"
                        :options="$incomeOptions"
                        placeholder="— Chọn danh mục thu —"
                        search-placeholder="Tìm danh mục…"
                        empty-text="Không tìm thấy danh mục nào khớp."
                        class="w-full" />
                </div>
            </div>

            <div class="space-y-1.5">
                <label for="cb-merchant" class="block text-sm font-semibold text-gray-700">
                    <span x-text="form.type === 'income' ? 'Nguồn thu' : 'Nơi chi'">Nơi chi</span>
                    <span class="font-normal text-gray-400">(không bắt buộc)</span>
                </label>
                <input id="cb-merchant" type="text" maxlength="150" x-model="form.merchant"
                       class="w-full h-12 rounded-xl border-gray-300 text-base px-4 shadow-sm focus:border-emerald-500 focus:ring-emerald-500">
            </div>

            <div class="space-y-1.5">
                <label for="cb-note" class="block text-sm font-semibold text-gray-700">
                    Ghi chú <span class="font-normal text-gray-400">(không bắt buộc)</span>
                </label>
                <textarea id="cb-note" rows="2" maxlength="500" x-model="form.note"
                          class="w-full rounded-xl border-gray-300 text-base px-4 py-3 shadow-sm focus:border-emerald-500 focus:ring-emerald-500"></textarea>
            </div>
        </div>{{-- /vùng cuộn --}}

        <div class="shrink-0 px-4 sm:px-6 pt-3 bg-white/95 backdrop-blur border-t border-gray-100"
             style="padding-bottom: calc(0.75rem + env(safe-area-inset-bottom, 0px));">
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                <button type="button" x-show="! editingId"
                        data-testid="cash-save"
                        :disabled="busy"
                        @click="save('save_and_continue')"
                        class="w-full h-14 rounded-2xl bg-emerald-500 hover:bg-emerald-600 active:bg-emerald-700 disabled:bg-emerald-300 disabled:cursor-not-allowed text-white text-base font-bold shadow-sm transition-colors">
                    <span x-show="! busy">Lưu</span>
                    <span x-show="busy" x-cloak>Đang lưu…</span>
                </button>
                <button type="submit"
                        data-testid="cash-save-and-close"
                        :disabled="busy"
                        :class="editingId ? 'sm:col-span-2' : ''"
                        class="w-full h-14 rounded-2xl bg-white border border-emerald-500 text-emerald-600 hover:bg-emerald-50 active:bg-emerald-100 disabled:opacity-60 disabled:cursor-not-allowed text-base font-bold shadow-sm transition-colors"
                        x-text="editingId ? 'Lưu thay đổi' : 'Lưu và đóng'">Lưu và đóng</button>
            </div>
        </div>
    </form>

    {{-- Cảnh báo phí AI trong ngày đã vượt ngưỡng (chỉ để cân nhắc; "Tiếp tục" thì hôm nay không hỏi lại). --}}
    <div x-show="aiWarnOpen" x-cloak data-testid="ai-cost-warning"
         class="absolute inset-0 z-30 bg-black/40 flex items-end sm:items-center justify-center p-4"
         role="dialog" aria-modal="true" aria-labelledby="cb-ai-warn-title">
        <div class="w-full sm:max-w-md bg-white rounded-2xl shadow-xl overflow-hidden">
            <div class="p-4 space-y-2">
                <h3 id="cb-ai-warn-title" class="font-bold text-gray-800">Phí AI hôm nay đã khá nhiều</h3>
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

    {{-- Màn hình XÁC NHẬN các khoản AI đọc được. Chưa lưu gì cho tới khi bấm "Lưu". Dòng AI không
         chắc (loại / danh mục) để trống cho người dùng chọn. --}}
    <div x-show="aiReviewOpen" x-cloak data-testid="ai-review"
         class="absolute inset-0 z-20 bg-white flex flex-col"
         role="dialog" aria-modal="true" aria-labelledby="cb-ai-title">
        <div class="shrink-0 px-4 pb-3 border-b border-gray-100"
             style="padding-top: calc(0.75rem + env(safe-area-inset-top, 0px));">
            <h3 id="cb-ai-title" class="font-bold text-gray-800">Xác nhận khoản AI đọc được</h3>
            <p class="text-xs text-gray-500 mt-1">AI có thể nghe/đọc sai số tiền hoặc loại thu/chi. Kiểm tra từng dòng, chọn lại ô còn trống rồi lưu.</p>
            <p x-show="aiAppliedNote" x-cloak class="text-xs text-emerald-700 mt-1" x-text="aiAppliedNote" data-testid="ai-applied-note"></p>
        </div>

        <div class="flex-1 min-h-0 overflow-y-auto overscroll-y-contain px-4 py-3 space-y-3">
            <template x-for="warning in aiWarnings" :key="warning">
                <p class="text-xs text-amber-700 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2" x-text="warning"></p>
            </template>

            <template x-for="(row, index) in aiRows" :key="row.key">
                <div class="rounded-xl border p-3 space-y-2"
                     :class="{ 'border-emerald-300 bg-emerald-50': row.status === 'saved', 'border-red-300 bg-red-50': row.status === 'error', 'border-gray-200': row.status === 'draft' }"
                     data-testid="ai-row">
                    <div class="flex items-center justify-between">
                        <span class="text-xs font-semibold text-gray-500" x-text="'Khoản ' + (index + 1)"></span>
                        <span x-show="row.status === 'saved'" class="text-xs font-bold text-emerald-700">✓ Đã lưu</span>
                        <button type="button" x-show="row.status !== 'saved'" @click="aiRemoveRow(row.key)"
                                class="text-xs font-semibold text-red-600 px-2 py-1">Bỏ dòng</button>
                    </div>

                    <div class="grid grid-cols-2 gap-2">
                        <button type="button" :disabled="row.status === 'saved'" @click="aiSetRowType(row, 'expense')"
                                :class="row.type === 'expense' ? 'bg-rose-500 text-white' : 'bg-gray-100 text-gray-700'"
                                class="h-10 rounded-lg text-sm font-bold">Chi</button>
                        <button type="button" :disabled="row.status === 'saved'" @click="aiSetRowType(row, 'income')"
                                :class="row.type === 'income' ? 'bg-emerald-500 text-white' : 'bg-gray-100 text-gray-700'"
                                class="h-10 rounded-lg text-sm font-bold">Thu</button>
                    </div>

                    <div class="grid grid-cols-2 gap-2">
                        <x-vi-date model="row.entry_date" disabled="row.status === 'saved'"
                               class="w-full h-11 rounded-lg border-gray-300 text-sm px-3" aria-label="Ngày" />
                        {{-- Số đồng nguyên: "295.747" / "295,747" đều là 295.747 đ — bỏ mọi dấu phân cách. --}}
                        <input type="text" inputmode="numeric" x-model="row.amount" :disabled="row.status === 'saved'"
                               @blur="row.amount = String(row.amount ?? '').replace(/\D/g, '')"
                               class="h-11 rounded-lg border-gray-300 text-sm px-3 text-right font-semibold" aria-label="Số tiền (VNĐ)">
                    </div>
                    <p class="text-xs text-gray-500 text-right" x-text="ccMoneyVnd(String(row.amount ?? '').replace(/\D/g, ''))"></p>

                    <select x-model="row.category_id" :disabled="row.status === 'saved' || ! row.type"
                            class="w-full h-11 rounded-lg border-gray-300 text-sm px-3"
                            :class="{ 'border-red-400': ! row.category_id }" aria-label="Danh mục">
                        <option value="">— Chọn danh mục —</option>
                        <template x-for="category in (categories[row.type] ?? [])" :key="category.id">
                            <option :value="category.id" :selected="String(category.id) === String(row.category_id)" x-text="category.name"></option>
                        </template>
                    </select>

                    <input type="text" maxlength="150" x-model="row.merchant" :disabled="row.status === 'saved'"
                           placeholder="Nơi chi / nguồn thu (không bắt buộc)"
                           class="w-full h-11 rounded-lg border-gray-300 text-sm px-3" aria-label="Nơi chi hoặc nguồn thu">

                    <p x-show="row.message" x-cloak class="text-xs text-red-700" x-text="row.message"></p>
                </div>
            </template>
        </div>

        <div class="shrink-0 px-4 pt-3 border-t border-gray-100 bg-white"
             style="padding-bottom: calc(0.75rem + env(safe-area-inset-bottom, 0px));">
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                <button type="button" data-testid="ai-save-all" :disabled="aiSaving || aiReadyCount === 0" @click="aiSaveAll()"
                        class="w-full h-14 rounded-2xl bg-emerald-500 active:bg-emerald-700 disabled:bg-emerald-300 disabled:cursor-not-allowed text-white text-base font-bold">
                    <span x-show="! aiSaving" x-text="'Lưu ' + aiReadyCount + ' khoản'"></span>
                    <span x-show="aiSaving" x-cloak>Đang lưu…</span>
                </button>
                <button type="button" :disabled="aiSaving" @click="aiCloseReview()"
                        class="w-full h-14 rounded-2xl bg-white border border-gray-300 text-gray-600 text-base font-semibold">Hủy, không lưu</button>
            </div>
        </div>
    </div>
</div>{{-- /màn hình nổi --}}
