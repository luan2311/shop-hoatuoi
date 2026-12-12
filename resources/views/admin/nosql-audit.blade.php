
@extends('layouts.admin')

@section('content')
<div class="container-fluid">
    <h1 class="h3 mb-3">Nhật ký thao tác</h1>
    <form method="GET" class="d-flex flex-wrap align-items-end mb-3">
        <div class="mr-2"><label for="audit-user">ID người dùng</label><input name="user" id="audit-user" maxlength="24" value="{{ $user }}" class="form-control"></div>
        <div class="mr-2"><label for="audit-month">Tháng (khi lọc người dùng)</label><input type="month" name="month" id="audit-month" value="{{ $month }}" class="form-control"></div>
        <div class="mr-2"><label for="audit-day">Ngày UTC (bỏ trống để xem cả tháng của khách)</label><input type="date" name="day" id="audit-day" value="{{ request('day') }}" class="form-control"></div>
        <div class="mr-2"><label for="audit-action">Hành động</label><input name="action" id="audit-action" maxlength="50" value="{{ request('action') }}" class="form-control"></div>
        <button type="submit" class="btn btn-primary">Lọc</button>
    </form>
    @if ($rows === null)
        <p role="status">Chưa tải được nhật ký Cassandra.</p>
    @else
        <div class="table-responsive">
            <table class="table table-bordered">
                <thead><tr><th scope="col">Thời gian</th><th scope="col">Người dùng</th><th scope="col">Hành động</th><th scope="col">Đối tượng</th><th scope="col">Kết quả</th></tr></thead>
                <tbody>
                    @forelse ($rows as $row)
                        <tr><td>{{ $row['at'] }}</td><td>{{ $row['user_id'] }}</td><td>{{ $row['action'] }}</td><td>{{ $row['subject'] }}</td><td>{{ $row['outcome'] }}</td></tr>
                    @empty
                        <tr><td colspan="5">Không có bản ghi phù hợp trong trang này.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($next)
            <a href="{{ route('admin.nosql.audit', array_merge(request()->only(['user','month','day','action']), ['page_token' => $next])) }}" class="btn btn-outline-primary">Trang tiếp theo</a>
        @endif
    @endif
</div>
@endsection
