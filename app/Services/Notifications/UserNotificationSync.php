<?php

namespace App\Services\Notifications;

use App\Models\AffiliateOrderItem;
use App\Models\Announcement;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\WalletTransaction;
use App\Models\WithdrawRequest;
use App\Services\WalletService;
use App\Services\WelcomeNoticeService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Dựng thông báo ở chuông từ dữ liệu SẴN CÓ — CHỈ ĐỌC đơn hàng / ví / rút tiền / thẻ, không sửa
 * luồng tiền nào. Không cần lịch chạy: gọi khi user mở web (tối đa 5 phút/lần cho sự kiện
 * hoàn tiền, 1 lần/ngày cho sự kiện thẻ). Mỗi sự kiện chỉ ghi MỘT dòng nhờ unique
 * (user_id, dedupe_key) ⇒ đồng bộ đơn lặp lại không sinh thông báo trùng.
 *
 * Bật dần: khi Setting `notices.events.enabled` ≠ 'true' chỉ Admin có thông báo sự kiện (xem trước).
 * Khi bật: user thường chỉ nhận sự kiện từ mốc `notices.events.since` (không dội lại sự kiện cũ).
 */
class UserNotificationSync
{
    public const AFF_THROTTLE_SECONDS = 300;

    /** Số dư ví dưới mức này sau một lần trừ phí AI ⇒ nhắc "ví sắp hết" (đồng). */
    public const AI_LOW_BALANCE = 200;

    /** Đơn hủy chỉ thông báo khi đặt trong N ngày gần đây (đơn cũ được đồng bộ lại không báo). */
    public const CANCEL_LOOKBACK_DAYS = 60;

    /** Giới hạn mỗi loại mỗi lần quét. */
    private const LIMIT = 50;

    public function __construct(
        private readonly WelcomeNoticeService $welcome,
        private readonly CardNotificationScanner $cards,
        private readonly WalletService $wallet,
    ) {}

    public function eventsEnabled(): bool
    {
        return Setting::get(Setting::EVENT_NOTICES_ENABLED, 'false') === 'true';
    }

    public function eventsVisibleFor(User $user): bool
    {
        return $this->eventsEnabled() || $user->isAdmin();
    }

    /** Mốc bắt đầu nhận sự kiện của user: không sớm hơn 30 ngày; khi đã bật thì không sớm hơn mốc bật. */
    public function since(User $user): Carbon
    {
        $floor = now()->subDays(UserNotification::KEEP_DAYS);

        if (! $this->eventsEnabled()) {
            return $floor; // Admin xem trước: lấy đủ 30 ngày gần nhất để có dữ liệu mà xem.
        }

        $raw = Setting::get(Setting::EVENT_NOTICES_SINCE);
        $since = $raw ? Carbon::parse((string) $raw) : $floor;

        return $since->greaterThan($floor) ? $since : $floor;
    }

    /** Gọi khi render chuông. Tự giới hạn tần suất; lỗi chỉ ghi log, không bao giờ làm hỏng trang. */
    public function syncIfDue(User $user): void
    {
        try {
            if (Cache::add('unotif:aff:'.$user->id, 1, self::AFF_THROTTLE_SECONDS)) {
                $this->syncNow($user);
            }

            if ($this->eventsVisibleFor($user)
                && Cache::add('unotif:card:'.$user->id.':'.now()->toDateString(), 1, 86400)) {
                $this->cards->sync($user, $this);
            }
        } catch (Throwable $e) {
            Log::warning('Không dựng được thông báo chuông', ['user_id' => $user->id, 'error' => $e->getMessage()]);
        }
    }

    /** Quét ngay (không giới hạn tần suất) phần chào mừng + sự kiện hoàn tiền/ví. */
    public function syncNow(User $user): void
    {
        unset($this->known[$user->id]); // nạp lại khoá mới nhất cho lần quét này
        $this->syncWelcome($user);
        $this->syncAppInstallNotice($user);

        if ($this->eventsVisibleFor($user)) {
            $since = $this->since($user);
            $this->syncNewOrders($user, $since);
            $this->syncCancelledOrders($user, $since);
            $this->syncWalletTransactions($user, $since);
            $this->syncWithdrawals($user, $since);
            $this->syncAnnouncements($user, $since);
        }

        UserNotification::query()
            ->where('user_id', $user->id)
            ->where('created_at', '<', now()->subDays(UserNotification::KEEP_DAYS))
            ->delete();
    }

