<?php

namespace App\Http\Middleware;

use App\Support\DomainVisitRecorder;
use App\Support\UsageEvents;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tên miền cũ (hoantien.xyz, www.hoantien.xyz) → chuyển sang hoantienpro.vn, giữ nguyên đường dẫn + query.
 *
 * Chỉ chuyển GET/HEAD của trang web. KHÔNG đụng tới:
 *  - /api/* (extension, worker, reel-bot, agent vẫn gọi tên miền cũ được),
 *  - /up (health check),
 *  - /auth/google/callback (callback OAuth phải về đúng host đã đăng ký với Google).
 * Dùng 302 (không phải 301) để trình duyệt không nhớ vĩnh viễn, dễ rút lại nếu cần.
 *
 * Chạy SAU StartSession (append nhóm web) để biết user nào còn mở web cũ: ghi
 * `domain_old_visit` / `domain_new_visit` vào usage_events (trang Thống kê truy cập).
 */
class RedirectToCanonicalHost
{
    public const CANONICAL_HOST = 'hoantienpro.vn';

    private const LEGACY_HOSTS = ['hoantien.xyz', 'www.hoantien.xyz'];

    /** Route trên tên miền mới: đặt cờ phiên rồi chuyển về đường dẫn gốc. */
    public const NOTICE_PATH = 'chuyen-ten-mien';

    /** Cờ phiên: user vừa được chuyển từ tên miền cũ sang. */
    public const SESSION_FLAG = 'domain_moved_notice';

    /** Cookie (do JS đặt khi bấm OK): đã xem thông báo, không hiện lại. */
    public const ACK_COOKIE = 'domain_moved_ack';

    /** Phiên: email Google (đã che bớt) của tài khoản user dùng ở tên miền cũ. */
    public const SESSION_EMAIL = 'domain_moved_email';

    /** Mã nhắc email chỉ dùng được trong bấy nhiêu giây sau khi chuyển. */
    public const HINT_TTL_SECONDS = 600;

    public function handle(Request $request, Closure $next): Response
    {
        $host = strtolower($request->getHost());
        $isPage = $request->isMethodSafe() && ! $request->is('api/*', 'up', 'auth/google/callback');

        if ($isPage && in_array($host, self::LEGACY_HOSTS, true)) {
            DomainVisitRecorder::record($request, UsageEvents::DOMAIN_OLD_VISIT);

            if (self::enabled()) {
                // Đi qua /chuyen-ten-mien để tên miền mới đánh dấu phiên "đến từ tên miền cũ"
                // (hiện bảng thông báo đổi tên miền một lần), rồi về đúng trang cũ.
                $target = 'https://'.self::CANONICAL_HOST.'/'.self::NOTICE_PATH.'?to='.rawurlencode($request->getRequestUri());

                // User đang đăng nhập ở tên miền cũ: kèm mã (mã hoá, hết hạn nhanh) để tên miền mới
                // nhắc đúng email Google họ đã dùng. Không đưa email thật lên URL.
                if ($request->user() !== null) {
                    $target .= '&h='.rawurlencode(Crypt::encryptString(json_encode([
                        'u' => $request->user()->getKey(),
                        't' => now()->timestamp,
                    ])));
                }

                return redirect()->away($target, 302);
            }
        }

        $response = $next($request);

        // Ghi sau khi xử lý xong để có user vừa đăng nhập (vd. trang đầu sau callback Google).
        if ($isPage && $host === self::CANONICAL_HOST) {
            DomainVisitRecorder::record($request, UsageEvents::DOMAIN_NEW_VISIT);
        }

        return $response;
    }

    /**
     * Chỉ bật khi callback Google đã trỏ về tên miền mới. Nếu callback còn ở tên miền cũ,
     * user đăng nhập Google xong có phiên ở tên miền cũ, chuyển sang tên miền mới sẽ mất
     * phiên và bị văng ra trang đăng nhập.
     */
    private static function enabled(): bool
    {
        $callbackHost = parse_url((string) config('services.google.redirect'), PHP_URL_HOST);

        return is_string($callbackHost) && strtolower($callbackHost) === self::CANONICAL_HOST;
    }
}
