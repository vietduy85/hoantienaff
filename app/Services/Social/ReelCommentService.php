<?php

namespace App\Services\Social;

use App\Models\LinkRequest;
use App\Models\Setting;
use App\Models\SocialReel;
use App\Models\SocialReelComment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Comment link hoàn tiền của người dùng lên một Reels trong kho (Page/IG của HoanTien).
 *
 * - Mỗi link chỉ comment 1 lần / nền tảng (unique link_request_id + platform); bấm lại trả kết quả cũ.
 * - Chỉ chọn Reels đã xác minh + đang bật. Reels có từ khoá chỉ dùng khi tên sản phẩm khớp;
 *   Reels không từ khoá là Reels chung. Không có Reels phù hợp thì báo, không lấy Reels khác thay.
 * - Chế độ "queue" (mặc định): không gọi Meta API, chỉ đưa link vào hàng chờ để admin gộp và đăng tay
 *   bằng Page; cùng user + cùng sản phẩm đã có trong hàng chờ/đã đăng thì không đưa vào nữa.
 * - Không đụng ví, đơn hàng hay tiền hoàn.
 */
class ReelCommentService
{
    public const MESSAGE_TEMPLATE = "Link tham khảo sản phẩm: {link}\nĐây là liên kết tiếp thị liên kết; HoanTien có thể nhận hoa hồng nếu anh/chị mua hàng qua liên kết này.";

    /** Số sản phẩm tối đa gộp trong một comment của hàng chờ. */
    public const QUEUE_BATCH_SIZE = 10;

    /** Cách chọn Reels cho mỗi link: cân bằng (ít dùng nhất), ngẫu nhiên, lần lượt (theo thứ tự thêm vào Kho). */
    public const PICK_BALANCED = 'balanced';

    public const PICK_RANDOM = 'random';

    public const PICK_SEQUENTIAL = 'sequential';

    public const PICK_MODES = [self::PICK_BALANCED, self::PICK_RANDOM, self::PICK_SEQUENTIAL];

    public const DEFAULT_PICK_MAX = 5;

    public const MAX_PICK_MAX = 500;

    private const PICK_MODE_KEY = 'social.reels.pick_mode';

    private const PICK_MAX_KEY = 'social.reels.pick_max_per_reel';

    public const QUEUE_HEADER = '🔥 DEAL HOT ĐANG ƯU ĐÃI 🔥';

    public const QUEUE_FOOTER = "💬 Cần tư vấn thêm, mọi người inbox em nhé!\nℹ️ Link tiếp thị liên kết.";

    /** Mẫu dòng mỗi sản phẩm mặc định; {stt} = 1️⃣ 2️⃣…, {ten_san_pham}, {link} = link hoàn tiền thật của sản phẩm. */
    public const QUEUE_ITEM = "{stt} {ten_san_pham}\n👉 {link}";

    /** Mẫu câu admin sửa trong Hàng chờ Reels / Cấu hình Bot (trống = dùng mặc định ở trên). */
    private const TEMPLATE_KEYS = [
        'header' => 'social.reels.template_header',
        'item' => 'social.reels.template_item',
        'footer' => 'social.reels.template_footer',
    ];

    public const TEMPLATE_MAX = ['header' => 300, 'item' => 500, 'footer' => 500];

    private const NUMBER_ICONS =['1️⃣', '2️⃣', '3️⃣', '4️⃣', '5️⃣', '6️⃣', '7️⃣', '8️⃣', '9️⃣', '🔟'];

    public function __construct(
        private readonly MetaGraphClient $meta,
        private readonly MetaConfig $config,
        private readonly ReelAccounts $accounts,
        private readonly ReelQuotaRescue $rescue,
    ) {}

    public function enabled(): bool
    {
        return $this->config->enabled();
    }

    /** true = admin đăng tay từ hàng chờ (không gọi Meta API). */
    public function queueMode(): bool
    {
        return config('services.meta.reels_mode', 'queue') !== 'api';
    }

    /** Nền tảng dùng được: chế độ hàng chờ không cần token API. */
    private function platformReady(string $platform): bool
    {
        return $this->queueMode() || $this->meta->configured($platform);
    }

