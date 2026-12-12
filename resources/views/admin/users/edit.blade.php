
@extends('layouts.admin')

@section('content')
<div class="container-fluid">
    <h1 class="h3 mb-3">Chỉnh sửa tài khoản</h1>
    <form method="POST" action="{{ route('admin.users.update', $user) }}" class="card p-3">
        @csrf
        @method('PATCH')
        <label for="name">Họ tên</label>
        <input class="form-control mb-2" id="name" name="name" value="{{ old('name', $user->name) }}" required maxlength="255">
        <label for="email">Email</label>
        <input class="form-control mb-2" id="email" name="email" type="email" value="{{ old('email', $user->email) }}" required maxlength="255">
        <fieldset class="mb-3">
            <legend class="h6">Vai trò</legend>
            @foreach (['Admin' => 'Quản trị viên', 'User' => 'Khách hàng'] as $role => $label)
                <label class="mr-3">
                    <input type="checkbox" name="roles[]" value="{{ $role }}" @checked(in_array($role, old('roles', (array) ($user->getAttributes()['roles'] ?? [])), true))>
                    {{ $label }}
                </label>
            @endforeach
        </fieldset>
        @if ($errors->any())
            <ul class="text-danger" role="alert">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        @endif
        <div>
            <button type="submit" class="btn btn-primary">Lưu thay đổi</button>
            <a href="{{ route('admin.users.index') }}" class="btn btn-secondary">Quay lại</a>
        </div>
    </form>
</div>
@endsection
