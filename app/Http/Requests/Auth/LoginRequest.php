<?php

namespace App\Http\Requests\Auth;

use App\Models\User;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'login' => ['required', 'string'],
            'password' => ['required', 'string'],
        ];
    }

    /**
     * Attempt to authenticate the request's credentials.
     *
     * @throws ValidationException
     */
    public function authenticate(): void
    {
        $this->ensureIsNotRateLimited();

        $identifier = $this->string('login')->toString();
        $user = $this->resolveUser($identifier);

        // Xác thực trực tiếp trên user đã resolve (theo username HOẶC email).
        // Cách này xử lý đúng tài khoản KHÔNG có email: nếu dùng
        // Auth::attempt(['email' => null, ...]) thì Eloquent sẽ khớp
        // `where email is null` và lấy NHẦM người dùng đầu tiên không email.
        // Tài khoản đã đóng theo yêu cầu xoá: báo như sai thông tin (kể cả khi đặt lại mật khẩu qua email).
        if (! $user || $user->isClosed() || ! Hash::check($this->string('password'), $user->password)) {
            RateLimiter::hit($this->throttleKey());

            throw ValidationException::withMessages([
                'login' => trans('auth.failed'),
            ]);
        }

        Auth::login($user, $this->boolean('remember'));

        RateLimiter::clear($this->throttleKey());
    }

    /**
     * Resolve the user by email or username.
     *
     * Chuỗi chứa '@' ⇒ tìm theo email; chuỗi khác ⇒ tìm theo username.
     * Tài khoản có email NULL vẫn đăng nhập được bằng username.
     */
    protected function resolveUser(string $identifier): ?User
    {
        if (str_contains($identifier, '@')) {
            return User::whereNotNull('email')->where('email', $identifier)->first();
        }

        return User::where('username', $identifier)->first();
    }

    /**
     * Ensure the login request is not rate limited.
     *
     * @throws ValidationException
     */
    public function ensureIsNotRateLimited(): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey(), 5)) {
            return;
        }

        event(new Lockout($this));

        $seconds = RateLimiter::availableIn($this->throttleKey());

        throw ValidationException::withMessages([
            'login' => trans('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    /**
     * Get the rate limiting throttle key for the request.
     */
    public function throttleKey(): string
    {
        return Str::transliterate(Str::lower($this->string('login')).'|'.$this->ip());
    }
}
