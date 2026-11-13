@php
    $badge = [
        'shopee' => 'bg-orange-100 text-orange-700',
        'shopeefood' => 'bg-red-100 text-red-700',
        'facebook' => 'bg-blue-100 text-blue-700',
        'instagram' => 'bg-pink-100 text-pink-700',
    ];
    $managed = \App\Models\AffiliateAccount::MANAGED;
    $reelChannels = [\App\Models\AffiliateAccount::FACEBOOK, \App\Models\AffiliateAccount::INSTAGRAM];
    $isStoreForm = old('form') === 'store';
@endphp

<x-app-layout>
    <x-slot name="header">
        <h2 class="font-bold text-2xl text-gray-800 leading-tight tracking-tight">
            {{ __('Quản lý Affiliate ID') }}
        </h2>
    </x-slot>

    <div class="py-6 px-4 max-w-3xl mx-auto space-y-4">

        @if (session('success'))
            <div class="bg-emerald-50 border border-emerald-200 rounded-xl p-4 text-sm text-emerald-700" data-testid="affiliate-accounts-success">
                {{ session('success') }}
            </div>
        @endif

        @if ($errors->any())
            <div class="bg-red-50 border border-red-200 rounded-xl p-4 text-sm text-red-700">
                <ul class="list-disc pl-4 space-y-1">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        {{-- Kênh nào đang dùng Affiliate ID nào --}}
        <form method="POST" action="{{ route('admin.affiliate-accounts.channels') }}"
              class="bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden" data-testid="affiliate-channels">
            @csrf
            @method('PUT')

            <div class="px-5 py-4 border-b border-gray-100">
                <h3 class="text-sm font-bold text-gray-800 uppercase tracking-wide">Kênh đang dùng Affiliate ID nào</h3>
                <p class="text-xs text-gray-400 mt-1">Chọn ID cho từng kênh rồi bấm Lưu. Link được tạo bằng ID gán riêng cho người dùng (nếu có), không thì bằng ID của kênh ở đây.</p>
            </div>

            @foreach ($channels as $key => $channel)
                <div class="px-5 py-3.5 border-b border-gray-50 last:border-b-0 grid grid-cols-1 sm:grid-cols-[170px_1fr] gap-2 sm:gap-4 sm:items-center" data-testid="affiliate-channel-{{ $key }}">
                    <div>
                        <span class="inline-block px-2.5 py-0.5 rounded-full text-xs font-semibold {{ $badge[$key] ?? 'bg-gray-100 text-gray-700' }}">{{ $channel['label'] }}</span>
                    </div>
                    <div class="space-y-1">
                        <select name="channels[{{ $key }}]" aria-label="Affiliate ID cho {{ $channel['label'] }}"
                                class="block w-full h-10 px-3 text-sm border-2 border-gray-200 rounded-xl focus:border-emerald-400 focus:ring-emerald-400">
                            <option value="">
                                @if (in_array($key, $reelChannels, true))
                                    — Không chọn (dùng chung link thường) —
                                @else
                                    — Không chọn (dùng cấu hình hệ thống{{ $channel['fallback'] ? ': '.$channel['fallback'] : '' }}) —
                                @endif
                            </option>
                            @foreach ($accounts as $account)
                                @if ($account->is_active || ($channel['default']?->id === $account->id))
                                    <option value="{{ $account->id }}" @selected($channel['default']?->id === $account->id)>
                                        {{ $account->name }} — {{ $account->maskedId() }}
                                    </option>
                                @endif
                            @endforeach
                        </select>
                        <p class="text-xs text-gray-500" data-testid="affiliate-channel-{{ $key }}-current">
                            Đang dùng:
                            @if ($channel['default'])
                                <b class="text-gray-800">{{ $channel['default']->name }}</b>
                                <span class="font-mono">({{ $channel['default']->maskedId() }})</span>
                            @elseif (in_array($key, $reelChannels, true))
                                dùng chung link thường
                            @elseif ($channel['fallback'])
                                cấu hình hệ thống <span class="font-mono">({{ $channel['fallback'] }})</span>
                            @else
                                <span class="text-red-600">chưa có ID — chưa tạo được link kênh này</span>
                            @endif
                        </p>
                    </div>
                </div>
            @endforeach

            <div class="px-5 py-4 bg-gray-50 border-t border-gray-100">
                <button type="submit"
                        class="w-full sm:w-auto h-10 px-6 bg-emerald-500 hover:bg-emerald-600 text-white text-sm font-semibold rounded-xl transition-colors">
                    Lưu lựa chọn
                </button>
            </div>
        </form>

        {{-- Danh sách Affiliate ID --}}
        <div class="bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden">
            <div class="px-5 py-4 border-b border-gray-100 flex items-center justify-between gap-3">
                <h3 class="text-sm font-bold text-gray-800 uppercase tracking-wide">Danh sách Affiliate ID</h3>
                <span class="text-xs text-gray-400">{{ $accounts->count() }} ID</span>
            </div>

            @forelse ($accounts as $account)
                @php
                    $usedBy = $account->platformLinks
                        ->filter(fn ($p) => $p->is_default && in_array($p->platform, $managed, true))
                        ->sortBy(fn ($p) => array_search($p->platform, $managed));
                @endphp
                <div class="px-5 py-4 border-b border-gray-50 last:border-b-0" x-data="{ editing: false }" data-testid="affiliate-account-{{ $account->id }}">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="min-w-0 space-y-1.5">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="text-sm font-semibold text-gray-800">{{ $account->name }}</span>
                                @unless ($account->is_active)
                                    <span class="inline-block px-2 py-0.5 rounded-full text-xs font-medium bg-gray-100 text-gray-500">Đã tắt</span>
                                @endunless
                            </div>
                            <div class="font-mono text-xs text-gray-600 break-all">{{ $account->maskedId() }}</div>
                            <div class="text-xs {{ $account->shopee_username ? 'text-gray-600' : 'text-amber-600' }}" data-testid="affiliate-account-{{ $account->id }}-username">
                                Tên TK Shopee: {!! $account->shopee_username ? '<b class="font-mono">'.e($account->shopee_username).'</b>' : 'chưa nhập (đơn chưa gắn nhãn đúng ID được)' !!}
                            </div>

                            <div class="flex flex-wrap items-center gap-1.5" data-testid="affiliate-account-{{ $account->id }}-used-by">
                                @forelse ($usedBy as $link)
                                    <span class="inline-block px-2 py-0.5 rounded-full text-xs font-medium {{ $badge[$link->platform] ?? 'bg-gray-100 text-gray-700' }}">
                                        {{ \App\Models\AffiliateAccount::platformLabel($link->platform) }}
                                    </span>
                                @empty
                                    <span class="text-xs text-gray-400">Chưa kênh nào dùng ID này</span>
                                @endforelse
                            </div>

                            <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs" data-testid="affiliate-account-{{ $account->id }}-sync">
                                <span class="{{ $account->hasSyncApiKey() ? 'text-emerald-700' : 'text-gray-400' }}">
                                    Đồng bộ Shopee: {{ $account->hasSyncApiKey() ? 'đã có API key riêng' : 'chưa có API key riêng' }}
                                </span>
                                <span class="{{ $account->hasSyncCookie() ? 'text-emerald-700' : 'text-gray-400' }}">
                                    Đồng bộ ShopeeFood: {{ $account->hasSyncCookie() ? 'đã có cookie riêng' : 'chưa có cookie riêng' }}
                                    @if ($account->hasSyncCookie() && $account->sync_cookie_updated_at)
                                        (cập nhật {{ $account->sync_cookie_updated_at->format('d/m H:i') }})
                                    @endif
                                </span>
                            </div>

                            <div class="text-xs text-gray-400">{{ $account->users_count }} người dùng được gán riêng</div>
                        </div>

                        <div class="flex flex-wrap items-center gap-2 shrink-0">
                            <button type="button" @click="editing = ! editing"
                                    class="h-8 px-3 text-xs font-semibold rounded-lg border border-gray-200 text-gray-600 hover:bg-gray-50 transition-colors"
                                    x-text="editing ? 'Đóng' : 'Sửa'">Sửa</button>
                            <form method="POST" action="{{ route('admin.affiliate-accounts.destroy', $account) }}"
                                  onsubmit="return confirm(@js('Xoá Affiliate ID "'.$account->name.'"? Các kênh đang dùng ID này sẽ quay về mặc định, người dùng đang được gán sẽ dùng ID của kênh.'))">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="h-8 px-3 text-xs font-semibold rounded-lg border border-red-200 text-red-600 hover:bg-red-50 transition-colors">
                                    Xoá
                                </button>
                            </form>
                        </div>
                    </div>

                    <form method="POST" action="{{ route('admin.affiliate-accounts.update', $account) }}"
                          x-show="editing" x-cloak class="mt-4 grid grid-cols-1 sm:grid-cols-2 gap-3">
                        @csrf
                        @method('PUT')
                        <div>
                            <label class="block text-xs font-semibold text-gray-500 mb-1">Tên gợi nhớ</label>
                            <input type="text" name="name" value="{{ $account->name }}" required maxlength="100"
                                   class="block w-full h-10 px-3 text-sm border-2 border-gray-200 rounded-xl focus:border-emerald-400 focus:ring-emerald-400">
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-gray-500 mb-1">Affiliate ID</label>
                            <input type="text" name="external_id" value="{{ $account->external_id }}" maxlength="500" autocomplete="off"
                                   class="block w-full h-10 px-3 text-sm font-mono border-2 border-gray-200 rounded-xl focus:border-emerald-400 focus:ring-emerald-400">
                        </div>
                        <div class="sm:col-span-2">
                            <label class="block text-xs font-semibold text-gray-500 mb-1">Tên tài khoản Shopee Affiliate <span class="font-normal text-gray-400">(VD: duyvinaaff, gắn nhãn đơn đồng bộ đúng ID)</span></label>
                            <input type="text" name="shopee_username" value="{{ $account->shopee_username }}" maxlength="64" autocomplete="off"
                                   class="block w-full h-10 px-3 text-sm font-mono border-2 border-gray-200 rounded-xl focus:border-emerald-400 focus:ring-emerald-400">
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-gray-500 mb-1">API key AddLiveTag (đồng bộ đơn Shopee)</label>
                            <input type="password" name="sync_api_key" value="" maxlength="500" autocomplete="off"
                                   placeholder="{{ $account->hasSyncApiKey() ? 'Để trống để giữ API key hiện tại' : 'Chưa có' }}"
                                   class="block w-full h-10 px-3 text-sm font-mono border-2 border-gray-200 rounded-xl focus:border-emerald-400 focus:ring-emerald-400 placeholder:font-sans placeholder:text-gray-400">
                            @if ($account->hasSyncApiKey())
                                <label class="mt-1 inline-flex items-center gap-1.5 text-xs text-gray-500">
                                    <input type="checkbox" name="clear_sync_api_key" value="1" class="rounded border-gray-300 text-red-500">
                                    Xoá API key này
                                </label>
                            @endif
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-gray-500 mb-1">Cookie ShopeeFood (đồng bộ đơn ShopeeFood)</label>
                            <textarea name="sync_cookie" rows="2" maxlength="20000" autocomplete="off"
                                      placeholder="{{ $account->hasSyncCookie() ? 'Để trống để giữ cookie hiện tại' : 'Dán chuỗi cookie hoặc JSON xuất từ trình duyệt' }}"
                                      class="block w-full px-3 py-2 text-xs font-mono border-2 border-gray-200 rounded-xl focus:border-emerald-400 focus:ring-emerald-400 placeholder:font-sans placeholder:text-gray-400"></textarea>
                            @if ($account->hasSyncCookie())
                                <label class="mt-1 inline-flex items-center gap-1.5 text-xs text-gray-500">
                                    <input type="checkbox" name="clear_sync_cookie" value="1" class="rounded border-gray-300 text-red-500">
                                    Xoá cookie này
                                </label>
                            @endif
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-gray-500 mb-1">Trạng thái</label>
                            <select name="is_active" class="block w-full h-10 px-3 text-sm border-2 border-gray-200 rounded-xl focus:border-emerald-400 focus:ring-emerald-400">
                                <option value="1" @selected($account->is_active)>Đang bật</option>
                                <option value="0" @selected(! $account->is_active)>Tắt (không dùng tạo link)</option>
                            </select>
                        </div>
                        <div class="flex items-end">
                            <button type="submit" class="w-full h-10 bg-emerald-500 hover:bg-emerald-600 text-white text-sm font-semibold rounded-xl transition-colors">
                                Lưu thay đổi
                            </button>
                        </div>
                    </form>
                </div>
            @empty
                <div class="px-5 py-8 text-center text-sm text-gray-400">
                    Chưa có Affiliate ID nào.
                </div>
            @endforelse
        </div>

        {{-- Thêm Affiliate ID --}}
        <form method="POST" action="{{ route('admin.affiliate-accounts.store') }}"
              class="bg-white rounded-2xl shadow-sm border border-gray-100 p-5 space-y-4" data-testid="affiliate-account-create">
            @csrf
            <input type="hidden" name="form" value="store">
            <h3 class="text-sm font-bold text-gray-800 uppercase tracking-wide">Thêm Affiliate ID</h3>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label for="aff-name" class="block text-sm font-semibold text-gray-700 mb-1">Tên gợi nhớ</label>
                    <input type="text" id="aff-name" name="name" required maxlength="100"
                           value="{{ $isStoreForm ? old('name') : '' }}"
                           placeholder="VD: TK chính, TK phụ…"
                           class="block w-full h-11 px-3.5 text-sm border-2 border-gray-200 rounded-xl focus:border-emerald-400 focus:ring-emerald-400 placeholder:text-gray-400">
                </div>
                <div>
                    <label for="aff-external-id" class="block text-sm font-semibold text-gray-700 mb-1">Shopee Affiliate ID</label>
                    <input type="text" id="aff-external-id" name="external_id" required maxlength="500" autocomplete="off"
                           value="{{ $isStoreForm ? old('external_id') : '' }}" placeholder="VD: 17342330566"
                           class="block w-full h-11 px-3.5 text-sm font-mono border-2 border-gray-200 rounded-xl focus:border-emerald-400 focus:ring-emerald-400 placeholder:font-sans placeholder:text-gray-400">
                </div>
                <div class="sm:col-span-2">
                    <label for="aff-shopee-username" class="block text-sm font-semibold text-gray-700 mb-1">Tên tài khoản Shopee Affiliate <span class="font-normal text-gray-400">(VD: duyvinaaff, để gắn nhãn đơn đồng bộ đúng ID)</span></label>
                    <input type="text" id="aff-shopee-username" name="shopee_username" maxlength="64" autocomplete="off"
                           value="{{ $isStoreForm ? old('shopee_username') : '' }}"
                           class="block w-full h-11 px-3.5 text-sm font-mono border-2 border-gray-200 rounded-xl focus:border-emerald-400 focus:ring-emerald-400">
                </div>
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label for="aff-sync-api-key" class="block text-sm font-semibold text-gray-700 mb-1">API key AddLiveTag <span class="font-normal text-gray-400">(đồng bộ đơn Shopee, không bắt buộc)</span></label>
                    <input type="password" id="aff-sync-api-key" name="sync_api_key" maxlength="500" autocomplete="off"
                           class="block w-full h-11 px-3.5 text-sm font-mono border-2 border-gray-200 rounded-xl focus:border-emerald-400 focus:ring-emerald-400">
                </div>
                <div>
                    <label for="aff-sync-cookie" class="block text-sm font-semibold text-gray-700 mb-1">Cookie ShopeeFood <span class="font-normal text-gray-400">(đồng bộ đơn ShopeeFood, không bắt buộc)</span></label>
                    <textarea id="aff-sync-cookie" name="sync_cookie" rows="1" maxlength="20000" autocomplete="off"
                              placeholder="Dán chuỗi cookie hoặc JSON xuất từ trình duyệt"
                              class="block w-full px-3.5 py-2.5 text-xs font-mono border-2 border-gray-200 rounded-xl focus:border-emerald-400 focus:ring-emerald-400 placeholder:font-sans placeholder:text-gray-400"></textarea>
                </div>
            </div>
            <p class="text-xs text-gray-400">Một API key AddLiveTag có thể lấy đơn của nhiều ID: mỗi dòng đơn ghi tên tài khoản Shopee Affiliate sở hữu đơn, hệ thống gắn nhãn đơn theo "Tên tài khoản Shopee Affiliate" của ID (để thống kê; cashback vẫn tính về người dùng như cũ). Đơn không khớp tên nào thì gắn theo ID của API key đã lấy đơn.</p>
            <p class="text-xs text-gray-400">Thêm xong, chọn ID này cho các kênh ở mục "Kênh đang dùng Affiliate ID nào" phía trên. Facebook / Instagram là link mua qua Reels, tạo cùng lúc với link thường; kênh không chọn ID thì dùng chung link thường. TikTok, Lazada, AccessTrade dùng API với tài khoản mặc định riêng nên không cấu hình ở đây. Đồng bộ đơn hàng vẫn dùng key cấu hình hệ thống.</p>

            <button type="submit"
                    class="w-full h-11 bg-emerald-500 hover:bg-emerald-600 active:bg-emerald-700 text-white text-sm font-semibold rounded-xl shadow-lg shadow-emerald-200 transition-all">
                Thêm Affiliate ID
            </button>
        </form>
    </div>
</x-app-layout>
