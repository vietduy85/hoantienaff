<x-app-layout>
    <x-slot name="header">
        <h2 class="font-bold text-2xl text-gray-800 leading-tight tracking-tight">
            Yêu cầu {{ $req->reference }}
        </h2>
    </x-slot>

    <div class="py-6 px-4 max-w-2xl mx-auto space-y-4">
        @if (session('success'))
            <div class="bg-emerald-50 border border-emerald-200 rounded-xl p-4 text-sm text-emerald-700">{{ session('success') }}</div>
        @endif
        @if (session('error'))
            <div class="bg-red-50 border border-red-200 rounded-xl p-4 text-sm text-red-700">{{ session('error') }}</div>
        @endif
        @if ($errors->any())
            <div class="bg-red-50 border border-red-200 rounded-xl p-4 text-sm text-red-700">{{ $errors->first() }}</div>
        @endif

        <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-5 text-sm space-y-2" data-testid="dd-admin-detail">
            <div class="flex justify-between gap-3"><span class="text-gray-500">Trạng thái</span><strong>{{ $req->statusLabel() }}</strong></div>
            <div class="flex justify-between gap-3"><span class="text-gray-500">Email (người gửi khai)</span><strong class="break-all text-right">{{ $req->email }}</strong></div>
            <div class="flex justify-between gap-3"><span class="text-gray-500">Nền tảng</span><strong>{{ $req->platformLabel() }}</strong></div>
            <div class="flex justify-between gap-3"><span class="text-gray-500">Tài khoản cần ngắt kết nối (tự khai)</span><strong class="break-all text-right">{{ $req->account }}</strong></div>
            <div class="flex justify-between gap-3"><span class="text-gray-500">Gửi lúc</span><span>{{ $req->created_at->format('d/m/Y H:i') }}</span></div>
            <div class="flex justify-between gap-3"><span class="text-gray-500">Xác minh email lúc</span><span>{{ $req->verified_at?->format('d/m/Y H:i') ?? 'Chưa xác minh' }}</span></div>
            @if ($req->processed_at)
                <div class="flex justify-between gap-3"><span class="text-gray-500">Xử lý lúc</span><span>{{ $req->processed_at->format('d/m/Y H:i') }} bởi {{ $req->processor?->name ?? '—' }}</span></div>
            @endif
            @if ($req->admin_note)
                <div class="flex justify-between gap-3"><span class="text-gray-500">Ghi chú</span><span class="text-right">{{ $req->admin_note }}</span></div>
            @endif
            @if ($req->result)
                <div class="rounded-xl bg-gray-50 border border-gray-200 p-3 text-xs space-y-0.5" data-testid="dd-admin-result">
                    <div>Comment đã xóa nội dung: <strong>{{ $req->result['comments_scrubbed'] ?? 0 }}</strong></div>
                    <div>Đã ngắt kết nối: <strong>{{ implode(', ', $req->result['disconnected'] ?? []) ?: 'không' }}</strong></div>
                    <div>Reels bị vô hiệu hóa: <strong>{{ $req->result['reels_deactivated'] ?? 0 }}</strong></div>
                    @if (! empty($req->result['env_fallback']))
                        <div class="text-red-600">Token vẫn còn trong .env ({{ implode(', ', $req->result['env_fallback']) }}): cần xóa thủ công.</div>
                    @endif
                </div>
            @endif
        </div>

        @if ($req->status === 'verified')
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-5 text-sm space-y-3">
                <h3 class="font-bold text-gray-800 uppercase tracking-wide text-sm">Đối chiếu dữ liệu</h3>
                <div>
                    Tài khoản HoanTien trùng email:
                    @if ($matchedUser)
                        <strong class="text-emerald-700">có</strong> (#{{ $matchedUser->id }}) — {{ $commentsToScrub }} comment Reels sẽ bị xóa nội dung.
                    @else
                        <strong class="text-gray-600">không</strong> — không có comment nào để xóa.
                    @endif
                </div>
                @foreach ($connections as $platform => $c)
                    <div>
                        Kết nối {{ ucfirst($platform) }}:
                        <strong class="{{ $c['configured'] ? 'text-emerald-700' : 'text-gray-600' }}">{{ $c['configured'] ? 'đang lưu' : 'chưa có' }}</strong>,
                        tài khoản khai {{ $c['matches'] ? 'KHỚP' : 'KHÔNG khớp' }} ID đang kết nối
                        @if ($c['env_fallback'])
                            <span class="text-red-600">· token còn trong .env</span>
                        @endif
                    </div>
                @endforeach
            </div>

            <form method="POST" action="{{ route('admin.data-deletion.process', $req) }}" class="bg-white rounded-2xl shadow-sm border border-gray-100 p-5 space-y-3"
                  onsubmit="return confirm('Xác nhận xử lý yêu cầu này? Thao tác không hoàn tác được.')" data-testid="dd-process-form">
                @csrf
                <h3 class="font-bold text-gray-800 uppercase tracking-wide text-sm">Xử lý yêu cầu</h3>
                <p class="text-xs text-gray-500">Luôn xóa nội dung comment Reels gắn với tài khoản trùng email. Ví, đơn hàng và giao dịch không bị đụng tới.</p>
                <label class="flex items-start gap-2 text-sm text-gray-800">
                    <input type="checkbox" name="disconnect" value="1" class="mt-0.5 rounded text-red-600 focus:ring-red-500">
                    <span>
                        Ngắt kết nối {{ $req->platformLabel() }}: xóa token + ID tài khoản, vô hiệu hóa Reels và tắt tính năng comment.
                        <strong class="text-red-600">Đây là kết nối dùng chung của cả site. Chỉ tích khi đã xác nhận người gửi là chủ Trang/tài khoản.</strong>
                    </span>
                </label>
                <button type="submit" class="px-5 py-2 bg-red-600 hover:bg-red-700 text-white text-sm font-semibold rounded-xl transition-colors">Xử lý</button>
            </form>
        @endif

        @if (in_array($req->status, ['pending_verification', 'verified'], true))
            <form method="POST" action="{{ route('admin.data-deletion.reject', $req) }}" class="bg-white rounded-2xl shadow-sm border border-gray-100 p-5 space-y-3">
                @csrf
                <h3 class="font-bold text-gray-800 uppercase tracking-wide text-sm">Từ chối</h3>
                <input type="text" name="admin_note" maxlength="500" placeholder="Lý do (sẽ gửi cho người yêu cầu)"
                       class="w-full rounded-xl border-gray-300 focus:border-emerald-500 focus:ring-emerald-500 text-sm">
                <button type="submit" class="px-5 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 text-sm font-medium rounded-xl transition-colors">Từ chối yêu cầu</button>
            </form>
        @endif

        <a href="{{ route('admin.data-deletion.index') }}" class="inline-block text-sm text-emerald-700 underline">&larr; Danh sách yêu cầu</a>
    </div>
</x-app-layout>
