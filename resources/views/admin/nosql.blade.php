@extends('layouts.admin')

@section('title', 'NoSQL Analytics')

@push('styles')
    <link href="{{ asset('css/nosql-analytics.css') }}" rel="stylesheet">
@endpush

@section('content')
<div class="nosql-analytics">
    <header class="nosql-heading">
        <h1>NoSQL Analytics</h1>
    </header>

    <section aria-labelledby="nosql-health">
        <h2 id="nosql-health">Kết nối cơ sở dữ liệu</h2>
        <div class="nosql-health-grid">
            @foreach ([
                'MongoDB' => 'Đơn hàng, sản phẩm, tồn kho và outbox',
                'Redis' => 'Bộ nhớ đệm, lượt xem, xếp hạng và thông báo',
                'Cassandra' => 'Lịch sử hoạt động và sự kiện đơn hàng',
                'Neo4j' => 'Quan hệ sản phẩm và đề xuất mua sắm',
            ] as $name => $description)
                @php
                    $details = $health[$name] ?? 'Unavailable';
                    $online = $details !== 'Unavailable' && $details !== '';
                @endphp
                <article class="nosql-panel">
                    <h3>{{ $name }}</h3>
                    <span class="nosql-status {{ $online ? 'is-ok' : 'is-offline' }}">
                        {{ $online ? 'Đang kết nối' : 'Mất kết nối' }}
                    </span>
                    <p>{{ $description }}</p>
                    @if ($online && $name === 'Redis' && $redisVersion)
                        <p class="nosql-secondary">Phiên bản {{ $redisVersion }} · {{ $details }}</p>
                    @elseif ($online)
                        <p class="nosql-secondary">{{ $details }}</p>
                    @endif
                </article>
            @endforeach
        </div>
    </section>

    <section class="nosql-panel" aria-labelledby="nosql-sync">
        <h2 id="nosql-sync">Đồng bộ sự kiện</h2>
        <dl class="nosql-summary">
            <div><dt>Chờ đồng bộ</dt><dd>{{ $pending ?? 'Không khả dụng' }}</dd></div>
            <div><dt>Đang thử lại</dt><dd>{{ $retry ?? 'Không khả dụng' }}</dd></div>
            <div><dt>Đã hết lượt thử</dt><dd>{{ $failed ?? 'Không khả dụng' }}</dd></div>
            <div><dt>Đã đồng bộ</dt><dd>{{ $completed ?? 'Không khả dụng' }}</dd></div>
        </dl>
        <p class="nosql-secondary">{{ $pending === null || $retry === null || $completed === null ? 'Không đọc được outbox.' : ($retry > 0 ? 'Có sự kiện cần thử lại.' : ($pending > 0 ? 'Có sự kiện chờ xử lý.' : 'Không còn sự kiện chờ đồng bộ.')) }}</p>
    </section>

    <section class="nosql-panel" aria-labelledby="nosql-filters">
        <h2 id="nosql-filters">Bộ lọc</h2>
        @if ($errors->any())
            <p role="alert" class="alert alert-danger">{{ $errors->first() }}</p>
        @endif
        <form method="get" class="nosql-filter-grid">
            <div><label for="product">Mã sản phẩm</label><input class="form-control" id="product" name="product" value="{{ $filters['product'] ?? '' }}"></div>
            <div><label for="user">ID người dùng</label><input class="form-control" id="user" name="user" value="{{ $filters['user'] ?? '' }}"></div>
            <div><label for="order">Mã đơn hàng</label><input class="form-control" id="order" name="order" value="{{ $filters['order'] ?? '' }}"></div>
            <div><label for="month">Tháng hoạt động (UTC)</label><input class="form-control" id="month" type="month" name="month" value="{{ $month }}"></div>
            <div><label for="day">Ngày xếp hạng (UTC)</label><input class="form-control" id="day" type="date" name="day" value="{{ $day }}"></div>
            <button class="btn btn-primary">Xem thống kê</button>
        </form>
    </section>

    <div class="nosql-split">
        <section class="nosql-panel" aria-labelledby="nosql-redis">
            <h2 id="nosql-redis">Cache Redis</h2>
            <p>{{ $product?->code ?? 'Chưa có sản phẩm' }} · {{ $views ?? 'Không khả dụng' }} lượt xem</p>
            @if ($metrics === null)
                <p class="nosql-secondary">Không đọc được cache Redis.</p>
            @else
                <div class="nosql-table-wrap" tabindex="0" role="region" aria-label="Thống kê cache Redis">
                    <table class="nosql-table">
                        <thead><tr><th scope="col">Dữ liệu</th><th scope="col">Hit</th><th scope="col">Miss</th><th scope="col">Tỷ lệ hit</th></tr></thead>
                        <tbody>
                            @foreach (['product' => 'Sản phẩm', 'cart' => 'Giỏ hàng'] as $key => $label)
                                @php
                                    $hits = (int) ($metrics[$key.'_hit'] ?? 0);
                                    $misses = (int) ($metrics[$key.'_miss'] ?? 0);
                                    $ratio = $hits + $misses ? round($hits * 100 / ($hits + $misses), 1) : null;
                                @endphp
                                <tr>
                                    <th scope="row">{{ $label }}</th><td>{{ $hits }}</td><td>{{ $misses }}</td>
                                    <td>@if ($ratio === null) Chưa có lượt đọc @else <meter min="0" max="100" value="{{ $ratio }}" aria-label="Tỷ lệ hit {{ $label }}"></meter> {{ $ratio }}% @endif</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>

        <section class="nosql-panel" aria-labelledby="nosql-ranking">
            <h2 id="nosql-ranking">Top 10 sản phẩm bán chạy</h2>
            <p class="nosql-secondary">Số lượng từ đơn hoàn thành ngày {{ $day }} (UTC)</p>
            @if ($bestsellers === null)
                <p class="nosql-secondary">Không đọc được bảng xếp hạng Redis.</p>
            @elseif ($bestsellers === [])
                <p class="nosql-secondary">Chưa có đơn hoàn thành trong ngày này.</p>
            @else
                <ol class="nosql-ranking">
                    @foreach ($bestsellers as $code => $quantity)
                        <li><span>{{ $code }}</span><meter min="0" max="{{ max($bestsellers) }}" value="{{ $quantity }}" aria-label="Số lượng {{ $code }}"></meter><strong>{{ $quantity }}</strong></li>
                    @endforeach
                </ol>
            @endif
        </section>
    </div>

    <section aria-labelledby="nosql-cassandra">
        <h2 id="nosql-cassandra">Lịch sử Cassandra</h2>
        <div class="nosql-split">
            @foreach ([
                'activity' => ['Lịch sử hoạt động', $activity, 'Nhập ID người dùng để xem hoạt động.'],
                'product-views' => ['Lịch sử xem sản phẩm', $productViews, $product ? 'Sản phẩm này chưa có lượt xem trong ngày đã chọn.' : 'Chọn một sản phẩm để xem lịch sử.'],
                'timeline' => ['Dòng thời gian đơn hàng', $timeline, 'Nhập mã đơn hàng hoặc chọn mã đơn có sự kiện.'],
            ] as $id => [$title, $events, $empty])
                <section class="nosql-panel" aria-labelledby="nosql-{{ $id }}">
                    <h3 id="nosql-{{ $id }}">{{ $title }}</h3>
                    @if ($events === null)
                        <p class="nosql-secondary">Không kết nối được Cassandra.</p>
                    @elseif ($events === [])
                        <p class="nosql-secondary">{{ $empty }}</p>
                    @else
                        <div class="nosql-table-wrap" tabindex="0" role="region" aria-label="{{ $title }}">
                            <table class="nosql-table nosql-event-table">
                                <thead><tr><th scope="col">Thời gian (UTC)</th><th scope="col">Sự kiện</th><th scope="col">Đối tượng</th><th scope="col">Trạng thái</th></tr></thead>
                                <tbody>
                                    @foreach ($events as $event)
                                        <tr>
                                            <td><time datetime="{{ $event['at'] }}">{{ \Illuminate\Support\Carbon::parse($event['at'])->utc()->format('d/m/Y H:i:s') }}</time></td>
                                            <td>{{ $event['kind'] ?? 'product.viewed' }}</td>
                                            <td>{{ $id === 'timeline' ? ($filters['order'] ?? '—') : ($event['subject'] ?? $event['user_id'] ?? 'Ẩn danh') }}</td>
                                            <td>{{ $event['status'] ?? '—' }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </section>
            @endforeach
        </div>
    </section>

    <section class="nosql-panel" aria-labelledby="nosql-neo4j">
        <h2 id="nosql-neo4j">Gợi ý sản phẩm Neo4j</h2>
        @if ($product)
            <p>Đang xem gợi ý cho <strong>{{ $product->name }}</strong> ({{ $product->code }}).</p>
            <p class="nosql-secondary">Hệ thống bổ sung sản phẩm cùng danh mục từ MongoDB khi kết quả đồ thị chưa đủ.</p>
        @endif
        <div class="nosql-recommendations">
            @forelse ($recommendations as $recommendation)
                <a class="nosql-product" href="{{ route('products.show', $recommendation->slug) }}">
                    @if ($recommendation->image_url)
                        <img src="{{ $recommendation->image_url }}" alt="" width="64" height="64">
                    @endif
                    <span><strong>{{ $recommendation->name }}</strong><small>{{ $recommendation->code }}</small></span>
                </a>
            @empty
                <p class="nosql-secondary">Chưa có gợi ý phù hợp.</p>
            @endforelse
        </div>
    </section>

    <section class="nosql-panel" aria-labelledby="nosql-operations">
        <h2 id="nosql-operations">Vận hành và dữ liệu học thuật</h2>
        @if (session('status')) <p role="status">{{ session('status') }}</p> @endif
        <div class="nosql-actions">
            @if (app()->isLocal())
                <a class="btn btn-outline-primary" href="{{ route('admin.nosql.export') }}">Tải đơn hàng học thuật</a>
            @endif
            <form method="post" action="{{ route('admin.nosql.retry') }}">@csrf
                <button class="btn btn-outline-primary">Thử lại sự kiện lỗi</button>
            </form>
            @if ($canBackup)
                <form method="post" action="{{ route('admin.nosql.backup') }}">@csrf
                    <button class="btn btn-outline-primary">Sao lưu MongoDB demo</button>
                </form>
            @endif
        </div>
        @if ($canBackup)
            <p class="nosql-secondary mt-2">Trạng thái sao lưu MongoDB: {{ $backup['state'] ?? 'Chưa có yêu cầu' }}</p>
        @endif
    </section>
</div>
@if (config('nosql.strict_srs'))
    <section class="card p-3 mt-3" aria-labelledby="nosql-trends">
        <h2 id="nosql-trends" class="h5">Tìm kiếm và lượng bán trong 7 ngày</h2>
        @if ($statistics === null)
            <p role="status">Chưa tải được thống kê Cassandra.</p>
        @else
            <h3 class="h6">Từ khóa được tìm nhiều</h3>
            <ul>
                @forelse ($statistics['terms'] as $term => $hits)
                    <li>{{ $term }} ({{ $hits }})</li>
                @empty
                    <li>Chưa có từ khóa.</li>
                @endforelse
            </ul>
            <h3 class="h6">Đơn hoàn thành (số lượng hoa)</h3>
            <table class="table table-sm">
                <thead><tr><th scope="col">Ngày UTC</th><th scope="col">Số lượng</th></tr></thead>
                <tbody>
                    @foreach ($statistics['sales'] as $bucket => $values)
                        <tr><th scope="row">{{ $bucket }}</th><td>{{ $values['units'] }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        @endif
        <h3 class="h6">Sản phẩm được xem nhiều trong 7 ngày (UTC)</h3>
        @if ($topViewed === null)
            <p role="status">Chưa tải được xếp hạng lượt xem.</p>
        @else
            <ol>
                @forelse ($topViewed as $row)
                    <li>{{ $row['_id'] }} · {{ $row['views'] }} lượt xem</li>
                @empty
                    <li>Chưa có lượt xem trong kỳ.</li>
                @endforelse
            </ol>
        @endif
        <h3 class="h6">Bán chạy tháng {{ $month }} (Redis)</h3>
        @if ($monthlyBestsellers === null)
            <p role="status">Chưa tải được bảng xếp hạng tháng.</p>
        @else
            <ol>
                @forelse ($monthlyBestsellers as $code => $score)
                    <li>{{ $code }} · {{ $score }}</li>
                @empty
                    <li>Chưa có đơn hoàn thành trong kỳ.</li>
                @endforelse
            </ol>
        @endif
        <div><a href="{{ route('admin.nosql.audit') }}">Nhật ký thao tác</a></div>
        <div><a href="{{ route('admin.vouchers.index') }}">Quản lý ưu đãi</a></div>
    </section>
@endif
@endsection