    /**
     * Admin comment thử lên một Reels trong kho (không gắn với link của user nào, không ghi lịch sử).
     * Bỏ qua công tắc bật/tắt trang chủ, nhưng vẫn chỉ đăng lên Reels đã xác minh và đang bật.
     *
     * @return array{ok: bool, comment_id: ?string, message: string}
     */
    public function postTest(SocialReel $reel, string $link, ?string $productName = null, ?int $adminId = null): array
    {
        if (! $reel->is_active || $reel->verified_at === null || blank($reel->media_id)) {
            return ['ok' => false, 'comment_id' => null, 'message' => 'Reels chưa xác minh hoặc đang tạm dừng.'];
        }

        $message = str_replace('{link}', $link, self::MESSAGE_TEMPLATE);
        if (filled($productName)) {
            $message = trim($productName)."\n".$message;
        }

        return $this->sendTest($reel, $message, $adminId);
    }

    /** Comment thử qua Graph API với nội dung tuỳ ý (không cần link) để kiểm tra token / quyền Page. */
    public function postApiTest(SocialReel $reel, string $text, int $adminId): array
    {
        if (! $reel->is_active || $reel->verified_at === null || blank($reel->media_id)) {
            return ['ok' => false, 'comment_id' => null, 'message' => 'Reels chưa xác minh hoặc đang tạm dừng.'];
        }

        return $this->sendTest($reel, trim($text), $adminId);
    }

    private function sendTest(SocialReel $reel, string $message, ?int $adminId): array
    {
        $sent = $this->meta->postComment($reel->platform, (string) $reel->media_id, $message);

        // Ghi lịch sử (có nhãn "thử") để admin thấy trong danh sách comment gần nhất.
        if ($adminId !== null) {
            SocialReelComment::create([
                'social_reel_id' => $reel->id,
                'link_request_id' => null,
                'user_id' => $adminId,
                'platform' => $reel->platform,
                'is_test' => true,
                'message' => $message,
                'status' => $sent['ok'] ? SocialReelComment::PUBLISHED : SocialReelComment::FAILED,
                'platform_comment_id' => $sent['ok'] ? $sent['comment_id'] : null,
                'error' => $sent['ok'] ? null : mb_substr((string) $sent['error'], 0, 500),
                'published_at' => $sent['ok'] ? now() : null,
            ]);
        }

        return $sent['ok']
            ? ['ok' => true, 'comment_id' => $sent['comment_id'], 'message' => 'Đã đăng comment thử lên Reels.']
            : ['ok' => false, 'comment_id' => null, 'message' => (string) $sent['error']];
    }

    /** @return list<string> nền tảng đang có ít nhất một Reels dùng được. */
    public function availablePlatforms(): array
    {
        if (! $this->enabled()) {
            return [];
        }

        return $this->accounts->reels()->usable()->distinct()->pluck('platform')
            ->filter(fn ($p) => $this->platformReady($p))
            ->values()->all();
    }

    /**
     * @return array{ok: bool, status: string, reel_url: ?string, message: string}
     */
    /**
     * Chọn sẵn Reels sẽ dùng cho link này (KHÔNG ghi gì, không comment) để trang chủ mở Reels ngay khi bấm.
     * Nếu link đã comment trên nền tảng này thì trả đúng Reels đã comment.
     *
     * @return array{ok: bool, reel_id: ?int, reel_url: ?string, message: string}
     */
    public function previewForLink(LinkRequest $link, string $platform): array
    {
        $fail = fn (string $message) => ['ok' => false, 'reel_id' => null, 'reel_url' => null, 'message' => $message];

        if (! $this->enabled() || ! $this->platformReady($platform)) {
            return $fail('Tính năng comment Reels chưa được bật.');
        }

        if (blank($link->affiliate_url) || $link->status !== 'completed') {
            return $fail('Link hoàn tiền chưa sẵn sàng.');
        }

        $existing = $this->existingFor($link, $platform);

        $reel = $existing?->reel;

        if ($existing === null) {
            if ($this->reachedDailyLimit($link->user_id)) {
                return $fail('Bạn đã dùng hết lượt comment Reels hôm nay, vui lòng thử lại ngày mai.');
            }
            $reel = $this->pickReel($platform, $link->product_name, $this->accounts->idForLink($link, $platform));
        }

        if ($reel === null || blank($reel->permalink)) {
            return $fail('Hiện chưa có Reels phù hợp cho sản phẩm này.');
        }

        return ['ok' => true, 'reel_id' => $reel->id, 'reel_url' => $reel->permalink, 'message' => ''];
    }

