@props([
    // Biểu thức Alpine trả về URL JSON của khối (null ⇒ ẩn). Đổi URL ⇒ tự tải lại.
    'url',
    // false ⇒ chỉ xem kể cả với Admin (vd. trang Clone hiện ánh xạ của chính sách GỐC).
    'editable' => true,
    // Ghi chú thêm dưới tiêu đề khi bung ra (vd. "sẽ được sao chép sang chính sách mới").
    'note' => null,
])
{{--
    Khối "Ánh xạ MCC → danh mục" trong trang chính sách hoàn tiền.

    Quyết định danh mục của giao dịch khi user nhập MCC (MccCategoryResolver). Mặc định THU GỌN;
    bung ra thấy danh sách danh mục (sắp theo tên), bung tiếp từng danh mục thấy các MCC.
    User chỉ xem. Người có quyền `credit-cards.manage` (Admin) thấy thêm: nút "Sửa" ở từng danh
    mục (sửa mã/ghi chú/danh mục chính, xoá, thêm dòng rồi Lưu một lần), thêm MCC vào danh mục
    chưa có trong bảng, sinh lại từ hồ sơ MCC, các dòng hồ sơ chưa ghép được. Server vẫn chặn
    quyền ở route admin.
--}}
@php
    $canManage = $editable && (auth()->user()?->can('credit-cards.manage') ?? false);
    $endpoints = $canManage ? [
        'store' => route('admin.credit-card.mcc-category-maps.store'),
        'rebuild' => route('admin.credit-card.mcc-category-maps.rebuild', ['template' => '__ID__']),
        'sync' => route('admin.credit-card.mcc-category-maps.sync-category', ['template' => '__TPL__', 'category' => '__CAT__']),
    ] : null;
@endphp

