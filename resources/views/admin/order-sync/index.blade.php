{{--
    Đồng bộ đơn hàng (admin). Thứ tự theo việc admin cần xem:
    1) đồng bộ có ổn không + cookie ShopeeFood + nút đồng bộ tay
    2) so sánh số đơn theo ngày / tháng
    3) đơn gần đây
    4) hoa hồng theo tháng, backup database.
--}}
@php
    $fmt = fn ($t) => $t ? \Illuminate\Support\Carbon::parse($t)->format('d/m/Y H:i:s') : 'Chưa có';
    $attemptText = fn ($a) => $a === null ? null
        : ($a['at'] ? $a['at']->format('d/m/Y H:i:s') : '—').' ('.(['success' => 'Thành công', 'failed' => 'Thất bại', 'skipped' => 'Bị bỏ qua'][$a['state']] ?? $a['state']).')';
    $isBad = fn ($alert) => $alert['should_warn'] || in_array($alert['attempt']['state'] ?? null, ['failed', 'skipped'], true);

    $tiktok = $orderStatuses['tiktok'];
    $lazada = $orderStatuses['lazada'];

    // Nguồn lấy đơn của Shopee / ShopeeFood: mỗi Affiliate ID một thông tin đăng nhập (không hiện key/cookie).
    $srcText = fn ($k) => collect($syncSources[$k] ?? [])
        ->map(fn ($s) => $s['label'].($s['own'] ? ' (riêng)' : ' (hệ thống)'))->implode(' · ') ?: 'Chưa có';
    $accountStats = $accountStats ?? [];

    $platformKeys = ['tiktok' => 'TikTok', 'lazada' => 'Lazada', 'shopeefood' => 'ShopeeFood', 'shopee' => 'Shopee'];
    $todayLabel = $now->format('d/m');
    $yesterdayLabel = $now->copy()->subDay()->format('d/m');
    $dayBeforeLabel = $now->copy()->subDays(2)->format('d/m');
    $thisMonthLabel = $now->format('m/Y');
    $lastMonthLabel = $now->copy()->subMonthNoOverflow()->format('m/Y');
