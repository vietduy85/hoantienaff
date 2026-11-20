{{--
    Hộp hướng dẫn "Cài ứng dụng" (PWA) — mở từ ô "Cài ứng dụng" trong menu tài khoản khi trình duyệt
    KHÔNG tự hiện được hộp cài (store `pwa` trong resources/js/app.js):
      - Đang mở trong Zalo/Facebook/Messenger/TikTok…: không cài được ⇒ mở bằng Chrome (Android) / Safari (iPhone).
      - iPhone/iPad: Chia sẻ → Thêm vào MH chính.
      - Android không có hộp cài (Samsung Internet, Cốc Cốc, Firefox… hoặc đã cài rồi): menu ⋮ → Thêm vào màn hình chính.
      - Máy tính: biểu tượng cài trên thanh địa chỉ Chrome/Edge.
    Props: $pwaAppLabel — tên app sẽ được cài (trang /thetindung cài app "Thẻ tín dụng").
--}}
<div x-data x-show="$store.pwa.guide" x-cloak style="display:none"
     class="fixed inset-0 z-[10000] flex items-end sm:items-center justify-center bg-black/40 p-0 sm:p-4"
     role="dialog" aria-modal="true" aria-labelledby="pwa-guide-title" data-testid="pwa-install-guide"
     @keydown.escape.window="$store.pwa.guide = false" @click.self="$store.pwa.guide = false">
    <div class="w-full sm:max-w-md bg-white rounded-t-2xl sm:rounded-2xl shadow-xl p-5 space-y-4"
         style="padding-bottom: calc(1.25rem + env(safe-area-inset-bottom, 0px));">
        <div class="flex items-start gap-3">
            <img src="/icon-192.png" width="48" height="48" alt="" aria-hidden="true" class="w-12 h-12 rounded-xl shrink-0">
            <div class="min-w-0 flex-1">
                <h3 id="pwa-guide-title" class="text-lg font-bold text-gray-900 leading-tight">Cài app {{ $pwaAppLabel }}</h3>
                <p class="text-sm text-gray-500 mt-0.5">Mở nhanh từ màn hình chính, toàn màn hình như ứng dụng.</p>
            </div>
            <button type="button" @click="$store.pwa.guide = false" aria-label="Đóng"
                    class="shrink-0 -mr-2 -mt-2 w-11 h-11 grid place-items-center rounded-full text-gray-400 hover:bg-gray-100">
                <svg class="w-5 h-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" aria-hidden="true"><path d="M18 6L6 18M6 6l12 12"/></svg>
            </button>
        </div>

        {{-- Trong Zalo / Facebook…: trình duyệt nhúng không cho cài app. --}}
        <template x-if="$store.pwa.inApp">
            <div class="space-y-3" data-testid="pwa-guide-inapp">
                <p class="text-sm text-gray-700">
                    Bạn đang mở trong <b x-text="$store.pwa.inApp"></b> — ứng dụng này không cho cài app.
                    Hãy mở trang bằng <b x-text="$store.pwa.os === 'ios' ? 'Safari' : 'Chrome'"></b> rồi bấm lại <b>Cài ứng dụng</b>.
                </p>
                <template x-if="$store.pwa.os === 'android'">
                    <button type="button" @click="$store.pwa.openInChrome()"
                            class="w-full h-12 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold">Mở bằng Chrome</button>
                </template>
                <template x-if="$store.pwa.os !== 'android'">
                    <div class="space-y-2">
                        <p class="text-sm text-gray-600">Bấm <b>•••</b> ở góc màn hình → <b>Mở bằng trình duyệt</b>, hoặc sao chép link rồi dán vào Safari.</p>
                        <button type="button" @click="$store.pwa.copyLink()"
                                class="w-full h-12 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold"
                                x-text="$store.pwa.copied ? 'Đã sao chép link ✓' : 'Sao chép link'"></button>
                    </div>
                </template>
            </div>
        </template>

        {{-- iPhone / iPad (Safari, hoặc Chrome trên iOS 16.4+). --}}
        <template x-if="! $store.pwa.inApp && $store.pwa.os === 'ios'">
            <ol class="space-y-2.5 text-sm text-gray-700" data-testid="pwa-guide-ios">
                <li class="flex gap-3"><span class="shrink-0 w-6 h-6 rounded-full bg-emerald-50 text-emerald-700 text-xs font-bold grid place-items-center">1</span>
                    <span>Bấm nút <b>Chia sẻ</b>
                        <svg class="inline w-4 h-4 -mt-1 text-blue-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 12v8a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-8M16 6l-4-4-4 4M12 2v13"/></svg>
                        ở thanh dưới (Safari) hoặc trên thanh địa chỉ (Chrome).</span></li>
                <li class="flex gap-3"><span class="shrink-0 w-6 h-6 rounded-full bg-emerald-50 text-emerald-700 text-xs font-bold grid place-items-center">2</span>
                    <span>Kéo xuống, chọn <b>Thêm vào MH chính</b> (Add to Home Screen).</span></li>
                <li class="flex gap-3"><span class="shrink-0 w-6 h-6 rounded-full bg-emerald-50 text-emerald-700 text-xs font-bold grid place-items-center">3</span>
                    <span>Bấm <b>Thêm</b>. Từ nay mở app bằng biểu tượng trên màn hình chính.</span></li>
            </ol>
        </template>

        {{-- Android không có hộp cài tự động. --}}
        <template x-if="! $store.pwa.inApp && $store.pwa.os === 'android'">
            <ol class="space-y-2.5 text-sm text-gray-700" data-testid="pwa-guide-android">
                <li class="flex gap-3"><span class="shrink-0 w-6 h-6 rounded-full bg-emerald-50 text-emerald-700 text-xs font-bold grid place-items-center">1</span>
                    <span>Bấm nút menu <b>⋮</b> (hoặc <b>≡</b>) ở góc trình duyệt.</span></li>
                <li class="flex gap-3"><span class="shrink-0 w-6 h-6 rounded-full bg-emerald-50 text-emerald-700 text-xs font-bold grid place-items-center">2</span>
                    <span>Chọn <b>Cài đặt ứng dụng</b> hoặc <b>Thêm vào màn hình chính</b>.</span></li>
                <li class="flex gap-3"><span class="shrink-0 w-6 h-6 rounded-full bg-emerald-50 text-emerald-700 text-xs font-bold grid place-items-center">3</span>
                    <span>Bấm <b>Cài đặt</b>. App sẽ có trong danh sách ứng dụng của máy.</span></li>
            </ol>
        </template>
        <p x-show="! $store.pwa.inApp && $store.pwa.os === 'android'" class="text-xs text-gray-500">
            Nếu không thấy mục này, có thể máy đã cài app rồi — tìm biểu tượng Hoàn Tiền trên màn hình chính. Nên dùng Chrome để cài.
        </p>

        {{-- Máy tính. --}}
        <template x-if="! $store.pwa.inApp && $store.pwa.os === 'desktop'">
            <p class="text-sm text-gray-700" data-testid="pwa-guide-desktop">
                Trên Chrome hoặc Edge: bấm biểu tượng <b>Cài đặt</b>
                <svg class="inline w-4 h-4 -mt-1" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="3" width="20" height="14" rx="2"/><path d="M12 7v6M9 10l3 3 3-3M8 21h8"/></svg>
                ở cuối thanh địa chỉ, hoặc menu <b>⋮</b> → <b>Truyền, lưu và chia sẻ</b> → <b>Cài đặt trang dưới dạng ứng dụng</b>.
            </p>
        </template>
    </div>
</div>