    public function commentForLink(LinkRequest $link, string $platform, ?int $reelId = null): array
    {
        if (! $this->enabled() || ! $this->platformReady($platform)) {
            return $this->result(false, 'unavailable', null, 'Tính năng comment Reels chưa được bật.');
        }

        if (blank($link->affiliate_url) || $link->status !== 'completed') {
            return $this->result(false, 'unavailable', null, 'Link hoàn tiền chưa sẵn sàng.');
        }

        if ($this->queueMode()) {
            return $this->enqueue($link, $platform, $reelId);
        }

        $comment = SocialReelComment::query()
            ->where('link_request_id', $link->id)
            ->where('platform', $platform)
            ->first();

        if ($comment === null) {
            if ($this->reachedDailyLimit($link->user_id)) {
                return $this->result(false, 'limited', null, 'Bạn đã dùng hết lượt comment Reels hôm nay, vui lòng thử lại ngày mai.');
            }

            $reel = $this->chooseReel($platform, $reelId, $link);

            if ($reel === null) {
                return $this->result(false, 'no_reel', null, 'Hiện chưa có Reels phù hợp cho sản phẩm này. Bạn vẫn dùng link hoàn tiền bình thường nhé.');
            }

            try {
                $comment = SocialReelComment::create([
                    'social_reel_id' => $reel->id,
                    'link_request_id' => $link->id,
                    'user_id' => $link->user_id,
                    'platform' => $platform,
                    'message' => str_replace('{link}', (string) $link->urlForChannel($platform), self::MESSAGE_TEMPLATE),
                    'status' => SocialReelComment::PENDING,
                ]);
            } catch (UniqueConstraintViolationException) {
                // Hai lần bấm cùng lúc: lần kia đã tạo bản ghi.
                $comment = SocialReelComment::query()
                    ->where('link_request_id', $link->id)
                    ->where('platform', $platform)
                    ->firstOrFail();
            }
        }

        return $this->publish($comment);
    }

    /**
     * Chế độ hàng chờ: ghi link vào hàng chờ (pending) cho admin đăng tay, KHÔNG gọi Meta API.
     * Cùng link, hoặc cùng user + cùng sản phẩm đã chờ/đã đăng, thì không ghi thêm mà trả Reels cũ.
     *
     * @return array{ok: bool, status: string, reel_url: ?string, message: string}
     */
    private function enqueue(LinkRequest $link, string $platform, ?int $reelId): array
    {
        $existing = $this->existingFor($link, $platform);

        if ($existing !== null) {
            // Link này từng gọi API thất bại (trước khi chuyển chế độ): đưa lại vào hàng chờ.
            if ((int) $existing->link_request_id === (int) $link->id && $existing->status === SocialReelComment::FAILED) {
                $existing->update(['status' => SocialReelComment::PENDING, 'error' => null]);
            }

            return $this->result(true, 'queued', $existing->reel?->permalink, '');
        }

        if ($this->reachedDailyLimit($link->user_id)) {
            return $this->result(false, 'limited', null, 'Bạn đã dùng hết lượt comment Reels hôm nay, vui lòng thử lại ngày mai.');
        }

        $reel = $this->chooseReel($platform, $reelId, $link);

        if ($reel === null) {
            return $this->result(false, 'no_reel', null, 'Hiện chưa có Reels phù hợp cho sản phẩm này. Bạn vẫn dùng link hoàn tiền bình thường nhé.');
        }

        try {
            SocialReelComment::create([
                'social_reel_id' => $reel->id,
                'link_request_id' => $link->id,
                'user_id' => $link->user_id,
                'platform' => $platform,
                'message' => trim((string) $link->product_name)."\n👉 ".$link->urlForChannel($platform),
                'status' => SocialReelComment::PENDING,
            ]);
            ReelBotService::kickApi();
        } catch (UniqueConstraintViolationException) {
            // Hai lần bấm cùng lúc: lần kia đã ghi vào hàng chờ.
        }

        return $this->result(true, 'queued', $reel->permalink, '');
    }

