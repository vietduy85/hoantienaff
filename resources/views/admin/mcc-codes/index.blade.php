<x-app-layout>
    <x-slot name="header">
        <div class="min-w-0">
            <h2 class="font-bold text-2xl text-gray-800 leading-tight tracking-tight">🏷️ Mã MCC &amp; danh mục</h2>
            <p class="text-sm text-gray-500 mt-0.5">
                Danh mục mặc định của từng mã MCC — dùng khi người dùng chọn MCC ở "Lựa chọn thẻ → Gợi ý thẻ".
                Thẻ nào loại trừ / chỉ hưởng mức cơ bản vẫn theo hồ sơ MCC của từng chính sách
                (<a href="{{ route('admin.credit-card.mcc.index') }}" class="text-emerald-700 underline">Quản lý MCC</a>).
            </p>
        </div>
    </x-slot>

    @php($canManage = auth()->user()?->can('credit-cards.manage'))

    <div class="py-6 px-4 max-w-6xl mx-auto space-y-4">
        @if (session('status'))
            <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-700">{{ session('status') }}</div>
        @endif
        @if ($errors->any())
            <div class="rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-700">
                @foreach ($errors->all() as $message)
                    <p>{{ $message }}</p>
                @endforeach
            </div>
        @endif

        <div class="grid gap-3 sm:grid-cols-2">
            <div class="rounded-2xl border border-gray-100 bg-white p-4 shadow-sm">
                <p class="text-xs text-gray-500">Tổng số mã MCC</p>
                <p class="text-2xl font-bold text-gray-800">{{ number_format($stats['total'], 0, ',', '.') }}</p>
            </div>
            <a href="{{ route('admin.credit-card.mcc-codes.index', ['category' => 'none']) }}"
               class="rounded-2xl border border-amber-100 bg-amber-50 p-4 shadow-sm hover:bg-amber-100">
                <p class="text-xs text-amber-700">Chưa gán danh mục (người dùng phải tự chọn)</p>
                <p class="text-2xl font-bold text-amber-800">{{ number_format($stats['unmapped'], 0, ',', '.') }}</p>
            </a>
        </div>

        <form method="GET" action="{{ route('admin.credit-card.mcc-codes.index') }}"
              class="grid gap-3 rounded-2xl border border-gray-100 bg-white p-4 shadow-sm sm:grid-cols-4">
            <div class="sm:col-span-2">
                <label class="block text-xs font-medium text-gray-500" for="mcc-q">Mã / mô tả / từ khoá</label>
                <input id="mcc-q" type="text" name="q" value="{{ $filters['q'] }}" placeholder="vd 5411, siêu thị, grab…"
                       class="mt-1 w-full rounded-xl border-gray-200 focus:border-emerald-400 focus:ring-emerald-400 text-sm">
            </div>
            <div>
                <label class="block text-xs font-medium text-gray-500" for="mcc-category">Danh mục mặc định</label>
                <select id="mcc-category" name="category" class="mt-1 w-full rounded-xl border-gray-200 focus:border-emerald-400 focus:ring-emerald-400 text-sm">
                    <option value="">Tất cả</option>
                    <option value="none" @selected($filters['category'] === 'none')>— Chưa gán —</option>
                    @foreach ($categories as $category)
                        <option value="{{ $category->id }}" @selected($filters['category'] === (string) $category->id)>{{ $category->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="flex items-end gap-2">
                <button type="submit" class="px-4 py-2 bg-emerald-500 hover:bg-emerald-600 text-white text-sm font-medium rounded-xl">Lọc</button>
                <a href="{{ route('admin.credit-card.mcc-codes.index') }}" class="px-4 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 text-sm font-medium rounded-xl">Xoá lọc</a>
            </div>
        </form>

        @if ($canManage)
            <details class="rounded-2xl border border-gray-100 bg-white p-4 shadow-sm">
                <summary class="cursor-pointer text-sm font-semibold text-emerald-700">+ Thêm mã MCC</summary>
                <form method="POST" action="{{ route('admin.credit-card.mcc-codes.store') }}" class="mt-3 grid gap-3 sm:grid-cols-4">
                    @csrf
                    <div>
                        <label class="block text-xs font-medium text-gray-500" for="new-mcc">Mã MCC</label>
                        <input id="new-mcc" name="mcc" inputmode="numeric" maxlength="4" value="{{ old('mcc') }}" required
                               class="mt-1 w-full rounded-xl border-gray-200 text-sm">
                    </div>
                    <div class="sm:col-span-3">
                        <label class="block text-xs font-medium text-gray-500" for="new-desc">Mô tả tiếng Việt</label>
                        <input id="new-desc" name="description_vi" value="{{ old('description_vi') }}" required
                               class="mt-1 w-full rounded-xl border-gray-200 text-sm">
                    </div>
                    <div class="sm:col-span-2">
                        <label class="block text-xs font-medium text-gray-500" for="new-keywords">Từ khoá (tên cửa hàng…)</label>
                        <input id="new-keywords" name="keywords" value="{{ old('keywords') }}"
                               class="mt-1 w-full rounded-xl border-gray-200 text-sm">
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-500" for="new-category">Danh mục mặc định</label>
                        <select id="new-category" name="default_category_id" class="mt-1 w-full rounded-xl border-gray-200 text-sm">
                            <option value="">— Chưa gán —</option>
                            @foreach ($categories as $category)
                                <option value="{{ $category->id }}">{{ $category->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="flex items-end">
                        <button type="submit" class="w-full px-4 py-2 bg-emerald-500 hover:bg-emerald-600 text-white text-sm font-medium rounded-xl">Thêm</button>
                    </div>
                </form>
            </details>
        @endif

        <div class="overflow-x-auto rounded-2xl border border-gray-100 bg-white shadow-sm">
            <table class="min-w-full text-sm" data-testid="mcc-codes-table">
                <thead class="bg-gray-50 text-gray-500">
                    <tr>
                        <th class="px-3 py-3 text-left font-medium">MCC</th>
                        <th class="px-3 py-3 text-left font-medium">Mô tả</th>
                        <th class="px-3 py-3 text-left font-medium">Từ khoá</th>
                        <th class="px-3 py-3 text-left font-medium">Danh mục mặc định</th>
                        @if ($canManage)
                            <th class="px-3 py-3"></th>
                        @endif
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-50">
                    @forelse ($codes as $code)
                        <tr class="align-top">
                            <td class="px-3 py-2 font-mono font-semibold text-gray-800">{{ $code->mcc }}</td>
                            @if ($canManage)
                                <td class="px-3 py-2 min-w-[16rem]">
                                    <form id="mcc-{{ $code->id }}" method="POST" action="{{ route('admin.credit-card.mcc-codes.update', $code) }}">
                                        @csrf
                                        @method('PATCH')
                                    </form>
                                    <input form="mcc-{{ $code->id }}" name="description_vi" value="{{ $code->description_vi }}" required
                                           class="w-full rounded-lg border-gray-200 text-sm">
                                    @if ($code->description_en)
                                        <p class="mt-1 text-[11px] text-gray-400">{{ $code->description_en }}</p>
                                    @endif
                                </td>
                                <td class="px-3 py-2 min-w-[12rem]">
                                    <input form="mcc-{{ $code->id }}" name="keywords" value="{{ $code->keywords }}"
                                           class="w-full rounded-lg border-gray-200 text-sm">
                                </td>
                                <td class="px-3 py-2 min-w-[12rem]">
                                    <select form="mcc-{{ $code->id }}" name="default_category_id"
                                            class="w-full rounded-lg text-sm {{ $code->default_category_id ? 'border-gray-200' : 'border-amber-300 bg-amber-50' }}">
                                        <option value="">— Chưa gán —</option>
                                        @foreach ($categories as $category)
                                            <option value="{{ $category->id }}" @selected((int) $code->default_category_id === (int) $category->id)>{{ $category->name }}</option>
                                        @endforeach
                                    </select>
                                </td>
                                <td class="px-3 py-2 text-right">
                                    <button type="submit" form="mcc-{{ $code->id }}"
                                            class="px-3 py-1.5 bg-emerald-500 hover:bg-emerald-600 text-white text-xs font-medium rounded-lg">Lưu</button>
                                </td>
                            @else
                                <td class="px-3 py-2">{{ $code->description_vi ?: $code->description_en }}</td>
                                <td class="px-3 py-2 text-gray-500">{{ $code->keywords }}</td>
                                <td class="px-3 py-2">{{ $code->defaultCategory?->name ?? '— Chưa gán —' }}</td>
                            @endif
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="px-4 py-6 text-center text-gray-400">Không có mã MCC nào khớp.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{ $codes->links() }}
    </div>
</x-app-layout>
