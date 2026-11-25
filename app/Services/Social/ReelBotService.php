<?php

namespace App\Services\Social;

use App\Models\Setting;
use App\Models\SocialReel;
use App\Models\SocialReelComment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Bot đăng tự động hàng chờ comment Reels (tools/reel-bot, Playwright chạy trên máy admin).
 *
 * - Hai chế độ: manual (admin đăng tay, mặc định) và auto (bot lấy việc qua API /api/reel-bot).
 * - Máy chủ quyết định nhịp đăng: cách nhau tối thiểu N phút, tối đa M comment/ngày.
 * - Bot gặp checkpoint/bị chặn, hoặc lỗi liên tiếp, hoặc không chắc đã đăng chưa: tự chuyển về manual
 *   để admin xử lý tay; không tự đăng lại (tránh comment trùng).
 */
class ReelBotService
{
    public const MANUAL = 'manual';

    public const AUTO = 'auto';

    /** Máy chủ tự đăng hàng chờ bằng Graph API (token Page trong Kho Reels), không cần bot / trình duyệt. */
    public const API = 'api';

    public const MODES = [self::MANUAL, self::AUTO, self::API];

    /** Lỗi Meta do token / quyền / app bị chặn: thử lại vô ích, dừng ngay. */
    private const API_AUTH_ERROR = '/\(code (190|200|10|102|368)\)/';

    private const MODE_KEY = 'social.reels.post_mode';

    /** Tên Page bot đăng dưới (đối chiếu với ô bình luận) và hồ sơ trình duyệt lưu đăng nhập của Page đó. */
    public const PAGE_KEY = 'social.reels.bot_page_name';

    private const PROFILE_KEY = 'social.reels.bot_profile';

    /** Lệnh admin gửi cho bot: {id, type, status, message, requested_at}. */
    private const COMMAND_KEY = 'social.reels.bot_command';

    public const DEFAULT_PROFILE = 'default';

    /** Tên hồ sơ trở thành tên thư mục trên máy chạy bot nên chỉ cho chữ thường, số, gạch. */
    public const PROFILE_PATTERN = '/^[a-z0-9][a-z0-9_-]{0,29}$/';

    /** test_comment: bot đăng 1 comment thử (nội dung admin nhập) lên 1 Reels trong Kho để kiểm tra Page / đăng nhập. */
    public const COMMANDS = ['login', 'restart', 'test_comment'];

    /** Lệnh chưa xong quá lâu thì coi như bỏ, cho phép gửi lệnh mới. */
    private const COMMAND_STALE_AFTER = 600;

    private const TOKEN_KEY = 'social.reels.bot_token_hash';

    private const STATE_KEY = 'social.reels.bot_state';

    private const INTERVAL_KEY = 'social.reels.bot_interval_seconds';

    /** Khoá cũ (phút), chỉ đọc khi chưa lưu theo giây. */
    private const LEGACY_INTERVAL_KEY = 'social.reels.bot_interval_minutes';

    private const DAILY_CAP_KEY = 'social.reels.bot_daily_cap';

    /** Bot hỏi hàng chờ mỗi bao nhiêu giây (khác với "cách nhau" giữa 2 comment). */
    private const POLL_KEY = 'social.reels.bot_poll_seconds';

    /** 2 giây ⇒ ~30 lần hỏi/phút, vẫn dưới throttle 60/phút của route bot. */
    public const MIN_POLL = 2;

    public const MAX_POLL = 60;

    public const DEFAULT_POLL = 15;

    /** Nhật ký các lô bot đã xử lý trong ngày: {"date": "Y-m-d", "entries": [{at, result, ids, error}]}. */
    private const LOG_KEY = 'social.reels.bot_log';

    /** Giữ tối đa N lô gần nhất trong ngày (cột settings.value là TEXT). */
    public const LOG_LIMIT = 200;

    /** Nhịp tối thiểu / mặc định giữa 2 comment (giây). */
    /** Admin tự quyết khoảng nghỉ giữa 2 comment (0 = đăng liền nhau). */
    public const MIN_INTERVAL = 0;

    public const MAX_INTERVAL = 3600;

    public const DEFAULT_INTERVAL = 300;

