<x-layouts.public :pageTitle="$pageTitle" :pageDescription="$pageDescription" :canonical="$canonical">
    <section class="py-10 sm:py-14">
        <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 text-gray-600 leading-relaxed text-[15px] space-y-8">

            <div>
                <h1 class="text-3xl font-bold text-gray-900 mb-3">Yêu cầu xóa dữ liệu Facebook &amp; Instagram</h1>
                <p>
                    Trang này hướng dẫn cách yêu cầu HoanTienPro.VN xóa dữ liệu và ngắt kết nối liên quan đến Facebook và Instagram.
                    Bạn không cần đăng nhập để gửi yêu cầu.
                </p>
            </div>

            {{-- Kết quả thao tác --}}
            @if (session('submitted_reference'))
                <div class="rounded-2xl border border-emerald-200 bg-emerald-50 p-4 text-emerald-800" data-testid="dd-submitted">
                    <p class="font-semibold">Đã ghi nhận yêu cầu. Mã yêu cầu của bạn: <span class="font-mono">{{ session('submitted_reference') }}</span></p>
                    @if (session('submitted_mailed'))
                        <p class="mt-1 text-sm">Chúng tôi vừa gửi một email xác minh. Hãy mở email và bấm vào liên kết xác minh (có hiệu lực {{ \App\Services\Social\DataDeletionService::VERIFY_TTL_HOURS }} giờ). Chưa xác minh thì sẽ không có dữ liệu nào bị xóa.</p>
                    @else
                        <p class="mt-1 text-sm">Chưa gửi được email xác minh. Vui lòng gửi email trực tiếp cho chúng tôi (xem mục "Gửi yêu cầu qua email") và nêu mã yêu cầu trên.</p>
                    @endif
                </div>
            @endif

            @if ($r = session('verify_result'))
                @php
                    $verifyMsg = [
                        'verified' => ['border-emerald-200 bg-emerald-50 text-emerald-800', 'Đã xác minh email. Yêu cầu của bạn đã được chuyển cho quản trị viên xử lý.'],
                        'already' => ['border-gray-200 bg-gray-50 text-gray-700', 'Yêu cầu này đã được xác minh hoặc xử lý trước đó.'],
                        'expired' => ['border-amber-200 bg-amber-50 text-amber-800', 'Liên kết xác minh đã hết hạn. Vui lòng gửi lại yêu cầu mới.'],
                        'invalid' => ['border-red-200 bg-red-50 text-red-800', 'Liên kết xác minh không hợp lệ.'],
                    ][$r] ?? ['border-red-200 bg-red-50 text-red-800', 'Liên kết xác minh không hợp lệ.'];
                @endphp
                <div class="rounded-2xl border p-4 font-medium {{ $verifyMsg[0] }}" data-testid="dd-verify-result">
                    {{ $verifyMsg[1] }}
                </div>
            @endif

            {{-- Dữ liệu được lưu --}}
            <div>
                <h2 class="text-xl font-bold text-gray-900 mb-3">1. Dữ liệu Facebook / Instagram mà chúng tôi lưu</h2>
                <ul class="list-disc pl-5 space-y-1.5">
                    <li>HoanTienPro.VN <strong>không</strong> dùng "Đăng nhập bằng Facebook/Instagram" và <strong>không</strong> lưu access token của từng người dùng. Người dùng đăng nhập bằng Google.</li>
                    <li>Chúng tôi chỉ lưu <strong>một kết nối duy nhất</strong> tới Trang Facebook / tài khoản Instagram chuyên nghiệp của chính HoanTien: ID Trang/tài khoản, access token (được mã hóa) và thông tin kết nối.</li>
                    <li>Khi bạn dùng nút "Mua ngay" ở hàng Facebook/Instagram, hệ thống đăng một bình luận chứa link hoàn tiền của bạn lên Reels của Trang. Chúng tôi lưu nội dung bình luận, mã bình luận, nền tảng và tài khoản HoanTien đã tạo bình luận đó.</li>
                </ul>
            </div>

            {{-- Quy trình --}}
            <div>
                <h2 class="text-xl font-bold text-gray-900 mb-3">2. Quy trình xác minh và xử lý</h2>
                <ol class="space-y-3">
                    @foreach ([
                        ['Gửi yêu cầu', 'Điền biểu mẫu bên dưới hoặc gửi email cho chúng tôi. Hệ thống ghi nhận và cấp mã yêu cầu.'],
                        ['Xác minh email', 'Chúng tôi gửi một liên kết xác minh tới email bạn khai báo. Bấm vào liên kết để chứng minh bạn là chủ hộp thư. Không xác minh thì yêu cầu không được xử lý và không có dữ liệu nào bị xóa.'],
                        ['Quản trị viên kiểm tra', 'Quản trị viên đối chiếu email và tài khoản bạn khai báo với dữ liệu đang lưu. Không có bước xóa tự động.'],
                        ['Thực hiện và thông báo', 'Sau khi xử lý, chúng tôi gửi email kết quả. Thời gian xử lý tối đa 30 ngày kể từ khi xác minh email.'],
                    ] as $i => [$title, $text])
                        <li class="flex gap-3">
                            <span class="flex-none w-7 h-7 rounded-full bg-emerald-500 text-white text-sm font-bold flex items-center justify-center">{{ $i + 1 }}</span>
                            <span><strong class="text-gray-900">{{ $title }}.</strong> {{ $text }}</span>
                        </li>
                    @endforeach
                </ol>
            </div>

            {{-- Cái gì được xóa --}}
            <div>
                <h2 class="text-xl font-bold text-gray-900 mb-3">3. Dữ liệu được xóa và dữ liệu được giữ lại</h2>
                <p class="font-semibold text-gray-900">Khi yêu cầu được xử lý:</p>
                <ul class="list-disc pl-5 mt-1 space-y-1">
                    <li>Nội dung các bình luận Reels (link hoàn tiền, mã bình luận) gắn với tài khoản của bạn sẽ bị xóa khỏi hệ thống của chúng tôi.</li>
                    <li>Nếu yêu cầu liên quan đến kết nối của Trang/tài khoản HoanTien và được xác minh là của chủ sở hữu: access token đã lưu bị xóa, ID tài khoản kết nối bị xóa, các Reels trong kho bị vô hiệu hóa và tính năng bình luận Reels được tắt.</li>
                </ul>
                <p class="font-semibold text-gray-900 mt-3">Được giữ lại theo chính sách lưu trữ:</p>
                <ul class="list-disc pl-5 mt-1 space-y-1">
                    <li>Dữ liệu ví, đơn hàng, hoàn tiền và giao dịch rút tiền, vì cần cho đối soát và nghĩa vụ kế toán. Các dữ liệu này không thuộc Facebook/Instagram.</li>
                    <li>Hồ sơ của chính yêu cầu xóa (mã yêu cầu, email, trạng thái, thời điểm xử lý) để chứng minh chúng tôi đã xử lý. Hồ sơ này không chứa access token.</li>
                </ul>
                <p class="mt-3 text-sm">
                    Lưu ý: bình luận đã được đăng công khai trên Facebook/Instagram thuộc nền tảng của Meta. Bạn có thể tự xóa bình luận đó trên Meta,
                    hoặc nhờ chúng tôi hỗ trợ qua email. Để thu hồi quyền của ứng dụng, vào <em>Cài đặt &amp; quyền riêng tư &rarr; Tích hợp doanh nghiệp</em> trên Facebook và gỡ ứng dụng.
                </p>
            </div>

            {{-- Email --}}
            <div>
                <h2 class="text-xl font-bold text-gray-900 mb-3">4. Gửi yêu cầu qua email</h2>
                <p>Gửi email tới
                    <a class="text-emerald-600 font-semibold underline" href="mailto:tintuctonghop101@gmail.com?subject=Yeu%20cau%20xoa%20du%20lieu%20Facebook%2FInstagram">tintuctonghop101@gmail.com</a>
                    với tiêu đề <em>"Yêu cầu xóa dữ liệu Facebook/Instagram"</em> và nêu rõ:
                </p>
                <ul class="list-disc pl-5 mt-2 space-y-1">
                    <li>Email liên hệ (gửi từ chính email này để chúng tôi xác minh).</li>
                    <li>Nền tảng: Facebook, Instagram hoặc cả hai.</li>
                    <li>Tên hoặc ID tài khoản Facebook/Instagram cần ngắt kết nối.</li>
                </ul>
                <p class="mt-2">Chúng tôi sẽ phản hồi và xác minh bằng cách yêu cầu bạn bấm liên kết xác nhận như quy trình ở trên.</p>
            </div>

            {{-- Form --}}
            <div class="rounded-2xl border border-gray-200 bg-white shadow-sm p-5 sm:p-6" id="form">
                <h2 class="text-xl font-bold text-gray-900 mb-1">5. Biểu mẫu yêu cầu xóa dữ liệu</h2>
                <p class="text-sm text-gray-500 mb-4">Các ô có dấu * là bắt buộc.</p>

                @if ($errors->any() && ! $errors->has('reference') && ! $errors->has('status_email'))
                    <div class="mb-4 rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-700" data-testid="dd-errors">
                        <ul class="list-disc list-inside space-y-0.5">
                            @foreach ($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <form method="POST" action="{{ route('data-deletion.store') }}" class="space-y-4" data-testid="dd-form">
                    @csrf
                    <div>
                        <label for="dd-email" class="block text-sm font-semibold text-gray-800 mb-1">Email liên hệ *</label>
                        <input id="dd-email" type="email" name="email" value="{{ old('email') }}" required autocomplete="email"
                               class="w-full rounded-xl border-gray-300 focus:border-emerald-500 focus:ring-emerald-500 text-sm" placeholder="ban@example.com">
                    </div>
                    <div>
                        <label for="dd-platform" class="block text-sm font-semibold text-gray-800 mb-1">Nền tảng *</label>
                        <select id="dd-platform" name="platform" required
                                class="w-full rounded-xl border-gray-300 focus:border-emerald-500 focus:ring-emerald-500 text-sm">
                            <option value="">-- Chọn nền tảng --</option>
                            @foreach (\App\Models\DataDeletionRequest::PLATFORMS as $value => $label)
                                <option value="{{ $value }}" @selected(old('platform') === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="dd-account" class="block text-sm font-semibold text-gray-800 mb-1">Tài khoản cần ngắt kết nối *</label>
                        <input id="dd-account" type="text" name="account" value="{{ old('account') }}" required maxlength="191"
                               class="w-full rounded-xl border-gray-300 focus:border-emerald-500 focus:ring-emerald-500 text-sm"
                               placeholder="Tên, ID hoặc đường dẫn Trang/tài khoản Facebook, Instagram">
                    </div>
                    {{-- Honeypot chống bot: người thật không thấy ô này --}}
                    <div class="hidden" aria-hidden="true">
                        <label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label>
                    </div>
                    <label class="flex items-start gap-2 text-sm text-gray-700">
                        <input type="checkbox" name="confirm" value="1" @checked(old('confirm')) class="mt-0.5 rounded text-emerald-600 focus:ring-emerald-500">
                        <span>Tôi xác nhận mình là chủ sở hữu email và tài khoản nêu trên, và hiểu rằng yêu cầu chỉ được xử lý sau khi xác minh email.</span>
                    </label>
                    <button type="submit" class="w-full sm:w-auto px-6 py-2.5 bg-emerald-500 hover:bg-emerald-600 text-white text-sm font-semibold rounded-xl transition-colors shadow-sm">
                        Gửi yêu cầu
                    </button>
                </form>
            </div>

            {{-- Tra cứu trạng thái --}}
            <div class="rounded-2xl border border-gray-200 bg-gray-50 p-5 sm:p-6">
                <h2 class="text-xl font-bold text-gray-900 mb-1">6. Tra cứu trạng thái yêu cầu</h2>
                <p class="text-sm text-gray-500 mb-4">Nhập mã yêu cầu và email đã dùng khi gửi.</p>

                @if ($errors->has('reference') || $errors->has('status_email'))
                    <div class="mb-3 rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-700">
                        {{ $errors->first('reference') ?: $errors->first('status_email') }}
                    </div>
                @endif

                @if ($s = session('status_result'))
                    <div class="mb-3 rounded-xl border p-3 text-sm {{ $s['found'] ? 'border-emerald-200 bg-emerald-50 text-emerald-800' : 'border-amber-200 bg-amber-50 text-amber-800' }}" data-testid="dd-status-result">
                        @if ($s['found'])
                            Trạng thái: <strong>{{ $s['label'] }}</strong> (cập nhật {{ $s['updated'] }}).
                        @else
                            Không tìm thấy yêu cầu khớp với mã và email đã nhập.
                        @endif
                    </div>
                @endif

                <form method="POST" action="{{ route('data-deletion.status') }}" class="grid gap-3 sm:grid-cols-[1fr_1fr_auto]" data-testid="dd-status-form">
                    @csrf
                    <input type="text" name="reference" value="{{ old('reference') }}" required maxlength="20" placeholder="Mã yêu cầu (DDR-...)"
                           class="w-full rounded-xl border-gray-300 focus:border-emerald-500 focus:ring-emerald-500 text-sm font-mono" aria-label="Mã yêu cầu">
                    <input type="email" name="status_email" value="{{ old('status_email') }}" required placeholder="Email đã gửi yêu cầu"
                           class="w-full rounded-xl border-gray-300 focus:border-emerald-500 focus:ring-emerald-500 text-sm" aria-label="Email">
                    <button type="submit" class="px-5 py-2.5 bg-gray-800 hover:bg-gray-900 text-white text-sm font-semibold rounded-xl transition-colors">Tra cứu</button>
                </form>
            </div>

            <p class="text-sm text-gray-400">
                Xem thêm <a class="underline hover:text-emerald-600" href="{{ route('page.privacy') }}">Chính sách bảo mật</a>.
            </p>
        </div>
    </section>
</x-layouts.public>