    /**
     * Ghi một thông báo. `$refresh` = cập nhật nội dung (và đánh dấu chưa đọc lại) khi số liệu
     * của cùng sự kiện thay đổi, ví dụ đơn nhiều sản phẩm được cộng tiền hoàn làm nhiều lần.
     *
     * @param  array{category: string, kind: string, icon?: string, title: string, body?: ?string, url?: ?string, external?: bool}  $attrs
     */
    public function put(User $user, string $key, array $attrs, Carbon|\DateTimeInterface $at, bool $refresh = false): void
    {
        $attrs += ['icon' => null, 'body' => null, 'url' => null, 'external' => false];
        $at = Carbon::instance($at);

        // Đã có thông báo cho sự kiện này (khoá nạp sẵn một lần) ⇒ khỏi ghi lại, trừ khi cần cập nhật số liệu.
        $known = $this->knownKeys($user);
        if (! $refresh && isset($known[$key])) {
            return;
        }
        $this->known[$user->id][$key] = true;

        if ($refresh && isset($known[$key])) {
            $existing = UserNotification::query()->where('user_id', $user->id)->where('dedupe_key', $key)->first();

            if ($existing !== null) {
                if ($existing->title !== $attrs['title'] || $existing->body !== $attrs['body']) {
                    $existing->forceFill($attrs + ['created_at' => $at, 'read_at' => null])->save();
                }

                return;
            }
        }

        UserNotification::query()->insertOrIgnore([[
            'user_id' => $user->id,
            'dedupe_key' => $key,
            'category' => $attrs['category'],
            'kind' => $attrs['kind'],
            'icon' => $attrs['icon'],
            'title' => mb_substr($attrs['title'], 0, 255),
            'body' => $attrs['body'],
            'url' => $attrs['url'] !== null ? mb_substr($attrs['url'], 0, 500) : null,
            'external' => (bool) $attrs['external'],
            'read_at' => null,
            'created_at' => $at,
            'updated_at' => now(),
        ]]);
    }

    /** @var array<int, array<string, true>> khoá thông báo đã có của từng user (nạp một lần mỗi tiến trình). */
    private array $known = [];

    /** @return array<string, true> */
    private function knownKeys(User $user): array
    {
        return $this->known[$user->id] ??= UserNotification::query()
            ->where('user_id', $user->id)
            ->pluck('dedupe_key')
            ->mapWithKeys(fn ($k) => [$k => true])
            ->all();
    }

    public static function money(mixed $amount): string
    {
        return number_format((float) $amount, 0, ',', '.').'đ';
    }

    private function syncWelcome(User $user): void
    {
        foreach ($this->welcome->notices($user) as $notice) {
            $isBonus = str_starts_with($notice['id'], 'welcome-bonus');
            $this->put($user, $isBonus ? 'welcome-bonus' : 'welcome', [
                'category' => $isBonus ? UserNotification::CATEGORY_CARD : UserNotification::CATEGORY_AFF,
                'kind' => $isBonus ? 'welcome_bonus' : 'welcome',
                'icon' => $notice['icon'],
                'title' => $notice['title'],
                'body' => $notice['body'],
                'url' => $notice['url'],
            ], $notice['preview'] || $user->created_at === null ? now() : $user->created_at);
        }
    }

    /**
     * Báo cho MỌI user: đã cài được app ra màn hình (mở bài hướng dẫn). Chỉ tạo trong
     * KEEP_DAYS ngày kể từ APP_INSTALL_NOTICE_FROM ⇒ dòng tự xoá sau 30 ngày không bị tạo lại.
     */
    public const APP_INSTALL_NOTICE_FROM = '2026-11-23 00:00:00';

    private function syncAppInstallNotice(User $user): void
    {
        $from = Carbon::parse(self::APP_INSTALL_NOTICE_FROM);
        if (! config('pwa.enabled') || now()->lessThan($from) || now()->greaterThan($from->copy()->addDays(UserNotification::KEEP_DAYS))) {
            return;
        }

        $this->put($user, 'app-install', [
            'category' => UserNotification::CATEGORY_AFF,
            'kind' => 'app_install',
            'icon' => '📲',
            'title' => 'Đã có thể cài HoanTienPro.VN ra màn hình điện thoại',
            'body' => 'Mở nhanh như ứng dụng và nhận thông báo đơn hàng, tiền hoàn ngay trên điện thoại. Bấm để xem hướng dẫn cho iPhone, Android và máy tính.',
            'url' => route('guide.show', 'cai-dat-app'),
        ], now());
    }

