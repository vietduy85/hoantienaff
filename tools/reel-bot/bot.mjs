// Bot đăng hàng chờ comment Reels của HoanTien bằng trình duyệt thật (Playwright, giữ phiên đăng nhập).
//
//   npm run login   mở trình duyệt để đăng nhập Facebook và chuyển sang Page (làm 1 lần)
//   npm run dry     lấy 1 lô, gõ thử vào ô bình luận nhưng KHÔNG gửi, chụp màn hình rồi trả lại hàng chờ
//   npm run once    đăng thật 1 lô rồi dừng
//   npm start       chạy liên tục theo nhịp do máy chủ quyết định
//
// Nguyên tắc an toàn: chỉ đăng lên Reels trong Kho; chỉ đăng khi ô bình luận đứng tên Page;
// gặp checkpoint / bị chặn / không chắc đã đăng thì báo máy chủ (tự chuyển về đăng tay) và dừng.
// Không dùng kỹ thuật lách phát hiện, không giải captcha, không đổi IP, không nhiều tài khoản.
import { chromium } from 'playwright-core';
import { mkdirSync } from 'node:fs';
import { resolve } from 'node:path';

const VERSION = 'reel-bot/1.1.0';
const cfg = {
    base: (process.env.HOANTIEN_URL || '').replace(/\/+$/, ''),
    token: process.env.REEL_BOT_TOKEN || '',
    pageName: (process.env.FB_PAGE_NAME || '').trim(),
    channel: process.env.BROWSER_CHANNEL || 'msedge',
    profile: resolve(process.env.PROFILE_DIR || './profile'),
    profilesDir: resolve(process.env.PROFILES_DIR || './profiles'),
    skipPageCheck: process.env.SKIP_PAGE_CHECK === '1',
};
// Page và hồ sơ trình duyệt đang dùng. Admin đổi trên web (Hàng chờ Reels / Cấu hình Bot), bot áp dụng ở lần hỏi việc kế tiếp;
// FB_PAGE_NAME / PROFILE_DIR trong .env chỉ là giá trị ban đầu khi web chưa có cấu hình.
const DEFAULT_PROFILE = 'default';
const PROFILE_RE = /^[a-z0-9][a-z0-9_-]{0,29}$/;
// poll = số giây giữa 2 lần hỏi hàng chờ (admin chỉnh trên web).
const active = { page: cfg.pageName, profile: DEFAULT_PROFILE, poll: 15 };
const RESTART_EXIT_CODE = 75;
const args = process.argv.slice(2);
const command = args[0] || 'run';
const DRY = args.includes('--dry-run');
const ONCE = args.includes('--once');

const BLOCK_TEXTS = [
    'Bạn tạm thời bị chặn', "You're Temporarily Blocked", 'Bạn bị hạn chế', 'You can\'t use this feature right now',
    'Xác nhận đó là bạn', "Confirm it's you", 'Tài khoản của bạn đã bị khóa', 'Your account has been locked',
    'hành vi đáng ngờ', 'suspicious activity', 'captcha',
    // Tường đăng nhập khi xem Reels mà chưa đăng nhập (hồ sơ chưa đăng nhập hoặc phiên hết hạn).
    'Xem thêm trên Facebook', 'See more on Facebook',
];
const COMMENT_OPENERS = ['Bình luận', 'Comment', 'Viết bình luận', 'Leave a comment'];

/** So tên không phân biệt hoa thường và dấu tiếng Việt ("thong" khớp "thông"). */
const norm = (s) => String(s || '').normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/đ/gi, 'd').toLowerCase().replace(/\s+/g, ' ').trim();

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const rand = (min, max) => Math.floor(min + Math.random() * (max - min));
const log = (...m) => console.log(new Date().toLocaleString('vi-VN'), '-', ...m);

async function api(path, body = {}) {
    const res = await fetch(`${cfg.base}/api/reel-bot/${path}`, {
        method: 'POST',
        headers: {
            Authorization: `Bearer ${cfg.token}`,
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-Bot-Version': VERSION,
        },
        body: JSON.stringify(body),
    });
    if (res.status === 401) throw Object.assign(new Error('Mã bot không đúng (REEL_BOT_TOKEN).'), { fatal: true });
    if (!res.ok) throw new Error(`Máy chủ trả HTTP ${res.status}`);
    return res.json();
}

