{{--
    Ô nhập ngày LUÔN hiển thị kiểu Việt Nam — thay cho `<input type="date|month|datetime-local">`
    (ô gốc hiện theo ngôn ngữ trình duyệt: máy tiếng Anh ra mm/dd/yyyy).

    - Ô gõ là ô chữ: dd/mm/yyyy (mode="month": mm/yyyy, mode="datetime": dd/mm/yyyy hh:mm),
      gõ liền chữ số tự chèn dấu. Nút lịch bên phải mở bộ chọn ngày của trình duyệt.
    - Giá trị trao đổi GIỮ định dạng ISO như ô gốc (`Y-m-d`, `Y-m`, `Y-m-dTH:i`) ⇒ JS/server không đổi.
    - Dùng với Alpine: `model="form.entry_date"` (biểu thức gán được), `change="load()"` chạy sau khi
      đổi ngày, `disabled="row.status === 'saved'"`. Dùng với form thường: `name="from" :value="..."`
      (gửi kèm ô ẩn ISO).
    - Thuộc tính khác (id, class, aria-label, data-testid, required…) gắn vào ô gõ.
    JS: resources/js/vi-date.js.
--}}
@props([
    'mode' => 'date',
    'model' => null,
    'name' => null,
    'value' => null,
    'change' => null,
    'disabled' => null,
])
@php
    $nativeType = ['date' => 'date', 'month' => 'month', 'datetime' => 'datetime-local'][$mode] ?? 'date';
    $placeholder = ['date' => 'dd/mm/yyyy', 'month' => 'mm/yyyy', 'datetime' => 'dd/mm/yyyy hh:mm'][$mode] ?? 'dd/mm/yyyy';
    $initial = (string) ($value ?? '');
    $commit = ($model !== null ? $model.' = v; ' : '').($change !== null ? $change.';' : '');
    $inputClass = trim(($attributes->get('class') ?? '').' pr-11');
@endphp
<div class="relative" x-data="viDate(@js($mode), @js($initial))"
     @if ($model !== null) x-effect="setValue({{ $model }})" @endif>
    <input type="text" x-ref="text" inputmode="numeric" autocomplete="off"
           maxlength="{{ $mode === 'datetime' ? 16 : ($mode === 'month' ? 7 : 10) }}"
           placeholder="{{ $placeholder }}"
           value="{{ \App\Support\ViDateInput::displayMode($mode, $initial) }}"
           :value="text"
           @input="const v = typed($event); if (v !== null) { {{ $commit }} }"
           @blur="blurred()"
           @if ($disabled !== null) x-bind:disabled="{{ $disabled }}" @endif
           class="{{ $inputClass }}"
           {{ $attributes->except('class') }}>
    {{-- Nút lịch: ô chọn ngày gốc trong suốt phủ lên biểu tượng — bấm là mở lịch (iPhone/Android/PC). --}}
    <span class="pointer-events-none absolute inset-y-0 right-0 flex w-11 items-center justify-center text-gray-400" aria-hidden="true">
        <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg>
    </span>
    <input type="{{ $nativeType }}" tabindex="-1" aria-label="Chọn trên lịch"
           class="absolute inset-y-0 right-0 w-11 cursor-pointer opacity-0"
           :value="value"
           @click="openPicker($el)"
           @change.stop="const v = picked($event.target.value); if (v !== null) { {{ $commit }} }"
           @if ($disabled !== null) x-bind:disabled="{{ $disabled }}" @endif>
    @if ($name !== null)
        <input type="hidden" name="{{ $name }}" value="{{ $initial }}" :value="value">
    @endif
</div>
