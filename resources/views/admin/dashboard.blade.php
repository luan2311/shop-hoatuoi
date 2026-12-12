@extends('layouts.admin')

@section('title', 'Dashboard')

@push('styles')
<style>
    .chart-card {
        background: #fff;
        border-radius: 8px;
        box-shadow: 0 2px 8px rgba(0, 0, 0, 0.1);
        padding: 20px;
        margin-bottom: 20px;
    }

    .chart-card h4 {
        font-size: 16px;
        font-weight: 600;
        color: #333;
        margin-bottom: 20px;
        padding-bottom: 10px;
        border-bottom: 2px solid #f0f0f0;
    }

    .date-filter {
        display: flex;
        gap: 10px;
        flex-wrap: wrap;
        margin-bottom: 20px;
    }

    .date-filter .form-group {
        flex: 1 1 9rem;
        margin-bottom: 0;
    }

    .date-filter label {
        font-size: 12px;
        font-weight: 500;
        color: #666;
        margin-bottom: 5px;
        display: block;
    }

    .date-filter input {
        width: 100%;
        padding: 8px 12px;
        border: 1px solid #ddd;
        border-radius: 4px;
        font-size: 13px;
        transition: all 0.3s ease;
    }

    .date-filter input:focus {
        border-color: #4a90e2;
        outline: none;
        box-shadow: 0 0 0 3px rgba(74, 144, 226, 0.1);
    }

    #chartContainer {
        position: relative;
        padding: 10px 0;
    }

    .dashboard-revenue-plot {
        position: relative;
        height: 21rem;
    }

    .dashboard-summary .card-body > :last-child {
        min-width: 0;
        overflow-wrap: anywhere;
    }

    .table-container {
        background: #fff;
        border-radius: 8px;
        box-shadow: 0 2px 8px rgba(0, 0, 0, 0.1);
        padding: 20px;
        margin-bottom: 20px;
    }

    .table-container h4 {
        font-size: 16px;
        font-weight: 600;
        color: #333;
        margin-bottom: 15px;
    }

    .status-completed {
        background-color: #28a745;
        color: white;
        padding: 4px 10px;
        border-radius: 12px;
        font-size: 0.8em;
        font-weight: 500;
        display: inline-block;
    }

    .status-pending {
        background-color: #ffc107;
        color: #212529;
        padding: 4px 10px;
        border-radius: 12px;
        font-size: 0.8em;
        font-weight: 500;
        display: inline-block;
    }

    .status-processing {
        background-color: #17a2b8;
        color: white;
        padding: 4px 10px;
        border-radius: 12px;
        font-size: 0.8em;
        font-weight: 500;
        display: inline-block;
    }

    .status-shipped {
        background-color: #007bff;
        color: white;
        padding: 4px 10px;
        border-radius: 12px;
        font-size: 0.8em;
        font-weight: 500;
        display: inline-block;
    }

    .status-cancelled {
        background-color: #dc3545;
        color: white;
        padding: 4px 10px;
        border-radius: 12px;
        font-size: 0.8em;
        font-weight: 500;
        display: inline-block;
    }
</style>
@endpush

