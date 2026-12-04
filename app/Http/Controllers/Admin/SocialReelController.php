<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SocialReel;
use App\Models\Setting;
use App\Models\SocialReelComment;
use App\Rules\HttpUrl;
use App\Services\Social\MetaConfig;
use App\Services\Social\MetaGraphClient;
use App\Services\Social\MetaTokenExchanger;
use App\Services\Social\ReelAccounts;
use App\Services\Social\ReelBotService;
use App\Services\Social\ReelCommentService;
use App\Services\UiVersionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Kho Reels: admin nhập tay link Reels của Page Facebook / Instagram Professional HoanTien.
 * Mỗi Reels phải xác minh qua Meta API (thuộc tài khoản đã kết nối) trước khi được dùng.
 */
class SocialReelController extends Controller
{
    /** Số link tối đa mỗi lần nhập hàng loạt (mỗi link gọi Meta API một lần để xác minh). */
    public const BULK_MAX = 30;

    private const SCAN_SESSION_KEY = 'reel_scan';

    public function index(MetaGraphClient $meta, MetaConfig $config, ReelAccounts $accounts): View
    {
        $comments = SocialReelComment::query()->with(['reel', 'user', 'linkRequest'])->latest('id')->limit(100)->get();
        $reels = $accounts->reels()->orderByDesc('id')->get();

        return view('admin.social-reels.index', [
            // Kho Reels của Affiliate ID đang chạy.
            'reels' => $reels,
            'reelStats' => $this->reelStats($reels, app(ReelCommentService::class)),
            'comments' => $comments,
            'waitStats' => $this->waitStats($comments),
            'botPage' => app(ReelBotService::class)->pageName(),
            'pickMode' => app(ReelCommentService::class)->pickMode(),
            'pickMax' => app(ReelCommentService::class)->pickMax(),
            // Quota đang áp dụng (cộng phần nâng tạm khi kho hết quota) và lúc nâng.
            'quotaMax' => app(ReelCommentService::class)->quotaMax(),
            'rescueSince' => app(\App\Services\Social\ReelQuotaRescue::class)->since(),
            'quotaUsed' => app(ReelCommentService::class)->quotaUsed(),
            'enabled' => $config->enabled(),
            'multipliers' => [
                SocialReel::FACEBOOK => (string) $accounts->get(Setting::REEL_MULTIPLIER_FACEBOOK),
                SocialReel::INSTAGRAM => (string) $accounts->get(Setting::REEL_MULTIPLIER_INSTAGRAM),
            ],
            'maxRates' => [
                SocialReel::FACEBOOK => (string) $accounts->get(Setting::REEL_MAX_RATE_FACEBOOK),
                SocialReel::INSTAGRAM => (string) $accounts->get(Setting::REEL_MAX_RATE_INSTAGRAM),
            ],
            'config' => $config,
            'canEditApi' => (bool) auth()->user()?->hasRole('Admin'),
            'scan' => session(self::SCAN_SESSION_KEY),
            'configured' => [
                SocialReel::FACEBOOK => $meta->configured(SocialReel::FACEBOOK),
                SocialReel::INSTAGRAM => $meta->configured(SocialReel::INSTAGRAM),
            ],
        ]);
    }

    /**
     * Thống kê đầu trang Kho Reels (kho của Affiliate ID đang chạy):
     * - available: số Reels dùng được (bật, đã xác minh) còn quota; free: tổng số comment còn trống = Σ(quota − đã dùng);
     * - periods: số comment khách (không tính comment thử/lỗi — giống cách đếm quota) hôm nay / tuần này / tháng này,
     *   so với CÙNG KỲ trước (hôm qua tới cùng giờ, tuần trước tới cùng thứ-giờ, tháng trước tới cùng ngày-giờ) cho công bằng.
     *
     * @return array{available: int, free: int, quota: int, periods: list<array{label: string, prevLabel: string, count: int, reels: int, prev: int, prevFull: int}>}
     */
    private function reelStats(\Illuminate\Support\Collection $reels, ReelCommentService $service): array
    {
        $quota = $service->quotaMax();
        $used = $service->quotaUsed($reels->pluck('id')->all());
        $usable = $reels->filter(fn (SocialReel $r) => $r->is_active && $r->verified_at !== null && $r->media_id !== null);
        $open = $usable->filter(fn (SocialReel $r) => ($used[$r->id] ?? 0) < $quota);

        $count = function ($from, $to) use ($reels) {
            $row = SocialReelComment::query()
                ->where('is_test', false)
                ->where('status', '!=', SocialReelComment::FAILED)
                ->whereIn('social_reel_id', $reels->pluck('id'))
                ->where('created_at', '>=', $from)->where('created_at', '<', $to)
                ->selectRaw('COUNT(*) as c, COUNT(DISTINCT social_reel_id) as r')
                ->first();

            return [(int) ($row->c ?? 0), (int) ($row->r ?? 0)];
        };

        $now = now();
        $periods = [];
        foreach ([
            ['Hôm nay', 'hôm qua', $now->copy()->startOfDay(), $now->copy()->subDay()->startOfDay()],
            ['Tuần này', 'tuần trước', $now->copy()->startOfWeek(), $now->copy()->subWeek()->startOfWeek()],
            ['Tháng này', 'tháng trước', $now->copy()->startOfMonth(), $now->copy()->subMonthNoOverflow()->startOfMonth()],
        ] as [$label, $prevLabel, $start, $prevStart]) {
            [$c, $r] = $count($start, $now->copy()->addSecond());
            // Cùng kỳ: kỳ trước tính tới đúng khoảng thời gian đã trôi qua của kỳ này (không vượt quá hết kỳ trước).
            $prevNow = min($prevStart->copy()->addSeconds((int) $start->diffInSeconds($now)), $start);
            [$p] = $count($prevStart, $prevNow);
            [$pFull] = $count($prevStart, $start);
            $periods[] = ['label' => $label, 'prevLabel' => $prevLabel, 'count' => $c, 'reels' => $r, 'prev' => $p, 'prevFull' => $pFull];
        }

        return [
            'available' => $open->count(),
            'usable' => $usable->count(),
            'free' => (int) $open->sum(fn (SocialReel $r) => $quota - ($used[$r->id] ?? 0)),
            'quota' => $quota,
            'periods' => $periods,
        ];
    }

