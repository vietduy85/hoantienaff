<?php

namespace App\Jobs;

use App\Services\Social\MetaGraphClient;
use App\Services\Social\ReelBotService;
use App\Support\LinkEnrichment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Chế độ "API Facebook": đăng một lô hàng chờ Reels qua Graph API rồi tự hẹn lần chạy kế tiếp
 * (đủ nhịp "cách nhau" / sang ngày mới). Hàng chờ trống thì dừng, có link mới sẽ được đánh thức lại.
 *
 * Chạy trên worker queue `link-enrich` sẵn có. Chỉ một job chờ tại một thời điểm (unique),
 * khoá nhả khi job bắt đầu chạy để job tự hẹn lần kế tiếp được.
 */
class PostReelQueueViaApi implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    /** Hẹn tối đa 1 giờ rồi kiểm tra lại (đổi nhịp / sang ngày mới). */
    private const MAX_DELAY = 3600;

    public int $uniqueFor = self::MAX_DELAY + 300;

    public function handle(ReelBotService $bot, MetaGraphClient $meta): void
    {
        $result = $bot->postViaApi($meta);

        if (! $bot->api() || $result['action'] === 'idle' || ! LinkEnrichment::viaQueue()) {
            return;
        }

        $delay = $result['action'] === 'wait' ? (int) $result['retry_after'] : $bot->interval();

        self::dispatch()->onQueue(LinkEnrichment::QUEUE)->delay(now()->addSeconds(max(1, min(self::MAX_DELAY, $delay))));
    }
}
