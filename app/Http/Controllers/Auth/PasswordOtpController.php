<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\NoSql\AuditTrail;
use App\Services\NoSql\SecureState;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class PasswordOtpController extends Controller
{
    public function __construct(private SecureState $state, private AuditTrail $audit) {}

    public function create(Request $request): View
    {
        return view('auth.forgot-password');
    }

    public function send(Request $request): RedirectResponse
    {
        abort_unless(config('mail.default') === 'smtp', 503, 'Chưa cấu hình SMTP cho chức năng khôi phục mật khẩu.');
        $email = strtolower($request->validate(['email' => ['required', 'email', 'max:255']])['email']);
        $this->state->limit('otp-send', $email, 3, 3600);
        $this->state->limit('otp-ip', (string) $request->ip(), 15, 3600);
        $user = User::where('email', $email)->first();
        if ($user?->isActive()) {
            $key = $this->key($email);
            $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $digest = $this->digest($email, $otp);
            $this->state->execute(fn () => $this->state->redis()->eval(<<<'LUA'
redis.call('DEL', KEYS[1])
redis.call('HSET', KEYS[1], 'digest', ARGV[1], 'user', ARGV[2], 'revision', ARGV[3], 'failures', 0)
redis.call('EXPIRE', KEYS[1], 300)
LUA, 1, $key, $digest, (string) $user->getKey(), (string) ($user->auth_revision ?? '')));
            try {
                Mail::raw("Mã đặt lại mật khẩu Shop Hoa Tươi: {$otp}. Mã có hiệu lực trong 5 phút.",
                    fn ($message) => $message->to($email)->subject('Mã đặt lại mật khẩu Shop Hoa Tươi'));
                $this->audit->record('PASSWORD_OTP_SENT', $user);
            } catch (TransportExceptionInterface) {
                $this->state->execute(fn () => $this->state->redis()->eval(<<<'LUA'
if redis.call('HGET', KEYS[1], 'digest') == ARGV[1] then
    return redis.call('DEL', KEYS[1])
end
LUA, 1, $key, $digest));
                $this->audit->record('PASSWORD_OTP_SENT', $user, outcome: 'FAILED');
                logger()->warning('Không thể gửi thư đặt lại mật khẩu qua SMTP.');
            }
        }
        $request->session()->put('password_otp_email', $email);

        return to_route('password.request')->with('status', 'Nếu tài khoản hợp lệ, mã đặt lại mật khẩu sẽ được gửi qua email.');
    }

    public function reset(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'otp' => ['required', 'string', 'regex:/^\d{6}$/D'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);
        $email = strtolower($input['email']);
        $data = $this->state->execute(fn () => $this->state->redis()->eval(<<<'LUA'
local current = redis.call('HGET', KEYS[1], 'digest')
if not current then return {} end
if current ~= ARGV[1] then
    if redis.call('HINCRBY', KEYS[1], 'failures', 1) >= 5 then
        redis.call('DEL', KEYS[1])
    end
    return {}
end
local grant = redis.call('HMGET', KEYS[1], 'user', 'revision')
redis.call('DEL', KEYS[1])
return grant
LUA, 1, $this->key($email), $this->digest($email, $input['otp'])));
        $user = count($data) === 2 ? User::find($data[0]) : null;
        $updated = $user?->isActive() && User::whereKey($user->getKey())
            ->where('email', $email)
            ->where('is_active', '!=', false)
            ->where('auth_revision', $data[1] === '' ? null : $data[1])
            ->update([
                'password' => Hash::make($input['password']),
                'remember_token' => Str::random(60),
                'auth_revision' => (string) Str::ulid(),
            ]) === 1;
        $this->audit->record('PASSWORD_RESET', $user, outcome: $updated ? 'SUCCESS' : 'FAILED');
        if (! $updated) {
            throw ValidationException::withMessages(['otp' => 'Mã không hợp lệ hoặc đã hết hạn.']);
        }
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return to_route('login')->with('status', 'Đã đặt lại mật khẩu.');
    }

    private function key(string $email): string
    {
        return 'otp:reset:'.hash_hmac('sha256', $email, config('app.key'));
    }

    private function digest(string $email, string $otp): string
    {
        return hash_hmac('sha256', "password-reset\0{$email}\0{$otp}", config('app.key'));
    }
}