@endphp
<x-app-layout>
    <div class="max-w-[105rem] mx-auto px-4 sm:px-6 lg:px-8 py-6 space-y-6">

        {{-- 1. Tiêu đề + đồng bộ tay --}}
        <div class="flex flex-col lg:flex-row lg:items-start lg:justify-between gap-4">
            <div>
                <h1 class="font-bold text-2xl text-gray-900 tracking-tight">Đồng bộ đơn hàng TikTok, Lazada, ShopeeFood &amp; Shopee</h1>
                <p class="text-sm text-gray-500 mt-1">Tự động lúc 7h, 10h, 13h, 16h, 19h, 22h. Quá 12h chưa có đơn Shopee hôm qua thì kiểm tra lại mỗi giờ và báo admin.</p>
            </div>

            <form method="POST" action="{{ route('admin.tiktok-order-sync.sync') }}" class="lg:w-[30rem] shrink-0 bg-white border border-gray-200 rounded-2xl p-4 space-y-3"
                  onsubmit="const b = this.querySelector('button[type=submit]'); b.disabled = true; b.textContent = 'Đang đồng bộ 4 sàn…';">
                @csrf
                <button type="submit" class="w-full inline-flex items-center justify-center gap-2 px-4 py-2.5 bg-emerald-600 hover:bg-emerald-700 text-white font-semibold text-sm rounded-xl transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-300">
                    Đồng bộ ngay cả 4 sàn
                </button>
                <details class="text-sm" @if ($errors->has('from') || $errors->has('to')) open @endif>
                    <summary class="cursor-pointer text-gray-500 hover:text-gray-700">Tuỳ chọn khoảng ngày và ghi chú</summary>
                    <div class="mt-3 grid grid-cols-2 gap-3">
                        <label class="block">
                            <span class="block text-xs font-medium text-gray-600 mb-1">Từ ngày</span>
                            <x-vi-date name="from" :value="old('from')" aria-label="Từ ngày" class="w-full rounded-lg border-gray-300 text-sm focus:ring-emerald-500 focus:border-emerald-500" />
                        </label>
                        <label class="block">
                            <span class="block text-xs font-medium text-gray-600 mb-1">Đến ngày</span>
                            <x-vi-date name="to" :value="old('to')" aria-label="Đến ngày" class="w-full rounded-lg border-gray-300 text-sm focus:ring-emerald-500 focus:border-emerald-500" />
                        </label>
                    </div>
                    @error('from')<div class="text-xs text-red-600 mt-1">{{ $message }}</div>@enderror
                    @error('to')<div class="text-xs text-red-600 mt-1">{{ $message }}</div>@enderror
                    <ul class="mt-3 text-xs text-gray-600 space-y-1 list-disc ps-4">
                        <li>TikTok: đơn SETTLED cộng ví; đơn chưa xác định chủ gán về <code class="font-mono">tintuctonghop103</code>.</li>
                        <li>ShopeeFood: ghi đơn &amp; ví thật, bấm lại không nhân đôi; line thiếu <code class="font-mono">promotion_id</code> bị bỏ.</li>
                        <li>Lazada: mặc định lấy tháng trước và tháng này; hoa hồng lấy từ <code class="font-mono">estPayout</code>.</li>
                        <li>Shopee: đọc AddLiveTag API 14 ngày gần nhất; thiếu trang thì báo thất bại và không ghi gì.</li>
                    </ul>
                </details>
            </form>
        </div>

        {{-- Kết quả lần bấm đồng bộ tay --}}
        @foreach (['tiktok', 'shopeefood', 'lazada', 'shopee'] as $p)
            @if (session($p.'_sync_error'))
                <div class="bg-red-50 border border-red-200 text-red-700 rounded-2xl p-4 text-sm">{{ session($p.'_sync_error') }}</div>
            @endif
        @endforeach
        @php
            $flashLabels = [
                'tiktok' => ['orders_fetched' => 'Orders fetched', 'items_fetched' => 'Items fetched', 'inserted' => 'Inserted', 'updated' => 'Updated', 'skipped' => 'Skipped', 'errors' => 'Errors', 'wallet_credits' => 'Wallet credits', 'wallet_reversals' => 'Wallet reversals'],
                'shopeefood' => ['checkouts_fetched' => 'Tổng checkout', 'orders_fetched' => 'Tổng order', 'items_fetched' => 'Tổng item', 'inserted' => 'Đơn mới (đã ghi)', 'updated' => 'Đơn cập nhật (đã ghi)', 'pending' => 'Đang xử lý', 'completed' => 'Hoàn thành', 'cancelled' => 'Đã hủy', 'unresolved_users' => 'Chưa xác định user', 'wallet_credits' => 'Wallet credits', 'wallet_reversals' => 'Wallet reversals', 'invalid_lines' => 'Line invalid', 'errors' => 'Errors'],
                'lazada' => ['months_fetched' => 'Tháng đã quét', 'pages_fetched' => 'Số trang API', 'records_fetched' => 'Tổng record', 'inserted' => 'Đơn mới (đã ghi)', 'updated' => 'Đơn cập nhật (đã ghi)', 'pending' => 'Đang xử lý', 'completed' => 'Hoàn thành', 'cancelled' => 'Trả hàng/đã hủy', 'unresolved_users' => 'Chưa xác định user', 'wallet_credits' => 'Wallet credits', 'wallet_reversals' => 'Wallet reversals', 'unknown_statuses' => 'Status ngoài mapping', 'invalid_lines' => 'Line invalid', 'errors' => 'Errors'],
                'shopee' => ['api' => 'API', 'sync_state' => 'Trạng thái đồng bộ', 'api_http_status' => 'HTTP status', 'api_business_status' => 'Business status', 'from' => 'Từ ngày', 'to' => 'Đến ngày', 'raw_items' => 'Items đọc được', 'orders' => 'Đơn', 'inserted' => 'Đơn mới (đã ghi)', 'updated' => 'Đơn cập nhật (đã ghi)', 'protected' => 'Bỏ qua (protected)', 'user_conflict' => 'User conflict', 'sub_id_mismatch' => 'Sub ID mismatch', 'commission_invalid' => 'Đơn không hợp lệ mới', 'wallet_credits' => 'Cashback mới (ví)', 'wallet_errors' => 'Lỗi ví'],
            ];
            $flashResults = collect($flashLabels)->filter(fn ($l, $p) => session($p.'_sync_result'));
        @endphp
        @if ($flashResults->isNotEmpty())
            <div class="grid gap-3 md:grid-cols-2 2xl:grid-cols-4">
                @foreach ($flashResults as $p => $labels)
                    @php $res = session($p.'_sync_result'); @endphp
                    <details class="rounded-2xl p-4 text-sm {{ $res['success'] ? 'bg-emerald-50 border border-emerald-200 text-emerald-800' : 'bg-amber-50 border border-amber-200 text-amber-800' }}">
                        <summary class="cursor-pointer font-semibold">{{ $res['message'] }}</summary>
                        @if (! empty($res['notice']))<div class="mt-2 text-amber-700">{{ $res['notice'] }}</div>@endif
                        <dl class="mt-2 grid grid-cols-2 gap-x-4 gap-y-1">
                            @foreach ($labels as $field => $label)
                                @if (array_key_exists($field, $res))
                                    <div class="flex justify-between gap-2"><dt class="text-gray-500">{{ $label }}</dt><dd class="font-mono">{{ is_numeric($res[$field]) && $res[$field] > 9999 ? number_format((float) $res[$field], 0, ',', '.') : ($res[$field] ?? '-') }}</dd></div>
                                @endif
                            @endforeach
                            <div class="flex justify-between gap-2"><dt class="text-gray-500">Duration</dt><dd class="font-mono">{{ $res['duration'] ?? '-' }}s</dd></div>
                        </dl>
                    </details>
                @endforeach
            </div>
        @endif

        {{-- 2. Tình trạng từng sàn --}}
        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <x-order-sync.platform-card key="tiktok" name="TikTok (RioHub)"
                :state="$isBad($tiktok) ? 'error' : 'ok'" :state-label="$isBad($tiktok) ? 'Cần kiểm tra' : 'Ổn'"
                :rows="array_values(array_filter([
                    ['Lần đồng bộ TikTok gần nhất', $fmt($lastTikTokSyncAt)],
                    ['Đơn cập nhật TikTok gần nhất', $tiktok['last_order_update_at'] ? $tiktok['last_order_update_at']->format('d/m/Y H:i:s') : 'Chưa có', 'tiktok-order-update-time'],
                    $tiktok['attempt'] ? ['Lần thử đồng bộ gần nhất', $attemptText($tiktok['attempt'])] : null,
                ]))" />

            <x-order-sync.platform-card key="lazada" name="Lazada"
                :state="$isBad($lazada) ? 'error' : 'ok'" :state-label="$isBad($lazada) ? 'Cần kiểm tra' : 'Ổn'"
                :rows="array_values(array_filter([
                    ['Lần đồng bộ Lazada gần nhất', $fmt($lastLazadaSyncAt)],
                    ['Đơn cập nhật Lazada gần nhất', $lazada['last_order_update_at'] ? $lazada['last_order_update_at']->format('d/m/Y H:i:s') : 'Chưa có', 'lazada-order-update-time'],
                    $lazada['attempt'] ? ['Lần thử đồng bộ gần nhất', $attemptText($lazada['attempt'])] : null,
                ]))" />

            @php
                // ShopeeFood lấy đơn bằng API key AddLiveTag dùng chung với Shopee (mặc định) — không cần cookie.
                $sfApiKey = \App\Services\ShopeeFood\ShopeeFoodApiKeySource::enabled();
                $sfKeyOk = \App\Services\ShopeeFood\ShopeeFoodApiKeySource::systemApiKey() !== '';
                $sfOk = $sfApiKey ? $sfKeyOk : $shopeeFoodCookieConfigured;
            @endphp
            <x-order-sync.platform-card key="shopeefood" name="ShopeeFood"
                :state="$sfOk ? 'ok' : 'error'" :state-label="$sfOk ? 'Ổn' : ($sfApiKey ? 'Chưa có API key' : 'Chưa có cookie')"
                :rows="$sfApiKey ? [
                    ['Lần đồng bộ ShopeeFood gần nhất', $fmt($lastShopeeFoodSyncAt)],
                    ['Cách lấy đơn', 'API key AddLiveTag (dùng chung với Shopee) — không cần cookie', 'shopeefood-source-mode'],
                    ['Nguồn lấy đơn theo Affiliate ID', $srcText('shopee'), 'shopeefood-sync-sources'],
                ] : [
                    ['Lần đồng bộ ShopeeFood gần nhất', $fmt($lastShopeeFoodSyncAt)],
                    ['Nguồn lấy đơn theo Affiliate ID', $srcText('shopeefood'), 'shopeefood-sync-sources'],
                    ['Cookie', $shopeeFoodCookieConfigured ? 'Đã cấu hình' : 'Chưa cấu hình'],
                    ['Import cookie gần nhất', ! empty($shopeeFoodCookieMeta['imported_at'] ?? null) ? $fmt($shopeeFoodCookieMeta['imported_at']) : 'Chưa có'],
                ]">
                @if (session('shopeefood_cookie_success'))
                    <div class="bg-emerald-50 border border-emerald-200 text-emerald-700 rounded-lg p-2 text-xs">{{ session('shopeefood_cookie_success') }}</div>
                @endif
                @if (session('shopeefood_cookie_error'))
                    <div class="bg-red-50 border border-red-200 text-red-700 rounded-lg p-2 text-xs">{{ session('shopeefood_cookie_error') }}</div>
                @endif
                @if (! $sfApiKey)
                <div class="mt-auto flex flex-wrap items-center gap-2 pt-1 border-t border-gray-100">
                    <form action="{{ route('admin.tiktok-order-sync.shopeefood-cookie.test') }}" method="POST">
                        @csrf
                        <button type="submit" class="px-3 py-1.5 rounded-lg bg-gray-100 text-gray-700 text-xs font-semibold hover:bg-gray-200">Kiểm tra cookie</button>
                    </form>
                    <form action="{{ route('admin.tiktok-order-sync.shopeefood-cookie.import') }}" method="POST" enctype="multipart/form-data" class="flex items-center gap-2 min-w-0">
                        @csrf
                        <input type="file" name="cookie_json" accept="application/json,.json,.txt" required aria-label="File cookie JSON ShopeeFood" class="text-xs text-gray-600 min-w-0 w-40">
                        <button type="submit" class="px-3 py-1.5 rounded-lg bg-blue-600 text-white text-xs font-semibold hover:bg-blue-700 whitespace-nowrap">Import cookie JSON</button>
                    </form>
                </div>
                @endif
            </x-order-sync.platform-card>

            @php $shopeeState = $isBad($shopeeAlert) ? 'error' : (! empty($shopeeMissingDate) ? 'warn' : 'ok'); @endphp
            <x-order-sync.platform-card key="shopee" name="Shopee (AddLiveTag)"
                :state="$shopeeState" :state-label="['ok' => 'Ổn', 'warn' => 'Thiếu đơn hôm qua', 'error' => 'Cần kiểm tra'][$shopeeState]"
                :rows="array_values(array_filter([
                    ['Lần đồng bộ Shopee gần nhất', $fmt($lastShopeeSyncAt)],
                    ['Nguồn lấy đơn theo Affiliate ID', $srcText('shopee'), 'shopee-sync-sources'],
                    ['Lần cập nhật đơn Shopee từ LiveTag gần nhất', $shopeeAlert['last_order_update_at'] ? $shopeeAlert['last_order_update_at']->format('d/m/Y H:i:s') : 'Chưa có'],
                    $shopeeAlert['attempt'] ? ['Lần thử đồng bộ gần nhất', $attemptText($shopeeAlert['attempt'])] : null,
                ]))">
                @if (! empty($shopeeMissingDate))
                    <div class="bg-amber-50 border border-amber-200 text-amber-900 rounded-lg p-2.5 text-xs" data-testid="shopee-missing-alert">
                        <b>Shopee chưa có đơn ngày {{ $shopeeMissingDate->format('d/m') }}.</b>
                        AddLiveTag chưa kéo đơn hôm qua. Vào addlivetag.com bấm đồng bộ tay; web tự kiểm tra lại mỗi giờ tới 22h.
                    </div>
                @endif
            </x-order-sync.platform-card>
        </div>

        @if ($invalidCommissionOrders->isNotEmpty())
            @php $creditedInvalid = $invalidCommissionOrders->where('credited', true)->count(); @endphp
            <section class="bg-amber-50 border border-amber-200 rounded-2xl p-4 text-sm text-amber-900" data-testid="shopee-invalid-commission-alert">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <h2 class="font-semibold">⚠️ {{ $invalidCommissionOrders->count() }} đơn Shopee không hợp lệ ({{ \App\Services\AddLiveTag\ShopeeInvalidCommissionAlert::SCREEN_DAYS }} ngày gần nhất)</h2>
                    @if ($creditedInvalid > 0)
                        <span class="text-xs font-semibold text-red-700">{{ $creditedInvalid }} đơn đã cộng tiền hoàn vào ví — cần kiểm tra</span>
                    @endif
                </div>
                <p class="text-xs text-amber-800 mt-1">Đơn vẫn giao bình thường nhưng Shopee không tính hoa hồng nên không được hoàn tiền. Khác với đơn bị hủy thật.</p>
                <div class="mt-3 overflow-x-auto">
                    <table class="w-full text-xs">
                        <thead class="text-amber-700 text-left">
                            <tr>
                                <th class="py-1 pe-4 font-semibold">Ngày đặt</th>
                                <th class="py-1 pe-4 font-semibold">Mã đơn</th>
                                <th class="py-1 pe-4 font-semibold">User</th>
                                <th class="py-1 pe-4 font-semibold">Sản phẩm</th>
                                <th class="py-1 pe-4 font-semibold text-right">Giá trị</th>
                                <th class="py-1 font-semibold">Ví</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-amber-100">
                            @foreach ($invalidCommissionOrders->take(20) as $inv)
                                <tr>
                                    <td class="py-1 pe-4 whitespace-nowrap font-mono">{{ $inv->ordered_at?->format('d/m/Y H:i') ?? '—' }}</td>
                                    <td class="py-1 pe-4 whitespace-nowrap font-mono">{{ $inv->order_id }}</td>
                                    <td class="py-1 pe-4 whitespace-nowrap">{{ $inv->username ?? '—' }}</td>
                                    <td class="py-1 pe-4 max-w-md truncate" title="{{ $inv->item_name }}">{{ $inv->item_name }}</td>
                                    <td class="py-1 pe-4 text-right whitespace-nowrap font-mono">{{ number_format($inv->order_amount, 0, ',', '.') }} đ</td>
                                    <td class="py-1 whitespace-nowrap">{!! $inv->credited ? '<span class="font-semibold text-red-700">Đã cộng</span>' : '—' !!}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    @if ($invalidCommissionOrders->count() > 20)
                        <p class="mt-1 text-xs text-amber-700">… và {{ $invalidCommissionOrders->count() - 20 }} đơn khác.</p>
                    @endif
                </div>
            </section>
        @endif

        @if ($reelSuspects->isNotEmpty())
            <section id="reel-suspects" class="bg-red-50 border border-red-200 rounded-2xl p-4 text-sm text-red-900 space-y-3" data-testid="reel-suspect-alert">
                <div>
                    <h2 class="font-semibold">🔴 {{ $reelSuspects->count() }} nhóm đơn nghi người khác mua bằng link đã đăng lên Reels</h2>
                    <p class="text-xs text-red-800 mt-1">
                        Link của User cho sản phẩm này đã lên comment Reels công khai, sau đó có nhiều đơn (khác lần bấm link) cùng tính cho User.
                        Có thể User mua nhiều lần, cũng có thể người xem Reels bấm link của User. Hệ thống <b>không tự đổi người hay trừ tiền</b>, chỉ báo để kiểm tra.
                    </p>
                </div>
                @foreach ($reelSuspects as $group)
                    <div class="bg-white/70 rounded-xl p-3 space-y-2" data-testid="reel-suspect-group">
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div class="min-w-0">
                                <p class="font-semibold">{{ $group->username ?? 'User #'.$group->user_id }} — <span class="font-normal">{{ \Illuminate\Support\Str::limit((string) $group->item_name, 70) }}</span></p>
                                <p class="text-xs text-red-800">
                                    Link lên Reels lúc {{ $group->published_at->format('d/m/Y H:i') }}
                                    @if ($group->reel_url)
                                        · <a href="{{ $group->reel_url }}" target="_blank" rel="noopener noreferrer" class="underline">mở Reels</a>
                                    @endif
                                </p>
                            </div>
                            <form method="POST" action="{{ route('admin.tiktok-order-sync.reel-suspect-ack') }}">
                                @csrf
                                <input type="hidden" name="user_id" value="{{ $group->user_id }}">
                                <input type="hidden" name="item_id" value="{{ $group->item_id }}">
                                <input type="hidden" name="key" value="{{ $group->key }}">
                                <button type="submit" class="px-3 py-1.5 rounded-lg bg-white border border-red-300 text-red-800 text-xs font-semibold hover:bg-red-100">✔️ Đã kiểm tra</button>
                            </form>
                        </div>
                        <div class="overflow-x-auto">
                            <table class="w-full text-xs">
                                <thead class="text-red-700 text-left">
                                    <tr>
                                        <th class="py-1 pe-4 font-semibold">Bấm link</th>
                                        <th class="py-1 pe-4 font-semibold">Đặt hàng</th>
                                        <th class="py-1 pe-4 font-semibold">Mã đơn</th>
                                        <th class="py-1 pe-4 font-semibold text-right">SL</th>
                                        <th class="py-1 pe-4 font-semibold">Trạng thái</th>
                                        <th class="py-1 pe-4 font-semibold text-right">Hoàn tiền</th>
                                        <th class="py-1 font-semibold">Ví</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-red-100">
                                    @foreach ($group->orders as $o)
                                        <tr>
                                            <td class="py-1 pe-4 whitespace-nowrap font-mono">{{ $o->clicked_at?->format('d/m H:i:s') ?? '—' }}</td>
                                            <td class="py-1 pe-4 whitespace-nowrap font-mono">{{ $o->ordered_at?->format('d/m H:i') ?? '—' }}</td>
                                            <td class="py-1 pe-4 whitespace-nowrap font-mono">{{ $o->order_id }}</td>
                                            <td class="py-1 pe-4 text-right">{{ $o->quantity }}</td>
                                            <td class="py-1 pe-4 whitespace-nowrap">{{ $o->affiliate_status }}</td>
                                            <td class="py-1 pe-4 text-right whitespace-nowrap font-mono">{{ number_format((float) $o->cashback_amount, 0, ',', '.') }} đ</td>
                                            <td class="py-1 whitespace-nowrap">{!! $o->credited ? '<span class="font-semibold text-red-700">Đã cộng</span>' : '—' !!}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                @endforeach
            </section>
        @elseif (session('success'))
            <div class="bg-emerald-50 border border-emerald-200 rounded-xl p-3 text-sm text-emerald-700">{{ session('success') }}</div>
        @endif

        @include('admin.order-sync.partials._stale-warning', ['alert' => $shopeeAlert, 'testid' => 'shopee-stale-warning', 'emptyNote' => 'Chưa có đơn Shopee nào được cập nhật từ LiveTag.'])
        @include('admin.order-sync.partials._stale-warning', ['alert' => $tiktok, 'testid' => 'tiktok-stale-warning', 'emptyNote' => 'Chưa có đơn TikTok nào được cập nhật.'])
        @include('admin.order-sync.partials._stale-warning', ['alert' => $lazada, 'testid' => 'lazada-stale-warning', 'emptyNote' => 'Chưa có đơn Lazada nào được cập nhật.'])

        {{-- 3. So sánh theo ngày & tháng (đếm đơn theo ngày đặt, giờ VN) --}}
        <section class="bg-white rounded-2xl border border-gray-200 overflow-hidden">
            <div class="px-5 py-4 border-b border-gray-100">
                <h2 class="font-semibold text-gray-900">Số đơn theo ngày &amp; tháng</h2>
                <p class="text-xs text-gray-500 mt-0.5">Theo ngày đặt hàng. So hôm qua với hôm kia vì hôm nay chưa hết ngày và đơn Shopee về trễ một ngày.</p>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="bg-gray-50 text-xs text-gray-500">
                        <tr class="text-right">
                            <th class="px-5 py-2.5 text-left font-semibold">Sàn</th>
                            <th class="px-4 py-2.5 font-semibold">Hôm nay ({{ $todayLabel }})</th>
                            <th class="px-4 py-2.5 font-semibold">Hôm qua ({{ $yesterdayLabel }})</th>
                            <th class="px-4 py-2.5 font-semibold">Hôm kia ({{ $dayBeforeLabel }})</th>
                            <th class="px-4 py-2.5 font-semibold border-r border-gray-200">Hôm qua so hôm kia</th>
                            <th class="px-4 py-2.5 font-semibold">Tháng này ({{ $thisMonthLabel }})</th>
                            <th class="px-4 py-2.5 font-semibold">Tháng trước ({{ $lastMonthLabel }})</th>
                            <th class="px-4 py-2.5 font-semibold border-r border-gray-200">So tháng trước</th>
                            <th class="px-4 py-2.5 font-semibold">Tổng dòng đơn</th>
                            <th class="px-4 py-2.5 font-semibold">Hoàn thành</th>
                            <th class="px-5 py-2.5 font-semibold">Đã hủy</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 tabular-nums">
                        @foreach ($platformKeys as $key => $name)
                            @php $day = $dailyOrders[$key]; $mon = $monthlyOrders[$key]; $st = $stats[$key]; @endphp
                            <tr class="text-right" data-testid="daily-orders-{{ $key }}">
                                <th scope="row" class="px-5 py-3 text-left font-semibold text-gray-900">{{ $name }}</th>
                                <td class="px-4 py-3 font-mono font-semibold">{{ number_format($day['today'], 0, ',', '.') }}</td>
                                <td class="px-4 py-3 font-mono">{{ number_format($day['yesterday'], 0, ',', '.') }}</td>
                                <td class="px-4 py-3 font-mono">{{ number_format($day['day_before'], 0, ',', '.') }}</td>
                                <td class="px-4 py-3 border-r border-gray-100">@include('admin.order-sync.partials._diff', ['d' => $day['diff'], 'p' => $day['pct']])</td>
                                <td class="px-4 py-3 font-mono font-semibold">{{ number_format($mon['this_month'], 0, ',', '.') }}</td>
                                <td class="px-4 py-3 font-mono">{{ number_format($mon['last_month'], 0, ',', '.') }}</td>
                                <td class="px-4 py-3 border-r border-gray-100">@include('admin.order-sync.partials._diff', ['d' => $mon['diff'], 'p' => $mon['pct']])</td>
                                <td class="px-4 py-3 font-mono">{{ number_format($st['total'], 0, ',', '.') }}</td>
                                <td class="px-4 py-3 font-mono text-emerald-700">{{ number_format($st['settled'], 0, ',', '.') }}</td>
                                <td class="px-5 py-3 font-mono text-red-600">{{ number_format($st['refunded'], 0, ',', '.') }}</td>
                            </tr>
                            {{-- Shopee / ShopeeFood: thêm thống kê riêng theo Affiliate ID (tên gợi nhớ) --}}
                            @foreach (($accountStats[$name] ?? []) as $acc)
                                @php $ad = $acc['daily']; $am = $acc['monthly']; $as = $acc['stats']; @endphp
                                <tr class="text-right bg-gray-50/60" data-testid="daily-orders-{{ $key }}-account-{{ $acc['id'] ?? 'none' }}">
                                    <th scope="row" class="ps-9 pe-5 py-2 text-left font-medium text-gray-600 text-xs">↳ {{ $name }} · {{ $acc['name'] }}</th>
                                    <td class="px-4 py-2 font-mono text-xs font-semibold">{{ number_format($ad['today'], 0, ',', '.') }}</td>
                                    <td class="px-4 py-2 font-mono text-xs">{{ number_format($ad['yesterday'], 0, ',', '.') }}</td>
                                    <td class="px-4 py-2 font-mono text-xs">{{ number_format($ad['day_before'], 0, ',', '.') }}</td>
                                    <td class="px-4 py-2 border-r border-gray-100 text-xs">@include('admin.order-sync.partials._diff', ['d' => $ad['diff'], 'p' => $ad['pct']])</td>
                                    <td class="px-4 py-2 font-mono text-xs font-semibold">{{ number_format($am['this_month'], 0, ',', '.') }}</td>
                                    <td class="px-4 py-2 font-mono text-xs">{{ number_format($am['last_month'], 0, ',', '.') }}</td>
                                    <td class="px-4 py-2 border-r border-gray-100 text-xs">@include('admin.order-sync.partials._diff', ['d' => $am['diff'], 'p' => $am['pct']])</td>
                                    <td class="px-4 py-2 font-mono text-xs">{{ number_format($as['total'], 0, ',', '.') }}</td>
                                    <td class="px-4 py-2 font-mono text-xs text-emerald-700">{{ number_format($as['settled'], 0, ',', '.') }}</td>
                                    <td class="px-5 py-2 font-mono text-xs text-red-600">{{ number_format($as['refunded'], 0, ',', '.') }}</td>
                                </tr>
                            @endforeach
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>

        {{-- 4. Đơn gần đây --}}
        <section id="recent-orders" class="bg-white rounded-2xl border border-gray-200 overflow-hidden" data-testid="recent-orders">
            <div class="px-5 py-4 border-b border-gray-100 space-y-3">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <h2 class="font-semibold text-gray-900">Đơn gần đây</h2>
                    <span class="text-xs text-gray-500">50 dòng/trang · nền vàng = đơn Shopee thời trang (có thể cào xu)</span>
                </div>
                {{-- Lọc sàn: giữ nguyên các tham số khác của trang, về trang 1. --}}
                <div class="flex gap-2 overflow-x-auto" data-testid="recent-platform-filter">
                    @foreach (array_merge([null], $recentPlatforms) as $pf)
                        @php $pfActive = $recentPlatform === $pf; @endphp
                        <a href="{{ request()->fullUrlWithQuery(['recent_platform' => $pf, 'recent_page' => null]) }}#recent-orders"
                           @if ($pfActive) aria-current="page" @endif
                           class="shrink-0 whitespace-nowrap rounded-full border px-3 py-1.5 text-xs font-semibold {{ $pfActive ? 'border-emerald-700 bg-emerald-700 text-white' : 'border-gray-300 text-gray-700 hover:bg-gray-50' }}">{{ $pf ?? 'Tất cả' }}</a>
                    @endforeach
                </div>
            </div>

            @if ($recentOrders->isEmpty())
                <p class="px-5 py-4 text-sm text-gray-500">{{ $recentPlatform ? 'Chưa có đơn '.$recentPlatform.' nào được đồng bộ.' : 'Chưa có đơn TikTok / Lazada / ShopeeFood / Shopee nào được đồng bộ.' }}</p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-sm min-w-[1200px]">
                        <thead class="bg-gray-50 text-left text-xs text-gray-500">
                            <tr>
                                <th class="px-5 py-2.5 font-semibold">Ngày đặt</th>
                                <th class="px-3 py-2.5 font-semibold" title="Lúc đơn được đồng bộ về hệ thống lần đầu">Đồng bộ lúc</th>
                                <th class="px-3 py-2.5 font-semibold">Người dùng</th>
                                <th class="px-3 py-2.5 font-semibold">Sàn</th>
                                <th class="px-3 py-2.5 font-semibold">Affiliate ID</th>
                                <th class="px-3 py-2.5 font-semibold">Sản phẩm</th>
                                <th class="px-3 py-2.5 text-right font-semibold">Giá trị đơn</th>
                                <th class="px-3 py-2.5 text-right font-semibold">HH sàn</th>
                                <th class="px-3 py-2.5 text-right font-semibold">HH người bán</th>
                                <th class="px-3 py-2.5 text-right font-semibold">Tổng HH</th>
                                <th class="px-3 py-2.5 text-right font-semibold">Cashback</th>
                                <th class="px-3 py-2.5 font-semibold">Trạng thái</th>
                                <th class="px-5 py-2.5 font-semibold">Order ID</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 text-gray-700">
                            @foreach ($recentOrders as $order)
                                @php
                                    $cutoffv = \Carbon\Carbon::parse('2026-10-25 00:00:00', config('app.timezone', 'Asia/Ho_Chi_Minh'));
                                    $orderedAtv = $order->ordered_at ? \Carbon\Carbon::parse($order->ordered_at) : null;
                                    $isShopeeFrom25v = $order->platform === 'Shopee' && $orderedAtv && $orderedAtv->gte($cutoffv);

                                    $shopeeRate = $order->shopee_commission_rate ?? null;
                                    $sellerRate = $order->seller_commission_rate ?? null;
                                    $shopeeVerified = ! empty($order->shopee_commission_rate_verified);
                                    $sellerVerified = ! empty($order->seller_commission_rate_verified);

                                    if (isset($order->shopee_commission_rate_link) && $isShopeeFrom25v) { $shopeeRate = $order->shopee_commission_rate_link; $shopeeVerified = true; }
                                    if (isset($order->seller_commission_rate_link) && $isShopeeFrom25v) { $sellerRate = $order->seller_commission_rate_link; $sellerVerified = true; }

                                    $norm = function ($r) { if ($r === null || $r === '') return null; $r = (float) $r; if ($r > 1) $r /= 100; return $r < 0 ? null : $r; };
                                    $shopeeRate = $norm($shopeeRate);
                                    $sellerRate = $norm($sellerRate);

                                    if ($isShopeeFrom25v) {
                                        // Từ 25/10: tỉ lệ đã được điền tự động vào DB (đơn amount 0 = 0%), lưu dạng %.
                                        $stored = (float) ($order->shopee_commission_rate ?? 0) + (float) ($order->seller_commission_rate ?? 0);
                                        if ($stored > 0 || ! empty($order->commission_rate_source)) {
                                            $shopeeRate = (float) $order->shopee_commission_rate / 100;
                                            $sellerRate = (float) $order->seller_commission_rate / 100;
                                            $shopeeVerified = $sellerVerified = true;
                                        }
                                        $showShopee = $shopeeRate !== null && $shopeeVerified;
                                        $showSeller = $sellerRate !== null && $sellerVerified;
                                    } else {
                                        $showShopee = $shopeeRate !== null;
                                        $showSeller = $sellerRate !== null;
                                    }
                                    $pct = fn ($r) => number_format($r * 100, 2, ',', '.').'%';
                                    $shopeeRateDisplay = $showShopee ? $pct($shopeeRate) : '—';
                                    $sellerRateDisplay = $showSeller ? $pct($sellerRate) : '—';
                                    $totalRateDisplay = ($showShopee || $showSeller) ? $pct(($showShopee ? $shopeeRate : 0) + ($showSeller ? $sellerRate : 0)) : '—';

                                    // Đơn thời trang (cào xu): theo ngành gốc; dòng chưa có mã ngành tạm theo HH sàn 7%.
                                    $isFashion = $order->platform === 'Shopee' && ($order->shopee_root_cat_id !== null
                                        ? \App\Services\ProductDataService::isFashionCategory([$order->shopee_root_cat_id])
                                        : ($shopeeRate !== null && abs($shopeeRate - 0.07) < 0.0001));
                                    $itemName = (string) ($order->item_name ?? '');
                                @endphp
                                <tr class="{{ $isFashion ? 'bg-amber-50/60' : '' }}">
                                    <td class="px-5 py-2 align-top text-xs font-mono whitespace-nowrap">{{ $order->ordered_at ? \Illuminate\Support\Carbon::parse($order->ordered_at)->format('d/m/Y H:i') : '—' }}</td>
                                    <td class="px-3 py-2 align-top text-xs font-mono whitespace-nowrap text-gray-500" data-testid="order-synced-at">{{ $order->created_at ? $order->created_at->format('d/m/Y H:i') : '—' }}</td>
                                    <td class="px-3 py-2 align-top text-xs break-words">{{ $order->username }}</td>
                                    <td class="px-3 py-2 align-top text-xs whitespace-nowrap">
                                        {{ $order->platform }}
                                        @if ($isFashion)<span class="ms-1 inline-flex px-1.5 py-0.5 rounded text-[11px] font-semibold bg-amber-100 text-amber-800">Thời trang</span>@endif
                                    </td>
                                    <td class="px-3 py-2 align-top text-xs whitespace-nowrap" data-testid="order-affiliate-account">
                                        {{-- Chỉ Shopee / ShopeeFood có Affiliate ID riêng; đơn chưa có nhãn hiện "—". --}}
                                        @if (in_array($order->platform, ['Shopee', 'ShopeeFood'], true) && $order->affiliateAccount)
                                            {{ $order->affiliateAccount->name }}
                                        @elseif (in_array($order->platform, ['Shopee', 'ShopeeFood'], true) && $order->affiliate_account_id)
                                            <span class="text-gray-400">ID đã xoá</span>
                                        @else
                                            <span class="text-gray-300">—</span>
                                        @endif
                                    </td>
                                    <td class="px-3 py-2 align-top text-xs max-w-[28rem]" title="{{ $itemName }}">
                                        <span class="line-clamp-2">{{ $itemName }}</span>
                                        @if ($order->category_l1)<span class="block text-[11px] text-gray-400 truncate">{{ $order->category_l1 }}</span>@endif
                                    </td>
                                    <td class="px-3 py-2 align-top text-right font-mono text-xs whitespace-nowrap">{{ number_format((float) $order->order_amount, 0, ',', '.') }} đ</td>
                                    <td class="px-3 py-2 align-top text-right font-mono text-xs">{{ $shopeeRateDisplay }}</td>
                                    <td class="px-3 py-2 align-top text-right font-mono text-xs">{{ $sellerRateDisplay }}</td>
                                    <td class="px-3 py-2 align-top text-right font-mono text-xs">{{ $totalRateDisplay }}</td>
                                    <td class="px-3 py-2 align-top text-right font-mono text-xs whitespace-nowrap">
                                        @if ((float) $order->cashback_amount > 0)
                                            <span class="{{ $order->affiliate_status === 'Hoàn thành' ? 'text-emerald-700 font-semibold' : 'text-amber-600' }}">{{ number_format((float) $order->cashback_amount, 0, ',', '.') }} đ</span>
                                        @else
                                            <span class="text-gray-300">—</span>
                                        @endif
                                    </td>
                                    <td class="px-3 py-2 align-top">
                                        <span class="inline-flex px-2 py-0.5 rounded-full text-xs font-semibold whitespace-nowrap {{ ['Hoàn thành' => 'bg-emerald-100 text-emerald-700', 'Đã hủy' => 'bg-red-100 text-red-700', 'Không hợp lệ' => 'bg-orange-100 text-orange-700'][$order->displayStatus()] ?? 'bg-gray-100 text-gray-600' }}">{{ $order->displayStatus() }}</span>
                                    </td>
                                    <td class="px-5 py-2 align-top font-mono text-xs break-all">{{ $order->order_id }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
            @if ($recentOrders->total() > 0)
                <div class="px-5 py-3 border-t border-gray-100 flex items-center justify-between gap-3 text-sm" data-testid="recent-orders-pager">
                    <span class="text-xs text-gray-500 whitespace-nowrap">Dòng {{ number_format($recentOrders->firstItem() ?? 0, 0, ',', '.') }}–{{ number_format($recentOrders->lastItem() ?? 0, 0, ',', '.') }} / {{ number_format($recentOrders->total(), 0, ',', '.') }}</span>
                    <div class="flex gap-2">
                        @if ($recentOrders->onFirstPage())
                            <span class="inline-flex min-h-[40px] items-center rounded-lg border border-gray-200 px-3 text-gray-300">‹ Trước</span>
                        @else
                            <a href="{{ $recentOrders->previousPageUrl() }}" class="inline-flex min-h-[40px] items-center rounded-lg border border-gray-300 px-3 font-semibold text-gray-700 hover:bg-gray-50">‹ Trước</a>
                        @endif
                        @if ($recentOrders->hasMorePages())
                            <a href="{{ $recentOrders->nextPageUrl() }}" data-testid="recent-orders-next" class="inline-flex min-h-[40px] items-center rounded-lg border border-emerald-700 bg-emerald-700 px-3 font-semibold text-white hover:bg-emerald-800">50 đơn tiếp ›</a>
                        @else
                            <span class="inline-flex min-h-[40px] items-center rounded-lg border border-gray-200 px-3 text-gray-300">50 đơn tiếp ›</span>
                        @endif
                    </div>
                </div>
            @endif
        </section>

        {{-- 5. Hoa hồng theo tháng --}}
        <section class="bg-white rounded-2xl border border-gray-200 overflow-hidden">
            <div class="px-5 py-4 border-b border-gray-100 flex flex-col md:flex-row md:items-center md:justify-between gap-3">
                <div>
                    <h2 class="font-semibold text-gray-900">Hoa hồng theo tháng</h2>
                    <p class="text-xs text-gray-500 mt-0.5">Lọc theo ngày đặt hàng; đếm đơn duy nhất theo sàn + order_id. Thuế ước tính 10%.</p>
                </div>
                <form method="GET" class="flex flex-wrap items-center gap-2">
                    <input type="hidden" name="platform" value="{{ request('platform') }}">
                    <input type="hidden" name="affiliate_status" value="{{ request('affiliate_status') }}">
                    <input type="hidden" name="sub_id1" value="{{ request('sub_id1') }}">
                    <select name="month" aria-label="Tháng" class="text-sm border-gray-300 rounded-lg py-1.5">
                        @for ($m = 1; $m <= 12; $m++)
                            <option value="{{ $m }}" @selected($summaryMonth == $m)>Tháng {{ $m }}</option>
                        @endfor
                    </select>
                    <select name="year" aria-label="Năm" class="text-sm border-gray-300 rounded-lg py-1.5">
                        @for ($y = (int) now()->format('Y'); $y >= 2023; $y--)
                            <option value="{{ $y }}" @selected($summaryYear == $y)>{{ $y }}</option>
                        @endfor
                    </select>
                    <button class="px-4 py-1.5 text-sm font-semibold bg-gray-900 text-white rounded-lg hover:bg-gray-700">Xem</button>
                </form>
            </div>
            @php
                $taxRate = 0.10;
                $commissionRows = collect(['TikTok', 'Lazada', 'ShopeeFood', 'Shopee'])->mapWithKeys(fn ($pl) => [$pl => $monthlyByPlatform[$pl] ?? null])->put('Tất cả sàn', $monthlySummary ?? null);
            @endphp
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="bg-gray-50 text-xs text-gray-500">
                        <tr class="text-right">
                            <th class="px-5 py-2.5 text-left font-semibold">Sàn</th>
                            <th class="px-4 py-2.5 font-semibold">Số đơn duy nhất</th>
                            <th class="px-4 py-2.5 font-semibold">Tổng giá trị đơn hàng</th>
                            <th class="px-4 py-2.5 font-semibold">Tổng hoa hồng gộp</th>
                            <th class="px-4 py-2.5 font-semibold">Cashback đã ghi nhận/trả</th>
                            <th class="px-4 py-2.5 font-semibold">Thuế ước tính (10%)</th>
                            <th class="px-5 py-2.5 font-semibold">Còn lại sau thuế và cashback</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 tabular-nums">
                        @foreach ($commissionRows as $pl => $row)
                            @php $g = (float) ($row->total_commission ?? 0); $c = (float) ($row->total_cashback ?? 0); $isTotal = $pl === 'Tất cả sàn'; @endphp
                            <tr class="text-right {{ $isTotal ? 'bg-gray-50 font-semibold' : '' }}">
                                <th scope="row" class="px-5 py-3 text-left {{ $isTotal ? 'font-bold' : 'font-semibold' }} text-gray-900">{{ $pl }}</th>
                                <td class="px-4 py-3 font-mono">{{ number_format($row->total_orders ?? 0, 0, ',', '.') }}</td>
                                <td class="px-4 py-3 font-mono">{{ number_format($row->total_order_amount ?? 0, 0, ',', '.') }} đ</td>
                                <td class="px-4 py-3 font-mono">{{ number_format($g, 0, ',', '.') }} đ</td>
                                <td class="px-4 py-3 font-mono">{{ number_format($c, 0, ',', '.') }} đ</td>
                                <td class="px-4 py-3 font-mono">{{ number_format($g * $taxRate, 0, ',', '.') }} đ</td>
                                <td class="px-5 py-3 font-mono {{ $g - $g * $taxRate - $c < 0 ? 'text-red-600' : 'text-gray-900' }}">{{ number_format($g - $g * $taxRate - $c, 0, ',', '.') }} đ</td>
                            </tr>
                            {{-- Shopee / ShopeeFood: thêm thống kê riêng theo Affiliate ID (tên gợi nhớ) --}}
                            @foreach (($accountStats[$pl] ?? []) as $acc)
                                @php $af = $acc['finance']; $ag = (float) ($af->total_commission ?? 0); $ac = (float) ($af->total_cashback ?? 0); @endphp
                                <tr class="text-right bg-gray-50/60" data-testid="commission-{{ $pl }}-account-{{ $acc['id'] ?? 'none' }}">
                                    <th scope="row" class="ps-9 pe-5 py-2 text-left font-medium text-gray-600 text-xs">↳ {{ $pl }} · {{ $acc['name'] }}</th>
                                    <td class="px-4 py-2 font-mono text-xs">{{ number_format($af->total_orders ?? 0, 0, ',', '.') }}</td>
                                    <td class="px-4 py-2 font-mono text-xs">{{ number_format($af->total_order_amount ?? 0, 0, ',', '.') }} đ</td>
                                    <td class="px-4 py-2 font-mono text-xs">{{ number_format($ag, 0, ',', '.') }} đ</td>
                                    <td class="px-4 py-2 font-mono text-xs">{{ number_format($ac, 0, ',', '.') }} đ</td>
                                    <td class="px-4 py-2 font-mono text-xs">{{ number_format($ag * $taxRate, 0, ',', '.') }} đ</td>
                                    <td class="px-5 py-2 font-mono text-xs {{ $ag - $ag * $taxRate - $ac < 0 ? 'text-red-600' : 'text-gray-900' }}">{{ number_format($ag - $ag * $taxRate - $ac, 0, ',', '.') }} đ</td>
                                </tr>
                            @endforeach
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>

        {{-- 6. Backup database --}}
        @php
            $backupBadge = fn ($s) => ['SUCCESS' => 'bg-emerald-100 text-emerald-700', 'FAILED' => 'bg-red-100 text-red-700', 'PENDING' => 'bg-amber-100 text-amber-700'][$s] ?? 'bg-gray-100 text-gray-600';
        @endphp
        <details class="bg-white rounded-2xl border border-gray-200 p-5 group" @if ($backupStatus['readable'] && ($backupStatus['last_backup']['status'] ?? null) === 'FAILED') open @endif>
            <summary class="cursor-pointer flex flex-wrap items-center justify-between gap-2">
                <span class="font-semibold text-gray-900">Backup database</span>
                <span class="text-sm text-gray-600">{{ $backupStatus['readable'] ? $backupStatus['headline'] : 'Không đọc được trạng thái backup hiện tại.' }} <span class="text-xs text-gray-400">· tự động 01:30 &amp; 13:30</span></span>
            </summary>

            <div class="mt-4">
                @unless ($backupStatus['readable'])
                    <p class="text-xs text-gray-500">File báo cáo chưa được tạo hoặc chưa thể đọc. Kiểm tra script backup (scripts/database-backup) sau lần chạy theo lịch tiếp theo.</p>
                @else
                    <div class="grid gap-4 md:grid-cols-2">
                        <div class="border border-gray-100 rounded-xl p-4">
                            <div class="flex items-center justify-between mb-2">
                                <span class="text-xs font-semibold text-gray-500">Backup trên máy</span>
                                <span class="inline-flex px-2 py-0.5 rounded-full text-xs font-semibold {{ $backupBadge($backupStatus['last_backup']['status']) }}">{{ $backupStatus['last_backup']['label'] }}</span>
                            </div>
                            @if ($backupStatus['last_backup']['status'] === 'UNKNOWN')
                                <p class="text-sm text-gray-500">Chưa có thông tin.</p>
                            @else
                                <dl class="text-sm space-y-1">
                                    <div class="flex justify-between"><dt class="text-gray-500">Thời điểm</dt><dd class="font-mono text-xs">{{ $backupStatus['last_backup']['time'] ? $fmt($backupStatus['last_backup']['time']) : '—' }}</dd></div>
                                    <div class="flex justify-between"><dt class="text-gray-500">Set</dt><dd class="font-mono text-xs break-all">{{ $backupStatus['last_backup']['set_id'] ?? '—' }}</dd></div>
                                    <div class="flex justify-between"><dt class="text-gray-500">Số CSDL</dt><dd class="font-mono text-xs">{{ $backupStatus['last_backup']['db_count'] }}</dd></div>
                                    <div class="flex justify-between"><dt class="text-gray-500">Dung lượng</dt><dd class="font-mono text-xs">{{ number_format($backupStatus['last_backup']['total_size'] / 1048576, 2, ',', '.') }} MB</dd></div>
                                </dl>
                                @if ($backupStatus['last_backup']['error'])<p class="mt-2 text-xs text-red-600 break-words">{{ $backupStatus['last_backup']['error'] }}</p>@endif
                            @endif
                        </div>
                        <div class="border border-gray-100 rounded-xl p-4">
                            <div class="flex items-center justify-between mb-2">
                                <span class="text-xs font-semibold text-gray-500">OneDrive</span>
                                <span class="inline-flex px-2 py-0.5 rounded-full text-xs font-semibold {{ $backupBadge($backupStatus['onedrive']['status']) }}">{{ $backupStatus['onedrive']['label'] }}</span>
                            </div>
                            @if ($backupStatus['onedrive']['status'] === 'SUCCESS')
                                <dl class="text-sm space-y-1">
                                    <div class="flex justify-between"><dt class="text-gray-500">File đã xác minh</dt><dd class="font-mono text-xs">{{ $backupStatus['onedrive']['verified_count'] }}</dd></div>
                                    <div class="flex justify-between"><dt class="text-gray-500">Thời điểm</dt><dd class="font-mono text-xs">{{ $backupStatus['onedrive']['time'] ? $fmt($backupStatus['onedrive']['time']) : '—' }}</dd></div>
                                    <div class="flex justify-between"><dt class="text-gray-500">Set</dt><dd class="font-mono text-xs break-all">{{ $backupStatus['onedrive']['set_id'] ?? '—' }}</dd></div>
                                </dl>
                                <p class="mt-2 text-xs text-amber-700 bg-amber-50 border border-amber-200 rounded-lg px-2 py-1.5">{{ $backupStatus['cloud_sync']['note'] }}</p>
                            @elseif ($backupStatus['onedrive']['status'] === 'PENDING')
                                <p class="text-sm text-gray-500">Đang chờ sao chép sang OneDrive.</p>
                            @elseif ($backupStatus['onedrive']['status'] === 'FAILED')
                                <p class="text-sm text-gray-500">Lần thử trước gặp lỗi.</p>
                                @if ($backupStatus['onedrive']['error'])<p class="mt-2 text-xs text-red-600 break-words">{{ $backupStatus['onedrive']['error'] }}</p>@endif
                            @else
                                <p class="text-sm text-gray-500">Chưa có thông tin.</p>
                            @endif
                        </div>
                    </div>
                    <p class="text-xs text-gray-400 mt-3">Thư mục đích nằm trong vùng đồng bộ OneDrive trên cùng máy. Việc đã tải lên cloud không xác minh tự động được; backup gốc trên máy không bị thay đổi.</p>
                @endunless
            </div>
        </details>
    </div>
</x-app-layout>
