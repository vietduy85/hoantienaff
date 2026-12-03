{{--
    Hướng dẫn "Cài đặt App ra màn hình" (PWA) — iPhone / Android / Máy tính.
    Tab tự chọn theo máy đang xem ($store.pwa.os ở resources/js/app.js). Nút "Cài ngay" dùng cùng
    luồng với ô "Cài ứng dụng" trong menu Avatar (layouts/partials/pwa-install).
    Ảnh minh họa dựng bằng HTML; khoanh đỏ = chỗ cần bấm.
--}}
@php
    $shareIcon = '<svg class="inline h-4 w-4 -mt-0.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 12v8a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-8M16 6l-4-4-4 4M12 2v13"/></svg>';
    $installIcon = '<svg class="inline h-4 w-4 -mt-0.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="3" width="20" height="14" rx="2"/><path d="M12 7v6M9 10l3 3 3-3M8 21h8"/></svg>';
    $appIcon = fn (string $size = 'h-11 w-11') => '<img src="/icon-192.png" alt="" aria-hidden="true" class="'.$size.' rounded-xl shadow-sm">';
@endphp
<div class="space-y-8"
     x-data="{ os: ['ios', 'android', 'desktop'].includes($store.pwa?.os) ? $store.pwa.os : 'ios' }">

    {{-- Lợi ích --}}
    <div class="rounded-2xl border border-sky-200 bg-sky-50 p-4 text-sm text-sky-900">
        <p class="font-bold">📲 Vì sao nên cài?</p>
        <ul class="mt-1 list-disc space-y-0.5 pl-5">
            <li>Mở HoanTienPro.VN bằng <strong>một chạm</strong> từ màn hình chính, không phải gõ địa chỉ.</li>
            <li>Hiện <strong>toàn màn hình</strong> như ứng dụng thật, không có thanh trình duyệt.</li>
            <li>Không tốn dung lượng như tải app từ kho ứng dụng, luôn là bản mới nhất.</li>
        </ul>
    </div>

    {{-- Cách nhanh: nút cài ngay (Android / máy tính hiện hộp cài của trình duyệt; còn lại mở hướng dẫn ngắn). --}}
    @if (config('pwa.enabled'))
        <div class="flex flex-col gap-3 rounded-2xl border border-emerald-200 bg-white p-4 shadow-sm sm:flex-row sm:items-center" data-testid="guide-install-now">
            {!! $appIcon('h-12 w-12 shrink-0') !!}
            <div class="min-w-0 flex-1 text-sm text-gray-700">
                <p class="font-bold text-gray-900">Cách nhanh nhất</p>
                <p x-show="! $store.pwa.installed">Bấm <strong>Cài ngay</strong>, hoặc mở menu <strong>Avatar</strong> (ảnh đại diện góc trên) → <strong>Cài ứng dụng</strong>. Nếu không hiện hộp cài, làm theo các bước bên dưới.</p>
                <p x-show="$store.pwa.installed" x-cloak class="font-semibold text-emerald-700">Bạn đang mở từ app đã cài ✓</p>
            </div>
            <button type="button" x-show="! $store.pwa.installed" @click="$store.pwa.install()"
                    class="h-12 shrink-0 rounded-xl bg-emerald-600 px-5 font-bold text-white hover:bg-emerald-700">Cài ngay</button>
        </div>
    @endif

    {{-- Đang mở trong Zalo / Facebook…: không cài được. --}}
    <div x-show="$store.pwa?.inApp" x-cloak class="rounded-2xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900">
        <p class="font-bold">⚠ Bạn đang mở trong <span x-text="$store.pwa?.inApp"></span></p>
        <p class="mt-1">Ứng dụng này không cho cài app. Bấm <strong>•••</strong> ở góc màn hình → <strong>Mở bằng trình duyệt</strong> (Safari trên iPhone, Chrome trên Android) rồi làm lại.</p>
    </div>

    {{-- Chọn thiết bị --}}
    <div>
        <p class="text-sm font-semibold text-gray-700">Chọn thiết bị của bạn</p>
        <div class="mt-2 grid grid-cols-3 gap-2" role="tablist" aria-label="Thiết bị" data-testid="install-os-tabs">
            @foreach (['ios' => ['iPhone / iPad', '🍎'], 'android' => ['Android', '🤖'], 'desktop' => ['Máy tính', '💻']] as $key => [$label, $emoji])
                <button type="button" role="tab" @click="os = '{{ $key }}'" :aria-selected="os === '{{ $key }}'"
                        :class="os === '{{ $key }}' ? 'bg-sky-600 text-white border-sky-600 shadow' : 'bg-white text-gray-700 border-gray-200 hover:border-gray-300'"
                        class="flex h-14 flex-col items-center justify-center rounded-xl border text-sm font-bold transition sm:flex-row sm:gap-2">
                    <span aria-hidden="true">{{ $emoji }}</span><span>{{ $label }}</span>
                </button>
            @endforeach
        </div>
    </div>

    {{-- ===================== iPhone / iPad ===================== --}}
    <section x-show="os === 'ios'" data-testid="install-guide-ios" class="space-y-6">
        <p class="rounded-xl bg-gray-50 p-3 text-sm text-gray-600">Dùng <strong>Safari</strong> (khuyên dùng). Chrome trên iPhone (iOS 16.4 trở lên) cũng làm được: nút <strong>Chia sẻ</strong> nằm ở góc phải thanh địa chỉ.</p>
        <ol class="space-y-10">
            <x-guide-step n="1" title="Mở HoanTienPro.VN bằng Safari, bấm nút Chia sẻ">
                <p>Đăng nhập HoanTienPro.VN trên Safari. Bấm nút <strong>Chia sẻ</strong> {!! $shareIcon !!} (hình vuông có mũi tên đi lên) ở <strong>thanh dưới cùng</strong> màn hình.</p>
                <x-slot:shot>
                    <x-guide-phone>
                        <div class="flex min-h-[300px] flex-col bg-gray-50">
                            <div class="flex-1 space-y-2 p-3">
                                <p class="text-sm font-extrabold text-gray-900">Tạo Link Hoàn Tiền</p>
                                <div class="rounded-lg border border-gray-300 bg-white px-2 py-1.5 text-gray-400">Dán link sản phẩm vào đây…</div>
                                <div class="h-16 rounded-xl bg-white ring-1 ring-gray-200"></div>
                            </div>
                            <div class="border-t border-gray-200 bg-white/95 px-3 pb-2 pt-1.5">
                                <div class="rounded-lg bg-gray-100 py-1 text-center text-[10px] text-gray-600">🔒 hoantienpro.vn</div>
                                <div class="mt-1.5 flex items-center justify-between px-1 text-blue-600">
                                    <span class="text-base">‹</span><span class="text-base text-gray-300">›</span>
                                    <x-guide-hl n="1"><span class="block px-1">{!! str_replace('h-4 w-4', 'h-5 w-5', $shareIcon) !!}</span></x-guide-hl>
                                    <span>📖</span><span>⧉</span>
                                </div>
                            </div>
                        </div>
                    </x-guide-phone>
                </x-slot:shot>
            </x-guide-step>

            <x-guide-step n="2" title="Chọn “Thêm vào MH chính”">
                <p>Bảng chia sẻ hiện lên. <strong>Kéo xuống</strong> và chọn <strong>Thêm vào MH chính</strong> (tiếng Anh: <em>Add to Home Screen</em>).</p>
                <p class="text-xs text-gray-500">Không thấy? Kéo xuống cuối, bấm <strong>Sửa tác vụ…</strong> và thêm mục này.</p>
                <x-slot:shot>
                    <x-guide-phone>
                        <div class="flex min-h-[300px] flex-col justify-end bg-gray-400/60">
                            <div class="space-y-1.5 rounded-t-2xl bg-gray-100 p-3">
                                <div class="flex items-center gap-2 rounded-xl bg-white p-2">
                                    {!! $appIcon('h-8 w-8') !!}
                                    <div><p class="font-bold text-gray-900">Hoan Tien</p><p class="text-[10px] text-gray-500">hoantienpro.vn</p></div>
                                </div>
                                <div class="divide-y divide-gray-100 rounded-xl bg-white">
                                    <div class="flex justify-between px-2.5 py-2"><span>Sao chép</span><span>⧉</span></div>
                                    <div class="flex justify-between px-2.5 py-2"><span>Thêm dấu trang</span><span>📖</span></div>
                                </div>
                                <x-guide-hl n="2" class="block">
                                    <div class="flex justify-between rounded-xl bg-white px-2.5 py-2 font-semibold text-gray-900"><span>Thêm vào MH chính</span><span>⊞</span></div>
                                </x-guide-hl>
                                <div class="rounded-xl bg-white px-2.5 py-2 text-blue-600">Sửa tác vụ…</div>
                            </div>
                        </div>
                    </x-guide-phone>
                </x-slot:shot>
            </x-guide-step>

            <x-guide-step n="3" title="Bấm “Thêm” ở góc trên bên phải">
                <p>Giữ nguyên tên <strong>Hoan Tien</strong> (hoặc đổi tên tùy ý), rồi bấm <strong>Thêm</strong>.</p>
                <x-slot:shot>
                    <x-guide-phone>
                        <div class="min-h-[300px] bg-gray-100">
                            <div class="flex items-center justify-between border-b border-gray-200 bg-white px-3 py-2">
                                <span class="text-blue-600">Hủy</span>
                                <span class="font-bold text-gray-900">Thêm vào MH chính</span>
                                <x-guide-hl n="3"><span class="block px-1 font-bold text-blue-600">Thêm</span></x-guide-hl>
                            </div>
                            <div class="m-3 flex items-center gap-3 rounded-xl bg-white p-3">
                                {!! $appIcon('h-12 w-12') !!}
                                <div class="min-w-0 flex-1">
                                    <p class="border-b border-gray-200 pb-1 font-semibold text-gray-900">Hoan Tien</p>
                                    <p class="pt-1 text-[10px] text-gray-500">https://hoantienpro.vn/</p>
                                </div>
                            </div>
                        </div>
                    </x-guide-phone>
                </x-slot:shot>
            </x-guide-step>

            <x-guide-step n="4" title="Xong! Mở app từ màn hình chính">
                <p>Biểu tượng <strong>Hoan Tien</strong> xuất hiện trên màn hình chính. Từ nay chỉ cần chạm vào đó để mở.</p>
                <x-slot:shot>
                    <x-guide-phone>
                        <div class="grid min-h-[300px] grid-cols-4 content-start gap-3 bg-gradient-to-b from-sky-400 to-indigo-500 p-4 text-center text-[9px] text-white">
                            @foreach (['📷', '🗓️', '✉️', '🗺️', '🎵', '⚙️', '☁️'] as $e)
                                <span><span class="mx-auto flex h-10 w-10 items-center justify-center rounded-xl bg-white/30 text-lg">{{ $e }}</span></span>
                            @endforeach
                            <span><x-guide-hl n="4">{!! $appIcon('mx-auto h-10 w-10') !!}</x-guide-hl><span class="mt-1 block">Hoan Tien</span></span>
                        </div>
                    </x-guide-phone>
                </x-slot:shot>
            </x-guide-step>
        </ol>
    </section>

    {{-- ===================== Android ===================== --}}
    <section x-show="os === 'android'" x-cloak data-testid="install-guide-android" class="space-y-6">
        <p class="rounded-xl bg-gray-50 p-3 text-sm text-gray-600">Dùng <strong>Chrome</strong> (khuyên dùng). Samsung Internet, Cốc Cốc… cũng có mục tương tự trong menu ≡ hoặc ⋮.</p>
        <ol class="space-y-10">
            <x-guide-step n="1" title="Mở HoanTienPro.VN bằng Chrome, bấm nút ⋮">
                <p>Đăng nhập HoanTienPro.VN trên Chrome. Bấm nút <strong>⋮</strong> (ba chấm dọc) ở <strong>góc trên bên phải</strong>.</p>
                <p class="text-xs text-gray-500">Nếu dưới màn hình hiện sẵn thanh <strong>“Cài đặt ứng dụng”</strong>, bấm luôn vào đó và chuyển sang bước 3.</p>
                <x-slot:shot>
                    <x-guide-phone>
                        <div class="min-h-[300px] bg-gray-50">
                            <div class="flex items-center gap-2 border-b border-gray-200 bg-white px-2 py-1.5">
                                <span class="text-gray-500">⌂</span>
                                <span class="flex-1 truncate rounded-full bg-gray-100 px-2 py-1 text-[10px] text-gray-600">🔒 hoantienpro.vn</span>
                                <span class="rounded border border-gray-400 px-1 text-[9px] text-gray-600">2</span>
                                <x-guide-hl n="1"><span class="block px-1.5 text-base font-bold leading-none text-gray-700">⋮</span></x-guide-hl>
                            </div>
                            <div class="space-y-2 p-3">
                                <p class="text-sm font-extrabold text-gray-900">Tạo Link Hoàn Tiền</p>
                                <div class="rounded-lg border border-gray-300 bg-white px-2 py-1.5 text-gray-400">Dán link sản phẩm vào đây…</div>
                                <div class="h-20 rounded-xl bg-white ring-1 ring-gray-200"></div>
                            </div>
                        </div>
                    </x-guide-phone>
                </x-slot:shot>
            </x-guide-step>

            <x-guide-step n="2" title="Chọn “Cài đặt ứng dụng” hoặc “Thêm vào màn hình chính”">
                <p>Trong menu, chọn <strong>Cài đặt ứng dụng</strong> (máy mới) hoặc <strong>Thêm vào màn hình chính</strong> (tùy phiên bản Chrome).</p>
                <x-slot:shot>
                    <x-guide-phone>
                        <div class="relative min-h-[300px] bg-gray-200">
                            <div class="absolute right-1.5 top-1.5 w-44 space-y-0.5 rounded-lg bg-white py-1.5 text-gray-800 shadow-xl ring-1 ring-black/5">
                                <div class="flex justify-around border-b border-gray-100 pb-1.5 text-gray-500"><span>→</span><span>☆</span><span>⬇</span><span>ⓘ</span><span>↻</span></div>
                                <div class="px-3 py-1.5">Thẻ mới</div>
                                <div class="px-3 py-1.5">Lịch sử</div>
                                <div class="px-3 py-1.5">Chia sẻ…</div>
                                <div class="px-1.5"><x-guide-hl n="2" class="block"><span class="block rounded-md px-1.5 py-1.5 font-semibold">⊕ Cài đặt ứng dụng</span></x-guide-hl></div>
                                <div class="px-3 py-1.5">Trang web cho máy tính</div>
                                <div class="px-3 py-1.5">Cài đặt</div>
                            </div>
                        </div>
                    </x-guide-phone>
                </x-slot:shot>
            </x-guide-step>

            <x-guide-step n="3" title="Bấm “Cài đặt”">
                <p>Hộp xác nhận hiện lên, bấm <strong>Cài đặt</strong> (hoặc <strong>Thêm</strong>). Chờ vài giây để máy cài xong.</p>
                <x-slot:shot>
                    <x-guide-phone>
                        <div class="flex min-h-[300px] items-center justify-center bg-gray-500/60 p-3">
                            <div class="w-full space-y-3 rounded-2xl bg-white p-4">
                                <p class="font-bold text-gray-900">Cài đặt ứng dụng?</p>
                                <div class="flex items-center gap-2">
                                    {!! $appIcon('h-10 w-10') !!}
                                    <div><p class="font-semibold text-gray-900">Hoan Tien</p><p class="text-[10px] text-gray-500">hoantienpro.vn</p></div>
                                </div>
                                <div class="flex justify-end gap-3 font-semibold">
                                    <span class="py-1 text-blue-700">Hủy</span>
                                    <x-guide-hl n="3"><span class="block rounded-full bg-blue-600 px-3 py-1 text-white">Cài đặt</span></x-guide-hl>
                                </div>
                            </div>
                        </div>
                    </x-guide-phone>
                </x-slot:shot>
            </x-guide-step>

            <x-guide-step n="4" title="Xong! Mở app từ màn hình chính">
                <p>Biểu tượng <strong>Hoan Tien</strong> có trên màn hình chính và trong danh sách ứng dụng của máy.</p>
                <p class="text-xs text-gray-500">Không thấy mục cài ở bước 2? Có thể máy đã cài rồi, hãy tìm biểu tượng Hoan Tien trong danh sách ứng dụng.</p>
                <x-slot:shot>
                    <x-guide-phone>
                        <div class="grid min-h-[300px] grid-cols-4 content-start gap-3 bg-gradient-to-b from-emerald-400 to-teal-600 p-4 text-center text-[9px] text-white">
                            @foreach (['📞', '💬', '📷', '🌐', '🎵', '⚙️', '🗓️'] as $e)
                                <span><span class="mx-auto flex h-10 w-10 items-center justify-center rounded-full bg-white/30 text-lg">{{ $e }}</span></span>
                            @endforeach
                            <span><x-guide-hl n="4">{!! $appIcon('mx-auto h-10 w-10') !!}</x-guide-hl><span class="mt-1 block">Hoan Tien</span></span>
                        </div>
                    </x-guide-phone>
                </x-slot:shot>
            </x-guide-step>
        </ol>
    </section>

    {{-- ===================== Máy tính ===================== --}}
    <section x-show="os === 'desktop'" x-cloak data-testid="install-guide-desktop" class="space-y-6">
        <p class="rounded-xl bg-gray-50 p-3 text-sm text-gray-600">Dùng <strong>Chrome</strong> hoặc <strong>Edge</strong> trên Windows / Mac. (Safari trên Mac: menu <strong>Tệp</strong> → <strong>Thêm vào Dock</strong>.)</p>
        <ol class="space-y-10">
            <x-guide-step n="1" title="Bấm biểu tượng Cài đặt trên thanh địa chỉ">
                <p>Mở HoanTienPro.VN và đăng nhập. Ở <strong>cuối thanh địa chỉ</strong> có biểu tượng màn hình có mũi tên {!! $installIcon !!}, bấm vào đó.</p>
                <p class="text-xs text-gray-500">Không thấy biểu tượng? Bấm menu <strong>⋮</strong> → <strong>Truyền, lưu và chia sẻ</strong> → <strong>Cài đặt trang dưới dạng ứng dụng</strong> (Edge: <strong>…</strong> → <strong>Ứng dụng</strong> → <strong>Cài đặt trang web này dưới dạng ứng dụng</strong>).</p>
                <x-slot:shot>
                    <figure class="mx-auto w-full max-w-[400px]">
                        <div class="overflow-hidden rounded-2xl border border-gray-300 bg-gray-50 text-[11px] text-gray-700 shadow-lg">
                            <div class="flex items-center gap-1.5 bg-gray-200 px-3 pt-2">
                                <span class="h-2 w-2 rounded-full bg-red-300"></span><span class="h-2 w-2 rounded-full bg-amber-300"></span><span class="h-2 w-2 rounded-full bg-emerald-300"></span>
                                <span class="ml-2 rounded-t-lg bg-white px-3 py-1 text-[10px]">Hoan Tien</span>
                            </div>
                            <div class="flex items-center gap-2 border-b border-gray-200 bg-white px-3 py-2">
                                <span class="text-gray-400">← → ↻</span>
                                <span class="flex flex-1 items-center justify-between rounded-full bg-gray-100 px-3 py-1 text-[10px] text-gray-600">
                                    <span>🔒 hoantienpro.vn</span>
                                    <x-guide-hl n="1"><span class="block px-0.5 text-gray-700">{!! $installIcon !!}</span></x-guide-hl>
                                </span>
                                <span class="font-bold text-gray-500">⋮</span>
                            </div>
                            <div class="space-y-2 p-3">
                                <p class="text-sm font-extrabold text-gray-900">Tạo Link Hoàn Tiền</p>
                                <div class="rounded-lg border border-gray-300 bg-white px-2 py-1.5 text-gray-400">Dán link sản phẩm vào đây…</div>
                            </div>
                        </div>
                        <figcaption class="mt-2 text-center text-xs text-gray-400">Ảnh minh họa — phần khoanh đỏ là chỗ cần bấm</figcaption>
                    </figure>
                </x-slot:shot>
            </x-guide-step>

            <x-guide-step n="2" title="Bấm “Cài đặt”">
                <p>Hộp nhỏ hiện ra dưới thanh địa chỉ, bấm <strong>Cài đặt</strong>.</p>
                <x-slot:shot>
                    <figure class="mx-auto w-full max-w-[400px]">
                        <div class="overflow-hidden rounded-2xl border border-gray-300 bg-gray-100 text-[11px] text-gray-700 shadow-lg">
                            <div class="flex items-center gap-2 border-b border-gray-200 bg-white px-3 py-2">
                                <span class="flex-1 rounded-full bg-gray-100 px-3 py-1 text-[10px] text-gray-600">🔒 hoantienpro.vn</span>
                            </div>
                            <div class="flex justify-end p-3">
                                <div class="w-60 space-y-3 rounded-xl bg-white p-3 shadow-xl ring-1 ring-black/5">
                                    <p class="font-bold text-gray-900">Cài đặt ứng dụng?</p>
                                    <div class="flex items-center gap-2">
                                        {!! $appIcon('h-9 w-9') !!}
                                        <div><p class="font-semibold text-gray-900">Hoan Tien</p><p class="text-[10px] text-gray-500">hoantienpro.vn</p></div>
                                    </div>
                                    <div class="flex justify-end gap-2 font-semibold">
                                        <x-guide-hl n="2"><span class="block rounded-full bg-blue-600 px-3 py-1 text-white">Cài đặt</span></x-guide-hl>
                                        <span class="rounded-full px-3 py-1 text-blue-700 ring-1 ring-gray-300">Hủy</span>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <figcaption class="mt-2 text-center text-xs text-gray-400">Ảnh minh họa — phần khoanh đỏ là chỗ cần bấm</figcaption>
                    </figure>
                </x-slot:shot>
            </x-guide-step>

            <x-guide-step n="3" title="Xong! Ghim app ra thanh tác vụ">
                <p>App mở trong <strong>cửa sổ riêng</strong>, có biểu tượng trên màn hình Desktop và trong menu Start. Bấm chuột phải vào biểu tượng ở thanh tác vụ → <strong>Ghim vào thanh tác vụ</strong> để lần sau mở nhanh.</p>
                <x-slot:shot>
                    <figure class="mx-auto w-full max-w-[400px]">
                        <div class="overflow-hidden rounded-2xl border border-gray-300 shadow-lg">
                            <div class="h-36 bg-gradient-to-br from-sky-400 to-indigo-500 p-3">
                                <span class="inline-flex flex-col items-center text-[10px] text-white">{!! $appIcon('h-10 w-10') !!}<span class="mt-1">Hoan Tien</span></span>
                            </div>
                            <div class="flex items-center justify-center gap-2 bg-gray-800/90 px-3 py-1.5">
                                <span class="flex h-7 w-7 items-center justify-center rounded bg-white/10 text-sm">🪟</span>
                                <span class="flex h-7 w-7 items-center justify-center rounded bg-white/10 text-sm">📁</span>
                                <span class="flex h-7 w-7 items-center justify-center rounded bg-white/10 text-sm">🌐</span>
                                <x-guide-hl n="3"><span class="flex h-7 w-7 items-center justify-center rounded bg-white/20">{!! $appIcon('h-5 w-5') !!}</span></x-guide-hl>
                            </div>
                        </div>
                        <figcaption class="mt-2 text-center text-xs text-gray-400">Ảnh minh họa — phần khoanh đỏ là chỗ cần bấm</figcaption>
                    </figure>
                </x-slot:shot>
            </x-guide-step>
        </ol>
    </section>

    {{-- Lưu ý chung --}}
    <div class="rounded-2xl border border-gray-200 bg-white p-4 text-sm text-gray-600">
        <p class="font-bold text-gray-900">Lưu ý</p>
        <ul class="mt-1 list-disc space-y-1 pl-5">
            <li>Cài từ trang <strong>Thẻ tín dụng</strong> (hoantienpro.vn/thetindung) sẽ được app riêng tên <strong>Thẻ tín dụng</strong>, mở thẳng vào module thẻ.</li>
            <li>App dùng chung tài khoản với trang web, không cần đăng ký lại. Nếu bị đăng xuất, đăng nhập lại một lần trong app.</li>
            <li>Muốn gỡ: nhấn giữ biểu tượng → <strong>Xóa ứng dụng</strong> / <strong>Gỡ cài đặt</strong> như app bình thường.</li>
        </ul>
    </div>
</div>