    /** Bot hỏi máy chủ ít nhất mỗi ~20 giây; quá ngưỡng này không thấy bot thì coi là mất kết nối. */
    public const OFFLINE_AFTER = 90;

    public const DEFAULT_DAILY_CAP = 30;

    /** Lỗi liên tiếp thì dừng bot, chuyển về đăng tay. */
    public const MAX_FAILURES = 3;

    /** Số tab Reels bot giữ sẵn (khớp MAX_REEL_TABS trong tools/reel-bot/bot.mjs). */
    public const WARM_REELS = 8;

    /** Bước bot đo (mili giây) khi đăng 1 lô; xem postBatch trong bot.mjs. */
    public const TIMING_STEPS = ['browser', 'open', 'composer', 'type', 'confirm', 'appear'];

    public function __construct(
        private readonly ReelCommentService $comments,
        private readonly ReelAccounts $accounts,
    ) {}

    public function mode(): string
    {
        $mode = (string) Setting::get(self::MODE_KEY, self::MANUAL);

        return in_array($mode, self::MODES, true) ? $mode : self::MANUAL;
    }

    public function auto(): bool
    {
        return $this->mode() === self::AUTO;
    }

    public function api(): bool
    {
        return $this->mode() === self::API;
    }

    /** Số giây tối thiểu giữa 2 comment. */
    public function interval(): int
    {
        $seconds = Setting::get(self::INTERVAL_KEY);
        if ($seconds === null) {
            $minutes = Setting::get(self::LEGACY_INTERVAL_KEY);
            $seconds = $minutes !== null ? (int) $minutes * 60 : self::DEFAULT_INTERVAL;
        }

        return max(self::MIN_INTERVAL, min(self::MAX_INTERVAL, (int) $seconds));
    }

    public function pageName(): string
    {
        return trim((string) $this->accounts->get(self::PAGE_KEY));
    }

    public function profile(): string
    {
        $profile = (string) ($this->accounts->get(self::PROFILE_KEY) ?? self::DEFAULT_PROFILE);

        return preg_match(self::PROFILE_PATTERN, $profile) ? $profile : self::DEFAULT_PROFILE;
    }

    /** Admin đổi Page / hồ sơ trình duyệt cho bot (của Affiliate ID đang chạy Reels); bot tự áp dụng ở lần hỏi việc kế tiếp. */
    public function setTarget(string $pageName, string $profile): void
    {
        $this->accounts->set(self::PAGE_KEY, trim($pageName));
        $this->accounts->set(self::PROFILE_KEY, preg_match(self::PROFILE_PATTERN, $profile) ? $profile : self::DEFAULT_PROFILE);
    }

    /** Cấu hình bot cần biết (gửi kèm mỗi lần bot hỏi). */
    public function botConfig(): array
    {
        return [
            'page_name' => $this->pageName(), 'profile' => $this->profile(), 'poll_seconds' => $this->pollSeconds(),
            // Bot mở sẵn tab các Reels này lúc rảnh để lần đăng đầu không phải tải trang.
            'reel_urls' => $this->auto() ? $this->warmReelUrls() : [],
        ];
    }

    /** @return list<string> */
    private function warmReelUrls(): array
    {
        return $this->accounts->reels()->usable()->where('platform', SocialReel::FACEBOOK)
            ->orderByDesc('last_comment_at')->orderBy('id')->limit(self::WARM_REELS)
            ->pluck('permalink')->filter()->values()->all();
    }

    /** @return array{id: string, type: string, status: string, message: ?string, requested_at: string}|null */
    public function command(): ?array
    {
        $command = json_decode((string) Setting::get(self::COMMAND_KEY, ''), true);

        return is_array($command) && isset($command['id'], $command['type'], $command['status']) ? $command + ['message' => null, 'requested_at' => now()->toIso8601String()] : null;
    }

    /** Lệnh đang chờ bot nhận (bot gọi mỗi lần hỏi việc). */
    public function pendingCommand(): ?array
    {
        $command = $this->command();

        return $command !== null && $command['status'] === 'pending' ? $command : null;
    }