    /**
     * Thời gian user chờ: từ lúc bấm "Mua ngay" (tạo comment) tới lúc comment hiện trên Reels (published_at,
     * bot báo ngay khi thấy comment). Chỉ tính comment thật đã đăng.
     *
     * @return array{count: int, latest: int, median: int, p90: int, max: int}|null
     */
    private function waitStats(\Illuminate\Support\Collection $comments): ?array
    {
        $waits = $comments
            ->filter(fn (SocialReelComment $c) => $c->waitSeconds() !== null)
            ->map(fn (SocialReelComment $c) => $c->waitSeconds())
            ->values();

        if ($waits->isEmpty()) {
            return null;
        }

        $sorted = $waits->sort()->values();
        $n = $sorted->count();

        return [
            'count' => $n,
            'latest' => $waits->first(),
            'median' => $sorted[intdiv($n, 2)],
            'p90' => $sorted[min($n - 1, (int) floor($n * 0.9))],
            'max' => $sorted->last(),
        ];
    }

    /** Hàng chờ comment: link user bấm "Mua ngay" qua Reels, gộp theo Reels để admin dán 1 lần bằng Page. */
    public function queue(ReelCommentService $service, ReelBotService $bot): View
    {
        return view('admin.social-reels.queue', [
            'batches' => $service->queueBatches(),
            'stats' => $service->queueStats(),
            'inProgress' => $service->inProgress(),
            'bot' => $bot,
            'botState' => $bot->state(),
            'botLog' => $bot->todayLog(),
            'apiPage' => app(MetaConfig::class)->tokenInfo()['page_name'] ?? null,
            'testReels' => app(ReelAccounts::class)->reels()->usable()->where('platform', SocialReel::FACEBOOK)->orderByDesc('id')->get(['id', 'title', 'permalink']),
            'canEditBot' => (bool) auth()->user()?->hasRole('Admin'),
            'template' => $service->template(),
            'templatePreview' => $service->renderBatch([
                ['name' => 'Nồi chiên không dầu 5L', 'link' => 'https://s.shopee.vn/vidu1'],
                ['name' => 'Áo thun cotton nam', 'link' => 'https://s.shopee.vn/vidu2'],
            ]),
        ]);
    }

    /** Số link đang chờ, cho cảnh báo trên màn hình admin (gọi định kỳ). Bot đang tự đăng thì không cần báo. */
    public function queueStatus(ReelCommentService $service, ReelBotService $bot): JsonResponse
    {
        // Trang hàng chờ đang mở: đánh thức lại tiến trình API nếu bị ngắt (worker khởi động lại...). Job unique nên không trùng.
        ReelBotService::kickApi();

        return response()->json($service->queueStats() + ['auto' => $bot->auto(), 'bot' => $bot->status()]);
    }

