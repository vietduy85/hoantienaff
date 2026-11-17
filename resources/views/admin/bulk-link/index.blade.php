<x-app-layout>
    <x-slot name="header">
        <h2 class="font-bold text-2xl text-gray-800 leading-tight tracking-tight">
            {{ __('Tạo link hàng loạt') }}
        </h2>
    </x-slot>

    <div class="py-6 px-4 max-w-4xl mx-auto space-y-4"
         x-data="bulkLinkTool(@js(['url' => route('admin.bulk-links.convert'), 'maxLength' => $maxLength]))"
         data-testid="bulk-link-tool">

        <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-5 space-y-3">
            <div>
                <h3 class="text-sm font-bold text-gray-800 uppercase tracking-wide">Văn bản gốc</h3>
                <p class="text-xs text-gray-500 mt-1">
                    Dán đoạn văn bản có chứa link sản phẩm (Shopee, ShopeeFood, Lazada, TikTok Shop, AccessTrade).
                    Hệ thống trả lại <b>nguyên đoạn văn bản</b>, chỉ các link sản phẩm được đổi thành link affiliate
                    của bạn. Mỗi lần xử lý tối đa <b>{{ $maxLinks }}</b> link khác nhau.
                </p>
            </div>

            <label for="bulk-text" class="sr-only">Văn bản có link sản phẩm</label>
            <textarea id="bulk-text" x-model="text" rows="10" :maxlength="maxLength"
                      @paste="onPaste()"
                      data-testid="bulk-text"
                      placeholder="Ví dụ: Săn deal hôm nay 🔥 https://vn.shp.ee/abc123 và https://www.lazada.vn/products/..."
                      class="block w-full px-3.5 py-3 text-sm border-2 border-gray-200 rounded-xl focus:border-emerald-400 focus:ring-emerald-400 placeholder:text-gray-400"></textarea>

            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="flex flex-wrap items-center gap-x-4 gap-y-1">
                    <span class="text-xs text-gray-400" x-text="text.length.toLocaleString('vi-VN') + ' / ' + maxLength.toLocaleString('vi-VN') + ' ký tự'"></span>
                    <label class="inline-flex items-center gap-2 min-h-[44px] text-xs text-gray-600 cursor-pointer select-none">
                        <input type="checkbox" x-model="autoOnPaste" @change="saveAutoOnPaste()"
                               data-testid="bulk-auto-paste"
                               class="rounded border-gray-300 text-emerald-600 focus:ring-emerald-400">
                        Dán vào là tự chuyển đổi và sao chép
                    </label>
                </div>
                <div class="flex gap-2">
                    <button type="button" @click="clearAll()" x-show="text !== '' || result" x-cloak
                            class="h-11 px-4 text-sm font-semibold rounded-xl border border-gray-200 text-gray-600 hover:bg-gray-50">
                        Xoá
                    </button>
                    <button type="button" @click="run()" :disabled="loading || text.trim() === ''"
                            data-testid="bulk-convert"
                            class="h-11 px-6 bg-emerald-500 hover:bg-emerald-600 text-white text-sm font-semibold rounded-xl shadow-lg shadow-emerald-200 disabled:opacity-60 disabled:cursor-not-allowed">
                        <span x-show="! loading">Chuyển đổi</span>
                        <span x-show="loading" x-cloak>Đang xử lý… (có thể mất vài chục giây)</span>
                    </button>
                </div>
            </div>

            <p class="text-sm text-red-600" x-show="error" x-cloak x-text="error" data-testid="bulk-error"></p>
            <div class="flex flex-wrap items-center gap-x-3 gap-y-2" x-show="autoNotice" x-cloak>
                <p class="text-sm font-semibold" x-text="autoNotice"
                   :class="autoCopied ? 'text-emerald-700' : 'text-amber-700'" data-testid="bulk-auto-notice"></p>
                {{-- Điện thoại hay chặn tự sao chép sau khi chờ máy chủ: một lần chạm là sao chép được. --}}
                <button type="button" x-show="! autoCopied && result" @click="copyAfterBlocked()"
                        data-testid="bulk-copy-fallback"
                        class="h-11 px-5 text-sm font-semibold rounded-xl bg-emerald-500 hover:bg-emerald-600 text-white">
                    <span x-text="copied === 'output' ? '✓ Đã sao chép' : 'Sao chép kết quả'"></span>
                </button>
            </div>
        </div>

        <template x-if="result">
            <div class="space-y-4" data-testid="bulk-result">
                {{-- Tóm tắt --}}
                <div class="flex flex-wrap gap-2 text-xs font-semibold">
                    <span class="px-3 py-1.5 rounded-full bg-emerald-100 text-emerald-800"
                          x-text="'Đã chuyển ' + result.counts.converted + ' link'"></span>
                    <span class="px-3 py-1.5 rounded-full bg-red-100 text-red-700" x-show="result.counts.failed > 0"
                          x-text="result.counts.failed + ' link lỗi (giữ nguyên)'"></span>
                    <span class="px-3 py-1.5 rounded-full bg-amber-100 text-amber-800" x-show="result.counts.pending > 0"
                          x-text="result.counts.pending + ' link chưa xử lý — bấm Chuyển đổi lại'"></span>
                    <span class="px-3 py-1.5 rounded-full bg-gray-100 text-gray-600" x-show="result.counts.skipped > 0"
                          x-text="result.counts.skipped + ' link không phải sàn hỗ trợ (giữ nguyên)'"></span>
                </div>

                {{-- Văn bản kết quả --}}
                <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-5 space-y-3">
                    <div class="flex items-center justify-between gap-2">
                        <h3 class="text-sm font-bold text-gray-800 uppercase tracking-wide">Văn bản kết quả</h3>
                        <button type="button" @click="copy(result.output, 'output')"
                                data-testid="bulk-copy-output"
                                class="h-9 px-4 text-xs font-semibold rounded-lg bg-emerald-500 hover:bg-emerald-600 text-white">
                            <span x-text="copied === 'output' ? '✓ Đã sao chép' : 'Sao chép toàn bộ'"></span>
                        </button>
                    </div>
                    <textarea readonly rows="10" x-model="result.output" @focus="$el.select()"
                              data-testid="bulk-output"
                              class="block w-full px-3.5 py-3 text-sm border-2 border-emerald-200 bg-emerald-50/40 rounded-xl"></textarea>
                </div>

                {{-- Chi tiết từng link --}}
                <div class="bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden" x-show="result.items.length">
                    <div class="px-5 py-3.5 border-b border-gray-100">
                        <h3 class="text-sm font-bold text-gray-800 uppercase tracking-wide">
                            Chi tiết <span class="text-gray-400 font-medium normal-case" x-text="'(' + result.items.length + ' link khác nhau)'"></span>
                        </h3>
                    </div>
                    <ul class="divide-y divide-gray-50">
                        <template x-for="(item, i) in result.items" :key="i">
                            <li class="px-5 py-3 space-y-1.5" data-testid="bulk-item">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="px-2 py-0.5 rounded-full text-[11px] font-semibold bg-gray-100 text-gray-700" x-text="item.platform"></span>
                                    <span class="px-2 py-0.5 rounded-full text-[11px] font-semibold"
                                          :class="{
                                              'bg-emerald-100 text-emerald-800': item.status === 'converted',
                                              'bg-red-100 text-red-700': item.status === 'failed',
                                              'bg-amber-100 text-amber-800': item.status === 'pending',
                                              'bg-gray-100 text-gray-500': item.status === 'skipped'
                                          }"
                                          x-text="{ converted: 'Đã chuyển', failed: 'Lỗi', pending: 'Chưa xử lý', skipped: 'Bỏ qua' }[item.status]"></span>
                                    <span class="px-2 py-0.5 rounded-full text-[11px] font-semibold bg-emerald-50 text-emerald-700"
                                          x-show="item.via === 'addlivetag'" data-testid="bulk-via-short">Link ngắn (API AddLiveTag)</span>
                                    <span class="px-2 py-0.5 rounded-full text-[11px] font-semibold bg-amber-50 text-amber-700"
                                          x-show="item.via === 'direct'" data-testid="bulk-via-direct">Link direct (dài)</span>
                                    <span class="text-[11px] text-gray-400" x-show="item.occurrences > 1" x-text="'xuất hiện ' + item.occurrences + ' lần'"></span>
                                </div>
                                <p class="text-xs text-gray-500 break-all" x-text="item.url"></p>
                                <div class="flex items-start gap-2" x-show="item.affiliate_url">
                                    <p class="flex-1 min-w-0 text-xs font-medium text-emerald-700 break-all" x-text="item.affiliate_url"></p>
                                    <button type="button" @click="copy(item.affiliate_url, 'item-' + i)"
                                            class="shrink-0 h-7 px-2.5 text-[11px] font-semibold rounded-md border border-emerald-200 text-emerald-700 hover:bg-emerald-50">
                                        <span x-text="copied === 'item-' + i ? '✓' : 'Sao chép'"></span>
                                    </button>
                                </div>
                                <p class="text-xs" :class="item.status === 'converted' ? 'text-amber-700' : 'text-red-600'"
                                   x-show="item.message" x-text="item.message"></p>
                            </li>
                        </template>
                    </ul>
                </div>
            </div>
        </template>
    </div>

    @push('scripts')
    <script>
        function bulkLinkTool(config) {
            return {
                url: config.url,
                maxLength: config.maxLength,
                text: '',
                loading: false,
                error: '',
                result: null,
                copied: '',
                autoOnPaste: (() => { try { return localStorage.getItem('bulkLinkAutoPaste') !== '0'; } catch (e) { return true; } })(),
                autoNotice: '',
                autoCopied: false,

                saveAutoOnPaste() {
                    try { localStorage.setItem('bulkLinkAutoPaste', this.autoOnPaste ? '1' : '0'); } catch (e) {}
                },

                // Dán xong (giá trị textarea đã cập nhật ở tick sau) ⇒ chuyển đổi rồi sao chép luôn văn bản kết quả.
                onPaste() {
                    if (! this.autoOnPaste || this.loading) return;
                    const clip = this.reserveClipboard();
                    setTimeout(() => this.run(true, clip), 0);
                },

                // Điện thoại (Safari/iOS…) chỉ cho ghi clipboard NGAY trong thao tác của người dùng, còn kết quả
                // phải chờ máy chủ. Nên ghi clipboard ngay lúc dán với nội dung là một Promise, có kết quả mới resolve.
                reserveClipboard() {
                    if (! window.ClipboardItem || ! navigator.clipboard?.write) return null;

                    let resolve, reject;
                    const blob = new Promise((res, rej) => { resolve = res; reject = rej; });
                    blob.catch(() => {});

                    try {
                        const written = navigator.clipboard.write([new ClipboardItem({ 'text/plain': blob })])
                            .then(() => true, () => false);

                        return { resolve, reject, written };
                    } catch (e) {
                        return null;
                    }
                },

                async run(auto = false, clip = null) {
                    if (this.loading || this.text.trim() === '') {
                        clip?.reject(new Error('skip'));
                        return;
                    }

                    this.loading = true;
                    this.error = '';
                    this.autoNotice = '';

                    try {
                        const response = await fetch(this.url, {
                            method: 'POST',
                            headers: {
                                'Content-Type': 'application/json',
                                'Accept': 'application/json',
                                'X-Requested-With': 'XMLHttpRequest',
                                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                            },
                            body: JSON.stringify({ text: this.text }),
                        });

                        const payload = await response.json().catch(() => ({}));

                        if (response.status === 419) {
                            this.error = 'Phiên làm việc đã hết hạn. Hãy tải lại trang rồi thử lại.';
                        } else if (! response.ok) {
                            this.error = (payload.errors && Object.values(payload.errors)[0]?.[0])
                                || payload.message
                                || 'Không xử lý được. Vui lòng thử lại.';
                        } else {
                            this.result = payload;
                            this.copied = '';
                            if (auto) {
                                let ok = false;
                                if (clip) {
                                    clip.resolve(new Blob([payload.output], { type: 'text/plain' }));
                                    ok = await clip.written;
                                }
                                if (! ok) {
                                    try { await navigator.clipboard.writeText(payload.output); ok = true; } catch (e) {}
                                }
                                this.autoCopied = ok;
                                this.autoNotice = ok
                                    ? '✓ Đã chuyển đổi và sao chép văn bản kết quả.'
                                    : 'Đã chuyển đổi — trình duyệt không cho tự sao chép, chạm nút bên cạnh để sao chép.';
                            }
                        }
                    } catch (e) {
                        this.error = 'Không kết nối được máy chủ. Vui lòng thử lại.';
                    } finally {
                        clip?.reject(new Error('no result')); // đã resolve thì lệnh này không còn tác dụng
                        this.loading = false;
                    }
                },

                async copyAfterBlocked() {
                    if (! this.result) return;
                    if (await this.copy(this.result.output, 'output')) {
                        this.autoCopied = true;
                        this.autoNotice = '✓ Đã sao chép văn bản kết quả.';
                    }
                },

                clearAll() {
                    this.text = '';
                    this.result = null;
                    this.error = '';
                    this.copied = '';
                    this.autoNotice = '';
                },

                async copy(value, key) {
                    try {
                        await navigator.clipboard.writeText(value);
                    } catch (e) {
                        // Trình duyệt chặn clipboard (http / quyền): chọn sẵn văn bản để bấm Ctrl+C.
                        document.querySelector('[data-testid="bulk-output"]')?.select();
                        return false;
                    }

                    this.copied = key;
                    setTimeout(() => { if (this.copied === key) this.copied = ''; }, 2000);

                    return true;
                },
            };
        }
    </script>
    @endpush
</x-app-layout>
