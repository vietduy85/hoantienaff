<?php

namespace App\Services\Notifications;

use App\Models\AdminMessage;
use App\Models\AffiliateOrderItem;
use App\Models\CreditCard\UserCard;
use App\Models\LinkRequest;
use App\Models\PushSubscription;
use App\Models\UsageEvent;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\WalletTransaction;
use App\Services\Push\WebPushSender;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Admin gửi tin tới chuông thông báo của người dùng: tất cả / một nhóm / từng người.
 *
 * - Ghi thẳng một dòng user_notifications cho mỗi người nhận (dedupe_key "msg:{id}", insertOrIgnore
 *   ⇒ không trùng). Không cần queue hay lịch chạy. Dòng tự xoá sau 30 ngày như mọi thông báo chuông.
 * - Tuỳ chọn đẩy push tới thiết bị đã bật thông báo của người nhận.
 * - CHỈ ĐỌC dữ liệu đơn / ví / thẻ để chọn nhóm; không đụng luồng tiền.
 * - Định nghĩa nhóm giống ô thống kê ở Quản trị → Quản lý người dùng (UserController::userTotals).
 */
class AdminMessageService
{
    public const INACTIVE_DAYS = 7;

    public const ACTIVE_DAYS = 3;

    /** Nhóm "shopee_low_rate": hoa hồng sàn Shopee (shopee_commission_rate) của đơn. */
    public const LOW_RATE = '2.5';

    public const HIGH_RATE = '7.5';

    public const LOW_RATE_DAYS = 30;

    private const CHUNK = 500;

    public function __construct(
        private readonly WebPushSender $push,
    ) {}

    /** @return array<string, string> khoá nhóm => nhãn */
    public static function segments(): array
    {
        return [
            'link_users' => 'Đã tạo link',
            'buyers' => 'Đã mua đơn (có tiền hoàn về ví)',
            'never_link' => 'Chưa tạo link lần nào',
            'active' => 'Hoạt động trong '.self::ACTIVE_DAYS.' ngày',
            'inactive' => self::INACTIVE_DAYS.' ngày không quay lại',
            'card_users' => 'Đã thêm thẻ tín dụng',
            'push_users' => 'Đã bật thông báo trên điện thoại',
            'shopee_low_rate' => 'Có đơn Shopee '.self::LOW_RATE.'% trong '.self::LOW_RATE_DAYS.' ngày, chưa có đơn '.self::HIGH_RATE.'%',
        ];
    }

    /** @return Collection<int, int> id người dùng của nhóm */
    public function segmentIds(string $segment): Collection
    {
        $ids = match ($segment) {
            'link_users' => LinkRequest::query()->toBase()->distinct()->pluck('user_id'),
            'buyers' => WalletTransaction::query()->toBase()
                ->where('reference_type', 'affiliate_order_item')
                ->where('type', WalletTransaction::TYPE_CASHBACK)
                ->where('direction', WalletTransaction::DIRECTION_CREDIT)
                ->where('status', WalletTransaction::STATUS_COMPLETED)
                ->distinct()->pluck('user_id'),
            'never_link' => User::query()->toBase()
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('link_requests')->whereColumn('link_requests.user_id', 'users.id'))
                ->pluck('id'),
            'active' => $this->activeIds(),
            'inactive' => $this->inactiveIds(),
            'card_users' => $this->cardUserIds(),
            'push_users' => PushSubscription::query()->toBase()->distinct()->pluck('user_id'),
            'shopee_low_rate' => $this->shopeeLowRateIds(),
            default => collect(),
        };