/** Hồ sơ "default" là thư mục PROFILE_DIR cũ (giữ phiên đăng nhập sẵn có); hồ sơ khác nằm trong PROFILES_DIR/<tên>. */
function profileDir(slug) {
    return slug === DEFAULT_PROFILE ? cfg.profile : resolve(cfg.profilesDir, slug);
}

function launch() {
    const dir = profileDir(active.profile);
    mkdirSync(dir, { recursive: true });
    // Trình duyệt thật, có cửa sổ, dùng hồ sơ riêng của bot (đăng nhập tay 1 lần).
    return chromium.launchPersistentContext(dir, {
        channel: cfg.channel,
        headless: false,
        viewport: null,
        locale: 'vi-VN',
        args: ['--start-maximized'],
    });
}

async function detectBlock(page) {
    const url = page.url();
    if (/\/checkpoint|\/login|two_step_verification|\/recover/i.test(url)) return `Facebook yêu cầu đăng nhập/xác minh (${url.split('?')[0]})`;
    const text = await page.locator('body').innerText({ timeout: 5000 }).catch(() => '');
    const hit = BLOCK_TEXTS.find((t) => text.toLowerCase().includes(t.toLowerCase()));
    return hit ? `Facebook hiện thông báo: "${hit}"` : null;
}

async function findComposer(page) {
    const boxes = page.locator('div[role="textbox"][contenteditable="true"]');
    if (await boxes.count() === 0) {
        for (const label of COMMENT_OPENERS) {
            const opener = page.locator(`[aria-label="${label}"]`).first();
            if (await opener.isVisible().catch(() => false)) {
                await opener.click();
                await sleep(rand(1500, 3000));
                break;
            }
        }
    }
    const box = boxes.last();
    await box.waitFor({ state: 'visible', timeout: 15000 });
    return box;
}

/** Ô bình luận phải đứng tên Page (vd "Bình luận dưới tên Trai Cay Gia Si"), tránh đăng bằng tài khoản cá nhân. */
async function composerIdentity(box) {
    return box.evaluate((el) => [
        el.getAttribute('aria-label') || '',
        el.getAttribute('aria-placeholder') || '',
        el.closest('form')?.innerText || '',
        el.closest('form')?.querySelector('[aria-label]')?.getAttribute('aria-label') || '',
    ].join(' | '));
}

const stillPosting = (page) => page.evaluate(() => /(^|\n)\s*(Posting|Đang đăng)(\.\.\.|…)/i.test(document.body.innerText));

const countText = (page, needle) => page.evaluate((n) => document.body.innerText.split(n).length - 1, needle);

async function typeMessage(page, box, message) {
    await box.click();
    await sleep(rand(300, 600));
    const lines = message.split('\n');
    for (let i = 0; i < lines.length; i++) {
        if (lines[i]) await page.keyboard.insertText(lines[i]);
        // Shift+Enter xuống dòng; Enter sẽ gửi comment.
        if (i < lines.length - 1) await page.keyboard.press('Shift+Enter');
        await sleep(rand(80, 200));
    }
}

async function shot(page, name) {
    mkdirSync('shots', { recursive: true });
    const file = `shots/${new Date().toISOString().replace(/[:.]/g, '-')}-${name}.png`;
    await page.screenshot({ path: file }).catch(() => {});
    return file;
}

// Giữ sẵn MỖI Reels một tab: lần sau đăng vào đúng Reels đó thì khỏi tải lại trang. Tab quá cũ thì tải lại cho mới,
// quá số tab tối đa thì đóng tab lâu nhất; đăng lỗi thì đóng tab để lần sau mở mới.
const MAX_REEL_TABS = 8;
const REEL_TAB_MAX_AGE = 60 * 60 * 1000;
const reelTabs = new Map(); // reel_url -> { page, openedAt } (thứ tự Map = dùng lâu nhất trước)
const COMPOSER_READY = ['div[role="textbox"][contenteditable="true"]', ...COMMENT_OPENERS.map((l) => `[aria-label="${l}"]`)].join(', ');

const composerReady = (page, timeout) => page.locator(COMPOSER_READY).first()
    .waitFor({ state: 'visible', timeout }).then(() => true, () => false);