    /** Gửi lệnh cho bot. Trả false nếu lệnh trước vẫn đang chạy. */
    public function requestCommand(string $type, array $payload = []): bool
    {
        $current = $this->command();
        if ($current !== null
            && in_array($current['status'], ['pending', 'running'], true)
            && now()->diffInSeconds(\Illuminate\Support\Carbon::parse($current['requested_at']), true) < self::COMMAND_STALE_AFTER) {
            return false;
        }

        Setting::set(self::COMMAND_KEY, json_encode([
            'id' => Str::random(10), 'type' => $type, 'status' => 'pending', 'message' => null, 'requested_at' => now()->toIso8601String(),
            'payload' => $payload,
        ], JSON_UNESCAPED_UNICODE));

        return true;
    }

    /** Bot báo tiến độ lệnh (running | done | failed). Bỏ qua nếu không đúng lệnh hiện tại. */
    public function ackCommand(string $id, string $status, ?string $message): void
    {
        $command = $this->command();
        if ($command === null || $command['id'] !== $id) {
            return;
        }

        Setting::set(self::COMMAND_KEY, json_encode(
            ['status' => $status, 'message' => $message !== null ? mb_substr($message, 0, 300) : null, 'acked_at' => now()->toIso8601String()] + $command,
            JSON_UNESCAPED_UNICODE,
        ));
    }

    /**
     * Lệnh "Chạy lại bot": bot báo "đang khởi động lại…" rồi thoát ngay, nên lần kết nối đầu tiên sau đó là bot MỚI.
     * Khi đó đổi thông báo thành "đã chạy lại xong" (không thì trang admin giữ mãi câu "đang khởi động lại").
     */
    private function markRestartFinished(): void
    {
        $command = $this->command();
        if ($command === null || $command['type'] !== 'restart' || $command['status'] !== 'done'
            || empty($command['acked_at']) || ! empty($command['restarted_at'])) {
            return;
        }

        Setting::set(self::COMMAND_KEY, json_encode(
            ['restarted_at' => now()->toIso8601String(), 'message' => 'Đã chạy lại xong lúc '.now()->format('H:i:s d/m').', bot đã kết nối lại.'] + $command,
            JSON_UNESCAPED_UNICODE,
        ));
    }

    /** Số giây giữa 2 lần bot hỏi hàng chờ (bot cộng thêm 0–3 giây ngẫu nhiên). */
    public function pollSeconds(): int
    {
        return max(self::MIN_POLL, min(self::MAX_POLL, (int) Setting::get(self::POLL_KEY, self::DEFAULT_POLL)));
    }

    /** Quá ngưỡng này không thấy bot thì coi là mất kết nối: đủ rộng cho nhịp hỏi và thời gian bot đang đăng một lô. */
    public function offlineAfter(): int
    {
        return max(self::OFFLINE_AFTER, 2 * $this->pollSeconds() + 45);
    }

    public function dailyCap(): int
    {
        return max(1, (int) Setting::get(self::DAILY_CAP_KEY, self::DEFAULT_DAILY_CAP));
    }

    /** Admin đổi chế độ / nhịp đăng. Bật lại auto thì xoá lý do tạm dừng và bộ đếm lỗi. */
    public function configure(string $mode, int $interval, int $dailyCap, ?int $poll = null): void
    {
        Setting::set(self::MODE_KEY, in_array($mode, self::MODES, true) ? $mode : self::MANUAL);
        if ($poll !== null) {
            Setting::set(self::POLL_KEY, (string) max(self::MIN_POLL, min(self::MAX_POLL, $poll)));
        }
        Setting::set(self::INTERVAL_KEY, (string) max(self::MIN_INTERVAL, min(self::MAX_INTERVAL, $interval)));
        Setting::set(self::DAILY_CAP_KEY, (string) max(1, min(200, $dailyCap)));

        if ($mode === self::AUTO || $mode === self::API) {
            $this->updateState(['paused_reason' => null, 'failures' => 0]);
        }

        if ($mode === self::API) {
            self::kickApi();
        }
    }

