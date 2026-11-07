{{--
    /thetindung/danh-muc/tu-khoa — Từ khóa → danh mục.

    Khi nhập giao dịch bằng ẢNH, hệ thống đối chiếu tên cửa hàng AI đọc được với các từ khóa
    dưới đây (vd. "highlands" → Ăn uống); khớp thì dùng danh mục theo từ khóa. Hệ thống có sẵn bộ mặc định; người dùng thêm từ khóa
    riêng, đổi danh mục, tắt từ khóa, hoặc đặt lại tất cả theo hệ thống.

    Dữ liệu ban đầu do server dựng (`state`); mỗi thao tác gọi API rồi nhận lại toàn bộ
    trạng thái mới — giao diện không tự suy ra gì.
--}}
<x-credit-card.layout
    title="Từ khóa → danh mục"
    subtitle="Chữ nào trên ảnh giao dịch thì thuộc danh mục nào"
    active="categories">

    <div x-data="categoryKeywords(@js($state), @js($categoryOptions), @js([
            'store' => route('credit-cards.api.category-keywords.store'),
            'destroy' => route('credit-cards.api.category-keywords.destroy'),
            'restore' => route('credit-cards.api.category-keywords.restore'),
            'reset' => route('credit-cards.api.category-keywords.reset'),
         ]))"
         class="space-y-4 sm:space-y-5" data-testid="category-keywords-page">

        <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-4 sm:p-5 space-y-3">
            <p class="text-sm text-gray-600">
                Khi bạn nhập giao dịch bằng <strong>ảnh</strong> (sao kê, thông báo ngân hàng, hóa đơn), hệ thống đối chiếu tên cửa hàng đọc được trên ảnh với các từ khóa này:
                thấy từ khóa nào thì chọn danh mục đó. Từ khóa dài, cụ thể hơn được ưu tiên
                (ví dụ “shopeefood” thắng “shopee”). Nhập bằng giọng nói không dùng cấu hình này. Bạn luôn xem và sửa lại trước khi lưu giao dịch.
            </p>

            <form @submit.prevent="add()" class="grid grid-cols-1 sm:grid-cols-[1fr_1fr_auto] gap-2">
                <input type="text" x-model="newKeyword" maxlength="60" placeholder="Từ khóa, ví dụ: highlands"
                       data-testid="keyword-input" aria-label="Từ khóa"
                       class="h-11 rounded-xl border-gray-300 text-sm px-4 shadow-sm focus:border-emerald-500 focus:ring-emerald-500">
                <select x-model="newCategory" data-testid="keyword-category" aria-label="Danh mục"
                        class="h-11 rounded-xl border-gray-300 text-sm px-3 shadow-sm focus:border-emerald-500 focus:ring-emerald-500">
                    <option value="">— Chọn danh mục —</option>
                    <template x-for="c in categories" :key="c.id">
                        <option :value="c.id" x-text="c.name"></option>
                    </template>
                </select>
                <button type="submit" :disabled="busy" data-testid="keyword-add"
                        class="h-11 px-5 rounded-xl bg-emerald-500 active:bg-emerald-600 disabled:bg-emerald-300 text-white text-sm font-bold">Thêm</button>
            </form>

            <p x-show="error" x-cloak class="text-sm text-rose-700" role="alert" x-text="error"></p>
            <p x-show="notice" x-cloak class="text-sm text-emerald-700" role="status" x-text="notice"></p>
        </div>

        <section class="bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden">
            <header class="flex flex-wrap items-center justify-between gap-3 px-4 sm:px-5 py-3.5 border-b border-gray-100">
                <h3 class="font-semibold text-gray-800 text-sm">Từ khóa đang áp dụng <span class="text-gray-400" x-text="'(' + filtered.length + ')'"></span></h3>
                <div class="flex items-center gap-2">
                    <input type="search" x-model="search" placeholder="Tìm từ khóa hoặc danh mục…" aria-label="Tìm"
                           class="h-10 rounded-xl border-gray-300 text-sm px-3 w-48 sm:w-64">
                    <button type="button" x-show="hasChanges" x-cloak :disabled="busy" @click="resetAll()" data-testid="keyword-reset"
                            class="h-10 px-3 rounded-xl border border-amber-300 bg-amber-50 text-amber-800 text-xs font-bold">Đặt lại theo hệ thống</button>
                </div>
            </header>

            <ul class="divide-y divide-gray-50">
                <template x-for="row in filtered" :key="row.keyword">
                    <li class="flex flex-wrap items-center gap-2 px-4 sm:px-5 py-2.5" data-testid="keyword-row">
                        <span class="font-semibold text-sm text-gray-800 min-w-[8rem]" x-text="row.keyword"></span>
                        <span class="text-[11px] font-bold rounded-full px-2 py-0.5"
                              :class="{ 'bg-gray-100 text-gray-500': row.source === 'system', 'bg-amber-100 text-amber-700': row.source === 'changed', 'bg-emerald-100 text-emerald-700': row.source === 'custom' }"
                              x-text="row.source === 'system' ? 'Hệ thống' : (row.source === 'changed' ? 'Đã sửa' : 'Của tôi')"></span>
                        <select class="h-10 rounded-lg border-gray-300 text-sm px-2 ml-auto max-w-[14rem]"
                                :disabled="busy" :aria-label="'Danh mục của ' + row.keyword"
                                @change="change(row.keyword, $event.target.value)">
                            <template x-for="c in categories" :key="c.id">
                                <option :value="c.id" :selected="c.id === row.category_id" x-text="c.name"></option>
                            </template>
                        </select>
                        <button type="button" x-show="row.source === 'changed'" x-cloak :disabled="busy" @click="restore(row.keyword)"
                                class="text-xs font-semibold text-gray-600 px-2 py-2">Về mặc định</button>
                        <button type="button" :disabled="busy" @click="remove(row.keyword)"
                                class="text-xs font-semibold text-rose-600 px-2 py-2"
                                x-text="row.source === 'custom' ? 'Xóa' : 'Tắt'"></button>
                    </li>
                </template>
                <li x-show="filtered.length === 0" x-cloak class="px-5 py-6 text-sm text-gray-400 text-center">Không có từ khóa nào khớp.</li>
            </ul>
        </section>

        <section x-show="disabled.length" x-cloak class="bg-white rounded-2xl shadow-sm border border-gray-100 p-4 sm:p-5 space-y-2" data-testid="keyword-disabled">
            <h3 class="font-semibold text-gray-800 text-sm">Từ khóa hệ thống đã tắt</h3>
            <ul class="flex flex-wrap gap-2">
                <template x-for="d in disabled" :key="d.keyword">
                    <li class="inline-flex items-center gap-2 rounded-full border border-gray-200 px-3 py-1 text-xs text-gray-600">
                        <span class="line-through" x-text="d.keyword"></span>
                        <button type="button" :disabled="busy" @click="restore(d.keyword)" class="font-bold text-emerald-700">Bật lại</button>
                    </li>
                </template>
            </ul>
        </section>
    </div>

    <script>
        function categoryKeywords(state, categories, urls) {
            return {
                keywords: state.keywords ?? [],
                disabled: state.disabled ?? [],
                hasChanges: !! state.has_changes,
                categories,
                urls,
                search: '',
                newKeyword: '',
                newCategory: '',
                busy: false,
                error: '',
                notice: '',

                get filtered() {
                    const q = this.search.trim().toLowerCase();

                    return q === ''
                        ? this.keywords
                        : this.keywords.filter((r) => r.keyword.toLowerCase().includes(q) || r.category_name.toLowerCase().includes(q));
                },

                apply(payload) {
                    const data = payload?.data ?? {};

                    this.keywords = data.keywords ?? [];
                    this.disabled = data.disabled ?? [];
                    this.hasChanges = !! data.has_changes;
                },

                async call(url, method, body, okNotice) {
                    if (this.busy) return false;

                    this.busy = true;
                    this.error = '';
                    this.notice = '';

                    try {
                        const response = await fetch(url, {
                            method,
                            headers: {
                                'Content-Type': 'application/json',
                                'Accept': 'application/json',
                                'X-Requested-With': 'XMLHttpRequest',
                                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                            },
                            body: body ? JSON.stringify(body) : undefined,
                        });
                        const payload = await response.json().catch(() => ({}));

                        if (! response.ok) {
                            this.error = payload.message || Object.values(payload.errors ?? {}).flat()[0] || 'Không lưu được. Vui lòng thử lại.';

                            return false;
                        }

                        this.apply(payload);
                        this.notice = okNotice;

                        return true;
                    } catch (e) {
                        this.error = 'Không kết nối được máy chủ. Vui lòng thử lại.';

                        return false;
                    } finally {
                        this.busy = false;
                    }
                },

                async add() {
                    if (! this.newKeyword.trim() || ! this.newCategory) {
                        this.error = 'Nhập từ khóa và chọn danh mục.';

                        return;
                    }

                    if (await this.call(this.urls.store, 'POST', { keyword: this.newKeyword, category_id: Number(this.newCategory) }, 'Đã lưu từ khóa.')) {
                        this.newKeyword = '';
                    }
                },

                change(keyword, categoryId) {
                    return this.call(this.urls.store, 'POST', { keyword, category_id: Number(categoryId) }, 'Đã đổi danh mục.');
                },

                remove(keyword) {
                    return this.call(this.urls.destroy, 'DELETE', { keyword }, 'Đã bỏ từ khóa.');
                },

                restore(keyword) {
                    return this.call(this.urls.restore, 'POST', { keyword }, 'Đã khôi phục theo hệ thống.');
                },

                resetAll() {
                    if (! window.confirm('Đặt lại TẤT CẢ từ khóa về bộ của hệ thống? Từ khóa riêng và các thay đổi của bạn sẽ bị xóa.')) return;

                    return this.call(this.urls.reset, 'POST', null, 'Đã đặt lại toàn bộ theo hệ thống.');
                },
            };
        }
    </script>
</x-credit-card.layout>