function forgetReelTab(url, page) {
    if (reelTabs.get(url)?.page === page) reelTabs.delete(url);
}

const freshTab = (kept) => kept && !kept.page.isClosed() && Date.now() - kept.openedAt < REEL_TAB_MAX_AGE;

/** Tab của Reels: dùng lại tab đang giữ nếu ô bình luận còn sẵn, không thì (tải lại / mở mới) như trước. */
async function openReel(context, url, timings = {}) {
    const kept = reelTabs.get(url);
    reelTabs.delete(url);
    timings.reused = false;

    if (freshTab(kept)) {
        await kept.page.bringToFront().catch(() => {});
        if (await composerReady(kept.page, 3000)) {
            reelTabs.set(url, kept);
            await sleep(rand(300, 800));
            timings.reused = true;
            return kept.page;
        }
    }

    const reuse = kept && !kept.page.isClosed();
    const page = reuse ? kept.page : await context.newPage();
    try {
        await page.bringToFront().catch(() => {});
        await page.goto(url, { waitUntil: 'domcontentloaded', timeout: 45000 });
        // Chờ tới khi ô/nút bình luận hiện, rồi nghỉ ngắn như người xem. Không thấy trong 15 giây thì vẫn
        // đi tiếp để detectBlock/findComposer báo lỗi cụ thể.
        await composerReady(page, 15000);
        await sleep(rand(1000, 2000));
    } catch (e) {
        await page.close().catch(() => {});
        throw e;
    }

    while (reelTabs.size >= MAX_REEL_TABS) {
        const [oldUrl, old] = reelTabs.entries().next().value;
        reelTabs.delete(oldUrl);
        old.page.close().catch(() => {});
    }
    reelTabs.set(url, { page, openedAt: Date.now() });
    if (!reuse) page.once('close', () => forgetReelTab(url, page));

    return page;
}

const isFacebookUrl = (url) => /^https:\/\/(www\.|m\.|web\.)?facebook\.com\//i.test(url) || /^https:\/\/fb\.watch\//i.test(url);

// Reels máy chủ gửi (config.reel_urls, chỉ khi đang chạy tự động). Lúc rảnh bot mở sẵn từng tab, mở luôn ô bình luận,
// để comment đầu tiên của mỗi Reels (kể cả ngay sau khi chạy lại bot) khỏi phải tải trang.
let warmUrls = [];
const warmFailed = new Set(); // mở sẵn lỗi thì bỏ qua đến lần chạy lại bot, tránh mở đi mở lại

/** Mở sẵn 1 Reels chưa có tab (hoặc tab đã cũ). Mỗi lần rảnh chỉ mở 1 tab để không giữ chân việc mới quá lâu. */
async function warmOneReel() {
    const url = warmUrls.find((u) => isFacebookUrl(u) && !warmFailed.has(u) && !freshTab(reelTabs.get(u)));
    if (!url) return;
    let page = null;
    try {
        page = await openReel(await getContext(), url);
        if (await detectBlock(page)) throw new Error('Facebook chặn / yêu cầu đăng nhập');
        await findComposer(page);
        log(`Đã mở sẵn tab Reels ${url}`);
    } catch (e) {
        log('Không mở sẵn được tab Reels:', String(e.message || e).slice(0, 150));
        warmFailed.add(url);
        if (page) { forgetReelTab(url, page); page.close().catch(() => {}); }
    }
}

/**
 * Đăng 1 lô. Trả { result, error, timings } theo API report: posted | failed | uncertain | blocked | dry_run.
 * timings: mili giây từng bước (open, composer, type, confirm) để admin xem chậm ở đâu.
 * Đăng xong trả thêm shotLater: chụp ảnh sau khi đã báo máy chủ (không làm user chờ thêm).
 */
