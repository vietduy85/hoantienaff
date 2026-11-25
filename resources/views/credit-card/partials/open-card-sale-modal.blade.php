{{--
    Popup "Liên hệ Sale mở thẻ" + CSS của link/thanh mở thẻ (trang Lựa chọn thẻ). Nằm TRONG state
    `cardRecommendation` (dùng `sale`, `openCard`, `saleMessage()`, `copySaleMessage()`).
    Mobile: bottom sheet; PC (≥ 900px): hộp giữa màn hình. z-index 10050 như popup Lưu ý.
--}}
@if ($openCard ?? null)
    <style>
        .oc-link{display:inline-flex;align-items:center;gap:5px;min-height:32px;margin-top:4px;font-weight:600;font-size:13px;color:#047857;text-decoration:none;white-space:nowrap}
        .oc-link:hover{color:#065F46;text-decoration:underline}
        .oc-bar{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding:14px 16px;border:1px solid #ABEFC6;border-radius:14px;background:#ECFDF3}
        .oc-bar b{display:block;font-weight:600;color:#065F46}
        .oc-bar span{display:block;font-size:13px;color:#344054}
        .oc-btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;height:44px;padding:0 18px;border:0;border-radius:12px;background:#047857;color:#fff;font-weight:600;font-size:14px;white-space:nowrap;cursor:pointer}
        .oc-btn:hover{background:#065F46}
        @media (max-width: 899px) {
            .oc-bar{position:sticky;bottom:calc(84px + env(safe-area-inset-bottom));z-index:20;flex-wrap:nowrap;background:#fff;box-shadow:0 8px 24px rgba(16,24,40,.12)}
            .oc-bar span{font-size:12px}
        }
        .oc-modal{position:fixed;inset:0;z-index:10050;display:flex;align-items:flex-end;justify-content:center;background:rgba(16,24,40,.45)}
        .oc-sheet{width:100%;max-height:90vh;overflow:auto;background:#fff;border-radius:20px 20px 0 0;padding:12px 16px calc(20px + env(safe-area-inset-bottom));display:flex;flex-direction:column;gap:12px;box-sizing:border-box}
        @media (min-width: 900px) {
            .oc-modal{align-items:center;padding:16px}
            .oc-sheet{max-width:440px;border-radius:18px;padding:18px}
        }
        .oc-opt{display:flex;align-items:center;gap:10px;min-height:48px;padding:0 12px;border:1px solid #D0D5DD;border-radius:12px;background:#fff;font-size:14px;color:#101828;cursor:pointer}
        .oc-opt.on{border-color:#047857;background:#ECFDF3;font-weight:600}
        .oc-act{display:flex;align-items:center;justify-content:center;gap:8px;height:48px;border-radius:12px;font-weight:600;text-decoration:none}
    </style>

    <div class="oc-modal" x-show="sale.open" x-cloak @click.self="sale.open = false" @keydown.escape.window="sale.open = false"
         role="dialog" aria-modal="true" aria-labelledby="oc-sale-title" data-testid="open-card-sale-modal">
        <div class="oc-sheet" x-show="openCard.sale">
            <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px">
                <div style="min-width:0">
                    <p id="oc-sale-title" style="margin:0;font-size:16px;font-weight:700;color:#101828">Liên hệ Sale mở thẻ</p>
                    <p style="margin:2px 0 0;font-size:13px;color:#475467" x-show="sale.choices.length">Bạn quan tâm thẻ nào? (chọn để báo sale)</p>
                </div>
                <button type="button" @click="sale.open = false" aria-label="Đóng"
                        style="flex:none;width:44px;height:44px;border-radius:12px;border:1px solid #E4E7EC;background:#fff;font-size:18px;color:#475467">✕</button>
            </div>

            <div style="display:flex;flex-direction:column;gap:8px" role="radiogroup" aria-label="Thẻ quan tâm">
                <template x-for="name in sale.choices" :key="name">
                    <label class="oc-opt" :class="{ on: sale.picked === name }">
                        <input type="radio" name="oc-sale-card" :value="name" x-model="sale.picked" class="border-gray-300 text-emerald-600" style="accent-color:#047857">
                        <span style="flex:1;min-width:0" x-text="name"></span>
                    </label>
                </template>
                <label class="oc-opt" :class="{ on: sale.picked === '' }">
                    <input type="radio" name="oc-sale-card" value="" x-model="sale.picked" class="border-gray-300 text-emerald-600" style="accent-color:#047857">
                    <span style="flex:1;color:#475467">Chưa chắc — cần sale tư vấn</span>
                </label>
            </div>

            <div style="display:flex;align-items:center;gap:12px;padding:12px;border:1px solid #EAECF0;border-radius:12px;background:#F9FAFB">
                <span aria-hidden="true" style="flex:none;width:40px;height:40px;border-radius:999px;background:#ECFDF3;color:#047857;display:flex;align-items:center;justify-content:center;font-weight:700"
                      x-text="(openCard.sale?.name ?? 'S').charAt(0).toUpperCase()"></span>
                <div style="min-width:0">
                    <div style="font-weight:600;color:#101828" x-text="openCard.sale?.name"></div>
                    <div style="font-size:13px;color:#475467;white-space:nowrap" x-show="openCard.sale?.phone" x-text="openCard.sale?.phone"></div>
                </div>
            </div>

            <div style="display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px">
                <a class="oc-act" x-show="openCard.sale?.tel" :href="openCard.sale?.tel" @click="copySaleMessage()"
                   style="background:#047857;color:#fff" data-testid="open-card-call">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1.9.4 1.8.7 2.7a2 2 0 0 1-.5 2.1L8 9.8a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.7.7a2 2 0 0 1 1.7 2z"/></svg>
                    Gọi điện
                </a>
                <a class="oc-act" x-show="openCard.sale?.zalo" :href="openCard.sale?.zalo" target="_blank" rel="noopener noreferrer" @click="copySaleMessage()"
                   style="background:#fff;border:1px solid #175CD3;color:#175CD3" data-testid="open-card-zalo">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
                    Nhắn Zalo
                </a>
            </div>
            <p style="margin:0;font-size:12px;color:#475467;text-align:center">
                <span x-show="! sale.copied">Bấm Nhắn Zalo sẽ tự chép câu “<span x-text="saleMessage()"></span>” để dán vào Zalo.</span>
                <span x-show="sale.copied" x-cloak style="color:#067647">Đã chép câu nhắn — dán vào Zalo để gửi sale.</span>
            </p>
        </div>
    </div>
@endif