    /** Chuyển chế độ đăng tay / bot tự đăng và nhịp đăng. Chỉ Admin. */
    public function updateBot(Request $request, ReelBotService $bot, MetaGraphClient $meta): RedirectResponse
    {
        $validated = $request->validate([
            'mode' => ['required', Rule::in(ReelBotService::MODES)],
            'interval' => ['required', 'integer', 'min:'.ReelBotService::MIN_INTERVAL, 'max:'.ReelBotService::MAX_INTERVAL],
            'daily_cap' => ['required', 'integer', 'min:1', 'max:200'],
            'poll' => ['nullable', 'integer', 'min:'.ReelBotService::MIN_POLL, 'max:'.ReelBotService::MAX_POLL],
        ], [
            'interval.min' => 'Nhịp tối thiểu '.ReelBotService::MIN_INTERVAL.' giây.',
            'poll.min' => 'Bot quét hàng chờ tối thiểu '.ReelBotService::MIN_POLL.' giây một lần.',
            'poll.max' => 'Bot quét hàng chờ tối đa '.ReelBotService::MAX_POLL.' giây một lần.',
        ]);

        if ($validated['mode'] === ReelBotService::AUTO && ! $bot->hasToken()) {
            return back()->with('error', 'Chưa có mã bot: bấm "Tạo mã bot" và cài vào tools/reel-bot trước.');
        }

        if ($validated['mode'] === ReelBotService::API) {
            if (! $meta->configured(\App\Models\SocialReel::FACEBOOK)) {
                return back()->with('error', 'Chưa kết nối API Facebook: vào Kho Reels > API Facebook / Instagram để lấy token Page trước.');
            }
            if (! \App\Support\LinkEnrichment::viaQueue()) {
                return back()->with('error', 'Chế độ API cần worker queue chạy nền (LINK_ENRICH_VIA_QUEUE=true) nhưng hiện đang tắt.');
            }
        }

        $bot->configure(
            $validated['mode'],
            (int) $validated['interval'],
            (int) $validated['daily_cap'],
            isset($validated['poll']) ? (int) $validated['poll'] : null,
        );

        return redirect()->route('admin.social-reels.queue')->with('success', match ($validated['mode']) {
            ReelBotService::AUTO => 'Đã bật bot tự đăng.',
            ReelBotService::API => 'Đã bật đăng qua API Facebook: máy chủ tự đăng hàng chờ theo nhịp đã đặt.',
            default => 'Đã chuyển về đăng tay.',
        });
    }

    /** Mẫu câu comment Reels (bot và API dùng chung): tiêu đề, dòng mỗi sản phẩm (bắt buộc có {link}), chân. Chỉ Admin. */
    public function updateTemplate(Request $request, ReelCommentService $service): RedirectResponse
    {
        if ($request->boolean('reset')) {
            $service->resetTemplate();

            return redirect()->route('admin.social-reels.queue')->with('success', 'Đã quay về mẫu câu mặc định.');
        }

        $max = ReelCommentService::TEMPLATE_MAX;
        $validated = $request->validate([
            'header' => ['nullable', 'string', 'max:'.$max['header']],
            'item' => ['required', 'string', 'max:'.$max['item'], 'regex:/\{link\}/'],
            'footer' => ['nullable', 'string', 'max:'.$max['footer']],
        ], [
            'item.regex' => 'Mẫu dòng sản phẩm phải có {link} để chèn link hoàn tiền.',
        ], ['header' => 'tiêu đề', 'item' => 'mẫu dòng sản phẩm', 'footer' => 'chân comment']);

        $service->configureTemplate($validated['header'] ?? '', $validated['item'], $validated['footer'] ?? '');

        return redirect()->route('admin.social-reels.queue')->with('success', 'Đã lưu mẫu câu comment. Bot và API dùng mẫu mới từ lô kế tiếp.');
    }

    /** Cách chọn Reels cho mỗi link (cân bằng / ngẫu nhiên / lần lượt) và hạn mức link mỗi Reels. Chỉ Admin. */
    public function updatePick(Request $request, ReelCommentService $service): RedirectResponse
    {
        $validated = $request->validate([
            'mode' => ['required', Rule::in(ReelCommentService::PICK_MODES)],
            'max' => ['required', 'integer', 'min:1', 'max:'.ReelCommentService::MAX_PICK_MAX],
        ], [
            'max.min' => 'Mỗi Reels tối thiểu 1 comment.',
            'max.max' => 'Mỗi Reels tối đa '.ReelCommentService::MAX_PICK_MAX.' comment.',
        ]);

        $service->configurePick($validated['mode'], (int) $validated['max']);

        return redirect()->route('admin.social-reels.index')->with('success', 'Đã lưu cách chọn Reels.');
    }

    /** Page (tên đối chiếu với ô bình luận) và hồ sơ trình duyệt bot dùng. Bot tự áp dụng ở lần hỏi việc kế tiếp. Chỉ Admin. */
    public function updateBotTarget(Request $request, ReelBotService $bot): RedirectResponse
    {
        $validated = $request->validate([
            'page_name' => ['required', 'string', 'max:100', 'regex:/^[^\r\n\t]+$/u'],
            'profile' => ['required', 'string', 'regex:'.ReelBotService::PROFILE_PATTERN],
        ], [
            'page_name.regex' => 'Tên Page không được có xuống dòng.',
            'profile.regex' => 'Tên hồ sơ chỉ gồm chữ thường, số, gạch ngang/dưới (tối đa 30 ký tự).',
        ]);

        $changed = $bot->pageName() !== trim($validated['page_name']) || $bot->profile() !== $validated['profile'];
        $bot->setTarget($validated['page_name'], $validated['profile']);

        return redirect()->route('admin.social-reels.queue')->with('success', $changed
            ? 'Đã lưu. Bot tự áp dụng trong khoảng 20 giây; hồ sơ mới chưa đăng nhập thì bấm "Mở trình duyệt để đăng nhập".'
            : 'Cấu hình không thay đổi.');
    }

