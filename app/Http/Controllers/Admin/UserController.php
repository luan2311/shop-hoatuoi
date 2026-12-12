<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\NoSql\AuditTrail;
use App\Support\AdminPagination;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MongoDB\BSON\Regex;

class UserController extends Controller
{
    public function index(Request $request): View
    {
        $perPage = AdminPagination::perPage($request);
        $search = $request->input('searchString') ?? $request->input('q');
        $query = User::query();
        $filters = $request->validate(['role' => ['nullable', Rule::in(['Admin', 'User'])], 'active' => ['nullable', 'boolean']]);
        if (! empty($filters['role'])) {
            $query->where('roles', $filters['role']);
        }
        if (isset($filters['active'])) {
            $request->boolean('active') ? $query->where('is_active', '!=', false) : $query->where('is_active', false);
        }

        if (! empty($search)) {
            $escaped = '%'.addcslashes($search, '\\%_').'%';
            $query->where(function ($q) use ($escaped) {
                $q->where('name', 'like', $escaped)
                    ->orWhere('username', 'like', $escaped)
                    ->orWhere('email', 'like', $escaped);
            });
        }

        $users = $query->orderBy('name')->orderBy('_id')->paginate($perPage)->withQueryString();

        return view('admin.users.index', compact('users'));
    }

    public function create(): View
    {
        return view('admin.users.create');
    }

    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'username' => ['required', 'string', 'max:50', 'unique:users,username'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:6'],
            'password_confirmation' => ['same:password'],
            'name' => ['required', 'string', 'max:255'],
            'roles' => ['nullable', 'array'],
            'roles.*' => ['distinct', Rule::in(['Admin', 'User'])],
        ], [
            'username.required' => 'Vui lòng nhập tên đăng nhập.',
            'username.unique' => 'Tên đăng nhập đã tồn tại.',
            'email.required' => 'Vui lòng nhập email.',
            'email.unique' => 'Email đã được sử dụng.',
            'password.required' => 'Vui lòng nhập mật khẩu.',
            'password.min' => 'Mật khẩu phải từ 6 ký tự trở lên.',
            'password_confirmation.same' => 'Mật khẩu xác nhận không khớp.',
            'name.required' => 'Vui lòng nhập họ tên / tên hiển thị.',
        ]);

        $roles = $request->input('roles', ['User']);
        if (empty($roles)) {
            $roles = ['User'];
        }

        $user = new User([
            'username' => $request->input('username'),
            'email' => $request->input('email'),
            'password' => Hash::make($request->input('password')),
            'name' => $request->input('name'),
        ]);
        $user->is_active = true;
        $user->roles = $roles;
        $user->save();
        app(AuditTrail::class)->record('USER_CREATED', $request->user(), (string) $user->getKey());

        return redirect()->route('admin.users.index')->with('success', 'Tạo tài khoản mới thành công!');
    }

    public function edit(User $user): View
    {
        return view('admin.users.edit', compact('user'));
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $input = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique(User::class)->ignore($user)],
            'roles' => ['required', 'array', 'min:1', 'max:2'],
            'roles.*' => ['distinct', Rule::in(['Admin', 'User'])],
        ]);
        $this->change($user, function (User $target) use ($input): void {
            $target->name = $input['name'];
            if ($target->email !== $input['email']) {
                $target->email = $input['email'];
                $target->email_verified_at = null;
            }
            $target->setAttribute('roles', array_values($input['roles']));
        });
        app(AuditTrail::class)->record('USER_UPDATED', $request->user(), (string) $user->getKey());

        return to_route('admin.users.index')->with('success', 'Đã cập nhật tài khoản.');
    }

    public function toggleActive(Request $request, User $user): RedirectResponse
    {
        if ((string) $user->getKey() === (string) Auth::id()) {
            return redirect()->route('admin.users.index')->with('error', 'Bạn không thể thay đổi trạng thái tài khoản của chính mình.');
        }

        $user = $this->change($user, fn (User $target) => $target->is_active = ! $target->isActive());
        app(AuditTrail::class)->record($user->isActive() ? 'USER_UNLOCKED' : 'USER_LOCKED', $request->user(), (string) $user->getKey());

        $msg = $user->is_active ? 'Đã kích hoạt tài khoản thành công!' : 'Đã vô hiệu hóa tài khoản thành công!';

        return redirect()->route('admin.users.index')->with('success', $msg);
    }

    private function change(User $user, callable $change): User
    {
        $connection = DB::connection('mongodb');
        $guard = $connection->getDatabase()->selectCollection('account_guards');
        $guard->updateOne(['_id' => 'admin-roster'], ['$setOnInsert' => ['revision' => 0]], ['upsert' => true]);

        return $connection->transaction(function () use ($connection, $guard, $user, $change): User {
            $guard->updateOne(['_id' => 'admin-roster'], ['$inc' => ['revision' => 1]], ['session' => $connection->getSession()]);
            $actor = User::findOrFail(Auth::id());
            abort_unless($actor->isAdmin() && $actor->isActive(), 403);
            $target = User::findOrFail($user->getKey());
            $wasAdmin = $target->isAdmin() && $target->isActive();
            $change($target);
            if ($wasAdmin && (! $target->isAdmin() || ! $target->isActive())) {
                $others = User::whereKeyNot($target->getKey())
                    ->where('roles', 'regex', new Regex('^Admin$', 'i'))->where('is_active', '!=', false);
                if ((string) $actor->getKey() === (string) $target->getKey() || ! $others->exists()) {
                    throw ValidationException::withMessages(['roles' => 'Không thể bỏ quyền của chính mình hoặc vô hiệu hóa quản trị viên cuối cùng.']);
                }
            }
            if ($target->isDirty(['roles', 'is_active', 'email'])) {
                $target->auth_revision = (string) Str::ulid();
                $target->remember_token = Str::random(60);
            }
            $target->save();

            return $target;
        }, attempts: 5);
    }
}
