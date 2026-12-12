<?php

namespace App\Console\Commands;

use App\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use Random\Engine\Mt19937;
use Random\Randomizer;

class SeedNoSqlAcademicData extends Command
{
    protected $signature = 'nosql:seed-academic {--date= : Last UTC date in the synthetic event window}';

    protected $description = 'Seed deterministic flower shop fixtures in the separate academic database';

    public function handle(): int
    {
        $connection = DB::connection('mongodb');
        $db = $connection->getDatabase();
        $password = (string) env('NOSQL_ACADEMIC_PASSWORD');
        if (! app()->isLocal() || $db->getDatabaseName() !== 'shop_hoatuoi_nosql_academic'
            || ! config('nosql.enabled') || strlen($password) < 12) {
            $this->error('Use the local academic database, enable NoSQL and set a demo password of at least 12 characters.');

            return self::FAILURE;
        }
        if ($db->users->countDocuments(['username' => 'academic_admin']) > 0) {
            $this->info('Academic dataset already exists. Drain the outbox to resume.');

            return self::SUCCESS;
        }
        foreach (['users', 'products', 'categories', 'orders', 'nosql_outbox'] as $collection) {
            if ($db->selectCollection($collection)->countDocuments([], ['limit' => 1]) > 0) {
                $this->error('Academic target contains documents outside the completed seed.');

                return self::FAILURE;
            }
        }

        $last = $this->option('date') ? CarbonImmutable::createFromFormat('!Y-m-d', $this->option('date'), 'UTC')
            : CarbonImmutable::today('UTC');
        $source = $connection->getClient()->selectDatabase('shop_hoatuoi_nosql_demo', [
            'typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array'],
        ]);
        $categories = [];
        foreach ($source->categories->find([], ['sort' => ['code' => 1]]) as $category) {
            $category['_id'] = $this->id('category', $category['code']);
            $category['code'] = 'AC-'.$category['code'];
            $categories[$category['code']] = $category;
        }

        $catalog = [];
        foreach ($source->products->find([], ['sort' => ['code' => 1]]) as $product) {
            $category = $categories['AC-'.($product['category']['code'] ?? '')] ?? null;
            if (! $category || (float) (string) $product['price'] < 1) {
                continue;
            }
            $product['source_product_code'] = $product['code'];
            $product['code'] = 'AC-'.$product['code'];
            $product['_id'] = $this->id('product', $product['code']);
            $product['category_id'] = (string) $category['_id'];
            $product['category'] = array_intersect_key($category, array_flip(['code', 'name', 'slug']));
            $product['stock'] = 400;
            $product['status'] = 'Còn hàng';
            $product['is_selling'] = true;
            $catalog[$product['code']] = $product;
        }
        if (count($catalog) < 10) {
            $this->error('Import the original sample catalog into the NoSQL demo database first.');

            return self::FAILURE;
        }

        $random = new Randomizer(new Mt19937(20261210));
        $codes = array_keys($catalog);
        $users = $orders = $events = [];
        $hash = Hash::make($password);
        for ($index = 0; $index < 31; $index++) {
            $username = $index === 30 ? 'academic_admin' : sprintf('academic_%02d', $index + 1);
            $users[] = ['_id' => $this->id('user', $username), 'username' => $username, 'name' => $username,
                'email' => $username.'@example.test', 'password' => $hash, 'roles' => [$index === 30 ? 'Admin' : 'User'],
                'is_active' => true, 'created_at' => new UTCDateTime($last->subDays(30))];
        }

        for ($index = 0; $index < 210; $index++) {
            $buyer = $users[$index % 30];
            $at = $last->subDays($index % 15)->subHours(1)->subMinutes($index);
            $rank = $index % 5;
            $status = Order::STATUSES[($rank < 3 && $index % 2 === 0) ? 3 : $rank];
            $orderCode = sprintf('AC-HD-%04d', $index + 1);
            $id = $this->id('order', $orderCode);
            $items = [];
            $projectionItems = [];
            $total = 0;
            foreach (array_unique(['AC-PVN297', $codes[$random->getInt(0, count($codes) - 1)]]) as $code) {
                $product = $catalog[$code];
                $quantity = $random->getInt(1, 2);
                $price = (int) (string) $product['price'];
                $total += $price * $quantity;
                $items[] = ['product_code' => $code, 'product_name' => $product['name'], 'product_slug' => $product['slug'],
                    'image' => $product['image'], 'price' => $price, 'quantity' => $quantity, 'subtotal' => $price * $quantity];
                $projectionItems[] = compact('code', 'quantity');
                if ($status !== 'Cancelled') {
                    $catalog[$code]['stock'] -= $quantity;
                }
            }
            $order = ['_id' => $id, 'order_code' => $orderCode, 'user_id' => $buyer['_id'], 'status' => $status,
                'customer' => ['name' => 'Academic Customer'], 'payment_method' => 'COD',
                'items' => $items, 'total_amount' => $total, 'subtotal_amount' => $total, 'discount_amount' => 0,
                'created_at' => new UTCDateTime($at), 'order_date' => new UTCDateTime($at),
                'updated_at' => new UTCDateTime($at->addMinutes(30))];
            $orders[] = $status === 'Completed'
                ? $order + ['completed_at' => new UTCDateTime($at->addMinutes(30))]
                : $order;

            $states = $status === 'Cancelled' ? ['Pending', 'Cancelled']
                : array_slice(Order::STATUSES, 0, array_search($status, Order::STATUSES, true) + 1);
            foreach ($states as $step => $state) {
                $kind = $step === 0 ? 'order.created' : 'order.status';
                $events[] = $this->event($kind.':'.$id.':'.$state, $kind, [
                    'order' => $orderCode, 'status' => $state, 'user' => (string) $buyer['_id'], 'items' => $projectionItems,
                ], $at->addMinutes(10 * $step));
            }
        }
        for ($index = 0; $index < 1050; $index++) {
            $user = (string) $users[$index % 30]['_id'];
            $product = $index % 5 === 0 ? 'AC-PVN297' : $codes[$random->getInt(0, count($codes) - 1)];
            $at = $last->subDays($index % 14)->subMinutes($index);
            $events[] = $this->event('academic:view:'.$index, 'product.viewed', compact('user', 'product'), $at);
        }
        if (min(array_column($catalog, 'stock')) < 0) {
            $this->error('Generated stock would be negative. No data written.');

            return self::FAILURE;
        }

        $connection->transaction(function () use ($connection, $db, $categories, $catalog, $users, $orders, $events): void {
            $options = ['session' => $connection->getSession()];
            foreach (['categories' => $categories, 'products' => $catalog, 'users' => $users,
                'orders' => $orders, 'nosql_outbox' => $events] as $name => $documents) {
                $db->selectCollection($name)->insertMany(array_values($documents), $options);
            }
        });
        $this->line(json_encode(['customers' => 30, 'orders' => count($orders), 'views' => 1050,
            'products' => count($catalog), 'events' => count($events), 'seed' => 20261210, 'date' => $last->toDateString()],
            JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }

    private function id(string $kind, string $key): ObjectId
    {
        return new ObjectId(substr(hash('sha256', 'flower-academic:'.$kind.':'.$key), 0, 24));
    }

    private function event(string $id, string $kind, array $data, CarbonImmutable $at): array
    {
        return ['_id' => $id, 'kind' => $kind, 'data' => $data, 'at' => $at->getTimestampMs(),
            'pending' => true, 'due' => new UTCDateTime, 'attempts' => 0, 'done' => []];
    }
}