    /** A1 — Ghi nhận đơn mới (gộp theo đơn: một đơn nhiều sản phẩm = 1 thông báo). */
    private function syncNewOrders(User $user, Carbon $since): void
    {
        $orders = AffiliateOrderItem::query()
            ->where('user_id', $user->id)
            ->whereNotNull('order_id')
            ->where('created_at', '>=', $since)
            ->groupBy('platform', 'order_id')
            ->selectRaw('platform, order_id, MIN(created_at) as first_at, SUM(order_amount) as amount, SUM(cashback_amount) as cashback, MIN(shop_name) as shop')
            ->orderByDesc('first_at')
            ->limit(self::LIMIT)
            ->get();

        foreach ($orders as $o) {
            $parts = ['Giá trị '.self::money($o->amount)];
            if ((float) $o->cashback > 0) {
                $parts[] = 'dự kiến hoàn '.self::money($o->cashback);
            }
            if ($o->shop) {
                $parts[] = $o->shop;
            }

            $this->put($user, 'order-new:'.$o->platform.':'.$o->order_id, [
                'category' => UserNotification::CATEGORY_AFF,
                'kind' => 'order_new',
                'icon' => '🛍️',
                'title' => 'Đã ghi nhận đơn '.$o->platform.' #'.$o->order_id,
                'body' => implode(' · ', $parts),
                'url' => route('orders.show', $o->order_id),
            ], Carbon::parse($o->first_at));
        }
    }

    /** A3 — Đơn bị hủy / không được tính hoa hồng (mọi sản phẩm của đơn đều "Đã hủy"). */
    private function syncCancelledOrders(User $user, Carbon $since): void
    {
        $invalidSql = AffiliateOrderItem::commissionInvalidSql();
        $cancelled = AffiliateOrderItem::STATUS_CANCELLED;

        $orders = AffiliateOrderItem::query()
            ->where('user_id', $user->id)
            ->whereNotNull('order_id')
            ->where('updated_at', '>=', $since)
            ->where('ordered_at', '>=', now()->subDays(self::CANCEL_LOOKBACK_DAYS))
            ->groupBy('platform', 'order_id')
            ->selectRaw("platform, order_id, MAX(updated_at) as changed_at, MAX({$invalidSql}) as invalid")
            ->havingRaw('SUM(CASE WHEN affiliate_status = ? THEN 0 ELSE 1 END) = 0', [$cancelled])
            ->orderByDesc('changed_at')
            ->limit(self::LIMIT)
            ->get();

        foreach ($orders as $o) {
            $invalid = (int) $o->invalid === 1;
            $this->put($user, 'order-cancel:'.$o->platform.':'.$o->order_id, [
                'category' => UserNotification::CATEGORY_AFF,
                'kind' => 'order_cancelled',
                'icon' => '⚠️',
                'title' => $invalid
                    ? 'Đơn '.$o->platform.' #'.$o->order_id.' không được tính hoa hồng'
                    : 'Đơn '.$o->platform.' #'.$o->order_id.' đã bị hủy',
                'body' => $invalid
                    ? 'Sàn không trả hoa hồng cho đơn này nên đơn không được hoàn tiền.'
                    : 'Đơn đã hủy hoặc hoàn hàng nên không được hoàn tiền.',
                'url' => route('orders.show', $o->order_id),
            ], Carbon::parse($o->changed_at));
        }
    }

