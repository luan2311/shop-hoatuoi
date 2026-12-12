<?php

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\NoSql\ReadCache;
use App\Services\SalesService;
use App\Services\VoucherService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;

require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! app()->isLocal() || config('nosql.compose_project') !== 'flower-nosql07-lab'
    || ! config('nosql.strict_srs')) {
    exit("Use the isolated academic acceptance stack.\n");
}

function srsCheck(bool $condition, string $check): void
{
    if (! $condition) {
        throw new RuntimeException($check);
    }
}

$mode = $argv[1] ?? 'review';
$sales = app(SalesService::class);
$voucherService = app(VoucherService::class);
$buyer = User::where('username', 'academic_28')->firstOrFail();
$another = User::where('username', 'academic_27')->firstOrFail();
$db = DB::connection('mongodb')->getDatabase();
$redis = app(ReadCache::class)->redis();
$code = $argv[2] ?? 'N7-V'.Str::upper(Str::random(12));
$token = $argv[3] ?? (string) Str::uuid();
$details = ['voucher_code' => $code, 'checkout_token' => $token, 'receiver_name' => 'Synthetic voucher fixture',
    'receiver_phone' => '0900000000', 'receiver_address' => 'Synthetic local address', 'payment_method' => 'COD'];
$reservation = 'voucher:reservations:'.hash('sha256', $code);
$checkoutKey = hash('sha256', $buyer->id.':'.$token);
$used = fn () => (int) $db->vouchers->findOne(['code' => $code])['used'];

if ($mode === 'before-commit') {
    $voucherService->reserve($code, 'isolated-crash-before-commit');
    exit(71);
}
if ($mode === 'after-commit') {
    $app->instance(VoucherService::class, new class extends VoucherService
    {
        public function dropReservation(?string $key, string $owner): void
        {
            if ($key !== null) {
                exit(72);
            }
        }
    });
    $sales->checkout($buyer, $details);
    exit(1);
}

$baseVoucher = ['active' => true, 'kind' => 'FIXED', 'value' => 10000, 'total_limit' => 1, 'customer_limit' => 1, 'used' => 0];
$db->vouchers->insertOne(['code' => $code] + $baseVoucher);
$product = Product::where('code', 'AC-PVN297')->firstOrFail();
$sales->change($buyer, 'clear');
$sales->change($buyer, 'add', (string) $product->getKey(), 1);
$start = microtime(true);
$before = new Process([PHP_BINARY, __FILE__, 'before-commit', $code, $token]);
$before->run();
srsCheck($before->getExitCode() === 71, 'reservation crash before commit');
$beforeObserved = ['exit' => 71, 'reserved' => $redis->zcard($reservation), 'ttl' => $redis->ttl($reservation),
    'mongo_used' => $used(), 'order_count' => Order::where('checkout_key', $checkoutKey)->count()];
srsCheck($beforeObserved['reserved'] === 1 && $beforeObserved['mongo_used'] === 0
    && $beforeObserved['order_count'] === 0, 'reservation was not isolated before commit');
try {
    $voucherService->reserve($code, 'competing-reservation');
    throw new RuntimeException('reservation should be full until expiry');
} catch (ValidationException) {
}
sleep(max(1, (int) ceil(31 - (microtime(true) - $start))));
srsCheck(! $redis->exists($reservation), 'temporary reservation failed to expire');

$after = new Process([PHP_BINARY, __FILE__, 'after-commit', $code, $token]);
$after->run();
srsCheck($after->getExitCode() === 72, 'checkout did not reach the after-commit boundary');
$first = Order::where('checkout_key', $checkoutKey)->firstOrFail();
$afterObserved = ['exit' => 72, 'reserved' => $redis->zcard($reservation), 'mongo_used' => $used(),
    'order_count' => Order::where('checkout_key', $checkoutKey)->count(), 'discount' => $first->discount_amount];
srsCheck($afterObserved['reserved'] === 1 && $afterObserved['mongo_used'] === 1, 'after-commit state was not observed');
sleep(11);
$again = $sales->checkout($buyer, $details);
srsCheck((string) $again->getKey() === (string) $first->getKey() && $used() === 1, 'checkout retry created a second charge');

$database = DB::connection('mongodb');
$detail = [];
$assertRejected = function (string $voucher, int $subtotal, ?User $account, string $case) use ($voucherService, &$detail): void {
    try {
        $voucherService->totals($subtotal, $voucher, $account);
    } catch (ValidationException) {
        $detail[$case] = true;

        return;
    }
    throw new RuntimeException($case);
};
$database->transaction(fn () => $assertRejected($code, 200000, $another, 'global_limit'));
$db->vouchers->updateOne(['code' => $code], ['$set' => ['total_limit' => 2]]);
$database->transaction(fn () => $assertRejected($code, 200000, $buyer, 'per_customer_limit'));
$database->beginTransaction();
try {
    $voucherService->totals(200000, $code, $another);
} finally {
    $database->rollBack();
}
srsCheck($used() === 1, 'rollback left a committed voucher increment');

foreach ([
    'disabled' => ['active' => false],
    'expired' => ['ends_at' => time() - 1],
    'minimum' => ['minimum' => 200001],
] as $case => $settings) {
    $id = $code.'-'.strtoupper($case);
    $db->vouchers->insertOne(['code' => $id] + $settings + $baseVoucher);
    $assertRejected($id, 200000, null, $case);
}
foreach (['FIXED' => [10000, 10000], 'PERCENT' => [25, 50000], 'FREESHIP' => [0, 0]] as $kind => [$value, $discount]) {
    $id = $code.'-'.$kind;
    $db->vouchers->insertOne(['code' => $id, 'kind' => $kind, 'value' => $value] + $baseVoucher);
    $detail[$kind] = $voucherService->totals(200000, $id)['discount_amount'];
    srsCheck($detail[$kind] === $discount, 'incorrect '.$kind.' discount');
}
$sales->transition((string) $first->getKey(), 'Cancelled');
try {
    $sales->transition((string) $first->getKey(), 'Cancelled');
    throw new RuntimeException('repeated cancellation succeeded');
} catch (ValidationException) {
}
$customerCount = (int) $db->voucher_customers->findOne(['code' => $code, 'customer' => (string) $buyer->getKey()])['used'];
srsCheck($customerCount === 0 && $used() === 0, 'voucher ledger did not return to zero');
$evidence = ['before_mongo_commit' => $beforeObserved, 'reservation_expired' => true, 'after_mongo_commit' => $afterObserved,
    'same_order_on_replay' => true, 'rollback_preserved_ledger' => true, 'checks' => $detail,
    'cancelled_count' => $used(), 'cancelled_customer_count' => $customerCount, 'duplicate_cancel_rejected' => true];
file_put_contents(dirname(__DIR__).'/docs/nosql/evidence/nosql-07/voucher-crash.json',
    json_encode($evidence, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");
