<?php

namespace App\Services\Social;

use App\Models\LinkRequest;
use App\Models\SocialReel;
use App\Models\SocialReelComment;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;

/**
 * Comment link hoàn tiền của người dùng lên một Reels trong kho (Page/IG của HoanTien).
 *
 * - Mỗi link chỉ comment 1 lần / nền tảng (unique link_request_id + platform); bấm lại trả kết quả cũ.
 * - Chỉ chọn Reels đã xác minh + đang bật. Reels có từ khoá chỉ dùng khi tên sản phẩm khớp;
 *   Reels không từ khoá là Reels chung. Không có Reels phù hợp thì báo, không lấy Reels khác thay.
 * - Không đụng ví, đơn hàng hay tiền hoàn.
 */
class ReelCommentService
{
    public const MESSAGE_TEMPLATE = "Link tham khảo sản phẩm: {link}\nĐây là liên kết tiếp thị liên kết; HoanTien có thể nhận hoa hồng nếu anh/chị mua hàng qua liên kết này.";

    public function __construct(
        private readonly MetaGraphClient $meta,
        private readonly MetaConfig $config,
    ) {}

    public function enabled(): bool
    {
        return $this->config->enabled();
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

        return SocialReel::query()->usable()->distinct()->pluck('platform')
            ->filter(fn ($p) => $this->meta->configured($p))
            ->values()->all();
    }

    /**
     * @return array{ok: bool, status: string, reel_url: ?string, message: string}
     */
    public function commentForLink(LinkRequest $link, string $platform): array
    {
        if (! $this->enabled() || ! $this->meta->configured($platform)) {
            return $this->result(false, 'unavailable', null, 'Tính năng comment Reels chưa được bật.');
        }

        if (blank($link->affiliate_url) || $link->status !== 'completed') {
            return $this->result(false, 'unavailable', null, 'Link hoàn tiền chưa sẵn sàng.');
        }

        $comment = SocialReelComment::query()
            ->where('link_request_id', $link->id)
            ->where('platform', $platform)
            ->first();

        if ($comment === null) {
            if ($this->reachedDailyLimit($link->user_id)) {
                return $this->result(false, 'limited', null, 'Bạn đã dùng hết lượt comment Reels hôm nay, vui lòng thử lại ngày mai.');
            }

            $reel = $this->pickReel($platform, $link->product_name);

            if ($reel === null) {
                return $this->result(false, 'no_reel', null, 'Hiện chưa có Reels phù hợp cho sản phẩm này. Bạn vẫn dùng link hoàn tiền bình thường nhé.');
            }

            try {
                $comment = SocialReelComment::create([
                    'social_reel_id' => $reel->id,
                    'link_request_id' => $link->id,
                    'user_id' => $link->user_id,
                    'platform' => $platform,
                    'message' => str_replace('{link}', (string) $link->affiliate_url, self::MESSAGE_TEMPLATE),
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

    private function pickReel(string $platform, ?string $productName): ?SocialReel
    {
        $name = mb_strtolower((string) $productName);

        /** @var Collection<int, SocialReel> $reels */
        $reels = SocialReel::query()->usable()->where('platform', $platform)->get();

        $matched = $reels->filter(function (SocialReel $reel) use ($name) {
            foreach ($reel->keywordList() as $keyword) {
                if ($name !== '' && str_contains($name, $keyword)) {
                    return true;
                }
            }

            return false;
        });

        $candidates = $matched->isNotEmpty()
            ? $matched
            : $reels->filter(fn (SocialReel $reel) => $reel->keywordList() === []);

        // Cân bằng tần suất: Reels ít được dùng nhất, lâu chưa comment nhất.
        return $candidates
            ->sort(fn (SocialReel $a, SocialReel $b) => [$a->usage_count, $a->last_comment_at?->timestamp ?? 0, $a->id]
                <=> [$b->usage_count, $b->last_comment_at?->timestamp ?? 0, $b->id])
            ->first();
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
