<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** Đăng xuất phiên (kể cả "ghi nhớ đăng nhập") của tài khoản đã bị đóng theo yêu cầu xoá. */
class EnsureAccountOpen
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::guard('web')->user();

        if ($user !== null && $user->closed_at !== null) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect('/')->with('error', 'Tài khoản này đã bị xoá theo yêu cầu.');
        }

        return $next($request);
    }
}
