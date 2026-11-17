<?php

namespace App\Support;

use App\Models\User;
use App\Services\UiVersionService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Ghi nhận người dùng đang mở trang phiên bản cũ (để Admin nhắc họ tải lại).
 *
 * Trang chủ mọi phiên bản đều gọi GET /csrf-token khi mở / quay lại tab và POST /link-requests khi tạo link;
 * từ bản này trang gửi kèm X-UI-Build. Thiếu hoặc khác mã hiện tại ⇒ trang cũ; đúng mã ⇒ đã sang bản mới.
 * Chỉ lưu cache (không cần bảng): mỗi user 1 bản ghi, giữ KEEP_DAYS ngày.
 */
class StalePages
{
    private const INDEX_KEY = 'stale-pages:users';

    private const KEEP_DAYS = 14;

    public const SOURCE_OPEN = 'open';

    public const SOURCE_LINK = 'link';

    public function __construct(private readonly UiVersionService $ui) {}

    /** @return bool true nếu request đến từ trang cũ. */
    public function observe(Request $request, string $source): bool
    {
        $user = $request->user();
        $current = $this->ui->buildFor($user);
        $sent = (string) $request->header('X-UI-Build', '');
        $stale = $sent !== $current;

        if ($user === null) {
            return $stale;
        }

        $key = 'stale-pages:'.$user->id;
        $entry = Cache::get($key);
        $now = now()->timestamp;

        if ($stale) {
            $entry = [
                'stale_at' => $now,
                'fresh_at' => $entry['fresh_at'] ?? null,
                'source' => $source,
                'page_build' => $sent === '' ? null : $sent,
                'device' => self::device((string) $request->userAgent()),
            ];
            $ids = Cache::get(self::INDEX_KEY, []);
            if (! in_array($user->id, $ids, true)) {
                $ids[] = $user->id;
                Cache::put(self::INDEX_KEY, $ids, now()->addDays(self::KEEP_DAYS));
            }
        } elseif ($entry !== null) {
            // Chỉ cần ghi khi user từng có trang cũ (để biết đã sang bản mới chưa).
            $entry['fresh_at'] = $now;
        } else {
            return false;
        }

        Cache::put($key, $entry, now()->addDays(self::KEEP_DAYS));

        return $stale;
    }

    /**
     * Người dùng gặp trang cũ trong KEEP_DAYS ngày, người còn đang dùng bản cũ lên trước.
     *
     * @return Collection<int, array{user: User, stale_at: \Illuminate\Support\Carbon, fresh_at: ?\Illuminate\Support\Carbon, still_stale: bool, source: string, page_build: ?string, device: string}>
     */
    public function recent(): Collection
    {
        $ids = Cache::get(self::INDEX_KEY, []);
        $users = User::whereIn('id', $ids)->get()->keyBy('id');

        return collect($ids)
            ->map(function (int $id) use ($users) {
                $entry = Cache::get('stale-pages:'.$id);
                if ($entry === null || ! $users->has($id)) {
                    return null;
                }
                $fresh = $entry['fresh_at'] !== null && $entry['fresh_at'] >= $entry['stale_at'];

                return [
                    'user' => $users[$id],
                    'stale_at' => \Illuminate\Support\Carbon::createFromTimestamp($entry['stale_at']),
                    'fresh_at' => $entry['fresh_at'] !== null ? \Illuminate\Support\Carbon::createFromTimestamp($entry['fresh_at']) : null,
                    'still_stale' => ! $fresh,
                    'source' => $entry['source'],
                    'page_build' => $entry['page_build'],
                    'device' => $entry['device'],
                ];
            })
            ->filter()
            ->sortBy([['still_stale', 'desc'], fn ($a, $b) => $b['stale_at'] <=> $a['stale_at']])
            ->values();
    }

    /** Nhãn thiết bị ngắn gọn để biết hướng dẫn theo trình duyệt nào (không lưu nguyên User-Agent). */
    public static function device(string $ua): string
    {
        $os = match (true) {
            str_contains($ua, 'iPhone') || str_contains($ua, 'iPad') => 'iPhone',
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Mac OS') => 'Mac',
            default => 'Khác',
        };
        $browser = match (true) {
            str_contains($ua, 'Zalo') => 'Zalo',
            str_contains($ua, 'FBAN') || str_contains($ua, 'FBAV') => 'Facebook',
            str_contains($ua, 'CriOS') || (str_contains($ua, 'Chrome') && ! str_contains($ua, 'Edg')) => 'Chrome',
            str_contains($ua, 'Edg') => 'Edge',
            str_contains($ua, 'Safari') => 'Safari',
            default => 'trình duyệt khác',
        };

        return $os.' · '.$browser;
    }
}
