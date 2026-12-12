<?php

namespace App\Http\Middleware;

use App\Services\NoSql\SecureState;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserIsActive
{
    /**
     * Handle an incoming request.
     * Logs out and redirects deactivated users to login immediately.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $strict = config('nosql.strict_srs');
        if ($user && (! $user->isActive() || ($strict && (
            $request->session()->get('auth_revision') !== (string) ($user->auth_revision ?? '')
            || app(SecureState::class)->revoked($request)
        )))) {
            Auth::guard('web')->logout();

            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->withErrors([
                'email' => 'Tài khoản của bạn đã bị vô hiệu hóa. Vui lòng liên hệ quản trị viên để biết thêm chi tiết.',
            ]);
        }

        if ($user && $strict) {
            app(SecureState::class)->track($request, $user);
        }

        return $next($request);
    }
}