<div x-data="ccMccMap(@js($endpoints))" x-effect="load({{ $url }})" x-show="data" x-cloak
     data-testid="mcc-category-map"
     class="bg-white rounded-2xl shadow-sm border border-gray-100">
    <details class="group">
        <summary class="list-none cursor-pointer select-none px-4 sm:px-5 py-3.5 flex items-center justify-between gap-3 min-h-[44px]">
            <span class="min-w-0">
                <span class="block font-semibold text-gray-800 text-sm">Ánh xạ MCC → danh mục</span>
                <span class="block text-xs text-gray-500 mt-0.5"
                      x-text="data && data.mcc_count > 0
                          ? `${data.mcc_count} mã MCC · ${data.groups.length} danh mục — nhập MCC khi thêm giao dịch, hệ thống xếp vào đúng danh mục`
                          : 'Chính sách này chưa có bảng ánh xạ MCC — giao dịch tính theo danh mục bạn chọn'"></span>
            </span>
            <svg class="h-4 w-4 shrink-0 text-gray-400 transition-transform group-open:rotate-180" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
        </summary>

        <div class="border-t border-gray-100 px-4 sm:px-5 py-3 space-y-3">
            <p x-show="message" x-text="message" class="text-xs rounded-lg px-3 py-2"
               :class="messageError ? 'bg-rose-50 text-rose-700' : 'bg-emerald-50 text-emerald-700'"></p>

            <p x-show="data && data.applies === false" class="text-xs rounded-lg bg-amber-50 text-amber-800 px-3 py-2">
                Bảng ánh xạ này <strong>chưa áp dụng</strong> cho thẻ của bạn (chính sách của thẻ đã được chỉnh khác mẫu hệ thống),
                nên hệ thống không tự đổi danh mục theo MCC. Bảng dưới đây là của mẫu gốc, chỉ để tham khảo.
            </p>

            @if ($note)
                <p class="text-xs rounded-lg bg-sky-50 text-sky-700 px-3 py-2">{{ $note }}</p>
            @endif

            <p class="text-xs text-gray-500">
                Theo hồ sơ MCC của ngân hàng. <span class="whitespace-nowrap">"Chi tiêu không hoàn tiền"</span> vẫn tính vào doanh số;
                <span class="whitespace-nowrap">"Chi tiêu không tính doanh số"</span> không hoàn và không tính doanh số. MCC không có trong bảng ⇒ mức danh mục còn lại.
            </p>

            <ul class="divide-y divide-gray-100 border border-gray-100 rounded-xl">
                <template x-for="group in (data?.groups ?? [])" :key="group.category_id">
                    <li>
                        <details>
                            <summary class="list-none cursor-pointer px-3 py-2.5 flex items-center justify-between gap-3 min-h-[44px] hover:bg-gray-50">
                                <span class="flex items-center gap-2 min-w-0">
                                    <span aria-hidden="true" x-text="group.icon"></span>
                                    <span class="text-sm font-medium text-gray-800" x-text="group.name"></span>
                                    <span x-show="group.kind !== 'cashback'"
                                          class="rounded-full px-2 py-0.5 text-[11px] font-semibold whitespace-nowrap"
                                          :class="{
                                              'bg-amber-50 text-amber-700': group.kind === 'no_cashback',
                                              'bg-rose-50 text-rose-700': group.kind === 'no_spend',
                                              'bg-gray-100 text-gray-600': group.kind === 'other',
                                          }"
                                          x-text="kindLabel(group.kind)"></span>
                                </span>
                                <span class="text-xs text-gray-500 whitespace-nowrap" x-text="`${group.mccs.length} MCC`"></span>
                            </summary>
                            {{-- Xem --}}
                            <div x-show="! isEditing(group)">
                                <div x-show="canEdit()" class="px-3 pb-2 flex justify-end">
                                    <button type="button" @click="startEdit(group)" :disabled="busy || editing !== null"
                                            :data-testid="`mcc-group-edit-${group.category_id}`"
                                            class="h-9 px-3 rounded-lg border border-gray-300 bg-white text-xs font-semibold text-gray-700 hover:bg-gray-50 disabled:opacity-50">
                                        Sửa
                                    </button>
                                </div>
                                <ul class="px-3 pb-2.5 space-y-1.5" x-show="group.mccs.length">
                                    <template x-for="item in group.mccs" :key="item.id">
                                        <li class="flex items-start gap-2 text-[13px]">
                                            <span class="font-mono font-semibold text-gray-800 rounded bg-gray-100 px-1.5 py-0.5" x-text="item.mcc"></span>
                                            <span class="flex-1 min-w-0 text-gray-600">
                                                <span x-text="item.description || '—'"></span>
                                                <span x-show="item.also.length" class="block text-xs text-gray-400"
                                                      x-text="`Cũng thuộc: ${item.also.join(', ')}`"></span>
                                                <span x-show="item.note" class="block text-xs text-gray-500" x-text="item.note"></span>
                                                <span x-show="canEdit() && item.source === 'admin'" class="block text-xs text-gray-400">Admin thêm tay</span>
                                            </span>
                                        </li>
                                    </template>
                                </ul>
                            </div>

                            {{-- Sửa (Admin): sửa mã / ghi chú / danh mục chính, xoá dòng, thêm dòng ⇒ Lưu một lần. --}}
                            <template x-if="isEditing(group)">
                                <div class="mx-3 mb-3 rounded-xl border border-emerald-200 bg-emerald-50/40 p-3 space-y-2">
                                    <template x-for="(row, ri) in editing.rows" :key="row.key">
                                        <div class="rounded-lg bg-white border border-gray-200 p-2 space-y-2">
                                            <div class="flex items-center gap-2">
                                                <input type="text" inputmode="numeric" maxlength="4" x-model="row.mcc" placeholder="MCC"
                                                       :aria-label="`Mã MCC dòng ${ri + 1}`"
                                                       class="w-24 h-10 rounded-lg border-gray-300 text-sm font-mono focus:border-emerald-500 focus:ring-emerald-500">
                                                <span class="flex-1 min-w-0 text-xs text-gray-500 truncate" x-text="row.description || (row.id ? '' : 'MCC mới')"></span>
                                                <button type="button" @click="removeRow(ri)"
                                                        class="shrink-0 h-10 w-10 inline-flex items-center justify-center rounded-lg text-rose-600 hover:bg-rose-50"
                                                        :aria-label="`Xoá dòng MCC ${row.mcc || ri + 1}`">×</button>
                                            </div>
                                            <input type="text" maxlength="500" x-model="row.note" placeholder="Ghi chú hiện cho user — không bắt buộc"
                                                   :aria-label="`Ghi chú dòng ${ri + 1}`"
                                                   class="w-full h-10 rounded-lg border-gray-300 text-sm focus:border-emerald-500 focus:ring-emerald-500">
                                            <label class="flex items-center gap-2 text-xs text-gray-600">
                                                <input type="checkbox" x-model="row.is_primary" class="rounded border-gray-300 text-emerald-600">
                                                Danh mục chính của MCC này
                                            </label>
                                        </div>
                                    </template>
                                    <p x-show="editing.rows.length === 0" class="text-xs text-gray-500">Danh mục chưa có MCC nào — Lưu sẽ xoá hết MCC của danh mục này.</p>
                                    <div class="flex flex-wrap items-center gap-2 pt-1">
                                        <button type="button" @click="addRow()"
                                                class="h-10 px-3 rounded-lg border border-dashed border-emerald-400 text-xs font-semibold text-emerald-700 hover:bg-emerald-50">
                                            + Thêm MCC
                                        </button>
                                        <span class="flex-1"></span>
                                        <button type="button" @click="cancelEdit()" :disabled="busy"
                                                class="h-10 px-4 rounded-lg border border-gray-300 bg-white text-xs font-semibold text-gray-700 hover:bg-gray-50 disabled:opacity-50">
                                            Huỷ
                                        </button>
                                        <button type="button" @click="saveEdit()" :disabled="busy"
                                                :data-testid="`mcc-group-save-${group.category_id}`"
                                                class="h-10 px-4 rounded-lg bg-emerald-600 text-white text-xs font-semibold hover:bg-emerald-700 disabled:opacity-50">
                                            <span x-show="! busy">Lưu</span>
                                            <span x-show="busy">Đang lưu…</span>
                                        </button>
                                    </div>
                                </div>
                            </template>
                            {{-- Nguyên văn quy định loại trừ của ngân hàng (kể cả dòng không có mã MCC). --}}
                            <div x-show="(group.texts ?? []).length" class="mx-3 mb-3 rounded-lg bg-gray-50 px-3 py-2.5">
                                <p class="text-xs font-semibold text-gray-600 mb-1.5">Theo quy định của ngân hàng:</p>
                                <ul class="space-y-1.5 list-disc pl-4 text-[13px] text-gray-700">
                                    <template x-for="(line, li) in (group.texts ?? [])" :key="li">
                                        <li>
                                            <span x-text="line.text"></span>
                                            <span x-show="line.codes.length" class="text-xs text-gray-500"
                                                  x-text="` (MCC ${line.codes.join(', ')})`"></span>
                                            <span x-show="line.detail" class="block text-xs text-gray-500" x-text="line.detail"></span>
                                        </li>
                                    </template>
                                </ul>
                            </div>
                        </details>
                    </li>
                </template>
                <li x-show="data && data.groups.length === 0" class="px-3 py-3 text-sm text-gray-400">Chưa có MCC nào được ánh xạ.</li>
            </ul>

            {{-- Chỉ Admin --}}
            <template x-if="canEdit()">
                <div class="space-y-3 rounded-xl bg-gray-50 p-3">
                    <p class="text-xs font-semibold text-gray-700">Thêm MCC vào danh mục (Admin) <span class="font-normal text-gray-500">— kể cả danh mục chưa có trong bảng; sửa từng danh mục bằng nút "Sửa" ở trên</span></p>
                    <div class="grid gap-2 sm:grid-cols-[110px_1fr_auto]">
                        <input type="text" inputmode="numeric" maxlength="4" x-model="form.mcc" placeholder="MCC"
                               aria-label="Mã MCC"
                               class="h-11 rounded-xl border-gray-300 text-sm focus:border-emerald-500 focus:ring-emerald-500">
                        <select x-model="form.category_id" aria-label="Danh mục"
                                class="h-11 rounded-xl border-gray-300 text-sm focus:border-emerald-500 focus:ring-emerald-500">
                            <option value="">— Chọn danh mục —</option>
                            <template x-for="option in data.category_options" :key="option.id">
                                <option :value="option.id" x-text="option.name"></option>
                            </template>
                        </select>
                        <button type="button" @click="add()" :disabled="busy"
                                class="h-11 px-4 rounded-xl bg-emerald-600 text-white text-sm font-semibold hover:bg-emerald-700 disabled:opacity-50">
                            Thêm
                        </button>
                    </div>
                    <input type="text" maxlength="500" x-model="form.note" aria-label="Ghi chú"
                           placeholder="Ghi chú hiện cho user (vd. câu gốc trong quy định ngân hàng) — không bắt buộc"
                           class="w-full h-11 rounded-xl border-gray-300 text-sm focus:border-emerald-500 focus:ring-emerald-500">
                    <label class="flex items-center gap-2 text-xs text-gray-600">
                        <input type="checkbox" x-model="form.is_primary" class="rounded border-gray-300 text-emerald-600">
                        Danh mục chính của MCC (khi MCC thuộc nhiều danh mục, giao dịch chọn sai sẽ chuyển về danh mục này)
                    </label>

                    <div x-show="data.unresolved.length" class="text-xs text-gray-600 space-y-1">
                        <p class="font-semibold text-amber-700" x-text="`${data.unresolved.length} dòng hồ sơ MCC chưa ghép được vào danh mục — thêm tay nếu cần:`"></p>
                        <template x-for="(row, i) in data.unresolved" :key="i">
                            <p class="pl-2" x-text="`• ${row.row}${row.codes ? ` (${row.codes} MCC)` : ''}`"></p>
                        </template>
                    </div>

                    <button type="button" @click="rebuild()" :disabled="busy"
                            class="h-10 px-3 rounded-xl bg-white border border-gray-300 text-xs font-semibold text-gray-700 hover:bg-gray-100 disabled:opacity-50">
                        Sinh lại từ hồ sơ MCC
                    </button>
                </div>
            </template>
        </div>
    </details>
