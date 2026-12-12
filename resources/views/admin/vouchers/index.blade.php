
@extends('layouts.admin')

@section('content')
<div class="container-fluid">
    <div class="d-flex justify-content-between mb-3">
        <h1 class="h3">Quản lý ưu đãi</h1>
        <a href="{{ route('admin.vouchers.create') }}" class="btn btn-primary">Tạo ưu đãi</a>
    </div>
    @if (session('status')) <p role="status">{{ session('status') }}</p> @endif
    <form method="GET" class="form-inline mb-3">
        <label for="voucher-search" class="mr-2">Mã ưu đãi</label>
        <input id="voucher-search" class="form-control mr-2" name="q" value="{{ request('q') }}">
        <button type="submit" class="btn btn-outline-secondary">Tìm</button>
    </form>
    <div class="table-responsive">
        <table class="table table-bordered">
            <thead><tr><th scope="col">Mã</th><th scope="col">Loại</th><th scope="col">Giá trị</th><th scope="col">Đã dùng</th><th scope="col">Trạng thái</th><th scope="col">Thao tác</th></tr></thead>
            <tbody>
            @forelse ($vouchers as $item)
                <tr><th scope="row">{{ $item['code'] }}</th><td>{{ $item['kind'] }}</td><td>{{ $item['value'] }}</td><td>{{ $item['used'] }} / {{ $item['total_limit'] ?? 'Không giới hạn' }}</td><td>{{ $item['active'] ? 'Đang bật' : 'Đã tắt' }}</td><td><a href="{{ route('admin.vouchers.edit', $item['code']) }}">Sửa</a></td></tr>
            @empty
                <tr><td colspan="6">Không có ưu đãi.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    {{ $vouchers->links() }}
</div>
@endsection