async function postBatch(context, job, timings = {}) {
    if (!isFacebookUrl(job.reel_url)) {
        return { result: 'failed', error: 'Link Reels không phải Facebook, bot không xử lý.' };
    }

    let page = null;
    let submitted = false;
    let keepTab = false;
    let t = Date.now();
    const lap = (step) => { const now = Date.now(); timings[step] = now - t; t = now; };
    try {
        page = await openReel(context, job.reel_url, timings);
        lap('open');

        let block = await detectBlock(page);
        if (block) return { result: 'blocked', error: block };

        const box = await findComposer(page);
        const identity = await composerIdentity(box);
        if (!cfg.skipPageCheck && active.page && !norm(identity).includes(norm(active.page))) {
            await shot(page, 'not-page');
            return { result: 'failed', error: `Ô bình luận không đứng tên Page "${active.page}" (bot thấy: "${identity.replace(/\s+/g, ' ').slice(0, 90)}"). Kiểm tra tên Page hoặc bấm "Mở trình duyệt để đăng nhập" rồi chuyển sang Page.` };
        }

        // Facebook rút gọn link dài ("s.shopee.vn/an_redir…") nên kiểm tra theo cả phần đường dẫn của link
        // (bỏ query) lẫn tên sản phẩm; chỉ cần 1 trong 2 xuất hiện thêm.
        const urlNeedle = (job.verify_text || '').split('?')[0].split('/').filter(Boolean).pop() || '';
        const needles = [urlNeedle, (job.verify_name || '').trim()].filter((n) => n.length >= 4);
        const before = new Map();
        for (const n of needles) before.set(n, await countText(page, n));
        const appeared = async () => {
            for (const n of needles) if (await countText(page, n) > before.get(n)) return true;
            return false;
        };
        lap('composer');

        await typeMessage(page, box, job.message);
        await sleep(rand(500, 1000));
        lap('type');

        if (DRY) {
            const file = await shot(page, 'dry-run');
            await page.keyboard.press('Control+A');
            await page.keyboard.press('Backspace');
            log('Chạy thử: đã gõ nhưng KHÔNG gửi. Ảnh:', file);
            keepTab = true;
            return { result: 'dry_run', error: null };
        }

        await page.keyboard.press('Enter');
        submitted = true;

        // Xác nhận: link đầu tiên phải xuất hiện thêm trên trang trong ~25 giây (kiểm tra mỗi 0,5 giây).
        for (let i = 0; i < 50; i++) {
            await sleep(500);
            block = await detectBlock(page);
            if (block) return { result: 'uncertain', error: block };
            // Comment phải hiện ra VÀ hết trạng thái "Posting..." (Facebook đã nhận) mới tính là đã đăng.
            const shown = needles.length > 0 && await appeared();
            // appear: từ lúc bấm gửi đến khi comment hiện trên trang (phần còn lại của confirm = Facebook đang "Posting...").
            if (shown && timings.appear === undefined) timings.appear = Date.now() - t;
            if (shown && !(await stillPosting(page))) {
                lap('confirm');
                keepTab = true;
                const posted = page;
                return { result: 'posted', error: null, timings, shotLater: () => shot(posted, 'posted') };
            }
        }
        const file = await shot(page, 'uncertain');
        return { result: 'uncertain', error: `Đã bấm gửi nhưng không thấy comment hiện ra (ảnh ${file}).` };
    } catch (e) {
        if (page) await shot(page, 'error');
        return { result: submitted ? 'uncertain' : 'failed', error: String(e.message || e).slice(0, 400) };
    } finally {
        // Đăng xong: giữ tab cho lần sau. Lỗi / không chắc / bị chặn: bỏ tab, đóng sau vài giây nhưng KHÔNG chờ
        // (kết quả được báo về máy chủ ngay, giờ "đã đăng" khớp lúc user thấy comment).
        if (page && !keepTab) {
            forgetReelTab(job.reel_url, page);
            setTimeout(() => { page.close().catch(() => {}); }, rand(2000, 4000));
        }
    }
}

async function login() {
    const context = await launch();
    const page = context.pages()[0] || await context.newPage();
    await page.goto('https://www.facebook.com/');
    log('Đăng nhập tài khoản quản lý Page, rồi bấm ảnh đại diện → chuyển sang Page', cfg.pageName || '(FB_PAGE_NAME)');
    log('Xong thì ĐÓNG cửa sổ trình duyệt; phiên đăng nhập được lưu ở', cfg.profile);
    await new Promise((r) => context.on('close', r));
}

// Trình duyệt chỉ mở khi cần đăng; admin đổi hồ sơ / đóng cửa sổ thì lần đăng sau tự mở lại.
let ctx = null;