    /** A2 tiền hoàn vào ví, A3 thu hồi tiền hoàn, A7 thưởng giới thiệu, A8 điều chỉnh ví, B7 ví AI sắp hết. */
    private function syncWalletTransactions(User $user, Carbon $since): void
    {
        $txs = WalletTransaction::query()
            ->where('user_id', $user->id)
            ->where('status', WalletTransaction::STATUS_COMPLETED)
            ->where('created_at', '>=', $since)
            ->where(function ($q) {
                $q->whereIn('type', [WalletTransaction::TYPE_CASHBACK, WalletTransaction::TYPE_REFUND, WalletTransaction::TYPE_REFERRAL])
                    ->orWhere(fn ($w) => $w->where('type', WalletTransaction::TYPE_ADJUSTMENT)
                        ->whereIn('reference_type', ['manual', 'gemini_usage_log', 'gemini_settlement']));
            })
            ->orderBy('id')
            ->limit(500)
            ->get(['id', 'type', 'direction', 'amount', 'balance_after', 'reference_type', 'reference_id', 'description', 'created_at']);

        // Gộp tiền hoàn / thu hồi theo ĐƠN (một đơn nhiều sản phẩm có nhiều giao dịch).
        $itemIds = $txs->where('reference_type', 'affiliate_order_item')->pluck('reference_id')->unique()->all();
        $items = $itemIds === [] ? collect() : AffiliateOrderItem::query()
            ->whereIn('id', $itemIds)->where('user_id', $user->id)
            ->get(['id', 'order_id', 'platform'])->keyBy('id');

        $byOrder = [];
        foreach ($txs as $tx) {
            if (! in_array($tx->type, [WalletTransaction::TYPE_CASHBACK, WalletTransaction::TYPE_REFUND], true)
                || $tx->reference_type !== 'affiliate_order_item') {
                continue;
            }
            $item = $items->get((int) $tx->reference_id);
            if ($item === null) {
                continue;
            }
            $k = $tx->type.'|'.$item->platform.'|'.$item->order_id;
            $byOrder[$k] ??= ['type' => $tx->type, 'platform' => $item->platform, 'order_id' => $item->order_id, 'amount' => 0.0, 'at' => $tx->created_at];
            $byOrder[$k]['amount'] += (float) $tx->amount;
            $byOrder[$k]['at'] = $tx->created_at;
        }

        foreach ($byOrder as $o) {
            $isCredit = $o['type'] === WalletTransaction::TYPE_CASHBACK;
            $this->put($user, ($isCredit ? 'cashback:' : 'reverse:').$o['platform'].':'.$o['order_id'], [
                'category' => UserNotification::CATEGORY_AFF,
                'kind' => $isCredit ? 'cashback_credited' : 'cashback_reversed',
                'icon' => $isCredit ? '💰' : '↩️',
                'title' => $isCredit
                    ? '+'.self::money($o['amount']).' tiền hoàn đơn #'.$o['order_id'].' đã vào ví'
                    : 'Thu hồi '.self::money($o['amount']).' tiền hoàn đơn #'.$o['order_id'],
                'body' => $isCredit
                    ? 'Đơn '.$o['platform'].' đã hoàn thành. Xem số dư trong Ví tiền.'
                    : 'Đơn bị hủy hoặc hoàn hàng sau khi đã cộng tiền hoàn.',
                'url' => $isCredit ? route('wallet.index') : route('orders.show', $o['order_id']),
            ], Carbon::parse($o['at']), refresh: true);
        }

        $lowAiTx = null;
        foreach ($txs as $tx) {
            if (in_array($tx->reference_type, \App\Models\Referral::BONUS_REFERENCE_TYPES, true)) {
                // Thưởng / thu hồi thưởng theo đơn (luật 75% bạn mới, 25% người giới thiệu).
                $credit = $tx->direction === WalletTransaction::DIRECTION_CREDIT;
                $isNewUser = $tx->reference_type === \App\Models\Referral::REF_NEW_USER_BONUS;
                $this->put($user, 'tx:'.$tx->id, [
                    'category' => UserNotification::CATEGORY_AFF,
                    'kind' => $credit ? 'referral_bonus' : 'referral_bonus_reversed',
                    'icon' => $credit ? ($isNewUser ? '🎁' : '🤝') : '↩️',
                    'title' => $credit
                        ? '+'.self::money($tx->amount).($isNewUser ? ' thưởng bạn mới' : ' thưởng giới thiệu bạn bè')
                        : 'Thu hồi '.self::money($tx->amount).' thưởng giới thiệu',
                    'body' => $credit
                        ? (string) $tx->description.'. Xem trong Ví tiền.'
                        : 'Đơn được thưởng đã bị hoàn/huỷ nên phần thưởng của đơn này bị thu hồi.',
                    'url' => route($isNewUser || ! $credit ? 'wallet.index' : 'referrals.index'),
                ], Carbon::parse($tx->created_at));
            } elseif ($tx->type === WalletTransaction::TYPE_REFERRAL && $tx->direction === WalletTransaction::DIRECTION_CREDIT) {
                $this->put($user, 'tx:'.$tx->id, [
                    'category' => UserNotification::CATEGORY_AFF,
                    'kind' => 'referral_bonus',
                    'icon' => '🤝',
                    'title' => '+'.self::money($tx->amount).' thưởng giới thiệu bạn bè',
                    'body' => 'Người bạn giới thiệu đã mua sắm qua HoanTienPro.VN. Cảm ơn bạn!',
                    'url' => route('referrals.index'),
                ], Carbon::parse($tx->created_at));
            } elseif ($tx->type === WalletTransaction::TYPE_ADJUSTMENT && $tx->reference_type === 'manual') {
                $credit = $tx->direction === WalletTransaction::DIRECTION_CREDIT;
                $this->put($user, 'tx:'.$tx->id, [
                    'category' => UserNotification::CATEGORY_AFF,
                    'kind' => 'wallet_adjusted',
                    'icon' => $credit ? '➕' : '➖',
                    'title' => ($credit ? 'Ví được cộng ' : 'Ví bị trừ ').self::money($tx->amount),
                    'body' => trim((string) $tx->description) !== '' ? 'Lý do: '.trim((string) $tx->description) : 'Điều chỉnh số dư bởi quản trị viên.',
                    'url' => route('wallet.index'),
                ], Carbon::parse($tx->created_at));
            } elseif ($tx->type === WalletTransaction::TYPE_ADJUSTMENT
                && $tx->direction === WalletTransaction::DIRECTION_DEBIT
                && (float) $tx->balance_after < self::AI_LOW_BALANCE) {
                $lowAiTx = $tx; // lấy lần trừ phí AI gần nhất làm số dư xuống thấp
            }
        }

        if ($lowAiTx !== null) {
            $balance = $this->wallet->getAvailableBalance($user);
            if ($balance < self::AI_LOW_BALANCE) {
                $at = Carbon::parse($lowAiTx->created_at);
                $this->put($user, 'ai-low:'.$at->format('o-W'), [
                    'category' => UserNotification::CATEGORY_CARD,
                    'kind' => 'ai_balance_low',
                    'icon' => '🔋',
                    'title' => 'Số dư ví sắp hết: còn '.self::money(max(0, $balance)),
                    'body' => 'Nhập giao dịch thẻ bằng giọng nói/hình ảnh cần tối thiểu '
                        .self::money(config('services.gemini.min_balance_per_file', 30))
                        .'/ảnh. Mua sắm qua link hoàn tiền để có thêm số dư.',
                    'url' => route('wallet.index'),
                ], $at);
            }
        }
    }

