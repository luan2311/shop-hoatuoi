<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use App\Models\Order;
use App\Services\NoSql\AuditTrail;
use App\Services\SalesService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Str;
use Illuminate\View\View;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request): View
    {
        return view('profile.edit', [
            'user' => $request->user(),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->fill($request->validated());

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        return Redirect::route('profile.edit')->with('status', 'profile-updated');
    }

    /**
     * Delete the user's account.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $request->validateWithBag('userDeletion', [
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();
        abort_if($user->isAdmin(), 403);

        Auth::logout();
        $hasOrders = DB::connection('mongodb')->transaction(function () use ($user): bool {
            $current = $user->newQuery()->findOrFail($user->getKey());
            abort_if($current->isAdmin(), 403);
            $hasOrders = app(SalesService::class)->owned(Order::query(), $current)->exists();
            if ($hasOrders) {
                $current->forceFill([
                    'is_active' => false,
                    'auth_revision' => (string) Str::ulid(),
                    'remember_token' => Str::random(60),
                ])->save();
            } else {
                $current->delete();
            }

            return $hasOrders;
        }, attempts: 5);
        app(AuditTrail::class)->record($hasOrders ? 'USER_LOCKED' : 'USER_DELETED', $user);

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }
}
