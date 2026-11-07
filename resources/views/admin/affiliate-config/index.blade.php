<x-app-layout>
    <x-slot name="header">
        <h2 class="font-bold text-2xl text-gray-800 leading-tight tracking-tight">
            {{ __('Cấu hình tạo Link') }}
        </h2>
    </x-slot>

    <div class="py-6 px-4 max-w-xl mx-auto"
         x-data="{
             tab: '{{ request('tab') === 'partner' ? 'partner' : 'extension' }}',
             extensionEnabled: '{{ $settings['extension_enabled'] }}',
             dashboardStrategy: '{{ $settings['extension_enabled'] === 'true' ? $settings['dashboard_strategy'] : 'direct' }}',
             adminStrategy: '{{ $settings['extension_enabled'] === 'true' ? $settings['admin_strategy'] : 'direct' }}'
         }"
         x-effect="if (extensionEnabled === 'false') { dashboardStrategy = 'direct'; adminStrategy = 'direct'; }">

        @if (session('success'))
            <div class="bg-emerald-50 border border-emerald-200 rounded-xl p-4 text-sm text-emerald-700 mb-4">
                {{ session('success') }}
            </div>
        @endif

        {{-- Tabs --}}
        <div class="flex gap-1 p-1 bg-gray-100 rounded-xl mb-4" role="tablist">
            <button type="button" role="tab" @click="tab = 'extension'"
                    :class="tab === 'extension' ? 'bg-white text-emerald-600 shadow-sm' : 'text-gray-500 hover:text-gray-700'"
                    :aria-selected="tab === 'extension' ? 'true' : 'false'"
                    class="flex-1 h-10 text-sm font-semibold rounded-lg transition-colors">
                Extension
            </button>
            <button type="button" role="tab" @click="tab = 'partner'"
                    :class="tab === 'partner' ? 'bg-white text-emerald-600 shadow-sm' : 'text-gray-500 hover:text-gray-700'"
                    :aria-selected="tab === 'partner' ? 'true' : 'false'"
                    class="flex-1 h-10 text-sm font-semibold rounded-lg transition-colors">
                Connect Partner AFF
            </button>
        </div>

        {{-- Tab: Extension (giữ nguyên cấu hình & hành vi hiện tại) --}}
        <div x-show="tab === 'extension'" class="space-y-4">
        <form method="POST" action="{{ route('admin.affiliate-config.update') }}" class="space-y-4">
            @csrf
            @method('PUT')

            {{-- Phần 0: Extension Worker --}}
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-6 space-y-4">
                <h3 class="text-sm font-bold text-gray-800 uppercase tracking-wide">Extension Worker</h3>

                <div class="flex items-center justify-between gap-4">
                    <div>
                        <div class="text-sm font-medium text-gray-800">
                            Cho phép tạo short link bằng Extension Worker
                        </div>
                        <div class="text-xs text-gray-500 mt-0.5">
                            Khi tắt, toàn bộ luồng tạo link bằng Extension Worker sẽ dừng và tự chuyển sang Direct Link.
                        </div>
                        <div class="text-xs mt-1 font-semibold"
                             :class="extensionEnabled === 'true' ? 'text-emerald-600' : 'text-gray-500'"
                             x-text="extensionEnabled === 'true' ? 'Trạng thái hiện tại: Đang BẬT' : 'Trạng thái hiện tại: Đang TẮT'"></div>
                    </div>

                    <label class="relative inline-flex items-center cursor-pointer shrink-0">
                        <input type="hidden" name="extension_enabled" value="false">
                        <input type="checkbox" name="extension_enabled" value="true"
                               x-model="extensionEnabled" true-value="true" false-value="false"
                               class="sr-only peer">
                        <div class="w-11 h-6 bg-gray-200 rounded-full peer peer-checked:bg-emerald-500 transition-colors
                                    after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white
                                    after:border-gray-300 after:border after:rounded-full after:h-5 after:w-5
                                    after:transition-all peer-checked:after:translate-x-full"></div>
                    </label>
                </div>

                @error('extension_enabled')
                    <p class="text-xs text-red-600">{{ $message }}</p>
                @enderror
            </div>

            {{-- Phần 1: Dashboard Strategy --}}
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-6 space-y-4">
                <h3 class="text-sm font-bold text-gray-800 uppercase tracking-wide">Dashboard</h3>

                <template x-if="extensionEnabled === 'false'">
                    <div class="bg-amber-50 border border-amber-200 rounded-xl p-3 text-xs text-amber-700">
                        Extension Worker đang tắt trong cấu hình hệ thống.
                    </div>
                </template>

                <div class="space-y-2">
                    <label class="flex items-center gap-3 p-3 rounded-xl border-2 cursor-pointer transition-colors"
                           :class="dashboardStrategy === 'direct' ? 'border-emerald-400 bg-emerald-50' : 'border-gray-200 hover:border-gray-300'">
                        <input type="radio" name="dashboard_strategy" value="direct" x-model="dashboardStrategy"
                               class="text-emerald-500 focus:ring-emerald-400">
                        <div>
                            <div class="text-sm font-medium text-gray-800">Direct Link</div>
                            <div class="text-xs text-gray-500">Tạo link trực tiếp bằng s.shopee.vn/an_redir</div>
                        </div>
                    </label>

                    <label class="flex items-center gap-3 p-3 rounded-xl border-2 transition-colors"
                           :class="extensionEnabled === 'false'
                               ? 'border-gray-200 opacity-50 cursor-not-allowed'
                               : (dashboardStrategy === 'extension' ? 'border-emerald-400 bg-emerald-50 cursor-pointer' : 'border-gray-200 hover:border-gray-300 cursor-pointer')">
                        <input type="radio" name="dashboard_strategy" value="extension" x-model="dashboardStrategy"
                               :disabled="extensionEnabled === 'false'"
                               class="text-emerald-500 focus:ring-emerald-400 disabled:cursor-not-allowed">
                        <div>
                            <div class="text-sm font-medium text-gray-800">Extension Worker</div>
                            <div class="text-xs text-gray-500">Dùng Browser Extension tạo link</div>
                        </div>
                    </label>
                </div>
                @error('dashboard_strategy')
                    <p class="text-xs text-red-600">{{ $message }}</p>
                @enderror
            </div>

            {{-- Phần 2: Admin Short Link Strategy --}}
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-6 space-y-4">
                <h3 class="text-sm font-bold text-gray-800 uppercase tracking-wide">Admin Short Link</h3>

                <template x-if="extensionEnabled === 'false'">
                    <div class="bg-amber-50 border border-amber-200 rounded-xl p-3 text-xs text-amber-700">
                        Extension Worker đang tắt trong cấu hình hệ thống.
                    </div>
                </template>

                <div class="space-y-2">
                    <label class="flex items-center gap-3 p-3 rounded-xl border-2 transition-colors"
                           :class="extensionEnabled === 'false'
                               ? 'border-gray-200 opacity-50 cursor-not-allowed'
                               : (adminStrategy === 'extension' ? 'border-emerald-400 bg-emerald-50 cursor-pointer' : 'border-gray-200 hover:border-gray-300 cursor-pointer')">
                        <input type="radio" name="admin_strategy" value="extension" x-model="adminStrategy"
                               :disabled="extensionEnabled === 'false'"
                               class="text-emerald-500 focus:ring-emerald-400 disabled:cursor-not-allowed">
                        <div>
                            <div class="text-sm font-medium text-gray-800">Extension Worker</div>
                            <div class="text-xs text-gray-500">Dùng Browser Extension tạo link</div>
                        </div>
                    </label>

                    <label class="flex items-center gap-3 p-3 rounded-xl border-2 cursor-pointer transition-colors"
                           :class="adminStrategy === 'direct' ? 'border-emerald-400 bg-emerald-50' : 'border-gray-200 hover:border-gray-300'">
                        <input type="radio" name="admin_strategy" value="direct" x-model="adminStrategy"
                               class="text-emerald-500 focus:ring-emerald-400">
                        <div>
                            <div class="text-sm font-medium text-gray-800">Direct Link</div>
                            <div class="text-xs text-gray-500">Tạo link trực tiếp bằng s.shopee.vn/an_redir</div>
                        </div>
                    </label>
                </div>
                @error('admin_strategy')
                    <p class="text-xs text-red-600">{{ $message }}</p>
                @enderror
            </div>

            {{-- Phần 3: Cài đặt chung (cho Direct) --}}
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-6 space-y-4"
                 x-show="dashboardStrategy === 'direct' || adminStrategy === 'direct'" x-transition>
                <h3 class="text-sm font-bold text-gray-800 uppercase tracking-wide">Cài đặt Direct Link</h3>

                {{-- Cách tạo link Shopee --}}
                <div>
                    <label class="block text-sm font-semibold text-gray-700 mb-2">Cách tạo link Shopee</label>
                    <div class="space-y-2">
                        <label class="flex items-start gap-3 p-3 rounded-xl border-2 border-gray-200 cursor-pointer">
                            <input type="radio" name="shopee_link_source" value="self"
                                   {{ old('shopee_link_source', $settings['shopee_link_source']) === 'self' ? 'checked' : '' }}
                                   class="mt-0.5 text-emerald-500 focus:ring-emerald-400">
                            <div>
                                <div class="text-sm font-medium text-gray-800">Tự tạo (an_redir)</div>
                                <div class="text-xs text-gray-500">Ghép link s.shopee.vn/an_redir từ Affiliate ID bên dưới. Không phụ thuộc dịch vụ ngoài.</div>
                            </div>
                        </label>
                        <label class="flex items-start gap-3 p-3 rounded-xl border-2 border-gray-200 cursor-pointer">
                            <input type="radio" name="shopee_link_source" value="addlivetag"
                                   {{ old('shopee_link_source', $settings['shopee_link_source']) === 'addlivetag' ? 'checked' : '' }}
                                   class="mt-0.5 text-emerald-500 focus:ring-emerald-400">
                            <div>
                                <div class="text-sm font-medium text-gray-800">API AddLiveTag</div>
                                <div class="text-xs text-gray-500">Tạo link s.shopee.vn/xxx qua API AddLiveTag (dùng chung API key đồng bộ đơn), SubID vẫn là username của user.
                                    Nếu API lỗi, hết thời gian chờ, hoặc user dùng tài khoản affiliate riêng thì tự quay về cách "Tự tạo".</div>
                                @unless ($settings['addlivetag_key_set'])
                                    <div class="text-xs text-amber-600 mt-1">Chưa có ADDLIVETAG_API_KEY trong cấu hình, chọn mục này sẽ chưa có tác dụng.</div>
                                @endunless
                            </div>
                        </label>
                    </div>
                    @error('shopee_link_source')
                        <p class="text-xs text-red-600 mt-1">{{ $message }}</p>
                    @enderror
                </div>

                {{-- Affiliate ID --}}
                <div>
                    <label for="affiliate_id" class="block text-sm font-semibold text-gray-700 mb-1">Affiliate ID</label>
                    <input type="text" name="affiliate_id" id="affiliate_id"
                           value="{{ old('affiliate_id', $settings['affiliate_id']) }}"
                           placeholder="VD: 17342330566"
                           class="block w-full h-11 px-3.5 text-sm border-2 border-gray-200 rounded-xl focus:border-emerald-400 focus:ring-emerald-400 transition placeholder:text-gray-400">
                    <p class="text-xs text-gray-400 mt-1">
                        Affiliate ID dự phòng — chỉ dùng khi chưa có tài khoản mặc định trong
                        <a href="{{ route('admin.affiliate-accounts.index') }}" class="font-semibold text-emerald-600 hover:text-emerald-700">Quản lý Affiliate ID</a>.
                    </p>
                    @error('affiliate_id')
                        <p class="text-xs text-red-600 mt-1">{{ $message }}</p>
                    @enderror
                </div>

                {{-- Resolve Shortlink --}}
                <div>
                    <label class="block text-sm font-semibold text-gray-700 mb-3">Resolve Shortlink</label>
                    <div class="flex gap-4">
                        <label class="flex items-center gap-2 cursor-pointer">
                            <input type="radio" name="resolve" value="true"
                                   {{ old('resolve', $settings['resolve']) === 'true' ? 'checked' : '' }}
                                   class="text-emerald-500 focus:ring-emerald-400">
                            <span class="text-sm text-gray-700">Bật</span>
                        </label>
                        <label class="flex items-center gap-2 cursor-pointer">
                            <input type="radio" name="resolve" value="false"
                                   {{ old('resolve', $settings['resolve']) === 'false' ? 'checked' : '' }}
                                   class="text-emerald-500 focus:ring-emerald-400">
                            <span class="text-sm text-gray-700">Tắt</span>
                        </label>
                    </div>
                    <p class="text-xs text-gray-400 mt-1">Tự resolve s.shopee.vn trước khi tạo link</p>
                    @error('resolve')
                        <p class="text-xs text-red-600 mt-1">{{ $message }}</p>
                    @enderror
                </div>
            </div>

            {{-- Submit --}}
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-6">
                <button type="submit"
                        class="w-full h-11 bg-emerald-500 hover:bg-emerald-600 active:bg-emerald-700 text-white text-sm font-semibold rounded-xl shadow-lg shadow-emerald-200 hover:shadow-emerald-300 transition-all duration-150">
                    Lưu cấu hình
                </button>
            </div>
        </form>
        </div>{{-- /Tab Extension --}}

        {{-- Tab: Connect Partner AFF --}}
        <div x-show="tab === 'partner'" x-cloak>
            @include('admin.affiliate-config._connect-partner', [
                'providers' => $providers,
                'dbRules' => $dbRules,
                'accessTrade' => $accessTrade,
                'shopeeChoices' => $shopeeChoices,
            ])
        </div>
    </div>
</x-app-layout>