    /** Gửi lệnh cho bot đang chạy: mở trình duyệt để đăng nhập / chuyển Page, hoặc chạy lại bot. Chỉ Admin. */
    public function botCommand(Request $request, ReelBotService $bot): RedirectResponse
    {
        $type = $request->validate(['type' => ['required', Rule::in(ReelBotService::COMMANDS)]])['type'];
        $payload = [];

        if ($type === 'test_comment') {
            $data = $request->validate([
                'reel_id' => ['required', 'integer'],
                'text' => ['required', 'string', 'max:200', 'regex:/^[^\r\n]+$/u'],
            ], ['text.regex' => 'Nội dung comment thử chỉ một dòng.']);

            // Chỉ Reels đang dùng được trong Kho của ID đang chạy (không nhận link tuỳ ý).
            $reel = app(ReelAccounts::class)->reels()->usable()->where('platform', SocialReel::FACEBOOK)->find($data['reel_id']);
            if ($reel === null) {
                return back()->with('error', 'Reels không có trong Kho hoặc đang tạm dừng.');
            }

            $payload = ['reel_url' => $reel->permalink, 'text' => trim($data['text'])];
        }

        if (! $bot->requestCommand($type, $payload)) {
            return back()->with('error', 'Lệnh trước chưa xong. Đợi bot xử lý (hoặc sau 10 phút) rồi gửi lại.');
        }

        return redirect()->route('admin.social-reels.queue')->with('success', match ($type) {
            'login' => 'Đã gửi lệnh. Bot sẽ mở trình duyệt trên máy chạy bot trong khoảng 20 giây.',
            'test_comment' => 'Đã gửi lệnh. Bot sẽ đăng comment thử lên Reels trong khoảng 20 giây.',
            default => 'Đã gửi lệnh chạy lại bot. Bot sẽ khởi động lại trong khoảng 20 giây.',
        });
    }

    /** Tạo mã bot mới (mã cũ hết hiệu lực). Mã chỉ hiện một lần. Chỉ Admin. */
    public function botToken(ReelBotService $bot): RedirectResponse
    {
        return redirect()->route('admin.social-reels.queue')
            ->with('success', 'Đã tạo mã bot mới. Chép vào REEL_BOT_TOKEN trong tools/reel-bot/.env (mã chỉ hiện 1 lần).')
            ->with('bot_token', $bot->generateToken());
    }

