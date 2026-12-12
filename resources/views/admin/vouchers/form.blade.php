
@extends('layouts.admin')

@section('content')
<div class="container-fluid">
    <h1 class="h3">{{ $record ? 'Chỉnh sửa ưu đãi' : 'Tạo ưu đãi' }}</h1>
    @if ($errors->any())
        <ul class="text-danger" role="alert">
            @foreach ($errors->all() as $error) <li>{{ $error }}</li> @endforeach
        </ul>
    @endif
    <form method="POST" action="{{ $record ? route('admin.vouchers.update', $record['code']) : route('admin.vouchers.store') }}" class="card p-3">
        @csrf
        @if ($record) @method('PATCH') @endif
        <label for="voucher-code">Mã ưu đãi</label>
        <input id="voucher-code" class="form-control mb-2" name="code" value="{{ old('code', $record['code'] ?? '') }}" maxlength="50" @readonly($record) required>
        <label for="voucher-kind">Loại</label>
        <select id="voucher-kind" class="form-control mb-2" name="kind">
            @foreach (['FIXED' => 'Giảm số tiền cố định', 'PERCENT' => 'Giảm theo phần trăm', 'FREESHIP' => 'Miễn phí giao hàng'] as $kind => $label)
                <option value="{{ $kind }}" @selected(old('kind', $record['kind'] ?? 'FIXED') === $kind)>{{ $label }}</option>
            @endforeach
        </select>
        @foreach (['value' => 'Giá trị', 'minimum' => 'Đơn hàng tối thiểu (đ)', 'maximum_discount' => 'Mức giảm tối đa (đ)', 'total_limit' => 'Tổng lượt', 'customer_limit' => 'Lượt mỗi khách'] as $field => $label)
            <label for="voucher-{{ $field }}">{{ $label }}</label>
            <input id="voucher-{{ $field }}" class="form-control mb-2" type="number" min="{{ in_array($field, ['total_limit','customer_limit'], true) ? 1 : 0 }}" name="{{ $field }}" value="{{ old($field, $record[$field] ?? ($field === 'value' ? 0 : '')) }}" @required($field === 'value')>
        @endforeach
        @foreach (['starts_at' => 'Bắt đầu', 'ends_at' => 'Kết thúc'] as $field => $label)
            <label for="voucher-{{ $field }}">{{ $label }} (giờ Việt Nam)</label>
            <input id="voucher-{{ $field }}" class="form-control mb-2" type="datetime-local" name="{{ $field }}" value="{{ old($field, isset($record[$field]) ? \Carbon\Carbon::createFromTimestamp($record[$field], 'Asia/Ho_Chi_Minh')->format('Y-m-d\TH:i') : '') }}">
        @endforeach
        <label for="voucher-active">Trạng thái</label>
        <select id="voucher-active" class="form-control mb-3" name="active">
            <option value="1" @selected((bool) old('active', $record['active'] ?? true))>Bật</option>
            <option value="0" @selected(! (bool) old('active', $record['active'] ?? true))>Tắt</option>
        </select>
        <div><button type="submit" class="btn btn-primary">Lưu ưu đãi</button> <a href="{{ route('admin.vouchers.index') }}">Quay lại</a></div>
    </form>
</div>
@endsection
