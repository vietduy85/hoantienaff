@use('App\Models\SocialReel')
@use('App\Models\SocialReelComment')
<x-app-layout>
    <x-slot name="header">
        <h2 class="font-bold text-2xl text-gray-800 leading-tight tracking-tight">
            🎬 {{ __('Kho Reels (comment link hoàn tiền)') }}
        </h2>
    </x-slot>

    <div class="py-6 px-4 max-w-4xl mx-auto space-y-4">
        @if (session('success'))
            <div class="bg-emerald-50 border border-emerald-200 rounded-xl p-4 text-sm text-emerald-700">{{ session('success') }}</div>
        @endif
        @if (session('error'))
            <div class="bg-red-50 border border-red-200 rounded-xl p-4 text-sm text-red-700">{{ session('error') }}</div>
        @endif
        @if ($errors->any())
            <div class="bg-red-50 border border-red-200 rounded-xl p-4 text-sm text-red-700">
                <ul class="list-disc list-inside space-y-0.5">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        {{-- Thống kê nhanh kho Reels (kho của Affiliate ID đang chạy) --}}
        <div class="space-y-3" data-testid="reel-stats">
        <div class="grid grid-cols-2 gap-3">
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-4">
                <p class="text-sm text-gray-500">Reels còn dùng được</p>
                <p class="text-2xl font-bold tracking-tight {{ $reelStats['available'] === 0 ? 'text-red-700' : 'text-gray-900' }}" data-testid="reel-stats-available">{{ number_format($reelStats['available'], 0, ',', '.') }}</p>
                <p class="text-xs text-gray-500 mt-0.5 whitespace-nowrap">/ {{ number_format($reelStats['usable'], 0, ',', '.') }} Reels đang bật</p>
            </div>
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-4">
                <p class="text-sm text-gray-500">Comment còn trống</p>
                <p class="text-2xl font-bold tracking-tight {{ $reelStats['free'] === 0 ? 'text-red-700' : 'text-gray-900' }}" data-testid="reel-stats-free">{{ number_format($reelStats['free'], 0, ',', '.') }}</p>
                <p class="text-xs text-gray-500 mt-0.5 whitespace-nowrap">quota {{ $reelStats['quota'] }}/Reels</p>
            </div>
        </div>
        <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
            @foreach ($reelStats['periods'] as $i => $p)
                @php
                    $diff = $p['count'] - $p['prev'];
                    $pct = $p['prev'] > 0 ? round($diff / $p['prev'] * 100) : null;
                @endphp
                <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-4" data-testid="reel-stats-period">
                    <p class="text-sm text-gray-500">Comment {{ mb_strtolower($p['label']) }}</p>
                    <p class="text-2xl font-bold text-gray-900 tracking-tight">
                        {{ number_format($p['count'], 0, ',', '.') }}
                        <span class="text-xs font-medium text-gray-500 whitespace-nowrap">trên {{ $p['reels'] }} Reels</span>
                    </p>
                    <p class="text-xs mt-1 flex flex-wrap items-center gap-x-1.5 gap-y-1">
                        @if ($diff > 0)
                            <span class="px-1.5 py-0.5 rounded-full bg-emerald-50 text-emerald-800 font-semibold">▲ +{{ $diff }}{{ $pct !== null ? ' ('.$pct.'%)' : '' }}</span>
                        @elseif ($diff < 0)
                            <span class="px-1.5 py-0.5 rounded-full bg-red-50 text-red-700 font-semibold">▼ {{ $diff }}{{ $pct !== null ? ' ('.$pct.'%)' : '' }}</span>
                        @else
                            <span class="px-1.5 py-0.5 rounded-full bg-gray-100 text-gray-600 font-semibold">= bằng</span>
                        @endif
                        <span class="text-gray-500 whitespace-nowrap">so cùng kỳ {{ $p['prevLabel'] }} ({{ $p['prev'] }})</span>
                    </p>
                    <p class="text-xs text-gray-500 mt-1 whitespace-nowrap">Cả {{ $p['prevLabel'] }}: {{ number_format($p['prevFull'], 0, ',', '.') }}</p>
                </div>
            @endforeach
        </div>
        </div>

        {{-- Quét Reels tự động --}}
        <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-4 space-y-3" data-testid="reel-scan">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h3 class="font-semibold text-gray-800">🔎 Quét Reels tự động</h3>
                    <p class="text-xs text-gray-500">Lấy Reels từ Page / Instagram đã kết nối, chỉ hiện Reels mới, Reels đã có trong kho được bỏ qua.</p>
                </div>
                <form method="POST" action="{{ route('admin.social-reels.scan') }}">
                    @csrf
                    <button type="submit" class="px-4 py-2 bg-sky-500 hover:bg-sky-600 text-white text-sm font-medium rounded-xl">Quét Reels</button>
                </form>
            </div>

            @if ($scan)
                @foreach ($scan['errors'] as $platform => $message)
                    <p class="text-xs text-red-600">⚠ {{ SocialReel::PLATFORMS[$platform] ?? $platform }}: {{ $message }}</p>
                @endforeach
                <p class="text-xs text-gray-600" data-testid="scan-summary">
                    Quét lúc {{ $scan['at'] }}:
                    @foreach ($scan['scanned'] as $platform => $count)
                        {{ SocialReel::PLATFORMS[$platform] ?? $platform }} {{ $count }} Reels ·
                    @endforeach
                    <b class="text-emerald-700">{{ count($scan['new']) }} mới</b>, {{ $scan['skipped'] }} đã có trong kho (bỏ qua).
                </p>

                @if (count($scan['new']))
                    <form method="POST" action="{{ route('admin.social-reels.scan-import') }}" class="space-y-3"
                          x-data="{ all: true, toggle() { this.all = !this.all; this.$root.querySelectorAll('input[name=&quot;ids[]&quot;]').forEach(c => c.checked = this.all); } }">
                        @csrf
                        <ul class="divide-y divide-gray-100 border border-gray-100 rounded-xl text-xs" data-testid="scan-new-list">
                            @foreach ($scan['new'] as $id => $item)
                                <li class="p-2.5">
                                    <label class="flex items-start gap-2 cursor-pointer">
                                        <input type="checkbox" name="ids[]" value="{{ $id }}" checked class="mt-0.5 rounded border-gray-300 text-emerald-500">
                                        <span class="min-w-0">
                                            <span class="px-1.5 py-0.5 rounded-full font-medium {{ $item['platform'] === SocialReel::FACEBOOK ? 'bg-sky-100 text-sky-800' : 'bg-pink-100 text-pink-800' }}">{{ SocialReel::PLATFORMS[$item['platform']] ?? $item['platform'] }}</span>
                                            <span class="text-gray-500">{{ $item['created_at'] ? \Illuminate\Support\Carbon::parse($item['created_at'])->format('d/m/Y') : '' }}</span>
                                            <span class="block text-gray-800 break-words">{{ $item['title'] ?: 'Không có mô tả' }}</span>
                                            <span class="block text-sky-700 break-all">{{ $item['permalink'] }}</span>
                                        </span>
                                    </label>
                                </li>
                            @endforeach
                        </ul>
                        <div class="flex flex-wrap items-end gap-3">
                            <div class="flex-1 min-w-[12rem]">
                                <label class="block text-xs font-medium text-gray-700 mb-1">Từ khoá chung (không bắt buộc)</label>
                                <input type="text" name="keywords" maxlength="500" placeholder="Trống = Reels chung" class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg">
                            </div>
                            <button type="button" @click="toggle()" class="px-3 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 text-xs font-medium rounded-lg">Chọn / bỏ chọn tất cả</button>
                            <button type="submit" class="px-4 py-2 bg-emerald-500 hover:bg-emerald-600 text-white text-sm font-medium rounded-xl">Nhập Reels đã chọn</button>
                        </div>
                    </form>
                @else
                    <p class="text-sm text-gray-500">Không có Reels mới.</p>
                @endif
            @endif
        </div>

        {{-- Kết quả lần nhập hàng loạt gần nhất --}}
        @if (session('bulk_report'))
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-4" data-testid="bulk-report">
                <h3 class="font-semibold text-gray-800 mb-2">Kết quả nhập</h3>
                <ul class="space-y-1 text-xs">
                    @foreach (session('bulk_report') as $row)
                        @php
                            $badge = match ($row['status']) {
                                'verified' => 'bg-emerald-100 text-emerald-800',
                                'unverified' => 'bg-amber-100 text-amber-800',
                                default => 'bg-gray-100 text-gray-600',
                            };
                            $label = ['verified' => 'Đã xác minh', 'unverified' => 'Chưa xác minh', 'skipped' => 'Bỏ qua'][$row['status']] ?? $row['status'];
                        @endphp
                        <li class="flex flex-wrap items-start gap-2">
                            <span class="shrink-0 px-2 py-0.5 rounded-full font-medium {{ $badge }}">{{ $label }}</span>
                            <span class="min-w-0 break-all text-gray-700">{{ $row['url'] }}</span>
                            <span class="text-gray-500">— {{ $row['message'] }}</span>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif

        {{-- Nhập nhiều Reels một lần --}}
        <form method="POST" action="{{ route('admin.social-reels.bulk') }}" class="bg-white rounded-2xl shadow-sm border border-gray-100 p-4 space-y-4"
              x-data="{ links: @js((string) old('links', '')), get count() { return this.links.split(/\r?\n/).filter(l => l.trim()).length; } }">
            @csrf
            <h3 class="font-semibold text-gray-800">+ Thêm Reels (nhập nhiều link)</h3>
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Danh sách link Reels <span class="text-red-500">*</span></label>
                <textarea name="links" rows="8" required x-model="links"
                          @input="const v = links.replace(/%0D%0A|%0A|%0D/gi, '\n').replace(/([^\s])(?=https?:\/\/)/gi, '$1\n'); if (v !== links) links = v"
                          placeholder="Mỗi dòng 1 link, tự nhận Facebook / Instagram:&#10;https://www.facebook.com/reel/123456789&#10;https://www.instagram.com/reel/AbCdEf/ | nồi chiên, air fryer"
                          class="w-full px-3 py-2 text-sm font-mono border border-gray-300 rounded-lg"></textarea>
                <div class="mt-1 flex flex-wrap gap-2 text-xs text-gray-400">
                    <span>Thêm <code>| từ khoá</code> sau link để đặt từ khoá riêng cho Reels đó. Tối đa {{ \App\Http\Controllers\Admin\SocialReelController::BULK_MAX }} link mỗi lần.</span>
                    <span class="ml-auto" :class="count > {{ \App\Http\Controllers\Admin\SocialReelController::BULK_MAX }} ? 'text-red-600 font-semibold' : ''" x-text="count + ' link'"></span>
                </div>
            </div>
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Từ khoá chung</label>
                <input type="text" name="keywords" maxlength="500" value="{{ old('keywords') }}" placeholder="Áp dụng cho các dòng không ghi từ khoá riêng. Trống = Reels chung"
                       class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg">
            </div>
            <button type="submit" class="px-4 py-2 bg-emerald-500 hover:bg-emerald-600 text-white text-sm font-medium rounded-xl"
                    x-bind:disabled="count === 0 || count > {{ \App\Http\Controllers\Admin\SocialReelController::BULK_MAX }}" x-bind:class="count === 0 || count > {{ \App\Http\Controllers\Admin\SocialReelController::BULK_MAX }} ? 'opacity-50' : ''">
                Thêm và xác minh <span x-text="count ? count + ' Reels' : ''"></span>
            </button>
        </form>

        {{-- Thêm 1 Reels (khi cần nhập Media ID / tên gợi nhớ) --}}
        <details class="bg-white rounded-2xl shadow-sm border border-gray-100 p-4 group">
            <summary class="cursor-pointer font-semibold text-gray-800">+ Thêm 1 Reels kèm Media ID / tên gợi nhớ</summary>
        <form method="POST" action="{{ route('admin.social-reels.store') }}" class="space-y-4 mt-4">
            @csrf
            <div class="grid grid-cols-1 md:grid-cols-4 gap-4">
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Nền tảng</label>
                    <select name="platform" class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg">
                        @foreach (SocialReel::PLATFORMS as $key => $label)
                            <option value="{{ $key }}" @selected(old('platform') === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="md:col-span-3">
                    <label class="block text-sm font-medium text-gray-700 mb-1">Link Reels <span class="text-red-500">*</span></label>
                    <input type="url" name="permalink" required maxlength="500" value="{{ old('permalink') }}"
                           placeholder="https://www.facebook.com/reel/123… hoặc https://www.instagram.com/reel/ABC…"
                           class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg">
                </div>
            </div>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Tên gợi nhớ</label>
                    <input type="text" name="title" maxlength="150" value="{{ old('title') }}" class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Từ khoá sản phẩm</label>
                    <input type="text" name="keywords" maxlength="500" value="{{ old('keywords') }}" placeholder="VD: nồi chiên, air fryer"
                           class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg">
                    <p class="mt-1 text-xs text-gray-400">Trống = Reels chung cho mọi sản phẩm.</p>
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Media ID (không bắt buộc)</label>
                    <input type="text" name="media_id" maxlength="64" value="{{ old('media_id') }}" class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg">
                    <p class="mt-1 text-xs text-gray-400">Chỉ cần khi link dạng rút gọn không đọc được ID.</p>
                </div>
            </div>
            <button type="submit" class="px-4 py-2 bg-emerald-500 hover:bg-emerald-600 text-white text-sm font-medium rounded-xl">Thêm và xác minh</button>
        </form>
        </details>

        @include('admin.social-reels.partials.account-switcher')

        <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-4 text-sm space-y-1.5" data-testid="reels-status">
            <p>
                Tính năng trên trang chủ:
                @if ($enabled)
                    <b class="text-emerald-700">Đang bật</b>
                @else
                    <b class="text-gray-600">Đang tắt</b>
                @endif
            </p>
            @foreach (SocialReel::PLATFORMS as $key => $label)
                <p>Meta API {{ $label }}:
                    @if ($configured[$key])
                        <b class="text-emerald-700">Đã cấu hình</b>
                    @else
                        <b class="text-amber-700">Chưa cấu hình</b>
                    @endif
                </p>
            @endforeach
            <p class="text-xs text-gray-500 pt-1">
                Chỉ thêm Reels do chính Page Facebook / tài khoản Instagram Professional của HoanTien đăng.
                Hệ thống kiểm tra qua Meta API, Reels không thuộc tài khoản đã kết nối sẽ không được dùng.
            </p>
        </div>

        {{-- Khuyến mãi Facebook / Instagram so với tỉ lệ Shopee --}}
        @if ($canEditApi)
            <form method="POST" action="{{ route('admin.social-reels.promo') }}" class="bg-white rounded-2xl shadow-sm border border-gray-100 p-4 space-y-3" data-testid="reel-promo">
                @csrf
                @method('PUT')
                <h3 class="text-sm font-bold text-gray-800">Khuyến mãi Facebook / Instagram</h3>
                <p class="text-xs text-gray-500">
                    HH Sàn Shopee gấp bao nhiêu lần (VD 3), nhưng không vượt <b>trần %</b> giá sản phẩm (để trống = {{ str_replace('.', ',', \App\Services\Social\ReelRefundEstimator::DEFAULT_MAX_RATE) }}%)
                    và không thấp hơn link thường. VD ngành 2,5% ×3 = 7,5%; thời trang 7% chỉ lên 7,5%.
                    Dùng để tính số tiền hoàn ước tính ở giao diện 2. Để trống hệ số = chưa có khuyến mãi.
                </p>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    @foreach ([['facebook', 'Facebook', 'text-sky-800'], ['instagram', 'Instagram', 'text-pink-800']] as [$p, $label, $cls])
                        <div class="grid grid-cols-2 gap-2">
                            <label class="block">
                                <span class="block text-sm font-semibold {{ $cls }} mb-1">{{ $label }} gấp … lần</span>
                                <input type="text" name="multiplier_{{ $p }}" inputmode="decimal" maxlength="5" placeholder="VD 3"
                                       value="{{ old('multiplier_'.$p, $multipliers[$p] !== '' ? str_replace('.', ',', $multipliers[$p]) : '') }}"
                                       class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg">
                                @error('multiplier_'.$p)<span class="text-xs text-red-600">{{ $message }}</span>@enderror
                            </label>
                            <label class="block">
                                <span class="block text-sm font-semibold {{ $cls }} mb-1">Trần HH Sàn (%)</span>
                                <input type="text" name="max_rate_{{ $p }}" inputmode="decimal" maxlength="5" placeholder="{{ str_replace('.', ',', \App\Services\Social\ReelRefundEstimator::DEFAULT_MAX_RATE) }}"
                                       value="{{ old('max_rate_'.$p, ($maxRates[$p] ?? '') !== '' ? str_replace('.', ',', $maxRates[$p]) : '') }}"
                                       class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg">
                                @error('max_rate_'.$p)<span class="text-xs text-red-600">{{ $message }}</span>@enderror
                            </label>
                        </div>
                    @endforeach
                </div>
                <button type="submit" class="px-4 py-2 bg-emerald-500 hover:bg-emerald-600 text-white text-sm font-medium rounded-xl">Lưu khuyến mãi</button>
            </form>
        @endif

        {{-- API Facebook / Instagram --}}
        <details class="bg-white rounded-2xl shadow-sm border border-gray-100 p-4" data-testid="api-settings" @if (! $configured['facebook'] && ! $configured['instagram']) open @endif>
            <summary class="cursor-pointer font-semibold text-gray-800">⚙️ API Facebook / Instagram</summary>
            @if ($canEditApi)
                {{-- Kết nối nhanh: token ngắn hạn -> dài hạn -> token Page --}}
                @php $info = $config->tokenInfo(); @endphp
                <form method="POST" action="{{ route('admin.social-reels.connect') }}" class="space-y-3 mt-4 p-3 rounded-xl bg-sky-50 border border-sky-100" autocomplete="off" data-testid="quick-connect">
                    @csrf
                    <p class="text-sm font-semibold text-sky-900">🔗 Kết nối nhanh (token ngắn hạn → tự đổi sang dài hạn)</p>
                    <p class="text-xs text-sky-800/80">
                        Dán token lấy từ Graph API Explorer. Hệ thống tự đổi sang token dài hạn, lấy token Page không hết hạn, điền Page ID (và Instagram nếu có) rồi lưu.
                    </p>
                    @if ($info)
                        <p class="text-xs text-emerald-700" data-testid="token-info">
                            ✔ Đã kết nối Page <b>{{ $info['page_name'] ?? '' }}</b> lúc {{ $info['connected_at'] ?? '' }} —
                            @if (($info['expires_at'] ?? 0) === 0) token <b>không hết hạn</b>
                            @else token hết hạn {{ date('d/m/Y H:i', $info['expires_at']) }}
                            @endif
                        </p>
                    @endif
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                        <div>
                            <label class="block text-xs font-medium text-gray-700 mb-1">App ID</label>
                            <input type="text" name="app_id" inputmode="numeric" maxlength="64" value="{{ old('app_id', $config->appId()) }}" class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg bg-white">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-gray-700 mb-1">App Secret</label>
                            <input type="password" name="app_secret" maxlength="128" autocomplete="new-password"
                                   placeholder="{{ $config->maskedAppSecret() ? 'Đang lưu: '.$config->maskedAppSecret().' — để trống để giữ nguyên' : 'Meta App > Settings > Basic' }}"
                                   class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg bg-white">
                        </div>
                    </div>
                    <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
                        <div class="md:col-span-2">
                            <label class="block text-xs font-medium text-gray-700 mb-1">Token ngắn hạn <span class="text-red-500">*</span></label>
                            <input type="password" name="short_token" required maxlength="1000" autocomplete="new-password" placeholder="EAA…" class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg bg-white">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-gray-700 mb-1">Page ID (nếu quản lý nhiều Page)</label>
                            <input type="text" name="page_id" inputmode="numeric" maxlength="64" value="{{ old('page_id', $config->pageId()) }}" class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg bg-white">
                        </div>
                    </div>
                    <button type="submit" class="px-4 py-2 bg-sky-500 hover:bg-sky-600 text-white text-sm font-medium rounded-xl">Lấy token dài hạn và kết nối</button>
                </form>

                <form method="POST" action="{{ route('admin.social-reels.settings') }}" class="space-y-4 mt-4" autocomplete="off">
                    @csrf
                    @method('PUT')
                    <label class="flex items-center gap-2 p-3 rounded-xl bg-emerald-50 border border-emerald-100">
                        <input type="hidden" name="enabled" value="0">
                        <input type="checkbox" name="enabled" value="1" @checked($enabled) class="rounded border-gray-300 text-emerald-500 focus:ring-emerald-500">
                        <span class="text-sm font-medium text-emerald-900">Bật nút "Comment lên Reels" trên trang chủ</span>
                    </label>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div class="space-y-3">
                            <p class="text-sm font-semibold text-sky-800">Facebook Page</p>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Page ID</label>
                                <input type="text" name="page_id" inputmode="numeric" maxlength="64" value="{{ old('page_id', $config->pageId()) }}" class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg">
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Page Access Token</label>
                                <input type="password" name="page_token" maxlength="1000" autocomplete="new-password"
                                       placeholder="{{ $config->maskedPageToken() ? 'Đang lưu: '.$config->maskedPageToken().' — để trống để giữ nguyên' : 'Dán token Page' }}"
                                       class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg">
                                @if ($config->maskedPageToken())
                                    <label class="mt-1 flex items-center gap-1.5 text-xs text-gray-500"><input type="checkbox" name="clear_page_token" value="1" class="rounded border-gray-300"> Xoá token đang lưu</label>
                                @endif
                            </div>
                        </div>
                        <div class="space-y-3">
                            <p class="text-sm font-semibold text-pink-800">Instagram Professional</p>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Instagram User ID</label>
                                <input type="text" name="ig_user_id" inputmode="numeric" maxlength="64" value="{{ old('ig_user_id', $config->igUserId()) }}" class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg">
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Instagram Access Token</label>
                                <input type="password" name="ig_token" maxlength="1000" autocomplete="new-password"
                                       placeholder="{{ $config->maskedIgToken() ? 'Đang lưu: '.$config->maskedIgToken().' — để trống để giữ nguyên' : 'Để trống = dùng token Page' }}"
                                       class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg">
                                @if ($config->maskedIgToken())
                                    <label class="mt-1 flex items-center gap-1.5 text-xs text-gray-500"><input type="checkbox" name="clear_ig_token" value="1" class="rounded border-gray-300"> Xoá token đang lưu</label>
                                @endif
                            </div>
                        </div>
                    </div>
                    <p class="text-xs text-gray-400">Token được mã hoá khi lưu và không hiển thị lại. Không cấu hình Instagram thì chỉ dùng Facebook.</p>
                    <button type="submit" class="px-4 py-2 bg-emerald-500 hover:bg-emerald-600 text-white text-sm font-medium rounded-xl">Lưu cấu hình API</button>
                </form>

                {{-- Comment thử qua API Facebook --}}
                @php $apiTestReels = $reels->where('platform', 'facebook')->filter(fn ($r) => $r->is_active && $r->verified_at && $r->media_id); @endphp
                <form method="POST" action="{{ route('admin.social-reels.api-test') }}" class="space-y-3 mt-4 p-3 rounded-xl bg-amber-50 border border-amber-100" data-testid="api-test"
                      onsubmit="return confirm('Đăng comment THẬT, công khai lên Reels đã chọn bằng API Facebook?')">
                    @csrf
                    <p class="text-sm font-semibold text-amber-900">🧪 Comment thử API Facebook</p>
                    <p class="text-xs text-amber-800/80">Đăng một câu ngắn lên Reels đã chọn bằng Page Access Token đang lưu, để biết token và quyền có hoạt động không. Comment này công khai, bạn có thể xoá trên Facebook sau khi thử.</p>
                    @if ($apiTestReels->isEmpty())
                        <p class="text-xs text-red-600">Chưa có Reels Facebook nào dùng được trong kho.</p>
                    @else
                        <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
                            <div class="md:col-span-2">
                                <label class="block text-xs font-medium text-gray-700 mb-1">Reels</label>
                                <select name="reel_id" required class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg bg-white">
                                    @foreach ($apiTestReels as $r)
                                        <option value="{{ $r->id }}">{{ $r->title ?: 'Reels #'.$r->id }} — {{ $r->permalink }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-gray-700 mb-1">Nội dung</label>
                                <input type="text" name="text" maxlength="300" value="inbox em nhé" class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg bg-white">
                            </div>
                        </div>
                        <button type="submit" class="px-4 py-2 bg-amber-500 hover:bg-amber-600 text-white text-sm font-medium rounded-xl" data-testid="api-test-submit">🧪 Đăng comment thử qua API</button>
                    @endif
                </form>
            @else
                <p class="mt-3 text-sm text-gray-500">Chỉ tài khoản Admin được sửa cấu hình API.</p>
            @endif
        </details>


        {{-- Cách chọn Reels cho mỗi link --}}
        @php
            $pickLabels = [
                'balanced' => 'Cân bằng (Reels ít được dùng nhất)',
                'random' => 'Ngẫu nhiên',
                'sequential' => 'Lần lượt (theo thứ tự thêm vào Kho)',
            ];
        @endphp
        <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-4 text-sm space-y-3" data-testid="pick-settings">
            <p class="font-semibold text-gray-800">🎯 Cách chọn Reels cho mỗi link</p>
            <p class="text-gray-600">
                Khi khách bấm "Mua ngay", hệ thống chọn 1 Reels đang bật trong Kho: ưu tiên Reels có từ khoá khớp tên sản phẩm, không khớp thì dùng Reels chung (không từ khoá). Trong nhóm đó:
            </p>
            <ul class="text-xs text-gray-500 space-y-0.5 list-disc list-inside">
                <li><b>Cân bằng:</b> chọn Reels ít được dùng nhất, lâu chưa comment nhất.</li>
                <li><b>Ngẫu nhiên:</b> chọn ngẫu nhiên trong các Reels còn quota.</li>
                <li><b>Lần lượt:</b> dồn vào Reels đầu tiên cho đến khi hết quota rồi sang Reels kế tiếp.</li>
            </ul>
            <p class="text-gray-700">Hiện đang dùng: <b data-testid="pick-current">{{ $pickLabels[$pickMode] }}</b>, quota tối đa <b>{{ $pickMax }}</b> comment mỗi Reels.</p>
            <p class="text-xs text-gray-500">Reels đủ quota chuyển sang kho <b>Tạm ngưng do đủ quota</b> và không được chọn nữa. Tính comment đang chờ, đang đăng và đã đăng (không tính comment thử, comment lỗi).</p>
            <p class="text-xs text-gray-500">Nếu mọi Reels đều đủ quota mà chưa có Reels mới, hệ thống tự nâng quota thêm {{ \App\Services\Social\ReelQuotaRescue::STEP }} comment, chọn ngẫu nhiên các Reels này để khách vẫn dùng được và báo Admin qua chuông. Khi thêm Reels mới, các Reels phục hồi tự về lại kho tạm ngưng.</p>
            @if ($quotaMax > $pickMax)
                <div class="rounded-xl border border-amber-200 bg-amber-50 p-3 text-amber-900" data-testid="quota-rescue">
                    <p class="font-semibold">⚠ Kho Reels đã hết quota{{ $rescueSince ? ' lúc '.$rescueSince->format('d/m H:i') : '' }}</p>
                    <p class="text-xs mt-1">Đang tạm áp dụng <b>{{ $quotaMax }}</b> comment/Reels (quota đặt: {{ $pickMax }}, nâng thêm {{ $quotaMax - $pickMax }}), chọn ngẫu nhiên. Thêm Reels mới để đưa các Reels phục hồi về lại kho tạm ngưng.</p>
                </div>
            @endif

            @if ($canEditApi)
                <form method="POST" action="{{ route('admin.social-reels.pick') }}" class="flex flex-wrap items-end gap-3">
                    @csrf
                    @method('PUT')
                    <label class="space-y-1">
                        <span class="block text-xs text-gray-500">Cách chọn</span>
                        <select name="mode" class="rounded-lg border-gray-200 text-sm">
                            @foreach ($pickLabels as $value => $label)
                                <option value="{{ $value }}" @selected($pickMode === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="space-y-1">
                        <span class="block text-xs text-gray-500">Quota tối đa comment / Reels</span>
                        <input type="number" name="max" min="1" max="{{ \App\Services\Social\ReelCommentService::MAX_PICK_MAX }}" value="{{ $pickMax }}" class="w-24 rounded-lg border-gray-200 text-sm">
                    </label>
                    <button type="submit" class="px-3 py-2 rounded-xl bg-gray-800 text-white text-sm font-semibold hover:bg-gray-900">Lưu</button>
                </form>
                <p class="text-xs text-gray-400">Quota áp dụng cho mọi cách chọn. Đổi quota thì kho "đang dùng" và "hết quota" được phân loại lại ngay.</p>
            @else
                <p class="text-xs text-gray-500">Chỉ Admin được đổi cách chọn Reels.</p>
            @endif
        </div>

        {{-- Danh sách: kho đang dùng và kho tạm ngưng do đủ quota (phân loại theo quota hiện tại) --}}
        @php
            [$quotaFullReels, $inUseReels] = $reels->partition(fn ($r) => ($quotaUsed[$r->id] ?? 0) >= $quotaMax);
            $reelGroups = [
                ['testid' => 'reel-list-title', 'title' => '🎬 Kho Reels đang dùng', 'items' => $inUseReels, 'empty' => $reels->isEmpty() ? 'Chưa có Reels nào trong kho.' : 'Không còn Reels nào còn quota: tăng quota hoặc thêm Reels mới.'],
                ['testid' => 'reel-quota-full-title', 'title' => '⛔ Kho Reels tạm ngưng do đủ quota', 'items' => $quotaFullReels, 'empty' => null],
            ];
        @endphp
        @foreach ($reelGroups as $group)
        @continue($group['empty'] === null && $group['items']->isEmpty())
        <h3 class="font-semibold text-gray-800 px-1" data-testid="{{ $group['testid'] }}">
            {{ $group['title'] }}
            <span class="ml-1 text-xs font-medium text-gray-500">({{ $group['items']->count() }} Reels, {{ $group['items']->where('is_active', true)->count() }} đang bật)</span>
        </h3>
        @forelse ($group['items'] as $reel)
            @php
                $reelUsed = $quotaUsed[$reel->id] ?? 0;
            @endphp
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-4 space-y-2" data-testid="reel-row">
                <div class="flex flex-wrap items-center gap-2 text-sm">
                    <span class="px-2 py-0.5 rounded-full text-xs font-medium {{ $reel->platform === SocialReel::FACEBOOK ? 'bg-sky-100 text-sky-800' : 'bg-pink-100 text-pink-800' }}">{{ $reel->platformLabel() }}</span>
                    @if ($reel->verified_at)
                        <span class="px-2 py-0.5 rounded-full text-xs font-medium bg-emerald-100 text-emerald-800">Đã xác minh</span>
                    @else
                        <span class="px-2 py-0.5 rounded-full text-xs font-medium bg-amber-100 text-amber-800">Chưa xác minh</span>
                    @endif
                    @unless ($reel->is_active)
                        <span class="px-2 py-0.5 rounded-full text-xs font-medium bg-gray-100 text-gray-600">Tạm dừng</span>
                    @endunless
                    @if ($reelUsed >= $quotaMax)
                        <span class="px-2 py-0.5 rounded-full text-xs font-medium bg-red-100 text-red-700" data-testid="reel-quota-full">Hết quota</span>
                    @elseif ($reelUsed >= $pickMax)
                        <span class="px-2 py-0.5 rounded-full text-xs font-medium bg-amber-100 text-amber-800" data-testid="reel-quota-rescued">Phục hồi tạm</span>
                    @endif
                    <b class="text-gray-800">{{ $reel->title ?: 'Reels #'.$reel->id }}</b>
                </div>
                <a href="{{ $reel->permalink }}" target="_blank" rel="noopener noreferrer" class="block text-xs text-sky-700 break-all hover:underline">{{ $reel->permalink }}</a>
                <div class="flex flex-wrap gap-x-4 gap-y-1 text-xs text-gray-500">
                    <span>Từ khoá: <b class="text-gray-700">{{ $reel->keywords ?: 'Reels chung' }}</b></span>
                    <span>💬 <b class="text-gray-700">{{ number_format($reel->usage_count, 0, ',', '.') }}</b> comment</span>
                    <span data-testid="reel-quota">Quota: <b class="{{ $reelUsed >= $quotaMax ? 'text-red-700' : 'text-gray-700' }}">{{ $reelUsed }}/{{ $quotaMax }}</b></span>
                    @if ($reel->last_comment_at)
                        <span>Lần cuối: {{ $reel->last_comment_at->format('d/m H:i') }}</span>
                    @endif
                    @if ($reel->media_id)
                        <span>Media ID: {{ $reel->media_id }}</span>
                    @endif
                </div>
                @if ($canEditApi)
                    <details class="text-xs" data-testid="reel-keywords-edit">
                        <summary class="cursor-pointer text-sky-700 font-medium">🏷 Sửa từ khoá ngành hàng</summary>
                        <form method="POST" action="{{ route('admin.social-reels.keywords', $reel) }}" class="mt-2 space-y-2">
                            @csrf
                            @method('PUT')
                            <textarea name="keywords" rows="3" maxlength="500" placeholder="VD: nồi chiên, air fryer, lò nướng. Ngăn cách bằng dấu phẩy, trống = Reels chung"
                                      class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg">{{ $reel->keywords }}</textarea>
                            <p class="text-gray-400">Khớp không phân biệt hoa thường và dấu (nồi chiên = noi chien). Tối đa 500 ký tự.</p>
                            <button type="submit" class="px-3 py-1.5 bg-sky-500 hover:bg-sky-600 text-white text-xs font-medium rounded-lg">Lưu từ khoá</button>
                        </form>
                    </details>
                @endif
                @if ($reel->verify_error)
                    <p class="text-xs text-red-600">⚠ {{ $reel->verify_error }}</p>
                @endif
                @if ($canEditApi && $reel->verified_at && $reel->is_active)
                    <details class="text-xs">
                        <summary class="cursor-pointer text-emerald-700 font-medium">💬 Comment thử</summary>
                        <form method="POST" action="{{ route('admin.social-reels.test-comment', $reel) }}" class="mt-2 space-y-2" onsubmit="return confirm('Đăng comment THẬT, công khai lên Reels này?')">
                            @csrf
                            <input type="text" name="product_name" maxlength="200" placeholder="Tên sản phẩm (dòng đầu comment, không bắt buộc)" class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg">
                            <input type="url" name="link" required maxlength="2048" placeholder="Link hoàn tiền, VD: https://s.shopee.vn/…" class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg">
                            <button type="submit" class="px-3 py-1.5 bg-emerald-500 hover:bg-emerald-600 text-white text-xs font-medium rounded-lg">Đăng comment thử</button>
                        </form>
                    </details>
                @endif
                <div class="flex flex-wrap gap-2">
                    <form method="POST" action="{{ route('admin.social-reels.verify', $reel) }}">
                        @csrf
                        <button type="submit" class="px-3 py-1.5 bg-sky-50 hover:bg-sky-100 text-sky-800 text-xs font-medium rounded-lg">🔍 Kiểm tra lại</button>
                    </form>
                    <form method="POST" action="{{ route('admin.social-reels.toggle', $reel) }}">
                        @csrf
                        <button type="submit" class="px-3 py-1.5 bg-gray-100 hover:bg-gray-200 text-gray-700 text-xs font-medium rounded-lg">{{ $reel->is_active ? '⏸ Tạm dừng' : '▶ Bật lại' }}</button>
                    </form>
                    <form method="POST" action="{{ route('admin.social-reels.destroy', $reel) }}" onsubmit="return confirm('Xoá Reels này khỏi kho? Lịch sử comment của Reels cũng bị xoá.')">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="px-3 py-1.5 bg-red-50 hover:bg-red-100 text-red-700 text-xs font-medium rounded-lg">Xoá</button>
                    </form>
                </div>
            </div>
        @empty
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-8 text-center text-gray-400 text-sm">{{ $group['empty'] }}</div>
        @endforelse
        @endforeach

        {{-- Lịch sử comment --}}
        <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-4">
            <h3 class="font-semibold text-gray-800 mb-3">100 comment gần nhất</h3>
            @if ($waitStats)
                <p class="text-xs text-gray-600 bg-gray-50 rounded-lg p-2 mb-3" data-testid="comment-wait-stats">
                    ⏱️ Thời gian user chờ (bấm <b>Mua ngay</b> → comment hiện trên Reels), {{ $waitStats['count'] }} comment đã đăng:
                    gần nhất <b>{{ $waitStats['latest'] }} giây</b> · trung vị <b>{{ $waitStats['median'] }} giây</b>
                    · 90% dưới <b>{{ $waitStats['p90'] }} giây</b> · chậm nhất <b>{{ $waitStats['max'] }} giây</b>.
                </p>
            @endif
            @if ($comments->isEmpty())
                <p class="text-sm text-gray-400">Chưa có comment nào.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-xs">
                        <thead class="text-gray-500 text-left">
                            <tr><th class="py-1 pr-3">Thời gian</th><th class="py-1 pr-3">Người dùng</th><th class="py-1 pr-3">Page</th><th class="py-1 pr-3">Reels</th><th class="py-1 pr-3">Sản phẩm</th><th class="py-1 pr-3">Link hoàn tiền sẽ comment</th><th class="py-1 pr-3">Trạng thái</th><th class="py-1">Lỗi</th></tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            @foreach ($comments as $comment)
                                <tr>
                                    <td class="py-1.5 pr-3 whitespace-nowrap">{{ $comment->created_at->format('d/m H:i') }}</td>
                                    <td class="py-1.5 pr-3">
                                        {{ $comment->user?->username ?? '#'.$comment->user_id }}
                                        @if ($comment->is_test)
                                            <span class="ml-1 px-1.5 py-0.5 rounded bg-violet-100 text-violet-800">thử</span>
                                        @endif
                                    </td>
                                    <td class="py-1.5 pr-3 whitespace-nowrap" data-testid="comment-page">
                                        @if ($comment->page_name)
                                            {{ $comment->page_name }}
                                        @elseif ($comment->platform === 'facebook' && ! $comment->is_test && $botPage !== '')
                                            <span class="text-gray-400" title="Chưa đăng: sẽ đăng bằng Page đang cấu hình">{{ $botPage }} (dự kiến)</span>
                                        @else
                                            —
                                        @endif
                                    </td>
                                    <td class="py-1.5 pr-3">{{ $comment->reel?->title ?: 'Reels #'.$comment->social_reel_id }} ({{ $comment->reel?->platformLabel() ?? $comment->platform }})</td>
                                    <td class="py-1.5 pr-3 max-w-[14rem] break-words" title="{{ $comment->linkRequest?->product_name }}">{{ \Illuminate\Support\Str::limit((string) $comment->linkRequest?->product_name, 60) ?: '—' }}</td>
                                    <td class="py-1.5 pr-3 max-w-[16rem] break-all">
                                        @php $aff = (string) $comment->linkRequest?->urlForChannel($comment->platform); @endphp
                                        @if (\Illuminate\Support\Str::startsWith($aff, ['https://', 'http://']))
                                            <a href="{{ $aff }}" target="_blank" rel="noopener noreferrer" class="text-emerald-700 hover:underline" title="{{ $aff }}">{{ \Illuminate\Support\Str::limit($aff, 50) }}</a>
                                        @else
                                            {{ $aff ?: '—' }}
                                        @endif
                                    </td>
                                    <td class="py-1.5 pr-3">
                                        @php
                                            $badge = match ($comment->status) {
                                                SocialReelComment::PUBLISHED => 'bg-emerald-100 text-emerald-800',
                                                SocialReelComment::FAILED => 'bg-red-100 text-red-700',
                                                default => 'bg-amber-100 text-amber-800',
                                            };
                                        @endphp
                                        <span class="px-2 py-0.5 rounded-full {{ $badge }}">{{ $comment->status }}</span>
                                        @if ($comment->waitSeconds() !== null)
                                            <span class="block mt-0.5 text-gray-500 whitespace-nowrap" title="Từ lúc user bấm Mua ngay tới lúc comment hiện trên Reels">⏱ {{ $comment->waitSeconds() }} giây</span>
                                        @endif
                                    </td>
                                    <td class="py-1.5 text-red-600 break-all">{{ $comment->error }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>
</x-app-layout>
