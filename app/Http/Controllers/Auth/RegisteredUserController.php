<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\NoSql\AuditTrail;
use App\Services\NoSql\SecureState;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MongoDB\Driver\Exception\BulkWriteException;

class RegisteredUserController extends Controller
{
    /**
     * Display the registration view.
     */
    public function create(): View
    {
        return view('auth.register');
    }

    /**
     * Handle an incoming registration request.
     * Ported from C# AccountController Dang_ky action.
     * Supports both C# ShopFlower field names (TenDangNhap, Email, MatKhau, XacNhanMatKhau) and Laravel standard field names.
     *
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        app(SecureState::class)->limit('registration', (string) $request->ip(), 5, 3600);
        // Support both ShopFlower Vietnamese field names and Laravel English names
        if ($request->has('TenDangNhap') && ! $request->has('name')) {
            $request->merge(['name' => $request->input('TenDangNhap')]);
        }
        if ($request->has('Email') && ! $request->has('email')) {
            $request->merge(['email' => $request->input('Email')]);
        }
        if ($request->has('MatKhau') && ! $request->has('password')) {
            $request->merge(['password' => $request->input('MatKhau')]);
        }
        if ($request->has('XacNhanMatKhau') && ! $request->has('password_confirmation')) {
            $request->merge(['password_confirmation' => $request->input('XacNhanMatKhau')]);
        }

        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:'.User::class],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
            'TenDangNhap' => ['nullable', 'string', 'max:50', 'unique:users,username'],
            'TenHienThi' => ['nullable', 'string', 'max:255'],
        ]);

        $displayName = $request->input('TenHienThi') ?: $request->input('name');
        try {
            $user = User::create([
                'name' => $displayName,
                'username' => $request->input('TenDangNhap'),
                'email' => $request->input('email'),
                'password' => Hash::make($request->input('password')),
            ]);
        } catch (BulkWriteException $exception) {
            if ($exception->getCode() !== 11000) {
                throw $exception;
            }
            throw ValidationException::withMessages(['email' => 'Email hoặc tên đăng nhập đã được sử dụng.']);
        }

        event(new Registered($user));

        Auth::login($user);
        app(SecureState::class)->start($request, $user);
        app(AuditTrail::class)->record('USER_REGISTERED', $user);

        return redirect(route('home', absolute: false));
    }
}
