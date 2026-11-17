@php
    // Giao diện 2: hàng Facebook/Instagram (link Reels trong kho) chỉ hiện khi Admin bật VÀ kho còn Reels dùng được.
    $uiVersion = app(\App\Services\UiVersionService::class);
    $reelPlatforms = $uiVersion->reelPlatformsEnabled(app(\App\Services\Social\ReelCommentService::class)->availablePlatforms());
@endphp
{{-- Dùng CHUNG state/logic với giao diện 1 (link-generator-state); chỉ thêm 2 giá trị phục vụ hiển thị. --}}
<div
    x-data="Object.assign(@include('dashboard.partials.link-generator-state'), {
        resultAt: '',
        // Gọi từ x-effect: ghi giờ tạo; với link Shopee thì chọn sẵn Reels FB/IG khi đã có đủ thông tin sản phẩm.
        syncResultView() {
            if (!this.result) {
                this.resultAt = '';
                this.reelPreview = {};
                this.reelPreviewKey = '';
                this.reelEstimates = {};
                this.reelPosted = {};
                return;
            }
            if (!this.resultAt) {
                this.resultAt = new Date().toLocaleString('vi-VN', { hour: '2-digit', minute: '2-digit', day: '2-digit', month: '2-digit', year: 'numeric' });
            }
            if (this.requestId && this.result.platform === 'Shopee' && this.reelPlatforms.length) {
                const key = this.requestId + ':' + (this.result.product_name || '');
                if (key !== this.reelPreviewKey) {
                    this.reelPreviewKey = key;
                    this.loadReelPreviews();
                }
            }
        },
        fbGuideHidden: (() => { try { return localStorage.getItem('ui2_fb_guide_hidden') === '1'; } catch (e) { return false; } })(),
        dismissFbGuide() {
            this.fbGuideHidden = true;
            try { localStorage.setItem('ui2_fb_guide_hidden', '1'); } catch (e) {}
        },
        // Ước tính do máy chủ tính (hệ số khuyến mãi chỉ nhân hoa hồng sàn, trần 40k/đơn); chỉ để hiển thị.
        reelEstimate(p) {
            const v = Number(this.reelEstimates[p]);
            return v > 0 ? v : null;
        },
        platformMeta(p) {
            const map = {
                'Shopee': ['S', 'bg-orange-500'],
                'ShopeeFood': ['S', 'bg-orange-500'],
                'Lazada': ['L', 'bg-blue-600'],
                'TikTok Shop': ['T', 'bg-gray-900'],
                'TikTok': ['T', 'bg-gray-900'],
                'Tiki': ['T', 'bg-sky-500'],
                'AccessTrade': ['A', 'bg-teal-600'],
                'facebook': ['f', 'bg-[#1877f2]'],
                'instagram': ['IG', 'bg-gradient-to-tr from-amber-400 via-pink-500 to-purple-600'],
            };
            return map[p] || [String(p || '?').charAt(0).toUpperCase(), 'bg-gray-500'];
        },
    })"
    x-effect="syncResultView()"
    class="space-y-2"
    data-testid="ui2-link-generator"
