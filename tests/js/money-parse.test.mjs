// Test cho `ccMoneyParseInput` — hàm parse ô nhập tiền DÙNG CHUNG toàn module
// thẻ tín dụng (định nghĩa trong resources/views/credit-card/partials/money-js.blade.php).
//
// Vì partial là Blade (không import được như ES module), test đọc file nguồn và
// tách đúng hàm bằng cách khớp ngoặc nhọn — nhờ vậy nó luôn kiểm CODE THẬT đang
// chạy trên trang, không phải bản sao dễ lệch.
//
// Chạy: `npm run test:js` (hoặc `node --test tests/js`).
//
// Bối cảnh lỗi: trước đây hàm luôn coi dấu phẩy là dấu thập phân nên chuỗi phân
// cách nghìn rất hay gặp "28,005,700" bị đọc thành 28 → người dùng nhập đúng vẫn
// bị coi như sai/thiếu.

import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const dir = path.dirname(fileURLToPath(import.meta.url));
const partial = path.resolve(dir, '../../resources/views/credit-card/partials/money-js.blade.php');

function loadParser(unit) {
    const src = fs.readFileSync(partial, 'utf8');
    const start = src.indexOf('function ccMoneyParseInput(');
    assert.notEqual(start, -1, 'Không tìm thấy ccMoneyParseInput trong money-js.blade.php');

    let i = src.indexOf('{', start);
    let depth = 0;
    let end = -1;
    for (; i < src.length; i++) {
        if (src[i] === '{') depth++;
        else if (src[i] === '}') {
            depth--;
            if (depth === 0) {
                end = i;
                break;
            }
        }
    }
    assert.notEqual(end, -1, 'Không tách được thân hàm ccMoneyParseInput');

    const fnSrc = src.slice(start, end + 1);
    globalThis.window = { ccMoneyUnit: unit };

    return new Function(`${fnSrc}; return ccMoneyParseInput;`)();
}

test('VND: chuỗi phân cách nghìn đọc đúng thành số nguyên', () => {
    const parse = loadParser('VND');

    assert.equal(parse('28005700'), 28005700);
    assert.equal(parse('28,005,700'), 28005700);
    assert.equal(parse('28.005.700'), 28005700);
});

test('VND: dấu thập phân khi trộn hai loại dấu', () => {
    const parse = loadParser('VND');

    // Dấu xuất hiện sau cùng là dấu thập phân.
    assert.equal(parse('1.234,56'), 1234.56);
    assert.equal(parse('1,234.56'), 1234.56);
});

test('VND: một dấu phẩy là thập phân, số 0 hợp lệ', () => {
    const parse = loadParser('VND');

    assert.equal(parse('103,4'), 103.4);
    assert.equal(parse('0'), 0);
    assert.equal(parse('0,5'), 0.5);
});

// "295,747" là người dùng gõ 295 nghìn đồng kiểu en-US — trước đây bị đọc thành 295,747 đ
// rồi hiện "296 đ". Đơn vị đồng: một dấu phẩy + đúng 3 chữ số = phân cách nghìn.
test('VND: "295,747" và "295.747" cùng là 295.747 đ', () => {
    const parse = loadParser('VND');

    assert.equal(parse('295,747'), 295747);
    assert.equal(parse('295.747'), 295747);
    assert.equal(parse('1,500'), 1500);
    assert.equal(parse('-295,747'), -295747);
    // Không đúng 3 chữ số sau dấu phẩy ⇒ vẫn là thập phân.
    assert.equal(parse('295,74'), 295.74);
    assert.equal(parse('295,7470'), 295.74);
});

test('THOUSAND_VND: một dấu phẩy vẫn là thập phân của nghìn', () => {
    const parse = loadParser('THOUSAND_VND');

    assert.equal(parse('295,747'), 295747);
    assert.equal(parse('0,747'), 747);
});

test('không đọc được ⇒ trả chuỗi rỗng (KHÔNG âm thầm thành 0)', () => {
    const parse = loadParser('VND');

    assert.equal(parse(''), '');
    assert.equal(parse('   '), '');
    assert.equal(parse('abc'), '');
    assert.equal(parse('.'), '');
    assert.equal(parse(','), '');
    assert.equal(parse(null), '');
    assert.equal(parse(undefined), '');
});

