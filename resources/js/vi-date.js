// Ô nhập ngày/tháng/ngày-giờ LUÔN hiển thị kiểu Việt Nam (dd/mm/yyyy, mm/yyyy, dd/mm/yyyy hh:mm).
//
// `<input type="date">` gốc hiển thị theo ngôn ngữ trình duyệt/máy (máy tiếng Anh ⇒ mm/dd/yyyy),
// nên ô gõ là ô chữ; nút lịch bên cạnh vẫn mở bộ chọn ngày của trình duyệt. Giá trị trao đổi
// với form/server GIỮ NGUYÊN định dạng ISO như input gốc: `Y-m-d`, `Y-m`, `Y-m-dTH:i`.
// Blade: resources/views/components/vi-date.blade.php.

const MODES = {
    date: { groups: [2, 2, 4], seps: ['/', '/'], placeholder: 'dd/mm/yyyy' },
    month: { groups: [2, 4], seps: ['/'], placeholder: 'mm/yyyy' },
    datetime: { groups: [2, 2, 4, 2, 2], seps: ['/', '/', ' ', ':'], placeholder: 'dd/mm/yyyy hh:mm' },
};

const pad = (n) => String(n).padStart(2, '0');

function validDay(y, m, d) {
    const date = new Date(Date.UTC(y, m - 1, d));

    return date.getUTCFullYear() === y && date.getUTCMonth() === m - 1 && date.getUTCDate() === d;
}

/** ISO ⇒ chữ hiển thị (`''` khi rỗng/không đọc được). */
export function viDateFormat(mode, iso) {
    const v = String(iso ?? '').trim();
    let m;

    if (mode === 'month' && (m = v.match(/^(\d{4})-(\d{2})/))) return `${m[2]}/${m[1]}`;
    if (mode === 'datetime' && (m = v.match(/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})/))) return `${m[3]}/${m[2]}/${m[1]} ${m[4]}:${m[5]}`;
    if (mode === 'date' && (m = v.match(/^(\d{4})-(\d{2})-(\d{2})/))) return `${m[3]}/${m[2]}/${m[1]}`;

    return '';
}

/** Chữ người dùng gõ ⇒ ISO; `''` khi ô trống; `null` khi chưa đủ/không hợp lệ. */
export function viDateParse(mode, text) {
    const t = String(text ?? '').trim();
    let m;

    if (t === '') return '';

    if (mode === 'month') {
        if (!(m = t.match(/^(\d{1,2})[/.-](\d{4})$/))) return null;
        const month = Number(m[1]);

        return month >= 1 && month <= 12 ? `${m[2]}-${pad(month)}` : null;
    }

    const re = mode === 'datetime'
        ? /^(\d{1,2})[/.-](\d{1,2})[/.-](\d{4})\s+(\d{1,2})[:h.](\d{2})$/
        : /^(\d{1,2})[/.-](\d{1,2})[/.-](\d{4})$/;
    if (!(m = t.match(re))) return null;

    const [d, mo, y] = [Number(m[1]), Number(m[2]), Number(m[3])];
    if (!validDay(y, mo, d)) return null;

    const day = `${y}-${pad(mo)}-${pad(d)}`;
    if (mode !== 'datetime') return day;

    const [h, mi] = [Number(m[4]), Number(m[5])];

    return h <= 23 && mi <= 59 ? `${day}T${pad(h)}:${pad(mi)}` : null;
}

/** Gõ liền chữ số ("22112026") ⇒ tự chèn dấu ("22/11/2026"). Chỉ khi đang gõ thêm ở cuối ô. */
export function viDateMask(mode, raw) {
    const { groups, seps } = MODES[mode];
    const digits = String(raw ?? '').replace(/\D/g, '').slice(0, groups.reduce((a, b) => a + b, 0));
    let out = '';
    let at = 0;

    groups.forEach((size, i) => {
        if (at >= digits.length) return;
        if (i > 0) out += seps[i - 1];
        out += digits.slice(at, at + size);
        at += size;
    });

    return out;
}

export default function viDate(mode = 'date', initial = '') {
    return {
        mode,
        value: String(initial ?? ''),
        text: viDateFormat(mode, initial),
        placeholder: MODES[mode].placeholder,

        /** Giá trị ngoài đổi (reset form, AI điền…) ⇒ cập nhật ô, trừ khi người dùng đang gõ dở. */
        setValue(v) {
            const iso = String(v ?? '');
            if (iso === this.value) return;
            this.value = iso;
            if (document.activeElement !== this.$refs.text) this.text = viDateFormat(this.mode, iso);
        },

        /** Gõ: tự chèn dấu; đủ một ngày hợp lệ (hoặc xoá trống) ⇒ trả ISO để lưu, còn lại `null`. */
        typed(event) {
            const el = event.target;
            const adding = !String(event.inputType ?? '').startsWith('delete');
            const atEnd = (el.selectionStart ?? el.value.length) === el.value.length;

            if (adding && atEnd && /^[\d/.:\s-]*$/.test(el.value)) {
                const masked = viDateMask(this.mode, el.value);
                if (masked !== el.value && /^\d/.test(el.value)) el.value = masked;
            }
            this.text = el.value;

            const iso = viDateParse(this.mode, el.value);
            if (iso === null || iso === this.value) return null;
            this.value = iso;

            return iso;
        },

        /** Rời ô: chữ gõ dở/sai ⇒ trả về ngày đang lưu (không âm thầm đổi giá trị). */
        blurred() {
            if (viDateParse(this.mode, this.text) === null) this.text = viDateFormat(this.mode, this.value);
        },

        /** Chọn từ lịch của trình duyệt. */
        picked(iso) {
            const v = String(iso ?? '');
            if (v === this.value) return null;
            this.value = v;
            this.text = viDateFormat(this.mode, v);

            return v;
        },

        openPicker(el) {
            try { el.showPicker(); } catch (e) { /* trình duyệt không hỗ trợ ⇒ bấm thẳng vào ô */ }
        },
    };
}
