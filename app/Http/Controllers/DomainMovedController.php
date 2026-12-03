<?php

namespace App\Http\Controllers;

use App\Http\Middleware\RedirectToCanonicalHost;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;

/**
 * Điểm đến khi user bị chuyển từ hoantien.xyz sang hoantienpro.vn.
 * Đánh dấu phiên để hiện bảng "đã đổi tên miền" (một lần), rồi về đúng trang user định mở.
 * Nếu user đang đăng nhập ở tên miền cũ (có mã `h`), nhớ email Google của họ (đã che bớt)
 * để bảng thông báo nhắc chọn đúng Gmail khi đăng nhập lại.
 */
class DomainMovedController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        $request->session()->put(RedirectToCanonicalHost::SESSION_FLAG, true);

        $email = self::emailFromHint($request->query('h'));
        if ($email !== null) {
            $request->session()->put(RedirectToCanonicalHost::SESSION_EMAIL, self::maskEmail($email));
        }

        return redirect(self::safePath($request->query('to')));
    }

    /** Giải mã `h` (do RedirectToCanonicalHost tạo), còn hạn ⇒ email của user đó. Sai/hết hạn ⇒ null. */
    private static function emailFromHint(mixed $hint): ?string
    {
        if (! is_string($hint) || $hint === '' || strlen($hint) > 2000) {
            return null;
        }

        try {
            $data = json_decode(Crypt::decryptString($hint), true);
        } catch (\Throwable) {
            return null;
        }

        if (! is_array($data) || ! isset($data['u'], $data['t'])
            || abs(now()->timestamp - (int) $data['t']) > RedirectToCanonicalHost::HINT_TTL_SECONDS) {
            return null;
        }

        $email = User::query()->whereKey((int) $data['u'])->value('email');

        return is_string($email) && str_contains($email, '@') ? $email : null;
    }

    /** linhvtn130794@gmail.com ⇒ linh•••94@gmail.com (đủ để chủ tài khoản nhận ra). */
    public static function maskEmail(string $email): string
    {
        [$local, $domain] = explode('@', $email, 2);
        $len = mb_strlen($local);

        $masked = $len <= 4
            ? mb_substr($local, 0, 1).'•••'
            : mb_substr($local, 0, 4).'•••'.mb_substr($local, -2);

        return $masked.'@'.$domain;
    }

    /** Chỉ nhận đường dẫn nội bộ ("/..."), chặn chuyển hướng ra trang ngoài. */
    private static function safePath(mixed $to): string
    {
        if (! is_string($to) || $to === '' || $to[0] !== '/'
            || str_starts_with($to, '//') || str_contains($to, '\\')
            || preg_match('/[\x00-\x1F]/', $to)) {
            return '/';
        }

        return $to;
    }
}