    /**
     * Bản ghi đã có cho link này trên nền tảng. Ở chế độ hàng chờ còn tính cả link khác của
     * cùng user, cùng sản phẩm (cùng item_id; không có item_id thì cùng link gốc) đang chờ hoặc đã đăng.
     */
    private function existingFor(LinkRequest $link, string $platform): ?SocialReelComment
    {
        $own = SocialReelComment::query()
            ->where('link_request_id', $link->id)
            ->where('platform', $platform)
            ->with('reel')
            ->first();

        if ($own !== null || ! $this->queueMode()) {
            return $own;
        }

        return SocialReelComment::query()
            ->where('user_id', $link->user_id)
            ->where('platform', $platform)
            ->where('is_test', false)
            ->whereIn('status', [SocialReelComment::PENDING, SocialReelComment::PUBLISHED])
            ->whereHas('linkRequest', fn ($q) => filled($link->item_id)
                ? $q->where('platform', $link->platform)->where('item_id', $link->item_id)
                : $q->where('original_url', $link->original_url))
            ->with('reel')
            ->latest('id')
            ->first();
    }

    /**
     * Ưu tiên Reels đã chọn sẵn lúc xem trước (nếu vẫn dùng được, còn quota, đúng nền tảng và đúng Affiliate ID
     * của link), không thì tự chọn trong Reels của ID đó.
     */
    private function chooseReel(string $platform, ?int $reelId, LinkRequest $link): ?SocialReel
    {
        $accountId = $this->accounts->idForLink($link, $platform);
        $reel = $reelId !== null
            ? $this->accounts->scopeReels(SocialReel::query(), $accountId)->usable()->where('platform', $platform)->whereKey($reelId)->first()
            : null;

        if ($reel !== null && ($this->quotaUsed([$reel->id])[$reel->id] ?? 0) >= $this->quotaMax()) {
            $reel = null;
        }

        return $reel ?? $this->pickReel($platform, $link->product_name, $accountId);
    }

    /** @return array{count: int, latest_id: int} số link đang chờ admin đăng (cho cảnh báo trên màn hình). */
    public function queueStats(): array
    {
        $query = $this->pendingQueue();

        return ['count' => (clone $query)->count(), 'latest_id' => (int) (clone $query)->max('id')];
    }

    /**
     * Hàng chờ gộp theo Reels, mỗi lô tối đa QUEUE_BATCH_SIZE sản phẩm kèm nội dung comment để dán 1 lần.
     *
     * @return Collection<int, array{reel: ?SocialReel, items: Collection<int, SocialReelComment>, message: string}>
     */
    public function queueBatches(): Collection
    {
        return $this->pendingQueue()
            ->with(['reel', 'linkRequest', 'user'])
            ->orderBy('id')
            ->limit(500)
            ->get()
            ->groupBy('social_reel_id')
            ->flatMap(fn (Collection $group) => $group->chunk(self::QUEUE_BATCH_SIZE)->map(fn (Collection $items) => [
                'reel' => $items->first()->reel,
                'items' => $items->values(),
                'message' => $this->batchMessage($items->values()),
            ]))
            ->values();
    }

    /** @param  Collection<int, SocialReelComment>  $items */
    public function batchMessage(Collection $items): string
    {
        return $this->renderBatch($items->values()->map(fn (SocialReelComment $comment) => [
            'name' => (string) $comment->linkRequest?->product_name,
            'link' => (string) $comment->linkRequest?->urlForChannel($comment->platform),
        ])->all());
    }

    /**
     * Ghép comment theo mẫu câu: tiêu đề, mỗi sản phẩm một khối (thay {stt}, {ten_san_pham}, {link}), chân.
     *
     * @param  list<array{name: string, link: string}>  $products
     */
    public function renderBatch(array $products): string
    {
        $template = $this->template();
        $lines = $template['header'] !== '' ? [$template['header'], ''] : [];

        foreach (array_values($products) as $i => $product) {
            $name = trim($product['name']);
            $lines[] = strtr($template['item'], [
                '{stt}' => self::NUMBER_ICONS[$i] ?? ($i + 1).'.',
                '{ten_san_pham}' => Str::limit($name !== '' ? $name : 'Sản phẩm đang ưu đãi', 80),
                '{link}' => $product['link'],
            ]);
            $lines[] = '';
        }

        if ($template['footer'] !== '') {
            $lines[] = $template['footer'];
        }

        return rtrim(implode("\n", $lines));
    }