    /**
     * Đánh thức tiến trình đăng qua API (job nền, chỉ một job chờ tại một thời điểm). Gọi khi có link mới / đổi chế độ.
     * Cần worker queue `link-enrich` (LINK_ENRICH_VIA_QUEUE=true); không có worker thì không làm gì.
     */
    public static function kickApi(): void
    {
        if (\App\Support\LinkEnrichment::viaQueue()
            && Setting::get(self::MODE_KEY) === self::API
            && SocialReelComment::query()->where('status', SocialReelComment::PENDING)->where('is_test', false)->exists()) {
            \App\Jobs\PostReelQueueViaApi::dispatch()->onQueue(\App\Support\LinkEnrichment::QUEUE);
        }
    }

    /**
     * Chế độ API: đăng một lô hàng chờ qua Graph API nếu đã đủ nhịp và còn lượt trong ngày.
     * Trả về như next(): idle | wait | post (đã xử lý xong lô, kèm ok/error).
     *
     * @return array<string, mixed>
     */
    public function postViaApi(MetaGraphClient $meta): array
    {
        if (! $this->api()) {
            return ['action' => 'idle', 'reason' => 'Không ở chế độ API.'];
        }

        if (! $this->comments->enabled() || ! $this->comments->queueMode()) {
            return ['action' => 'idle', 'reason' => 'Tính năng Reels đang tắt hoặc không ở chế độ hàng chờ.'];
        }

        if (($wait = $this->paceWait()) !== null) {
            return $wait;
        }

        $batch = $this->claimBatch();
        if ($batch['action'] !== 'post') {
            return $batch;
        }

        $reel = SocialReel::query()->find($batch['reel_id']);
        $configured = $reel !== null && $meta->configured($reel->platform);
        $sent = $configured
            ? $meta->postComment($reel->platform, (string) $reel->media_id, $batch['message'])
            : ['ok' => false, 'comment_id' => null, 'error' => 'Chưa cấu hình API cho '.($reel?->platformLabel() ?? 'Reels').' trong Kho Reels.'];

        if ($sent['ok']) {
            $this->report($batch['ids'], 'posted', null);
            // Page đăng là Page của token API (không phải Page cấu hình cho bot).
            $page = app(MetaConfig::class)->tokenInfo()['page_name'] ?? null;
            SocialReelComment::query()->whereKey($batch['ids'])->update(array_filter([
                'platform_comment_id' => $sent['comment_id'],
                'page_name' => filled($page) ? mb_substr((string) $page, 0, 255) : null,
            ]));

            return $batch + ['ok' => true, 'comment_id' => $sent['comment_id']];
        }

        // API trả lỗi = chưa đăng: trả lô về hàng chờ (lỗi mạng: thử lại, quá MAX_FAILURES lần thì dừng).
        // Chưa cấu hình / lỗi token / quyền thì dừng ngay, thử lại vô ích.
        $error = 'API: '.$sent['error'];
        $this->report($batch['ids'], 'failed', $error);
        if (! $configured || preg_match(self::API_AUTH_ERROR, (string) $sent['error'])) {
            $this->pause('API Facebook lỗi token / quyền, đã chuyển về đăng tay: '.$sent['error']);
        }

        return $batch + ['ok' => false, 'error' => $error];
    }

    /** Tạo mã bot mới (chỉ hiện 1 lần); lưu dạng băm. */
    public function generateToken(): string
    {
        $token = Str::random(48);
        Setting::set(self::TOKEN_KEY, hash('sha256', $token));

        return $token;
    }

    public function hasToken(): bool
    {
        return filled(Setting::get(self::TOKEN_KEY));
    }

    public function checkToken(?string $token): bool
    {
        $hash = (string) Setting::get(self::TOKEN_KEY, '');

        return $hash !== '' && filled($token) && hash_equals($hash, hash('sha256', (string) $token));
    }

    /**
     * @return array{last_seen: ?string, last_post_at: ?string, posts_date: ?string, posts_today: int, failures: int, paused_reason: ?string, last_error: ?string, version: ?string}
     */
    public function state(): array
    {
        $state = json_decode((string) Setting::get(self::STATE_KEY, '{}'), true) ?: [];

        return array_merge([
            'last_seen' => null, 'last_post_at' => null, 'posts_date' => null, 'posts_today' => 0,
            'failures' => 0, 'paused_reason' => null, 'last_error' => null, 'version' => null,
            'active_page' => null, 'active_profile' => null,
        ], $state, [
            'posts_today' => ($state['posts_date'] ?? null) === now()->toDateString() ? (int) ($state['posts_today'] ?? 0) : 0,
        ]);
    }