    /** A5 rút tiền thành công, A6 rút tiền bị từ chối. */
    private function syncWithdrawals(User $user, Carbon $since): void
    {
        $requests = WithdrawRequest::query()
            ->where('user_id', $user->id)
            ->whereIn('status', [WithdrawRequest::STATUS_PAID, WithdrawRequest::STATUS_REJECTED])
            ->where('processed_at', '>=', $since)
            ->orderByDesc('processed_at')
            ->limit(self::LIMIT)
            ->get(['id', 'amount', 'bank_name', 'bank_account', 'status', 'note', 'processed_at']);

        foreach ($requests as $r) {
            $paid = $r->status === WithdrawRequest::STATUS_PAID;
            $last4 = mb_substr(preg_replace('/\D/', '', (string) $r->bank_account), -4);
            $this->put($user, 'withdraw:'.$r->id, [
                'category' => UserNotification::CATEGORY_AFF,
                'kind' => $paid ? 'withdraw_paid' : 'withdraw_rejected',
                'icon' => $paid ? '✅' : '❌',
                'title' => $paid
                    ? 'Rút tiền thành công '.self::money($r->amount)
                    : 'Yêu cầu rút '.self::money($r->amount).' bị từ chối',
                'body' => $paid
                    ? 'Đã chuyển khoản về '.trim($r->bank_name.($last4 !== '' ? ' ••'.$last4 : '')).'.'
                    : (trim((string) $r->note) !== '' ? 'Lý do: '.trim((string) $r->note).'. ' : '').'Số tiền vẫn còn trong ví của bạn.',
                'url' => route('wallet.index'),
            ], Carbon::parse($r->processed_at));
        }
    }

    /** A9 — Thông báo Admin đăng ở "Thông báo trang chủ" (đang hiển thị, đăng sau mốc) cũng lên chuông. */
    private function syncAnnouncements(User $user, Carbon $since): void
    {
        $announcements = Announcement::query()->current()
            ->where(fn ($q) => $q->where('start_at', '>=', $since)
                ->orWhere(fn ($w) => $w->whereNull('start_at')->where('created_at', '>=', $since)))
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        foreach ($announcements as $a) {
            $linkText = trim((string) $a->link_text) !== '' ? trim((string) $a->link_text) : Announcement::DEFAULT_LINK_TEXT;
            $text = trim(str_replace(Announcement::LINK_PLACEHOLDER, $a->url ? $linkText : '', (string) $a->content));
            $icon = trim((string) $a->icon);

            $this->put($user, 'announce:'.$a->id, [
                'category' => UserNotification::CATEGORY_AFF,
                'kind' => 'announcement',
                'icon' => $icon !== '' && mb_strlen($icon) <= 4 ? $icon : '📢',
                'title' => mb_strimwidth($text, 0, 200, '…'),
                'body' => null,
                'url' => $a->url ? route('announcements.click', $a->id) : null,
                'external' => (bool) $a->open_new_tab,
            ], $a->start_at ?? $a->created_at);
        }
    }
}