    /** @return array{header: string, item: string, footer: string} mẫu câu đang dùng (mặc định nếu chưa sửa). */
    public function template(): array
    {
        $saved = fn (string $part) => Setting::get(self::TEMPLATE_KEYS[$part]);

        return [
            'header' => $saved('header') ?? self::QUEUE_HEADER,
            'item' => filled($saved('item')) ? (string) $saved('item') : self::QUEUE_ITEM,
            'footer' => $saved('footer') ?? self::QUEUE_FOOTER,
        ];
    }

    /** Lưu mẫu câu. Mẫu dòng phải có {link}; tiêu đề / chân để trống = bỏ phần đó. */
    public function configureTemplate(string $header, string $item, string $footer): void
    {
        $clean = fn (string $text) => trim(str_replace("\r\n", "\n", $text));

        Setting::set(self::TEMPLATE_KEYS['header'], $clean($header));
        Setting::set(self::TEMPLATE_KEYS['item'], $clean($item));
        Setting::set(self::TEMPLATE_KEYS['footer'], $clean($footer));
    }

    /** Quay về mẫu câu mặc định. */
    public function resetTemplate(): void
    {
        foreach (self::TEMPLATE_KEYS as $key) {
            Setting::set($key, null);
        }
    }

    /**
     * Admin bấm "Đã đăng": chuyển các link đang chờ sang đã đăng. Chỉ tính link còn đang chờ
     * (bấm 2 lần / 2 admin cùng bấm không cộng trùng lượt dùng Reels).
     *
     * @param  list<int>  $ids
     * @param  list<string>  $statuses  trạng thái được phép chuyển (mặc định: đang chờ hoặc bot đang đăng dở)
     */
    public function markPosted(array $ids, array $statuses = [SocialReelComment::PENDING, SocialReelComment::PUBLISHING]): int
    {
        return DB::transaction(function () use ($ids, $statuses) {
            $rows = SocialReelComment::query()
                ->where('is_test', false)
                ->whereNotNull('link_request_id')
                ->whereIn('status', $statuses)
                ->whereKey($ids)
                ->lockForUpdate()
                ->get(['id', 'social_reel_id']);

            if ($rows->isEmpty()) {
                return 0;
            }

            $now = now();
            // Page đang cấu hình cho bot (của Affiliate ID đang chạy Reels) tại thời điểm đăng; đổi Page sau này không làm đổi lịch sử.
            $page = trim((string) $this->accounts->get(ReelBotService::PAGE_KEY));
            SocialReelComment::query()->whereKey($rows->pluck('id'))
                ->update(['status' => SocialReelComment::PUBLISHED, 'published_at' => $now, 'error' => null, 'page_name' => $page !== '' ? $page : null]);

            foreach ($rows->countBy('social_reel_id') as $reelId => $count) {
                SocialReel::query()->whereKey($reelId)->increment('usage_count', $count, ['last_comment_at' => $now]);
            }

            return $rows->count();
        });
    }

    /**
     * Lô bot đã giữ chỗ nhưng chưa xong (đang đăng hoặc bot không chắc đã đăng), để admin kiểm tra.
     *
     * @return Collection<int, SocialReelComment>
     */
    public function inProgress(): Collection
    {
        return SocialReelComment::query()
            ->where('status', SocialReelComment::PUBLISHING)
            ->where('is_test', false)
            ->whereNotNull('link_request_id')
            ->with(['reel', 'linkRequest', 'user'])
            ->orderBy('id')
            ->limit(100)
            ->get();
    }

    /**
     * Admin đã kiểm tra Reels và thấy CHƯA đăng: đưa lô đang dở về lại hàng chờ.
     *
     * @param  list<int>  $ids
     */
    public function requeue(array $ids): int
    {
        return SocialReelComment::query()
            ->whereKey($ids)
            ->where('status', SocialReelComment::PUBLISHING)
            ->where('is_test', false)
            ->whereNotNull('link_request_id')
            ->update(['status' => SocialReelComment::PENDING, 'error' => null]);
    }

    private function pendingQueue(): Builder
    {
        return SocialReelComment::query()
            ->where('status', SocialReelComment::PENDING)
            ->where('is_test', false)
            ->whereNotNull('link_request_id');
    }

