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
    await sleep(rand(500, 1200));
    const lines = message.split('\n');
    for (let i = 0; i < lines.length; i++) {
        if (lines[i]) await page.keyboard.insertText(lines[i]);
        // Shift+Enter xuống dòng; Enter sẽ gửi comment.
        if (i < lines.length - 1) await page.keyboard.press('Shift+Enter');
        await sleep(rand(150, 450));
    }
}

async function shot(page, name) {
    mkdirSync('shots', { recursive: true });
    const file = `shots/${new Date().toISOString().replace(/[:.]/g, '-')}-${name}.png`;
    await page.screenshot({ path: file }).catch(() => {});
    return file;
}

/** Đăng 1 lô. Trả { result, error } theo API report: posted | failed | uncertain | blocked | dry_run. */
async function postBatch(context, job) {
    const page = await context.newPage();
    let submitted = false;
    try {
        if (!/^https:\/\/(www\.|m\.|web\.)?facebook\.com\//i.test(job.reel_url) && !/^https:\/\/fb\.watch\//i.test(job.reel_url)) {
            return { result: 'failed', error: 'Link Reels không phải Facebook, bot không xử lý.' };
        }
        await page.goto(job.reel_url, { waitUntil: 'domcontentloaded', timeout: 45000 });
        await sleep(rand(4000, 8000));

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

        await typeMessage(page, box, job.message);
        await sleep(rand(1000, 2500));

        if (DRY) {
            const file = await shot(page, 'dry-run');
            await page.keyboard.press('Control+A');
            await page.keyboard.press('Backspace');
            log('Chạy thử: đã gõ nhưng KHÔNG gửi. Ảnh:', file);
            return { result: 'dry_run', error: null };
        }

        await page.keyboard.press('Enter');
        submitted = true;

        // Xác nhận: link đầu tiên phải xuất hiện thêm trên trang trong ~25 giây.
        for (let i = 0; i < 25; i++) {
            await sleep(1000);
            block = await detectBlock(page);
            if (block) return { result: 'uncertain', error: block };
            // Comment phải hiện ra VÀ hết trạng thái "Posting..." (Facebook đã nhận) mới tính là đã đăng.
            if (needles.length && await appeared() && !(await stillPosting(page))) {
                await shot(page, 'posted');
                return { result: 'posted', error: null };
            }
        }
        const file = await shot(page, 'uncertain');
        return { result: 'uncertain', error: `Đã bấm gửi nhưng không thấy comment hiện ra (ảnh ${file}).` };
    } catch (e) {
        await shot(page, 'error');
        return { result: submitted ? 'uncertain' : 'failed', error: String(e.message || e).slice(0, 400) };
    } finally {
        await sleep(rand(2000, 4000));
        await page.close().catch(() => {});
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
        created.on('close', () => { if (ctx === created) ctx = null; });
        ctx = created;
    }
    return ctx;
}

async function closeContext() {
    const current = ctx;
    ctx = null;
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

    const poll = Math.max(5, Math.min(60, Number(config.poll_seconds) || 15));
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
        const outcome = await postBatch(await getContext(), { reel_url: reelUrl, message: String(text), verify_text: '', verify_name: String(text).slice(0, 25) });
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
                const outcome = await postBatch(await getContext(), job);
                const reply = await api('report', { ids: job.ids, ...outcome });
                log(`Kết quả: ${outcome.result}${outcome.error ? ' - ' + outcome.error : ''}`);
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