test('THOUSAND_VND: đổi nghìn → đồng (giữ hành vi cũ)', () => {
    const parse = loadParser('THOUSAND_VND');

    assert.equal(parse('4.237'), 4237000);
    assert.equal(parse('103,4'), 103400);
    assert.equal(parse('0,1005'), 100.5);
    assert.equal(parse('4237000.5'), 4237000500);
});

// Sửa số tiền trong ô đã có sẵn ("8.000.000" → "10.000.000"): trạng thái dở dang khi
// đang sửa không được làm mất cả cụm nghìn.
test('VND: nhiều dấu chấm luôn là phân cách nghìn, kể cả lệch nhóm khi đang sửa', () => {
    const parse = loadParser('VND');

    assert.equal(parse('10.000.000'), 10000000);
    assert.equal(parse('8.000.00'), 800000);
    assert.equal(parse('10.0000.000'), 100000000);
    assert.equal(parse('10000.000'), 10000000);
    assert.equal(parse('.000.000'), 0);
    // Một dấu chấm KHÔNG theo sau bởi đúng 3 chữ số vẫn là thập phân.
    assert.equal(parse('4237000.5'), 4237000.5);
});

/** Tách một hàm top-level bất kỳ của partial (khớp ngoặc nhọn) — cùng cách với loadParser. */
function loadFunction(name) {
    const src = fs.readFileSync(partial, 'utf8');
    const start = src.indexOf(`function ${name}(`);
    assert.notEqual(start, -1, `Không tìm thấy ${name}`);
    let i = src.indexOf('{', start);
    let depth = 0;
    for (; i < src.length; i++) {
        if (src[i] === '{') depth++;
        else if (src[i] === '}' && --depth === 0) break;
    }

    return new Function(`${src.slice(start, i + 1)}; return ${name};`)();
}

/** Ô nhập giả: chỉ cần value + vị trí con trỏ. */
function fakeInput(value, caret = value.length) {
    return {
        value,
        selectionStart: caret,
        setSelectionRange(a) { this.selectionStart = a; },
    };
}

test('ccMoneyLiveFormat: nhóm lại dấu chấm khi gõ và giữ con trỏ sau đúng chữ số', () => {
    const live = loadFunction('ccMoneyLiveFormat');

    // Xoá số 8 của "8.000.000" ⇒ giữ các số 0 để gõ tiếp, con trỏ ở đầu.
    let el = fakeInput('.000.000', 0);
    live(el);
    assert.equal(el.value, '000.000');
    assert.equal(el.selectionStart, 0);

    // Gõ "1" rồi "0" ở đầu ⇒ "10.000.000", con trỏ sau "10".
    el = fakeInput('1000.000', 1);
    live(el);
    assert.equal(el.value, '1.000.000');
    assert.equal(el.selectionStart, 1);

    el = fakeInput('10.000.000', 2);
    live(el);
    assert.equal(el.value, '10.000.000');
    assert.equal(el.selectionStart, 2);

    // Lỡ xoá một số 0 ở cuối ⇒ hiện ngay con số thật sẽ lưu.
    el = fakeInput('8.000.00');
    live(el);
    assert.equal(el.value, '800.000');
    assert.equal(el.selectionStart, 7);

    // Gõ liền không dấu ⇒ tự nhóm; phần thập phân sau dấu phẩy giữ nguyên.
    el = fakeInput('10000000');
    live(el);
    assert.equal(el.value, '10.000.000');
    el = fakeInput('1234,5');
    live(el);
    assert.equal(el.value, '1.234,5');
});

test('ccMoneyLiveFormat: chuỗi kiểu khác (dán từ nơi khác) để nguyên', () => {
    const live = loadFunction('ccMoneyLiveFormat');

    for (const raw of ['28,005,700', '1,234.56', '1.234,5,6', '12a']) {
        const el = fakeInput(raw);
        assert.equal(live(el), raw);
        assert.equal(el.value, raw);
    }
});
