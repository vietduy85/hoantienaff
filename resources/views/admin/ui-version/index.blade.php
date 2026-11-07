<x-app-layout>
    <x-slot name="header">
        <h2 class="font-bold text-2xl text-gray-800 leading-tight tracking-tight">
            {{ __('Giao diện trang chủ') }}
        </h2>
    </x-slot>

    <div class="py-6 px-4 max-w-xl mx-auto">

        @if (session('success'))
            <div class="bg-emerald-50 border border-emerald-200 rounded-xl p-4 text-sm text-emerald-700 mb-4">
                {{ session('success') }}
            </div>
        @endif

        @if ($errors->any())
            <div class="bg-red-50 border border-red-200 rounded-xl p-4 text-sm text-red-700 mb-4">
                <ul class="list-disc ml-4 space-y-1">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <form method="POST" action="{{ route('admin.ui-version.update') }}" class="space-y-4" data-testid="ui-version-form">
            @csrf
            @method('PUT')

            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-6 space-y-3">
                <h3 class="text-sm font-bold text-gray-800 uppercase tracking-wide">Phiên bản giao diện</h3>

                @php
                    $modes = [
                        'classic' => ['Giao diện 1 cho tất cả', 'Giữ nguyên giao diện hiện tại cho mọi người dùng (mặc định).'],
                        'admin_preview' => ['Giao diện 2 cho Admin và Operator (xem thử)', 'Admin và Operator thấy giao diện mới, người dùng khác vẫn thấy giao diện 1.'],
                        'new' => ['Giao diện 2 cho tất cả', 'Áp dụng giao diện mới cho toàn bộ người dùng.'],
                    ];
                @endphp
                @foreach ($modes as $value => [$label, $hint])
                    <label class="flex items-start gap-3 rounded-xl border-2 border-gray-200 p-3 cursor-pointer has-[:checked]:border-emerald-400 has-[:checked]:bg-emerald-50">
                        <input type="radio" name="mode" value="{{ $value }}" @checked(old('mode', $mode) === $value)
                               class="mt-1 text-emerald-600 focus:ring-emerald-500">
                        <span>
                            <span class="block text-sm font-semibold text-gray-800">{{ $label }}</span>
                            <span class="block text-xs text-gray-500">{{ $hint }}</span>
                        </span>
                    </label>
                @endforeach

                <p class="text-xs text-gray-500">
                    Admin và Operator có thể xem nhanh từng bản mà không đổi cấu hình toàn site:
                    <a class="text-emerald-700 underline" href="{{ route('dashboard', ['ui' => 'new']) }}">xem giao diện 2</a> ·
                    <a class="text-emerald-700 underline" href="{{ route('dashboard', ['ui' => 'classic']) }}">xem giao diện 1</a> ·
                    <a class="text-emerald-700 underline" href="{{ route('dashboard', ['ui' => 'reset']) }}">theo cấu hình</a>.
                </p>
            </div>

            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-6 space-y-3">
                <h3 class="text-sm font-bold text-gray-800 uppercase tracking-wide">Hàng Facebook / Instagram (giao diện 2)</h3>
                <p class="text-xs text-gray-500">
                    Link của hàng này là Reels lấy từ kho Reels; chỉ khi người dùng bấm "Mua ngay" mới comment link hoàn tiền lên Reels rồi mở Reels đó.
                    Tắt khi không còn khuyến mãi. Hàng cũng chỉ hiện khi kho Reels có Reels dùng được và tính năng Reels đang bật.
                </p>
                <div class="rounded-xl bg-gray-50 border border-gray-200 p-3 text-xs space-y-1" data-testid="reel-status">
                    <div class="font-semibold text-gray-700">Tình trạng hiện tại (điều kiện để hàng hiện ra)</div>
                    <div class="{{ $reelsEnabled ? 'text-emerald-700' : 'text-red-600' }}">
                        {{ $reelsEnabled ? '✓' : '✗' }} Tính năng comment Reels {{ $reelsEnabled ? 'đang bật' : 'đang TẮT' }}
                        <a class="underline" href="{{ route('admin.social-reels.index') }}">(cấu hình tại Kho Reels)</a>
                    </div>
                    @foreach ($reelStatus as $info)
                        <div class="{{ $info['configured'] && $info['usable'] > 0 ? 'text-emerald-700' : 'text-red-600' }}">
                            {{ $info['configured'] && $info['usable'] > 0 ? '✓' : '✗' }} {{ $info['label'] }}:
                            {{ $info['configured'] ? 'đã kết nối' : 'CHƯA kết nối token' }},
                            {{ $info['usable'] }} Reels dùng được (đã xác minh, đang bật)
                        </div>
                    @endforeach
                </div>
                <label class="flex items-center gap-3 text-sm font-medium text-gray-800">
                    <input type="checkbox" name="show_facebook" value="1" @checked(old('show_facebook', $showFacebook)) class="rounded text-emerald-600 focus:ring-emerald-500">
                    Hiển thị hàng Facebook
                </label>
                <label class="flex items-center gap-3 text-sm font-medium text-gray-800">
                    <input type="checkbox" name="show_instagram" value="1" @checked(old('show_instagram', $showInstagram)) class="rounded text-emerald-600 focus:ring-emerald-500">
                    Hiển thị hàng Instagram
                </label>
            </div>

            <div class="flex items-center gap-3">
                <button type="submit" class="px-5 py-2 bg-emerald-500 hover:bg-emerald-600 text-white text-sm font-semibold rounded-xl transition-colors shadow-sm">
                    Lưu cấu hình
                </button>
                <a href="{{ route('dashboard') }}" class="px-5 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 text-sm font-medium rounded-xl transition-colors">Về trang chủ</a>
            </div>
        </form>
    </div>
</x-app-layout>