</div>

@once
    @push('scripts')
        <script>
            window.ccMccMap = function (endpoints) {
                return {
                    endpoints: endpoints,
                    data: null,
                    url: null,
                    busy: false,
                    message: '',
                    messageError: false,
                    form: { mcc: '', category_id: '', is_primary: false, note: '' },

                    async load(url) {
                        if (url === this.url) return;
                        this.url = url;
                        this.data = null;
                        this.message = '';
                        if (!url) return;

                        const payload = await this.send(url, { method: 'GET' });
                        if (payload && url === this.url) this.data = payload.data ?? null;
                    },

                    // Danh mục đang sửa: { category_id, rows: [{ key, id, mcc, note, is_primary, description }] }.
                    editing: null,
                    rowSeq: 0,

                    isEditing(group) {
                        return this.editing !== null && this.editing.category_id === group.category_id;
                    },

                    startEdit(group) {
                        this.message = '';
                        this.editing = {
                            category_id: group.category_id,
                            rows: group.mccs.map((item) => ({
                                key: ++this.rowSeq, id: item.id, mcc: item.mcc, note: item.note ?? '',
                                is_primary: !!item.is_primary, description: item.description,
                            })),
                        };
                    },

                    addRow() {
                        this.editing.rows.push({ key: ++this.rowSeq, id: null, mcc: '', note: '', is_primary: true, description: '' });
                    },

                    removeRow(index) {
                        this.editing.rows.splice(index, 1);
                    },

                    cancelEdit() {
                        this.editing = null;
                        this.message = '';
                    },

                    async saveEdit() {
                        const url = this.endpoints.sync
                            .replace('__TPL__', this.data.template.id)
                            .replace('__CAT__', this.editing.category_id);

                        await this.write(url, 'PUT', {
                            rows: this.editing.rows.map((row) => ({
                                id: row.id,
                                mcc: (row.mcc || '').trim(),
                                note: (row.note || '').trim() || null,
                                is_primary: !!row.is_primary,
                            })),
                        }, () => { this.editing = null; });
                    },

                    /** Hiện nút sửa: trang cho sửa (có endpoint) VÀ server xác nhận quyền. */
                    canEdit() {
                        return !!(this.endpoints && this.data?.can_manage);
                    },

                    kindLabel(kind) {
                        return { no_cashback: 'Không hoàn tiền', no_spend: 'Không tính doanh số', other: 'Mức còn lại' }[kind] ?? '';
                    },

                    async add() {
                        await this.write(this.endpoints.store, 'POST', {
                            policy_template_id: this.data.template.id,
                            mcc: (this.form.mcc || '').trim(),
                            category_id: this.form.category_id,
                            is_primary: this.form.is_primary,
                            note: (this.form.note || '').trim() || null,
                        }, () => { this.form = { mcc: '', category_id: '', is_primary: false, note: '' }; });
                    },

                    async rebuild() {
                        if (!confirm('Sinh lại ánh xạ từ hồ sơ MCC? Dòng Admin thêm tay được giữ nguyên.')) return;
                        await this.write(this.endpoints.rebuild.replace('__ID__', this.data.template.id), 'POST');
                    },

                    async write(url, method, body = null, onDone = null) {
                        if (this.busy || !this.endpoints) return;
                        this.busy = true;
                        try {
                            const payload = await this.send(url, { method, body: body ? JSON.stringify(body) : null });
                            if (payload) {
                                this.data = payload.data ?? this.data;
                                this.message = payload.message ?? '';
                                this.messageError = false;
                                onDone?.();
                            }
                        } finally {
                            this.busy = false;
                        }
                    },

                    async send(url, options) {
                        try {
                            const response = await fetch(url, {
                                headers: {
                                    'Content-Type': 'application/json',
                                    'Accept': 'application/json',
                                    'X-Requested-With': 'XMLHttpRequest',
                                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                                },
                                ...options,
                            });
                            const payload = await response.json().catch(() => ({}));
                            if (!response.ok) {
                                const errors = payload.errors ? Object.values(payload.errors).flat() : [];
                                this.message = response.status === 403
                                    ? 'Bạn không có quyền sửa.'
                                    : (errors[0] || (response.status === 422 && payload.message) || `Yêu cầu thất bại (${response.status}).`);
                                this.messageError = true;
                                return null;
                            }
                            return payload;
                        } catch (e) {
                            this.message = 'Không kết nối được máy chủ.';
                            this.messageError = true;
                            return null;
                        }
                    },
                };
            };
        </script>
    @endpush
@endonce