    /** Số giây kể từ lần cuối bot liên lạc; null = chưa từng. */
    public function lastSeenAgo(): ?int
    {
        $seen = $this->state()['last_seen'];

        return $seen === null ? null : (int) now()->diffInSeconds(\Illuminate\Support\Carbon::parse($seen), true);
    }

    public function online(): bool
    {
        $ago = $this->lastSeenAgo();

        return $ago !== null && $ago < $this->offlineAfter();
    }

    /**
     * Trạng thái gọn cho trang admin (cập nhật định kỳ) và cảnh báo trên màn hình.
     *
     * @return array{mode: string, online: bool, last_seen_ago: ?int, posts_today: int, daily_cap: int, interval: int, paused_reason: ?string, last_error: ?string}
     */
    public function status(): array
    {
        $state = $this->state();

        return [
            'mode' => $this->mode(),
            'online' => $this->online(),
            'last_seen_ago' => $this->lastSeenAgo(),
            'posts_today' => $state['posts_today'],
            'daily_cap' => $this->dailyCap(),
            'interval' => $this->interval(),
            'poll_seconds' => $this->pollSeconds(),
            'paused_reason' => $state['paused_reason'],
            'last_error' => $state['last_error'],
            'page_name' => $this->pageName(),
            'profile' => $this->profile(),
            // Page / hồ sơ bot đang thực sự dùng (bot tự báo), có thể chưa kịp theo cấu hình mới.
            'active_page' => $state['active_page'],
            'active_profile' => $state['active_profile'],
            'command' => $this->command(),
        ];
    }

    public function heartbeat(?string $version, ?string $page = null, ?string $profile = null): void
    {
        $changes = ['last_seen' => now()->toIso8601String(), 'version' => $version ? mb_substr($version, 0, 30) : null];
        if ($profile !== null) {
            $changes['active_profile'] = mb_substr($profile, 0, 30);
            $changes['active_page'] = $page !== null ? mb_substr($page, 0, 100) : null;
        }

        $this->updateState($changes);
        $this->markRestartFinished();
    }

    /**
     * Bot hỏi việc. Trả: idle (đang đăng tay/không có việc), wait (chờ đủ nhịp/hết lượt ngày) hoặc post (một lô đã giữ chỗ).
     * Chạy thử (dryRun): bot chỉ gõ, không gửi, nên được lấy việc cả khi đang đăng tay và không tính nhịp.
     *
     * @return array<string, mixed>
     */
    public function next(bool $dryRun = false): array
    {
        if (! $this->comments->enabled() || ! $this->comments->queueMode()) {
            return ['action' => 'idle', 'reason' => 'Tính năng Reels đang tắt hoặc không ở chế độ hàng chờ.', 'retry_after' => 300];
        }

        if ($dryRun) {
            return $this->claimBatch();
        }

        if (! $this->auto()) {
            return ['action' => 'idle', 'reason' => $this->api() ? 'Đang ở chế độ API Facebook (máy chủ tự đăng).' : 'Đang ở chế độ đăng tay.', 'retry_after' => $this->pollSeconds()];
        }

        // ID mới chưa đặt Page thì bot sẽ đăng dưới Page mặc định của máy chạy bot (có thể là Page của ID khác): chặn.
        if ($this->pageName() === '') {
            return ['action' => 'idle', 'reason' => 'Affiliate ID đang chạy Reels chưa đặt Page cho bot (Hàng chờ Reels / Cấu hình Bot).', 'retry_after' => $this->pollSeconds()];
        }

        return $this->paceWait() ?? $this->claimBatch();
    }

    /** Hết lượt trong ngày hoặc chưa đủ nhịp giữa 2 comment: trả lệnh chờ; null = được đăng. */
    private function paceWait(): ?array
    {
        $state = $this->state();

        if ($state['posts_today'] >= $this->dailyCap()) {
            return ['action' => 'wait', 'reason' => 'Đã đủ số comment hôm nay.', 'retry_after' => (int) now()->diffInSeconds(now()->addDay()->startOfDay(), true) + 60];
        }

        if ($state['last_post_at'] !== null) {
            $readyAt = \Illuminate\Support\Carbon::parse($state['last_post_at'])->addSeconds($this->interval());
            if ($readyAt->isFuture()) {
                return ['action' => 'wait', 'reason' => 'Chờ đủ nhịp giữa 2 comment.', 'retry_after' => (int) now()->diffInSeconds($readyAt, true) + 1];
            }
        }

        return null;
    }

