{{-- ═══ LƯU Ý CHO NGƯỜI DÙNG ═══ (dùng chung trang Xem + Chỉnh sửa)
     Hai trường thuộc TEMPLATE (không tạo version mới): hiện ở cuối khối
     "Chính sách hoàn tiền" khi người dùng tạo/sửa thẻ và chọn chính sách này.
     Lưu qua PATCH metadata (`SystemPolicyApiController::update`) rồi reload — độc
     lập với nút "Lưu lại"/"Lưu phiên bản mới" của editor.

     Tham số: $template (presenter), $canManage (bool). --}}
<div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-4 sm:p-5 space-y-4"
     data-testid="policy-user-notice-card"
     x-data="{
         notice: @js($template['user_notice'] ?? null),
         hint: @js($template['option_hint'] ?? null),
         busy: false,
         error: '',
         async save() {
             this.busy = true;
             this.error = '';
             try {
                 const response = await fetch(@js(route('admin.credit-card-policies.api.update', $template['id'])), {
                     method: 'PATCH',
                     headers: {
                         'Content-Type': 'application/json',
                         'Accept': 'application/json',
                         'X-Requested-With': 'XMLHttpRequest',
                         'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content ?? '',
                     },
                     body: JSON.stringify({ user_notice: this.notice, option_hint: this.hint }),
                 });
                 if (!response.ok) {
                     const payload = await response.json().catch(() => ({}));
                     this.error = payload.message || `Lưu thất bại (${response.status}).`;
                     return;
                 }
                 window.location.reload();
             } catch (e) {
                 this.error = 'Không kết nối được máy chủ.';
             } finally {
                 this.busy = false;
             }
         },
     }">
    <div>
        <h3 class="font-semibold text-gray-800">📌 Lưu ý cho người dùng</h3>
        <p class="text-xs text-gray-500 mt-0.5">Hiện ở cuối phần "Chính sách hoàn tiền" khi người dùng tạo/sửa thẻ và chọn chính sách này. Lưu riêng bằng nút bên dưới, không tạo phiên bản mới.</p>
    </div>

    <div class="space-y-1.5">
        <label for="policy-user-notice" class="block text-sm font-semibold text-gray-700">Lưu ý</label>
        <p class="text-xs text-gray-500">Loại trừ MCC, loại trừ danh mục/sàn, nhóm xét theo MCC, điều kiện đặc biệt…</p>
        @if ($canManage)
            <textarea id="policy-user-notice" rows="5" maxlength="3000" x-model="notice"
                      data-testid="policy-user-notice-input"
                      class="w-full rounded-xl border-gray-300 text-sm px-3 py-2 shadow-sm focus:border-emerald-500 focus:ring-emerald-500"></textarea>
        @else
            <p class="whitespace-pre-line text-sm text-gray-700">{{ $template['user_notice'] ?? null ?: '—' }}</p>
        @endif
    </div>

    <div class="space-y-1.5">
        <label for="policy-option-hint" class="block text-sm font-semibold text-gray-700">Danh mục tuỳ chọn</label>
        <p class="text-xs text-gray-500">Chỉ điền khi thẻ cho chủ thẻ tự chọn nhóm ưu đãi (vd. Cake, VPBank Flex). Có nội dung ⇒ người dùng được nhắc chỉnh lại danh mục.</p>
        @if ($canManage)
            <textarea id="policy-option-hint" rows="3" maxlength="1000" x-model="hint"
                      data-testid="policy-option-hint-input"
                      class="w-full rounded-xl border-gray-300 text-sm px-3 py-2 shadow-sm focus:border-emerald-500 focus:ring-emerald-500"></textarea>
        @else
            <p class="whitespace-pre-line text-sm text-gray-700">{{ $template['option_hint'] ?? null ?: '—' }}</p>
        @endif
    </div>

    @if ($canManage)
        <div class="flex items-center gap-3">
            <button type="button" @click="save()" :disabled="busy"
                    class="px-4 py-2 bg-emerald-500 hover:bg-emerald-600 disabled:opacity-50 text-white text-sm font-medium rounded-xl transition-colors">
                Lưu lưu ý
            </button>
            <p class="text-xs text-rose-600" x-show="error" x-text="error"></p>
        </div>
    @endif