async function getContext() {
    if (!ctx) {
        const created = await launch();
        created.on('close', () => { if (ctx === created) { ctx = null; reelTabs.clear(); } });
        ctx = created;
    }
    return ctx;
}

async function closeContext() {
    const current = ctx;
    ctx = null;
    reelTabs.clear();
    if (current) await current.close().catch(() => {});
}

const heartbeat = () => ({ page: active.page, profile: active.profile });

/** Áp dụng Page / hồ sơ admin cấu hình trên web (chỉ gọi giữa 2 lần đăng). */
async function applyConfig(config) {
    if (!config) return;
    const page = String(config.page_name || '').trim() || cfg.pageName;
    const profile = PROFILE_RE.test(config.profile || '') ? config.profile : DEFAULT_PROFILE;
    if (profile !== active.profile) {
        log(`Đổi hồ sơ trình duyệt: ${active.profile} → ${profile}`);
        await closeContext();
    }
    if (page !== active.page) log(`Đổi Page: "${active.page}" → "${page}"`);
    active.page = page;
    active.profile = profile;

    warmUrls = Array.isArray(config.reel_urls) ? config.reel_urls.slice(0, MAX_REEL_TABS) : [];

    const poll = Math.max(2, Math.min(60, Number(config.poll_seconds) || 15));
    if (poll !== active.poll) log(`Đổi nhịp quét hàng chờ: ${active.poll} → ${poll} giây`);
    active.poll = poll;
}

const ack = (id, status, message) => api('command', { id, status, message: String(message ?? '').slice(0, 280) }).catch((e) => log('Không báo được tiến độ lệnh:', e.message));

/** Lệnh "Mở trình duyệt để đăng nhập": mở hồ sơ hiện tại tại facebook.com, chờ admin đăng nhập/chuyển Page rồi đóng cửa sổ. */
async function webLogin(cmd) {
    await closeContext();
    let browser;
    try {
        browser = await launch();
    } catch (e) {
        await ack(cmd.id, 'failed', `Không mở được trình duyệt: ${String(e.message || e).slice(0, 150)}`);
        return;
    }
    let closed = false;
    browser.on('close', () => { closed = true; });
    const page = browser.pages()[0] || await browser.newPage();
    await page.goto('https://www.facebook.com/', { waitUntil: 'domcontentloaded' }).catch(() => {});
    log(`Đã mở trình duyệt (hồ sơ "${active.profile}"): đăng nhập, chuyển sang Page "${active.page}" rồi ĐÓNG cửa sổ.`);
    await ack(cmd.id, 'running', `Đã mở trình duyệt (hồ sơ "${active.profile}") trên máy chạy bot. Đăng nhập, chuyển sang Page "${active.page}" rồi ĐÓNG cửa sổ.`);

    const deadline = Date.now() + 15 * 60 * 1000;
    let lastPing = Date.now();
    while (!closed && Date.now() < deadline) {
        await sleep(3000);
        // Vẫn báo "đang kết nối" trong lúc chờ.
        if (Date.now() - lastPing > 20000) { lastPing = Date.now(); await api('ping', heartbeat()).catch(() => {}); }
    }
    if (!closed) {
        await browser.close().catch(() => {});
        await ack(cmd.id, 'failed', 'Quá 15 phút chưa đóng cửa sổ, bot đã đóng trình duyệt. Hãy gửi lại lệnh nếu chưa đăng nhập xong.');
        return;
    }
    log('Đã đóng cửa sổ đăng nhập, phiên được lưu.');
    await ack(cmd.id, 'done', 'Đã lưu phiên đăng nhập. Bot sẵn sàng đăng.');
}