        return $this->onlyExisting($ids);
    }

    /** @return array<string, int> */
    public function segmentCounts(): array
    {
        $counts = [];
        foreach (array_keys(self::segments()) as $key) {
            $counts[$key] = $this->segmentIds($key)->count();
        }

        return $counts;
    }

    /**
     * @param  list<int>  $userIds
     * @return Collection<int, int>
     */
    public function recipientIds(string $audience, ?string $segment, array $userIds = []): Collection
    {
        return match ($audience) {
            AdminMessage::AUDIENCE_ALL => User::query()->toBase()->whereNull('closed_at')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id),
            AdminMessage::AUDIENCE_SEGMENT => $segment !== null ? $this->segmentIds($segment) : collect(),
            AdminMessage::AUDIENCE_USERS => $this->onlyExisting(collect($userIds)),
            default => collect(),
        };
    }

    /**
     * Ghi tin vào chuông của từng người nhận (+ push nếu chọn). Gọi một lần sau khi tạo AdminMessage.
     *
     * @param  Collection<int, int>  $recipientIds
     */
    public function deliver(AdminMessage $message, Collection $recipientIds): void
    {
        $this->writeRows($message->dedupeKey(), $message, $recipientIds);

        $pushSent = $message->push ? $this->pushTo($recipientIds, $message) : 0;

        $message->forceFill([
            'recipient_count' => $recipientIds->count(),
            'push_sent' => $pushSent,
        ])->save();
    }

    /** Gửi thử vào chuông (và điện thoại nếu chọn) của chính Admin. Không lưu lịch sử. */
    public function sendTest(AdminMessage $draft, User $admin): int
    {
        $ids = collect([(int) $admin->id]);
        $this->writeRows('msgtest:'.now()->format('YmdHisv'), $draft, $ids);

        return $draft->push ? $this->pushTo($ids, $draft) : 0;
    }

    /** Thu hồi: gỡ tin khỏi chuông của mọi người nhận (push đã gửi thì không thu lại được). */
    public function revoke(AdminMessage $message): int
    {
        $deleted = UserNotification::query()
            ->where('kind', AdminMessage::KIND)
            ->where('dedupe_key', $message->dedupeKey())
            ->delete();

        $message->forceFill(['revoked_at' => now()])->save();

        return $deleted;
    }

    /**
     * Số người đã đọc của từng tin (đếm trên dòng chuông còn lưu — sau 30 ngày dòng tự xoá).
     *
     * @param  iterable<AdminMessage>  $messages
     * @return array<int, int> id tin => số đã đọc
     */
    public function readCounts(iterable $messages): array
    {
        $keys = [];
        foreach ($messages as $m) {
            $keys[$m->dedupeKey()] = $m->id;
        }
        if ($keys === []) {
            return [];
        }

        $rows = UserNotification::query()->toBase()
            ->where('kind', AdminMessage::KIND)
            ->whereIn('dedupe_key', array_keys($keys))
            ->whereNotNull('read_at')
            ->selectRaw('dedupe_key, COUNT(*) as c')
            ->groupBy('dedupe_key')
            ->pluck('c', 'dedupe_key');

        $out = [];
        foreach ($keys as $key => $id) {
            $out[$id] = (int) ($rows[$key] ?? 0);
        }

        return $out;
    }

    /** Link trong app (bắt đầu bằng "/" hoặc cùng tên miền) mở cùng tab; link ngoài mở tab mới. */
    public static function isExternal(?string $url): bool
    {
        if ($url === null || $url === '' || str_starts_with($url, '/') && ! str_starts_with($url, '//')) {
            return false;
        }

        $host = parse_url($url, PHP_URL_HOST);
        $appHost = parse_url((string) config('app.url'), PHP_URL_HOST);

        return ! is_string($host) || ! is_string($appHost) || strcasecmp($host, $appHost) !== 0;
    }

    /** @param  Collection<int, int>  $ids */
    private function writeRows(string $key, AdminMessage $message, Collection $ids): void
    {
        $now = now();
        $base = [
            'dedupe_key' => $key,
            'category' => UserNotification::CATEGORY_AFF,
            'kind' => AdminMessage::KIND,
            'icon' => filled($message->icon) ? $message->icon : AdminMessage::DEFAULT_ICON,
            'title' => mb_substr($message->title, 0, 255),
            'body' => filled($message->body) ? $message->body : null,
            'url' => filled($message->url) ? mb_substr($message->url, 0, 500) : null,
            'external' => self::isExternal($message->url),
            'read_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        foreach ($ids->chunk(self::CHUNK) as $chunk) {
            UserNotification::query()->insertOrIgnore(
                $chunk->map(fn ($id) => ['user_id' => (int) $id] + $base)->values()->all()
            );
        }
    }

    /** @param  Collection<int, int>  $ids  Trả về số thiết bị nhận thành công. */
    private function pushTo(Collection $ids, AdminMessage $message): int
    {
        if (! $this->push->isConfigured()) {
            return 0;
        }

        $sent = 0;
        $url = filled($message->url)
            ? (str_starts_with((string) $message->url, '/') ? url((string) $message->url) : (string) $message->url)
            : route('dashboard');

        foreach ($ids->chunk(self::CHUNK) as $chunk) {
            try {
                $devices = PushSubscription::query()->whereIn('user_id', $chunk->all())->get();
                $sent += $this->push->send($devices, $message->title, (string) $message->body, $url);
            } catch (Throwable $e) {
                Log::warning('Không đẩy được tin Admin', ['message_id' => $message->id, 'error' => $e->getMessage()]);
            }
        }

        return $sent;
    }

    /** @return Collection<int, int> */
    private function activeIds(): Collection
    {
        $from = now()->subDays(self::ACTIVE_DAYS)->toDateTimeString();

        return UsageEvent::query()->toBase()->where('occurred_at', '>=', $from)->distinct()->pluck('user_id')
            ->merge(LinkRequest::query()->toBase()->where('created_at', '>=', $from)->distinct()->pluck('user_id'));
    }

    /** Tài khoản tạo trước N ngày và không có lượt truy cập / tạo link nào trong N ngày gần đây. */
    private function inactiveIds(): Collection
    {
        $cutoff = now()->subDays(self::INACTIVE_DAYS)->toDateTimeString();

        return User::query()->toBase()
            ->where('created_at', '<', $cutoff)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('usage_events')
                ->whereColumn('usage_events.user_id', 'users.id')
                ->where('usage_events.occurred_at', '>=', $cutoff))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('link_requests')
                ->whereColumn('link_requests.user_id', 'users.id')
                ->where('link_requests.created_at', '>=', $cutoff))
            ->pluck('id');
    }

    /**
     * Có đơn Shopee hoa hồng sàn 2.5% đặt trong 30 ngày gần đây (mọi trạng thái)
     * và chưa từng có đơn Shopee 7.5% nào.
     */
    private function shopeeLowRateIds(): Collection
    {
        $from = now()->subDays(self::LOW_RATE_DAYS)->toDateTimeString();

        return AffiliateOrderItem::query()->toBase()
            ->from('affiliate_order_items as o')
            ->where('o.platform', 'Shopee')
            ->whereNotNull('o.user_id')
            ->where('o.ordered_at', '>=', $from)
            ->where('o.shopee_commission_rate', self::LOW_RATE)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('affiliate_order_items as h')
                ->whereColumn('h.user_id', 'o.user_id')
                ->where('h.platform', 'Shopee')
                ->where('h.shopee_commission_rate', self::HIGH_RATE))
            ->distinct()
            ->pluck('o.user_id');
    }

    /** Thẻ nằm ở DB riêng (connection creditcard) ⇒ lấy id rồi lọc lại theo bảng users. */
    private function cardUserIds(): Collection
    {
        try {
            return UserCard::query()->distinct()->pluck('user_id');
        } catch (Throwable $e) {
            Log::warning('Không đọc được danh sách người dùng thẻ', ['error' => $e->getMessage()]);

            return collect();
        }
    }

    /**
     * @param  Collection<int, mixed>  $ids
     * @return Collection<int, int>
     */
    private function onlyExisting(Collection $ids): Collection
    {
        $ids = $ids->filter(fn ($id) => is_numeric($id) && (int) $id > 0)->map(fn ($id) => (int) $id)->unique()->values();

        if ($ids->isEmpty()) {
            return $ids;
        }

        return $ids->chunk(1000)
            ->flatMap(fn ($chunk) => User::query()->toBase()->whereIn('id', $chunk->all())->whereNull('closed_at')->pluck('id'))
            ->map(fn ($id) => (int) $id)
            ->sort()
            ->values();
    }
}
