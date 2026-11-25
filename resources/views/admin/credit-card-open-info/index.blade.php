{{--
    Quản trị thông tin mở thẻ — App\Http\Controllers\Admin\CreditCard\CardOpeningInfoAdminController.
    Trên: một thông tin Sale chung (SĐT, Zalo). Dưới: mọi mẫu thẻ hệ thống, mỗi thẻ một link
    "Mở thẻ online" + công tắc hiện/ẩn. Lưu cả danh sách bằng một nút. PC: lưới 2 cột; mobile: 1 cột.
--}}
<x-app-layout>
    <x-slot name="header">
        <h2 class="font-bold text-2xl text-gray-800 leading-tight tracking-tight">Quản trị thông tin mở thẻ</h2>
    </x-slot>

    @php
        $input = 'w-full h-11 rounded-xl border border-gray-300 px-3 text-sm text-gray-900 focus:border-emerald-500 focus:ring-emerald-500';
        $visibilityLabel = ['off' => 'đang ẩn với mọi người', 'admin' => 'chỉ tài khoản Admin thấy', 'all' => 'mọi người dùng đều thấy'][$visibility] ?? $visibility;
        $enabledCount = $rows->where('enabled', true)->count();
        $disabled = $canManage ? '' : 'disabled';
    @endphp

    <div class="py-6 px-4 max-w-[1400px] mx-auto space-y-4 pb-40" data-testid="open-info" x-data="{ q: '' }">
        <p class="text-sm text-gray-600 max-w-3xl">
            Ở trang <b>Lựa chọn thẻ</b>, thẻ được đề xuất có link <b>Mở thẻ online</b> (khi bật cho thẻ đó) và một nút
            <b>Liên hệ Sale</b> chung để khách gọi / nhắn Zalo rồi chọn thẻ muốn mở.
            Hiện tại: <b data-testid="open-info-visibility">{{ $visibilityLabel }}</b>.
        </p>

        @if (session('status'))
            <div class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800" role="status">{{ session('status') }}</div>
        @endif

        {{-- ===== Sale chung ===== --}}
        <form method="POST" action="{{ route('admin.credit-card.open-info.sale') }}"
              class="bg-white rounded-2xl shadow-sm border border-gray-100 p-4 flex flex-col gap-3" data-testid="open-info-sale">
            @csrf
            @method('PATCH')
            <p class="font-semibold text-gray-900">Thông tin Sale (dùng chung cho mọi thẻ)</p>
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <label class="text-sm text-gray-700">Tên hiển thị
                    <input type="text" name="name" maxlength="80" value="{{ old('name', $sale['name']) }}" placeholder="Sale tư vấn thẻ" class="{{ $input }} mt-1" {{ $disabled }}>
                    @error('name')<span class="block text-xs text-red-600 mt-1">{{ $message }}</span>@enderror
                </label>
                <label class="text-sm text-gray-700">Số điện thoại
                    <input type="tel" name="phone" maxlength="20" value="{{ old('phone', $sale['phone']) }}" placeholder="0912 345 678" class="{{ $input }} mt-1" {{ $disabled }}>
                    @error('phone')<span class="block text-xs text-red-600 mt-1">{{ $message }}</span>@enderror
                </label>
                <label class="text-sm text-gray-700">Zalo (số hoặc link zalo.me)
                    <input type="text" name="zalo" maxlength="200" value="{{ old('zalo', $sale['zalo']) }}" placeholder="0912345678 hoặc https://zalo.me/…" class="{{ $input }} mt-1" {{ $disabled }}>
                    @error('zalo')<span class="block text-xs text-red-600 mt-1">{{ $message }}</span>@enderror
                </label>
            </div>
            <p class="text-xs text-gray-500">Để trống cả SĐT và Zalo thì nút Liên hệ Sale không hiện.</p>
            @if ($canManage)
                <div><button type="submit" class="h-11 px-5 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-semibold rounded-xl">Lưu thông tin Sale</button></div>
            @endif
        </form>

        {{-- ===== Link mở thẻ online từng thẻ ===== --}}
        <form method="POST" action="{{ route('admin.credit-card.open-info.links') }}" class="flex flex-col gap-3" data-testid="open-info-links">
            @csrf
            @method('PATCH')
            <div class="flex flex-wrap items-center justify-between gap-2">
                <p class="font-semibold text-gray-900">Mở thẻ online · <span class="text-gray-500 font-normal">{{ $enabledCount }}/{{ $rows->count() }} thẻ đang bật</span></p>
                <input type="search" x-model="q" placeholder="Tìm theo tên thẻ, ngân hàng..." aria-label="Tìm thẻ"
                       class="flex-1 min-w-[12rem] sm:max-w-xs h-11 px-3 rounded-xl border border-gray-300 bg-white text-sm">
            </div>

            @if ($errors->has('links.*'))
                <div class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700" role="alert">Có link chưa hợp lệ — xem các thẻ đánh dấu đỏ bên dưới.</div>
            @endif

            @if ($rows->isEmpty())
                <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-8 text-center text-sm text-gray-500">Chưa có mẫu thẻ hệ thống nào.</div>
            @else
                <div class="grid grid-cols-1 lg:grid-cols-2 gap-3">
                    @foreach ($rows as $row)
                        @php
                            $id = $row['id'];
                            $on = (string) old("links.$id.enabled", $row['enabled'] ? '1' : '0') === '1';
                            $err = $errors->first("links.$id.url");
                            $searchText = mb_strtolower($row['name'].' '.$row['bank']);
                        @endphp
                        <section class="bg-white rounded-2xl shadow-sm border {{ $err ? 'border-red-300' : 'border-gray-100' }} p-4 flex flex-col gap-2"
                                 data-testid="open-info-row" data-template-id="{{ $id }}"
                                 x-show="q === '' || @js($searchText).includes(q.toLowerCase())">
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    @if ($row['bank'] !== '')
                                        <p class="text-xs text-gray-500">{{ $row['bank'] }}</p>
                                    @endif
                                    <p class="font-semibold text-gray-900">{{ $row['name'] }}</p>
                                    <p class="text-xs text-gray-500">
                                        Thông số "mở online": {{ $row['online_spec'] === null ? 'chưa rõ' : ($row['online_spec'] ? 'có' : 'không') }}
                                        @unless ($row['active']) · <span class="text-gray-700">mẫu đang ẩn</span>@endunless
                                    </p>
                                </div>
                                <label class="shrink-0 inline-flex items-center gap-2 h-11 px-3 rounded-xl border border-gray-300 bg-white text-sm text-gray-700 cursor-pointer whitespace-nowrap">
                                    <input type="hidden" name="links[{{ $id }}][enabled]" value="0">
                                    <input type="checkbox" name="links[{{ $id }}][enabled]" value="1" @checked($on) class="rounded border-gray-300 text-emerald-600" {{ $disabled }}>
                                    Hiện nút
                                </label>
                            </div>
                            <input type="url" name="links[{{ $id }}][url]" maxlength="500" value="{{ old("links.$id.url", $row['url']) }}"
                                   placeholder="https://… (link đăng ký mở thẻ online)" aria-label="Link mở thẻ online {{ $row['name'] }}"
                                   class="{{ $input }}" {{ $disabled }}>
                            @if ($err)
                                <p class="text-xs text-red-600">{{ $err }}</p>
                            @endif
                        </section>
                    @endforeach
                </div>
            @endif

            @if ($canManage && $rows->isNotEmpty())
                <style>
                    .oi-save{position:sticky;bottom:16px;z-index:5;display:flex;align-items:center;justify-content:space-between;gap:12px;padding:10px 12px 10px 16px;background:#fff;border:1px solid #E4E7EC;border-radius:16px;box-shadow:0 8px 24px rgba(16,24,40,.12)}
                    @media (max-width: 899px) { .oi-save{bottom:calc(84px + env(safe-area-inset-bottom))} }
                </style>
                <div class="oi-save">
                    <span class="text-sm text-gray-600">Sửa xong nhớ bấm lưu cả danh sách.</span>
                    <button type="submit" class="h-11 px-5 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-semibold rounded-xl whitespace-nowrap">Lưu link mở thẻ</button>
                </div>
            @endif
        </form>
    </div>
</x-app-layout>