    /** Admin kiểm tra Reels thấy CHƯA đăng: đưa lô bot làm dở về hàng chờ. */
    public function requeue(Request $request, ReelCommentService $service): RedirectResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:100'],
            'ids.*' => ['integer', 'min:1'],
        ]);

        $count = $service->requeue(array_map('intval', $validated['ids']));

        return redirect()->route('admin.social-reels.queue')->with('success', "Đã đưa $count link về hàng chờ.");
    }

    public function markPosted(Request $request, ReelCommentService $service): RedirectResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:100'],
            'ids.*' => ['integer', 'min:1'],
        ]);

        $count = $service->markPosted(array_map('intval', $validated['ids']));

        return redirect()->route('admin.social-reels.queue')->with(
            $count > 0 ? 'success' : 'error',
            $count > 0 ? "Đã đánh dấu đã đăng $count link." : 'Các link này đã được đánh dấu trước đó.',
        );
    }

    /** Lưu hệ số khuyến mãi (gấp X lần tỉ lệ Shopee) để giao diện 2 tính số tiền hoàn ước tính. Để trống = chưa có khuyến mãi. */
    public function updatePromo(Request $request, ReelAccounts $accounts): RedirectResponse
    {
        $rules = ['nullable', 'string', 'regex:/^\d{1,2}([.,]\d{1,2})?$/'];
        $validated = $request->validate([
            'multiplier_facebook' => $rules,
            'multiplier_instagram' => $rules,
            'max_rate_facebook' => $rules,
            'max_rate_instagram' => $rules,
        ], [
            'multiplier_facebook.regex' => 'Hệ số Facebook không hợp lệ (VD 1,2).',
            'multiplier_instagram.regex' => 'Hệ số Instagram không hợp lệ (VD 1,2).',
            'max_rate_facebook.regex' => 'Trần % Facebook không hợp lệ (VD 7,5).',
            'max_rate_instagram.regex' => 'Trần % Instagram không hợp lệ (VD 7,5).',
        ]);

        foreach ([
            Setting::REEL_MULTIPLIER_FACEBOOK => 'multiplier_facebook',
            Setting::REEL_MULTIPLIER_INSTAGRAM => 'multiplier_instagram',
            Setting::REEL_MAX_RATE_FACEBOOK => 'max_rate_facebook',
            Setting::REEL_MAX_RATE_INSTAGRAM => 'max_rate_instagram',
        ] as $key => $field) {
            // Trần % chỉ lưu khi có gửi ô đó (form cũ / test chỉ gửi hệ số thì giữ nguyên trần).
            if (str_starts_with($field, 'max_rate_') && ! $request->has($field)) {
                continue;
            }
            $value = str_replace(',', '.', trim((string) ($validated[$field] ?? '')));
            $accounts->set($key, (float) $value > 0 ? $value : '');
        }

        return redirect()->route('admin.social-reels.index')->with('success', 'Đã lưu khuyến mãi Facebook/Instagram cho Affiliate ID đang chạy.');
    }

    /**
     * Chuyển Affiliate ID chạy Reels: link Facebook/Instagram tạo từ giờ mang ID này; Kho Reels, Page + hồ sơ bot,
     * hệ số khuyến mãi và token API chuyển sang bộ của ID này. Comment đang chờ vẫn đăng lên Reels đã chọn. Chỉ Admin.
     */
    public function switchAccount(Request $request, ReelAccounts $accounts): RedirectResponse
    {
        $validated = $request->validate(['account_id' => ['required', 'integer']]);
        $account = $accounts->choices()->firstWhere('id', (int) $validated['account_id']);

        if ($account === null) {
            return back()->with('error', 'Affiliate ID không hợp lệ hoặc đang tắt.');
        }

        $accounts->switchTo($account);

        return back()->with('success', 'Đã chuyển Reels sang Affiliate ID "'.$account->name.'". Link Facebook/Instagram tạo từ giờ dùng ID này; bot tự đổi Page/hồ sơ trong vài giây.');
    }

    /** Lưu API Facebook / Instagram (chỉ Admin; token mã hoá, để trống = giữ nguyên). */
    public function updateSettings(Request $request, MetaConfig $config): RedirectResponse
    {
        $validated = $request->validate([
            'enabled' => ['required', 'in:0,1'],
            'page_id' => ['nullable', 'string', 'max:64', 'regex:/^\d*$/'],
            'page_token' => ['nullable', 'string', 'max:1000'],
            'ig_user_id' => ['nullable', 'string', 'max:64', 'regex:/^\d*$/'],
            'ig_token' => ['nullable', 'string', 'max:1000'],
            'clear_page_token' => ['nullable', 'in:0,1'],
            'clear_ig_token' => ['nullable', 'in:0,1'],
        ], [
            'page_id.regex' => 'Page ID chỉ gồm chữ số.',
            'ig_user_id.regex' => 'Instagram User ID chỉ gồm chữ số.',
        ]);

        $config->save([
            'enabled' => $validated['enabled'] === '1',
            'page_id' => $validated['page_id'] ?? '',
            'ig_user_id' => $validated['ig_user_id'] ?? '',
            'page_token' => $validated['page_token'] ?? null,
            'ig_token' => $validated['ig_token'] ?? null,
            'clear_page_token' => ($validated['clear_page_token'] ?? '0') === '1',
            'clear_ig_token' => ($validated['clear_ig_token'] ?? '0') === '1',
        ]);

        // Đổi tài khoản thì kết quả quét cũ và thông tin "kết nối nhanh" không còn đúng.
        session()->forget(self::SCAN_SESSION_KEY);
        if (filled($validated['page_token'] ?? null) || ($validated['clear_page_token'] ?? '0') === '1') {
            $config->recordTokenInfo(null);
        }

        return redirect()->route('admin.social-reels.index')->with('success', 'Đã lưu cấu hình API. Bấm "Quét Reels" để kiểm tra kết nối.');
    }

    /**
     * Kết nối nhanh: nhập token ngắn hạn (+ App ID/Secret lần đầu), hệ thống tự đổi sang token dài hạn,
     * lấy token Page không hết hạn và lưu lại. Chỉ Admin.
     */
    public function connect(Request $request, MetaConfig $config, MetaTokenExchanger $exchanger): RedirectResponse
    {
        $validated = $request->validate([
            'app_id' => ['nullable', 'string', 'max:64', 'regex:/^\d+$/'],
            'app_secret' => ['nullable', 'string', 'max:128'],
            'short_token' => ['required', 'string', 'max:1000'],
            'page_id' => ['nullable', 'string', 'max:64', 'regex:/^\d+$/'],
        ], [
            'app_id.regex' => 'App ID chỉ gồm chữ số.',
            'page_id.regex' => 'Page ID chỉ gồm chữ số.',
            'short_token.required' => 'Chưa nhập token ngắn hạn.',
        ], ['short_token' => 'token ngắn hạn']);

        $config->save([
            'app_id' => $validated['app_id'] ?? $config->appId(),
            'app_secret' => $validated['app_secret'] ?? null,
        ]);

        $result = $exchanger->connect($validated['short_token'], $validated['page_id'] ?? null);

        if ($result['ok']) {
            session()->forget(self::SCAN_SESSION_KEY);
        }

        return redirect()->route('admin.social-reels.index')->with($result['ok'] ? 'success' : 'error', $result['message']);
    }

    /** Quét Reels của Page/IG đã kết nối; chỉ giữ lại Reels CHƯA có trong kho. */
    public function scan(MetaGraphClient $meta): RedirectResponse
    {
        $known = SocialReel::query()->get(['platform', 'media_id', 'permalink']);
        $knownIds = $known->map(fn ($r) => $r->platform.':'.$r->media_id)->filter()->flip();
        $knownLinks = $known->pluck('permalink')->flip();

        $result = ['new' => [], 'skipped' => 0, 'errors' => [], 'scanned' => [], 'at' => now()->format('d/m H:i')];

        foreach (array_keys(SocialReel::PLATFORMS) as $platform) {
            if (! $meta->configured($platform)) {
                continue;
            }

            $list = $meta->listReels($platform);
            $result['scanned'][$platform] = count($list['items']);

            if (! $list['ok']) {
                $result['errors'][$platform] = $list['error'];
            }

            foreach ($list['items'] as $item) {
                if (isset($knownIds[$platform.':'.$item['media_id']]) || isset($knownLinks[$item['permalink']])) {
                    $result['skipped']++;

                    continue;
                }

                $result['new'][$platform.':'.$item['media_id']] = $item + ['platform' => $platform];
            }
        }

        if ($result['scanned'] === [] && $result['errors'] === []) {
            return redirect()->route('admin.social-reels.index')->with('error', 'Chưa cấu hình API Facebook/Instagram nên chưa quét được.');
        }

        session()->put(self::SCAN_SESSION_KEY, $result);

        return redirect()->route('admin.social-reels.index');
    }

    /** Nhập các Reels mới đã chọn từ kết quả quét gần nhất. */
    public function importScan(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['string', 'max:100'],
            'keywords' => ['nullable', 'string', 'max:500'],
        ], ['ids.required' => 'Chưa chọn Reels nào để nhập.']);

        $scan = session(self::SCAN_SESSION_KEY);
        if (! is_array($scan)) {
            return redirect()->route('admin.social-reels.index')->with('error', 'Kết quả quét đã hết hạn, hãy quét lại.');
        }

        $added = 0;
        $skipped = 0;

        foreach (array_unique($validated['ids']) as $id) {
            $item = $scan['new'][$id] ?? null;
            $exists = $item !== null && SocialReel::query()
                ->where(fn ($q) => $q->where('platform', $item['platform'])->where('media_id', $item['media_id'])
                    ->orWhere('permalink', $item['permalink']))
                ->exists();

            if ($item === null || $exists) {
                $skipped++;

                continue;
            }

            // Reels lấy từ chính Page/IG đã kết nối nên đánh dấu đã xác minh.
            SocialReel::create(app(ReelAccounts::class)->newReelAttributes() + [
                'platform' => $item['platform'],
                'media_id' => $item['media_id'],
                'permalink' => mb_substr($item['permalink'], 0, 500),
                'title' => $item['title'],
                'keywords' => filled($validated['keywords'] ?? null) ? $validated['keywords'] : null,
                'is_active' => true,
                'verified_at' => now(),
                'created_by' => $request->user()->id,
            ]);
            $added++;
        }

        session()->forget(self::SCAN_SESSION_KEY);

        return redirect()->route('admin.social-reels.index')
            ->with('success', "Đã nhập $added Reels mới".($skipped ? ", bỏ qua $skipped (đã có)." : '.'));
    }

    /** Comment thử lên một Reels trong kho (đăng thật, công khai). Chỉ Admin. */
    public function testComment(Request $request, SocialReel $reel, ReelCommentService $service): RedirectResponse
    {
        $validated = $request->validate([
            'link' => ['required', 'string', 'max:2048', new HttpUrl],
            'product_name' => ['nullable', 'string', 'max:200'],
        ], [], ['link' => 'link hoàn tiền']);

        $result = $service->postTest($reel, $validated['link'], $validated['product_name'] ?? null, $request->user()->id);

        return redirect()->route('admin.social-reels.index')->with(
            $result['ok'] ? 'success' : 'error',
            $result['ok']
                ? $result['message'].' Mã comment: '.$result['comment_id']
                : 'Comment thử thất bại: '.$result['message'],
        );
    }

    /** Sửa từ khoá của một Reels đã có trong kho (trống = Reels chung). Chỉ Admin. */
    public function updateKeywords(Request $request, SocialReel $reel): RedirectResponse
    {
        $validated = $request->validate(['keywords' => ['nullable', 'string', 'max:500']], [], ['keywords' => 'từ khoá']);

        // Chuẩn hoá: bỏ khoảng trắng thừa, bỏ từ khoá rỗng/trùng, giữ nguyên dấu để dễ đọc.
        $list = collect(explode(',', (string) ($validated['keywords'] ?? '')))
            ->map(fn ($k) => trim((string) preg_replace('/\s+/u', ' ', $k)))
            ->filter()
            ->unique(fn ($k) => mb_strtolower($k))
            ->values();

        $reel->update(['keywords' => $list->isEmpty() ? null : mb_substr($list->implode(', '), 0, 500)]);

        return redirect()->route('admin.social-reels.index')->with('success', $list->isEmpty()
            ? 'Đã chuyển Reels thành Reels chung (không có từ khoá).'
            : 'Đã lưu '.$list->count().' từ khoá cho Reels.');
    }

    /** Nút "Comment thử API Facebook": đăng một câu ngắn lên Reels đã chọn để kiểm tra token / quyền. Chỉ Admin. */
    public function apiTest(Request $request, ReelCommentService $service): RedirectResponse
    {
        $validated = $request->validate([
            'reel_id' => ['required', 'integer', Rule::exists('social_reels', 'id')->where('platform', SocialReel::FACEBOOK)],
            'text' => ['nullable', 'string', 'max:300'],
        ], [], ['reel_id' => 'Reels']);

        $result = $service->postApiTest(
            SocialReel::findOrFail($validated['reel_id']),
            filled($validated['text'] ?? null) ? $validated['text'] : 'inbox em nhé',
            $request->user()->id,
        );

        return redirect()->route('admin.social-reels.index')->with(
            $result['ok'] ? 'success' : 'error',
            $result['ok']
                ? '✅ API Facebook hoạt động: '.$result['message'].' Mã comment: '.$result['comment_id']
                : '❌ API Facebook chưa đăng được: '.$result['message'],
        );
    }

    public function store(Request $request, MetaGraphClient $meta): RedirectResponse
    {
        $validated = $request->validate([
            'platform' => ['required', Rule::in(array_keys(SocialReel::PLATFORMS))],
            'permalink' => ['required', 'string', 'max:500', new HttpUrl],
            'media_id' => [
                'nullable', 'string', 'max:64', 'regex:/^[0-9_]+$/',
                Rule::unique('social_reels', 'media_id')->where('platform', (string) $request->input('platform')),
            ],
            'title' => ['nullable', 'string', 'max:150'],
            'keywords' => ['nullable', 'string', 'max:500'],
        ], [], [
            'permalink' => 'link Reels',
            'media_id' => 'Media ID',
            'keywords' => 'từ khoá',
        ]);

        $reel = SocialReel::create($validated + app(ReelAccounts::class)->newReelAttributes() + [
            'is_active' => true,
            'created_by' => $request->user()->id,
        ]);

        return $this->runVerify($reel, $meta, 'Đã thêm Reels.');
    }

    /**
     * Nhập nhiều Reels một lần: mỗi dòng `link` hoặc `link | từ khoá`. Nền tảng nhận theo tên miền.
     * Dòng lỗi / trùng được bỏ qua và liệt kê lại cho admin, không chặn các dòng khác.
     */
    /**
     * iPhone copy nhiều link (Ghi chú/Zalo) đôi khi dán ra 1 chuỗi URL với xuống dòng bị mã hoá thành %0A,
     * hoặc các link dính liền nhau ⇒ tách lại thành mỗi dòng 1 link.
     */
    public static function normalizeLinkList(string $text): string
    {
        $text = preg_replace('/%0D%0A|%0A|%0D/i', "\n", $text);

        return preg_replace('~(?<!^)(?<!\n)(?=https?://)~i', "\n", $text);
    }

    public function bulkStore(Request $request, MetaGraphClient $meta): RedirectResponse
    {
        $validated = $request->validate([
            'links' => ['required', 'string', 'max:20000'],
            'keywords' => ['nullable', 'string', 'max:500'],
        ], [], [
            'links' => 'danh sách link',
            'keywords' => 'từ khoá chung',
        ]);

        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', self::normalizeLinkList($validated['links'])))));

        if (count($lines) > self::BULK_MAX) {
            return back()->withInput()->withErrors(['links' => 'Mỗi lần nhập tối đa '.self::BULK_MAX.' link.']);
        }

        $report = [];
        $seen = [];

        foreach ($lines as $line) {
            [$url, $keywords] = array_pad(array_map('trim', explode('|', $line, 2)), 2, '');
            $keywords = mb_substr($keywords !== '' ? $keywords : (string) ($validated['keywords'] ?? ''), 0, 500);
            $platform = self::platformOf($url);

            $error = match (true) {
                $platform === null => 'Không phải link Facebook/Instagram hợp lệ.',
                mb_strlen($url) > 500 => 'Link quá dài.',
                isset($seen[$url]) => 'Trùng dòng phía trên.',
                SocialReel::query()->where('permalink', $url)->exists() => 'Đã có trong kho.',
                default => null,
            };
            $seen[$url] = true;

            if ($error !== null) {
                $report[] = ['url' => $url, 'status' => 'skipped', 'message' => $error];

                continue;
            }

            $reel = SocialReel::create(app(ReelAccounts::class)->newReelAttributes() + [
                'platform' => $platform,
                'permalink' => $url,
                'keywords' => $keywords !== '' ? $keywords : null,
                'is_active' => true,
                'created_by' => $request->user()->id,
            ]);

            $verifyError = $this->verifyReel($reel, $meta);
            $report[] = $verifyError === null
                ? ['url' => $url, 'status' => 'verified', 'message' => 'Đã thêm, đã xác minh.']
                : ['url' => $url, 'status' => 'unverified', 'message' => 'Đã thêm, chưa xác minh: '.$verifyError];
        }

        $counts = array_count_values(array_column($report, 'status'));

        return redirect()->route('admin.social-reels.index')
            ->with('success', sprintf(
                'Nhập %d link: %d đã xác minh, %d chưa xác minh, %d bỏ qua.',
                count($report), $counts['verified'] ?? 0, $counts['unverified'] ?? 0, $counts['skipped'] ?? 0,
            ))
            ->with('bulk_report', $report);
    }

    public function verify(SocialReel $reel, MetaGraphClient $meta): RedirectResponse
    {
        return $this->runVerify($reel, $meta, 'Đã kiểm tra lại Reels.');
    }

    public static function platformOf(string $url): ?string
    {
        if (! filter_var($url, FILTER_VALIDATE_URL) || ! preg_match('#^https?://#i', $url)) {
            return null;
        }

        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return match (true) {
            $host === 'fb.watch' || $host === 'facebook.com' || str_ends_with($host, '.facebook.com') => SocialReel::FACEBOOK,
            $host === 'instagram.com' || str_ends_with($host, '.instagram.com') => SocialReel::INSTAGRAM,
            default => null,
        };
    }

    public function toggle(SocialReel $reel): RedirectResponse
    {
        $reel->update(['is_active' => ! $reel->is_active]);

        return redirect()->back()->with('success', $reel->is_active ? 'Đã bật Reels.' : 'Đã tạm dừng Reels.');
    }

    public function destroy(SocialReel $reel): RedirectResponse
    {
        $reel->delete();

        return redirect()->route('admin.social-reels.index')->with('success', 'Đã xoá Reels.');
    }

    private function runVerify(SocialReel $reel, MetaGraphClient $meta, string $done): RedirectResponse
    {
        $error = $this->verifyReel($reel, $meta);

        if ($error === null) {
            return redirect()->route('admin.social-reels.index')->with('success', $done.(app(ReelCommentService::class)->queueMode()
                ? ' Sẵn sàng sử dụng (chế độ hàng chờ không xác minh qua Meta API: hãy chắc Reels thuộc Page bot đang dùng).'
                : ' Đã xác minh, sẵn sàng sử dụng.'));
        }

        return redirect()->route('admin.social-reels.index')
            ->with('error', $done.' Chưa xác minh được: '.$error);
    }

    /** Xác minh qua Meta API và lưu kết quả vào Reels. Trả null nếu thành công, ngược lại là lý do lỗi. */
    private function verifyReel(SocialReel $reel, MetaGraphClient $meta): ?string
    {
        // Chế độ hàng chờ không gọi Meta API (app chưa Live nên API chỉ thấy Page cũ): admin tự chịu trách nhiệm Reels thuộc
        // Page bot đang dùng (bot vẫn chặn khi ô bình luận không đứng tên Page). Chỉ cần đọc được mã Reels từ link.
        $check = app(ReelCommentService::class)->queueMode()
            ? $this->localCheck($reel)
            : $meta->verify($reel->platform, $reel->permalink, $reel->media_id);

        $duplicate = $check['ok'] && SocialReel::query()
            ->where('platform', $reel->platform)
            ->where('media_id', $check['media_id'])
            ->whereKeyNot($reel->id)
            ->exists();

        if ($check['ok'] && ! $duplicate) {
            $reel->update(['media_id' => $check['media_id'], 'verified_at' => now(), 'verify_error' => null]);

            return null;
        }

        $reel->update([
            'verified_at' => null,
            'verify_error' => $duplicate ? 'Reels này đã có trong kho.' : $check['error'],
        ]);

        return $reel->verify_error;
    }

    /**
     * Kiểm tra cục bộ (không gọi API): lấy mã Reels từ Media ID đã nhập hoặc từ link.
     *
     * @return array{ok: bool, media_id: ?string, error: ?string}
     */
    private function localCheck(SocialReel $reel): array
    {
        $id = filled($reel->media_id)
            ? trim((string) $reel->media_id)
            : ($reel->platform === SocialReel::INSTAGRAM
                ? MetaGraphClient::instagramShortcodeFromUrl($reel->permalink)
                : MetaGraphClient::facebookIdFromUrl($reel->permalink));

        return $id !== null && $id !== ''
            ? ['ok' => true, 'media_id' => $id, 'error' => null]
            : ['ok' => false, 'media_id' => null, 'error' => 'Không đọc được mã Reels từ link. Hãy dùng link dạng facebook.com/reel/<số> hoặc nhập Media ID.'];
    }
}