@section('content')
<div class="container-fluid">
    <h1 class="sr-only">Tổng quan quản trị</h1>
    <!-- Summary Cards -->
    <div class="row dashboard-summary">
        <div class="mb-4 col-sm-6 col-xl-3">
            <div class="card">
                <div class="card-body">
                    <div class="icon" style="background-color: #e3342f">
                        <i class="fas fa-book"></i>
                    </div>
                    <div>
                        <div class="text-value">{{ $totalProducts }}</div>
                        <div class="text-muted">Tổng số sản phẩm</div>
                    </div>
                </div>
            </div>
        </div>
        <div class="mb-4 col-sm-6 col-xl-3">
            <div class="card">
                <div class="card-body">
                    <div class="icon" style="background-color: #4dc0b5">
                        <i class="fas fa-users"></i>
                    </div>
                    <div>
                        <div class="text-value">{{ $totalUsers }}</div>
                        <div class="text-muted">Người dùng</div>
                    </div>
                </div>
            </div>
        </div>
        <div class="mb-4 col-sm-6 col-xl-3">
            <div class="card">
                <div class="card-body">
                    <div class="icon" style="background-color: #3490dc">
                        <i class="fas fa-shopping-cart"></i>
                    </div>
                    <div>
                        <div class="text-value" id="dashboard-total-orders">{{ $totalOrders }}</div>
                        <div class="text-muted">Tổng số đơn</div>
                        <small><span id="dashboard-completed-orders">{{ $completedOrders }}</span> đơn hoàn thành</small>
                    </div>
                </div>
            </div>
        </div>
        <div class="mb-4 col-sm-6 col-xl-3">
            <div class="card">
                <div class="card-body">
                    <div class="icon" style="background-color: #ffc107">
                        <i class="fas fa-dollar-sign"></i>
                    </div>
                    <div>
                        <div class="text-value" id="dashboard-total-revenue">{{ number_format($totalRevenue, 0, ',', '.') }}</div>
                        <div class="text-muted">Doanh thu đơn hoàn thành (₫)</div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Recent Orders and Revenue Chart -->
    <div class="row">
        <!-- Đơn hàng gần đây -->
        <div class="col-12 col-lg-7">
            <div class="table-container">
                <h4>Đơn hàng gần đây</h4>
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead>
                            <tr>
                                <th style="width: 100px; max-width: 100px;">Mã HĐ</th>
                                <th>Khách hàng</th>
                                <th class="text-nowrap">Ngày đặt</th>
                                <th class="text-nowrap">Tổng tiền</th>
                                <th class="text-nowrap">Trạng thái</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($recentOrders as $order)
                                <tr>
                                    <td style="width: 100px; max-width: 100px;">
                                        <a href="{{ route('admin.orders.show', $order->id) }}" class="text-info font-weight-bold d-inline-block text-truncate" style="max-width: 85px; vertical-align: middle;" title="{{ $order->order_code }}">
                                            {{ $order->order_code }}
                                        </a>
                                    </td>
                                    <td>{{ $order->customer['name'] ?? ($order->user->name ?? 'Khách hàng') }}</td>
                                    <td class="text-nowrap">{{ $order->created_at ? $order->created_at->format('d/m/Y') : '—' }}</td>
                                    <td class="text-nowrap">{{ number_format((float) (string) ($order->total_amount ?? $order->total), 0, ',', '.') }} đ</td>
                                    <td class="text-nowrap">
                                        @if ($order->status === 'Pending')
                                            <span class="status-pending">Chờ xử lý</span>
                                        @elseif ($order->status === 'Processing')
                                            <span class="status-processing">Đang đóng gói</span>
                                        @elseif ($order->status === 'Shipped')
                                            <span class="status-shipped">Đang giao hàng</span>
                                        @elseif ($order->status === 'Completed')
                                            <span class="status-completed">Hoàn thành</span>
                                        @elseif ($order->status === 'Cancelled')
                                            <span class="status-cancelled">Đã hủy</span>
                                        @else
                                            <span class="badge badge-secondary">{{ $order->status_label ?? $order->status }}</span>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="5" class="text-center text-muted">Chưa có đơn hàng nào</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- Biểu đồ doanh thu -->
        <div class="col-12 col-lg-5">
            <div class="chart-card">
                <h4>Biểu đồ doanh thu</h4>
                <p class="small text-muted">Theo ngày tạo đơn hoàn thành · Giờ Việt Nam (UTC+7)</p>
                <div class="date-filter">
                    <div class="form-group">
                        <label for="fromDate">Từ ngày</label>
                        <input type="date" id="fromDate" class="form-control" value="{{ $today->subDays(30)->toDateString() }}">
                    </div>
                    <div class="form-group">
                        <label for="toDate">Đến ngày</label>
                        <input type="date" id="toDate" class="form-control" value="{{ $today->toDateString() }}">
                    </div>
                </div>
                <div id="chartContainer" data-revenue-url="{{ route('admin.dashboard.revenue') }}">
                    <p id="revenueStatus" role="status">Đang tải doanh thu…</p>
                    <div class="dashboard-revenue-plot" hidden>
                        <canvas id="revenueChart" role="img" aria-label="Đường doanh thu theo ngày"></canvas>
                    </div>
                    <noscript>Hãy bật JavaScript để tải biểu đồ theo ngày.</noscript>
                </div>
            </div>
        </div>
    </div>

    <!-- Top Selling Products -->
    <div class="row">
        <div class="col-md-12">
            <div class="table-container">
                <h4>Sản phẩm bán chạy trong đơn hoàn thành</h4>
                <div class="row">
                    @forelse ($topSellingProducts as $product)
                        <div class="mb-2 col-12 col-lg-4">
                            <div class="list-group-item d-flex justify-content-between align-items-center"
                                 style="border: 1px solid #e0e0e0; border-radius: 6px; padding: 15px;">
                                <div>
                                    <strong style="font-size: 14px; color: #333">{{ $product->product_name }}</strong><br />
                                    <small style="color: #666">Đã bán: {{ $product->quantity }}</small>
                                </div>
                                <span class="badge badge-primary badge-pill" style="font-size: 13px; padding: 8px 12px">
                                    {{ number_format($product->total_amount, 0, ',', '.') }}đ
                                </span>
                            </div>
                        </div>
                    @empty
                        <div class="col-12 text-muted">Chưa có số liệu sản phẩm bán chạy.</div>
                    @endforelse
                </div>
            </div>
        </div>
    </div>
</div>
@endsection

@section('scripts')
<script src="https://cdn.jsdelivr.net/npm/chart.js@3.9.1/dist/chart.min.js"></script>
<script src="{{ asset('js/admin-revenue.js') }}"></script>
@endsection
