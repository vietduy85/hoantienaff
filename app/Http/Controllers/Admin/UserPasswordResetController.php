<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Admin đặt mật khẩu mới cho người dùng (khi họ quên mật khẩu mà không nhận được email đặt lại).
 * Huỷ phiên "ghi nhớ đăng nhập" cũ và các link Quên mật khẩu đang chờ. Không đụng tài khoản Admin
 * khác hoặc tài khoản đã đóng.
 */
class UserPasswordResetController extends Controller
{
    public function __invoke(Request $request, User $user): RedirectResponse
    {
        $validated = $request->validate([
            'password' => ['required', 'string', 'min:6', 'max:100'],
        ], [], ['password' => 'mật khẩu mới']);

        if ($user->isClosed()) {
            return back()->with('error', 'Tài khoản đã đóng, không đặt lại mật khẩu được.');
        }

        if ($user->hasRole('Admin') && $user->id !== $request->user()->id) {
            return back()->with('error', 'Không đặt lại mật khẩu của Admin khác.');
        }

        $user->forceFill([
            'password' => Hash::make($validated['password']),
            'remember_token' => Str::random(60),
        ])->save();

        if ($user->email) {
            DB::table('password_reset_tokens')->where('email', $user->email)->delete();
        }

        Log::info('Admin đặt lại mật khẩu người dùng', ['admin_id' => $request->user()->id, 'user_id' => $user->id]);

        return redirect()->route('admin.users.show', $user)
            ->with('success', 'Đã đặt mật khẩu mới cho '.($user->username ?? $user->email).'. Nhắc người dùng đổi mật khẩu sau khi đăng nhập.');
    }
}
