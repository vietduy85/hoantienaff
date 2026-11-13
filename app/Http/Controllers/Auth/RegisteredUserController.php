<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\ReferralService;
use App\Services\WalletService;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class RegisteredUserController extends Controller
{
    public function create(): View
    {
        return view('auth.register');
    }

    /**
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $request->merge([
            'username' => strtolower(trim($request->username)),
            // Email KHÔNG bắt buộc: chuỗi rỗng / khoảng trắng ⇒ NULL (không tạo
            // email giả, không gán email của người khác).
            'email' => $request->filled('email') ? strtolower(trim((string) $request->email)) : null,
        ]);

        $request->validate(
            [
                'username' => ['required', 'string', 'min:3', 'max:30', 'regex:/^[a-z0-9_]+$/', 'unique:'.User::class],
                'email' => ['nullable', 'string', 'lowercase', 'email', 'max:255', 'unique:'.User::class],
                'password' => ['required', 'confirmed', Rules\Password::defaults()],
            ],
            [
                'username.regex' => 'Username chỉ được chứa chữ cái, số và dấu gạch dưới (_).',
            ]
        );

        if (in_array($request->username, config('usernames.reserved', []))) {
            throw ValidationException::withMessages([
                'username' => __('Username này không được phép sử dụng.'),
            ]);
        }

        $user = User::create([
            'username' => $request->username,
            'name' => $request->username,
            'email' => $request->email,
            'password' => Hash::make($request->password),
        ]);

        $this->attachReferralForNewUser($user);
        $this->grantWelcomeBonus($user);

        event(new Registered($user));

        Auth::login($user);

        return redirect(route('dashboard', absolute: false));
    }

    /** Tiền chào mừng tài khoản mới. Lỗi ghi ví KHÔNG được chặn việc đăng ký. */
    private function grantWelcomeBonus(User $user): void
    {
        try {
            app(WalletService::class)->creditWelcomeBonus($user);
        } catch (\Throwable $e) {
            Log::error('Welcome bonus failed', ['user_id' => $user->id, 'error' => $e->getMessage()]);
        }
    }

    private function attachReferralForNewUser(User $user): void
    {
        $refUsername = (string) session()->pull('referral_ref');

        if ($refUsername === '') {
            return;
        }

        try {
            app(ReferralService::class)->attachReferrer($user, $refUsername);
        } catch (\Throwable $e) {
            Log::warning('Referral attachment failed', [
                'user_id' => $user->id,
                'ref_username' => $refUsername,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