</div>

{{-- ═══ CHU KỲ TÍNH HOÀN TIỀN ═══ Chỉ admin đổi; người dùng chỉ xem nhãn trên thẻ.
     Chỉ ảnh hưởng số HIỂN THỊ (Cashback dự kiến, quota, chi tiêu tháng này, gợi ý thẻ) của
     mọi thẻ đang dùng chính sách này — snapshot engine vẫn tính theo kỳ sao kê. --}}
@if ($template['is_system'] ?? false)
    @php $isCalendar = ($template['cashback_cycle'] ?? 'statement') === 'calendar_month'; @endphp
    <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-4 sm:p-5 space-y-3"
         data-testid="policy-cashback-cycle-card"
         x-data="{
             busy: false,
             error: '',
             async setCycle(cycle) {
                 this.busy = true;
                 this.error = '';
                 try {
                     const response = await fetch(@js(route('admin.credit-card-policies.api.update', $template['id'])), {
                         method: 'PATCH',
                         headers: {
                             'Content-Type': 'application/json',
                             'Accept': 'application/json',
                             'X-Requested-With': 'XMLHttpRequest',
                             'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content ?? '',
                         },
                         body: JSON.stringify({ cashback_cycle: cycle }),
                     });
                     if (!response.ok) {
                         const payload = await response.json().catch(() => ({}));
                         this.error = payload.message || `Lưu thất bại (${response.status}).`;
                         return;
                     }
                     window.location.reload();
                 } catch (e) {
                     this.error = 'Không kết nối được máy chủ.';
                 } finally {
                     this.busy = false;
                 }
             },
         }">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div class="min-w-0">
                <h3 class="font-semibold text-gray-800">Chu kỳ tính hoàn tiền</h3>
                <p class="text-xs text-gray-500 mt-0.5">Áp cho mọi thẻ đang dùng chính sách này. Người dùng chỉ xem, không đổi được.</p>
            </div>
            <span data-testid="policy-cashback-cycle-current"
                  @class(['inline-flex items-center px-2.5 py-1 rounded-full text-xs font-semibold whitespace-nowrap',
                          'bg-violet-50 text-violet-700' => $isCalendar,
                          'bg-gray-100 text-gray-700' => ! $isCalendar])>
                {{ $isCalendar ? 'Theo tháng dương lịch' : 'Theo kỳ sao kê' }}
            </span>
        </div>
        <p class="text-sm text-gray-600">
            @if ($isCalendar)
                Cashback dự kiến, quota và chi tiêu tối thiểu tính trên giao dịch từ ngày 01 đến cuối tháng. Kỳ sao kê và hạn thanh toán vẫn theo ngày sao kê của thẻ.
            @else
                Cashback dự kiến, quota và chi tiêu tối thiểu tính theo kỳ sao kê của từng thẻ.
            @endif
        </p>
        @if ($canManage)
            <div class="flex flex-wrap items-center gap-3">
                <button type="button" data-testid="policy-cashback-cycle-toggle" :disabled="busy"
                        @click="setCycle(@js($isCalendar ? 'statement' : 'calendar_month'))"
                        class="min-h-[44px] px-4 py-2 border border-gray-300 hover:bg-gray-50 disabled:opacity-50 text-gray-800 text-sm font-medium rounded-xl transition-colors">
                    {{ $isCalendar ? 'Chuyển về theo kỳ sao kê' : 'Chuyển sang tính theo tháng dương lịch' }}
                </button>
                <p class="text-xs text-rose-600" x-show="error" x-text="error"></p>
            </div>
        @endif
    </div>
@endif
