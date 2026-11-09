{{-- /thetindung/cai-dat/so-thu-chi — Bật / tắt Sổ thu chi (menu riêng trong Cài đặt). --}}
<x-credit-card.layout
    title="Bật / Tắt Sổ thu chi"
    subtitle="Hiện hoặc ẩn tab Sổ thu chi"
    active="cash-book-settings">

    {{-- Công tắc bật tab. Chọn là lưu ngay, rồi tải lại để tab hiện/ẩn ngay. --}}
    <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-5 space-y-3" data-testid="cash-book-setting"
         x-data="{
            enabled: @js($cashBookEnabled),
            saving: false,
            error: null,
            toggle() {
                if (this.saving) return;
                this.saving = true;
                this.error = null;
                fetch('{{ route('credit-cards.api.settings.cash-book.update') }}', {
                    method: 'PATCH',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=\'csrf-token\']')?.getAttribute('content') },
                    body: JSON.stringify({ enabled: ! this.enabled }),
                })
                    .then(async (response) => {
                        const payload = await response.json().catch(() => null);
                        if (!response.ok || !payload?.data) { this.error = 'Không lưu được. Vui lòng thử lại.'; return; }
                        this.enabled = payload.data.cash_book_enabled;
                        window.location.reload();
                    })
                    .catch(() => { this.error = 'Không lưu được. Vui lòng thử lại.'; })
                    .finally(() => { this.saving = false; });
            },
         }">
        @if (session('status'))
            <p class="rounded-xl bg-amber-50 border border-amber-200 px-3 py-2 text-sm text-amber-800" role="status">{{ session('status') }}</p>
        @endif
        <div class="flex items-start justify-between gap-4">
            <div>
                <h4 class="font-semibold text-gray-800 text-sm">Bật / Tắt Sổ thu chi</h4>
                <p class="text-sm text-gray-500">Ghi thu chi ngoài thẻ (tiền mặt, chuyển khoản). Bật để hiện tab "Sổ thu chi" sau Tổng quan; tắt thì tab ẩn đi, dữ liệu đã ghi vẫn được giữ.</p>
            </div>
            <button type="button" role="switch" :aria-checked="enabled ? 'true' : 'false'" aria-label="Bật Sổ thu chi"
                    data-testid="cash-book-toggle" @click="toggle()" :disabled="saving"
                    :class="enabled ? 'bg-emerald-500' : 'bg-gray-300'"
                    class="relative inline-flex h-7 w-12 shrink-0 items-center rounded-full transition disabled:opacity-50">
                <span :class="enabled ? 'translate-x-6' : 'translate-x-1'" class="inline-block h-5 w-5 transform rounded-full bg-white transition"></span>
            </button>
        </div>
        <p class="text-xs text-red-600" x-show="error" x-cloak x-text="error"></p>
    </div>

</x-credit-card.layout>
