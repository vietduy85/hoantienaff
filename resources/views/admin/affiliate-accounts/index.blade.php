@php
    $activeTab = array_key_exists((string) old('platform', request('platform')), $platforms)
        ? (string) old('platform', request('platform'))
        : array_key_first($platforms);

    $badge = [
        'shopee' => 'bg-orange-100 text-orange-700',
        'shopeefood' => 'bg-red-100 text-red-700',
        'tiktok' => 'bg-gray-900 text-white',
        'lazada' => 'bg-indigo-100 text-indigo-700',
        'accesstrade' => 'bg-emerald-100 text-emerald-700',
    ];
@endphp

<x-app-layout>
    <x-slot name="header">
        <h2 class="font-bold text-2xl text-gray-800 leading-tight tracking-tight">
            {{ __('Quản lý Affiliate ID') }}
        </h2>
    </x-slot>

    <div class="py-6 px-4 max-w-3xl mx-auto space-y-4" x-data="{ tab: '{{ $activeTab }}' }">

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

        <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-5 text-sm text-gray-600 space-y-1.5">
            <p>Link được tạo bằng tài khoản theo thứ tự:
                <b class="text-gray-800">tài khoản gán riêng cho người dùng</b> →
                <b class="text-gray-800">tài khoản mặc định của sàn</b> →
                <b class="text-gray-800">cấu hình hệ thống</b> (Cấu hình tạo link / .env).</p>
            <p class="text-xs text-gray-400">Gán tài khoản cho từng người dùng tại Quản lý người dùng → Chi tiết. Đồng bộ đơn hàng vẫn dùng key cấu hình hệ thống.</p>
        </div>

        {{-- Tabs sàn --}}
        <div class="flex gap-1 p-1 bg-gray-100 rounded-xl overflow-x-auto" role="tablist">
            @foreach ($platforms as $key => $platform)
                <button type="button" role="tab" @click="tab = '{{ $key }}'"
                        :class="{ 'bg-white text-emerald-600 shadow-sm': tab === '{{ $key }}', 'text-gray-500 hover:text-gray-700': tab !== '{{ $key }}' }"
                        :aria-selected="tab === '{{ $key }}' ? 'true' : 'false'"
                        class="flex-1 min-w-[96px] h-10 px-3 text-sm font-semibold rounded-lg transition-colors whitespace-nowrap">
                    {{ $platform['label'] }}
                    <span class="ml-0.5 text-xs font-medium text-gray-400">{{ $platform['accounts']->count() }}</span>
                </button>
            @endforeach
        </div>

        @foreach ($platforms as $key => $platform)
            @php
                $hasDefault = $platform['accounts']->contains(fn ($a) => $a->is_default && $a->is_active);
                $isStoreForm = old('platform') === $key;
            @endphp

            <div x-show="tab === '{{ $key }}'" @if ($key !== $activeTab) x-cloak @endif class="space-y-4" data-testid="affiliate-platform-{{ $key }}">

                @unless ($hasDefault)
                    <div class="bg-amber-50 border border-amber-200 rounded-xl p-4 text-sm text-amber-800">
                        Chưa có tài khoản mặc định cho {{ $platform['label'] }}.
                        @if ($platform['fallback'])
                            Đang dùng cấu hình hệ thống: <span class="font-mono font-semibold">{{ $platform['fallback'] }}</span>
                        @else
                            Cấu hình hệ thống cũng đang trống — chưa tạo được link sàn này.
                        @endif
                    </div>
                @endunless

                {{-- Danh sách tài khoản --}}
                <div class="bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden">
                    <div class="px-5 py-4 border-b border-gray-100 flex items-center justify-between gap-3">
                        <h3 class="text-sm font-bold text-gray-800 uppercase tracking-wide">Tài khoản {{ $platform['label'] }}</h3>
                        <span class="inline-block px-2.5 py-0.5 rounded-full text-xs font-semibold {{ $badge[$key] ?? 'bg-gray-100 text-gray-700' }}">{{ $platform['id_label'] }}</span>
                    </div>

                    @forelse ($platform['accounts'] as $account)
                        <div class="px-5 py-4 border-b border-gray-50 last:border-b-0" x-data="{ editing: false }" data-testid="affiliate-account-{{ $account->id }}">
                            <div class="flex flex-wrap items-start justify-between gap-3">
                                <div class="min-w-0 space-y-1">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="text-sm font-semibold text-gray-800">{{ $account->name }}</span>
                                        @if ($account->is_default)
                                            <span class="inline-block px-2 py-0.5 rounded-full text-xs font-medium bg-emerald-100 text-emerald-800">Mặc định</span>
                                        @endif
                                        @unless ($account->is_active)
                                            <span class="inline-block px-2 py-0.5 rounded-full text-xs font-medium bg-gray-100 text-gray-500">Đã tắt</span>
                                        @endunless
                                    </div>
                                    <div class="font-mono text-xs text-gray-600 break-all">{{ $account->maskedId() }}</div>
                                    <div class="text-xs text-gray-400">{{ $account->users_count }} người dùng được gán riêng</div>
                                </div>

                                <div class="flex flex-wrap items-center gap-2 shrink-0">
                                    @unless ($account->is_default)
                                        <form method="POST" action="{{ route('admin.affiliate-accounts.default', $account) }}">
                                            @csrf
                                            <button type="submit" class="h-8 px-3 text-xs font-semibold rounded-lg border border-emerald-200 text-emerald-700 hover:bg-emerald-50 transition-colors">
                                                Đặt mặc định
                                            </button>
                                        </form>
                                    @endunless
                                    <button type="button" @click="editing = ! editing"
                                            class="h-8 px-3 text-xs font-semibold rounded-lg border border-gray-200 text-gray-600 hover:bg-gray-50 transition-colors"
                                            x-text="editing ? 'Đóng' : 'Sửa'">Sửa</button>
                                    <form method="POST" action="{{ route('admin.affiliate-accounts.destroy', $account) }}"
                                          onsubmit="return confirm(@js('Xoá tài khoản "'.$account->name.'"? Người dùng đang được gán sẽ quay về tài khoản mặc định.'))">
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
                                    <label class="block text-xs font-semibold text-gray-500 mb-1">{{ $platform['id_label'] }}</label>
                                    <input type="{{ $account->isSecret() ? 'password' : 'text' }}" name="external_id"
                                           value="{{ $account->isSecret() ? '' : $account->external_id }}" maxlength="500" autocomplete="off"
                                           placeholder="{{ $account->isSecret() ? 'Để trống để giữ token hiện tại' : '' }}"
                                           class="block w-full h-10 px-3 text-sm font-mono border-2 border-gray-200 rounded-xl focus:border-emerald-400 focus:ring-emerald-400 placeholder:font-sans placeholder:text-gray-400">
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
                            Chưa có tài khoản {{ $platform['label'] }} nào.
                        </div>
                    @endforelse
                </div>

                {{-- Thêm tài khoản --}}
                <form method="POST" action="{{ route('admin.affiliate-accounts.store') }}"
                      class="bg-white rounded-2xl shadow-sm border border-gray-100 p-5 space-y-4">
                    @csrf
                    <input type="hidden" name="platform" value="{{ $key }}">
                    <h3 class="text-sm font-bold text-gray-800 uppercase tracking-wide">Thêm tài khoản {{ $platform['label'] }}</h3>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label for="name-{{ $key }}" class="block text-sm font-semibold text-gray-700 mb-1">Tên gợi nhớ</label>
                            <input type="text" id="name-{{ $key }}" name="name" required maxlength="100"
                                   value="{{ $isStoreForm ? old('name') : '' }}"
                                   placeholder="VD: TK chính, TK phụ Nam…"
                                   class="block w-full h-11 px-3.5 text-sm border-2 border-gray-200 rounded-xl focus:border-emerald-400 focus:ring-emerald-400 placeholder:text-gray-400">
                        </div>
                        <div>
                            <label for="external-id-{{ $key }}" class="block text-sm font-semibold text-gray-700 mb-1">{{ $platform['id_label'] }}</label>
                            <input type="{{ $platform['secret'] ? 'password' : 'text' }}" id="external-id-{{ $key }}" name="external_id" required maxlength="500" autocomplete="off"
                                   value="{{ $isStoreForm && ! $platform['secret'] ? old('external_id') : '' }}"
                                   class="block w-full h-11 px-3.5 text-sm font-mono border-2 border-gray-200 rounded-xl focus:border-emerald-400 focus:ring-emerald-400">
                        </div>
                    </div>
                    <p class="text-xs text-gray-400">{{ $platform['hint'] }}</p>

                    <label class="flex items-center gap-2 text-sm text-gray-700 cursor-pointer">
                        <input type="hidden" name="is_default" value="0">
                        <input type="checkbox" name="is_default" value="1" @checked($isStoreForm && old('is_default'))
                               class="rounded border-gray-300 text-emerald-500 focus:ring-emerald-400">
                        Đặt làm tài khoản mặc định
                        @unless ($hasDefault)
                            <span class="text-xs text-gray-400">(tự động, vì sàn chưa có mặc định)</span>
                        @endunless
                    </label>

                    <button type="submit"
                            class="w-full h-11 bg-emerald-500 hover:bg-emerald-600 active:bg-emerald-700 text-white text-sm font-semibold rounded-xl shadow-lg shadow-emerald-200 transition-all">
                        Thêm tài khoản
                    </button>
                </form>
            </div>
        @endforeach
    </div>
</x-app-layout>
