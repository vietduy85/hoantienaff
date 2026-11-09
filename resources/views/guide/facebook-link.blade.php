<x-app-layout>
    <div class="bg-gradient-to-b from-sky-50 to-white min-h-screen">
        <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 py-8 sm:py-12">

            <a href="{{ route('dashboard') }}" class="inline-flex items-center text-sm text-sky-600 hover:text-sky-700 transition-colors">
                <svg class="w-4 h-4 mr-1.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg>
                Quay lại trang chủ
            </a>

            <div class="mt-5 flex items-center gap-3">
                <span class="w-14 h-14 shrink-0 rounded-2xl bg-[#1877f2] text-white text-3xl font-extrabold flex items-center justify-center shadow-sm" aria-hidden="true">f</span>
                <div>
                    <h1 class="text-2xl sm:text-3xl font-extrabold text-gray-900 leading-tight">Hướng dẫn mua qua Link Facebook</h1>
                    <p class="mt-1 text-sm text-gray-500">5 bước • chưa đến 2 phút</p>
                </div>
            </div>

            <div class="mt-6 rounded-2xl bg-emerald-50 border border-emerald-200 p-4 text-sm text-emerald-900">
                <p class="font-bold">💡 Vì sao nên mua qua Link Facebook?</p>
                <p class="mt-1">Khi bạn mua sản phẩm thông qua video Reels của chúng tôi trên Facebook, <strong>tiền hoàn tiền của bạn cao hơn nhiều</strong> so với mua bằng link thông thường. Cách mua vẫn như bình thường, bạn chỉ cần đi qua thêm một bước ở Facebook.</p>
            </div>

            <ol class="mt-8 space-y-10">
                {{-- Bước 1 --}}
                <li class="grid sm:grid-cols-2 gap-5 items-center">
                    <div>
                        <span class="inline-flex w-8 h-8 rounded-full bg-[#079b5b] text-white font-bold items-center justify-center">1</span>
                        <h2 class="mt-2 text-lg font-bold text-gray-900">Tạo link hoàn tiền cho sản phẩm Shopee</h2>
                        <p class="mt-1 text-sm text-gray-600">Ở trang chủ, dán link sản phẩm Shopee bạn muốn mua rồi bấm <strong>Tạo Link Ngay</strong>.</p>
                    </div>
                    <x-guide-phone>
                        <div class="p-3 space-y-2">
                            <p class="font-bold text-gray-900 text-xs">Tạo Link Hoàn Tiền</p>
                            <div class="border-2 border-emerald-300 rounded-xl px-2 py-2 text-gray-400 truncate">https://shopee.vn/Noi-chien-khong-dau-...</div>
                            <div class="rounded-xl bg-[#079b5b] text-white font-bold text-center py-2.5 ring-4 ring-amber-300 animate-pulse">🚀 Tạo Link Ngay</div>
                        </div>
                    </x-guide-phone>
                </li>

                {{-- Bước 2 --}}
                <li class="grid sm:grid-cols-2 gap-5 items-center">
                    <div class="sm:order-2">
                        <span class="inline-flex w-8 h-8 rounded-full bg-[#079b5b] text-white font-bold items-center justify-center">2</span>
                        <h2 class="mt-2 text-lg font-bold text-gray-900">Bấm “Mua ngay” ở dòng Link Facebook</h2>
                        <p class="mt-1 text-sm text-gray-600">Dòng <strong>Link Facebook</strong> hiện số tiền hoàn ước tính cao hơn link thường. Bấm <strong>Mua ngay</strong>, hệ thống sẽ đưa bạn sang video Reels trên Facebook.</p>
                    </div>
                    <div class="sm:order-1">
                        <x-guide-phone>
                            <div class="p-3 space-y-2">
                                <div class="rounded-xl border border-gray-200 p-2 flex items-center gap-2">
                                    <span class="w-8 h-8 rounded-lg bg-orange-500 text-white font-bold flex items-center justify-center">S</span>
                                    <div class="flex-1 min-w-0"><p class="font-bold truncate">Nồi chiên không dầu 5L</p><p class="text-gray-500">Link thường</p></div>
                                </div>
                                <div class="rounded-xl border-2 border-[#1877f2] p-2 space-y-2">
                                    <div class="flex items-center gap-2">
                                        <span class="w-8 h-8 rounded-lg bg-[#1877f2] text-white font-extrabold flex items-center justify-center">f</span>
                                        <div class="flex-1"><p class="font-bold">Link Facebook</p><p class="text-gray-500">Ước hoàn tiền</p></div>
                                        <p class="font-extrabold text-[#079b5b] text-sm">≈ ...đ</p>
                                    </div>
                                    <div class="flex gap-1.5">
                                        <div class="flex-1 text-center rounded-lg border-2 border-emerald-300 text-[#079b5b] font-semibold py-1.5">📋 Sao chép</div>
                                        <div class="flex-1 text-center rounded-lg bg-[#079b5b] text-white font-semibold py-1.5 ring-4 ring-amber-300 animate-pulse">🛒 Mua ngay</div>
                                    </div>
                                </div>
                            </div>
                        </x-guide-phone>
                    </div>
                </li>

                {{-- Bước 3 --}}
                <li class="grid sm:grid-cols-2 gap-5 items-center">
                    <div>
                        <span class="inline-flex w-8 h-8 rounded-full bg-[#079b5b] text-white font-bold items-center justify-center">3</span>
                        <h2 class="mt-2 text-lg font-bold text-gray-900">Video Reels trên Facebook được mở ra</h2>
                        <p class="mt-1 text-sm text-gray-600">Điện thoại sẽ mở video Reels (trong ứng dụng Facebook hoặc trình duyệt). Bạn không cần xem hết video, hãy bấm vào biểu tượng <strong>bình luận 💬</strong> ở bên phải màn hình.</p>
                    </div>
                    <x-guide-phone>
                        <div class="relative h-[300px] bg-gradient-to-b from-gray-700 to-gray-900 text-white">
                            <div class="absolute top-2 left-3 font-bold">Reels</div>
                            <div class="absolute right-2 top-1/2 -translate-y-1/2 flex flex-col items-center gap-3 text-base">
                                <span>👍</span>
                                <span class="rounded-full ring-4 ring-amber-300 animate-pulse px-1">💬</span>
                                <span>↗️</span>
                            </div>
                            <div class="absolute bottom-3 left-3 right-12">
                                <p class="font-bold">Mua Sắm Thông Minh</p>
                                <p class="text-gray-200">Review nhanh sản phẩm hôm nay...</p>
                            </div>
                        </div>
                    </x-guide-phone>
                </li>

                {{-- Bước 4 --}}
                <li class="grid sm:grid-cols-2 gap-5 items-center">
                    <div class="sm:order-2">
                        <span class="inline-flex w-8 h-8 rounded-full bg-[#079b5b] text-white font-bold items-center justify-center">4</span>
                        <h2 class="mt-2 text-lg font-bold text-gray-900">Tìm bình luận có tên sản phẩm của bạn</h2>
                        <p class="mt-1 text-sm text-gray-600">Trong phần bình luận, tìm bình luận của trang có <strong>tên sản phẩm bạn vừa tạo link</strong>. Nếu chưa thấy, hãy chờ một chút rồi kéo xuống để tải lại bình luận.</p>
                    </div>
                    <div class="sm:order-1">
                        <x-guide-phone>
                            <div class="p-3 space-y-2.5">
                                <p class="font-bold text-gray-900 text-xs">Bình luận</p>
                                <div class="flex gap-2">
                                    <span class="w-7 h-7 shrink-0 rounded-full bg-gray-300"></span>
                                    <div class="rounded-2xl bg-gray-100 px-2.5 py-1.5"><p class="font-bold">Khách hàng</p><p>Sản phẩm này mua ở đâu vậy?</p></div>
                                </div>
                                <div class="flex gap-2 rounded-2xl ring-4 ring-amber-300 p-1">
                                    <span class="w-7 h-7 shrink-0 rounded-full bg-[#1877f2] text-white font-bold flex items-center justify-center">M</span>
                                    <div class="rounded-2xl bg-gray-100 px-2.5 py-1.5 min-w-0">
                                        <p class="font-bold">Mua Sắm Thông Minh <span class="text-[#1877f2]">• Trang</span></p>
                                        <p>Nồi chiên không dầu 5L</p>
                                        <p class="text-[#1877f2] underline truncate">https://s.shopee.vn/...</p>
                                    </div>
                                </div>
                            </div>
                        </x-guide-phone>
                    </div>
                </li>

                {{-- Bước 5 --}}
                <li class="grid sm:grid-cols-2 gap-5 items-center">
                    <div>
                        <span class="inline-flex w-8 h-8 rounded-full bg-[#079b5b] text-white font-bold items-center justify-center">5</span>
                        <h2 class="mt-2 text-lg font-bold text-gray-900">Bấm vào link, rồi mua như bình thường</h2>
                        <p class="mt-1 text-sm text-gray-600">Bấm vào link trong bình luận để mở Shopee, sau đó chọn phân loại, bấm <strong>Mua ngay</strong> và thanh toán như mọi khi. Tiền hoàn sẽ được ghi nhận khi đơn hàng được đối soát.</p>
                    </div>
                    <x-guide-phone>
                        <div class="relative h-[300px] bg-gray-50">
                            <div class="bg-orange-500 text-white font-bold px-3 py-2">Shopee</div>
                            <div class="h-24 bg-gray-200 flex items-center justify-center text-3xl">🍳</div>
                            <div class="p-3"><p class="font-bold">Nồi chiên không dầu 5L</p><p class="text-orange-500 font-bold mt-1">₫...</p></div>
                            <div class="absolute bottom-0 inset-x-0 flex">
                                <div class="flex-1 bg-teal-50 text-teal-700 text-center py-3 font-semibold">Thêm vào giỏ</div>
                                <div class="flex-1 bg-orange-500 text-white text-center py-3 font-bold ring-4 ring-amber-300 animate-pulse">Mua ngay</div>
                            </div>
                        </div>
                    </x-guide-phone>
                </li>
            </ol>

            <div class="mt-12 rounded-2xl bg-amber-50 border border-amber-200 p-4 text-sm text-amber-900">
                <p class="font-bold">⚠️ Lưu ý để được tính hoàn tiền</p>
                <ul class="mt-2 list-disc pl-5 space-y-1">
                    <li>Hãy mua <strong>ngay sau khi bấm vào link trong bình luận</strong>. Không mở sản phẩm bằng link khác trước khi đặt hàng.</li>
                    <li>Số tiền hiển thị chỉ là <strong>ước tính</strong>; tiền hoàn thực tế phụ thuộc vào đơn hàng sau khi đối soát.</li>
                    <li>Các trường hợp không được hoàn tiền vẫn áp dụng như link thông thường.</li>
                </ul>
            </div>

            <div class="mt-8 text-center">
                <a href="{{ route('dashboard') }}" class="inline-flex items-center px-5 py-3 bg-[#079b5b] text-white text-sm font-bold rounded-xl hover:bg-[#068550] transition-colors shadow-sm">Tạo link hoàn tiền ngay</a>
            </div>
        </div>
    </div>
</x-app-layout>