async function handleCommand(cmd) {
    log(`Nhận lệnh từ web: ${cmd.type}`);
    if (cmd.type === 'login') return webLogin(cmd);

    if (cmd.type === 'test_comment') {
        // Đăng 1 comment thử (do admin nhập) lên 1 Reels trong Kho; dùng đủ các bước an toàn như đăng thật (đúng Page, phát hiện chặn, xác nhận).
        const { reel_url: reelUrl, text } = cmd.payload || {};
        if (!reelUrl || !text) { await ack(cmd.id, 'failed', 'Lệnh thiếu Reels hoặc nội dung.'); return; }
        await ack(cmd.id, 'running', `Đang đăng comment thử "${String(text).slice(0, 40)}"…`);
        const { shotLater, ...outcome } = await postBatch(await getContext(), { reel_url: reelUrl, message: String(text), verify_text: '', verify_name: String(text).slice(0, 25) });
        if (shotLater) await shotLater();
        log(`Comment thử: ${outcome.result}${outcome.error ? ' - ' + outcome.error : ''}`);
        await ack(cmd.id, outcome.result === 'posted' ? 'done' : 'failed',
            outcome.result === 'posted' ? `Đã đăng comment thử lên Reels dưới tên Page "${active.page}".` : `${outcome.result}: ${outcome.error || 'không đăng được'}`);
        return;
    }

    if (cmd.type === 'restart') {
        if (process.env.REEL_BOT_SUPERVISED !== '1') {
            await ack(cmd.id, 'failed', 'Bot không chạy bằng "npm start" (hoặc start-bot.bat) nên không tự chạy lại được. Hãy tắt rồi mở lại bot.');
            return;
        }
        await ack(cmd.id, 'done', 'Bot đang khởi động lại…');
        await closeContext();
        process.exit(RESTART_EXIT_CODE); // supervisor.mjs chạy lại bot
    }
}

async function run() {
    if (!cfg.base || !cfg.token) throw new Error('Thiếu HOANTIEN_URL hoặc REEL_BOT_TOKEN trong .env');
    const ping = await api('ping', heartbeat());
    await applyConfig(ping.config);
    log(`Kết nối ${cfg.base} OK, chế độ: ${ping.mode}, Page: "${active.page || '(chưa đặt)'}", hồ sơ: ${active.profile}${DRY ? ' (CHẠY THỬ)' : ''}`);

    process.on('SIGINT', async () => { log('Dừng bot.'); await closeContext(); process.exit(0); });

    let lastReason = null;
    for (;;) {
        let wait = 15;
        try {
            const job = await api('next', { dry_run: DRY, ...heartbeat() });
            await applyConfig(job.config);
            if (job.action === 'post') {
                log(`Đăng ${job.ids.length} sản phẩm lên ${job.reel_url}`);
                const started = Date.now();
                const hadBrowser = ctx !== null;
                const context = await getContext();
                const timings = hadBrowser ? {} : { browser: Date.now() - started };
                const { shotLater, ...outcome } = await postBatch(context, job, timings);
                const reply = await api('report', { ids: job.ids, ...outcome });
                log(`Kết quả: ${outcome.result}${outcome.error ? ' - ' + outcome.error : ''}`);
                if (outcome.timings) log('Thời gian (ms):', JSON.stringify(outcome.timings));
                if (shotLater) await shotLater();
                if (!DRY && (['blocked', 'uncertain'].includes(outcome.result) || reply.mode !== 'auto')) {
                    // Bot vẫn chạy và hỏi việc (máy chủ trả "đang đăng tay"), admin kiểm tra rồi bật lại trên web.
                    log('Máy chủ đã chuyển về đăng tay. Hãy kiểm tra trên trang Hàng chờ Reels / Cấu hình Bot.');
                }
                if (ONCE) break;
                // Nhịp giữa 2 comment do máy chủ quyết định (hỏi lại ngay, máy chủ trả "wait" nếu chưa đủ).
                wait = 2;
            } else {
                if (job.command && !DRY) {
                    await handleCommand(job.command);
                    wait = 2;
                } else {
                    if (job.reason !== lastReason) log(job.reason || job.action);
                    lastReason = job.reason;
                    wait = Number(job.retry_after) || 15;
                    if (!DRY) await warmOneReel();
                }
                if (ONCE) break;
            }
        } catch (e) {
            log('Lỗi:', e.message);
            if (e.fatal) break;
            wait = 20;
        }
        // Hỏi lại nhiều nhất sau "nhịp quét" admin đặt (để máy chủ biết bot còn kết nối), cộng ngẫu nhiên vài giây.
        const jitter = Math.min(3, Math.round(active.poll * 0.2));
        await sleep((Math.min(wait, active.poll) + rand(0, jitter + 1)) * 1000);
    }
    await closeContext();
}

(command === 'login' ? login() : run()).catch((e) => { console.error(e.message || e); process.exit(1); });