    /**
     * @return array{ok: bool, status: string, reel_url: ?string, message: string}
     */
    private function publish(SocialReelComment $comment): array
    {
        $reel = $comment->reel;

        if ($comment->status === SocialReelComment::PUBLISHED) {
            return $this->result(true, 'published', $reel?->permalink, 'Đã comment link hoàn tiền lên Reels.');
        }

        // Reels bị tắt/xoá xác minh sau khi tạo bản ghi: không đăng.
        if ($reel === null || ! $reel->is_active || $reel->verified_at === null || blank($reel->media_id)) {
            return $this->result(false, 'no_reel', null, 'Reels này tạm ngừng sử dụng, vui lòng thử lại sau.');
        }

        // Giành quyền đăng: chỉ một request chuyển được pending/failed → publishing.
        $claimed = SocialReelComment::query()
            ->whereKey($comment->id)
            ->whereIn('status', [SocialReelComment::PENDING, SocialReelComment::FAILED])
            ->update(['status' => SocialReelComment::PUBLISHING, 'error' => null]);

        if ($claimed === 0) {
            return $this->result(true, 'publishing', $reel->permalink, 'Đang đăng comment lên Reels…');
        }

        $sent = $this->meta->postComment($reel->platform, (string) $reel->media_id, $comment->message);

        if (! $sent['ok']) {
            $comment->update(['status' => SocialReelComment::FAILED, 'error' => $sent['error']]);

            return $this->result(false, 'failed', $reel->permalink, 'Chưa đăng được comment lên Reels, vui lòng thử lại sau.');
        }

        $comment->update([
            'status' => SocialReelComment::PUBLISHED,
            'platform_comment_id' => $sent['comment_id'],
            'published_at' => now(),
        ]);

        SocialReel::query()->whereKey($reel->id)->increment('usage_count', 1, ['last_comment_at' => now()]);

        return $this->result(true, 'published', $reel->permalink, 'Đã comment link hoàn tiền lên Reels.');
    }

    /** Chữ thường, bỏ dấu tiếng Việt, gộp khoảng trắng. */
    private static function fold(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', mb_strtolower(\Illuminate\Support\Str::ascii($text))));
    }

    /** Chọn trong Reels của Affiliate ID mà link mang (Page đăng Reels phải liên kết với đúng ID đó). */
    private function pickReel(string $platform, ?string $productName, ?int $accountId): ?SocialReel
    {
        // So khớp không phân biệt hoa thường và dấu: "Nồi chiên" khớp "noi chien".
        $name = self::fold((string) $productName);

        /** @var Collection<int, SocialReel> $reels */
        $reels = $this->accounts->scopeReels(SocialReel::query(), $accountId)->usable()->where('platform', $platform)->get();

        // Reels đã đủ quota (kho "hết quota") không được chọn nữa, ở mọi cách chọn.
        $used = $this->quotaUsed($reels->modelKeys());
        $bonus = $this->rescue->bonus();
        $candidates = $this->candidates($reels, $used, $name, $this->pickMax() + $bonus);

        // Mọi Reels phù hợp đều đã đủ quota và chưa có Reels mới: tự nâng quota, báo Admin (ReelQuotaRescue).
        if ($candidates->isEmpty() && $this->candidates($reels, $used, $name, PHP_INT_MAX)->isNotEmpty()) {
            $bonus = $this->rescue->raise($bonus, $this->pickMax(), $reels->count(), $platform);
            $candidates = $this->candidates($reels, $used, $name, $this->pickMax() + $bonus);
        }

        if ($candidates->isEmpty()) {
            return null;
        }

        // Đang cứu hộ quota: chọn ngẫu nhiên trong các Reels hoạt động lại.
        if ($bonus > 0) {
            return $candidates->random();
        }

        if ($this->pickMode() === self::PICK_BALANCED) {
            // Cân bằng tần suất: Reels ít được dùng nhất, lâu chưa comment nhất.
            return $candidates
                ->sort(fn (SocialReel $a, SocialReel $b) => [$a->usage_count, $a->last_comment_at?->timestamp ?? 0, $a->id]
                    <=> [$b->usage_count, $b->last_comment_at?->timestamp ?? 0, $b->id])
                ->first();
        }

        // Lần lượt: dồn vào Reels thêm sớm nhất đến khi hết quota rồi sang Reels kế tiếp. Ngẫu nhiên: bất kỳ Reels còn quota.
        $ordered = $candidates->sortBy('id')->values();

        return $this->pickMode() === self::PICK_RANDOM ? $ordered->random() : $ordered->first();
    }

