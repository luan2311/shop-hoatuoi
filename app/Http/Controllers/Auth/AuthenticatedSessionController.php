<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Services\NoSql\AuditTrail;
use App\Services\NoSql\SecureState;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class AuthenticatedSessionController extends Controller
{
    /**
     * Display the login view.
     */
    public function create(): View
    {
        return view('auth.login');
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();

        $request->session()->regenerate();
        app(SecureState::class)->start($request, $request->user());

        if ($request->user() && ! $request->user()->isActive()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->withErrors([
                'email' => 'Tài khoản của bạn đã bị vô hiệu hóa. Vui lòng liên hệ quản trị viên để biết thêm chi tiết.',
            ]);
        }

        if ($request->user() && $request->user()->isAdmin()) {
            return redirect()->route('admin.dashboard');
        }

        if ($request->user() && (
            strtolower((string) $request->user()->username) === 'user_demo'
            || strtolower((string) $request->user()->email) === 'user@shophoatuoi.com'
        )) {
            if ($request->filled('returnUrl')) {
                $returnUrl = $request->input('returnUrl');
                if ($this->localPath($returnUrl) && ! str_contains($returnUrl, 'dashboard')) {
                    return redirect($returnUrl);
                }
            }

            session()->forget('url.intended');

            return redirect()->route('home');
        }

        if ($request->filled('returnUrl')) {
            $returnUrl = $request->input('returnUrl');
            if ($this->localPath($returnUrl)) {
                return redirect($returnUrl);
            }
        }

        return redirect()->intended(route('home', absolute: false));
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        app(SecureState::class)->forget($request, $request->user());
        app(AuditTrail::class)->record('LOGOUT', $request->user());
        Auth::guard('web')->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        return redirect('/');
    }

    private function localPath(mixed $path): bool
    {
        return is_string($path) && str_starts_with($path, '/') && ! str_starts_with($path, '//')
            && ! str_contains($path, '\\') && ! preg_match('/[\x00-\x20\x7f]/', $path);
    }
}
