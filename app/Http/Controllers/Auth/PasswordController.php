<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\NoSql\AuditTrail;
use App\Services\NoSql\SecureState;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class PasswordController extends Controller
{
    /**
     * Update the user's password.
     */
    public function update(Request $request): RedirectResponse
    {
        if ($request->has('OldPassword') && ! $request->has('current_password')) {
            $request->merge(['current_password' => $request->input('OldPassword')]);
        }
        if ($request->has('NewPassword') && ! $request->has('password')) {
            $request->merge(['password' => $request->input('NewPassword')]);
        }
        if ($request->has('ConfirmPassword') && ! $request->has('password_confirmation')) {
            $request->merge(['password_confirmation' => $request->input('ConfirmPassword')]);
        }

        $validated = $request->validateWithBag('updatePassword', [
            'current_password' => ['required', 'current_password'],
            'password' => ['required', Password::defaults(), 'confirmed'],
        ]);

        $user = $request->user();
        $updated = $user->newQuery()->whereKey($user->getKey())
            ->where('password', $user->getAuthPassword())
            ->update([
                'password' => Hash::make($validated['password']),
                'auth_revision' => $revision = (string) Str::ulid(),
                'remember_token' => Str::random(60),
            ]);
        if ($updated !== 1) {
            throw ValidationException::withMessages(['current_password' => 'Mật khẩu đã thay đổi. Vui lòng thử lại.'])->errorBag('updatePassword');
        }
        $user->auth_revision = $revision;
        app(SecureState::class)->start($request, $user);
        app(AuditTrail::class)->record('PASSWORD_CHANGED', $user);

        return back()->with('status', 'password-updated');
    }
}