    /**
     * Giữ chỗ lô đầu hàng chờ (cùng một Reels đang bật, tối đa QUEUE_BATCH_SIZE link): pending → publishing.
     *
     * @return array<string, mixed>
     */
    private function claimBatch(): array
    {
        return DB::transaction(function () {
            $first = SocialReelComment::query()
                ->where('status', SocialReelComment::PENDING)
                ->where('is_test', false)
                ->whereNotNull('link_request_id')
                ->whereHas('reel', fn ($q) => $q->where('is_active', true))
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if ($first === null) {
                return ['action' => 'idle', 'reason' => 'Hàng chờ trống.', 'retry_after' => $this->pollSeconds()];
            }

            $items = SocialReelComment::query()
                ->where('status', SocialReelComment::PENDING)
                ->where('is_test', false)
                ->whereNotNull('link_request_id')
                ->where('social_reel_id', $first->social_reel_id)
                ->with(['linkRequest', 'reel'])
                ->orderBy('id')
                ->limit(ReelCommentService::QUEUE_BATCH_SIZE)
                ->lockForUpdate()
                ->get();

            SocialReelComment::query()->whereKey($items->pluck('id'))
                ->update(['status' => SocialReelComment::PUBLISHING, 'error' => null, 'updated_at' => now()]);

            /** @var SocialReel $reel */
            $reel = $items->first()->reel;

            return [
                'action' => 'post',
                'ids' => $items->pluck('id')->all(),
                'reel_id' => $reel->id,
                'reel_url' => $reel->permalink,
                'message' => $this->comments->batchMessage($items),
                // Bot kiểm tra comment đã hiện trên Reels: đúng link đã đăng, hoặc tên sản phẩm đầu tiên
                // (Facebook rút gọn link dài khi hiển thị).
                'verify_text' => (string) $items->first()->linkRequest?->urlForChannel($reel->platform),
                'verify_name' => Str::limit(trim((string) $items->first()->linkRequest?->product_name), 25, ''),
            ];
        });
    }

    /**
     * Bot báo kết quả một lô đã giữ chỗ.
     * result: posted | failed (chưa bấm gửi, trả lại hàng chờ) | uncertain (đã bấm gửi nhưng không xác nhận được)
     *        | blocked (checkpoint/bị chặn) | dry_run (chạy thử, trả lại hàng chờ).
     *
     * @param  list<int>  $ids
     * @param  array<string, mixed>|null  $timings  thời gian từng bước bot đo (TIMING_STEPS, mili giây) + reused
     */
    public function report(array $ids, string $result, ?string $error, ?array $timings = null): void
    {
        $error = $error !== null ? mb_substr($error, 0, 500) : null;
        $claimed = SocialReelComment::query()->whereKey($ids)->where('status', SocialReelComment::PUBLISHING);

        if ($result === 'posted') {
            $count = $this->comments->markPosted($ids, [SocialReelComment::PUBLISHING]);
            if ($count > 0) {
                $this->logBatch($result, $ids, null, $this->cleanTimings($timings));
            }
            $state = $this->state();
            $this->updateState([
                'last_post_at' => now()->toIso8601String(),
                'posts_date' => now()->toDateString(),
                'posts_today' => $state['posts_today'] + ($count > 0 ? 1 : 0),
                'failures' => 0,
                'last_error' => null,
            ]);

            return;
        }

        if ($result !== 'dry_run' && (clone $claimed)->exists()) {
            $this->logBatch($result, $ids, $error);
        }

        if ($result === 'uncertain') {
            // Có thể đã đăng: giữ "đang đăng" cho admin kiểm tra, không trả lại hàng chờ.
            (clone $claimed)->update(['error' => 'Bot không xác nhận được: '.$error]);
            $this->pause('Bot không chắc comment đã đăng (cần kiểm tra Reels): '.$error);

            return;
        }

        (clone $claimed)->update(['status' => SocialReelComment::PENDING, 'error' => $result === 'dry_run' ? null : $error]);

        if ($result === 'dry_run') {
            return;
        }

        if ($result === 'blocked') {
            $this->pause('Facebook chặn/checkpoint: '.$error);

            return;
        }

        $failures = $this->state()['failures'] + 1;
        $this->updateState(['failures' => $failures, 'last_error' => $error]);

        if ($failures >= self::MAX_FAILURES) {
            $this->pause("Lỗi $failures lần liên tiếp: ".$error);
        }
    }

