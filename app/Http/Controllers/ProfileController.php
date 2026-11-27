<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use App\Services\AccountDeletionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Str;
use Illuminate\View\View;

class ProfileController extends Controller
{
    public function edit(Request $request): View
    {
        return view('profile.edit', [
            'user' => $request->user(),
            'banks' => config('banks.list'),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        if (!empty($validated['bank_account_name'])) {
            $name = trim($validated['bank_account_name']);
            $name = preg_replace('/\s+/', ' ', $name);
            $validated['bank_account_name'] = Str::upper(Str::ascii($name));
        }

        $request->user()->fill($validated);

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        $status = $request->input('section') === ProfileUpdateRequest::SECTION_BANK ? 'bank-updated' : 'profile-updated';

        return Redirect::route('profile.edit')->with('status', $status);
    }

    /**
     * Gửi yêu cầu xoá tài khoản (Admin duyệt sau). Xác nhận bằng cách gõ email/username:
     * tài khoản Google không có mật khẩu người dùng biết.
     */
    public function destroy(Request $request, AccountDeletionService $deletion): RedirectResponse
    {
        $user = $request->user();

        $request->validateWithBag('userDeletion', [
            'confirm' => ['required', 'string', function ($attribute, $value, $fail) use ($user) {
                if (! AccountDeletionService::matchesConfirmation($user, $value)) {
                    $fail('Nội dung xác nhận chưa khớp.');
                }
            }],
        ], [
            'confirm.required' => 'Vui lòng nhập nội dung xác nhận.',
        ]);

        $deletion->request($user);

        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // GET /login chỉ chuyển về "/" (flash sẽ mất qua 2 lần chuyển) ⇒ về thẳng "/" (trang đăng nhập).
        return Redirect::to('/')->with('status', 'Đã gửi yêu cầu xoá tài khoản. Chúng tôi sẽ xử lý trong vài ngày. Muốn huỷ yêu cầu, hãy đăng nhập lại và vào trang Hồ sơ.');
    }

    public function cancelDeletion(Request $request, AccountDeletionService $deletion): RedirectResponse
    {
        $deletion->cancel($request->user());

        return Redirect::route('profile.edit')->with('status', 'deletion-cancelled');
    }
}
