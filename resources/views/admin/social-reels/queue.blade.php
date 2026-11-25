<x-app-layout>
    <x-slot name="header">
        <h2 class="font-bold text-2xl text-gray-800 leading-tight tracking-tight">
            📝 {{ __('Hàng chờ Reels / Cấu hình Bot') }}
        </h2>
    </x-slot>

    <div class="py-6 px-4 max-w-4xl mx-auto space-y-4"
         x-data="{ copied: null }"
         x-init="(() => { try { localStorage.setItem('reelQueueSeen', '{{ $stats['latest_id'] }}') } catch (e) {} })()">
        @if (session('success'))
            <div class="bg-emerald-50 border border-emerald-200 rounded-xl p-4 text-sm text-emerald-700">{{ session('success') }}</div>
        @endif
        @if (session('error'))
            <div class="bg-red-50 border border-red-200 rounded-xl p-4 text-sm text-red-700">{{ session('error') }}</div>
        @endif
        @if ($errors->any())
            <div class="bg-red-50 border border-red-200 rounded-xl p-4 text-sm text-red-700">{{ $errors->first() }}</div>
        @endif

        @include('admin.social-reels.partials.account-switcher')

        @if (session('bot_token'))
            <div class="bg-amber-50 border border-amber-200 rounded-xl p-4 text-sm space-y-2" data-testid="bot-token">
                <p class="font-semibold text-amber-800">Mã bot (chỉ hiện lần này, không gửi cho ai):</p>
                <input type="text" readonly value="{{ session('bot_token') }}" onclick="this.select()" class="w-full rounded-lg border-amber-200 font-mono text-xs">
            </div>
        @endif

        {{-- Chế độ đăng: tay hay bot tự đăng (tools/reel-bot). Bot gặp sự cố sẽ tự chuyển về đăng tay. --}}
        {{-- Trạng thái bot tự làm mới mỗi 10 giây (không cần tải lại trang). --}}
        <div class="space-y-4"
             x-data="{
                bot: @js($bot->status()),
                async refresh() {
                    try {
                        const res = await fetch('{{ route('admin.social-reels.queue-status') }}', { credentials: 'same-origin', cache: 'no-store', headers: { 'Accept': 'application/json' } });
                        if (res.ok) this.bot = (await res.json()).bot;
                    } catch (e) {}
                },
                ago(s) { return s === null ? 'chưa từng kết nối' : (s < 60 ? s + ' giây trước' : Math.floor(s / 60) + ' phút trước'); },
                cmd() {
                    const c = this.bot.command;
                    if (!c) return null;
                    const name = c.type === 'login' ? 'Mở trình duyệt để đăng nhập' : (c.type === 'test_comment' ? 'Đăng comment thử' : 'Chạy lại bot');
                    if (c.status === 'pending') return { cls: 'bg-amber-50 text-amber-800', text: '⏳ ' + name + ': đã gửi, đang đợi bot nhận' + (this.bot.online ? ' (tối đa khoảng 20 giây).' : '. Bot đang tắt: bấm đúp start-bot.bat trong thư mục tools/reel-bot để mở bot.') };
                    if (c.status === 'running') return { cls: 'bg-sky-50 text-sky-800', text: '🔄 ' + name + ': ' + (c.message || 'đang chạy') };
                    if (c.status === 'done') return { cls: 'bg-emerald-50 text-emerald-800', text: '✅ ' + name + ': ' + (c.message || 'xong') };
                    return { cls: 'bg-red-50 text-red-700', text: '❌ ' + name + ': ' + (c.message || 'lỗi') };
                },
             }"
             x-init="setInterval(() => refresh(), 10000)">
        <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-4 text-sm space-y-3" data-testid="bot-panel">
            <div class="flex flex-wrap items-center gap-2">
                <span class="font-semibold text-gray-800">🤖 Chế độ đăng:</span>
                <span x-show="bot.mode === 'auto'" class="px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-700 font-semibold">Bot tự đăng</span>
                <span x-show="bot.mode === 'api'" x-cloak class="px-2 py-0.5 rounded-full bg-sky-100 text-sky-700 font-semibold">API Facebook</span>
                <span x-show="bot.mode === 'manual'" class="px-2 py-0.5 rounded-full bg-gray-100 text-gray-700 font-semibold">Đăng tay</span>
                <span class="px-2 py-0.5 rounded-full text-xs"
                      x-bind:class="bot.online ? 'bg-emerald-50 text-emerald-700' : (bot.mode === 'auto' ? 'bg-red-50 text-red-700' : 'bg-gray-50 text-gray-500')"
                      x-text="(bot.online ? '● Bot đang kết nối' : '○ Bot mất kết nối') + ' (' + ago(bot.last_seen_ago) + ')'"
                      data-testid="bot-connection"></span>
            </div>
            <p x-show="bot.mode === 'auto' && !bot.online" x-cloak class="text-red-700 bg-red-50 rounded-lg p-2">
                ⚠️ Đang chọn <b>Bot tự đăng</b> nhưng máy chạy bot không kết nối: link sẽ nằm chờ, không ai đăng.
                Hãy mở cửa sổ bot (<code>npm start</code> trong tools\reel-bot) hoặc chuyển về <b>Đăng tay</b>.
            </p>
            <p x-show="bot.mode === 'api'" x-cloak class="text-sky-800 bg-sky-50 rounded-lg p-2" data-testid="api-mode-note">
                🔗 <b>API Facebook</b>: máy chủ tự đăng hàng chờ bằng token Page trong Kho Reels (không cần bot, không cần mở trình duyệt),
                theo đúng nhịp "cách nhau" và "tối đa / ngày" bên dưới. Comment đứng tên Page <b>{{ $apiPage ?: '(chưa kết nối)' }}</b>;
                chỉ đăng được lên Reels <b>của chính Page đó</b>. Token / quyền lỗi thì tự chuyển về đăng tay.
            </p>
            <p class="text-gray-600">
                Hôm nay bot đã đăng <b x-text="bot.posts_today"></b>/<span x-text="bot.daily_cap"></span> comment,
                cách nhau tối thiểu <span x-text="bot.interval"></span> giây.
            </p>
            <p class="text-gray-600" data-testid="bot-poll">
                ⏱️ Bot quét hàng chờ mỗi <b x-text="bot.poll_seconds"></b> giây (cộng thêm vài giây ngẫu nhiên).
                Khác với "cách nhau": đây là tần suất bot <i>hỏi</i> có link mới không, còn "cách nhau" là khoảng nghỉ giữa 2 comment được đăng.
            </p>
            <p x-show="bot.paused_reason" x-cloak class="text-red-700 bg-red-50 rounded-lg p-2" data-testid="bot-paused">
                ⚠️ Bot đã tự dừng, chuyển về đăng tay: <span x-text="bot.paused_reason">{{ $botState['paused_reason'] }}</span>
            </p>
            <details class="text-xs text-gray-500">
                <summary class="cursor-pointer">Các trạng thái nghĩa là gì?</summary>
                <ul class="mt-1 space-y-0.5 list-disc list-inside">
                    <li><b>Chế độ đăng</b> là lựa chọn của admin: Đăng tay, Bot tự đăng (trình duyệt trên máy admin) hoặc API Facebook (máy chủ đăng qua Graph API, không cần bot).</li>
                    <li><b>Kết nối</b> cho biết máy chạy bot (cửa sổ <code>npm start</code>) có đang hỏi việc máy chủ không. Bot hỏi theo nhịp quét đã đặt; quá {{ $bot->offlineAfter() }} giây không thấy thì báo mất kết nối.</li>
                    <li>Muốn bot đăng thì cần <b>cả hai</b>: chọn Bot tự đăng <b>và</b> bot đang kết nối.</li>
                </ul>
            </details>

            @if ($canEditBot)
                <form method="POST" action="{{ route('admin.social-reels.bot') }}" class="flex flex-wrap items-end gap-3">
                    @csrf
                    @method('PUT')
                    <label class="space-y-1">
                        <span class="block text-xs text-gray-500">Chế độ</span>
                        <select name="mode" class="rounded-lg border-gray-200 text-sm">
                            <option value="manual" @selected($bot->mode() === 'manual')>Đăng tay</option>
                            <option value="auto" @selected($bot->auto())>Bot tự đăng</option>
                            <option value="api" @selected($bot->api())>API Facebook</option>
                        </select>
                    </label>
                    <label class="space-y-1">
                        <span class="block text-xs text-gray-500">Cách nhau (giây)</span>
                        <input type="number" name="interval" min="{{ \App\Services\Social\ReelBotService::MIN_INTERVAL }}" max="{{ \App\Services\Social\ReelBotService::MAX_INTERVAL }}" value="{{ $bot->interval() }}" class="w-24 rounded-lg border-gray-200 text-sm">
                    </label>
                    <label class="space-y-1">
                        <span class="block text-xs text-gray-500">Quét hàng chờ mỗi (giây)</span>
                        <input type="number" name="poll" min="{{ \App\Services\Social\ReelBotService::MIN_POLL }}" max="{{ \App\Services\Social\ReelBotService::MAX_POLL }}" value="{{ $bot->pollSeconds() }}" class="w-24 rounded-lg border-gray-200 text-sm">
                    </label>
                    <label class="space-y-1">
                        <span class="block text-xs text-gray-500">Tối đa / ngày</span>
                        <input type="number" name="daily_cap" min="1" max="200" value="{{ $bot->dailyCap() }}" class="w-24 rounded-lg border-gray-200 text-sm">
                    </label>
                    <button type="submit" class="px-3 py-2 rounded-xl bg-gray-800 text-white text-sm font-semibold hover:bg-gray-900">Lưu</button>
                </form>
                <form method="POST" action="{{ route('admin.social-reels.bot-token') }}"
                      onsubmit="return confirm('Tạo mã mới sẽ làm mã bot cũ hết hiệu lực. Tiếp tục?')">
                    @csrf
                    <button type="submit" class="text-xs text-gray-600 underline">{{ $bot->hasToken() ? 'Tạo lại mã bot' : 'Tạo mã bot' }}</button>
                </form>
            @endif
        </div>

        {{-- Cấu hình Bot: Page và hồ sơ trình duyệt bot dùng. Bot tự áp dụng; lệnh gửi qua lần hỏi việc kế tiếp (~20 giây). --}}
        <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-4 text-sm space-y-3" data-testid="bot-config">
            <p class="font-semibold text-gray-800">⚙️ Cấu hình Bot: Page và trình duyệt</p>
            <p class="text-gray-600">
                Bot đang dùng: Page <b x-text="bot.active_page || 'chưa rõ (bot chưa kết nối)'"></b>
                · hồ sơ <code class="bg-gray-100 rounded px-1" x-text="bot.active_profile || '—'"></code>
            </p>
            <p x-show="bot.online && bot.active_profile && bot.active_profile !== bot.profile" x-cloak class="text-amber-800 bg-amber-50 rounded-lg p-2">
                Đã lưu hồ sơ <b x-text="bot.profile"></b> nhưng bot chưa chuyển sang (bot áp dụng khi hỏi việc, khoảng 20 giây một lần).
            </p>
            <p x-show="cmd()" x-cloak class="rounded-lg p-2" x-bind:class="cmd() ? cmd().cls : ''" x-text="cmd() ? cmd().text : ''" data-testid="bot-command"></p>

            @if ($canEditBot)
                <form method="POST" action="{{ route('admin.social-reels.bot-target') }}" class="flex flex-wrap items-end gap-3">
                    @csrf
                    @method('PUT')
                    <label class="space-y-1 grow sm:grow-0">
                        <span class="block text-xs text-gray-500">Tên Page (đúng như trên Facebook)</span>
                        <input type="text" name="page_name" required maxlength="100" value="{{ old('page_name', $bot->pageName()) }}" class="w-full sm:w-64 rounded-lg border-gray-200 text-sm">
                    </label>
                    <label class="space-y-1">
                        <span class="block text-xs text-gray-500">Hồ sơ trình duyệt</span>
                        <input type="text" name="profile" required maxlength="30" value="{{ old('profile', $bot->profile()) }}" pattern="[a-z0-9][a-z0-9_-]{0,29}" class="w-40 rounded-lg border-gray-200 text-sm">
                    </label>
                    <button type="submit" class="px-3 py-2 rounded-xl bg-gray-800 text-white text-sm font-semibold hover:bg-gray-900">Lưu</button>
                </form>
                <div class="flex flex-wrap gap-2">
                    <form method="POST" action="{{ route('admin.social-reels.bot-command') }}"
                          onsubmit="return confirm('Bot sẽ mở trình duyệt trên máy chạy bot để đăng nhập Facebook. Trong lúc đó bot không đăng. Tiếp tục?')">
                        @csrf
                        <input type="hidden" name="type" value="login">
                        <button type="submit" class="px-3 py-2 rounded-xl bg-blue-600 text-white text-sm font-semibold hover:bg-blue-700" data-testid="bot-login">🔑 Mở trình duyệt để đăng nhập / chuyển Page</button>
                    </form>
                    <form method="POST" action="{{ route('admin.social-reels.bot-command') }}"
                          onsubmit="return confirm('Chạy lại bot (khoảng vài giây bot không hoạt động). Tiếp tục?')">
                        @csrf
                        <input type="hidden" name="type" value="restart">
                        <button type="submit" class="px-3 py-2 rounded-xl bg-white border border-gray-300 text-gray-800 text-sm font-semibold hover:bg-gray-50" data-testid="bot-restart">🔄 Chạy lại bot</button>
                    </form>
                </div>
                @if ($testReels->isNotEmpty())
                    <form method="POST" action="{{ route('admin.social-reels.bot-command') }}" class="flex flex-wrap items-end gap-3"
                          onsubmit="return confirm('Bot sẽ đăng comment này lên Reels đã chọn bằng Page đang đăng nhập (comment thật, công khai). Tiếp tục?')">
                        @csrf
                        <input type="hidden" name="type" value="test_comment">
                        <label class="space-y-1">
                            <span class="block text-xs text-gray-500">Reels</span>
                            <select name="reel_id" class="rounded-lg border-gray-200 text-sm max-w-[16rem]">
                                @foreach ($testReels as $r)
                                    <option value="{{ $r->id }}">{{ \Illuminate\Support\Str::limit($r->title ?: $r->permalink, 40) }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label class="space-y-1 grow sm:grow-0">
                            <span class="block text-xs text-gray-500">Nội dung comment thử</span>
                            <input type="text" name="text" required maxlength="200" value="inbox em nhé" class="w-full sm:w-56 rounded-lg border-gray-200 text-sm">
                        </label>
                        <button type="submit" class="px-3 py-2 rounded-xl bg-emerald-600 text-white text-sm font-semibold hover:bg-emerald-700" data-testid="bot-test-comment">🧪 Đăng comment thử</button>
                    </form>
                @endif
            @else
                <p class="text-xs text-gray-500">Chỉ Admin được đổi Page, đăng nhập lại, đăng comment thử hoặc chạy lại bot.</p>
            @endif

            <details class="text-xs text-gray-500">
                <summary class="cursor-pointer">Cách đổi sang Page khác</summary>
                <ol class="mt-1 space-y-0.5 list-decimal list-inside">
                    <li>Nhập <b>tên Page mới</b> và một <b>tên hồ sơ</b> mới (chữ thường, số, gạch), ví dụ <code>page2</code>. Mỗi Page nên có hồ sơ riêng để khỏi đăng nhập lại khi đổi qua lại. Bấm <b>Lưu</b>.</li>
                    <li>Bấm <b>Mở trình duyệt để đăng nhập</b>. Trên máy chạy bot sẽ hiện cửa sổ Facebook: đăng nhập tài khoản quản lý Page, bấm ảnh đại diện để chuyển sang Page mới, rồi <b>đóng cửa sổ</b>.</li>
                    <li>Thêm Reels của Page mới vào <a href="{{ route('admin.social-reels.index') }}" class="underline">Kho Reels</a> (bot chỉ đăng vào Reels có trong Kho).</li>
                    <li>Bot đang tắt thì bấm đúp <code>start-bot.bat</code> trong thư mục <code>tools/reel-bot</code> để mở. Bot đã mở thì chỉ cần bấm <b>Chạy lại bot</b> khi muốn nạp lại cấu hình.</li>
                </ol>
            </details>
        </div>
        </div>

        @if ($inProgress->isNotEmpty())
            <div class="bg-amber-50 border border-amber-200 rounded-2xl p-4 text-sm space-y-2" data-testid="queue-in-progress">
                <p class="font-semibold text-amber-800">⏳ Bot đang đăng / chưa chắc đã đăng ({{ $inProgress->count() }} link)</p>
                <p class="text-amber-700">Mở Reels kiểm tra: đã thấy comment thì bấm <b>Đã đăng</b>, chưa thấy thì bấm <b>Đưa lại hàng chờ</b>.</p>
                <ul class="text-xs text-amber-800 space-y-0.5">
                    @foreach ($inProgress as $item)
                        <li>• <a href="{{ $item->reel?->permalink }}" target="_blank" rel="noopener noreferrer" class="underline">{{ $item->reel?->title ?: 'Reels #'.$item->social_reel_id }}</a>
                            — {{ \Illuminate\Support\Str::limit((string) $item->linkRequest?->product_name, 50) }}
                            @if ($item->error) <span class="text-red-700">({{ $item->error }})</span> @endif
                        </li>
                    @endforeach
                </ul>
                <div class="flex flex-wrap gap-2">
                    <form method="POST" action="{{ route('admin.social-reels.queue-posted') }}">
                        @csrf
                        @foreach ($inProgress as $item)
                            <input type="hidden" name="ids[]" value="{{ $item->id }}">
                        @endforeach
                        <button type="submit" class="px-3 py-2 rounded-xl bg-orange-500 text-white text-sm font-semibold hover:bg-orange-600">✔️ Đã đăng</button>
                    </form>
                    <form method="POST" action="{{ route('admin.social-reels.queue-requeue') }}">
                        @csrf
                        @foreach ($inProgress as $item)
                            <input type="hidden" name="ids[]" value="{{ $item->id }}">
                        @endforeach
                        <button type="submit" class="px-3 py-2 rounded-xl bg-white border border-amber-300 text-amber-800 text-sm font-semibold">↩️ Đưa lại hàng chờ</button>
                    </form>
                </div>
            </div>
        @endif

        {{-- Mẫu câu comment: bot, API và nút "Sao chép" khi đăng tay đều dùng chung. --}}
        <details class="bg-white rounded-2xl shadow-sm border border-gray-100 p-4 text-sm" data-testid="comment-template">
            <summary class="cursor-pointer font-semibold text-gray-800">✍️ Mẫu câu comment lên Reels</summary>
            <div class="mt-3 grid grid-cols-1 lg:grid-cols-2 gap-4">
                @if ($canEditBot)
                    <form method="POST" action="{{ route('admin.social-reels.template') }}" class="space-y-3">
                        @csrf
                        @method('PUT')
                        <p class="text-xs text-gray-500">
                            Mỗi comment gộp tối đa {{ \App\Services\Social\ReelCommentService::QUEUE_BATCH_SIZE }} sản phẩm cùng Reels: <b>Tiêu đề</b>, rồi <b>Mẫu dòng</b> lặp cho từng sản phẩm, cuối cùng là <b>Chân</b>.
                            Trong Mẫu dòng: <code>{stt}</code> = 1️⃣ 2️⃣…, <code>{ten_san_pham}</code> = tên sản phẩm, <code>{link}</code> = link hoàn tiền thật hệ thống tạo ra (bắt buộc).
                        </p>
                        <label class="block space-y-1">
                            <span class="block text-xs font-medium text-gray-700">Tiêu đề (để trống = không có)</span>
                            <textarea name="header" rows="2" maxlength="{{ \App\Services\Social\ReelCommentService::TEMPLATE_MAX['header'] }}" class="w-full rounded-lg border-gray-200 text-sm">{{ old('header', $template['header']) }}</textarea>
                        </label>
                        <label class="block space-y-1">
                            <span class="block text-xs font-medium text-gray-700">Mẫu dòng mỗi sản phẩm <span class="text-red-500">*</span></span>
                            <textarea name="item" rows="3" required maxlength="{{ \App\Services\Social\ReelCommentService::TEMPLATE_MAX['item'] }}" class="w-full rounded-lg border-gray-200 text-sm font-mono">{{ old('item', $template['item']) }}</textarea>
                            @error('item')<span class="text-xs text-red-600">{{ $message }}</span>@enderror
                        </label>
                        <label class="block space-y-1">
                            <span class="block text-xs font-medium text-gray-700">Chân (để trống = không có)</span>
                            <textarea name="footer" rows="3" maxlength="{{ \App\Services\Social\ReelCommentService::TEMPLATE_MAX['footer'] }}" class="w-full rounded-lg border-gray-200 text-sm">{{ old('footer', $template['footer']) }}</textarea>
                        </label>
                        <p class="text-xs text-amber-700">ℹ️ Nên giữ câu ghi rõ đây là link tiếp thị liên kết (Facebook và luật quảng cáo yêu cầu công khai).</p>
                        <div class="flex flex-wrap gap-2">
                            <button type="submit" class="px-3 py-2 rounded-xl bg-gray-800 text-white text-sm font-semibold hover:bg-gray-900">Lưu mẫu câu</button>
                            <button type="submit" name="reset" value="1" formnovalidate class="px-3 py-2 rounded-xl bg-gray-100 text-gray-700 text-sm hover:bg-gray-200"
                                    onclick="return confirm('Quay về mẫu câu mặc định?')">↺ Mẫu mặc định</button>
                        </div>
                    </form>
                @endif
                <div class="space-y-1">
                    <p class="text-xs font-medium text-gray-700">Xem trước (2 sản phẩm ví dụ, theo mẫu đang lưu)</p>
                    <pre class="whitespace-pre-wrap break-all bg-gray-50 border border-gray-100 rounded-lg p-3 text-sm text-gray-800" data-testid="template-preview">{{ $templatePreview }}</pre>
                </div>
            </div>
        </details>

        {{-- Lịch sử bot hôm nay (mỗi lô = 1 comment): giờ, kết quả, Reels nào, link nào. --}}
        @php
            $resultLabels = [
                'posted' => ['✅ Đã đăng', 'bg-emerald-50 text-emerald-700'],
                'uncertain' => ['❓ Chưa chắc đã đăng', 'bg-amber-50 text-amber-700'],
                'blocked' => ['⛔ Bị chặn', 'bg-red-50 text-red-700'],
                'failed' => ['⚠️ Lỗi, trả lại hàng chờ', 'bg-red-50 text-red-700'],
            ];
        @endphp
        <details class="bg-white rounded-2xl shadow-sm border border-gray-100 p-4 text-sm" data-testid="bot-log" @if (count($botLog)) open @endif>
            <summary class="cursor-pointer font-semibold text-gray-800">
                📜 Lịch sử bot hôm nay
                <span class="ml-1 text-xs font-medium text-gray-500">({{ collect($botLog)->where('result', 'posted')->count() }} comment đã đăng · {{ collect($botLog)->where('result', 'posted')->sum(fn ($e) => $e['items']->count()) }} link)</span>
            </summary>
            @if (empty($botLog))
                <p class="mt-3 text-gray-500">Hôm nay bot chưa đăng comment nào.</p>
            @else
                <div class="mt-3 divide-y divide-gray-100">
                    @foreach ($botLog as $entry)
                        @php([$label, $class] = $resultLabels[$entry['result']] ?? [$entry['result'], 'bg-gray-50 text-gray-600'])
                        <div class="py-2.5 space-y-1" data-testid="bot-log-entry">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="font-mono text-xs text-gray-500">{{ $entry['at']->format('H:i:s') }}</span>
                                <span class="px-2 py-0.5 rounded-full text-xs font-semibold {{ $class }}">{{ $label }}</span>
                                @if ($entry['reel'])
                                    <a href="{{ $entry['reel']->permalink }}" target="_blank" rel="noopener noreferrer" class="text-blue-700 hover:underline">
                                        🎬 {{ $entry['reel']->title ?: 'Reels #'.$entry['reel']->id }}
                                    </a>
                                @endif
                            </div>
                            @if ($entry['error'])
                                <p class="text-xs text-red-700">{{ $entry['error'] }}</p>
                            @endif
                            @if ($entry['timings'])
                                @php($t = $entry['timings'])
                                @php($sec = fn ($ms) => number_format($ms / 1000, 1, ',', '').'s')
                                <p class="text-xs text-gray-500" data-testid="bot-log-timings">⏱ Bot:
                                    @isset($t['browser']) mở trình duyệt {{ $sec($t['browser']) }} · @endisset
                                    @isset($t['open']) mở Reels {{ $sec($t['open']) }} ({{ $t['reused'] ? 'dùng lại tab' : 'tải trang mới' }}) · @endisset
                                    @isset($t['composer']) ô bình luận {{ $sec($t['composer']) }} · @endisset
                                    @isset($t['type']) gõ {{ $sec($t['type']) }} · @endisset
                                    @isset($t['confirm']) Facebook xác nhận {{ $sec($t['confirm']) }}@isset($t['appear']) (comment hiện sau {{ $sec($t['appear']) }}, chờ hết "Posting…" {{ $sec(max(0, $t['confirm'] - $t['appear'])) }})@endisset @endisset
                                    @php($wait = $entry['items']->first()?->waitSeconds())
                                    @if ($wait !== null) — user chờ tổng {{ $wait }} giây @endif
                                </p>
                            @endif
                            <ul class="text-xs text-gray-600 space-y-0.5 pl-1">
                                @foreach ($entry['items'] as $item)
                                    <li class="break-all">• {{ \Illuminate\Support\Str::limit((string) $item->linkRequest?->product_name, 60) }}
                                        @php($aff = (string) $item->linkRequest?->affiliate_url)
                                        — @if (\Illuminate\Support\Str::startsWith($aff, ['https://', 'http://']))<a href="{{ $aff }}" target="_blank" rel="noopener noreferrer" class="text-emerald-700 hover:underline">{{ $aff }}</a>@else{{ $aff }}@endif
                                        <span class="text-gray-400">· {{ $item->user?->name ?? 'User #'.$item->user_id }}</span>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endforeach
                </div>
            @endif
        </details>

        <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-4 text-sm space-y-1.5" data-testid="queue-summary">
            <p>Đang chờ đăng: <b class="text-orange-600">{{ $stats['count'] }}</b> link, gộp thành <b>{{ $batches->count() }}</b> comment.</p>
            <p class="text-gray-500">Cách làm: bấm <b>Sao chép</b> → <b>Mở Reels</b> → chọn bình luận dưới tên Page → dán và đăng → quay lại bấm <b>Đã đăng</b>.
                Link trùng (cùng người, cùng sản phẩm) đã được bỏ qua tự động.</p>
            <p><a href="{{ route('admin.social-reels.index') }}" class="text-emerald-700 font-semibold hover:underline">← Về Kho Reels</a></p>
        </div>

        @forelse ($batches as $i => $batch)
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-4 space-y-3" data-testid="queue-batch">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="min-w-0">
                        <p class="font-semibold text-gray-800">
                            🎬 {{ $batch['reel']?->title ?: 'Reels #'.($batch['reel']?->id ?? '?') }}
                            <span class="ml-1 text-xs font-medium text-orange-600 bg-orange-50 rounded-full px-2 py-0.5">{{ $batch['items']->count() }} sản phẩm</span>
                        </p>
                        @if ($batch['reel'] && ! $batch['reel']->is_active)
                            <p class="text-xs text-amber-700">Reels này đang tạm dừng.</p>
                        @endif
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <button type="button"
                                @click="navigator.clipboard.writeText($refs.msg{{ $i }}.value).then(() => { copied = {{ $i }}; setTimeout(() => { if (copied === {{ $i }}) copied = null }, 2000) })"
                                class="px-3 py-2 rounded-xl bg-emerald-600 text-white text-sm font-semibold hover:bg-emerald-700">
                            <span x-text="copied === {{ $i }} ? '✅ Đã chép' : '📋 Sao chép'"></span>
                        </button>
                        @if ($batch['reel'])
                            <a href="{{ $batch['reel']->permalink }}" target="_blank" rel="noopener noreferrer"
                               class="px-3 py-2 rounded-xl bg-blue-600 text-white text-sm font-semibold hover:bg-blue-700">🎬 Mở Reels</a>
                        @endif
                        <form method="POST" action="{{ route('admin.social-reels.queue-posted') }}"
                              onsubmit="return confirm('Xác nhận đã đăng comment này lên Reels?')">
                            @csrf
                            @foreach ($batch['items'] as $item)
                                <input type="hidden" name="ids[]" value="{{ $item->id }}">
                            @endforeach
                            <button type="submit" class="px-3 py-2 rounded-xl bg-orange-500 text-white text-sm font-semibold hover:bg-orange-600" data-testid="queue-posted">✔️ Đã đăng</button>
                        </form>
                    </div>
                </div>

                <textarea x-ref="msg{{ $i }}" readonly rows="{{ min(16, 4 + $batch['items']->count() * 3) }}"
                          class="w-full rounded-xl border-gray-200 bg-gray-50 text-sm font-mono">{{ $batch['message'] }}</textarea>

                <ul class="text-xs text-gray-500 space-y-0.5">
                    @foreach ($batch['items'] as $item)
                        <li>• {{ $item->user?->name ?? 'User #'.$item->user_id }} — {{ \Illuminate\Support\Str::limit((string) $item->linkRequest?->product_name, 60) }} · {{ $item->created_at?->format('d/m H:i') }}</li>
                    @endforeach
                </ul>
            </div>
        @empty
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-6 text-center text-sm text-gray-500" data-testid="queue-empty">
                🎉 Không có link nào đang chờ đăng.
            </div>
        @endforelse
    </div>
</x-app-layout>