    /** Dừng bot, chuyển về đăng tay để admin xử lý. */
    public function pause(string $reason): void
    {
        Setting::set(self::MODE_KEY, self::MANUAL);
        $this->updateState(['paused_reason' => mb_substr($reason, 0, 500), 'last_error' => mb_substr($reason, 0, 500)]);
    }

    /**
     * Lịch sử bot hôm nay, mới nhất trước: mỗi lô kèm Reels và các link (sản phẩm, link hoàn tiền, người đổi).
     *
     * @return list<array{at: \Illuminate\Support\Carbon, result: string, error: ?string, reel: ?SocialReel, items: \Illuminate\Support\Collection<int, SocialReelComment>}>
     */
    public function todayLog(): array
    {
        $entries = array_reverse($this->readLog()['entries']);
        $comments = SocialReelComment::query()
            ->with(['linkRequest', 'reel', 'user'])
            ->whereKey(collect($entries)->pluck('ids')->flatten()->unique()->values())
            ->get()
            ->keyBy('id');

        return array_map(function (array $entry) use ($comments) {
            $items = collect($entry['ids'])->map(fn ($id) => $comments->get($id))->filter()->values();

            return [
                'at' => \Illuminate\Support\Carbon::parse($entry['at']),
                'result' => (string) $entry['result'],
                'error' => $entry['error'] ?? null,
                'reel' => $items->first()?->reel,
                'items' => $items,
                'timings' => is_array($entry['timings'] ?? null) ? $entry['timings'] : null,
            ];
        }, $entries);
    }

    /** @return array<string, int|bool>|null */
    private function cleanTimings(?array $timings): ?array
    {
        if ($timings === null) {
            return null;
        }

        $clean = [];
        foreach (self::TIMING_STEPS as $step) {
            if (isset($timings[$step]) && is_numeric($timings[$step])) {
                $clean[$step] = max(0, min(600000, (int) $timings[$step]));
            }
        }

        return $clean === [] ? null : $clean + ['reused' => (bool) ($timings['reused'] ?? false)];
    }

    /** @return array{date: string, entries: list<array<string, mixed>>} */
    private function readLog(): array
    {
        $log = json_decode((string) Setting::get(self::LOG_KEY, '{}'), true) ?: [];
        $today = now()->toDateString();

        return ($log['date'] ?? null) === $today && is_array($log['entries'] ?? null)
            ? ['date' => $today, 'entries' => $log['entries']]
            : ['date' => $today, 'entries' => []];
    }

    /** @param  list<int>  $ids */
    private function logBatch(string $result, array $ids, ?string $error, ?array $timings = null): void
    {
        $log = $this->readLog();
        $entry = [
            'at' => now()->toIso8601String(),
            'result' => $result,
            'ids' => array_values(array_map('intval', $ids)),
            'error' => $error !== null ? mb_substr($error, 0, 150) : null,
        ];
        if ($timings !== null) {
            $entry['timings'] = $timings;
        }
        $log['entries'][] = $entry;
        $log['entries'] = array_slice($log['entries'], -self::LOG_LIMIT);

        Setting::set(self::LOG_KEY, json_encode($log, JSON_UNESCAPED_UNICODE));
    }

    /** @param  array<string, mixed>  $changes */
    private function updateState(array $changes): void
    {
        $state = json_decode((string) Setting::get(self::STATE_KEY, '{}'), true) ?: [];
        Setting::set(self::STATE_KEY, json_encode(array_merge($state, $changes), JSON_UNESCAPED_UNICODE));
    }
}
