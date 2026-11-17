// Kiểm tra resources/js/usage-tracker.js với DOM giả tối thiểu (không cần trình duyệt).
import { test } from 'node:test';
import assert from 'node:assert/strict';

class FakeElement {
    constructor(attrs = {}, parent = null) {
        this.attrs = attrs;
        this.parent = parent;
    }
    getAttribute(name) {
        return this.attrs[name] ?? null;
    }
    closest(selector) {
        const name = selector.slice(1, -1);
        for (let el = this; el; el = el.parent) {
            if (name in el.attrs) return el;
        }
        return null;
    }
}

function setup({ loggedIn = true, view = null, visitStamp = null } = {}) {
    const listeners = {};
    const sent = [];
    const metas = {
        'meta[name="usage-track"]': loggedIn ? { content: '/usage-events', dataset: { user: '7' } } : null,
        'meta[name="usage-view"]': view ? { content: view } : null,
        'meta[name="csrf-token"]': { content: 'tok' },
    };
    const storage = new Map(visitStamp ? [['ht_usage_visit', visitStamp]] : []);
    const timers = [];

    globalThis.Element = FakeElement;
    globalThis.document = {
        visibilityState: 'visible',
        querySelector: (sel) => metas[sel] ?? null,
        addEventListener: (type, fn) => { (listeners[type] ||= []).push(fn); },
    };
    globalThis.window = { addEventListener: (type, fn) => { (listeners['win:' + type] ||= []).push(fn); } };
    globalThis.localStorage = { getItem: (k) => storage.get(k) ?? null, setItem: (k, v) => storage.set(k, v) };
    globalThis.fetch = (url, opts) => { sent.push({ url, opts, body: JSON.parse(opts.body) }); return Promise.resolve(); };
    globalThis.setTimeout = (fn) => { timers.push(fn); return timers.length; };
    globalThis.clearTimeout = () => {};

    const fire = (type, target) => (listeners[type] || []).forEach((fn) => fn({ target }));

    return { listeners, sent, storage, timers, fire };
}

let n = 0;
const load = () => import('../../resources/js/usage-tracker.js?case=' + (n++));

test('gom bấm / dán / lượt xem rồi gửi một lần khi trang bị ẩn', async () => {
    const env = setup({ view: 'wallet_view' });
    await load();

    const button = new FakeElement({ 'data-track': 'link_create_click' });
    const icon = new FakeElement({}, button); // bấm vào icon bên trong nút
    env.fire('click', icon);
    env.fire('paste', new FakeElement({ 'data-track-paste': 'link_paste' }));
    env.fire('click', new FakeElement({})); // phần tử không gắn nhãn: bỏ qua
    window.htTrack('cc_tx_saved');

    assert.equal(env.sent.length, 0, 'chưa gửi ngay');
    document.visibilityState = 'hidden';
    env.fire('visibilitychange');

    assert.equal(env.sent.length, 1);
    const { url, opts, body } = env.sent[0];
    assert.equal(url, '/usage-events');
    assert.equal(opts.keepalive, true);
    assert.equal(opts.headers['X-CSRF-TOKEN'], 'tok');
    assert.deepEqual(body.events, ['visit', 'wallet_view', 'link_create_click', 'link_paste', 'cc_tx_saved']);

    env.fire('win:pagehide');
    assert.equal(env.sent.length, 1, 'hàng đợi rỗng thì không gửi');
});

test('visit chỉ gửi một lần mỗi ngày cho mỗi tài khoản', async () => {
    const today = new Date().toLocaleDateString('sv');
    const env = setup({ visitStamp: today + ':7' });
    await load();
    window.htTrack('wallet_withdraw_click');
    env.timers.forEach((fn) => fn());

    assert.deepEqual(env.sent[0].body.events, ['wallet_withdraw_click']);
});

test('chưa đăng nhập: không theo dõi, htTrack không làm gì', async () => {
    const env = setup({ loggedIn: false });
    await load();
    window.htTrack('link_paste');
    env.fire('win:pagehide');

    assert.equal(env.sent.length, 0);
    assert.equal(env.listeners.click, undefined);
});

test('đủ 50 sự kiện thì gửi ngay, mỗi lô tối đa 50', async () => {
    const env = setup({ visitStamp: new Date().toLocaleDateString('sv') + ':7' });
    await load();
    for (let i = 0; i < 50; i++) window.htTrack('link_paste');

    assert.equal(env.sent.length, 1);
    assert.equal(env.sent[0].body.events.length, 50);
});