>
    {{-- Card tạo link (có kết quả thì ẩn phần tiêu đề để thấy nút Mua ngay của Link Facebook ngay trên màn hình điện thoại) --}}
    <div class="bg-white rounded-3xl border border-emerald-100 shadow-sm p-3">
        <div x-show="!result" class="flex items-center gap-3 mb-3">
            <span class="w-11 h-11 shrink-0 rounded-full bg-emerald-50 text-[#079b5b] flex items-center justify-center" aria-hidden="true">
                <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24"><path d="M10 13a5 5 0 007.07 0l3-3a5 5 0 00-7.07-7.07l-1.5 1.5"/><path d="M14 11a5 5 0 00-7.07 0l-3 3a5 5 0 007.07 7.07l1.5-1.5"/></svg>
            </span>
            <div class="min-w-0">
                <h2 class="font-bold text-gray-900 text-lg leading-tight" style="font-family: 'Inter', sans-serif">Tạo Link Hoàn Tiền</h2>
                <p class="text-xs text-gray-500 mt-0.5">
                    Hỗ trợ Shopee • ShopeeFood • Lazada • TikTok Shop • Tiki
                    @if (in_array('facebook', $reelPlatforms, true)) • Facebook @endif
                    @if (in_array('instagram', $reelPlatforms, true)) • Instagram @endif
                </p>
            </div>
        </div>

        <template x-if="error">
            <div class="bg-red-50 border border-red-200 rounded-xl px-3 py-2 mb-3 flex items-start gap-1.5" role="alert">
                <span class="text-base shrink-0" aria-hidden="true">❌</span>
                <p class="text-xs text-red-700" x-text="error"></p>
            </div>
        </template>

        <div class="space-y-3">
            <div class="relative">
                <label for="original_url" class="sr-only">Dán link sản phẩm</label>
                <input
                    id="original_url"
                    x-ref="urlInput"
                    data-stale-ok
                    type="url"
                    required
                    placeholder="Dán link sản phẩm..."
                    x-model="url"
                    data-track-paste="link_paste"
                    x-bind:disabled="loading"
                    @focus="$nextTick(() => $el.select())"
                    @input="onUrlInput()"
                    class="block w-full h-12 px-3.5 pr-12 text-base border-2 border-emerald-300 rounded-2xl focus:border-[#079b5b] focus:ring-[#079b5b] transition placeholder:text-gray-400"
                >
                <button
                    type="button"
                    x-show="url.trim() !== ''"
                    @click="url = ''; $nextTick(() => $refs.urlInput.focus())"
                    class="absolute right-2 top-1/2 -translate-y-1/2 w-9 h-9 flex items-center justify-center text-gray-400 hover:text-gray-600 hover:bg-gray-100 rounded-full transition-colors"
                    aria-label="Xóa link"
                >
                    <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
                </button>
            </div>

            <button
                type="button"
                @click="submit"
                data-track="link_create_click"
                x-bind:disabled="loading"
                class="w-full h-12 bg-[#079b5b] hover:bg-[#068550] active:bg-[#067047] text-white text-base font-bold rounded-2xl shadow-md shadow-emerald-200 transition-colors flex items-center justify-center gap-2 disabled:opacity-60 disabled:cursor-not-allowed focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500 focus-visible:ring-offset-2"
                style="font-family: 'Inter', sans-serif"
            >
                <template x-if="!loading"><span class="text-xl" aria-hidden="true">🚀</span></template>
                <template x-if="loading"><span class="inline-block w-5 h-5 border-2 border-white border-t-transparent rounded-full animate-spin"></span></template>
                <span x-text="loading ? (/tiktok\.com/i.test(url) ? 'Đang tạo link TikTok (~2 giây)...' : 'Đang xử lý...') : 'Tạo Link Ngay'"></span>
            </button>
        </div>
    </div>

    {{-- Card kết quả --}}
    <template x-if="result">
        <div class="bg-white rounded-3xl border border-emerald-100 shadow-sm p-3 space-y-2" data-testid="ui2-result">
            <div class="flex items-center justify-between gap-2">
                <h3 class="flex items-center gap-2 text-base font-bold text-gray-900">
                    <svg class="w-6 h-6 text-[#079b5b]" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M12 2a10 10 0 100 20 10 10 0 000-20zm4.7 7.7a1 1 0 00-1.4-1.4L10.5 13.1 8.7 11.3a1 1 0 10-1.4 1.4l2.5 2.5a1 1 0 001.4 0l5.5-5.5z" clip-rule="evenodd"/></svg>
                    Kết quả tạo link
                </h3>
                <p class="text-[11px] text-gray-500 text-right" x-show="resultAt">Tạo lúc: <span x-text="resultAt"></span></p>
            </div>

            <div x-show="result.fast_mode" class="bg-amber-50 border border-amber-200 rounded-2xl px-3 py-2 text-center">
                <p class="text-sm font-semibold text-amber-800">Đã tạo Link Hoàn Tiền</p>
            </div>

            <div x-show="!result.fast_mode && (result.product_name || result.product_image)" class="flex items-center gap-3">
                <div class="w-12 h-12 shrink-0 bg-gray-100 rounded-xl overflow-hidden flex items-center justify-center">
                    <img x-show="result.product_image" x-bind:src="result.product_image" alt="" class="w-full h-full object-contain" x-on:error="$el.style.display='none'">
                </div>
                <div class="min-w-0 flex-1">
                    <p class="text-sm text-gray-900 font-semibold leading-snug line-clamp-2" x-text="result.product_name || ''"></p>
                    <p x-show="result.product_price" class="text-sm font-bold text-red-600 mt-0.5" x-text="result.product_price ? Number(result.product_price).toLocaleString('vi-VN') + 'đ' : ''"></p>
                </div>
                <span class="shrink-0 text-xs font-semibold text-gray-600 bg-gray-100 rounded-full px-2.5 py-1" x-text="result.platform || ''"></span>
            </div>

            <div x-show="enriching && !result.fast_mode && !result.product_name" class="flex items-center gap-2 text-xs text-gray-500">
                <span class="inline-block w-4 h-4 border-2 border-emerald-400 border-t-transparent rounded-full animate-spin"></span>
                Đang tải thông tin sản phẩm...
            </div>
            <button type="button"
                    x-show="pollGaveUp && !enriching && !result.product_name"
                    x-cloak
                    @click="retryProduct()"
                    class="inline-flex items-center gap-1.5 px-3 min-h-[44px] rounded-xl border border-emerald-300 bg-white text-xs font-semibold text-emerald-700 hover:bg-emerald-50">
                🔄 Tải lại thông tin sản phẩm
            </button>

            {{-- Hàng của nền tảng gốc: copy / mở ĐÚNG affiliate_url do backend trả về. --}}
            <div class="rounded-2xl bg-emerald-50 border border-emerald-100 p-2.5 space-y-2" data-testid="ui2-row-main">
                <div class="flex items-center gap-3">
                    <span class="w-11 h-11 shrink-0 rounded-xl text-white font-extrabold text-lg flex items-center justify-center"
                          x-bind:class="platformMeta(result.platform)[1]" x-text="platformMeta(result.platform)[0]" aria-hidden="true"></span>
                    <div class="min-w-0 flex-1">
                        <p class="text-sm font-bold text-gray-900 truncate" x-text="'Link ' + (result.platform || 'hoàn tiền')"></p>
                        <p class="text-xs text-gray-500" x-show="result.platform !== 'ShopeeFood'">Ước hoàn tiền</p>
                    </div>
                    <div class="text-right shrink-0">
                        <p x-show="result.platform === 'ShopeeFood'" x-cloak class="text-sm font-bold text-[#079b5b]">Lên đến 4% tổng bill</p>
                        {{-- Đã có số liệu thì hiện luôn, kể cả 0đ (API thiếu giá); chỉ khi chưa có số mới báo đang tính / chưa có dữ liệu. --}}
                        <p x-show="result.platform !== 'ShopeeFood' && result.user_estimated_cashback != null && result.user_estimated_cashback !== ''"
                           class="text-xl font-extrabold text-[#079b5b] leading-tight"
                           x-text="(Number(result.user_estimated_cashback) ? '≈ ' : '') + Number(result.user_estimated_cashback).toLocaleString('vi-VN') + 'đ'"></p>
                        <p x-show="enriching && result.platform !== 'ShopeeFood' && (result.user_estimated_cashback == null || result.user_estimated_cashback === '')" class="text-xs font-medium text-gray-400">Đang tính...</p>
                        <p x-show="!enriching && result.platform !== 'ShopeeFood' && (result.user_estimated_cashback == null || result.user_estimated_cashback === '')" class="text-xs font-medium text-gray-400">Chưa có dữ liệu ước tính</p>
                    </div>
                </div>
                <div class="flex gap-2">
                    <button type="button" @click="copyLink"
                            class="flex-1 min-h-[44px] bg-white hover:bg-emerald-50 text-[#079b5b] font-semibold text-sm rounded-xl border-2 border-emerald-300 transition-colors flex items-center justify-center gap-1.5">
                        <span x-show="!copied">📋 Sao chép</span>
                        <span x-show="copied" x-cloak>✅ Đã sao chép!</span>
                    </button>
                    <a x-bind:href="result.affiliate_url" target="_blank" rel="noopener noreferrer" @click="onAddToCartClick($event)"
                       x-bind:data-track="result.platform === 'Shopee' ? 'buy_now_shopee' : 'buy_now_other'"
                       class="flex-1 min-h-[44px] bg-[#079b5b] hover:bg-[#068550] text-white font-semibold text-sm rounded-xl transition-colors flex items-center justify-center gap-1.5">
                        🛒 Mua ngay
                    </a>
                </div>
            </div>

            {{-- Hàng Facebook / Instagram: chỉ với link Shopee. Link = Reels trong kho; chỉ khi bấm "Mua ngay"/"Sao chép" mới gọi API comment link hoàn tiền. --}}
            <template x-for="p in reelPlatforms" :key="p">
                <div x-show="requestId && result.platform === 'Shopee'" class="rounded-2xl bg-white border border-gray-200 p-2.5 space-y-2" x-bind:data-testid="'ui2-row-' + p">
                    <div class="flex items-center gap-3">
                        <span class="w-11 h-11 shrink-0 rounded-xl text-white font-extrabold text-base flex items-center justify-center"
                              x-bind:class="platformMeta(p)[1]" x-text="platformMeta(p)[0]" aria-hidden="true"></span>
                        <div class="min-w-0 flex-1">
                            <p class="text-sm font-bold text-gray-900" x-text="p === 'facebook' ? 'Link Facebook' : 'Link Instagram'"></p>
                            <p class="text-xs text-gray-500">Ước hoàn tiền</p>
                        </div>
                        <div class="text-right shrink-0">
                            <p x-show="reelEstimate(p) !== null" class="text-xl font-extrabold text-[#079b5b] leading-tight" x-text="'≈ ' + Number(reelEstimate(p)).toLocaleString('vi-VN') + 'đ'"></p>
                            <p x-show="reelEstimate(p) === null && enriching" class="text-xs font-medium text-gray-400">Đang tính...</p>
                            <p x-show="reelEstimate(p) === null && !enriching" class="text-xs font-medium text-gray-400">Chưa có dữ liệu ước tính</p>
                        </div>
                    </div>
                    <div class="flex gap-2">
                        <button type="button" @click="reelQuick(p, 'copy')" x-bind:disabled="!!reelBusy"
                                class="flex-1 min-h-[44px] bg-white hover:bg-emerald-50 text-[#079b5b] font-semibold text-sm rounded-xl border-2 border-emerald-300 transition-colors disabled:opacity-60 flex items-center justify-center gap-1.5">
                            <span x-show="reelCopied !== p">📋 Sao chép</span>
                            <span x-show="reelCopied === p" x-cloak>✅ Đã sao chép!</span>
                        </button>
                        <button type="button" @click="reelQuick(p)" x-bind:disabled="!!reelBusy" x-bind:data-track="'buy_now_' + p"
                                class="flex-1 min-h-[44px] bg-[#079b5b] hover:bg-[#068550] text-white font-semibold text-sm rounded-xl transition-colors disabled:opacity-60 flex items-center justify-center gap-1.5">
                            <span x-text="reelBusy === p ? 'Đang xử lý…' : '🛒 Mua ngay'"></span>
                        </button>
                    </div>
                    {{-- Hướng dẫn Link Facebook: tắt được, ghi nhớ trên trình duyệt (chỉ là tiện ích hiển thị). --}}
                    @if (in_array('facebook', $reelPlatforms, true))
                        <div x-show="p === 'facebook' && !fbGuideHidden" x-cloak data-testid="ui2-facebook-guide"
                             class="flex items-center gap-1 bg-blue-50 rounded-xl pl-3 min-h-[40px]">
                            <a href="{{ route('guide.facebook-link') }}" class="flex-1 min-w-0 py-2 text-xs font-semibold text-[#1877f2] truncate">
                                📘 Hướng dẫn Link Facebook: hoàn tiền cao hơn nhiều
                            </a>
                            <button type="button" @click="dismissFbGuide()" aria-label="Không hiển thị lại hướng dẫn"
                                    class="w-10 h-10 shrink-0 flex items-center justify-center text-gray-400 hover:text-gray-600 rounded-full">✕</button>
                        </div>
                    @endif
                </div>
            </template>
            <p x-show="reelMsg" x-cloak x-text="reelMsg" x-bind:class="reelOk ? 'text-emerald-700' : 'text-amber-700'" class="text-xs text-center"></p>
        </div>
    </template>
</div>
