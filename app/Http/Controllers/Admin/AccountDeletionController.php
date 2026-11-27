<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AccountDeletionService;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Admin xử lý yêu cầu xoá tài khoản của người dùng. */
class AccountDeletionController extends Controller
{
    public function __construct(private readonly AccountDeletionService $deletion) {}

    public function close(Request $request, User $user): RedirectResponse
    {
        try {
            $this->deletion->close($user, $request->user());
        } catch (DomainException $e) {
            return redirect()->route('admin.users.show', $user)->with('error', $e->getMessage());
        }

        return redirect()->route('admin.users.show', $user)
            ->with('success', 'Đã đóng tài khoản: xoá thông tin cá nhân và khoá đăng nhập. Sổ ví, đơn hàng, lệnh rút vẫn được giữ.');
    }

    public function reject(Request $request, User $user): RedirectResponse
    {
        try {
            $this->deletion->reject($user, $request->user());
        } catch (DomainException $e) {
            return redirect()->route('admin.users.show', $user)->with('error', $e->getMessage());
        }

        return redirect()->route('admin.users.show', $user)->with('success', 'Đã từ chối yêu cầu xoá tài khoản.');
    }
}
