{{--
    Nút "Liên kết Zalo" cạnh lời chào. Chỉ hiện với user trong agent.web_button_users và CHƯA liên kết Zalo.
    Bấm nút => POST /zalo-link-code => hiện mã dùng một lần để nhắn cho bot: #lienket MÃ.
--}}
@php($zaloLinks = app(\App\Services\Agent\AgentAccountLinkService::class))
@if ($zaloLinks->webButtonAllowedFor(auth()->user()) && ! $zaloLinks->isLinked(auth()->user()))
    <div x-data="{
            open: false, loading: false, code: '', minutes: 10, error: '', copied: false,
            copy() {
                var text = '#lienket ' + this.code, self = this;
                var done = function () { self.copied = true; setTimeout(function () { self.copied = false; }, 2000); };
                var fallback = function () {
                    var ta = document.createElement('textarea');
                    ta.value = text; ta.setAttribute('readonly', ''); ta.style.position = 'fixed'; ta.style.opacity = '0';
                    document.body.appendChild(ta); ta.select();
                    try { if (document.execCommand('copy')) { done(); } } catch (e) {}
                    document.body.removeChild(ta);
                };
                if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(text).then(done, fallback); } else { fallback(); }
            },
            async getCode() {
                this.open = true; this.loading = true; this.error = ''; this.code = ''; this.copied = false;
                try {
                    const res = await fetch('{{ route('zalo-link-code.store') }}', {
                        method: 'POST',
                        headers: {
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': (document.querySelector('meta[name=csrf-token]') || {}).content || '{{ csrf_token() }}',
                        },
                        credentials: 'same-origin',
                    });
                    const data = await res.json().catch(function () { return {}; });
                    if (res.ok && data.code) { this.code = data.code; this.minutes = data.expires_in_minutes; }
                    else if (res.status === 419) { this.error = 'Phiên đã hết hạn, vui lòng tải lại trang.'; }
                    else if (res.status === 429) { this.error = 'Bạn thử quá nhanh, vui lòng đợi một chút.'; }
                    else { this.error = data.error || 'Không tạo được mã, vui lòng thử lại.'; }
                } catch (e) { this.error = 'Lỗi kết nối, vui lòng thử lại.'; }
                this.loading = false;
            },
        }" class="max-w-[55%]">
        <button type="button" @click="getCode()"
                class="rounded-lg bg-blue-50 text-blue-700 text-xs font-medium px-2.5 py-1 text-left leading-tight whitespace-normal hover:bg-blue-100">
            Liên kết Zalo (để sử dụng ZaloBot)
        </button>

        <div x-show="open" x-cloak x-transition @click.outside="open = false"
             style="display:none" class="absolute left-4 right-4 mt-2 z-20 rounded-xl border border-blue-100 bg-white p-3 shadow-lg text-sm text-gray-700">
            <p x-show="loading" class="text-gray-400">Đang tạo mã...</p>
            <p x-show="error" x-text="error" class="text-red-600"></p>
            <div x-show="code">
                <p>Nhắn tin cho bot Zalo nội dung:</p>
                <p class="my-2 rounded-lg bg-gray-50 px-3 py-2 font-mono text-base font-semibold tracking-wider text-gray-900 select-all">#lienket <span x-text="code"></span></p>
                <button type="button" @click="copy()"
                        class="mb-2 w-full rounded-lg bg-blue-600 px-3 py-2 text-sm font-medium text-white hover:bg-blue-700 active:bg-blue-800">
                    <span x-show="! copied">Sao chép nội dung</span>
                    <span x-show="copied" style="display:none">Đã sao chép ✓</span>
                </button>
                <p class="text-xs text-gray-500">Mã dùng một lần, hết hạn sau <span x-text="minutes"></span> phút. Đừng chia sẻ mã này cho người khác.</p>
            </div>
        </div>
    </div>
@endif
