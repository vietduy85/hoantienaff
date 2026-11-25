{{--
    Các ô thông tin nguồn của một tài liệu (dùng cho form tải mới và form sửa trong tab Tài liệu).
    $doc: PolicyMccProfileDocument|null · $prefix: tiền tố id ô.
--}}
@php
    $cls = 'w-full h-11 rounded-xl border border-gray-300 px-3 text-sm text-gray-900 focus:border-emerald-600 focus:ring-emerald-600';
    $own = $doc === null ? old('_document') === null : (int) old('_document') === (int) $doc->id;
    $val = fn (string $field, $current) => $own && old($field) !== null ? old($field) : $current;
    // Ô ngày nhập dd/mm/yyyy (server đổi sang Y-m-d — App\Support\ViDateInput).
    $date = fn (string $field) => \App\Support\ViDateInput::display($val($field, $doc?->{$field}));
    $dateAttrs = 'type="text" inputmode="numeric" maxlength="10" autocomplete="off" placeholder="dd/mm/yyyy" pattern="\d{1,2}/\d{1,2}/\d{4}" title="Nhập theo dạng dd/mm/yyyy"';
@endphp
<div>
    <label for="{{ $prefix }}-type" class="block text-xs font-medium text-gray-600 mb-1">Loại</label>
    <select id="{{ $prefix }}-type" name="doc_type" class="{{ $cls }}">
        <option value="">Chưa phân loại</option>
        @foreach (\App\Models\CreditCard\PolicyMccProfileDocument::TYPES as $key => $label)
            <option value="{{ $key }}" @selected($val('doc_type', $doc?->doc_type ?? ($doc === null ? 'terms' : null)) === $key)>{{ $label }}</option>
        @endforeach
    </select>
</div>
<div>
    <label for="{{ $prefix }}-status" class="block text-xs font-medium text-gray-600 mb-1">Trạng thái</label>
    <select id="{{ $prefix }}-status" name="doc_status" class="{{ $cls }}">
        <option value="">Chưa phân loại</option>
        @foreach (\App\Models\CreditCard\PolicyMccProfileDocument::STATUSES as $key => $label)
            <option value="{{ $key }}" @selected($val('doc_status', $doc === null ? \App\Models\CreditCard\PolicyMccProfileDocument::STATUS_ACTIVE : $doc->doc_status) === $key)>{{ $label }}</option>
        @endforeach
    </select>
</div>
<div>
    <label for="{{ $prefix }}-issued" class="block text-xs font-medium text-gray-600 mb-1">Ngày ban hành</label>
    <input id="{{ $prefix }}-issued" {!! $dateAttrs !!} name="issued_at" value="{{ $date('issued_at') }}" class="{{ $cls }}">
</div>
<div>
    <label for="{{ $prefix }}-from" class="block text-xs font-medium text-gray-600 mb-1">Hiệu lực từ</label>
    <input id="{{ $prefix }}-from" {!! $dateAttrs !!} name="effective_from" value="{{ $date('effective_from') }}" class="{{ $cls }}">
</div>
<div>
    <label for="{{ $prefix }}-to" class="block text-xs font-medium text-gray-600 mb-1">Hiệu lực đến (nếu có)</label>
    <input id="{{ $prefix }}-to" {!! $dateAttrs !!} name="effective_to" value="{{ $date('effective_to') }}" class="{{ $cls }}">
</div>
<div class="sm:col-span-2">
    <label for="{{ $prefix }}-url" class="block text-xs font-medium text-gray-600 mb-1">Link gốc</label>
    <input id="{{ $prefix }}-url" type="url" name="source_url" maxlength="500" placeholder="https://…" value="{{ $val('source_url', $doc?->source_url) }}" class="{{ $cls }}">
</div>
<div>
    <label for="{{ $prefix }}-checked" class="block text-xs font-medium text-gray-600 mb-1">Ngày tra</label>
    <input id="{{ $prefix }}-checked" {!! $dateAttrs !!} name="checked_at" value="{{ $date('checked_at') }}" class="{{ $cls }}">
</div>
