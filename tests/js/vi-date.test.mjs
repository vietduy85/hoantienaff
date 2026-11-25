// Test cho ô ngày kiểu Việt Nam (resources/js/vi-date.js): hiển thị dd/mm/yyyy dù trình duyệt
// tiếng Anh, giá trị trao đổi vẫn ISO như `<input type="date">` gốc.
// Chạy: `node --test tests/js/vi-date.test.mjs`.

import test from 'node:test';
import assert from 'node:assert/strict';
import { viDateFormat, viDateParse, viDateMask } from '../../resources/js/vi-date.js';

test('ISO ⇒ dd/mm/yyyy, mm/yyyy, dd/mm/yyyy hh:mm', () => {
    assert.equal(viDateFormat('date', '2026-11-23'), '23/11/2026');
    assert.equal(viDateFormat('month', '2026-11'), '11/2026');
    assert.equal(viDateFormat('datetime', '2026-11-23T08:05'), '23/11/2026 08:05');
    assert.equal(viDateFormat('date', ''), '');
    assert.equal(viDateFormat('date', null), '');
});

test('chữ gõ ⇒ ISO; ngày sai hoặc gõ dở ⇒ null; trống ⇒ chuỗi rỗng', () => {
    assert.equal(viDateParse('date', '23/11/2026'), '2026-11-23');
    assert.equal(viDateParse('date', '3/1/2026'), '2026-01-03');
    assert.equal(viDateParse('date', '03-01-2026'), '2026-01-03');
    assert.equal(viDateParse('date', '31/02/2026'), null);
    assert.equal(viDateParse('date', '23/11/20'), null);
    assert.equal(viDateParse('date', ''), '');
    assert.equal(viDateParse('month', '11/2026'), '2026-11');
    assert.equal(viDateParse('month', '13/2026'), null);
    assert.equal(viDateParse('datetime', '23/11/2026 23:59'), '2026-11-23T23:59');
    assert.equal(viDateParse('datetime', '23/11/2026 24:00'), null);
});

test('gõ liền chữ số tự chèn dấu', () => {
    assert.equal(viDateMask('date', '23112026'), '23/11/2026');
    assert.equal(viDateMask('date', '2311'), '23/11');
    assert.equal(viDateMask('month', '112026'), '11/2026');
    assert.equal(viDateMask('datetime', '231120262359'), '23/11/2026 23:59');
});