    /**
     * Reels còn quota (dưới $max) hợp với sản phẩm: khớp từ khoá, không thì Reels chung.
     *
     * @param  Collection<int, SocialReel>  $reels
     * @param  array<int, int>  $used
     * @return Collection<int, SocialReel>
     */
    private function candidates(Collection $reels, array $used, string $name, int $max): Collection
    {
        $reels = $reels->filter(fn (SocialReel $reel) => ($used[$reel->id] ?? 0) < $max);

        $matched = $reels->filter(function (SocialReel $reel) use ($name) {
            foreach ($reel->keywordList() as $keyword) {
                $keyword = self::fold($keyword);

                if ($name !== '' && $keyword !== '' && str_contains($name, $keyword)) {
                    return true;
                }
            }

            return false;
        });

        return $matched->isNotEmpty()
            ? $matched
            : $reels->filter(fn (SocialReel $reel) => $reel->keywordList() === []);
    }

    public function pickMode(): string
    {
        $mode = (string) Setting::get(self::PICK_MODE_KEY, self::PICK_BALANCED);

        return in_array($mode, self::PICK_MODES, true) ? $mode : self::PICK_BALANCED;
    }

    /** Quota: tổng số link (comment) tối đa mỗi Reels, áp dụng cho mọi cách chọn. */
    public function pickMax(): int
    {
        return max(1, min(self::MAX_PICK_MAX, (int) Setting::get(self::PICK_MAX_KEY, self::DEFAULT_PICK_MAX)));
    }

    /** Quota đang áp dụng = quota admin đặt + phần nâng tạm khi kho hết quota (ReelQuotaRescue). */
    public function quotaMax(): int
    {
        return min(self::MAX_PICK_MAX, $this->pickMax() + $this->rescue->bonus());
    }

    /** Đổi cách chọn Reels / quota. Kho "đang dùng" và "hết quota" tự phân loại lại theo quota mới. */
    public function configurePick(string $mode, int $max): void
    {
        Setting::set(self::PICK_MODE_KEY, in_array($mode, self::PICK_MODES, true) ? $mode : self::PICK_BALANCED);
        Setting::set(self::PICK_MAX_KEY, (string) max(1, min(self::MAX_PICK_MAX, $max)));
        // Admin tự đặt quota: bỏ phần nâng tạm.
        $this->rescue->reset('admin lưu cách chọn Reels');
    }

    /**
     * Số link đã xếp vào mỗi Reels, tính vào quota: comment thật đang chờ, đang đăng hoặc đã đăng
     * (không tính comment thử và comment lỗi).
     *
     * @param  list<int>|null  $reelIds  null = mọi Reels
     * @return array<int, int> reel_id => số link
     */
    public function quotaUsed(?array $reelIds = null): array
    {
        if ($reelIds === []) {
            return [];
        }

        return SocialReelComment::query()
            ->where('is_test', false)
            ->where('status', '!=', SocialReelComment::FAILED)
            ->when($reelIds !== null, fn (Builder $q) => $q->whereIn('social_reel_id', $reelIds))
            ->groupBy('social_reel_id')
            ->selectRaw('social_reel_id, COUNT(*) as used')
            ->pluck('used', 'social_reel_id')
            ->mapWithKeys(fn ($n, $id) => [(int) $id => (int) $n])
            ->all();
    }

    private function reachedDailyLimit(int $userId): bool
    {
        $limit = (int) config('services.meta.daily_limit_per_user', 20);

        return SocialReelComment::query()
            ->where('user_id', $userId)
            ->where('is_test', false)
            ->where('created_at', '>=', now()->startOfDay())
            ->count() >= $limit;
    }

    /**
     * @return array{ok: bool, status: string, reel_url: ?string, message: string}
     */
    private function result(bool $ok, string $status, ?string $reelUrl, string $message): array
    {
        return ['ok' => $ok, 'status' => $status, 'reel_url' => $reelUrl, 'message' => $message];
    }
}
