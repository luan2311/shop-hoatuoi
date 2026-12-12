<?php

use App\Http\Controllers\Admin\DashboardController;
use App\Models\Order;
use App\Models\User;
use App\Services\NoSql\Outbox;
use App\Services\NoSql\Projections;
use App\Services\NoSql\ReadCache;
use App\Services\SalesService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

require dirname(__DIR__).'/vendor/autoload.php';

$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! app()->isLocal() || config('nosql.compose_project') !== 'flower-nosql07-lab'
    || ! config('nosql.strict_srs')) {
    exit("Use the isolated academic acceptance stack.\n");
}

$first = CarbonImmutable::now('UTC')->startOfMonth();
$previous = $first->subDay()->toDateString();
$current = $first->toDateString();
$at = [
    'local-before' => $first->subHours(7)->subSecond(),
    'local-after' => $first->subHours(7),
    'utc-after' => $first,
];
$label = 'N7-A'.Str::upper(Str::random(10));
$sku = [$label.'-X', $label.'-Y'];
$buyer = User::where('username', 'academic_29')->firstOrFail();
$outbox = app(Outbox::class);
$cache = app(ReadCache::class)->redis();
$revenue = app(DashboardController::class);
$input = Request::create('/admin/dashboard/revenue-data', 'GET', ['fromDate' => $previous, 'toDate' => $current]);
$baseline = $revenue->getRevenueData($input)->getData(true)['data'];
$fixtures = [
    ['Shipped', 'local-before', 3, 1, 310000],
    ['Shipped', 'local-after', 2, 2, 220000],
    ['Shipped', 'utc-after', 1, 4, 150000],
    ['Pending', 'utc-after', 80, 80, 999000],
    ['Processing', 'utc-after', 90, 90, 999000],
    ['Shipped', 'utc-after', 70, 70, 999000],
    ['Cancelled', 'utc-after', 60, 60, 999000],
];
$ids = [];
try {
    foreach ($fixtures as $index => [$status, $key, $x, $y, $total]) {
        $created = $index === 2 ? $at['local-before'] : $at[$key]->subMinutes(1);
        Date::setTestNow($created);
        $order = Order::create([
            'order_code' => $label.'-'.$index, 'checkout_key' => hash('sha256', $label.'-'.$index),
            'user_id' => $buyer->getKey(), 'customer' => [], 'status' => $status, 'payment_method' => 'COD',
            'order_date' => $created, 'total_amount' => $total, 'items' => [
                ['product_code' => $sku[0], 'quantity' => $x],
                ['product_code' => $sku[1], 'quantity' => $y],
            ],
        ]);
        if ($index < 3) {
            Date::setTestNow($at[$key]);
            app(SalesService::class)->transition((string) $order->getKey(), 'Completed');
            $ids[] = 'order.status:'.$order->getKey().':Completed';
        }
    }
} finally {
    Date::setTestNow();
}

$events = [];
for ($attempt = 0; $attempt < 35; $attempt++) {
    $events = iterator_to_array($outbox->collection()->find(['_id' => ['$in' => $ids], 'state' => 'completed'],
        ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]), false);
    if (count($events) === 3) {
        break;
    }
    sleep(2);
}
if (count($events) !== 3) {
    exit("Scheduler has not delivered the fixture.\n");
}

$mongoQuantity = [];
$revenueExpected = [0, 0];
foreach (Order::whereIn('order_code', array_map(fn ($index) => $label.'-'.$index, array_keys($fixtures)))
    ->where('status', 'Completed')->get() as $order) {
    $completed = $order->completed_at->copy()->utc();
    $createdDay = $order->created_at->copy()->timezone('Asia/Ho_Chi_Minh')->toDateString();
    $revenueExpected[$createdDay === $previous ? 0 : 1] += $order->total_amount;
    foreach ($order->items as $item) {
        foreach ([$completed->format('Y-m-d'), $completed->format('Y-m')] as $period) {
            $mongoQuantity[$period][$item['product_code']] = ($mongoQuantity[$period][$item['product_code']] ?? 0) + $item['quantity'];
        }
    }
}

$scopes = [$previous, $current, substr($previous, 0, 7), substr($current, 0, 7)];
$report = [];
foreach ([$previous, $current] as $day) {
    $select = "SELECT order_code,product_code,quantity FROM flower_analytics.sales_events_by_day WHERE bucket='".$day."';";
    $raw = (new Process(['docker', 'exec', 'flower-nosql07-lab-cassandra-1', 'bash', '/flower/cqlsh-app.sh',
        '--no-color', '-e', $select]))->mustRun()->getOutput();
    $lines = preg_split('/\R/', $raw);
    foreach ($sku as $code) {
        $quantity = 0;
        foreach ($lines as $line) {
            $parts = array_map('trim', explode('|', $line));
            if (count($parts) === 3 && str_starts_with($parts[0], $label.'-') && $parts[1] === $code) {
                $quantity += (int) $parts[2];
            }
        }
        $report[$day][$code] = $quantity;
        $report[substr($day, 0, 7)][$code] = ($report[substr($day, 0, 7)][$code] ?? 0) + $quantity;
    }
}
$replay = [];
foreach ($events as $event) {
    foreach (['redis', 'cassandra'] as $target) {
        app(Projections::class)->apply($target, $event);
    }
}
foreach ($scopes as $period) {
    foreach ($sku as $code) {
        $bucket = (strlen($period) === 7 ? 'month:' : '').str_replace('-', '', $period);
        $score = (int) $cache->zscore('bestseller:'.$bucket, $code);
        $expected = $mongoQuantity[$period][$code] ?? 0;
        $replay[] = ['product' => $code, 'period' => $period, 'mongo' => $expected, 'redis_after_replay' => $score,
            'cassandra_before_replay' => $report[$period][$code], 'difference' => max(abs($expected - $score), abs($expected - $report[$period][$code]))];
    }
}
$latest = $revenue->getRevenueData($input)->getData(true)['data'];
$delta = array_map(fn ($after, $before) => (int) ($after['revenue'] - $before['revenue']), $latest, $baseline);
$result = [
    'timestamp_storage' => 'UTC',
    'revenue' => ['bucket' => 'Asia/Ho_Chi_Minh by creation date, Completed only',
        'dates' => [$previous, $current], 'expected' => $revenueExpected, 'actual' => $delta],
    'quantity' => ['bucket' => 'UTC by completion timestamp, Completed only', 'records' => $replay],
    'orders' => array_count_values(['Completed', 'Completed', 'Completed', 'Pending', 'Processing', 'Shipped', 'Cancelled']),
    'pass' => $revenueExpected === $delta && array_sum(array_column($replay, 'difference')) === 0,
];
file_put_contents(dirname(__DIR__).'/docs/nosql/evidence/nosql-07/analytics-reconciliation.json',
    json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");
exit($result['pass'] ? 0 : 1);
