<?php

namespace App\Http\Requests\Auth;

use App\Models\User;
use App\Services\NoSql\AuditTrail;
use App\Services\NoSql\SecureState;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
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
     * Prepare inputs for validation.
     * Supports both C# ShopFlower field names (TenDangNhap, MatKhau) and Laravel field names (email, password).
     */
    protected function prepareForValidation(): void
    {
        if ($this->has('TenDangNhap') && ! $this->has('email')) {
            $this->merge(['email' => $this->input('TenDangNhap')]);
        }
        if ($this->has('MatKhau') && ! $this->has('password')) {
            $this->merge(['password' => $this->input('MatKhau')]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'max:4096'],
        ];
    }

    /**
     * Attempt to authenticate the request's credentials.
     * Supports authentication by either email or username (TenDangNhap).
     *
     * @throws ValidationException
     */
    public function authenticate(): void
    {
        $state = app(SecureState::class);
        $strict = config('nosql.strict_srs');
        $key = $state->limit('login', $this->throttleKey(), 5, 60);
        if (! $strict) {
            $this->ensureIsNotRateLimited();
        }

        $loginInput = (string) $this->input('email');
        $password = (string) $this->input('password');

        $isEmail = filter_var($loginInput, FILTER_VALIDATE_EMAIL);
        $credentials = $isEmail
            ? ['email' => $loginInput, 'password' => $password]
            : ['username' => $loginInput, 'password' => $password];

        $remember = ! $strict && $this->boolean('remember');
        $authenticated = Auth::attempt($credentials, $remember);

        // If attempt by username failed, try attempt by email as fallback
        if (! $authenticated && ! $isEmail) {
            $authenticated = Auth::attempt(['email' => $loginInput, 'password' => $password], $remember);
        }

        if (! $authenticated) {
            if ($strict) {
                $account = User::where($isEmail ? 'email' : 'username', $loginInput)->first();
                app(AuditTrail::class)->record('LOGIN_FAILED', $account, outcome: 'FAILED',
                    anonymousActor: 'anonymous:'.hash('sha256', $loginInput));
            }
            if (! $strict) {
                RateLimiter::hit($this->throttleKey());
            }

            throw ValidationException::withMessages([
                'email' => trans('auth.failed'),
            ]);
        }

        $user = Auth::user();
        if ($user && ! $user->isActive()) {
            Auth::guard('web')->logout();
            $this->session()->invalidate();
            $this->session()->regenerateToken();

            app(AuditTrail::class)->record('LOGIN_FAILED', $user, outcome: 'FAILED');
            if (! $strict) {
                RateLimiter::hit($this->throttleKey());
            }

            throw ValidationException::withMessages([
                'email' => 'Tài khoản của bạn đã bị vô hiệu hóa. Vui lòng liên hệ quản trị viên để biết thêm chi tiết.',
            ]);
        }

        if ($strict) {
            $state->execute(fn () => $state->redis()->del($key));
        } else {
            RateLimiter::clear($this->throttleKey());
        }
        app(AuditTrail::class)->record('LOGIN', $user);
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
            'email' => trans('auth.throttle', [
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
        return Str::transliterate(Str::lower($this->string('email')).'|'.$this->ip());
    }
}
